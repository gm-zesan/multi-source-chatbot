<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Models\Conversation;
use App\Models\Workspace;
use App\Models\WorkspaceOrder;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class OrderCaptureService
{
    private ?string $lastRejectionReason = null;

    private ?\App\Models\AnalyticsProduct $lastRejectedProduct = null;

    public function getLastRejectionReason(): ?string
    {
        return $this->lastRejectionReason;
    }

    public function getLastRejectedProduct(): ?\App\Models\AnalyticsProduct
    {
        return $this->lastRejectedProduct;
    }

    /**
     * Inspect conversation turn and extract structured order/lead if contact info is present.
     */
    public function extractAndCapture(
        Conversation $conversation,
        string $userMessage,
        ?string $aiResponse = null
    ): ?WorkspaceOrder {
        $this->lastRejectionReason = null;
        $this->lastRejectedProduct = null;

        $conversation->loadMissing(['channelAccount.workspace', 'messages']);
        $workspace = $conversation->channelAccount?->workspace;

        if (! $workspace || ! $workspace->isOrderAutoCaptureEnabled()) {
            return null;
        }

        // Prioritize extracting directly from customer user message
        $extracted = $this->parseDetails($userMessage, $conversation);

        // If user sends a pure confirmation turn (e.g. "ok confirm koro") right after an order was already captured, return it
        $isPureConfirm = (bool) preg_match('/^(?:ok|okay|yes|হ্যাঁ|জি|ঠিক\s*আছে)?[\s,]*(?:please\s*)?(?:confirm|কনফার্ম)(?:\s*(?:koro|korun|করো|করুন|order))?[\s.!]*$/iu', trim($userMessage));
        if ($isPureConfirm && $conversation->exists) {
            $recentConvOrder = WorkspaceOrder::where('workspace_id', $workspace->id)
                ->where('conversation_id', $conversation->id)
                ->where('status', 'pending')
                ->where('created_at', '>=', Carbon::now()->subHours(1))
                ->latest('id')
                ->first();
            if ($recentConvOrder !== null) {
                return $recentConvOrder;
            }
        }

        // If essential fields are missing from user message, supplement from aiResponse
        if ((empty($extracted['phone']) || empty($extracted['product'])) && !empty($aiResponse)) {
            $extractedAi = $this->parseDetails($aiResponse, $conversation);
            $extracted['phone'] = $extracted['phone'] ?: $extractedAi['phone'];
            $extracted['name'] = $extracted['name'] ?: $extractedAi['name'];
            $extracted['address'] = $extracted['address'] ?: $extractedAi['address'];
            $extracted['product'] = $extracted['product'] ?: $extractedAi['product'];
            $extracted['amount'] = $extracted['amount'] ?: $extractedAi['amount'];
        }

        // Catalog matching & stock validation (runs even before phone is provided so 0-stock items are caught early)
        $catalogProducts = collect();
        $matchedCatalogProduct = null;
        $historyMessages = $conversation->messages ? $conversation->messages->sortByDesc('id')->take(20) : collect();
        $deliveryFee = 0.0;
        $qty = 1;

        try {
            $catalogProducts = \App\Models\AnalyticsProduct::where('workspace_id', $workspace->id)
                ->where('is_active', true)
                ->get();

            if ($catalogProducts->isNotEmpty()) {
                $matchedCatalogProduct = $this->matchCatalogProductFromText(
                    $catalogProducts,
                    $userMessage . ' ' . ($extracted['product'] ?? ''),
                    (string) ($extracted['product'] ?? '')
                );

                // Fallback across recent inbound history turns (e.g. Turn 1: "linen 3 piece ache?", Turn 2: "2ta nibo", Turn 5: phone)
                if ($matchedCatalogProduct === null && $historyMessages->isNotEmpty()) {
                    foreach ($historyMessages as $histMsg) {
                        if ($histMsg->direction === 'inbound' && ! empty($histMsg->body)) {
                            $matchedCatalogProduct = $this->matchCatalogProductFromText($catalogProducts, (string) $histMsg->body);
                            if ($matchedCatalogProduct !== null) {
                                break;
                            }
                        }
                    }
                }

                if ($matchedCatalogProduct !== null) {
                    if ((int) ($matchedCatalogProduct->stock_quantity ?? 0) <= 0) {
                        $this->lastRejectionReason = 'out_of_stock';
                        $this->lastRejectedProduct = $matchedCatalogProduct;

                        $tags = is_array($conversation->ai_tags) ? $conversation->ai_tags : (json_decode($conversation->ai_tags ?? '[]', true) ?: []);
                        $tags = array_values(array_diff($tags, ['needs_phone']));
                        $tags = array_values(array_unique(array_merge($tags, ['lead', 'hot_lead', 'out_of_stock_inquiry'])));
                        $conversation->update([
                            'ai_tags'  => $tags,
                            'priority' => 'high',
                        ]);

                        return null;
                    }

                    $qty = $this->detectQuantity((string) ($extracted['product'] ?? '') . ' ' . $userMessage, $historyMessages, $matchedCatalogProduct->name);
                    $qtyPrefix = $qty > 1 ? "{$qty}x " : '';

                    $sizeSuffix = '';
                    $sizeSource = (string) ($extracted['product'] ?? '') . ' ' . $userMessage;
                    if (preg_match('/(?:সাইজ|size)\s*[:=\-]?\s*([a-zA-Z0-9]+)/iu', $sizeSource, $mSize)) {
                        $sizeSuffix = ', সাইজ ' . strtoupper($mSize[1]);
                    }
                    $extracted['product'] = $qtyPrefix . $matchedCatalogProduct->name . $sizeSuffix;
                    if (empty($extracted['amount']) || (float) $extracted['amount'] <= 0) {
                        $extracted['amount'] = (float) $matchedCatalogProduct->unit_price * $qty;
                    }
                    $deliveryFee = $this->resolveDeliveryFee($workspace, $extracted['address'] ?? null);
                }
            }
        } catch (\Throwable $eCatalog) {
            Log::warning('[OrderCaptureService] Catalog matching bypassed: ' . $eCatalog->getMessage());
        }

        if (empty($extracted['phone'])) {
            $hasPurchaseIntent = (bool) preg_match('/(?:নিতে\s*চাই|কিনতে\s*চাই|কিনব|কিনবো|নিব|নিবো|নেব|অর্ডার\s*করব|অর্ডার\s*করতে\s*চাই|অর্ডার\s*দিতে\s*চাই|অর্ডার|order|nibo|kinbo|buy|purchase)/iu', $userMessage);
            if ($hasPurchaseIntent || ! empty($extracted['product']) || ! empty($extracted['address'])) {
                $tags = is_array($conversation->ai_tags) ? $conversation->ai_tags : (json_decode($conversation->ai_tags ?? '[]', true) ?: []);
                $tags = array_values(array_unique(array_merge($tags, ['lead', 'hot_lead', 'needs_phone'])));
                $conversation->update([
                    'ai_tags'  => $tags,
                    'priority' => 'high',
                ]);
            }
            return null;
        }

        // Idempotency & Retry Deduplication:
        // Compute message fingerprint combining normalized user message, customer phone, and normalized product
        $fingerprintPayload = trim($userMessage) . '|' . ($extracted['phone'] ?? '') . '|' . ($extracted['product'] ?? '');
        $requestFingerprint = hash('sha256', $fingerprintPayload);
        $extractedProductNorm = mb_strtolower(trim((string) ($extracted['product'] ?? '')));

        // Idempotency & Retry Deduplication (scoped strictly to THIS conversation so repeat customers in new sessions get new orders):
        $existing = WorkspaceOrder::where('workspace_id', $workspace->id)
            ->where('conversation_id', $conversation->id)
            ->where('customer_phone', $extracted['phone'])
            ->where('status', 'pending')
            ->where('created_at', '>=', Carbon::now()->subHours(1))
            ->where(function ($q) use ($requestFingerprint, $extractedProductNorm, $conversation) {
                $q->where('admin_notes', 'LIKE', "%FP:{$requestFingerprint}%");
                if ($extractedProductNorm !== '' && $extractedProductNorm !== 'general order inquiry') {
                    $q->orWhere(function ($sub) use ($extractedProductNorm) {
                        $sub->whereRaw('LOWER(product_summary) = ?', [$extractedProductNorm])
                            ->orWhere('product_summary', 'LIKE', "%{$extractedProductNorm}%");
                    });
                } else {
                    $q->orWhere('conversation_id', $conversation->id);
                }
            })
            ->first();

        if ($existing) {
            // Update address, delivery_fee, or resolved product details if newly clarified
            $dirty = false;
            if (! empty($extracted['address']) && $existing->delivery_address !== $extracted['address']) {
                $existing->delivery_address = $extracted['address'];
                $dirty = true;
            }
            if ($deliveryFee > 0 && (float) $existing->delivery_fee !== $deliveryFee) {
                $existing->delivery_fee = $deliveryFee;
                $dirty = true;
            }
            if (! empty($extracted['product']) && $matchedCatalogProduct !== null && $existing->product_summary !== $extracted['product']) {
                $existing->product_summary = $extracted['product'];
                $dirty = true;
            }
            if (! empty($extracted['amount']) && $matchedCatalogProduct !== null && (float) $existing->order_amount !== (float) $extracted['amount']) {
                $existing->order_amount = (float) $extracted['amount'];
                $dirty = true;
            }
            if (! empty($extracted['name']) && (empty($existing->customer_name) || $existing->customer_name === 'Customer' || $existing->customer_name === 'Web Visitor')) {
                $existing->customer_name = $extracted['name'];
                $dirty = true;
            }
            if ($dirty) {
                $existing->save();
            }

            // Ensure lifecycle CRM tags are present
            $tags = is_array($conversation->ai_tags) ? $conversation->ai_tags : (json_decode($conversation->ai_tags ?? '[]', true) ?: []);
            $tags = array_values(array_diff($tags, ['needs_phone']));
            $tags = array_values(array_unique(array_merge($tags, ['lead', 'hot_lead', 'order_placed'])));
            $conversation->update([
                'ai_tags'  => $tags,
                'priority' => 'high',
            ]);

            Log::info('[OrderCaptureService] Deduplicated retry request using fingerprint: existing order returned', [
                'order_id'    => $existing->id,
                'fingerprint' => $requestFingerprint,
                'product'     => $existing->product_summary,
            ]);

            return $existing;
        }

        $channelSlug = $conversation->channelAccount?->channel?->slug ?? 'web';

        $order = WorkspaceOrder::create([
            'workspace_id'     => $workspace->id,
            'conversation_id'  => $conversation->id,
            'order_number'     => 'ORD-' . Carbon::now()->format('ymd') . '-' . Str::upper(Str::random(4)),
            'channel'          => $channelSlug,
            'customer_name'    => $extracted['name'] ?: ($conversation->customer_name ?: 'Customer'),
            'customer_phone'   => $extracted['phone'],
            'delivery_address' => $extracted['address'] ?? null,
            'product_summary'  => $extracted['product'] ?? 'General Order Inquiry',
            'order_amount'     => $extracted['amount'] ?? null,
            'delivery_fee'     => $deliveryFee,
            'status'           => 'pending',
            'customer_notes'   => Str::limit($userMessage, 255),
            'admin_notes'      => "FP:{$requestFingerprint}",
            'captured_at'      => Carbon::now(),
        ]);

        // BI Canonical Projection: Project new order into AnalyticsOrder (idempotent)
        try {
            app(\App\Services\Analytics\OrderAnalyticsProjectionService::class)->project($order);
        } catch (\Throwable $e) {
            Log::warning('[OrderCaptureService] Failed to project to AnalyticsOrder: ' . $e->getMessage());
        }

        // Lifecycle CRM Update: Update conversation tags and customer name
        $tags = is_array($conversation->ai_tags) ? $conversation->ai_tags : (json_decode($conversation->ai_tags ?? '[]', true) ?: []);
        $tags = array_values(array_diff($tags, ['needs_phone']));
        $tags = array_values(array_unique(array_merge($tags, ['lead', 'hot_lead', 'order_placed'])));
        $updateFields = [
            'ai_tags'  => $tags,
            'priority' => 'high',
        ];
        if (! empty($extracted['name']) && (empty($conversation->customer_name) || str_starts_with($conversation->customer_name, 'Visitor_') || $conversation->customer_name === 'Customer')) {
            $updateFields['customer_name'] = $extracted['name'];
        }
        $conversation->update($updateFields);

        Log::info('[OrderCaptureService] Captured new customer order/lead', [
            'workspace_id'    => $workspace->id,
            'order_id'        => $order->id,
            'order_number'    => $order->order_number,
            'phone'           => $order->customer_phone,
            'customer_name'   => $order->customer_name,
        ]);

        return $order;
    }

    /**
     * Format a structured, polite Bengali order confirmation reply.
     */
    public function formatOrderConfirmationReply(WorkspaceOrder $order): string
    {
        $name = trim((string) $order->customer_name);
        $greeting = (! empty($name) && $name !== 'Customer') ? "ধন্যবাদ {$name} ভাইয়া/আপু!" : "ধন্যবাদ!";

        $lines = [
            "🎉 {$greeting} আপনার অর্ডারটি সফলভাবে গ্রহণ করা হয়েছে।",
            "",
            "📦 অর্ডার নম্বর: #{$order->order_number}",
        ];

        if (! empty($order->product_summary)) {
            $lines[] = "🛍️ প্রোডাক্ট: {$order->product_summary}";
        }

        if (! empty($order->customer_phone)) {
            $lines[] = "📞 ফোন নম্বর: {$order->customer_phone}";
        }

        if (! empty($order->delivery_address)) {
            $lines[] = "📍 ডেলিভারি ঠিকানা: {$order->delivery_address}";
        }

        $productAmount = $order->order_amount !== null ? (float) $order->order_amount : 0.0;
        $deliveryFee = $order->delivery_fee !== null ? (float) $order->delivery_fee : 0.0;

        if ($productAmount > 0 && $deliveryFee > 0) {
            $grandTotal = $productAmount + $deliveryFee;
            $lines[] = "💵 পণ্যের মূল্য: ৳" . number_format($productAmount, 2);
            $lines[] = "🚚 ডেলিভারি চার্জ: ৳" . number_format($deliveryFee, 2);
            $lines[] = "💰 সর্বমোট মূল্য: ৳" . number_format($grandTotal, 2);
        } elseif ($productAmount > 0) {
            $lines[] = "💵 মোট মূল্য: ৳" . number_format($productAmount, 2);
        }

        $etaWindow = ($deliveryFee > 0 && $deliveryFee <= 100) ? '১-২ কার্যদিবসের' : '২-৩ কার্যদিবসের';

        $lines[] = "";
        $lines[] = "আমাদের কাস্টমার সাপোর্ট টিম দ্রুত আপনার সাথে ফোনে যোগাযোগ করে অর্ডারটি কনফার্ম করবেন। সাধারণত {$etaWindow} মধ্যে ডেলিভারি সম্পন্ন হয়। ধন্যবাদ!";

        return implode("\n", $lines);
    }

    /**
     * Parse phone, name, address, and product details from text.
     *
     * @return array{phone: ?string, name: ?string, address: ?string, product: ?string, amount: ?float}
     */
    public function parseDetails(string $text, ?Conversation $conversation = null): array
    {
        $phone = null;
        $name = null;
        $address = null;
        $product = null;
        $amount = null;

        // 0. Convert Bengali numerals (০-৯) to standard English digits (0-9)
        $bnToEn = ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'];
        $normalizedText = strtr($text, $bnToEn);
        $historyMessages = $conversation ? $conversation->messages()->latest('id')->take(20)->get() : collect();

        // 1. Phone Number Detection (current turn first, fallback to inbound history)
        $phone = $this->extractPhoneFromText($normalizedText);
        if ($phone === null) {
            foreach ($historyMessages as $m) {
                if ($m->direction === 'inbound') {
                    $phone = $this->extractPhoneFromText(strtr((string) $m->body, $bnToEn));
                    if ($phone !== null) {
                        break;
                    }
                }
            }
        }

        // 2. Name Detection (current turn -> inbound history -> non-generic conversation name)
        $nameRegex = '/(?:^|[^\p{L}\p{N}])(?:আমার\s*নাম|নাম|my\s+name\s+is|amar\s+nam|name)\s*[:=\-]?\s*([^\n,\r]+)/iu';
        if (preg_match($nameRegex, $text, $matches)) {
            $name = $this->cleanExtractedName($matches[1]);
        }
        if (empty($name)) {
            foreach ($historyMessages as $m) {
                if ($m->direction === 'inbound' && preg_match($nameRegex, (string) $m->body, $matches)) {
                    $candidateName = $this->cleanExtractedName($matches[1]);
                    if ($candidateName !== '') {
                        $name = $candidateName;
                        break;
                    }
                }
            }
        }
        if (empty($name) && $conversation?->customer_name) {
            $convName = trim((string) $conversation->customer_name);
            if (! str_starts_with($convName, 'Visitor_') && strcasecmp($convName, 'Web Visitor') !== 0 && strcasecmp($convName, 'Customer') !== 0) {
                $name = $convName;
            }
        }

        // 3. Address Detection (all branches strip trailing phone/number phrases)
        $addressLabelRegex = '/(?:ঠিকানা|Address|ঠিকানাঃ|Address:)\s*[:=\-]?\s*([^\n\r]+)/iu';
        $addressLocationRegex = '/(?:Road|House|Sector|Block|Mirpur|Dhanmondi|Gulshan|Uttara|Banani|Mohakhali|Badda|Khilgaon|Motijheel|Chittagong|Chattogram|Khulna|Sylhet|Rajshahi|Barisal|Rangpur|Comilla|Gazipur|Narayanganj|Dhaka|রোড|বাড়ি|বাসা|সেক্টর|মিরপুর|ধানমন্ডি|গুলশান|উত্তরা|বনানী|ঢাকা|চট্টগ্রাম|খুলনা|সিলেট|থানা|জেলা)\b[^\n\r]*/iu';
        if (preg_match($addressLabelRegex, $text, $matches)) {
            $address = $this->stripPhoneFromAddress($matches[1]);
        } elseif (preg_match($addressLocationRegex, $text, $matches)) {
            $address = $this->stripPhoneFromAddress($matches[0]);
        } else {
            foreach ($historyMessages as $m) {
                if ($m->direction === 'inbound') {
                    if (preg_match($addressLabelRegex, (string) $m->body, $matches)) {
                        $address = $this->stripPhoneFromAddress($matches[1]);
                        break;
                    } elseif (preg_match($addressLocationRegex, (string) $m->body, $matches)) {
                        $address = $this->stripPhoneFromAddress($matches[0]);
                        break;
                    }
                }
            }
        }

        // 4. Product Detection (skip bare quantity words like "2ta" when checking history)
        $prodRegex = '/(?:^|\b)(?:(?:আমি|ami)\s+)?(?:(?:এই|ei)\s+)?((?:[0-9]+\s*(?:টি|টা|পিস|ta|ti|pcs|pieces?)?\s+)?[^\,\.\n\r]+?)\s*(?:নিতে\s*চাই|অর্ডার\s*করব|অর্ডার\s*করতে\s*চাই|কিনতে\s*চাই|কিনব|কিনবো|নিব|নিবো|নেব|অর্ডার\s*দিতে\s*চাই|order\s*korte\s*chai|order\s*korbo|nibo|kinbo)/iu';
        if (preg_match('/(?:^|[^\p{L}\p{N}])(?:পণ্য|প্রোডাক্ট|Product|Item|আইটেম)\s*[:=\-]\s*([^\n,\r]+)/iu', $text, $matches)) {
            $product = trim($matches[1]);
        } elseif (preg_match($prodRegex, $normalizedText, $matches)) {
            $product = trim(preg_replace('/^(?:আমি|ami)\s+/iu', '', $matches[1]));
        }

        $isBareQty = $product !== null && (bool) preg_match('/^[0-9০-৯]+\s*(?:টি|টা|পিস|ta|ti|pcs|pieces?)?$/iu', trim($product));
        if (empty($product) || $isBareQty) {
            foreach ($historyMessages as $m) {
                if ($m->direction === 'inbound') {
                    $mBody = (string) $m->body;
                    $mNorm = strtr($mBody, $bnToEn);
                    $candidateProd = null;
                    if (preg_match('/(?:^|[^\p{L}\p{N}])(?:পণ্য|প্রোডাক্ট|Product|Item|আইটেম)\s*[:=\-]\s*([^\n,\r]+)/iu', $mBody, $matches)) {
                        $candidateProd = trim($matches[1]);
                    } elseif (preg_match($prodRegex, $mNorm, $matches)) {
                        $candidateProd = trim(preg_replace('/^(?:আমি|ami)\s+/iu', '', $matches[1]));
                    } elseif (preg_match('/^(.+?)\s+(?:ache|আছে|দাম\s*কত|dam\s*koto)\b/iu', $mNorm, $matches)) {
                        $candidateProd = trim($matches[1]);
                    }
                    if ($candidateProd !== null && ! preg_match('/^[0-9০-৯]+\s*(?:টি|টা|পিস|ta|ti|pcs|pieces?)?$/iu', $candidateProd)) {
                        $product = $candidateProd;
                        break;
                    }
                }
            }
        }

        // If size is mentioned in the text, append it to the product for clarity
        if (! empty($product) && preg_match('/(?:সাইজ|size)\s*[:=\-]?\s*([a-zA-Z0-9]+)/iu', $text, $mSize)) {
            $product .= ', সাইজ ' . strtoupper($mSize[1]);
        }

        // 5. Amount Detection (e.g. ৳500 or 500 taka)
        if (preg_match('/(?:৳|Tk\.?|BDT)\s*([0-9,]+(?:\.[0-9]{2})?)/iu', $text, $matches)) {
            $amount = (float) str_replace(',', '', $matches[1]);
        }

        return [
            'phone'   => $phone,
            'name'    => $name,
            'address' => $address,
            'product' => $product,
            'amount'  => $amount,
        ];
    }

    /**
     * Extract normalized 11-digit BD mobile phone number from text.
     */
    private function extractPhoneFromText(string $normalizedText): ?string
    {
        if (! preg_match('/(?:\+?88\s*0?|0)\s*1[3-9](?:[\s\-]*\d){8}/u', $normalizedText, $m)) {
            return null;
        }
        $clean = (string) preg_replace('/[^\d]/', '', $m[0]);
        if (str_starts_with($clean, '8801') && strlen($clean) === 13) {
            return '0' . substr($clean, 3);
        }
        if (str_starts_with($clean, '881') && strlen($clean) === 12) {
            return '0' . substr($clean, 2);
        }
        if (str_starts_with($clean, '01') && strlen($clean) === 11) {
            return $clean;
        }
        if (str_starts_with($clean, '1') && strlen($clean) === 10) {
            return '0' . $clean;
        }
        return null;
    }

    /**
     * Trim trailing phone/contact clauses from extracted delivery addresses.
     */
    private function stripPhoneFromAddress(string $rawAddress): string
    {
        $cleaned = trim($rawAddress);
        $cleaned = (string) preg_replace('/[,\s]*(?:phone|phn|mobile|mob|contact|number|নাম্বার|নম্বর|ফোন|মোবাইল)\s*[:=\-]?\s*(?:\+?88\s*0?|0)?[0-9০-৯\s\-]{7,}.*$/iu', '', $cleaned);
        $cleaned = (string) preg_replace('/[,\s]*(?:\+?88\s*0?|0)\s*1[3-9](?:[\s\-]*[0-9০-৯]){8}.*$/iu', '', $cleaned);
        $cleaned = (string) preg_replace('/[,\s]*(?:phone|phn|mobile|mob|number|নাম্বার|নম্বর|ফোন|মোবাইল)\s*[:=\-]?\s*$/iu', '', $cleaned);
        return (string) preg_replace('/^[\s,\.\x{0964}]+|[\s,\.\x{0964}]+$/u', '', $cleaned);
    }

    /**
     * Remove trailing punctuation and filler from extracted customer name.
     */
    private function cleanExtractedName(string $rawName): string
    {
        $cleaned = (string) preg_replace('/^(?:is|হল|হলো)\s+/iu', '', trim($rawName));
        return (string) preg_replace('/^[\s,\.\x{0964}]+|[\s,\.\x{0964}]+$/u', '', $cleaned);
    }

    /**
     * Match an active AnalyticsProduct from haystack text using SKU, localized name, and distinctive tokens.
     */
    private function matchCatalogProductFromText(
        \Illuminate\Support\Collection $catalogProducts,
        string $haystackText,
        string $extractedCleanSource = ''
    ): ?\App\Models\AnalyticsProduct {
        $normalizeFn = static fn (string $s): string => str_replace(
            ["\u{09A1}\u{09BC}", "\u{09A2}\u{09BC}", "\u{09AF}\u{09BC}"],
            ["\u{09DC}", "\u{09DD}", "\u{09DF}"],
            mb_strtolower(trim($s))
        );
        $searchHaystack = $normalizeFn($haystackText);
        if ($searchHaystack === '') {
            return null;
        }
        $searchHaystackSpaced = (string) preg_replace('/[\-\/_]+/u', ' ', $searchHaystack);
        $extractedClean = trim((string) preg_replace('/^(?:[0-9০-৯]+|\b(?:one|two|a|an)\b)\s*(?:টা|টি|পিস|ta|ti|pcs|pieces?)\s*/iu', '', $normalizeFn($extractedCleanSource)));

        $bestScore = 0;
        $matched = null;
        foreach ($catalogProducts as $catItem) {
            $catName = $normalizeFn((string) $catItem->name);
            $catNameBase = trim((string) preg_replace('/\s*\([^)]*\)/u', '', $catName));
            $catNameParen = '';
            if (preg_match('/\(([^)]+)\)/u', $catName, $mParen)) {
                $catNameParen = trim($mParen[1]);
            }
            $catSku = $normalizeFn((string) ($catItem->sku ?? ''));

            $score = 0;
            if ($catSku !== '' && str_contains($searchHaystack, $catSku)) {
                $score = 100;
            } elseif (
                str_contains($searchHaystack, $catName)
                || ($catNameBase !== '' && str_contains($searchHaystack, $catNameBase))
                || ($catNameParen !== '' && (str_contains($searchHaystack, $catNameParen) || str_contains($searchHaystackSpaced, (string) preg_replace('/[\-\/_]+/u', ' ', $catNameParen))))
            ) {
                $score = 80;
            } elseif ($extractedClean !== '' && (str_contains($catName, $extractedClean) || ($catNameBase !== '' && str_contains($extractedClean, $catNameBase)))) {
                $score = 70;
            } else {
                $catTokens = preg_split('/[\s\-_,\/\(\)\[\]\{\}:;]+/u', $catName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $genericWords = ['cotton', 'silk', 'linen', 'piece', 'product', 'item', 'dress', 'কটন', 'সিল্ক'];
                foreach ($catTokens as $tok) {
                    if (mb_strlen($tok) < 3) {
                        continue;
                    }
                    if (preg_match('/(?:^|[^\p{L}\p{M}\p{N}])' . preg_quote($tok, '/') . '(?:গুলোর|গুলোতে|গুলো|গুলা|টির|টার|ের|ে|য়|র|কে|টা|টি|s|es)?(?:$|[^\p{L}\p{M}\p{N}])/ui', $searchHaystack)) {
                        $score += in_array($tok, $genericWords, true) ? 5 : 20;
                    }
                }
            }

            if ($score > $bestScore && $score >= 20) {
                $bestScore = $score;
                $matched = $catItem;
            }
        }

        return $matched;
    }

    /**
     * Detect order quantity across current turn and recent inbound conversation turns.
     */
    private function detectQuantity(string $primaryText, ?iterable $historyMessages = null, string $productName = ''): int
    {
        $bnToEn = ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'];
        // Avoid misinterpreting product style numerals like "3 piece" / "3-piece" / "3pcs suite" as order quantity
        $sanitizeProductTerms = static function (string $text) use ($bnToEn, $productName): string {
            $norm = strtr($text, $bnToEn);
            if ($productName !== '') {
                $norm = str_ireplace($productName, ' ', $norm);
                if (preg_match('/\(([^)]+)\)/u', $productName, $mParen)) {
                    $norm = str_ireplace(trim($mParen[1]), ' ', $norm);
                }
            }
            // Also strip canonical garment descriptor "3 piece" / "3-piece" / "three piece"
            return (string) preg_replace('/\b3\s*[\-\s]?\s*pieces?\b/iu', ' ', $norm);
        };

        $strongCounterPattern = '/(?:^|[^\p{L}\p{N}])([0-9]{1,3})\s*(?:টি|টা|পিস|ta|ti|pcs)(?:$|[^\p{L}\p{N}])/iu';
        $normPrimary = $sanitizeProductTerms($primaryText);
        if (preg_match($strongCounterPattern, $normPrimary, $mQty)) {
            return max(1, (int) $mQty[1]);
        }

        if ($historyMessages !== null) {
            foreach ($historyMessages as $m) {
                if (($m->direction ?? null) === 'inbound' && ! empty($m->body)) {
                    $normHist = $sanitizeProductTerms((string) $m->body);
                    if (preg_match($strongCounterPattern, $normHist, $mHistQty)) {
                        return max(1, (int) $mHistQty[1]);
                    }
                }
            }
        }

        $weakPiecePattern = '/(?:^|[^\p{L}\p{N}])([0-9]{1,3})\s*pieces?(?:$|[^\p{L}\p{N}])/iu';
        if (preg_match($weakPiecePattern, $normPrimary, $mQty)) {
            return max(1, (int) $mQty[1]);
        }
        if ($historyMessages !== null) {
            foreach ($historyMessages as $m) {
                if (($m->direction ?? null) === 'inbound' && ! empty($m->body)) {
                    $normHist = $sanitizeProductTerms((string) $m->body);
                    if (preg_match($weakPiecePattern, $normHist, $mHistQty)) {
                        return max(1, (int) $mHistQty[1]);
                    }
                }
            }
        }

        return 1;
    }

    /**
     * Resolve dynamic Dhaka vs outside-Dhaka delivery fee from the workspace's active policy text.
     */
    private function resolveDeliveryFee(Workspace $workspace, ?string $address): float
    {
        if (empty($address)) {
            return 0.0;
        }

        $policyParts = [(string) ($workspace->getCustomSalesPrompt() ?? '')];
        try {
            $faqs = $workspace->faqs()->where('is_active', true)->get(['question', 'answer']);
            foreach ($faqs as $faq) {
                $combinedFaq = $faq->question . ' ' . $faq->answer;
                if (preg_match('/(?:delivery|ডেলিভারি)/iu', $combinedFaq)) {
                    $policyParts[] = $combinedFaq;
                }
            }
        } catch (\Throwable) {}

        $bnToEn = ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'];
        $policyText = strtr(implode(' ', $policyParts), $bnToEn);
        if (trim($policyText) === '') {
            return 0.0;
        }

        $insideDhaka = 0.0;
        $outsideDhaka = 0.0;
        if (preg_match('/ঢাকার\s*(?:ভেতর|ভিতরে|ভিতর)\s*[^0-9]{0,25}([0-9]{2,4})\s*(?:টাকা|tk|taka|bdt)?/iu', $policyText, $mIn)) {
            $insideDhaka = (float) $mIn[1];
        } elseif (preg_match('/inside\s*dhaka[^0-9]{0,25}([0-9]{2,4})/iu', $policyText, $mInEn)) {
            $insideDhaka = (float) $mInEn[1];
        }

        if (preg_match('/ঢাকার\s*বাইরে[^0-9]{0,25}([0-9]{2,4})\s*(?:টাকা|tk|taka|bdt)?/iu', $policyText, $mOut)) {
            $outsideDhaka = (float) $mOut[1];
        } elseif (preg_match('/outside\s*dhaka[^0-9]{0,25}([0-9]{2,4})/iu', $policyText, $mOutEn)) {
            $outsideDhaka = (float) $mOutEn[1];
        }

        if ($insideDhaka <= 0 && $outsideDhaka <= 0) {
            return 0.0;
        }

        $addrLower = mb_strtolower($address);
        $isOutsideDistrict = (bool) preg_match('/(?:Chittagong|Chattogram|Sylhet|Khulna|Rajshahi|Barisal|Rangpur|Comilla|Cumilla|Mymensingh|Gazipur|Narayanganj|Bogura|Jessore|Jashore|Cox\'s\s*Bazar|চট্টগ্রাম|সিলেট|খুলনা|রাজশাহী|বরিশাল|রংপুর|কুমিল্লা|ময়মনসিংহ|গাজীপুর|নারায়ণগঞ্জ|বগুড়া|যশোর|কক্সবাজার)/iu', $addrLower);
        if ($isOutsideDistrict) {
            return $outsideDhaka > 0 ? $outsideDhaka : $insideDhaka;
        }

        $isDhaka = (bool) preg_match('/(?:Dhaka|Mirpur|Dhanmondi|Gulshan|Uttara|Banani|Mohakhali|Badda|Khilgaon|Motijheel|Bashundhara|Farmgate|Rampura|Mohammadpur|Malibagh|Jatrabari|Wari|ঢাকা|মিরপুর|উত্তরা|ধানমন্ডি|গুলশান|বনানী|মোহাম্মদপুর|বাড্ডা|বসুন্ধরা)/iu', $addrLower);
        if ($isDhaka && $insideDhaka > 0) {
            return $insideDhaka;
        }

        return $outsideDhaka > 0 ? $outsideDhaka : $insideDhaka;
    }
}
