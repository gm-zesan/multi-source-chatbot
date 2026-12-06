<?php

declare(strict_types=1);

namespace App\AI\Orchestration;

use App\AI\DTOs\AgentContext;
use App\AI\Tools\CustomerOrderStatusTool;
use App\Models\Conversation;
use App\Services\Commerce\OrderCaptureService;
use Illuminate\Support\Facades\Log;

/**
 * Handles deterministic customer preflight fast-paths:
 * 1. Verified order status lookup and phone-number verification follow-ups.
 * 2. Conversational order auto-booking and out-of-stock protection.
 */
class CustomerOrderFastPath
{
    /**
     * @return array{route: string, intent: string, reply: string}|null
     */
    public function tryResolve(string $query, int $workspaceId, ?Conversation $conversation): ?array
    {
        if ($statusReply = $this->tryOrderStatusLookup($query, $workspaceId, $conversation)) {
            return $statusReply;
        }

        if ($conversation !== null && ($captureReply = $this->tryOrderAutoBooking($query, $conversation))) {
            return $captureReply;
        }

        return null;
    }

    /**
     * @return array{route: string, intent: string, reply: string}|null
     */
    private function tryOrderStatusLookup(string $query, int $workspaceId, ?Conversation $conversation): ?array
    {
        $statusLookup = CustomerOrderStatusTool::extractStatusLookupIntent($query, $conversation);
        if ($statusLookup === null) {
            return null;
        }

        try {
            $toolArgs = array_filter([
                'order_number' => $statusLookup['order_number'] ?? null,
                'phone'        => $statusLookup['phone'] ?? null,
            ], static fn ($v) => $v !== null && $v !== '');
            $channelSlug = $conversation?->channelAccount?->channel?->slug ?? 'website';
            $agentContext = AgentContext::forCustomer(
                workspaceId: $workspaceId,
                channel: $channelSlug,
                conversation: $conversation,
            );
            $toolRes = (new CustomerOrderStatusTool())->execute($toolArgs, $agentContext);

            return [
                'route'  => 'order_status',
                'intent' => 'customer_order_status',
                'reply'  => $toolRes->isSuccess()
                    ? (string) ($toolRes->data['report'] ?? $toolRes->data['message'] ?? 'অর্ডারের তথ্য পাওয়া গেছে।')
                    : (string) ($toolRes->error ?? 'নিরাপত্তার স্বার্থে অর্ডারের সাথে নিবন্ধিত মোবাইল নম্বরটি প্রদান করুন।'),
            ];
        } catch (\Throwable $eStatusFastPath) {
            Log::warning('[CustomerOrderFastPath] Order status fastpath bypassed safely: ' . $eStatusFastPath->getMessage());

            return null;
        }
    }

    /**
     * @return array{route: string, intent: string, reply: string}|null
     */
    private function tryOrderAutoBooking(string $query, Conversation $conversation): ?array
    {
        $convTags = is_array($conversation->ai_tags)
            ? $conversation->ai_tags
            : (json_decode((string) ($conversation->ai_tags ?? '[]'), true) ?: []);
        $hasPendingOrderPhone = in_array('needs_phone', $convTags, true);
        $hasPhoneNumber = (bool) preg_match(
            '/(?:\+?88\s*0?|0)\s*1[3-9](?:[\s\-]*\d){8}/u',
            strtr($query, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'])
        );

        $hasOrderIntent = (bool) preg_match('/(?:নিতে\s*চাই|কিনতে\s*চাই|কিনব|কিনবো|নিব|নিবো|নেব|অর্ডার\s*করব|অর্ডার\s*করতে\s*চাই|অর্ডার\s*দিতে\s*চাই|অর্ডার\s*নিব|অর্ডার\s*কনফার্ম|কনফার্ম\s*করো|কনফার্ম\s*করুন|বুকিং\s*দিন|পাঠিয়ে\s*দিন|পাঠান|order\s*korte\s*chai|order\s*korbo|confirm\s*koro|ok\s*confirm|confirm\s*order|nibo|kinbo|book\s*now|buy\s*now)/iu', $query);
        $hasExplicitStatusWords = (bool) preg_match('/(?:status|স্ট্যাটাস|অবস্থা|কবে\s*পাব|ট্র্যাক|track|tracking|কোথায়|কোথায়|পৌঁছাবে|ডেলিভারি\s*হয়েছে|ডেলিভারি\s*হয়েছে|ডেলিভারি\s*কবে|হস্তান্তর)/iu', $query);
        $hasOrderRefLookup = (bool) (
            preg_match('/\b(ORD-[0-9A-Za-z\-]+)/i', $query)
            || preg_match('/#\s*([0-9A-Za-z\-]{4,})/i', $query)
        );
        $isNotStatusInquiry = ! $hasExplicitStatusWords && ! ($hasOrderRefLookup && ! $hasOrderIntent);

        if ($isNotStatusInquiry && ! $hasPendingOrderPhone && ($hasPhoneNumber || preg_match('/(?:confirm|কনফার্ম)/iu', $query))) {
            try {
                $recentBodies = $conversation->messages()
                    ->latest('id')
                    ->take(7)
                    ->pluck('body')
                    ->filter(fn ($b) => trim((string) $b) !== trim($query))
                    ->take(6)
                    ->implode(' ');
                if (preg_match('/(?:নিতে\s*চাই|কিনতে\s*চাই|নিব|নিবো|নেব|nibo|kinbo|order\s*korte|order\s*korbo|অর্ডার\s*সম্পন্ন\s*করতে|ফোন\s*নম্বরটি\s*কি\s*শেয়ার\s*করবেন|ডেলিভারি\s*ঠিকানা)/iu', $recentBodies)
                    && ! preg_match('/(?:স্ট্যাটাস\s*যাচাই\s*করা\s*যাচ্ছে\s*না|রেজিস্টার্ড\s*ফোন|নিবন্ধিত\s*মোবাইল\s*নম্বর)/iu', $recentBodies)) {
                    $hasPendingOrderPhone = true;
                }
            } catch (\Throwable) {
            }
        }

        if (! $isNotStatusInquiry || (! $hasOrderIntent && ! ($hasPendingOrderPhone && ($hasPhoneNumber || preg_match('/(?:confirm|কনফার্ম)/iu', $query))))) {
            return null;
        }

        try {
            $orderCapture = app(OrderCaptureService::class);
            $capturedOrder = $orderCapture->extractAndCapture(
                conversation: $conversation,
                userMessage: $query,
            );

            if ($capturedOrder !== null) {
                return [
                    'route'  => 'order_capture',
                    'intent' => 'order_auto_capture',
                    'reply'  => $orderCapture->formatOrderConfirmationReply($capturedOrder),
                ];
            }

            if ($orderCapture->getLastRejectionReason() === 'out_of_stock' && $orderCapture->getLastRejectedProduct() !== null) {
                $stockOutProduct = $orderCapture->getLastRejectedProduct();

                return [
                    'route'  => 'out_of_stock',
                    'intent' => 'order_stock_guard',
                    'reply'  => "দুঃখিত, আমাদের '{$stockOutProduct->name}' পণ্যটি এই মুহূর্তে স্টক আউট রয়েছে (স্টক: ০), তাই এখনই অর্ডার কনফার্ম করা যাচ্ছে না। স্টকে এলে বা অন্য কোনো পণ্য দেখতে চাইলে আমাদের জানান।",
                ];
            }
        } catch (\Throwable $eOrderFastPath) {
            Log::warning('[CustomerOrderFastPath] Order capture fastpath bypassed safely: ' . $eOrderFastPath->getMessage());
        }

        return null;
    }
}
