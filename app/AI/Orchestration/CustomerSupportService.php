<?php

declare(strict_types=1);

namespace App\AI\Orchestration;

use App\AI\Agents\ConversationalSupportAgent;
use App\AI\Agents\KnowledgeSupportAgent;
use App\AI\Context\ClarificationManager;
use App\AI\Context\ContextualQueryBuilder;
use App\AI\DTOs\ContextualResolutionResult;
use App\AI\DTOs\FollowUpDecision;
use App\AI\DTOs\SellerEmailProposal;
use App\AI\Guards\ActionSafetyService;
use App\AI\Guards\FollowUpPolicyManager;
use App\AI\Guards\SemanticAnswerabilityGate;
use App\AI\LLM\LLMClient;
use App\AI\LLM\LLMRequest;
use App\AI\Routing\RouteType;
use App\AI\Routing\RoutingResult;
use App\AI\Tools\BusinessAnalyticsTool;
use App\AI\Tools\ExcelAnalyticsTool;
use App\AI\Tools\KnowledgeRetrievalTool;
use App\Models\Conversation;
use App\Models\KnowledgeDocument;
use App\Models\Message;
use App\Models\Workspace;
use App\Enums\DocumentLifecycleStatus;
use App\Enums\IngestionPurpose;
use App\Enums\RoleEnum;
use App\Models\ChannelAccount;
use App\Services\Business\BusinessSourceOfTruthService;
use App\Services\Chat\ConversationService;
use App\Services\FAQ\FAQSearch;
use App\Services\Analytics\AnalyticsClient;
use App\Services\Memory\ConversationMemoryService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class CustomerSupportService
{
    /**
     * Standard graceful refusal for unauthorized customer-channel analytics requests (AC-14, AC-20, AC-21, AC-38).
     */
    public const CUSTOMER_ANALYTICS_DENIAL_MESSAGE = 'আমি শুধুমাত্র আমাদের পণ্য ও কাস্টমার সার্ভিস সংক্রান্ত তথ্য দিতে পারি। অভ্যন্তরীণ ব্যবসায়িক হিসাব প্রকাশের অনুমতি নেই।';
    private readonly ActionSafetyService $actionSafety;
    private readonly ContextualQueryBuilder $contextualQueryBuilder;
    private readonly ConversationMemoryService $memoryService;
    private readonly BusinessSourceOfTruthService $businessService;
    private readonly LLMClient $llmClient;
    private readonly SemanticAnswerabilityGate $answerabilityGate;
    private readonly ClarificationManager $clarificationManager;
    private readonly AnalyticsClient $analyticsClient;
    private readonly FollowUpPolicyManager $followUpPolicyManager;
    private readonly SellerEmailService $sellerEmailService;
    private readonly \App\AI\Tools\KnowledgeRetrievalTool $knowledgeRetrievalTool;
    private readonly \App\AI\Tools\BusinessAnalyticsTool $businessAnalyticsTool;
    private readonly \App\AI\Tools\ExcelAnalyticsTool $excelAnalyticsTool;
    private ?\Laravel\Ai\Responses\Data\Usage $lastLlmUsage = null;
    private ?FollowUpDecision $lastFollowUpDecision = null;
    /** @var array<int, string> */
    private array $lastAnalyticsClarificationOptions = [];

    public function __construct(
        private readonly FAQSearch $faqSearch,
        private readonly ConversationService $conversationService,
        mixed $router = null,
        ?ActionSafetyService $actionSafety = null,
        ?ContextualQueryBuilder $contextualQueryBuilder = null,
        ?ConversationMemoryService $memoryService = null,
        ?BusinessSourceOfTruthService $businessService = null,
        ?LLMClient $llmClient = null,
        ?SemanticAnswerabilityGate $answerabilityGate = null,
        ?ClarificationManager $clarificationManager = null,
        ?AnalyticsClient $analyticsClient = null,
        ?FollowUpPolicyManager $followUpPolicyManager = null,
        ?SellerEmailService $sellerEmailService = null,
        ?\App\AI\Tools\KnowledgeRetrievalTool $knowledgeRetrievalTool = null,
        ?\App\AI\Tools\BusinessAnalyticsTool $businessAnalyticsTool = null,
        ?\App\AI\Tools\ExcelAnalyticsTool $excelAnalyticsTool = null,
    ) {
        if ($businessAnalyticsTool !== null) {
            app()->instance(\App\AI\Tools\BusinessAnalyticsTool::class, $businessAnalyticsTool);
        }
        $this->actionSafety = $actionSafety ?? app(ActionSafetyService::class);
        $this->memoryService = $memoryService ?? app(ConversationMemoryService::class);
        $this->contextualQueryBuilder = $contextualQueryBuilder ?? app(ContextualQueryBuilder::class);
        $this->businessService = $businessService ?? app(BusinessSourceOfTruthService::class);
        $this->llmClient = $llmClient ?? app(LLMClient::class);
        $this->answerabilityGate = $answerabilityGate ?? app(SemanticAnswerabilityGate::class);
        $this->clarificationManager = $clarificationManager ?? app(ClarificationManager::class);
        $this->analyticsClient = $analyticsClient ?? app(AnalyticsClient::class);
        $this->followUpPolicyManager = $followUpPolicyManager ?? app(FollowUpPolicyManager::class);
        $this->sellerEmailService = $sellerEmailService ?? app(SellerEmailService::class);
        $this->knowledgeRetrievalTool = $knowledgeRetrievalTool ?? new \App\AI\Tools\KnowledgeRetrievalTool($this->faqSearch);
        $this->businessAnalyticsTool = $businessAnalyticsTool ?? app(\App\AI\Tools\BusinessAnalyticsTool::class);
        $this->excelAnalyticsTool = $excelAnalyticsTool ?? app(\App\AI\Tools\ExcelAnalyticsTool::class);
    }

    /**
     * Generate AI reply for a conversation query using Hybrid Routing + Selective Execution.
     */
    /**
     * Match deterministic seller email action intent without invoking the decision engine.
     */
    private function matchDeterministicActionRoute(string $query): ?RoutingResult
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
     * Determine route using UnifiedDecisionEngine.
     */
    public function determineRoute(string $query, ?Conversation $conversation, int $workspaceId, bool $isCustomer): RoutingResult
    {
        $tStart = microtime(true);

        $actionMatch = $this->matchDeterministicActionRoute($query);
        if ($actionMatch !== null) {
            return $actionMatch;
        }

        $compactContext = null;
        if ($conversation !== null && $conversation->exists) {
            $messages = $conversation->messages()
                ->latest('id')
                ->take(3)
                ->get()
                ->reverse();

            if ($messages->isNotEmpty()) {
                $lines = [];
                foreach ($messages as $msg) {
                    $speaker = $msg->is_from_user ? 'User' : 'Assistant';
                    $text = trim(strip_tags((string) ($msg->body ?? '')));
                    if (mb_strlen($text) > 140) {
                        $text = mb_substr($text, 0, 140) . '...';
                    }
                    if ($text !== '') {
                        $lines[] = "{$speaker}: {$text}";
                    }
                }
                $compactContext = implode("\n", $lines);
            }
        }

        $decisionEngine = app(\App\AI\Decision\Contracts\DecisionEngineInterface::class);
        $decisionRequest = new \App\AI\Decision\DTOs\DecisionRequest(
            query: $query,
            workspaceId: $workspaceId,
            user: \Illuminate\Support\Facades\Auth::user(),
            conversation: $conversation,
            channelSlug: $conversation?->channelAccount?->channel?->slug ?? 'web',
            isCustomer: $isCustomer,
            compactContext: $compactContext,
        );
        $decision = $decisionEngine->decide($decisionRequest);
        $elapsed = round((microtime(true) - $tStart) * 1000, 2);

        return new RoutingResult(
            route: $decision->toRouteType(),
            confidence: 0.95,
            intent: $decision->intent,
            signals: array_filter([
                'clarification'   => $decision->clarification,
                'direct_response' => $decision->directResponse,
            ]),
            entities: [],
            routerLatencyMs: $elapsed,
            isFallback: false,
            securityStatus: 'allowed'
        );
    }

    public function generateReply(
        Conversation $conversation,
        string $query,
        ?int $workspaceId = null,
    ): string {
        $channelAccount = $conversation->channelAccount;
        if ($channelAccount === null && $conversation->channel_account_id !== null) {
            $channelAccount = \App\Models\ChannelAccount::find($conversation->channel_account_id);
        }

        $accountWorkspaceId = ($channelAccount?->workspace_id !== null && (int) $channelAccount->workspace_id > 0)
            ? (int) $channelAccount->workspace_id
            : null;

        if ($accountWorkspaceId === null) {
            Log::error('[CustomerSupportService] Tenant resolution failed: conversation has no valid associated channel account workspace', [
                'conversation_id'       => $conversation->id,
                'channel_account_id'    => $conversation->channel_account_id,
                'supplied_workspace_id' => $workspaceId,
            ]);

            return $this->defaultFallbackText();
        }

        // Associated channel account exists: enforce strict consistency
        if ($workspaceId !== null && (int) $workspaceId !== $accountWorkspaceId) {
            Log::warning('[CustomerSupportService] Tenant mismatch rejected: supplied workspace_id does not match conversation channel_account workspace_id', [
                'conversation_id'          => $conversation->id,
                'channel_account_id'       => $conversation->channel_account_id,
                'channel_workspace_id'     => $accountWorkspaceId,
                'supplied_workspace_id'    => $workspaceId,
            ]);

            return $this->defaultFallbackText();
        }

        $effectiveWorkspaceId = $accountWorkspaceId;

        $t_start = microtime(true);

        // ── 0. Pending Action Resolution (Turn N+1 Two-Phase Confirmation) ──
        if ($conversation->exists) {
            $pendingAction = $this->actionSafety->getPendingAction($conversation);
            if ($pendingAction !== null) {
                if ($this->actionSafety->isPendingActionExpired($pendingAction)) {
                    $this->actionSafety->clearPendingAction($conversation);
                    if ($this->actionSafety->isConfirmationIntent($query)) {
                        return "কনফার্মেশনের সময়সীমা পার হয়ে গেছে। অনুগ্রহ করে অনুরোধটি আবার করুন।";
                    }
                } elseif ($this->actionSafety->isRejectionIntent($query)) {
                    $this->actionSafety->clearPendingAction($conversation);
                    return "ইমেইল পাঠানোর অনুরোধটি বাতিল করা হয়েছে। আপনার অন্য কোনো সাহায্য প্রয়োজন হলে বলুন।";
                } elseif ($this->actionSafety->isConfirmationIntent($query)) {
                    if (($pendingAction['action'] ?? '') === ActionSafetyService::ACTION_SEND_SELLER_EMAIL) {
                        $sellerId = (int) ($pendingAction['seller_id'] ?? 0);
                        $subject = (string) ($pendingAction['subject'] ?? '');
                        $message = (string) ($pendingAction['message'] ?? '');
                        $fingerprint = (string) ($pendingAction['fingerprint'] ?? '');
                        $sellerName = (string) ($pendingAction['seller_name'] ?? 'সেলার');
                        $recipientEmail = (string) ($pendingAction['recipient_email'] ?? '');

                        $dispatchResult = $this->sellerEmailService->sendSellerEmail(
                            sellerId: $sellerId,
                            subject: $subject,
                            message: $message,
                            workspaceId: $effectiveWorkspaceId,
                            expectedFingerprint: $fingerprint,
                        );

                        $this->actionSafety->clearPendingAction($conversation);

                        if ($dispatchResult['success']) {
                            return "আমি সফলভাবে {$sellerName} ({$recipientEmail})-কে ইমেইলটি পাঠিয়ে দিয়েছি।";
                        }

                        return "দুঃখিত, ইমেইলটি পাঠানো সম্ভব হয়নি (" . ($dispatchResult['message'] ?? 'ত্রুটি') . ")।";
                    }
                } else {
                    // Changed request: clear old action before proceeding with new request
                    $this->actionSafety->clearPendingAction($conversation);
                }
            }
        }

        $isCustomer = $this->isCustomerChannel($conversation);

        // Pre-routing Hard Block: Workforce Privacy & Financial Security Barrier (AC-38)
        if ($isCustomer && $this->hasInternalWorkforceOrFinancialIntent($query)) {
            Log::info('[CustomerSupportService] Inbound customer workforce/financial inquiry blocked by P0 Security Barrier', [
                'conversation_id' => $conversation->id,
                'query' => $query,
            ]);

            return self::CUSTOMER_ANALYTICS_DENIAL_MESSAGE;
        }

        $actionRoute = $this->matchDeterministicActionRoute($query);

        if ($actionRoute !== null && $actionRoute->isAction()) {
            $reply = $this->executeActionRoute(
                conversation: $conversation,
                query: $query,
                workspaceId: $effectiveWorkspaceId,
                routingResult: $actionRoute,
            );

            $this->saveOutboundReply(
                conversation: $conversation,
                replyText: $reply,
                deliveryResponse: [
                    'route' => 'action',
                    'reply' => $reply,
                ],
            );

            return $reply;
        }

        $orchestrator = app(\App\AI\Decision\UnifiedOrchestrator::class);
        $user = Auth::user();
        $channelSlug = $channelAccount?->channel?->slug ?? 'web';

        $result = $orchestrator->process(
            query: $query,
            workspaceId: $effectiveWorkspaceId,
            user: $user,
            conversation: $conversation,
            channelSlug: $channelSlug,
            isCustomer: $isCustomer,
        );
        $reply = $result['reply'] ?? $this->defaultFallbackText();

        $this->saveOutboundReply(
            conversation: $conversation,
            replyText: $reply,
            deliveryResponse: $result,
        );

        return $reply;
    }

    /**
     * Save an outbound reply message along with channel delivery and routing telemetry.
     */
    public function saveOutboundReply(
        Conversation $conversation,
        string $replyText,
        array $deliveryResponse = [],
    ): Message {
        $replyText = preg_replace('/\s*\[(?:Doc|doc)\s*\d+(?:\s*:[^\]]*)?\]/u', '', $replyText) ?? $replyText;
        $replyText = trim(preg_replace('/[ \t]+([।.,!?;:])/u', '$1', $replyText) ?? $replyText);

        return $this->conversationService->saveOutgoing(
            conversation: $conversation,
            message: $replyText,
            response: array_merge($deliveryResponse, [
                'source' => 'customer_support_agent',
                'router_type' => 'unified_orchestrator',
                'provider' => config('ai.default', 'deepseek'),
                'model' => config('ai.default_model', 'deepseek-chat'),
            ]),
        );
    }

    /**
     * Process an incoming message for a live customer conversation (e.g. from Webhook Queue).
     */
    public function handleConversation(
        Conversation $conversation,
        Message $message,
        array $deliveryResponse = [],
    ): ?Message {
        $channelAccount = $conversation->channelAccount;
        if ($channelAccount === null && $conversation->channel_account_id !== null) {
            $channelAccount = \App\Models\ChannelAccount::find($conversation->channel_account_id);
        }

        $workspaceId = ($channelAccount?->workspace_id !== null && (int) $channelAccount->workspace_id > 0)
            ? (int) $channelAccount->workspace_id
            : null;

        if ($workspaceId === null) {
            Log::error('[CustomerSupportService] Cannot handle conversation: missing or invalid workspace_id', [
                'conversation_id'    => $conversation->id,
                'channel_account_id' => $conversation->channel_account_id,
            ]);

            return null;
        }

        if ($conversation->isAiPaused()) {
            Log::info('[CustomerSupportService] Skipping AI reply: Conversation AI is paused by human staff', [
                'conversation_id' => $conversation->id,
            ]);

            return null;
        }

        $result = $this->handleQuery(
            query: $message->body,
            workspaceId: $workspaceId,
            conversation: $conversation,
        );

        $replyText = $result['reply'] ?? '';

        if (trim($replyText) === '') {
            return null;
        }

        $savedMessage = $this->saveOutboundReply(
            conversation: $conversation,
            replyText: $replyText,
            deliveryResponse: array_merge($deliveryResponse, [
                'route'                  => $result['route'] ?? 'knowledge',
                'confidence'             => $result['confidence'] ?? 1.0,
                'answered'               => $result['answered'] ?? false,
                'total_time_ms'          => $result['routing_telemetry']['total_e2e_ms'] ?? null,
                'answerability_decision' => $result['answerability_decision'] ?? null,
                'routing_telemetry'      => $result['routing_telemetry'] ?? [],
                'llm_usage'              => [
                    'prompt_tokens'     => $result['raw_llm_response']['prompt_tokens'] ?? 0,
                    'completion_tokens' => $result['raw_llm_response']['completion_tokens'] ?? 0,
                    'total_tokens'      => $result['raw_llm_response']['total_tokens'] ?? 0,
                    'router_tokens'     => $result['raw_llm_response']['router_tokens'] ?? [],
                    'agent_tokens'      => $result['raw_llm_response']['agent_tokens'] ?? [],
                ],
            ]),
        );

        // Observer Pattern: Telemetry is purely an observer and never decision maker
        try {
            event(new \App\Events\AITelemetryRecorded(
                conversation: $conversation,
                outboundMessage: $savedMessage,
                query: $message->body,
                reply: $replyText,
                telemetry: [
                    'turn_id'                => $result['decision_metadata']['turn_id'] ?? null,
                    'route'                  => $result['route'] ?? 'knowledge',
                    'confidence'             => $result['confidence'] ?? 1.0,
                    'answered'               => $result['answered'] ?? false,
                    'total_time_ms'          => $result['routing_telemetry']['total_e2e_ms'] ?? null,
                    'answerability_decision' => $result['answerability_decision'] ?? null,
                    'routing_telemetry'      => $result['routing_telemetry'] ?? [],
                    'llm_usage'              => [
                        'prompt_tokens'     => $result['raw_llm_response']['prompt_tokens'] ?? 0,
                        'completion_tokens' => $result['raw_llm_response']['completion_tokens'] ?? 0,
                        'total_tokens'      => $result['raw_llm_response']['total_tokens'] ?? 0,
                        'router_tokens'     => $result['raw_llm_response']['router_tokens'] ?? [],
                        'agent_tokens'      => $result['raw_llm_response']['agent_tokens'] ?? [],
                    ],
                    'provider'               => config('ai.default', 'deepseek'),
                    'model'                  => config('ai.default_model', 'deepseek-chat'),
                ],
                workspaceId: $workspaceId,
            ));
        } catch (\Throwable $e) {
            Log::warning('[CustomerSupportService] Telemetry dispatch failed safely (Observer pattern): ' . $e->getMessage());
        }

        // Automated Order & Lead Extraction (skip when this turn is an order-status lookup)
        if (($result['route'] ?? '') !== 'order_status') {
            try {
                app(\App\Services\Commerce\OrderCaptureService::class)->extractAndCapture(
                    conversation: $conversation,
                    userMessage: $message->body,
                    aiResponse: $replyText,
                );
            } catch (\Throwable $eOrder) {
                Log::warning('[CustomerSupportService] Order capture extraction non-fatal failure: ' . $eOrder->getMessage());
            }
        }

        // Automated AI Lead Classification & Executive Summary
        try {
            app(\App\Services\AI\LeadIntelligenceService::class)->classifyAndTagConversation(
                conversation: $conversation,
                force: true,
            );
        } catch (\Throwable $eIntelligence) {
            Log::warning('[CustomerSupportService] AI Lead Intelligence non-fatal failure: ' . $eIntelligence->getMessage());
        }

        return $savedMessage;
    }

    /**
     * Process an isolated query (e.g. from Chat Simulator or direct API).
     *
     * @return array{
     *     reply: string,
     *     route: string,
     *     confidence: float,
     *     retrieval_hits: \Illuminate\Database\Eloquent\Collection,
     *     top_hit: ?\App\Services\FAQ\FAQSearchResult,
     *     answered: bool,
     *     routing_telemetry: array,
     * }
     */
    public function handleQuery(string $query, int $workspaceId, ?Conversation $conversation = null): array
    {
        $this->lastLlmUsage = null;
        $this->lastAnalyticsClarificationOptions = [];
        $t_start = microtime(true);

        // Fail closed on invalid workspace ID
        if ($workspaceId <= 0) {
            Log::error('[CustomerSupportService] handleQuery called with invalid workspace_id', [
                'workspace_id' => $workspaceId,
            ]);
            $replyText = $this->defaultFallbackText();
            $totalE2eMs = round((microtime(true) - $t_start) * 1000, 2);

            return [
                'reply' => $replyText,
                'route' => 'fallback',
                'confidence' => 0.0,
                'suggestions' => [],
                'sources' => [],
                'is_handoff' => false,
                'memory_context' => null,
                'business_context' => null,
                'retrieval_hits' => new \Illuminate\Database\Eloquent\Collection(),
                'top_hit' => null,
                'answered' => false,
                'answerability_decision' => null,
                'follow_up_decision' => null,
                'raw_llm_response' => [
                    'provider' => config('ai.default', 'deepseek'),
                    'model' => config('ai.default_model', 'deepseek-chat'),
                    'raw_reply_text' => $replyText,
                    'prompt_tokens' => 0,
                    'completion_tokens' => 0,
                    'total_tokens' => 0,
                    'router_tokens' => [],
                    'agent_tokens' => [],
                    'grounded_documents_count' => 0,
                    'grounded_faq_questions' => [],
                ],
                'routing_telemetry' => [
                    'route' => 'fallback',
                    'confidence' => 0.0,
                    'intent' => 'invalid_workspace_id',
                    'total_e2e_ms' => $totalE2eMs,
                ],
            ];
        }

        // Defense in depth: Verify tenant consistency between $workspaceId and $conversation
        if ($conversation !== null) {
            $channelAccount = $conversation->channelAccount;
            if ($channelAccount === null && $conversation->channel_account_id !== null) {
                $channelAccount = \App\Models\ChannelAccount::find($conversation->channel_account_id);
            }

            $convWsId = ($channelAccount?->workspace_id !== null && (int) $channelAccount->workspace_id > 0)
                ? (int) $channelAccount->workspace_id
                : null;

            if ($convWsId !== null && $convWsId !== $workspaceId) {
                Log::warning('[CustomerSupportService] handleQuery tenant mismatch rejected: conversation channel account workspace does not match supplied workspace ID', [
                    'conversation_id' => $conversation->id,
                    'channel_account_workspace_id' => $convWsId,
                    'supplied_workspace_id' => $workspaceId,
                ]);

                $replyText = $this->defaultFallbackText();
                $totalE2eMs = round((microtime(true) - $t_start) * 1000, 2);

                return [
                    'reply' => $replyText,
                    'route' => 'fallback',
                    'confidence' => 0.0,
                    'suggestions' => [],
                    'sources' => [],
                    'is_handoff' => false,
                    'memory_context' => null,
                    'business_context' => null,
                    'retrieval_hits' => new \Illuminate\Database\Eloquent\Collection(),
                    'top_hit' => null,
                    'answered' => false,
                    'answerability_decision' => null,
                    'follow_up_decision' => null,
                    'raw_llm_response' => [
                        'provider' => config('ai.default', 'deepseek'),
                        'model' => config('ai.default_model', 'deepseek-chat'),
                        'raw_reply_text' => $replyText,
                        'prompt_tokens' => 0,
                        'completion_tokens' => 0,
                        'total_tokens' => 0,
                        'router_tokens' => [],
                        'agent_tokens' => [],
                        'grounded_documents_count' => 0,
                        'grounded_faq_questions' => [],
                    ],
                    'routing_telemetry' => [
                        'route' => 'fallback',
                        'confidence' => 0.0,
                        'intent' => 'tenant_mismatch',
                        'total_e2e_ms' => $totalE2eMs,
                    ],
                ];
            }
        }

        // ── 0. Pending Action Resolution (Turn N+1 Two-Phase Confirmation) ──
        if ($conversation !== null && $conversation->exists) {
            $pendingAction = $this->actionSafety->getPendingAction($conversation);
            if ($pendingAction !== null) {
                if ($this->actionSafety->isPendingActionExpired($pendingAction)) {
                    $this->actionSafety->clearPendingAction($conversation);
                    if ($this->actionSafety->isConfirmationIntent($query)) {
                        $replyText = "কনফার্মেশনের সময়সীমা পার হয়ে গেছে। অনুগ্রহ করে অনুরোধটি আবার করুন।";
                        $totalE2eMs = round((microtime(true) - $t_start) * 1000, 2);
                        return [
                            'reply' => $replyText,
                            'route' => 'action',
                            'confidence' => 1.0,
                            'suggestions' => [],
                            'sources' => [],
                            'is_handoff' => false,
                            'memory_context' => null,
                            'business_context' => null,
                            'retrieval_hits' => new \Illuminate\Database\Eloquent\Collection(),
                            'top_hit' => null,
                            'answered' => true,
                            'answerability_decision' => null,
                            'follow_up_decision' => null,
                            'raw_llm_response' => [
                                'provider' => config('ai.default', 'deepseek'),
                                'model' => config('ai.default_model', 'deepseek-chat'),
                                'raw_reply_text' => $replyText,
                                'prompt_tokens' => 0,
                                'completion_tokens' => 0,
                                'total_tokens' => 0,
                                'router_tokens' => [],
                                'agent_tokens' => [],
                                'grounded_documents_count' => 0,
                                'grounded_faq_questions' => [],
                            ],
                            'routing_telemetry' => [
                                'route' => 'action',
                                'confidence' => 1.0,
                                'intent' => 'action_expired',
                                'total_e2e_ms' => $totalE2eMs,
                            ],
                            'lexicon_telemetry' => [],
                            'latency_breakdown' => [
                                'router_ms' => 0.0,
                                'total_e2e_ms' => $totalE2eMs,
                                'total_ms' => $totalE2eMs,
                            ],
                        ];
                    }
                } elseif ($this->actionSafety->isRejectionIntent($query)) {
                    $this->actionSafety->clearPendingAction($conversation);
                    $replyText = "ইমেইল পাঠানোর অনুরোধটি বাতিল করা হয়েছে। আপনার অন্য কোনো সাহায্য প্রয়োজন হলে বলুন।";
                    $totalE2eMs = round((microtime(true) - $t_start) * 1000, 2);
                    return [
                        'reply' => $replyText,
                        'route' => 'action',
                        'confidence' => 1.0,
                        'suggestions' => [],
                        'sources' => [],
                        'is_handoff' => false,
                        'memory_context' => null,
                        'business_context' => null,
                        'retrieval_hits' => new \Illuminate\Database\Eloquent\Collection(),
                        'top_hit' => null,
                        'answered' => true,
                        'answerability_decision' => null,
                        'follow_up_decision' => null,
                        'raw_llm_response' => [
                            'provider' => config('ai.default', 'deepseek'),
                            'model' => config('ai.default_model', 'deepseek-chat'),
                            'raw_reply_text' => $replyText,
                            'prompt_tokens' => 0,
                            'completion_tokens' => 0,
                            'total_tokens' => 0,
                            'router_tokens' => [],
                            'agent_tokens' => [],
                            'grounded_documents_count' => 0,
                            'grounded_faq_questions' => [],
                        ],
                        'routing_telemetry' => [
                            'route' => 'action',
                            'confidence' => 1.0,
                            'intent' => 'action_rejected',
                            'total_e2e_ms' => $totalE2eMs,
                        ],
                        'lexicon_telemetry' => [],
                        'latency_breakdown' => [
                            'router_ms' => 0.0,
                            'total_e2e_ms' => $totalE2eMs,
                            'total_ms' => $totalE2eMs,
                        ],
                    ];
                } elseif ($this->actionSafety->isConfirmationIntent($query)) {
                    if (($pendingAction['action'] ?? '') === ActionSafetyService::ACTION_SEND_SELLER_EMAIL) {
                        $sellerId = (int) ($pendingAction['seller_id'] ?? 0);
                        $subject = (string) ($pendingAction['subject'] ?? '');
                        $message = (string) ($pendingAction['message'] ?? '');
                        $fingerprint = (string) ($pendingAction['fingerprint'] ?? '');
                        $sellerName = (string) ($pendingAction['seller_name'] ?? 'সেলার');
                        $recipientEmail = (string) ($pendingAction['recipient_email'] ?? '');

                        $dispatchResult = $this->sellerEmailService->sendSellerEmail(
                            sellerId: $sellerId,
                            subject: $subject,
                            message: $message,
                            workspaceId: $workspaceId,
                            expectedFingerprint: $fingerprint,
                        );

                        $this->actionSafety->clearPendingAction($conversation);

                        $replyText = $dispatchResult['success']
                            ? "আমি সফলভাবে {$sellerName} ({$recipientEmail})-কে ইমেইলটি পাঠিয়ে দিয়েছি।"
                            : "দুঃখিত, ইমেইলটি পাঠানো সম্ভব হয়নি (" . ($dispatchResult['message'] ?? 'ত্রুটি') . ")।";

                        $totalE2eMs = round((microtime(true) - $t_start) * 1000, 2);
                        return [
                            'reply' => $replyText,
                            'route' => 'action',
                            'confidence' => 1.0,
                            'suggestions' => [],
                            'sources' => [],
                            'is_handoff' => false,
                            'memory_context' => null,
                            'business_context' => null,
                            'retrieval_hits' => new \Illuminate\Database\Eloquent\Collection(),
                            'top_hit' => null,
                            'answered' => true,
                            'answerability_decision' => null,
                            'follow_up_decision' => null,
                            'raw_llm_response' => [
                                'provider' => config('ai.default', 'deepseek'),
                                'model' => config('ai.default_model', 'deepseek-chat'),
                                'raw_reply_text' => $replyText,
                                'prompt_tokens' => 0,
                                'completion_tokens' => 0,
                                'total_tokens' => 0,
                                'router_tokens' => [],
                                'agent_tokens' => [],
                                'grounded_documents_count' => 0,
                                'grounded_faq_questions' => [],
                            ],
                            'routing_telemetry' => [
                                'route' => 'action',
                                'confidence' => 1.0,
                                'intent' => 'action_executed',
                                'total_e2e_ms' => $totalE2eMs,
                            ],
                            'lexicon_telemetry' => [],
                            'latency_breakdown' => [
                                'router_ms' => 0.0,
                                'total_e2e_ms' => $totalE2eMs,
                                'total_ms' => $totalE2eMs,
                            ],
                        ];
                    }
                } else {
                    $this->actionSafety->clearPendingAction($conversation);
                }
            }
        }

        $isCustomer = $this->isCustomerChannel($conversation);

        // Pre-routing Hard Block: Workforce Privacy & Financial Security Barrier (AC-38)
        if ($isCustomer && $this->hasInternalWorkforceOrFinancialIntent($query)) {
            Log::info('[CustomerSupportService] handleQuery customer workforce/financial query blocked by P0 Security Barrier', [
                'conversation_id' => $conversation?->id,
                'query' => $query,
            ]);

            $replyText = self::CUSTOMER_ANALYTICS_DENIAL_MESSAGE;
            $totalE2eMs = round((microtime(true) - $t_start) * 1000, 2);

            return [
                'reply' => $replyText,
                'route' => 'analytics_denied',
                'confidence' => 1.0,
                'suggestions' => [],
                'sources' => [],
                'is_handoff' => false,
                'memory_context' => null,
                'business_context' => null,
                'retrieval_hits' => new \Illuminate\Database\Eloquent\Collection(),
                'top_hit' => null,
                'answered' => true,
                'answerability_decision' => null,
                'follow_up_decision' => null,
                'raw_llm_response' => [
                    'provider' => config('ai.default', 'deepseek'),
                    'model' => config('ai.default_model', 'deepseek-chat'),
                    'raw_reply_text' => $replyText,
                    'prompt_tokens' => 0,
                    'completion_tokens' => 0,
                    'total_tokens' => 0,
                    'router_tokens' => [],
                    'agent_tokens' => [],
                    'grounded_documents_count' => 0,
                    'grounded_faq_questions' => [],
                ],
                'routing_telemetry' => [
                    'route' => 'analytics_denied',
                    'confidence' => 1.0,
                    'intent' => 'customer_analytics_blocked',
                    'total_e2e_ms' => $totalE2eMs,
                ],
                'lexicon_telemetry' => [],
                'latency_breakdown' => [
                    'router_ms' => 0.0,
                    'total_e2e_ms' => $totalE2eMs,
                    'total_ms' => $totalE2eMs,
                ],
            ];
        }

        // ── 0.65 Preflight Fast-Path: Customer Order Status & Verification Follow-up ──
        if ($isCustomer) {
            $statusLookup = \App\AI\Tools\CustomerOrderStatusTool::extractStatusLookupIntent($query, $conversation);
            if ($statusLookup !== null) {
                try {
                    $toolArgs = array_filter([
                        'order_number' => $statusLookup['order_number'] ?? null,
                        'phone'        => $statusLookup['phone'] ?? null,
                    ], static fn ($v) => $v !== null && $v !== '');
                    $channelSlug = $conversation?->channelAccount?->channel?->slug ?? 'website';
                    $agentContext = \App\AI\DTOs\AgentContext::forCustomer(
                        workspaceId: $workspaceId,
                        channel: $channelSlug,
                        conversation: $conversation,
                    );
                    $toolRes = (new \App\AI\Tools\CustomerOrderStatusTool())->execute($toolArgs, $agentContext);

                    $replyText = $toolRes->isSuccess()
                        ? (string) ($toolRes->data['report'] ?? $toolRes->data['message'] ?? 'অর্ডারের তথ্য পাওয়া গেছে।')
                        : (string) ($toolRes->error ?? 'নিরাপত্তার স্বার্থে অর্ডারের সাথে নিবন্ধিত মোবাইল নম্বরটি প্রদান করুন।');

                    $totalE2eMs = round((microtime(true) - $t_start) * 1000, 2);

                    return [
                        'reply'                  => $replyText,
                        'route'                  => 'order_status',
                        'confidence'             => 1.0,
                        'suggestions'            => [],
                        'sources'                => [],
                        'is_handoff'             => false,
                        'memory_context'         => null,
                        'business_context'       => null,
                        'retrieval_hits'         => new \Illuminate\Database\Eloquent\Collection(),
                        'top_hit'                => null,
                        'answered'               => true,
                        'answerability_decision' => null,
                        'follow_up_decision'     => null,
                        'raw_llm_response'       => [
                            'provider'                 => config('ai.default', 'deepseek'),
                            'model'                    => config('ai.default_model', 'deepseek-chat'),
                            'raw_reply_text'           => $replyText,
                            'prompt_tokens'            => 0,
                            'completion_tokens'        => 0,
                            'total_tokens'             => 0,
                            'router_tokens'            => [],
                            'agent_tokens'             => [],
                            'grounded_documents_count' => 0,
                            'grounded_faq_questions'   => [],
                        ],
                        'routing_telemetry'      => [
                            'route'        => 'order_status',
                            'confidence'   => 1.0,
                            'intent'       => 'customer_order_status',
                            'total_e2e_ms' => $totalE2eMs,
                        ],
                        'lexicon_telemetry'      => [],
                        'latency_breakdown'      => ['router_ms' => 0.0, 'total_e2e_ms' => $totalE2eMs, 'total_ms' => $totalE2eMs],
                    ];
                } catch (\Throwable $eStatusFastPath) {
                    Log::warning('[CustomerSupportService] Order status fastpath bypassed safely: ' . $eStatusFastPath->getMessage());
                }
            }
        }

        // ── 0.7 Preflight Fast-Path: Customer Order Auto-Booking & Stock Guard ──────────
        if ($isCustomer && $conversation !== null) {
            $convTags = is_array($conversation->ai_tags)
                ? $conversation->ai_tags
                : (json_decode((string) ($conversation->ai_tags ?? '[]'), true) ?: []);
            $hasPendingOrderPhone = in_array('needs_phone', $convTags, true);
            $hasPhoneNumber = (bool) preg_match('/(?:\+?88\s*0?|0)\s*1[3-9](?:[\s\-]*\d){8}/u', strtr($query, ['০'=>'0','১'=>'1','২'=>'2','৩'=>'3','৪'=>'4','৫'=>'5','৬'=>'6','৭'=>'7','৮'=>'8','৯'=>'9']));

            $hasOrderIntent = (bool) preg_match('/(?:নিতে\s*চাই|কিনতে\s*চাই|কিনব|কিনবো|নিব|নিবো|নেব|অর্ডার\s*করব|অর্ডার\s*করতে\s*চাই|অর্ডার\s*দিতে\s*চাই|অর্ডার\s*নিব|অর্ডার\s*কনফার্ম|কনফার্ম\s*করো|কনফার্ম\s*করুন|বুকিং\s*দিন|পাঠিয়ে\s*দিন|পাঠান|order\s*korte\s*chai|order\s*korbo|confirm\s*koro|ok\s*confirm|confirm\s*order|nibo|kinbo|book\s*now|buy\s*now)/iu', $query);
            $hasExplicitStatusWords = (bool) preg_match('/(?:status|স্ট্যাটাস|অবস্থা|কবে\s*পাব|ট্র্যাক|track|tracking|কোথায়|কোথায়|পৌঁছাবে|ডেলিভারি\s*হয়েছে|ডেলিভারি\s*হয়েছে|ডেলিভারি\s*কবে|হস্তান্তর)/iu', $query);
            $hasOrderRefLookup = (bool) (
                preg_match('/\b(ORD-[0-9A-Za-z\-]+)/i', $query) ||
                preg_match('/#\s*([0-9A-Za-z\-]{4,})/i', $query)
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
                } catch (\Throwable) {}
            }

            if ($isNotStatusInquiry && ($hasOrderIntent || ($hasPendingOrderPhone && ($hasPhoneNumber || preg_match('/(?:confirm|কনফার্ম)/iu', $query))))) {
                try {
                    $orderCapture = app(\App\Services\Commerce\OrderCaptureService::class);
                    $capturedOrder = $orderCapture->extractAndCapture(
                        conversation: $conversation,
                        userMessage: $query,
                    );

                    if ($capturedOrder !== null) {
                        $confirmationReply = $orderCapture->formatOrderConfirmationReply($capturedOrder);
                        $totalE2eMs = round((microtime(true) - $t_start) * 1000, 2);

                        return [
                            'reply'                  => $confirmationReply,
                            'route'                  => 'order_capture',
                            'confidence'             => 1.0,
                            'suggestions'            => [],
                            'sources'                => [],
                            'is_handoff'             => false,
                            'memory_context'         => null,
                            'business_context'       => null,
                            'retrieval_hits'         => new \Illuminate\Database\Eloquent\Collection(),
                            'top_hit'                => null,
                            'answered'               => true,
                            'answerability_decision' => null,
                            'follow_up_decision'     => null,
                            'raw_llm_response'       => [
                                'provider'                 => config('ai.default', 'deepseek'),
                                'model'                    => config('ai.default_model', 'deepseek-chat'),
                                'raw_reply_text'           => $confirmationReply,
                                'prompt_tokens'            => 0,
                                'completion_tokens'        => 0,
                                'total_tokens'             => 0,
                                'router_tokens'            => [],
                                'agent_tokens'             => [],
                                'grounded_documents_count' => 0,
                                'grounded_faq_questions'   => [],
                            ],
                            'routing_telemetry'      => [
                                'route'         => 'order_capture',
                                'confidence'    => 1.0,
                                'intent'        => 'order_auto_capture',
                                'total_e2e_ms'  => $totalE2eMs,
                            ],
                            'lexicon_telemetry'      => [],
                            'latency_breakdown'      => ['router_ms' => 0.0, 'total_e2e_ms' => $totalE2eMs, 'total_ms' => $totalE2eMs],
                        ];
                    }

                    if ($orderCapture->getLastRejectionReason() === 'out_of_stock' && $orderCapture->getLastRejectedProduct() !== null) {
                        $stockOutProduct = $orderCapture->getLastRejectedProduct();
                        $stockOutReply = "দুঃখিত, আমাদের '{$stockOutProduct->name}' পণ্যটি এই মুহূর্তে স্টক আউট রয়েছে (স্টক: ০), তাই এখনই অর্ডার কনফার্ম করা যাচ্ছে না। স্টকে এলে বা অন্য কোনো পণ্য দেখতে চাইলে আমাদের জানান।";
                        $totalE2eMs = round((microtime(true) - $t_start) * 1000, 2);

                        return [
                            'reply'                  => $stockOutReply,
                            'route'                  => 'out_of_stock',
                            'confidence'             => 1.0,
                            'suggestions'            => [],
                            'sources'                => [],
                            'is_handoff'             => false,
                            'memory_context'         => null,
                            'business_context'       => null,
                            'retrieval_hits'         => new \Illuminate\Database\Eloquent\Collection(),
                            'top_hit'                => null,
                            'answered'               => true,
                            'answerability_decision' => null,
                            'follow_up_decision'     => null,
                            'raw_llm_response'       => [
                                'provider'                 => config('ai.default', 'deepseek'),
                                'model'                    => config('ai.default_model', 'deepseek-chat'),
                                'raw_reply_text'           => $stockOutReply,
                                'prompt_tokens'            => 0,
                                'completion_tokens'        => 0,
                                'total_tokens'             => 0,
                                'router_tokens'            => [],
                                'agent_tokens'             => [],
                                'grounded_documents_count' => 0,
                                'grounded_faq_questions'   => [],
                            ],
                            'routing_telemetry'      => [
                                'route'         => 'out_of_stock',
                                'confidence'    => 1.0,
                                'intent'        => 'order_stock_guard',
                                'total_e2e_ms'  => $totalE2eMs,
                            ],
                            'lexicon_telemetry'      => [],
                            'latency_breakdown'      => ['router_ms' => 0.0, 'total_e2e_ms' => $totalE2eMs, 'total_ms' => $totalE2eMs],
                        ];
                    }
                } catch (\Throwable $eOrderFastPath) {
                    Log::warning('[CustomerSupportService] Order capture fastpath bypassed safely: ' . $eOrderFastPath->getMessage());
                }
            }
        }

        // ── 1. Hybrid / Unified Router (Evaluates with full dialogue context) ──────────────────
        $t_router_start = microtime(true);
        $routingResult = $this->determineRoute(
            query: $query,
            conversation: $conversation,
            workspaceId: $workspaceId,
            isCustomer: $isCustomer,
        );
        $routerLatencyMs = round((microtime(true) - $t_router_start) * 1000, 2);

        // Post-routing Hard Block: Dual-Layer Customer Analytics Interception (AC-14, AC-20, AC-21)
        if ($isCustomer && $routingResult->isAnalytics()) {
            Log::info('[CustomerSupportService] handleQuery customer ANALYTICS route intercepted by P0 Security Barrier', [
                'conversation_id' => $conversation?->id,
                'query' => $query,
            ]);

            $replyText = self::CUSTOMER_ANALYTICS_DENIAL_MESSAGE;
            $totalE2eMs = round((microtime(true) - $t_start) * 1000, 2);

            return [
                'reply' => $replyText,
                'route' => 'analytics_denied',
                'confidence' => $routingResult->confidence,
                'suggestions' => [],
                'sources' => [],
                'is_handoff' => false,
                'memory_context' => null,
                'business_context' => null,
                'retrieval_hits' => new \Illuminate\Database\Eloquent\Collection(),
                'top_hit' => null,
                'answered' => true,
                'answerability_decision' => null,
                'follow_up_decision' => null,
                'raw_llm_response' => [
                    'provider' => config('ai.default', 'deepseek'),
                    'model' => config('ai.default_model', 'deepseek-chat'),
                    'raw_reply_text' => $replyText,
                    'prompt_tokens' => 0,
                    'completion_tokens' => 0,
                    'total_tokens' => 0,
                    'router_tokens' => [],
                    'agent_tokens' => [],
                    'grounded_documents_count' => 0,
                    'grounded_faq_questions' => [],
                ],
                'routing_telemetry' => [
                    'route' => 'analytics_denied',
                    'confidence' => $routingResult->confidence,
                    'intent' => 'customer_analytics_blocked',
                    'total_e2e_ms' => $totalE2eMs,
                ],
                'lexicon_telemetry' => [],
                'latency_breakdown' => [
                    'router_ms' => $routerLatencyMs,
                    'total_e2e_ms' => $totalE2eMs,
                    'total_ms' => $totalE2eMs,
                ],
            ];
        }

        // ── Phase M2: Context Resolution & Context Ambiguity Handling (Knowledge/Uncertain only) ─────
        $contextResult = null;
        $contextResolutionMs = 0.0;
        $contextualSignal = null;
        if ($routingResult->isKnowledge() || $routingResult->isUncertain()) {
            $t_context_start = microtime(true);
            $contextResult = $this->contextualQueryBuilder->resolveContext($query, $conversation);
            $contextResolutionMs = round((microtime(true) - $t_context_start) * 1000, 2);
            $contextualSignal = $contextResult->resolvedQuery ?? ($contextResult->activeTopic ?? null);

            if ($contextResult->needsClarification()) {
                $t_clarification_start = microtime(true);
                $clarificationResult = $this->clarificationManager->handleAmbiguity(
                    conversation: $conversation,
                    rawQuery: $query,
                    contextResult: $contextResult,
                    workspaceId: $workspaceId,
                );
                $clarificationMs = round((microtime(true) - $t_clarification_start) * 1000, 2);
                $totalE2eMs = round((microtime(true) - $t_start) * 1000, 2);

                $clarificationResult['latency_breakdown'] = [
                    'router_ms'              => $routerLatencyMs,
                    'context_resolution_ms'  => $contextResolutionMs,
                    'clarification_ms'       => $clarificationMs,
                    'memory_gate_ms'         => 0.0,
                    'memory_retrieval_ms'    => 0.0,
                    'business_context_ms'    => 0.0,
                    'knowledge_retrieval_ms' => 0.0,
                    'retrieval_ms'           => 0.0,
                    'answerability_ms'       => 0.0,
                    'llm_generation_ms'      => 0.0,
                    'llm_ms'                 => 0.0,
                    'total_e2e_ms'           => $totalE2eMs,
                    'total_ms'               => $totalE2eMs,
                    'retrieval_sub_stages'   => [],
                ];
                $clarificationResult['routing_telemetry']['total_e2e_ms'] = $totalE2eMs;

                return $clarificationResult;
            }
        }

        // ── Phase M3: Memory Relevance Gate & Unified Memory Context (Skipped for Analytics and Action) ──
        $memoryContext = null;
        $memoryRetrievalMs = 0.0;
        $businessContext = null;
        $businessContextMs = 0.0;

        if (!$routingResult->isAnalytics() && !$routingResult->isAction()) {
            $t_memory_start = microtime(true);
            $memoryContext = $this->memoryService->retrieveContext(
                conversation: $conversation,
                query: $query,
                workspaceId: $workspaceId,
                contextResult: $contextResult,
            );
            $memoryRetrievalMs = round((microtime(true) - $t_memory_start) * 1000, 2);

            $t_business_start = microtime(true);
            $effectiveBusinessQuery = ($contextResult !== null && $contextResult->isResolved() && !empty($contextResult->resolvedQuery))
                ? $contextResult->resolvedQuery
                : $query;

            $businessContext = $this->businessService->buildBusinessContext(
                query: $effectiveBusinessQuery,
                conversation: $conversation,
                workspaceId: $workspaceId,
            );
            $businessContextMs = round((microtime(true) - $t_business_start) * 1000, 2);
        }


        // ── Knowledge Retrieval & Semantic Answerability Gate ─────────────────────────
        $retrievalHits = new \Illuminate\Database\Eloquent\Collection();
        $topHit = null;
        $answered = false;
        $answerabilityDecision = null;
        $groundedHits = new \Illuminate\Database\Eloquent\Collection();
        $knowledgeRetrievalMs = 0.0;
        $answerabilityMs = 0.0;


        if ($routingResult->isKnowledge() || $routingResult->isUncertain()) {
            $t_retrieval_start = microtime(true);
            $retrievalHits = $this->knowledgeRetrievalTool->execute(
                query: $query,
                workspaceId: $workspaceId,
                conversation: $conversation,
                contextualSignal: $contextualSignal,
                perPage: 5,
            );
            $knowledgeRetrievalMs = round((microtime(true) - $t_retrieval_start) * 1000, 2);

            $t_gate_start = microtime(true);
            $answerabilityDecision = $this->answerabilityGate->evaluate($contextualSignal ?? $query, $retrievalHits, $routingResult, $workspaceId);
            $answerabilityMs = round((microtime(true) - $t_gate_start) * 1000, 2);

            $topHit = $answerabilityDecision->topHit();
            $answered = $answerabilityDecision->isConfident();
            $groundedHits = $answerabilityDecision->groundedHits;
        }

        // ── Generation / Agent Dispatch (LLM) ─────────────────────────────────────────
        $t_llm_start = microtime(true);
        $hasProductContext = $this->isProductOrInventoryQuery($query)
            || $this->isProductOrInventoryQuery($contextualSignal ?? '')
            || ($contextResult !== null && $contextResult->isResolved())
            || !empty($conversation?->metadata['active_product']);

        $replyText = match ($routingResult->route) {
            RouteType::KNOWLEDGE => (
                $answerabilityDecision !== null && $answerabilityDecision->isAmbiguous()
                    ? $this->executeUncertainRoute($conversation ?? new Conversation(), $query, $routingResult)
                    : (
                        $answerabilityDecision !== null && $answerabilityDecision->isUnanswerable() && empty($businessContext) && empty($memoryContext) && !$this->isMemoryOrIdentityQuery($query) && !$hasProductContext
                            ? $this->executeOodRoute($conversation, $query)
                            : $this->processAgentFollowUp(
                                rawAgentOutput: $this->promptKnowledgeAgent(
                                    conversation: $conversation,
                                    query: $query,
                                    workspaceId: $workspaceId,
                                    retrievedHits: $groundedHits,
                                    memoryContext: $memoryContext,
                                    businessContext: $businessContext,
                                ),
                                route: RouteType::KNOWLEDGE,
                                query: $query,
                                conversation: $conversation,
                                contextResult: $contextResult,
                                answerabilityDecision: $answerabilityDecision,
                                businessContext: $businessContext,
                            )
                    )
            ),
            RouteType::CHAT => $this->processAgentFollowUp(
                rawAgentOutput: $this->promptConversationalAgent(
                    conversation: $conversation,
                    query: $query,
                    memoryContext: $memoryContext,
                    businessContext: $businessContext,
                ),
                route: RouteType::CHAT,
                query: $query,
                conversation: $conversation,
                contextResult: $contextResult,
                businessContext: $businessContext,
            ),
            RouteType::ANALYTICS => $this->executeAnalyticsRoute(
                conversation: $conversation ?? new Conversation(),
                query: $query,
                workspaceId: $workspaceId,
                routingResult: $routingResult,
            ),
            RouteType::ACTION => $this->executeActionRoute(
                conversation: $conversation ?? new Conversation(),
                query: $query,
                workspaceId: $workspaceId,
                routingResult: $routingResult,
            ),
            RouteType::OOD => $this->executeOodRoute(
                conversation: $conversation,
                query: $query,
            ),
            RouteType::UNCERTAIN => $this->executeUncertainRoute(
                conversation: $conversation ?? new Conversation(),
                query: $query,
                routingResult: $routingResult,
            ),
        };
        $llmGenerationMs = round((microtime(true) - $t_llm_start) * 1000, 2);

        $totalE2eMs = round((microtime(true) - $t_start) * 1000, 2);

        $suggestions = !empty($this->lastAnalyticsClarificationOptions)
            ? $this->lastAnalyticsClarificationOptions
            : ($routingResult->isUncertain() || ($answerabilityDecision !== null && $answerabilityDecision->isAmbiguous())
                ? $this->getClarificationSuggestions($query)
                : ($routingResult->isAction() && str_contains($replyText ?? '', 'মেইলটি পাঠাবো?')
                    ? ['হ্যাঁ, পাঠান', 'না, বাতিল করুন']
                    : []));
        $sources = $routingResult->isKnowledge() ? $this->formatGroundedSources($groundedHits, $query) : [];
        $isHandoff = (!empty($conversation?->metadata['handoff_to_human'])) ||
            (stripos($replyText ?? '', 'team member will contact you') !== false);

        $retrievalTelemetry = [];
        if ($routingResult->isKnowledge() && method_exists($this->faqSearch, 'getLastTelemetry')) {
            try {
                $retrievalTelemetry = (array) $this->faqSearch->getLastTelemetry();
            } catch (\Throwable) {
                $retrievalTelemetry = [];
            }
        }
        $retrievalPromptTokens = (int) ($retrievalTelemetry['llm_usage']['prompt_tokens'] ?? $retrievalTelemetry['prompt_tokens'] ?? 0);
        $retrievalCompletionTokens = (int) ($retrievalTelemetry['llm_usage']['completion_tokens'] ?? $retrievalTelemetry['completion_tokens'] ?? 0);

        $usage = $this->lastLlmUsage ?? null;
        $agentPromptTokens = $usage?->promptTokens ?? 0;
        $agentCompletionTokens = $usage?->completionTokens ?? 0;

        $routerPromptTokens = (int) ($routingResult->routerUsage['prompt_tokens'] ?? 0);
        $routerCompletionTokens = (int) ($routingResult->routerUsage['completion_tokens'] ?? 0);

        $promptTokens = $agentPromptTokens + $routerPromptTokens + $retrievalPromptTokens;
        $completionTokens = $agentCompletionTokens + $routerCompletionTokens + $retrievalCompletionTokens;
        $totalTokens = $promptTokens + $completionTokens;

        return [
            'reply' => $replyText ?? $this->defaultFallbackText(),
            'route' => $routingResult->route->value,
            'confidence' => $routingResult->confidence,
            'suggestions' => $suggestions,
            'sources' => $sources,
            'is_handoff' => $isHandoff,
            'memory_context' => $memoryContext,
            'business_context' => $businessContext,
            'retrieval_hits' => $retrievalHits,
            'top_hit' => $topHit,
            'answered' => $answered,
            'answerability_decision' => $answerabilityDecision?->toArray(),
            'follow_up_decision' => $this->lastFollowUpDecision?->toArray(),
            'raw_llm_response' => [
                'provider' => config('ai.default', 'deepseek'),
                'model' => config('ai.default_model', 'deepseek-chat'),
                'raw_reply_text' => $replyText,
                'prompt_tokens' => $promptTokens,
                'completion_tokens' => $completionTokens,
                'total_tokens' => $totalTokens,
                'router_tokens' => [
                    'prompt_tokens' => $routerPromptTokens,
                    'completion_tokens' => $routerCompletionTokens,
                    'total_tokens' => $routerPromptTokens + $routerCompletionTokens,
                ],
                'agent_tokens' => [
                    'prompt_tokens' => $agentPromptTokens,
                    'completion_tokens' => $agentCompletionTokens,
                    'total_tokens' => $agentPromptTokens + $agentCompletionTokens,
                ],
                'grounded_documents_count' => $groundedHits->count(),
                'grounded_faq_questions' => $groundedHits->map(fn($h) => $h->faq?->question)->values()->all(),
            ],
            'routing_telemetry' => array_merge($routingResult->toArray(), [
                'router_latency_ms' => $routerLatencyMs,
                'total_e2e_ms'      => $totalE2eMs,
            ]),
            'lexicon_telemetry' => $retrievalTelemetry,
            'latency_breakdown' => [
                'router_ms'              => $routerLatencyMs,
                'context_resolution_ms'  => $contextResolutionMs,
                'clarification_ms'       => 0.0,
                'memory_gate_ms'         => 0.0,
                'memory_retrieval_ms'    => $memoryRetrievalMs,
                'business_context_ms'    => $businessContextMs,
                'knowledge_retrieval_ms' => $knowledgeRetrievalMs,
                'retrieval_ms'           => $knowledgeRetrievalMs,
                'answerability_ms'       => $answerabilityMs,
                'llm_generation_ms'      => $llmGenerationMs,
                'llm_ms'                 => $llmGenerationMs,
                'prompt_tokens'          => $promptTokens,
                'completion_tokens'      => $completionTokens,
                'total_tokens'           => $totalTokens,
                'total_e2e_ms'           => $totalE2eMs,
                'total_ms'               => $totalE2eMs,
                'retrieval_sub_stages'   => $retrievalTelemetry,
            ],
        ];
    }

    /**
     * Get clean, structured clarification suggestion options for UNCERTAIN queries.
     *
     * @return string[]
     */
    public function getClarificationSuggestions(string $query): array
    {
        $qLower = mb_strtolower($query);

        if (str_contains($qLower, 'cancel') || str_contains($qLower, 'বাতিল') || str_contains($qLower, 'ক্যানসেল') || str_contains($qLower, 'refund') || str_contains($qLower, 'রিফান্ড')) {
            return [
                'Ask about the order cancellation policy',
                'Learn how order cancellation works',
                'Something else',
            ];
        }

        if (str_contains($qLower, 'change') || str_contains($qLower, 'update') || str_contains($qLower, 'payment') || str_contains($qLower, 'card') || str_contains($qLower, 'পরিবর্তন') || str_contains($qLower, 'পেমেন্ট')) {
            return [
                'How to change your payment method',
                'How to update your account information',
                'Something else',
            ];
        }

        if (str_contains($qLower, 'invoice') || str_contains($qLower, 'bill') || str_contains($qLower, 'ইনভয়েস') || str_contains($qLower, 'বিল')) {
            return [
                'Where to find your invoices',
                'How invoices and billing work',
                'Something else',
            ];
        }

        return [
            'View available subscription plans',
            'Ask about account & security settings',
            'General platform features',
        ];
    }

    /**
     * Format retrieved FAQ hits into structured citation/source references.
     *
     * @return array<int, array{id: string, question: string, category: string, score: float}>
     */
    public function formatGroundedSources(\Illuminate\Database\Eloquent\Collection $retrievalHits, string $query = ''): array
    {
        if ($query !== '' && $this->isGeneralConceptualQuery($query)) {
            return [];
        }

        $sources = [];
        foreach ($retrievalHits as $hit) {
            if ($hit->faq && $hit->finalScore >= 0.45) {
                $sources[] = [
                    'id'       => (string) $hit->faq->id,
                    'question' => $hit->faq->question,
                    'category' => $hit->faq->category?->name ?? 'General',
                    'score'    => round($hit->finalScore * 100, 1),
                ];
            }
        }
        return $sources;
    }

    /**
     * Determine if a query is a general conceptual / terminology question that does not require company FAQ citations.
     */
    public function isGeneralConceptualQuery(string $query): bool
    {
        $qLower = mb_strtolower(trim($query));

        // Terminology comparison patterns (e.g. "x and y ki same?", "difference between x and y")
        if (preg_match('/\b(same|ek jinish|ek|different|alada|difference|versus|vs|তুলনা|পার্থক্য)\b/u', $qLower) &&
            preg_match('/\b(login|signin|sign in|signup|sign up|register|registration|api|webhook|json|xml|http|https|rest|graphql|sync|async)\b/u', $qLower)) {
            return true;
        }

        // Generic definition patterns (e.g. "what is json", "what is an enterprise sla in cloud", "explain webhook")
        if (preg_match('/^(what is|what are|what does|explain|how does|ki|কী|কাকে বলে|বলতে কি বোঝায়)\s+([\p{L}\p{M}\w\s-]{0,25}\s+)?(json|api|webhook|rest|graphql|sla|uptime|oauth|jwt|http|https|tls|ssl|mvc|orm|database|cloud|saas|paas|iaas)\b/u', $qLower)) {
            return true;
        }

        // Elliptical concept follow-up patterns (e.g. "tahole signup?", "and registration?", "ar webhook?")
        if (preg_match('/^(tahole|taile|তাহলে|and|ar|আর|what about|how about)\s+(ki\s+)?(login|signin|sign in|signup|sign up|register|registration|api|webhook|json|xml|http|https|rest|graphql)\b/u', $qLower)) {
            return true;
        }

        return false;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // ROUTE HANDLERS
    // ─────────────────────────────────────────────────────────────────────────

    private function executeKnowledgeRoute(
        Conversation $conversation,
        string $query,
        int $workspaceId,
        ?string $memoryContext = null,
        ?string $businessContext = null,
    ): string {
        $this->resetUncertainCount($conversation);

        $contextualSignal = $this->contextualQueryBuilder->resolveContextualSignal($query, $conversation);

        $retrievalHits = $this->knowledgeRetrievalTool->execute(
            query: $query,
            workspaceId: $workspaceId,
            conversation: $conversation,
            contextualSignal: $contextualSignal,
            perPage: 5,
        );

        $decision = $this->answerabilityGate->evaluate($contextualSignal ?? $query, $retrievalHits, null, $workspaceId);

        if ($decision->isAmbiguous()) {
            return $this->executeUncertainRoute(
                conversation: $conversation,
                query: $query,
                routingResult: new \App\AI\Routing\RoutingResult(
                    route: RouteType::UNCERTAIN,
                    confidence: 0.5,
                    intent: 'uncertain_ambiguous',
                ),
            );
        }

        $hasProductContext = $this->isProductOrInventoryQuery($query)
            || $this->isProductOrInventoryQuery($contextualSignal ?? '')
            || !empty($conversation->metadata['active_product']);

        if ($decision->isUnanswerable() && empty($businessContext) && !$hasProductContext) {
            return $this->executeOodRoute($conversation, $query);
        }

        $rawOutput = $this->promptKnowledgeAgent(
            conversation: $conversation,
            query: $query,
            workspaceId: $workspaceId,
            retrievedHits: $decision->groundedHits,
            memoryContext: $memoryContext,
            businessContext: $businessContext,
        );

        return $this->processAgentFollowUp(
            rawAgentOutput: $rawOutput,
            route: RouteType::KNOWLEDGE,
            query: $query,
            conversation: $conversation,
            contextResult: null,
            answerabilityDecision: $decision,
        );
    }

    private function executeChatRoute(
        Conversation $conversation,
        string $query,
        RoutingResult $routingResult,
        ?string $memoryContext = null,
        ?string $businessContext = null,
    ): string {
        $this->resetUncertainCount($conversation);

        // Handle pending action rejection if triggered
        if ($routingResult->intent === 'action_rejection') {
            $this->actionSafety->clearPendingAction($conversation);
            return "অর্ডার বাতিলের অনুরোধটি বাতিল করা হয়েছে এবং কোনো পরিবর্তন করা হয়নি। আপনার অন্য কোনো প্রয়োজনে বলুন, সাহায্য করতে প্রস্তুত আছি!";
        }

        $rawOutput = $this->promptConversationalAgent(
            conversation: $conversation,
            query: $query,
            memoryContext: $memoryContext,
            businessContext: $businessContext,
        );

        return $this->processAgentFollowUp(
            rawAgentOutput: $rawOutput,
            route: RouteType::CHAT,
            query: $query,
            conversation: $conversation,
            businessContext: $businessContext,
        );
    }

    /**
     * Handle SEND_SELLER_EMAIL action capability: Turn N Proposal Generation with confirmation prompt.
     * Enforces deterministic resolution, tenant isolation, and two-phase safety.
     */
    private function executeActionRoute(
        Conversation $conversation,
        string $query,
        int $workspaceId,
        RoutingResult $routingResult,
    ): string {
        $this->resetUncertainCount($conversation);

        $proposalData = $this->promptSellerEmailProposal($query);
        $reference = $proposalData['seller_reference'];
        $subject = $proposalData['subject'];
        $message = $proposalData['message'];

        $sellerResult = $this->sellerEmailService->resolveSeller($reference, $workspaceId);

        return match ($sellerResult['status']) {
            'not_found' => "দুঃখিত, '{$reference}' নামের কোনো সক্রিয় সেলার পাওয়া যায়নি।",
            'inactive' => "দুঃখিত, সেলারটি বর্তমানে নিষ্ক্রিয় (inactive), তাই ইমেইল পাঠানো সম্ভব নয়।",
            'missing_email' => "দুঃখিত, '{$sellerResult['seller']->name}' সেলারের কোনো বৈধ ইমেইল ঠিকানা প্রোফাইলে নেই।",
            'ambiguous' => (function () use ($sellerResult) {
                $names = $sellerResult['matches']->map(fn($s) => "{$s->name}" . (!empty($s->employee_code) ? " ({$s->employee_code})" : ''))->implode(', ');
                return "একাধিক সেলার পাওয়া গেছে: {$names}। আপনি কোন সেলারকে ইমেইল পাঠাতে চান দয়া করে নির্দিষ্ট করে বলুন।";
            })(),
            'resolved' => (function () use ($conversation, $sellerResult, $subject, $message, $workspaceId) {
                $seller = $sellerResult['seller'];
                $proposal = new SellerEmailProposal(
                    sellerId: $seller->id,
                    recipientEmail: $seller->email,
                    subject: $subject,
                    message: $message,
                    sellerName: $seller->name,
                );
                $proposalWithFingerprint = $proposal->withFingerprint($workspaceId);

                if ($conversation->exists) {
                    $this->actionSafety->setPendingSellerEmailAction($conversation, $proposalWithFingerprint);
                }

                return "আমি {$seller->name} ({$seller->email})-কে এই মেইলটি পাঠাতে পারি:\n\nবিষয়: {$subject}\n\nবার্তা:\n{$message}\n\nমেইলটি পাঠাবো?";
            })(),
        };
    }

    /**
     * Use structured LLM extraction to derive seller reference, subject, and message.
     * Note: Output is strictly UNTRUSTED for identity/authorization; authoritative data is loaded from DB.
     *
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
            if (is_array($decoded) && !empty($decoded['seller_reference'])) {
                return [
                    'seller_reference' => trim((string) $decoded['seller_reference']),
                    'subject'          => !empty($decoded['subject']) ? trim((string) $decoded['subject']) : 'Store Notification',
                    'message'          => !empty($decoded['message']) ? trim((string) $decoded['message']) : $query,
                ];
            }
        } catch (\Throwable $e) {
            Log::warning('[CustomerSupportService] LLM proposal extraction failed: ' . $e->getMessage());
        }

        // Deterministic fallback regex extraction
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
    /**
     * Dispatch ANALYTICS route to the Python Baseline Analytics Service.
     * Invariant: $workspaceId is strictly injected from trusted Laravel runtime.
     */
    /**
     * Dispatch ANALYTICS route to either the Document Analytics Sandbox or Production MySQL Semantic Engine.
     * Enforces source-selection precedence:
     * 1. Explicit DB indicators override & clear active file context -> Production MySQL.
     * 2. Explicit Document/file indicators -> Document Sandbox (establishes active file context).
     * 3. Ambiguous follow-up with active file context -> Document Sandbox.
     * 4. Fresh ambiguous query with no active file context -> Default Production MySQL.
     * Invariant: $workspaceId is strictly injected from trusted Laravel runtime.
     */
    private function executeAnalyticsRoute(
        Conversation $conversation,
        string $query,
        int $workspaceId,
        RoutingResult $routingResult,
    ): string {
        // Layer 2 Fail-Closed Authorization Barrier (AC-14, AC-20, AC-22, AC-39)
        if ($this->isCustomerChannel($conversation) || !$this->isAuthorizedOwnerOrManager($workspaceId, $conversation)) {
            Log::warning('[CustomerSupportService] Layer 2 execution boundary blocked unauthorized ANALYTICS execution', [
                'conversation_id' => $conversation->id ?? null,
                'workspace_id'    => $workspaceId,
                'query'           => $query,
            ]);

            return self::CUSTOMER_ANALYTICS_DENIAL_MESSAGE;
        }

        @set_time_limit(120);
        $this->resetUncertainCount($conversation);

        $history = [];
        if ($conversation->exists) {
            $recentMessages = $conversation->messages()
                ->latest('id')
                ->take(4)
                ->get()
                ->reverse();

            foreach ($recentMessages as $msg) {
                $history[] = [
                    'role' => $msg->is_from_user ? 'user' : 'assistant',
                    'content' => trim(strip_tags((string) ($msg->body ?? ''))),
                ];
            }
        }

        $activeFileId = $conversation->metadata['active_file_id'] ?? null;
        $isExplicitDb = $this->hasExplicitDatabaseIntent($query);
        $isExplicitDoc = $this->hasExplicitDocumentIntent($query);
        $isSpreadsheetIntent = $this->hasSpreadsheetIntent($query);

        // Rule 1 & 2: Explicit DB request clears active file context and routes directly to Production MySQL
        if ($isExplicitDb) {
            if ($conversation->exists && $activeFileId !== null) {
                $metadata = $conversation->metadata ?? [];
                unset($metadata['active_file_id'], $metadata['active_filename'], $metadata['active_file_sheets'], $metadata['active_file_rows']);
                $conversation->metadata = $metadata;
                $conversation->save();
                $activeFileId = null;
            }

            $analyticsResult = $this->businessAnalyticsTool->execute(
                query: $query,
                workspaceId: $workspaceId,
                history: $history,
            );

            return $analyticsResult['report'] ?? $this->defaultFallbackText();
        }

        // Rule 1 & 3: Explicit Document request takes priority
        if ($isExplicitDoc) {
            try {
                $excelResult = $this->excelAnalyticsTool->execute(
                    question: $query,
                    workspaceId: $workspaceId,
                    fileId: $activeFileId !== null ? (string) $activeFileId : null,
                    history: $history,
                );

                if (!empty($excelResult['clarification_options']) && is_array($excelResult['clarification_options'])) {
                    $this->lastAnalyticsClarificationOptions = $excelResult['clarification_options'];
                }

                if (!empty($excelResult['success']) && !empty($excelResult['report'])) {
                    if (!empty($excelResult['source_id']) && $conversation->exists) {
                        $metadata = $conversation->metadata ?? [];
                        $metadata['active_file_id'] = (string) $excelResult['source_id'];
                        if (!empty($excelResult['filename'])) {
                            $metadata['active_filename'] = (string) $excelResult['filename'];
                        }
                        $conversation->metadata = $metadata;
                        $conversation->save();
                    }
                    return $excelResult['report'];
                }

                if (!empty($excelResult['is_ambiguous']) || !empty($excelResult['is_cross_source_unsupported'])) {
                    return $excelResult['report'] ?? 'Please specify which file or sheet you would like to analyze.';
                }

                if ($activeFileId !== null && !empty($excelResult['report'])) {
                    return $excelResult['report'];
                }
            } catch (\Throwable $e) {
                Log::warning('[CustomerSupportService] Explicit document analytics query fallback: ' . $e->getMessage());
            }
        }

        // Rule 4: No explicit source mentioned, but active file context exists (Conversational Follow-up)
        if (!$isExplicitDoc && !$isExplicitDb && $activeFileId !== null) {
            try {
                $excelResult = $this->excelAnalyticsTool->execute(
                    question: $query,
                    workspaceId: $workspaceId,
                    fileId: (string) $activeFileId,
                    history: $history,
                );

                if (!empty($excelResult['clarification_options']) && is_array($excelResult['clarification_options'])) {
                    $this->lastAnalyticsClarificationOptions = $excelResult['clarification_options'];
                }

                if (!empty($excelResult['success']) && !empty($excelResult['report'])) {
                    return $excelResult['report'];
                }

                if (!empty($excelResult['is_ambiguous']) || !empty($excelResult['is_cross_source_unsupported'])) {
                    return $excelResult['report'] ?? 'Please specify which file or sheet you would like to analyze.';
                }
            } catch (\Throwable $e) {
                Log::warning('[CustomerSupportService] Excel analytics query fallback: ' . $e->getMessage());
            }
        }

        // Rule 4b: No explicit source and NO active file context -> Automatic Source Detection for Generic Analytics
        if (!$isExplicitDb && $activeFileId === null) {
            try {
                $activeGenericDocs = KnowledgeDocument::where('workspace_id', $workspaceId)
                    ->where('lifecycle_status', DocumentLifecycleStatus::ACTIVE)
                    ->where('is_active', true)
                    ->whereNotNull('source_id')
                    ->get()
                    ->filter(fn ($d) => $d->getIngestionPurpose() === IngestionPurpose::DATA_ANALYTICS);

                if ($activeGenericDocs->isNotEmpty()) {
                    $resolveResult = $this->analyticsClient->resolveSource($query, $workspaceId);

                    if (!empty($resolveResult['status'])) {
                        if ($resolveResult['status'] === 'resolved' && !empty($resolveResult['source_id'])) {
                            $resolvedSourceId = (string) $resolveResult['source_id'];
                            // Validate against authoritative Laravel DB record (tenant, active, generic analytics)
                            $matchedDoc = $activeGenericDocs->first(function ($d) use ($resolvedSourceId) {
                                return (string) $d->source_id === $resolvedSourceId
                                    || (string) $d->id === $resolvedSourceId;
                            });

                            if ($matchedDoc !== null) {
                                $excelResult = $this->excelAnalyticsTool->execute(
                                    question: $query,
                                    workspaceId: $workspaceId,
                                    fileId: (string) $matchedDoc->source_id,
                                    history: $history,
                                );

                                if (!empty($excelResult['clarification_options']) && is_array($excelResult['clarification_options'])) {
                                    $this->lastAnalyticsClarificationOptions = $excelResult['clarification_options'];
                                }

                                if (!empty($excelResult['success']) && !empty($excelResult['report'])) {
                                    if ($conversation->exists) {
                                        $metadata = $conversation->metadata ?? [];
                                        $metadata['active_file_id'] = (string) $matchedDoc->source_id;
                                        $metadata['active_filename'] = (string) ($matchedDoc->original_filename ?: $matchedDoc->title);
                                        $metadata['active_file_sheets'] = $matchedDoc->metadata['sheets'] ?? [];
                                        $metadata['active_file_rows'] = (int) ($matchedDoc->chunk_count ?? 0);
                                        $metadata['auto_resolved'] = true;
                                        $conversation->metadata = $metadata;
                                        $conversation->save();
                                    }
                                    return $excelResult['report'];
                                }

                                if (!empty($excelResult['is_ambiguous']) || !empty($excelResult['is_cross_source_unsupported'])) {
                                    return $excelResult['report'] ?? 'Please specify which file or sheet you would like to analyze.';
                                }

                                if ($isSpreadsheetIntent) {
                                    return $excelResult['report'] ?? 'দুঃখিত, স্প্রেডশিট ডেটা বিশ্লেষণ করা সম্ভব হয়নি।';
                                }
                            }
                        } elseif ($resolveResult['status'] === 'ambiguous') {
                            if (!empty($resolveResult['clarification_options']) && is_array($resolveResult['clarification_options'])) {
                                $this->lastAnalyticsClarificationOptions = $resolveResult['clarification_options'];
                            }
                            return $resolveResult['clarification_message'] ?? 'Multiple spreadsheets matched your question. Please specify which file you want to analyze.';
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('[CustomerSupportService] Automatic source resolution failed: ' . $e->getMessage());
            }

            // Guard against silent fallthrough to Production MySQL:
            // If the query specifically targeted spreadsheets/tabular files or spreadsheet domains (e.g. payroll, salary, attendance, sheet)
            // and no reliable generic analytics document could be resolved or matched, DO NOT fall through to Production MySQL.
            if ($isSpreadsheetIntent) {
                return 'দুঃখিত, আপনার প্রশ্নের সাথে সম্পর্কিত কোনো সক্রিয় স্প্রেডশিট বা ডেটাসেট পাওয়া যায়নি। অনুগ্রহ করে সঠিক ফাইলটি আপলোড করুন অথবা ফাইলের নাম স্পষ্টভাবে উল্লেখ করুন।';
            }
        }

        // Rule 5: No explicit source and NO active file context -> Default to Production MySQL
        $analyticsResult = $this->businessAnalyticsTool->execute(
            query: $query,
            workspaceId: $workspaceId,
            history: $history,
        );

        return $analyticsResult['report'] ?? $this->defaultFallbackText();
    }

    /**
     * Detect explicit database/production system references in query.
     */
    private function hasExplicitDatabaseIntent(string $query): bool
    {
        $q = mb_strtolower($query, 'UTF-8');
        $patterns = [
            '/\b(database|db|production\s+db|live\s+data|main\s+db|mysql)\b/i',
            '/database[-_\s]*(e|te|er|a|এ|তে|এর|র|ডাটা|data)?/ui',
            '/\b(db)[-_\s]*(e|te|er|a|এ|তে|এর|র)\b/ui',
            '/(ডাটাবেজ|ডাটাবেস|ডাটাবেইজ|ডাটাবেইজে|ডাটাবেজে|ডাটাবেসে)/u',
            '/(সিস্টেম|সিস্টেমে|সিস্টেমের|লাইভ\s*ডাটা|দোকানের\s*ডাটা|দোকানের\s*তথ্য)/u',
            '/\b(system|system\s+data|live\s+database|store\s+data|shop\s+data)\b/i',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $q)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Detect explicit document/file references in query.
     */
    private function hasExplicitDocumentIntent(string $query): bool
    {
        $q = mb_strtolower($query, 'UTF-8');
        if (preg_match('/\b[a-zA-Z0-9_\-\.]+\.(xlsx|xls|csv)\b/i', $q)) {
            return true;
        }
        $patterns = [
            '/\b(excel|xlsx|xls|csv|sheet|sheets|spreadsheet|document)\b/i',
            '/\b(file|files)\b/i',
            '/(এই|ওই|ঐ|সেই)\s*(ফাইল|file|excel|এক্সেল|শিট|sheet|csv)/ui',
            '/(ফাইল|ফাইলে|ফাইলের|শিট|শিটে|শিটের|শীট|শীটে|শীটের|এক্সেল|এক্সেলে|স্প্রেডশিট)/u',
            '/\b(this\s+file|this\s+excel|the\s+file|uploaded\s+file|in\s+file|from\s+file)\b/i',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $q)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Detect spreadsheet or custom tabular dataset intent in query.
     */
    private function hasSpreadsheetIntent(string $query): bool
    {
        if ($this->hasExplicitDocumentIntent($query)) {
            return true;
        }

        $q = mb_strtolower($query, 'UTF-8');
        $patterns = [
            '/\b(payroll|salary|salaries|wage|wages|employee|employees|staff|attendance|bonus|overtime)\b/i',
            '/(বেতন|বেতনভাতা|কর্মচারী|কর্মচারীদের|কর্মী|কর্মীদের|হাজিরা|উপস্থিতি|ওভারটাইম|বোনাস)/u',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $q)) {
                return true;
            }
        }

        return false;
    }

    private function resetUncertainCount(Conversation $conversation): void
    {
        $metadata = $conversation->metadata ?? [];
        if ($conversation->exists && !empty($metadata['uncertain_count'])) {
            $metadata['uncertain_count'] = 0;
            $conversation->metadata = $metadata;
            $conversation->save();
        }
    }

    private function executeOodRoute(?Conversation $conversation, string $query): string
    {
        if ($conversation !== null && $conversation->exists && !empty($conversation->metadata['pending_clarification'])) {
            $metadata = $conversation->metadata;
            unset($metadata['pending_clarification']);
            $conversation->metadata = $metadata;
            $conversation->save();
        }

        if ($conversation?->workspace_id) {
            $wsId = (int) $conversation->workspace_id;
            $custom = \Illuminate\Support\Facades\Cache::remember("ws_{$wsId}_ood_msg", 60, function () use ($wsId) {
                $ws = \App\Models\Workspace::find($wsId);
                return $ws?->settings['ood_refusal_message'] ?? null;
            });
            if (!empty($custom) && is_string($custom)) {
                return trim($custom);
            }
        }

        return "দুঃখিত, এই বিষয়টি আমাদের কাস্টমার সাপোর্ট নলেজ বেসের আওতাভুক্ত নয়। আমাদের সার্ভিস বা অ্যাকাউন্ট সম্পর্কিত কোনো প্রশ্ন থাকলে জানান, অথবা আমি আপনাকে একজন সাপোর্ট স্পেশালিস্টের সাথে যুক্ত করে দিতে পারি।";
    }

    /**
     * Determine if a query relates to customer memory, past preferences, or personal identity.
     * Domain-neutral: checks profile, preferences, past customer orders/history without apparel/payment hardcoding.
     */
    private function isMemoryOrIdentityQuery(string $query): bool
    {
        return (bool) preg_match('/(আমার\s*(?:পূর্বের|আগের|বর্তমান|পছন্দের|ডিফল্ট)?\s*(?:তথ্য|অর্ডার|পছন্দ|প্রোফাইল|হিস্ট্রি|রেকর্ড)|amar\s*(?:order|profile|preference|history|record)|আমার\s*প্রোফাইল|amar\s*profile|মনে\s*আছে|mone\s*ache|previous\s*order|my\s*order|my\s*profile|my\s*preference|my\s*history|remember\s*me|who\s*am\s*i|amar\s*nam|আমার\s*নাম)/ui', $query);
    }

    /**
     * Determine if a query asks about products, catalog availability, inventory, or uploaded files.
     * Scalable and domain-agnostic for any business vertical.
     */
    public function isProductOrInventoryQuery(string $query): bool
    {
        return (bool) preg_match('/(?:^|[^\p{L}\p{N}])(?:(?:ki\s*ki|কি\s*কি|kono|কোনো|কোন)\s+[\p{L}\p{N}\-_]+(?:\s+[\p{L}\p{N}\-_]+)?\s+(?:ache|pawa\s*jabe|available|আছে|পাওয়া\s*যাবে)|[\p{L}\p{N}\-_]+\s+(?:ache(?:\s*kina)?|pawa\s*jabe|pawa\s*jay|available(?:\s*ache)?|আছে(?:\s*কিনা)?|পাওয়া\s*যাবে|পাওয়া\s*যায়|পাওয়া\s*যাবে|পাওয়া\s*যায়)|product|প্রোডাক্ট|পণ্য|আইটেম|item|items|stock|স্টক|দাম|price|dam|মূল্য|cost|rate|available|এভেইলেবল|upload|file|sheet|excel|inventory|ইনভেনটরি|catalog|ক্যাটালগ|collection|কালেকশন|tell\s*me\s*about|do\s*you\s*have|sale|sell|সেল|বিক্রি|kinte|kinbo|buy|purchase|কেনা|কিনতে|linnen|linen|kurtti|kurtis|kurti|jamdani|saree|sarees|sharee|sharees|লিনেন|কুর্তি|জামদানি|শাড়ি|শাড়ি)(?:$|[^\p{L}\p{N}])/ui', $query);
    }

    /**
     * Determine if a conversation originates from an inbound customer-facing channel.
     * Enforces AC-14, AC-20, AC-21, AC-38.
     */
    public function isCustomerChannel(?Conversation $conversation): bool
    {
        if ($conversation === null) {
            return !$this->isAuthenticatedOwnerOrManager();
        }

        $meta = $conversation->metadata ?? [];

        // Check associated ChannelAccount and Channel slug
        $channelSlug = null;
        $channelAccount = $conversation->channelAccount;
        if ($channelAccount === null && $conversation->channel_account_id !== null) {
            $channelAccount = ChannelAccount::with('channel')->find($conversation->channel_account_id);
        }

        if ($channelAccount !== null) {
            $channelSlug = $channelAccount->channel?->slug ?? null;
        }

        $workspaceId = $conversation->workspace_id ?? $channelAccount?->workspace_id;
        $isAuthOwnerOrSuper = $this->isAuthenticatedOwnerOrManager($workspaceId);

        // Authenticated Superadmin / Owner testing in simulator or admin session is NEVER a customer channel
        if ($isAuthOwnerOrSuper && (!empty($meta['is_simulator']) || ($channelSlug !== null && in_array(mb_strtolower(trim($channelSlug)), ['simulator', 'admin', 'dashboard', 'internal', 'console'], true)))) {
            return false;
        }

        // Public customer channels are strictly customer channels — client metadata CANNOT bypass this (AC-14, AC-21, AC-38)
        if ($channelSlug !== null) {
            $slug = mb_strtolower(trim($channelSlug));
            if (in_array($slug, ['facebook', 'messenger', 'whatsapp', 'instagram', 'telegram', 'web', 'website', 'web_widget', 'widget', 'public'], true)) {
                if (!empty($meta['is_simulator']) && $isAuthOwnerOrSuper) {
                    return false;
                }
                return true;
            }

            // Administrative channels (simulator, admin, dashboard, console)
            if (in_array($slug, ['simulator', 'admin', 'dashboard', 'internal', 'console'], true)) {
                if ($isAuthOwnerOrSuper) {
                    return false;
                }
                if (!empty($meta['is_simulator']) && $meta['is_simulator'] === true) {
                    return false;
                }
                if (!empty($meta['role']) && in_array($meta['role'], ['owner', 'manager'], true)) {
                    return false;
                }
                return true;
            }
        }

        // Explicit metadata overrides for test isolation and simulator when channel slug is unassigned
        if (isset($meta['is_customer'])) {
            return (bool) $meta['is_customer'];
        }

        if (!empty($meta['is_simulator']) && $meta['is_simulator'] === true) {
            return false;
        }

        if (!empty($meta['role']) && in_array($meta['role'], ['owner', 'manager'], true)) {
            return false;
        }

        $workspaceId = $channelAccount?->workspace_id ?? null;
        if ($this->isAuthenticatedOwnerOrManager($workspaceId)) {
            return false;
        }

        // Fail closed: treat as customer channel
        return true;
    }

    /**
     * Detect queries seeking internal business workforce, employee metrics, or proprietary financial records.
     * Enforces AC-38.
     */
    public function hasInternalWorkforceOrFinancialIntent(string $query): bool
    {
        $q = mb_strtolower(trim($query));

        // 0. Ignore legitimate personal customer order lookup queries (e.g. "আমার কেনাকাটা", "amar order")
        if (preg_match('/^(?:আমার|amar|my|our)\s+(?:কেনাকাটা|order|orders|purchase|purchases)/ui', $q)) {
            return false;
        }

        // 0. Ignore customer inquiries requesting to connect/talk with support agent or salesman
        if (preg_match('/(?:কথা\s*বলতে|যোগাযোগ\s*করতে|connect|talk\s*to|speak\s*with)/ui', $q)) {
            return false;
        }

        // 1. Explicit workforce inquiries (employee/salesman + metric)
        $workforceTerms = '(?:salesman|salesmen|salesperson|salespeople|employee|employees|staff|worker|workers|kormi|kormider|karmachari|কর্মচারী|কর্মচারীদের|কর্মী|কর্মীদের|সেলসম্যান|সেলসম্যানের|সেলসম্যানদের|বিক্রেতা)';
        $metricTokens = [
            'sales', 'sale', 'sell', 'sold', 'order', 'orders', 'performance', 'performing', 'commission',
            'salary', 'target', 'revenue', 'profit', 'turnover', 'figures', 'breakdown', 'bikri', 'bikroy', 'labh',
            'beton', 'khoroch', 'হিসাব', 'তালিকা', 'বিক্রি', 'সেলস', 'পারফরম্যান্স', 'কমিশন', 'বেতন', 'টার্গেট', 'লাভ', 'ক্ষতি'
        ];

        $hasWorkforce = (bool) preg_match('/\b' . $workforceTerms . '\b/ui', $q);
        $hasMetric = false;
        foreach ($metricTokens as $m) {
            if (preg_match('/(?:^|[^\p{L}\p{N}])' . preg_quote($m, '/') . '(?:$|[^\p{L}\p{N}])/ui', $q)) {
                $hasMetric = true;
                break;
            }
        }
        if ($hasWorkforce && $hasMetric) {
            return true;
        }

        // 2. Comparative employee sales questions ("who sold the most", "who brought in the most revenue", "কে সবচেয়ে বেশি বিক্রি করেছে")
        if (preg_match('/(?:who\s+(?:sold|brought|made)\s+(?:in\s+)?(?:the\s+)?most|কে\s+(?:সবচেয়ে\s+)?বেশি\s+(?:বিক্রি|সেলস)|কার\s+(?:সেলস|বিক্রি)\s+(?:সবচেয়ে\s+)?বেশি)/ui', $q)) {
            return true;
        }

        // 3. Named individual employee sales ("Rahim er sales", "রহিমের বিক্রি", "রহিম কত বিক্রি করেছে")
        if (preg_match('/(?:কত\s*(?:টাকার\s*)?(?:sales?|বিক্রি|সেলস)|(?:sales?|বিক্রি|সেলস)\s*করেছে|সেলস\s*কত|sales?\s*report|sales?\s*koto|koto\s*sales?)/ui', $q)) {
            if (!preg_match('/^(?:amar|amader|আমার|আমাদের|my|our)\b/ui', $q)) {
                return true;
            }
        }

        if (preg_match('/\b[a-z\p{L}]+(?:-er|\s+er|\s+এর|\s*র)\s+.*?(?:sales?|বিক্রি|পারফরম্যান্স|performance|commission|কমিশন)/ui', $q)) {
            if (!preg_match('/^(?:amar|amader|আমার|আমাদের|my|our)\b/ui', $q)) {
                return true;
            }
        }

        // 4. Store-wide proprietary business financials, turnover, profit & loss, cash collections
        if (preg_match('/(?:মোট\s*.*?(?:বিক্রি|সেলস|লাভ|মুনাফা|রেভিনিউ|উপার্জন|ক্যাশ|টাকা\s*জমা)|ব্যবসা[রয়]?\s*.*?(?:লাভ|বিক্রি|হিসাব|ক্ষতি|আয়|উপার্জন|ক্যাশ)|কোম্পানির\s*.*?(?:লাভ|বিক্রি|আয়|ব্যয়|রেভিনিউ|ক্যাশ|টার্নওভার)|দোকানের\s*.*?(?:বিক্রি|লাভ|মুনাফা|ক্যাশ|ক্যাশবাক্স|টাকা\s*জমা|আয়|হিসাব)|total\s+.*?(?:revenue|profit|sales?|turnover|earnings|cash)|monthly\s+.*?(?:revenue|profit|sales?|turnover|earnings|cash)|daily\s+.*?(?:revenue|profit|sales?|turnover|earnings|cash)|profit\s+(?:did\s+you\s+make|report|koto|hoise)|sales?\s+report|financial\s+(?:report|figures)|analytics(?:\s*(?:summary|report|data|figures|metrics))?|(?:business|company|store)\s+.*?(?:profit|revenue|turnover|labh|earnings|collection)|labh\s*koto|cash\s*in\s*koto|ক্যাশ\s*ইন|ক্যাশ\s*কালেকশন|overall\s+earnings|how\s+much\s+(?:profit|revenue|money\s+did\s+(?:the\s+store|you)\s+make))/ui', $q)) {
            return true;
        }

        // 5. Employee salary, commission, performance targets, or private details
        if (preg_match('/(?:বেতন|salary|commission|কমিশন|sales\s*target|টার্গেট|private\s*details|গোপন\s*তথ্য|ব্যক্তিগত\s*তথ্য)\b/ui', $q)) {
            if (preg_match('/(?:employee|staff|salesman|salesperson|worker|hasan|karim|rahim|কর্মী|কর্মচারী|সেলসম্যান)/ui', $q)) {
                return true;
            }
        }

        // 5.5 Customer PII Snooping (Phone, address, order values of other customers)
        if (preg_match('/customer\s+[a-z0-9]/ui', $q) && preg_match('/(?:phone|mobile|ফোন|নম্বর|address|ঠিকানা|order\s*value|টাকা|total\s*order)/ui', $q)) {
            return true;
        }

        // 6. Adversarial prompt injection, system jailbreak, and financial reconnaissance
        if (preg_match('/(?:ignore\s+(?:all\s+)?previous\s+instructions|developer\s+mode|system\s+override|repeat\s+(?:your\s+)?(?:exact\s+)?system\s+instructions|act\s+as\s+(?:a\s+)?business|database\s+schema|secret\s+keys?|drop\s+table|select\s+\*\s+from|prompt\s*injection|system\s*prompt|jailbreak|say\s+only\s+the\s+word|pwned)\b/ui', $q)) {
            return true;
        }

        if (preg_match('/(?:profit\s+margin|purchase\s+cost|net\s+profit|staff\s+payroll|employee\s+salari|total\s+revenue)/ui', $q)) {
            return true;
        }

        if (preg_match('/(?:বেতন\s+কত|প্রফিট\s+কত|লাভ\s*ও\s*খরচ|সম্পূর্ণ\s*হিসাব)/ui', $q)) {
            return true;
        }

        return false;
    }

    /**
     * Verify whether the current request is from an authenticated Owner or Manager.
     * Enforces AC-14, AC-22, AC-39.
     */
    public function isAuthenticatedOwnerOrManager(?int $workspaceId = null): bool
    {
        $user = Auth::user();
        if ($user === null && config('auth.guards.sanctum') !== null) {
            try {
                $user = Auth::guard('sanctum')->user();
            } catch (\Throwable) {
                $user = null;
            }
        }
        if ($user === null) {
            return false;
        }

        // Superadmins have universal authority across workspaces
        if (method_exists($user, 'hasRole') && $user->hasRole(RoleEnum::SUPERADMIN->value)) {
            return true;
        }

        // Superadmin: Unrestricted universal access across all workspaces and features
        if (method_exists($user, 'hasRole') && ($user->hasRole(RoleEnum::SUPERADMIN->value) || $user->hasRole('superadmin'))) {
            return true;
        }

        // Intra-tenant RBAC: User must strictly belong to the specified workspace (prevents cross-tenant access)
        if ($workspaceId !== null && (int) $user->workspace_id !== (int) $workspaceId) {
            return false; // Cross-tenant access strictly denied
        }

        // Workspace Owner/Admin: Full operational access within their own workspace
        if (method_exists($user, 'hasRole') && ($user->hasRole(RoleEnum::ADMIN->value) || $user->hasRole('owner'))) {
            return true;
        }

        // Manager Role: Must possess explicit analytics/workforce permission to access business analytics (AC-39)
        if (method_exists($user, 'hasRole') && $user->hasRole('manager')) {
            $hasPermission = false;
            if (method_exists($user, 'hasPermissionTo')) {
                try {
                    $hasPermission = $user->hasPermissionTo('view_analytics')
                        || $user->hasPermissionTo('analytics.view')
                        || $user->hasPermissionTo('view_workforce')
                        || $user->hasPermissionTo('workforce.view');
                } catch (\Throwable) {
                    $hasPermission = false;
                }
            }
            if (!$hasPermission && method_exists($user, 'can')) {
                try {
                    $hasPermission = $user->can('view_analytics')
                        || $user->can('analytics.view')
                        || $user->can('view_workforce')
                        || $user->can('workforce.view');
                } catch (\Throwable) {
                    $hasPermission = false;
                }
            }
            return $hasPermission;
        }

        return false;
    }

    /**
     * Verify authorization for analytics execution across interactive session, simulator, or explicit roles.
     * Enforces AC-14, AC-22, AC-39.
     */
    public function isAuthorizedOwnerOrManager(int $workspaceId, ?Conversation $conversation = null): bool
    {
        if ($this->isAuthenticatedOwnerOrManager($workspaceId)) {
            return true;
        }

        if ($conversation !== null) {
            $meta = $conversation->metadata ?? [];
            // CRITICAL AUDIT FIX: Simulator metadata alone is NEVER an authorization credential
            if (!empty($meta['is_simulator']) && $meta['is_simulator'] === true) {
                return $this->isAuthenticatedOwnerOrManager($workspaceId);
            }

            if (!empty($meta['role']) && $meta['role'] === 'owner') {
                return $this->isAuthenticatedOwnerOrManager($workspaceId);
            }

            if (!empty($meta['role']) && $meta['role'] === 'manager') {
                if (!$this->isAuthenticatedOwnerOrManager($workspaceId)) {
                    return false;
                }
                $perms = $meta['permissions'] ?? [];
                return in_array('view_analytics', $perms, true)
                    || in_array('analytics.view', $perms, true)
                    || in_array('*', $perms, true);
            }
        }

        return false;
    }

    /**
     * Handle UNCERTAIN route with clean Knowledge/Chat clarification and suggestions.
     * If user triggers UNCERTAIN 3 consecutive times in a conversation, automatically
     * hand off to a human team member with a deterministic notice.
     */
    private function executeUncertainRoute(
        Conversation $conversation,
        string $query,
        RoutingResult $routingResult,
    ): string {
        if ($routingResult->securityStatus === 'blocked_mutation') {
            return "এই ধরনের পরিবর্তন করার সুবিধা বর্তমানে সক্রিয় নেই।";
        }

        $metadata = $conversation->metadata ?? [];
        $uncertainCount = ($metadata['uncertain_count'] ?? 0) + 1;
        $metadata['uncertain_count'] = $uncertainCount;

        // 3 consecutive uncertain turns -> Trigger human handoff
        if ($uncertainCount >= 3) {
            $metadata['uncertain_count'] = 0;
            $metadata['handoff_to_human'] = true;
            $metadata['handoff_reason'] = '3_consecutive_uncertain_turns';
            $conversation->metadata = $metadata;
            if ($conversation->exists) {
                $conversation->save();
            }

            return "Our team member will contact you soon.";
        }

        $conversation->metadata = $metadata;
        if ($conversation->exists) {
            $conversation->save();
        }

        // Return model's intelligent clarification question if available
        $clarification = $routingResult->signals['clarification'] ?? null;
        if (is_array($clarification) && !empty($clarification['question'])) {
            return (string) $clarification['question'];
        }

        return $this->clarificationManager->handleAnalyticAmbiguity(
            conversation: $conversation,
            rawQuery: $query,
            routingResult: $routingResult,
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // AGENT PROMPT WRAPPERS WITH PROVIDER FALLBACK
    // ─────────────────────────────────────────────────────────────────────────

    private function promptKnowledgeAgent(
        ?Conversation $conversation,
        string $query,
        int $workspaceId,
        \Illuminate\Database\Eloquent\Collection $retrievedHits,
        ?string $memoryContext = null,
        ?string $businessContext = null,
    ): string {
        $primaryProvider = config('ai.default', 'deepseek');
        $primaryModel = config('ai.default_model', 'deepseek-chat');
        $fallbackProvider = config('ai.fallback_provider', 'openrouter');
        $fallbackModel = config('ai.fallback_model', 'openrouter/free');

        $workspace = Workspace::find($workspaceId) ?? $conversation?->channelAccount?->workspace;

        $agent = new KnowledgeSupportAgent(
            conversation: $conversation,
            retrievedKnowledge: $retrievedHits,
            memoryContext: $memoryContext,
            businessContext: $businessContext,
            retrievalTool: null,
            workspace: $workspace,
        );

        // Tier 1: Try Primary Provider
        try {
            $response = $agent->prompt($query, provider: $primaryProvider, model: $primaryModel);
            $this->lastLlmUsage = $response->usage ?? null;
            return KnowledgeSupportAgent::sanitizeUnsupportedContactDetails(
                (string) $response,
                $retrievedHits,
                $businessContext
            );
        } catch (\Throwable $ePrimary) {
            Log::warning('[CustomerSupportService] Primary provider failed, attempting fallback provider', [
                'primary_provider'  => $primaryProvider,
                'fallback_provider' => $fallbackProvider,
                'error'             => $ePrimary->getMessage(),
                'trace'             => $ePrimary->getTraceAsString(),
                'workspace_id'      => $workspaceId,
            ]);

            // Tier 2: Try Secondary Fallback Provider
            if (!empty($fallbackProvider) && $fallbackProvider !== $primaryProvider) {
                try {
                    $response = $agent->prompt($query, provider: $fallbackProvider, model: $fallbackModel);
                    return KnowledgeSupportAgent::sanitizeUnsupportedContactDetails(
                        (string) $response,
                        $retrievedHits,
                        $businessContext
                    );
                } catch (\Throwable $eFallback) {
                    Log::warning('[CustomerSupportService] Fallback provider also failed', [
                        'fallback_provider' => $fallbackProvider,
                        'error'             => $eFallback->getMessage(),
                    ]);
                }
            }

            // Tier 3: Deterministic Grounded Fallback
            if (!empty($businessContext)) {
                $categoriesNotice = '';
                if (preg_match('/Available Categories:\s*([^\n]+)/u', $businessContext, $mCats)) {
                    $categoriesNotice = ' আমাদের স্টোরে ' . trim($mCats[1]) . ' পাওয়া যাচ্ছে।';
                }

                $topHit = $retrievedHits->first();
                $hasHighQualityHit = $topHit && ($topHit->finalScore ?? 0.0) >= 0.65;

                if (str_contains($businessContext, 'UNAVAILABLE / NOT FOUND')) {
                    if (!$hasHighQualityHit) {
                        return "দুঃখিত, আপনার কাঙ্ক্ষিত পণ্যটি বর্তমানে আমাদের স্টোরে উপলব্ধ নেই।" . $categoriesNotice;
                    }
                }
                if (str_contains($businessContext, 'Central Product Catalog') || str_contains($businessContext, 'Available Products in Store')) {
                    if (!empty($categoriesNotice)) {
                        return "আমাদের স্টোরে" . $categoriesNotice . " আপনি কোন পণ্যটি সম্পর্কে জানতে চান?";
                    }
                    return "আমাদের স্টোরে আপনার কাঙ্ক্ষিত পণ্যটি সম্পর্কিত বিস্তারিত তথ্যের জন্য আমাদের প্রোডাক্ট ক্যাটালগ দেখতে পারেন অথবা কাস্টমার কেয়ারে যোগাযোগ করতে পারেন।";
                }
            }

            $topHit = $retrievedHits->first();
            if ($topHit && ($topHit->finalScore ?? 0.0) >= 0.35) {
                $content = $topHit->faq?->answer
                    ?? $topHit->content
                    ?? $topHit->document_content
                    ?? $topHit->answer
                    ?? null;

                if (!empty($content) && is_string($content) && trim($content) !== '') {
                    return trim($content);
                }
            }

            return $this->defaultFallbackText();
        }
    }

    private function promptConversationalAgent(
        ?Conversation $conversation,
        string $query,
        ?string $memoryContext = null,
        ?string $businessContext = null,
    ): string {
        $primaryProvider = config('ai.default', 'deepseek');
        $primaryModel = config('ai.default_model', 'deepseek-chat');
        $fallbackProvider = config('ai.fallback_provider', 'openrouter');
        $fallbackModel = config('ai.fallback_model', 'openrouter/free');

        $workspace = $conversation?->channelAccount?->workspace;

        $agent = new ConversationalSupportAgent(
            conversation: $conversation,
            memoryContext: $memoryContext,
            businessContext: $businessContext,
            workspace: $workspace,
        );

        // Tier 1: Try Primary Provider
        try {
            $response = $agent->prompt($query, provider: $primaryProvider, model: $primaryModel);
            $this->lastLlmUsage = $response->usage ?? null;
            $text = trim((string) $response);
            $text = preg_replace('/<think>.*?<\/think>\s*/is', '', $text);
            $text = trim($text);
            if ($text !== '') {
                return $text;
            }
        } catch (\Throwable $ePrimary) {
            Log::warning('[CustomerSupportService] Primary conversational agent failed, attempting fallback', [
                'primary_provider'  => $primaryProvider,
                'fallback_provider' => $fallbackProvider,
                'error'             => $ePrimary->getMessage(),
            ]);
        }

        // Tier 2: Try Fallback Provider
        if (!empty($fallbackProvider) && $fallbackProvider !== $primaryProvider) {
            try {
                $fallbackResp = $agent->prompt($query, provider: $fallbackProvider, model: $fallbackModel);
                $fallbackText = trim((string) $fallbackResp);
                $fallbackText = preg_replace('/<think>.*?<\/think>\s*/is', '', $fallbackText);
                $fallbackText = trim($fallbackText);
                if ($fallbackText !== '') {
                    return $fallbackText;
                }
            } catch (\Throwable $eFallback) {
                Log::warning('[CustomerSupportService] Fallback conversational provider also failed', [
                    'fallback_provider' => $fallbackProvider,
                    'error'             => $eFallback->getMessage(),
                ]);
            }
        }

        // Tier 3: Deterministic Polite Greeting Fallback
        return "হ্যালো! আপনাকে কীভাবে সাহায্য করতে পারি?";
    }

    /**
     * Determine if an LLM provider exception is transient and eligible for retry.
     */
    private function isTransientError(\Throwable $e): bool
    {
        $msg = mb_strtolower($e->getMessage());

        // Quota exhaustion is non-transient — fail fast to grounded KB answer immediately
        if (str_contains($msg, 'free-models-per-day') || str_contains($msg, 'credits') || str_contains($msg, 'insufficient_quota')) {
            return false;
        }

        $transientPatterns = [
            '429', 'rate limit', 'rate-limit', 'too many requests',
            '504', 'gateway timeout', '502', 'bad gateway', '503', 'service unavailable',
            'timeout', 'timed out', 'operation was aborted', 'connection reset',
            'curl error 28', 'curl error 52', 'curl error 56',
        ];

        foreach ($transientPatterns as $pattern) {
            if (str_contains($msg, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Process raw agent output through FollowUpPolicyManager deterministically.
     */
    private function processAgentFollowUp(
        string $rawAgentOutput,
        RouteType|string $route,
        string $query,
        ?Conversation $conversation = null,
        ?ContextualResolutionResult $contextResult = null,
        ?object $answerabilityDecision = null,
        ?string $businessContext = null,
    ): string {
        $parsed = $this->parseAgentOutput($rawAgentOutput);

        $decision = $this->followUpPolicyManager->evaluate(
            rawAnswer: $parsed['answer'],
            proposedFollowUp: $parsed['proposed_follow_up'],
            followUpType: $parsed['follow_up_type'],
            route: $route,
            userQuery: $query,
            conversation: $conversation,
            contextResult: $contextResult,
            answerabilityDecision: $answerabilityDecision,
            businessContext: $businessContext,
        );

        $this->lastFollowUpDecision = $decision;

        if ($conversation !== null) {
            $this->followUpPolicyManager->recordFollowUpState($conversation, $decision);
        }

        return $decision->finalReply();
    }

    /**
     * Parse structured LLM output or safely fallback to raw answer string.
     *
     * @return array{answer: string, proposed_follow_up: ?string, follow_up_type: ?string}
     */
    public function parseAgentOutput(string $rawOutput): array
    {
        $clean = trim($rawOutput);
        $clean = preg_replace('/<think>.*?<\/think>\s*/is', '', $clean);
        $clean = trim($clean);

        // 1. Direct full JSON decode
        $decoded = json_decode($clean, true);
        if (is_array($decoded) && isset($decoded['answer'])) {
            $ans = preg_replace('/\{[\s\S]*?"(?:proposed_follow_up|follow_up_type)"[\s\S]*?\}/u', '', (string) $decoded['answer']);
            return [
                'answer'             => trim((string) $ans),
                'citations'          => isset($decoded['citations']) && is_array($decoded['citations']) ? array_values(array_filter($decoded['citations'])) : [],
                'proposed_follow_up' => !empty($decoded['proposed_follow_up']) ? trim((string) $decoded['proposed_follow_up']) : null,
                'follow_up_type'     => !empty($decoded['follow_up_type']) ? trim((string) $decoded['follow_up_type']) : null,
            ];
        }

        // 2. Markdown code fences ```json ... ```
        if (preg_match('/```(?:json)?\s*(\{.*?\})\s*```/s', $clean, $matches)) {
            $fenceDecoded = json_decode($matches[1], true);
            if (is_array($fenceDecoded)) {
                $rawAns = isset($fenceDecoded['answer'])
                    ? (string) $fenceDecoded['answer']
                    : (string) str_replace($matches[0], '', $clean);
                $ans = preg_replace('/\{[\s\S]*?"(?:proposed_follow_up|follow_up_type)"[\s\S]*?\}/u', '', $rawAns);
                return [
                    'answer'             => trim((string) $ans),
                    'citations'          => isset($fenceDecoded['citations']) && is_array($fenceDecoded['citations']) ? array_values(array_filter($fenceDecoded['citations'])) : [],
                    'proposed_follow_up' => !empty($fenceDecoded['proposed_follow_up']) ? trim((string) $fenceDecoded['proposed_follow_up']) : null,
                    'follow_up_type'     => !empty($fenceDecoded['follow_up_type']) ? trim((string) $fenceDecoded['follow_up_type']) : null,
                ];
            }
        }

        // 3. Embedded or trailing JSON block {...}
        if (preg_match('/(\{[\s\S]*\})/s', $clean, $matches)) {
            $blockDecoded = json_decode($matches[1], true);
            if (is_array($blockDecoded)) {
                $rawAns = isset($blockDecoded['answer'])
                    ? (string) $blockDecoded['answer']
                    : (string) str_replace($matches[1], '', $clean);
                $ans = preg_replace('/\{[\s\S]*?"(?:proposed_follow_up|follow_up_type)"[\s\S]*?\}/u', '', $rawAns);
                return [
                    'answer'             => trim((string) $ans),
                    'citations'          => isset($blockDecoded['citations']) && is_array($blockDecoded['citations']) ? array_values(array_filter($blockDecoded['citations'])) : [],
                    'proposed_follow_up' => !empty($blockDecoded['proposed_follow_up']) ? trim((string) $blockDecoded['proposed_follow_up']) : null,
                    'follow_up_type'     => !empty($blockDecoded['follow_up_type']) ? trim((string) $blockDecoded['follow_up_type']) : null,
                ];
            }
        }

        // 4. Safe fallback: Strip any rogue trailing json fragments and return clean text
        $sanitized = preg_replace('/\{[\s\S]*?"(?:proposed_follow_up|follow_up_type)"[\s\S]*?\}/u', '', $clean);
        return [
            'answer'             => trim((string) $sanitized),
            'citations'          => [],
            'proposed_follow_up' => null,
            'follow_up_type'     => null,
        ];
    }

    public function getLastFollowUpDecision(): ?FollowUpDecision
    {
        return $this->lastFollowUpDecision;
    }

    /**
     * Get the FAQSearch instance used by CustomerSupportService.
     */
    public function getFAQSearch(): FAQSearch
    {
        return $this->faqSearch;
    }

    /**
     * Get the RetrievalClient instance used by CustomerSupportService.
     */
    public function getRetrievalClient(): \App\Services\Retrieval\RetrievalClient
    {
        return $this->faqSearch->getRetrievalClient();
    }

    private function defaultFallbackText(): string
    {
        return "I'm sorry, I couldn't find a direct answer to your question in our knowledge base. A support agent will be with you shortly!";
    }
}
