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
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Handles deterministic employee/seller email action routing, two-phase confirmation resolution,
 * and structured proposal extraction for both Conversation (Simulator) and Virtual CFO turns.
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
        if (preg_match('/(?:কয়টা\s*(?:মেইল|ইমেইল)|কতগুলো\s*(?:মেইল|ইমেইল)|কত\s*গুলো\s*(?:মেইল|ইমেইল)|হেল্পলাইন|hotline|support\s*email|customer\s*care\s*email|how\s*many\s*(?:emails?|mails?)|(?:কখন|কবে|কীভাবে|কিভাবে|নিয়ম|policy).*(?:মেইল|ইমেইল|email|mail)|(?:মেইল|ইমেইল)\s*পাঠানো\s*(?:হয়|হয়েছে|হইছে)|do\s+you\s+send\s+(?:an?\s+)?(?:email|mail)|confirmation\s+email|invoice\s+email)/ui', $query)) {
            return null;
        }

        $hasNonEmailRecipient = (bool) preg_match('/(?:আজকে|কালকে|গতকালকে|পরশুকে|থেকে|এটাকে|ওটাকে|সেটাকে|পণ্য(?:টি)?কে|অর্ডার(?:টি)?কে|পার্সেল(?:টি)?কে|কাস্টমারকে|গ্রাহককে)\s*(?:পাঠাও|পাঠিয়ে|পাঠান)/ui', $query);

        if (
            (preg_match('/(?:email|mail|মেইল|ইমেইল)(?=\s|$|[.,!?;:])/ui', $query) && preg_match('/(?:পাঠাও|পাঠিয়ে|পাঠান|পাঠাব|পাঠাতে\s*চাই|send|বলো|করো|করুন)/ui', $query))
            || (! $hasNonEmailRecipient && preg_match('/(?:[a-zA-Z0-9_.\p{Bengali}]+(?:\s*(?:ভাই|ভাইয়া|ভাইয়া|স্যার|ম্যাডাম|আপু))?\s*-?\s*কে)\s*(?:(?:একটা\s*)?(?:মেইল|ইমেইল|mail|email)|পাঠাও|পাঠিয়ে|পাঠান)/ui', $query))
        ) {
            if (preg_match('/(?:সব|সকল|সকলকে|সবাইকে|all|every|everyone)\s*(?:seller|দোকানদার|কর্মচারী|স্টাফ|staff|employee|employees|user|users|মেম্বার|সদস্য)?/ui', $query)
                && preg_match('/(?:সব|সকল|সকলকে|সবাইকে|all|every|everyone)/ui', $query)
                && preg_match('/(?:seller|দোকানদার|কর্মচারী|স্টাফ|staff|employee|employees|user|users|মেম্বার|সদস্য|সবাইকে)/ui', $query)) {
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
     * Resolve Turn N+1 pending action confirmation, rejection, or expiration for Conversation flows.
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

        return $this->processPendingPayload(
            pendingAction: $pendingAction,
            query: $query,
            workspaceId: $workspaceId,
            clearCallback: fn () => $this->actionSafety->clearPendingAction($conversation),
        );
    }

    /**
     * Resolve Turn N+1 pending email confirmation for stateless Virtual CFO sessions.
     *
     * @return array{reply: string, intent: string}|null
     */
    public function resolveCfoPendingAction(User $user, string $query, int $workspaceId): ?array
    {
        $cacheKey = $this->cfoCacheKey((int) $user->id, $workspaceId);
        $pendingAction = Cache::get($cacheKey);
        if (! is_array($pendingAction)) {
            return null;
        }

        if ((int) ($pendingAction['actor_user_id'] ?? 0) !== (int) $user->id
            || (int) ($pendingAction['workspace_id'] ?? 0) !== $workspaceId) {
            return null;
        }

        return $this->processPendingPayload(
            pendingAction: $pendingAction,
            query: $query,
            workspaceId: $workspaceId,
            clearCallback: fn () => Cache::forget($cacheKey),
        );
    }

    /**
     * Shared pending-action state machine (expiry, rejection, confirmation, topic drift).
     *
     * @param array<string, mixed> $pendingAction
     * @return array{reply: string, intent: string}|null
     */
    private function processPendingPayload(
        array $pendingAction,
        string $query,
        int $workspaceId,
        callable $clearCallback,
    ): ?array {
        if ($this->actionSafety->isPendingActionExpired($pendingAction)) {
            $clearCallback();
            if ($this->actionSafety->isConfirmationIntent($query)) {
                return [
                    'reply'  => 'কনফার্মেশনের সময়সীমা পার হয়ে গেছে। অনুগ্রহ করে অনুরোধটি আবার করুন।',
                    'intent' => 'action_expired',
                ];
            }

            return null;
        }

        if ($this->actionSafety->isRejectionIntent($query)) {
            $clearCallback();

            return [
                'reply'  => 'ইমেইল পাঠানোর অনুরোধটি বাতিল করা হয়েছে। আপনার অন্য কোনো সাহায্য প্রয়োজন হলে বলুন।',
                'intent' => 'action_rejected',
            ];
        }

        if ($this->actionSafety->isConfirmationIntent($query)) {
            if (($pendingAction['action'] ?? '') === ActionSafetyService::ACTION_SEND_SELLER_EMAIL) {
                $reply = $this->dispatchConfirmedEmail($pendingAction, $workspaceId);
                $clearCallback();

                return [
                    'reply'  => $reply,
                    'intent' => 'action_executed',
                ];
            }

            return null;
        }

        // Changed topic or new request: clear stale pending confirmation cleanly
        $clearCallback();

        return null;
    }

    /**
     * Dispatch confirmed email strictly scoped to workspace + recipient type ('user' vs 'seller').
     *
     * @param array<string, mixed> $pendingAction
     */
    private function dispatchConfirmedEmail(array $pendingAction, int $workspaceId): string
    {
        $recipientId = (int) ($pendingAction['seller_id'] ?? 0);
        $recipientName = (string) ($pendingAction['seller_name'] ?? 'কর্মচারী');
        $recipientEmail = (string) ($pendingAction['recipient_email'] ?? '');
        $subject = (string) ($pendingAction['subject'] ?? '');
        $message = (string) ($pendingAction['message'] ?? '');
        $fingerprint = (string) ($pendingAction['fingerprint'] ?? '');
        $recipientType = (string) ($pendingAction['recipient_type'] ?? 'seller');

        $dispatchResult = $recipientType === 'user'
            ? $this->sellerEmailService->sendWorkspaceUserEmail(
                userId: $recipientId,
                subject: $subject,
                message: $message,
                workspaceId: $workspaceId,
                expectedFingerprint: $fingerprint,
            )
            : $this->sellerEmailService->sendSellerEmail(
                sellerId: $recipientId,
                subject: $subject,
                message: $message,
                workspaceId: $workspaceId,
                expectedFingerprint: $fingerprint,
            );

        return $dispatchResult['success']
            ? "আমি সফলভাবে {$recipientName} ({$recipientEmail})-কে ইমেইলটি পাঠিয়ে দিয়েছি।"
            : 'দুঃখিত, ইমেইলটি পাঠানো সম্ভব হয়নি (' . ($dispatchResult['message'] ?? 'ত্রুটি') . ')।';
    }

    public function executeActionRoute(Conversation $conversation, string $query, int $workspaceId, bool $usersOnly = false): string
    {
        $prepared = $this->prepareEmailProposal($query, $workspaceId, $usersOnly);
        if ($prepared['proposal'] !== null && $conversation->exists) {
            $this->actionSafety->setPendingSellerEmailAction($conversation, $prepared['proposal']);
        }

        return $prepared['reply'];
    }

    /**
     * Prepare an email confirmation proposal strictly from the workspace users table for Virtual CFO.
     */
    public function proposeCfoEmailAction(User $user, string $query, int $workspaceId): string
    {
        $prepared = $this->prepareEmailProposal($query, $workspaceId, usersOnly: true);
        if ($prepared['proposal'] !== null) {
            $proposal = $prepared['proposal'];
            $cacheKey = $this->cfoCacheKey((int) $user->id, $workspaceId);
            Cache::put($cacheKey, [
                'action'          => ActionSafetyService::ACTION_SEND_SELLER_EMAIL,
                'actor_user_id'   => (int) $user->id,
                'workspace_id'    => $workspaceId,
                'seller_id'       => $proposal->sellerId,
                'recipient_email' => $proposal->recipientEmail,
                'subject'         => $proposal->subject,
                'message'         => $proposal->message,
                'seller_name'     => $proposal->sellerName,
                'fingerprint'     => $proposal->fingerprint,
                'recipient_type'  => $proposal->recipientType,
                'created_at'      => now()->toIso8601String(),
                'expires_at'      => now()->addMinutes(ActionSafetyService::DEFAULT_EXPIRATION_MINUTES)->toIso8601String(),
                'status'          => 'awaiting_confirmation',
            ], now()->addMinutes(ActionSafetyService::DEFAULT_EXPIRATION_MINUTES));
        }

        return $prepared['reply'];
    }

    /**
     * Shared recipient lookup and proposal builder across Simulator and CFO.
     *
     * @return array{reply: string, proposal: ?SellerEmailProposal}
     */
    private function prepareEmailProposal(string $query, int $workspaceId, bool $usersOnly): array
    {
        $proposalData = $this->promptSellerEmailProposal($query);
        $reference = $proposalData['seller_reference'];
        $subject = $proposalData['subject'];
        $message = $proposalData['message'];

        $resolved = $this->sellerEmailService->resolveEmployeeOrSeller($reference, $workspaceId, $usersOnly);
        $resolvedType = (string) ($resolved['recipient_type'] ?? ($usersOnly ? 'user' : 'seller'));
        $noun = $usersOnly ? 'ইউজার/কর্মচারী' : ($resolvedType === 'user' ? 'কর্মচারী' : 'সেলার');

        $reply = match ($resolved['status']) {
            'not_found' => "দুঃখিত, এই ওয়ার্কস্পেসে '{$reference}' নামের কোনো সক্রিয় {$noun} পাওয়া যায়নি।",
            'inactive' => "দুঃখিত, {$noun}টি বর্তমানে নিষ্ক্রিয় (inactive), তাই ইমেইল পাঠানো সম্ভব নয়।",
            'missing_email' => "দুঃখিত, '{$resolved['seller']->name}'-এর প্রোফাইলে কোনো বৈধ ইমেইল ঠিকানা নেই।",
            'ambiguous' => (function () use ($resolved, $noun) {
                $names = $resolved['matches']->map(function ($s) {
                    $code = $s->getAttribute('employee_code');
                    $email = $s->getAttribute('email');
                    $suffix = ! empty($code) ? " ({$code})" : (! empty($email) ? " ({$email})" : '');

                    return $s->name . $suffix;
                })->implode(', ');

                return "একাধিক {$noun} পাওয়া গেছে: {$names}। আপনি কোন {$noun}-কে ইমেইল পাঠাতে চান দয়া করে নির্দিষ্ট করে বলুন।";
            })(),
            'resolved' => (function () use ($resolved, $subject, $message) {
                $recipient = $resolved['seller'];

                return "আমি {$recipient->name} ({$recipient->email})-কে এই মেইলটি পাঠাতে পারি:\n\nবিষয়: {$subject}\n\nবার্তা:\n{$message}\n\nমেইলটি পাঠাবো?";
            })(),
        };

        $proposal = null;
        if ($resolved['status'] === 'resolved') {
            $recipient = $resolved['seller'];
            $recipientType = (string) ($resolved['recipient_type'] ?? ($usersOnly ? 'user' : 'seller'));
            $proposal = (new SellerEmailProposal(
                sellerId: (int) $recipient->id,
                recipientEmail: (string) $recipient->email,
                subject: $subject,
                message: $message,
                sellerName: (string) $recipient->name,
                recipientType: $recipientType,
            ))->withFingerprint($workspaceId);
        }

        return [
            'reply'    => $reply,
            'proposal' => $proposal,
        ];
    }

    private function cfoCacheKey(int $userId, int $workspaceId): string
    {
        return "cfo_pending_email_u{$userId}_w{$workspaceId}";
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
        if (preg_match('/([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})/i', $query, $m)) {
            $ref = $m[1];
        } elseif (preg_match('/^([a-zA-Z0-9_.\p{Bengali}\s]+?)(?:\s*(?:ভাই|ভাইয়া|ভাইয়া|স্যার|ম্যাডাম|আপু))?(?:\s*-?\s*কে)(?=\s|$|[.,!?;:])/ui', trim($query), $m)) {
            $ref = $m[1];
        } elseif (preg_match('/([a-zA-Z0-9_.\p{Bengali}]+)(?:\s*(?:ভাই|ভাইয়া|ভাইয়া|স্যার|ম্যাডাম|আপু))?(?:\s*-?\s*কে)(?=\s|$|[.,!?;:])/ui', $query, $m)) {
            $ref = $m[1];
        } elseif (preg_match('/(?:to|মেইল করো|মেইল পাঠাও|ইমেইল পাঠাও)\s+(?:to\s+)?([a-zA-Z0-9_\-.\p{Bengali}]+)/ui', $query, $m)) {
            $ref = $m[1];
        } elseif (preg_match('/^([a-zA-Z\p{Bengali}]+)(?:\s*(?:ভাই|ভাইকে|কে|er|এর))?/ui', $query, $m)) {
            $ref = $m[1];
        }

        return [
            'seller_reference' => $ref !== '' ? trim($ref) : $query,
            'subject'          => 'Store Notification',
            'message'          => $query,
        ];
    }
}
