<?php

declare(strict_types=1);

namespace App\AI\CFO;

use App\AI\DTOs\AgentContext;
use App\AI\Context\BanglaCommerceLexicon;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Product lookup, catalog formatting, table rendering, RBAC financial denial formatting,
 * and advisory strategy generation for the Virtual CFO engine.
 */
class OwnerCfoCatalogService
{
    public function stripBanglaInflections(string $token): array
    {
        $candidates = [$token];
        foreach (BanglaCommerceLexicon::banglaInflectionSuffixes() as $suffix) {
            if (str_ends_with($token, $suffix)) {
                $stem = mb_substr($token, 0, mb_strlen($token) - mb_strlen($suffix));
                if (mb_strlen($stem) >= 3) {
                    $candidates[] = $stem;
                }
            }
        }

        return array_values(array_unique($candidates));
    }

    /**
     * Extract meaningful non-stopword product tokens from an inventory or analytics query.
     *
     * @return list<string>
     */
    public function extractProductQueryTokens(string $question): array
    {
        $qLower = BanglaCommerceLexicon::normalizeProductText($question);
        $cleaned = preg_replace('/[^\p{L}\p{M}\p{N}\s\-]/u', ' ', $qLower) ?? $qLower;
        $stopWords = BanglaCommerceLexicon::productQueryStopWords();

        return array_values(array_filter(
            preg_split('/\s+/u', trim($cleaned)) ?: [],
            fn (string $t): bool => mb_strlen($t) >= 2 && ! in_array($t, $stopWords, true) && ! preg_match('/^[\d০-৯]+$/u', $t)
        ));
    }

    /**
     * Match a specific product mentioned by name or SKU in an inventory stock query.
     *
     * @param list<string> $qTokens
     */
    public function findMentionedProduct(array $qTokens, string $question, int $workspaceId): ?\App\Models\AnalyticsProduct
    {
        if (empty($qTokens)) {
            return null;
        }

        $products = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)
            ->get(['id', 'name', 'sku', 'stock_quantity', 'unit_price', 'cost_price']);

        if ($products->isEmpty()) {
            return null;
        }

        $qLower = BanglaCommerceLexicon::normalizeProductText($question);
        $tokenCount = count($qTokens);
        $bestProduct = null;
        $bestScore = 0;

        foreach ($products as $prod) {
            $sku = BanglaCommerceLexicon::normalizeProductText((string) $prod->sku);
            if ($sku !== '' && str_contains($qLower, $sku)) {
                return $prod;
            }

            $nameWords = $this->extractProductWordIndex((string) $prod->name);
            $matchedTokens = 0;
            foreach ($qTokens as $token) {
                $tokenMatched = false;
                foreach ($this->stripBanglaInflections($token) as $candidate) {
                    $collapsed = str_replace('-', '', $candidate);
                    if (in_array($candidate, $nameWords, true) || ($collapsed !== $candidate && in_array($collapsed, $nameWords, true))) {
                        $tokenMatched = true;
                        break;
                    }
                    if (preg_match('/^[a-z0-9\-]{4,}$/i', $candidate)) {
                        foreach ($nameWords as $nw) {
                            if (preg_match('/^[a-z0-9\-]{4,}$/i', $nw) && levenshtein($candidate, $nw) === 1) {
                                $tokenMatched = true;
                                break 2;
                            }
                        }
                    }
                }
                if ($tokenMatched) {
                    $matchedTokens++;
                }
            }

            $requiredMatches = $tokenCount >= 2 ? $tokenCount : 1;
            if ($matchedTokens >= $requiredMatches && $matchedTokens > $bestScore) {
                $bestScore = $matchedTokens;
                $bestProduct = $prod;
            }
        }

        return $bestProduct;
    }

    /**
     * Build whole-word lookup index for a product name (preserving hyphenated, split, and collapsed forms).
     *
     * @return list<string>
     */
    public function extractProductWordIndex(string $productName): array
    {
        $normalized = BanglaCommerceLexicon::normalizeProductText($productName);
        $rawWords = preg_split('/[^\p{L}\p{M}\p{N}\-]+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $index = [];

        foreach ($rawWords as $word) {
            $index[] = $word;
            if (str_contains($word, '-')) {
                $index[] = str_replace('-', '', $word);
                foreach (explode('-', $word) as $part) {
                    if ($part !== '') {
                        $index[] = $part;
                    }
                }
            }
        }

        return array_values(array_unique($index));
    }

    /**
     * @param list<string> $tokens
     */
    public function buildProductNotFoundMessage(array $tokens, int $workspaceId): string
    {
        $requestedName = implode(' ', $tokens);
        $availableNames = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)
            ->orderBy('name')
            ->pluck('name')
            ->take(5)
            ->implode(', ');

        if ($availableNames !== '') {
            return "📦 **প্রোডাক্ট খুঁজে পাওয়া যায়নি:** আপনার ইনভেন্টরি ক্যাটালগে '**{$requestedName}**' নামে কোনো পণ্য পাওয়া যায়নি।\n\n- **ক্যাটালগে থাকা পণ্য:** {$availableNames}";
        }

        return "📦 **প্রোডাক্ট খুঁজে পাওয়া যায়নি:** আপনার ইনভেন্টরি ক্যাটালগে '**{$requestedName}**' নামে কোনো পণ্য পাওয়া যায়নি। এই ওয়ার্কস্পেসে এখনো কোনো প্রোডাক্ট যোগ করা হয়নি।";
    }

    /**
     * @return list<string>
     */
    public function resolveMatchedWorkspaceCategories(int $workspaceId, string $categoryFilter): array
    {
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $categoryFilter);

        return \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)
            ->where('is_active', true)
            ->where(function ($q) use ($categoryFilter, $escaped) {
                $q->where('category', $categoryFilter)
                    ->orWhere('category', 'like', "%{$escaped}%");
            })
            ->distinct()
            ->pluck('category')
            ->filter()
            ->values()
            ->all();
    }

    public function buildCatalogPriceList(int $workspaceId, ?string $categoryFilter = null): string
    {
        $baseQuery = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)
            ->where('is_active', true);

        $products = null;
        $matchedCategoryLabel = null;
        $unmatchedNotice = '';

        if ($categoryFilter !== null && $categoryFilter !== '') {
            $matchedCategories = $this->resolveMatchedWorkspaceCategories($workspaceId, $categoryFilter);
            if (! empty($matchedCategories)) {
                $products = (clone $baseQuery)
                    ->whereIn('category', $matchedCategories)
                    ->orderBy('name')
                    ->get(['name', 'sku', 'category', 'unit_price', 'stock_quantity']);
                $matchedCategoryLabel = implode(', ', $matchedCategories);
            } else {
                $unmatchedNotice = "ℹ️ **ক্যাটাগরি মেলেনি:** '{$categoryFilter}' নামে কোনো ক্যাটাগরি মেলেনি — নিচে পুরো ক্যাটালগের প্রাইস লিস্ট দেখানো হলো।\n\n";
            }
        }

        if ($products === null) {
            $products = $baseQuery->orderBy('name')->get(['name', 'sku', 'category', 'unit_price', 'stock_quantity']);
        }

        if ($products->isEmpty()) {
            return "💰 **ক্যাটালগ প্রাইস লিস্ট:** এই ওয়ার্কস্পেসে এখনো কোনো প্রোডাক্ট যোগ করা হয়নি।";
        }

        $heading = $matchedCategoryLabel !== null
            ? "💰 **{$matchedCategoryLabel} ক্যাটাগরির প্রাইস লিস্ট ({$products->count()} টি পণ্য):**\n"
            : "💰 **ক্যাটালগ প্রাইস লিস্ট ({$products->count()} টি পণ্য):**\n";

        $lines = [$unmatchedNotice . $heading];
        foreach ($products as $idx => $prod) {
            $num = $idx + 1;
            $price = number_format((float) $prod->unit_price, 2);
            $stock = (int) $prod->stock_quantity;
            $stockBadge = $stock <= 0 ? '❌ স্টক আউট' : ($stock <= 5 ? "⚠️ {$stock} টি" : "✅ {$stock} টি");
            $lines[] = "{$num}. **{$prod->name}** (`{$prod->sku}`) — **BDT {$price}** ({$stockBadge})";
        }

        return implode("\n", $lines);
    }

    public function buildCatalogTable(int $workspaceId, bool $canViewMargins, bool $requestedFinancial, ?string $categoryFilter = null): string
    {
        $baseQuery = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)
            ->where('is_active', true);

        $products = null;
        $matchedCategoryLabel = null;
        $unmatchedNotice = '';

        if ($categoryFilter !== null && $categoryFilter !== '') {
            $matchedCategories = $this->resolveMatchedWorkspaceCategories($workspaceId, $categoryFilter);
            if (! empty($matchedCategories)) {
                $products = (clone $baseQuery)
                    ->whereIn('category', $matchedCategories)
                    ->orderBy('name')
                    ->get(['name', 'sku', 'category', 'unit_price', 'cost_price', 'stock_quantity']);
                $matchedCategoryLabel = implode(', ', $matchedCategories);
            } else {
                $unmatchedNotice = "ℹ️ **ক্যাটাগরি মেলেনি:** '{$categoryFilter}' নামে কোনো ক্যাটাগরি মেলেনি — নিচে পুরো ক্যাটালগের টেবিল দেখানো হলো।\n\n";
            }
        }

        if ($products === null) {
            $products = $baseQuery->orderBy('name')->get(['name', 'sku', 'category', 'unit_price', 'cost_price', 'stock_quantity']);
        }

        if ($products->isEmpty()) {
            return "📋 **প্রোডাক্ট ক্যাটালগ টেবিল:** এই ওয়ার্কস্পেসে এখনো কোনো প্রোডাক্ট যোগ করা হয়নি।";
        }

        $heading = $matchedCategoryLabel !== null
            ? "📋 **{$matchedCategoryLabel} ক্যাটাগরির প্রোডাক্ট টেবিল ({$products->count()} টি পণ্য):**\n\n"
            : "📋 **প্রোডাক্ট ক্যাটালগ টেবিল ({$products->count()} টি পণ্য):**\n\n";

        if ($canViewMargins) {
            $table = "| # | পণ্য | SKU | ক্যাটাগরি | বিক্রয়মূল্য | ক্রয়মূল্য | ইউনিট মার্জিন | স্টক |\n"
                . "|---|---|---|---|---|---|---|---|\n";
        } else {
            $table = "| # | পণ্য | SKU | ক্যাটাগরি | বিক্রয়মূল্য | স্টক |\n"
                . "|---|---|---|---|---|---|\n";
        }

        foreach ($products as $idx => $prod) {
            $num = $idx + 1;
            $price = (float) $prod->unit_price;
            $cost = (float) ($prod->cost_price ?? 0);
            $stock = (int) $prod->stock_quantity;
            $stockText = $stock <= 0 ? '❌ 0 টি (স্টক আউট)' : ($stock <= 5 ? "⚠️ {$stock} টি" : "✅ {$stock} টি");
            $cat = $prod->category ?: 'General';

            if ($canViewMargins) {
                $margin = $price - $cost;
                $marginPct = $price > 0 ? round(($margin / $price) * 100, 1) : 0.0;
                $table .= "| {$num} | {$prod->name} | `{$prod->sku}` | {$cat} | BDT " . number_format($price, 2)
                    . ' | BDT ' . number_format($cost, 2)
                    . ' | BDT ' . number_format($margin, 2) . " ({$marginPct}%) | {$stockText} |\n";
            } else {
                $table .= "| {$num} | {$prod->name} | `{$prod->sku}` | {$cat} | BDT " . number_format($price, 2) . " | {$stockText} |\n";
            }
        }

        $rbacNote = (! $canViewMargins && $requestedFinancial)
            ? "\n\n🔒 *অনুমতি সীমিত: আপনার রোলে ক্রয়মূল্য ও মার্জিন কলাম প্রদর্শনের অনুমতি সক্রিয় নেই।*"
            : '';

        return $unmatchedNotice . $heading . trim($table) . $rbacNote;
    }

    public function resolveWorkspaceDeliveryChargeSummary(int $workspaceId): string
    {
        $distinctFees = \App\Models\WorkspaceOrder::where('workspace_id', $workspaceId)
            ->where('delivery_fee', '>', 0)
            ->distinct()
            ->orderBy('delivery_fee')
            ->pluck('delivery_fee')
            ->map(fn ($fee) => 'BDT ' . number_format((float) $fee, 2))
            ->values()
            ->all();

        if (! empty($distinctFees)) {
            return 'অর্ডার রেকর্ডে সক্রিয় ডেলিভারি চার্জ রেট: ' . implode(', ', $distinctFees);
        }

        $faq = \App\Models\FAQ::where('workspace_id', $workspaceId)
            ->where('is_active', true)
            ->where(function ($q) {
                $q->where('question', 'like', '%ডেলিভারি%')
                    ->orWhere('question', 'like', '%delivery%')
                    ->orWhere('answer', 'like', '%ডেলিভারি%')
                    ->orWhere('answer', 'like', '%delivery%');
            })
            ->first(['answer']);

        if ($faq !== null && trim((string) $faq->answer) !== '') {
            return mb_substr(trim(strip_tags((string) $faq->answer)), 0, 160);
        }

        return 'এই ওয়ার্কস্পেসে আলাদা কোনো ডেলিভারি চার্জ পলিসি এখনো রেকর্ড করা নেই।';
    }

    public function buildFinancialPermissionDeniedMessage(AgentContext $context): string
    {
        $role = $context->getUserRole();
        return "🔒 **অনুমতি সীমিত (`{$role}`):** ক্রয়মূল্য (Cost), গ্রস মার্জিন এবং লাভ-ক্ষতি সংক্রান্ত গোপনীয় আর্থিক তথ্য দেখার অনুমতি আপনার অ্যাকাউন্টে সক্রিয় নেই। আপনি পণ্যের বিক্রয়মূল্য, স্টক ও সাধারণ অর্ডার তথ্য দেখতে পারেন।";
    }

    public function isAdvisoryQuestion(string $qLower): bool
    {
        return (bool) preg_match(
            '/(?:রাখব|রাখা\s*উচিত|উচিত|বাড়ান|বাড়াব|বাড়বে|বাড়ানো|বাড়াতে|কমান|কমাব|কমাবে|কমবে|কমানোর\s*উপায়|কমানো|কমাতে|দিলে\s*কি|(?:করলে|রাখলে|হলে)\s*(?:ভালো|ভাল)|ভালো\s*হবে|কোনটা\s*ভালো|কত\s*হলে|ঠিক\s*হবে|কেমন\s*(?:হয়|হবে|হওয়া)|(?:দাম|মূল্য|price|\bdam\b)\s*(?:কমালে|বাড়ালে|komale|barale)|(?:কমালে|বাড়ালে|রাখলে|komale|barale|rakhle)\s*(?:কেমন|কী|কি|ভালো|ভাল|হবে|kemon|ki|hobe|hoy|bhalo|valo)|kemon\s*(?:hobe|hoy|howa)|thik\s*(?:hobe|ase|ache|kina)|খরচ\s*কমানো|কস্ট\s*কমানো|অপচয়\s*কমানো|cost\s*cut|reduce\s*cost|save\s*money|reduce\s*expense|বান্ডেল|বান্ডল|\bbundle\b|কম্বো|অফার\s*(?:আইডিয়া|দিলে|করলে|চালু|idea|plan)|প্ল্যান|\bplan\b|ক্যাম্পেইন|campaign|কৌশল|roadmap|আইডিয়া|idea|should|strategy|পরামর্শ|ধারণা|ফেসবুক\s*অ্যাড|facebook\s*ad|marketing|মার্কেটিং|telegram|টেলিগ্রাম|(?:whatsapp|telegram)\s*(?:না|vs|or)|\b(?:uchit|komano|komanu|komabo|komate|barano|baranu|barabo|barate|rakhbo|rakha\s*uchit|kora\s*uchit|(?:rakhle|korle|hole)\s*(?:bhalo|valo))\b)/iu',
            $qLower
        );
    }

    public function isProductPricingAdviceQuery(string $qLower): bool
    {
        return (bool) preg_match(
            '/(?:(?:দাম|মূল্য|price|\bdam\b)\s*(?:(?:কি|কী|এখন|আরও|আরো|একটু)?\s*)?(?:কমালে|বাড়ালে|কমানো|বাড়ানো|কমাতে|বাড়াতে|কমাব|বাড়াব|কত|রাখ|উচিত|komale|barale|komano|komanu|barano|baranu|komabo|barabo|komate|barate|rakhle|koto|rakha)|(?:কমালে|বাড়ালে|কমানো|বাড়ানো|রাখলে|komale|barale|komano|komanu|barano|baranu|rakhle)\s*(?:(?:কি|কী)?\s*)?(?:কেমন|কী|কি|ভালো|ভাল|ঠিক|হবে|উচিত|kemon|ki|thik|hobe|hoy|bhalo|valo))/iu',
            $qLower
        );
    }

    /**
     * @return array{card: string, advice: string}
     */
    public function formatProductFactsCard(\App\Models\AnalyticsProduct $product, bool $canViewMargins = false): array
    {
        $unitPrice = (float) $product->unit_price;
        $costPrice = (float) ($product->cost_price ?? 0);
        $stockQty = (int) $product->stock_quantity;
        $stockBadge = $stockQty <= 0 ? '❌ স্টক আউট' : ($stockQty <= 5 ? '⚠️ লো-স্টক' : '✅ পর্যাপ্ত স্টক');

        $card = "📦 **{$product->name} (SKU: {$product->sku}) — বর্তমান তথ্য:**\n"
            . "- **বিক্রয়মূল্য:** BDT " . number_format($unitPrice, 2) . "\n";

        if ($canViewMargins && $costPrice > 0 && $unitPrice > 0) {
            $unitMargin = $unitPrice - $costPrice;
            $marginPct = round(($unitMargin / $unitPrice) * 100, 1);
            $card .= "- **ক্রয়মূল্য:** BDT " . number_format($costPrice, 2)
                . " | **প্রতি ইউনিট মার্জিন:** BDT " . number_format($unitMargin, 2) . " ({$marginPct}%)\n";
            $advice = "{$product->name}-এর বর্তমান মূল্য BDT " . number_format($unitPrice, 2)
                . " এবং গ্রস মার্জিন {$marginPct}%। দাম বা স্টক পরিবর্তন করার আগে এই মার্জিন ও বর্তমান স্টক ({$stockQty} টি) বিবেচনা করে সিদ্ধান্ত নিন।";
        } else {
            $advice = "{$product->name}-এর বর্তমান মূল্য BDT " . number_format($unitPrice, 2)
                . " এবং মজুদ {$stockQty} টি। বিক্রির গতি ও স্টক পর্যালোচনা করে সিদ্ধান্ত নিন।";
        }

        $card .= "- **মজুদ পরিমাণ (Stock):** {$stockQty} টি ({$stockBadge})\n\n";

        return ['card' => $card, 'advice' => $advice];
    }

    public function buildLlmGroundedCatalogContext(int $workspaceId, ?\App\Models\AnalyticsProduct $matchedProduct, bool $canViewMargins = false): string
    {
        $products = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)
            ->orderBy('name')
            ->limit(15)
            ->get(['name', 'sku', 'category', 'unit_price', 'cost_price', 'stock_quantity']);

        if ($products->isEmpty()) {
            return '### Verified Live Database Catalog:' . "\n" . '- Active products in workspace catalog: 0 SKUs.';
        }

        $lines = ['### Verified Live Database Catalog Facts (Total Active SKUs: ' . $products->count() . '):'];
        if ($matchedProduct !== null) {
            $lines[] = '- Primary Subject Product: ' . $matchedProduct->name . ' (SKU: ' . $matchedProduct->sku . ')';
        }

        foreach ($products as $prod) {
            $price = number_format((float) $prod->unit_price, 2);
            $cost = (float) ($prod->cost_price ?? 0);
            $marginNote = '';
            if ($canViewMargins && $cost > 0 && (float) $prod->unit_price > 0) {
                $margin = (float) $prod->unit_price - $cost;
                $marginPct = round(($margin / (float) $prod->unit_price) * 100, 1);
                $marginNote = ", Cost: BDT " . number_format($cost, 2) . ", Unit Margin: BDT " . number_format($margin, 2) . " ({$marginPct}%)";
            }
            $lines[] = "- {$prod->name} (SKU: {$prod->sku}, Category: " . ($prod->category ?: 'General') . ") — Price: BDT {$price}{$marginNote}, Stock: {$prod->stock_quantity} units";
        }

        $since30 = Carbon::now('Asia/Dhaka')->subDays(29)->startOfDay()->toDateTimeString();
        $completedCnt = (int) \App\Models\AnalyticsOrder::where('workspace_id', $workspaceId)
            ->where('status', 'completed')
            ->where('order_date', '>=', $since30)
            ->count();
        $sales30d = (float) \App\Models\AnalyticsOrder::where('workspace_id', $workspaceId)
            ->where('status', 'completed')
            ->where('order_date', '>=', $since30)
            ->sum('net_amount');
        $pendingCnt = (int) \App\Models\WorkspaceOrder::where('workspace_id', $workspaceId)
            ->whereNotIn('status', ['completed', 'delivered', 'cancelled', 'refunded'])
            ->count();
        $custCnt = (int) \App\Models\AnalyticsCustomer::where('workspace_id', $workspaceId)->count();
        $deliveryPolicyNote = $this->resolveWorkspaceDeliveryChargeSummary($workspaceId);

        $lines[] = "\n### Verified 30-Day Snapshot: Completed Orders: {$completedCnt} (GMV BDT " . number_format($sales30d, 2) . "), Pending Pipeline Orders: {$pendingCnt}, Active Customers: {$custCnt}. Delivery policy: {$deliveryPolicyNote}";

        return implode("\n", $lines);
    }

    /**
     * @return array{answer: string, tools: array<string>}
     */
    public function buildGroundedAdvisoryFallback(
        string $question,
        string $qLower,
        AgentContext $context,
        ?\App\Models\AnalyticsProduct $mentionedProduct,
        bool $canViewMargins
    ): array {
        $workspaceId = $context->getWorkspaceId();
        $products = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['name', 'sku', 'unit_price', 'cost_price', 'stock_quantity']);

        $inStock = $products->filter(fn ($p) => (int) $p->stock_quantity > 0)->values();
        $outStock = $products->filter(fn ($p) => (int) $p->stock_quantity <= 0)->values();
        $outList = $outStock->pluck('name')->implode(', ') ?: 'নেই';
        $inList = $inStock->map(fn ($p) => "{$p->name} ({$p->stock_quantity} টি)")->implode(', ') ?: 'কোনোটিই নয়';

        $cardPrefix = $mentionedProduct !== null
            ? $this->formatProductFactsCard($mentionedProduct, $canViewMargins)['card']
            : '';
        $deliverySummary = $this->resolveWorkspaceDeliveryChargeSummary($workspaceId);

        if (preg_match('/(?:bundle|বান্ডেল|বান্ডল|কম্বো|offer|অফার)/iu', $qLower)) {
            $marginTip = ($canViewMargins && $products->isNotEmpty())
                ? "- **মার্জিন সুরক্ষা কৌশল:** একসাথে কম্বো অফারে সরাসরি বড় ছাড় না দিয়ে নির্দিষ্ট মিনিমাম অর্ডারে শর্তসাপেক্ষ ডেলিভারি সুবিধা ({$deliverySummary}) দিলে প্রতি পণ্যের মার্জিন বজায় থাকবে।\n"
                : '';

            return [
                'answer' => $cardPrefix
                    . "🎁 **লাইভ স্টক-ভিত্তিক বান্ডেল ও অফার আইডিয়া:**\n\n"
                    . "1. **হাতে থাকা স্টক কেন্দ্রিক বান্ডেল:** বর্তমানে ক্যাটালগে ইন-স্টক পণ্য হিসেবে **{$inList}** রয়েছে; এগুলোকে মূল আকর্ষণ করে আনুষঙ্গিক আইটেমের সাথে কম্বো/মাল্টি-প্যাক অফার সাজান।\n"
                    . "2. **প্রি-অর্ডার / রিস্টক কম্বো সতর্কতা:** বর্তমানে **{$outList}** স্টক-আউট থাকায় এগুলো দিয়ে তাৎক্ষণিক ডেলিভারি বান্ডেল তৈরি করবেন না — আগে রিস্টক নিশ্চিত করুন।\n"
                    . $marginTip
                    . "3. **হোয়াটসঅ্যাপ ও পেজ প্রমোশন:** আপনার বর্তমান পেন্ডিং ক্রেতাদের কাছে শর্ট-টাইম বান্ডেল অফার মেসেজ পাঠালে গড় অর্ডার মূল্য (AOV) বাড়বে।",
                'tools'  => ['inventory_analytics'],
            ];
        }

        if (preg_match('/(?:খরচ\s*কমানো|কস্ট\s*কমানো|অপচয়\s*কমানো|cost\s*cut|reduce\s*cost|save\s*money|reduce\s*expense)/iu', $qLower)) {
            $cogsTip = ($canViewMargins && $inStock->isNotEmpty())
                ? "- **আটকে থাকা মূলধন ছাড়করণ:** হাতে থাকা স্টক ({$inList}) দীর্ঘদিন অবিক্রিত থাকলে ডেড-স্টক হোল্ডিং কস্ট বাড়ে — ফ্ল্যাশ বান্ডেল বা কম্বো দিয়ে নগদ রূপান্তর করুন।\n"
                : "- **হাতে থাকা স্টক মুভমেন্ট:** {$inList}-কে দ্রুত বিক্রি করে ইনভেন্টরি টার্নওভার বাড়ান এবং স্টক হোল্ডিং চাপ কমান।\n";

            return [
                'answer' => $cardPrefix
                    . "💸 **ব্যবসায়িক খরচ ও অপচয় কমানোর কৌশলগত পরামর্শ:**\n\n"
                    . $cogsTip
                    . "- **ক্যান্সেলেশন ও ডেলিভারি অপচয় রোধ:** পেন্ডিং অর্ডার শিপমেন্টের আগে ফোন/মেসেজে কনফার্মেশন নিন এবং ডেলিভারি নীতি ({$deliverySummary}) স্পষ্ট রাখুন যাতে রিটার্ন চার্জ নষ্ট না হয়।\n"
                    . "- **রিস্টক-ছাড়া অ্যাড বন্ধ রাখুন:** স্টক-আউট পণ্য (**{$outList}**)-এ পেইড অ্যাড চালানো বন্ধ করে কেবল ইন-স্টক পণ্যে বিজ্ঞাপন ব্যয় সীমিত রাখুন।\n"
                    . "- **অটোমেশন ব্যবহার:** মেসেঞ্জার ও ওয়েব উইজেটে ফ্রি অটোমেশন চালু রেখে ম্যানুয়াল সাপোর্ট লোড ও পরিচালন খরচ নিয়ন্ত্রণে রাখুন।",
                'tools'  => ['inventory_analytics', 'business_overview'],
            ];
        }

        if ($mentionedProduct !== null && preg_match('/(?:দাম|মূল্য|price|\bdam\b|কমালে|বাড়ালে|কমানো|বাড়ানো|কমাতে|বাড়াতে|রাখলে|রাখব|komale|barale|komabo|barabo|rakhle|korle|komano|komanu|barano|baranu)/iu', $qLower)) {
            $stockQty = (int) $mentionedProduct->stock_quantity;
            $price = (float) $mentionedProduct->unit_price;
            $cost = (float) ($mentionedProduct->cost_price ?? 0);
            $since30 = Carbon::now('Asia/Dhaka')->subDays(29)->startOfDay()->toDateTimeString();
            $sold30d = (int) DB::table('analytics_order_items')
                ->join('analytics_orders', 'analytics_orders.id', '=', 'analytics_order_items.order_id')
                ->where('analytics_orders.workspace_id', $workspaceId)
                ->where('analytics_orders.status', 'completed')
                ->where('analytics_order_items.product_id', $mentionedProduct->id)
                ->where('analytics_orders.order_date', '>=', $since30)
                ->sum('analytics_order_items.quantity');

            $floorPrice = number_format(round($price * 0.90, -1), 0);
            $testHighPrice = number_format(round($price * 1.07, -1), 0);
            if ($canViewMargins && $cost > 0 && $price > 0) {
                $margin = $price - $cost;
                $marginPct = round(($margin / $price) * 100, 1);
                $marginLine = "- **মার্জিন ও মূল্য পরিসীমা:** বর্তমান গ্রস মার্জিন {$marginPct}% (প্রতি পিসে BDT " . number_format($margin, 2) . "; কস্ট BDT " . number_format($cost, 2) . ")। নিরাপদ ফ্লোর মূল্য আনুমানিক BDT {$floorPrice} (ডেলিভারি নীতি: {$deliverySummary}), আর চাহিদা স্থিতিশীল হলে BDT {$testHighPrice} পর্যন্ত ধাপে ধাপে প্রাইস টেস্ট করা যায়।\n";
            } else {
                $marginLine = "- **মূল্য পরিসীমা গাইডলাইন:** বর্তমান দাম BDT " . number_format($price, 2) . "-কে ভিত্তি ধরে BDT {$floorPrice} থেকে BDT {$testHighPrice}-এর মধ্যে চাহিদা যাচাই করুন ({$deliverySummary})।\n";
            }

            if ($stockQty <= 0) {
                $stockRecommendation = "- **স্টক-আউট সতর্কতা:** **{$mentionedProduct->name}** বর্তমানে স্টক-আউট (০ টি; গত ৩০ দিনে বিক্রি: {$sold30d} টি)। নতুন স্টক না এনে দাম বাড়ালে বা কমালে তাৎক্ষণিক বিক্রয় আসবে না — আগে রিস্টক নিশ্চিত করুন, তারপর ছোট ব্যাচে দাম পরীক্ষা করুন।\n";
            } elseif ($sold30d === 0) {
                $stockRecommendation = "- **ইনভেন্টরি ও বিক্রয়-গতি বিশ্লেষণ:** হাতে **{$stockQty} টি** মজুদ থাকলেও গত ৩০ দিনে সম্পন্ন বিক্রি **০ টি**। সরাসরি বড় মূল্যহ্রাস না করে বর্তমান দাম ধরে কম্বো/বান্ডেল অফার বা শর্তসাপেক্ষ ডেলিভারি সুবিধা দিয়ে আগে স্টক মুভমেন্ট বাড়ান।\n";
            } else {
                $stockRecommendation = "- **সক্রিয় স্টক ও চাহিদা:** হাতে **{$stockQty} টি** মজুদ এবং গত ৩০ দিনে **{$sold30d} টি** সম্পন্ন বিক্রি হয়েছে। নিয়মিত চাহিদা থাকায় বড় ছাড় না দিয়ে কম্বো বা সীমিত মেয়াদি অফারে গড় অর্ডার ভ্যালু (AOV) বাড়ানো লাভজনক।\n";
            }

            return [
                'answer' => $cardPrefix
                    . "💡 **মূল্য নির্ধারণ (Pricing) পরামর্শ — {$mentionedProduct->name}:**\n\n"
                    . $stockRecommendation
                    . $marginLine
                    . "- **পরীক্ষণ পদ্ধতি:** ২ সপ্তাহের সীমিত A/B টেস্টে কনভার্শন রেট, রিটার্ন ও অর্ডার ভলিউম পর্যবেক্ষণ করে চূড়ান্ত মূল্য স্থির করুন।",
                'tools'  => ['inventory_analytics', 'sales_analytics'],
            ];
        }

        if (preg_match('/(?:ঈদ|eid|ক্যাম্পেইন|campaign|প্ল্যান|plan)/iu', $qLower)) {
            $marginTip = ($canViewMargins && $products->isNotEmpty())
                ? "- **মার্জিন-ভিত্তিক অফার:** উচ্চ মার্জিন পণ্যে সরাসরি বড় ছাড় না দিয়ে কম্বো/শর্তসাপেক্ষ ফ্রি ডেলিভারি ({$deliverySummary}) দিলে মুনাফা অক্ষুণ্ণ থাকবে।\n"
                : '';

            return [
                'answer' => $cardPrefix
                    . "🎯 **ঈদ সেলস ও ক্যাম্পেইন অ্যাকশন প্ল্যান:**\n\n"
                    . "1. **স্টক প্রস্তুতি (আগে রিস্টক):** বর্তমানে **{$outList}** স্টক-আউট অবস্থায় আছে; প্রচার চালানোর আগে দ্রুত রিস্টক নিশ্চিত করুন। হাতে আছে: {$inList}।\n"
                    . "2. **হাতে থাকা স্টকে বান্ডল ও ক্লিয়ারেন্স:** ইন-স্টক পণ্যকে প্রাধান্য দিয়ে সীমিত সময়ের অফার/কম্বো চালু করুন।\n"
                    . $marginTip
                    . "3. **পেন্ডিং ও পুরনো কাস্টমার কনভার্শন:** চলমান পেন্ডিং অর্ডারগুলো দ্রুত ডেলিভারি ও কনফার্ম করুন এবং পুরনো ক্রেতাদের কাছে ফলো-আপ মেসেজ পাঠান।",
                'tools'  => ['inventory_analytics', 'sales_analytics'],
            ];
        }

        if (preg_match('/(?:telegram|টেলিগ্রাম|whatsapp|হোয়াটসঅ্যাপ|ফেইসবুক|facebook\s*ad|marketing|মার্কেটিং|অ্যাড)/iu', $qLower)) {
            return [
                'answer' => $cardPrefix
                    . "📣 **চ্যানেল ও মার্কেটিং পরামর্শ (লাইভ স্টোর অবস্থা অনুযায়ী):**\n\n"
                    . "- **স্টক সতর্কতা:** বর্তমানে ক্যাটালগে **{$inList}** বিক্রয়যোগ্য আছে এবং **{$outList}** স্টক-আউট। স্টক-আউট পণ্যগুলো রিস্টক না করে বড় আকারে পেইড অ্যাড চালালে অর্ডার ফুলফিলমেন্টে চাপ পড়তে পারে।\n"
                    . "- **অর্ডার কনভার্শন:** ফেসবুক মেসেঞ্জার ও ওয়েব উইজেটে তাৎক্ষণিক অটো-রিপ্লাই চালু রাখুন এবং ইন-স্টক আইটেমে অ্যাড ও রিমার্কেটিং ফোকাস করুন।\n"
                    . "- **চ্যানেল তুলনা:** বাংলাদেশে গ্রাহকের সাড়া পাওয়ার জন্য WhatsApp ও Facebook Messenger-এ অর্ডার কনভার্শন সাধারণত বেশি; আর Telegram দ্রুত অভ্যন্তরীণ টিম অ্যালার্ট বা নির্দিষ্ট নিশ অডিয়েন্সের জন্য কার্যকর।",
                'tools'  => ['inventory_analytics'],
            ];
        }

        $overviewAdvice = $mentionedProduct !== null
            ? $this->formatProductFactsCard($mentionedProduct, $canViewMargins)['advice']
            : "বর্তমানে **{$inList}** বিক্রয়যোগ্য আছে এবং **{$outList}** স্টক-আউট; ইন-স্টক পণ্য প্রচার ও পেন্ডিং অর্ডার দ্রুত নিষ্পত্তি করলে আয় বাড়বে।";

        return [
            'answer' => $cardPrefix
                . "💡 **কৌশলগত ব্যবসায়িক পরামর্শ:**\n\n"
                . "- {$overviewAdvice}\n"
                . "- অপ্রয়োজনীয় ডিসকাউন্ট এড়িয়ে পেন্ডিং অর্ডার দ্রুত নিষ্পত্তি ও রিপিট কাস্টমার বাড়ানোয় গুরুত্ব দিন।",
            'tools'  => ['business_overview'],
        ];
    }
}
