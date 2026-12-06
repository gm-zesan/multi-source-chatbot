<?php

declare(strict_types=1);

namespace App\AI\Orchestration;

use App\AI\DTOs\SellerEmailProposal;
use App\AI\Guards\ActionSafetyService;
use App\AI\LLM\LLMClient;
use App\AI\LLM\LLMRequest;
use App\AI\Routing\RouteType;
use App\AI\Routing\RoutingResult;
use App\Models\Conversation;
use Illuminate\Support\Facades\Log;

/**
 * Handles deterministic seller-email action routing, two-phase confirmation resolution,
 * and structured proposal extraction.
 */
class SellerActionHandler
{
    public function __construct(
        private readonly ActionSafetyService $actionSafety,
        private readonly SellerEmailService $sellerEmailService,
        private readonly LLMClient $llmClient,
    ) {}

    public function matchDeterministicActionRoute(string $query): ?RoutingResult
    {
        if (
            (preg_match('/(?:email|mail|মেইল|ইমেইল)\b/ui', $query) && preg_match('/(?:পাঠাও|পাঠিয়ে|পাঠান|send|বলো|করো)/ui', $query))
            || preg_match('/(?:[a-zA-Z\p{Bengali}]+(?:কে|-কে))\s*(?:পাঠাও|পাঠিয়ে|পাঠান|মেইল)/ui', $query)
        ) {
            if (preg_match('/(?:সব|সকল|সকলকে|all|every)\s+(?:seller|দোকানদার|কর্মচারী)/ui', $query)) {
                return new RoutingResult(
                    route: RouteType::UNCERTAIN,
                    confidence: 0.95,
                    intent: 'bulk_email_unsupported',
                    signals: ['ambiguity_type' => 'GENERAL_AMBIGUOUS'],
                    entities: [],
                    routerLatencyMs: 1.0,
                    isFallback: false,
                    securityStatus: 'allowed'
                );
            }

            return new RoutingResult(
                route: RouteType::ACTION,
                confidence: 0.95,
                intent: 'send_seller_email',
                signals: [],
                entities: [],
                routerLatencyMs: 1.0,
                isFallback: false,
                securityStatus: 'allowed'
            );
        }

        return null;
    }

    /**
     * Resolve Turn N+1 pending action confirmation, rejection, or expiration.
     *
     * @return array{reply: string, intent: string}|null
     */
    public function resolvePendingAction(Conversation $conversation, string $query, int $workspaceId): ?array
    {
        if (! $conversation->exists) {
            return null;
        }

        $pendingAction = $this->actionSafety->getPendingAction($conversation);
        if ($pendingAction === null) {
            return null;
        }

        if ($this->actionSafety->isPendingActionExpired($pendingAction)) {
            $this->actionSafety->clearPendingAction($conversation);
            if ($this->actionSafety->isConfirmationIntent($query)) {
                return [
                    'reply'  => 'কনফার্মেশনের সময়সীমা পার হয়ে গেছে। অনুগ্রহ করে অনুরোধটি আবার করুন।',
                    'intent' => 'action_expired',
                ];
            }

            return null;
        }

        if ($this->actionSafety->isRejectionIntent($query)) {
            $this->actionSafety->clearPendingAction($conversation);

            return [
                'reply'  => 'ইমেইল পাঠানোর অনুরোধটি বাতিল করা হয়েছে। আপনার অন্য কোনো সাহায্য প্রয়োজন হলে বলুন।',
                'intent' => 'action_rejected',
            ];
        }

        if ($this->actionSafety->isConfirmationIntent($query)) {
            if (($pendingAction['action'] ?? '') === ActionSafetyService::ACTION_SEND_SELLER_EMAIL) {
                $sellerName = (string) ($pendingAction['seller_name'] ?? 'সেলার');
                $recipientEmail = (string) ($pendingAction['recipient_email'] ?? '');

                $dispatchResult = $this->sellerEmailService->sendSellerEmail(
                    sellerId: (int) ($pendingAction['seller_id'] ?? 0),
                    subject: (string) ($pendingAction['subject'] ?? ''),
                    message: (string) ($pendingAction['message'] ?? ''),
                    workspaceId: $workspaceId,
                    expectedFingerprint: (string) ($pendingAction['fingerprint'] ?? ''),
                );

                $this->actionSafety->clearPendingAction($conversation);

                return [
                    'reply'  => $dispatchResult['success']
                        ? "আমি সফলভাবে {$sellerName} ({$recipientEmail})-কে ইমেইলটি পাঠিয়ে দিয়েছি।"
                        : 'দুঃখিত, ইমেইলটি পাঠানো সম্ভব হয়নি (' . ($dispatchResult['message'] ?? 'ত্রুটি') . ')।',
                    'intent' => 'action_executed',
                ];
            }

            return null;
        }

        // Changed request: discard stale pending action so new request routes cleanly
        $this->actionSafety->clearPendingAction($conversation);

        return null;
    }

    public function executeActionRoute(Conversation $conversation, string $query, int $workspaceId): string
    {
        $proposalData = $this->promptSellerEmailProposal($query);
        $reference = $proposalData['seller_reference'];
        $subject = $proposalData['subject'];
        $message = $proposalData['message'];

        $sellerResult = $this->sellerEmailService->resolveSeller($reference, $workspaceId);

        return match ($sellerResult['status']) {
            'not_found' => "দুঃখিত, '{$reference}' নামের কোনো সক্রিয় সেলার পাওয়া যায়নি।",
            'inactive' => 'দুঃখিত, সেলারটি বর্তমানে নিষ্ক্রিয় (inactive), তাই ইমেইল পাঠানো সম্ভব নয়।',
            'missing_email' => "দুঃখিত, '{$sellerResult['seller']->name}' সেলারের কোনো বৈধ ইমেইল ঠিকানা প্রোফাইলে নেই।",
            'ambiguous' => (function () use ($sellerResult) {
                $names = $sellerResult['matches']->map(fn ($s) => "{$s->name}" . (! empty($s->employee_code) ? " ({$s->employee_code})" : ''))->implode(', ');

                return "একাধিক সেলার পাওয়া গেছে: {$names}। আপনি কোন সেলারকে ইমেইল পাঠাতে চান দয়া করে নির্দিষ্ট করে বলুন।";
            })(),
            'resolved' => (function () use ($conversation, $sellerResult, $subject, $message, $workspaceId) {
                $seller = $sellerResult['seller'];
                $proposal = (new SellerEmailProposal(
                    sellerId: $seller->id,
                    recipientEmail: $seller->email,
                    subject: $subject,
                    message: $message,
                    sellerName: $seller->name,
                ))->withFingerprint($workspaceId);

                if ($conversation->exists) {
                    $this->actionSafety->setPendingSellerEmailAction($conversation, $proposal);
                }

                return "আমি {$seller->name} ({$seller->email})-কে এই মেইলটি পাঠাতে পারি:\n\nবিষয়: {$subject}\n\nবার্তা:\n{$message}\n\nমেইলটি পাঠাবো?";
            })(),
        };
    }

    /**
     * @return array{seller_reference: string, subject: string, message: string}
     */
    private function promptSellerEmailProposal(string $query): array
    {
        $systemPrompt = <<<PROMPT
You are a precise structured extraction assistant for seller email notifications.
Extract the target seller reference (name, code, or email), email subject, and email body/message from the user's request.
ONLY return a valid JSON object with the following keys:
{
  "seller_reference": "string",
  "subject": "string",
  "message": "string"
}
Rules:
- "seller_reference": Extract the seller's name, employee code, or email mention (e.g. for "Rahim ভাইকে একটা মেইল করো", seller_reference is "Rahim").
- "subject": Short, clear professional subject for the email (e.g. "Office Attendance Request" or "Payment Received Notification" or "অফিসে উপস্থিত হওয়ার অনুরোধ").
- "message": Clear, formal, professional message body to send.
- STRICT LANGUAGE CONSTRAINT: You MUST write the "subject" and "message" in either proper, formal Standard English OR proper Bengali script (বাংলা). NEVER use phonetic Banglish / romanized Bengali (e.g. NEVER write "office e ashar jonno" or "aste bolo", write "অফিসে উপস্থিতির অনুরোধ" or "Office Attendance Request"). If the request is in Banglish, translate the subject and message into clean professional English or proper Bengali script.
PROMPT;

        $request = LLMRequest::fromPrompt(
            prompt: "User Request: {$query}",
            systemPrompt: $systemPrompt,
            model: config('ai.default_model', 'deepseek-chat'),
            temperature: 0.0,
            maxTokens: 300,
        );
        $request->responseFormat = ['type' => 'json_object'];

        try {
            $response = $this->llmClient->generate($request);
            $content = $response->content;
            $jsonStart = strpos($content, '{');
            $jsonEnd = strrpos($content, '}');
            if ($jsonStart !== false && $jsonEnd !== false) {
                $content = substr($content, $jsonStart, $jsonEnd - $jsonStart + 1);
            }
            $decoded = json_decode($content, true);
            if (is_array($decoded) && ! empty($decoded['seller_reference'])) {
                return [
                    'seller_reference' => trim((string) $decoded['seller_reference']),
                    'subject'          => ! empty($decoded['subject']) ? trim((string) $decoded['subject']) : 'Store Notification',
                    'message'          => ! empty($decoded['message']) ? trim((string) $decoded['message']) : $query,
                ];
            }
        } catch (\Throwable $e) {
            Log::warning('[SellerActionHandler] LLM proposal extraction failed: ' . $e->getMessage());
        }

        $ref = '';
        if (preg_match('/(?:to|send email to|মেইল করো|মেইল পাঠাও|ইমেইল পাঠাও)\s*([a-zA-Z0-9_\-\.\@\p{Bengali}]+)/ui', $query, $m)) {
            $ref = $m[1];
        } elseif (preg_match('/^([a-zA-Z\p{Bengali}]+)(?:\s*(?:ভাই|ভাইকে|কে|er|এর))?/ui', $query, $m)) {
            $ref = $m[1];
        }

        return [
            'seller_reference' => $ref !== '' ? $ref : $query,
            'subject'          => 'Store Notification',
            'message'          => $query,
        ];
    }
}
