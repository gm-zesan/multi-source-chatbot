<?php

declare(strict_types=1);

namespace App\AI\Orchestration;

use App\AI\Context\ClarificationManager;
use App\AI\Context\ContextualQueryBuilder;
use App\AI\Decision\Contracts\DecisionEngineInterface;
use App\AI\Decision\DTOs\DecisionRequest;
use App\AI\Decision\UnifiedOrchestrator;
use App\AI\DTOs\FollowUpDecision;
use App\AI\Guards\ActionSafetyService;
use App\AI\Guards\ChannelAccessGuard;
use App\AI\Guards\FollowUpPolicyManager;
use App\AI\Guards\InboundQuerySecurityGuard;
use App\AI\Guards\SemanticAnswerabilityGate;
use App\AI\LLM\AgentOutputParser;
use App\AI\LLM\LLMClient;
use App\AI\Routing\RouteType;
use App\AI\Routing\RoutingResult;
use App\AI\Tools\BusinessAnalyticsTool;
use App\AI\Tools\ExcelAnalyticsTool;
use App\AI\Tools\KnowledgeRetrievalTool;
use App\Events\AITelemetryRecorded;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Analytics\AnalyticsClient;
use App\Services\Business\BusinessSourceOfTruthService;
use App\Services\Chat\ConversationService;
use App\Services\Commerce\OrderCaptureService;
use App\Services\FAQ\FAQSearch;
use App\Services\Memory\ConversationMemoryService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class CustomerSupportService
{
    /**
     * Standard graceful refusal for unauthorized customer-channel analytics requests (AC-14, AC-20, AC-21, AC-38).
     */
    public const CUSTOMER_ANALYTICS_DENIAL_MESSAGE = InboundQuerySecurityGuard::CUSTOMER_ANALYTICS_DENIAL_MESSAGE;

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
    private readonly KnowledgeRetrievalTool $knowledgeRetrievalTool;
    private readonly BusinessAnalyticsTool $businessAnalyticsTool;
    private readonly ExcelAnalyticsTool $excelAnalyticsTool;
    private readonly ChannelAccessGuard $accessGuard;
    private readonly SellerActionHandler $sellerActionHandler;
    private readonly CustomerOrderFastPath $orderFastPath;
    private readonly CustomerAnalyticsRouteHandler $analyticsRouteHandler;
    private readonly SupportAgentDispatcher $agentDispatcher;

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
        ?KnowledgeRetrievalTool $knowledgeRetrievalTool = null,
        ?BusinessAnalyticsTool $businessAnalyticsTool = null,
        ?ExcelAnalyticsTool $excelAnalyticsTool = null,
        ?ChannelAccessGuard $accessGuard = null,
        ?SellerActionHandler $sellerActionHandler = null,
        ?CustomerOrderFastPath $orderFastPath = null,
        ?CustomerAnalyticsRouteHandler $analyticsRouteHandler = null,
        ?SupportAgentDispatcher $agentDispatcher = null,
    ) {
        if ($businessAnalyticsTool !== null) {
            app()->instance(BusinessAnalyticsTool::class, $businessAnalyticsTool);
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
        $this->knowledgeRetrievalTool = $knowledgeRetrievalTool ?? new KnowledgeRetrievalTool($this->faqSearch);
        $this->businessAnalyticsTool = $businessAnalyticsTool ?? app(BusinessAnalyticsTool::class);
        $this->excelAnalyticsTool = $excelAnalyticsTool ?? app(ExcelAnalyticsTool::class);

        $this->accessGuard = $accessGuard ?? app(ChannelAccessGuard::class);
        $this->sellerActionHandler = $sellerActionHandler ?? new SellerActionHandler(
            $this->actionSafety,
            $this->sellerEmailService,
            $this->llmClient,
        );
        $this->orderFastPath = $orderFastPath ?? app(CustomerOrderFastPath::class);
        $this->analyticsRouteHandler = $analyticsRouteHandler ?? app(CustomerAnalyticsRouteHandler::class);
        $this->agentDispatcher = $agentDispatcher ?? new SupportAgentDispatcher(
            $this->clarificationManager,
            $this->followUpPolicyManager,
        );
    }

    /**
     * Determine route using UnifiedDecisionEngine.
     */
    public function determineRoute(string $query, ?Conversation $conversation, int $workspaceId, bool $isCustomer): RoutingResult
    {
        $tStart = microtime(true);

        $actionMatch = $this->sellerActionHandler->matchDeterministicActionRoute($query);
        if ($actionMatch !== null) {
            return $actionMatch;
        }

        $compactContext = null;
        if ($conversation !== null && $conversation->exists) {
            $messages = $conversation->messages()->latest('id')->take(3)->get()->reverse();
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

        $decisionEngine = app(DecisionEngineInterface::class);
        $decisionRequest = new DecisionRequest(
            query: $query,
            workspaceId: $workspaceId,
            user: Auth::user(),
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

    public function generateReply(Conversation $conversation, string $query, ?int $workspaceId = null): string
    {
        $accountWorkspaceId = $this->accessGuard->resolveAccountWorkspaceId($conversation);

        if ($accountWorkspaceId === null) {
            Log::error('[CustomerSupportService] Tenant resolution failed: conversation has no valid associated channel account workspace', [
                'conversation_id'       => $conversation->id,
                'channel_account_id'    => $conversation->channel_account_id,
                'supplied_workspace_id' => $workspaceId,
            ]);

            return $this->defaultFallbackText();
        }

        if ($workspaceId !== null && (int) $workspaceId !== $accountWorkspaceId) {
            Log::warning('[CustomerSupportService] Tenant mismatch rejected: supplied workspace_id does not match conversation channel_account workspace_id', [
                'conversation_id'       => $conversation->id,
                'channel_account_id'    => $conversation->channel_account_id,
                'channel_workspace_id'  => $accountWorkspaceId,
                'supplied_workspace_id' => $workspaceId,
            ]);

            return $this->defaultFallbackText();
        }

        $pendingResolved = $this->sellerActionHandler->resolvePendingAction($conversation, $query, $accountWorkspaceId);
        if ($pendingResolved !== null) {
            return $pendingResolved['reply'];
        }

        $isCustomer = $this->isCustomerChannel($conversation);

        if ($isCustomer && $this->hasInternalWorkforceOrFinancialIntent($query)) {
            Log::info('[CustomerSupportService] Inbound customer workforce/financial inquiry blocked by P0 Security Barrier', [
                'conversation_id' => $conversation->id,
                'query'           => $query,
            ]);

            return self::CUSTOMER_ANALYTICS_DENIAL_MESSAGE;
        }

        $actionRoute = $this->sellerActionHandler->matchDeterministicActionRoute($query);
        if ($actionRoute !== null && $actionRoute->isAction()) {
            $reply = $this->sellerActionHandler->executeActionRoute($conversation, $query, $accountWorkspaceId);
            $this->saveOutboundReply($conversation, $reply, ['route' => 'action', 'reply' => $reply]);

            return $reply;
        }

        $channelSlug = $conversation->channelAccount?->channel?->slug ?? 'web';
        $result = $this->processUnifiedTurn(
            query: $query,
            workspaceId: $accountWorkspaceId,
            user: Auth::user(),
            conversation: $conversation,
            channelSlug: $channelSlug,
            isCustomer: $isCustomer,
        );
        $reply = $result['reply'] ?? $this->defaultFallbackText();

        $this->saveOutboundReply($conversation, $reply, $result);

        return $reply;
    }

    /**
     * Authoritative unified orchestration entry point shared across live channels and Simulator.
     *
     * @return array<string, mixed>
     */
    public function processUnifiedTurn(
        string $query,
        int $workspaceId,
        ?\App\Models\User $user = null,
        ?Conversation $conversation = null,
        string $channelSlug = 'simulator',
        ?bool $isCustomer = null,
    ): array {
        return app(UnifiedOrchestrator::class)->process(
            query: $query,
            workspaceId: $workspaceId,
            user: $user,
            conversation: $conversation,
            channelSlug: $channelSlug,
            isCustomer: $isCustomer,
        );
    }

    public function saveOutboundReply(Conversation $conversation, string $replyText, array $deliveryResponse = []): Message
    {
        $replyText = preg_replace('/\s*\[(?:Doc|doc)\s*\d+(?:\s*:[^\]]*)?\]/u', '', $replyText) ?? $replyText;
        $replyText = trim(preg_replace('/[ \t]+([।.,!?;:])/u', '$1', $replyText) ?? $replyText);

        return $this->conversationService->saveOutgoing(
            conversation: $conversation,
            message: $replyText,
            response: array_merge($deliveryResponse, [
                'source'      => 'customer_support_agent',
                'router_type' => 'unified_orchestrator',
                'provider'    => config('ai.default', 'deepseek'),
                'model'       => config('ai.default_model', 'deepseek-chat'),
            ]),
        );
    }

    public function handleConversation(Conversation $conversation, Message $message, array $deliveryResponse = []): ?Message
    {
        $workspaceId = $this->accessGuard->resolveAccountWorkspaceId($conversation);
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

        $result = $this->handleQuery(query: $message->body, workspaceId: $workspaceId, conversation: $conversation);
        $replyText = $result['reply'] ?? '';
        if (trim($replyText) === '') {
            return null;
        }

        $llmUsage = [
            'prompt_tokens'     => $result['raw_llm_response']['prompt_tokens'] ?? 0,
            'completion_tokens' => $result['raw_llm_response']['completion_tokens'] ?? 0,
            'total_tokens'      => $result['raw_llm_response']['total_tokens'] ?? 0,
            'router_tokens'     => $result['raw_llm_response']['router_tokens'] ?? [],
            'agent_tokens'      => $result['raw_llm_response']['agent_tokens'] ?? [],
        ];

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
                'llm_usage'              => $llmUsage,
            ]),
        );

        try {
            event(new AITelemetryRecorded(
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
                    'llm_usage'              => $llmUsage,
                    'provider'               => config('ai.default', 'deepseek'),
                    'model'                  => config('ai.default_model', 'deepseek-chat'),
                ],
                workspaceId: $workspaceId,
            ));
        } catch (\Throwable $e) {
            Log::warning('[CustomerSupportService] Telemetry dispatch failed safely (Observer pattern): ' . $e->getMessage());
        }

        if (($result['route'] ?? '') !== 'order_status') {
            try {
                app(OrderCaptureService::class)->extractAndCapture(
                    conversation: $conversation,
                    userMessage: $message->body,
                    aiResponse: $replyText,
                );
            } catch (\Throwable $eOrder) {
                Log::warning('[CustomerSupportService] Order capture extraction non-fatal failure: ' . $eOrder->getMessage());
            }
        }

        try {
            app(LeadIntelligenceService::class)->classifyAndTagConversation(conversation: $conversation, force: true);
        } catch (\Throwable $eIntelligence) {
            Log::warning('[CustomerSupportService] AI Lead Intelligence non-fatal failure: ' . $eIntelligence->getMessage());
        }

        return $savedMessage;
    }

    /**
     * Process an isolated query (e.g. from Chat Simulator, webhooks, or tests).
     *
     * @return array<string, mixed>
     */
    public function handleQuery(string $query, int $workspaceId, ?Conversation $conversation = null): array
    {
        $this->agentDispatcher->lastLlmUsage = null;
        $tStart = microtime(true);

        if ($workspaceId <= 0) {
            Log::error('[CustomerSupportService] handleQuery called with invalid workspace_id', ['workspace_id' => $workspaceId]);

            return $this->buildDirectContractResponse($this->defaultFallbackText(), 'fallback', 0.0, false, 'invalid_workspace_id', $tStart);
        }

        if ($conversation !== null) {
            $convWsId = $this->accessGuard->resolveAccountWorkspaceId($conversation);
            if ($convWsId !== null && $convWsId !== $workspaceId) {
                Log::warning('[CustomerSupportService] handleQuery tenant mismatch rejected', [
                    'conversation_id'              => $conversation->id,
                    'channel_account_workspace_id' => $convWsId,
                    'supplied_workspace_id'        => $workspaceId,
                ]);

                return $this->buildDirectContractResponse($this->defaultFallbackText(), 'fallback', 0.0, false, 'tenant_mismatch', $tStart);
            }

            $pendingResolved = $this->sellerActionHandler->resolvePendingAction($conversation, $query, $workspaceId);
            if ($pendingResolved !== null) {
                return $this->buildDirectContractResponse($pendingResolved['reply'], 'action', 1.0, true, $pendingResolved['intent'], $tStart);
            }
        }

        $isCustomer = $this->isCustomerChannel($conversation);

        if ($isCustomer && $this->hasInternalWorkforceOrFinancialIntent($query)) {
            Log::info('[CustomerSupportService] handleQuery customer workforce/financial query blocked by P0 Security Barrier', [
                'conversation_id' => $conversation?->id,
                'query'           => $query,
            ]);

            return $this->buildDirectContractResponse(self::CUSTOMER_ANALYTICS_DENIAL_MESSAGE, 'analytics_denied', 1.0, true, 'customer_analytics_blocked', $tStart);
        }

        if ($isCustomer && ($orderFastResult = $this->orderFastPath->tryResolve($query, $workspaceId, $conversation)) !== null) {
            return $this->buildDirectContractResponse($orderFastResult['reply'], $orderFastResult['route'], 1.0, true, $orderFastResult['intent'], $tStart);
        }

        $tRouterStart = microtime(true);
        $routingResult = $this->determineRoute($query, $conversation, $workspaceId, $isCustomer);
        $routerLatencyMs = round((microtime(true) - $tRouterStart) * 1000, 2);

        if ($isCustomer && $routingResult->isAnalytics()) {
            Log::info('[CustomerSupportService] handleQuery customer ANALYTICS route intercepted by P0 Security Barrier', [
                'conversation_id' => $conversation?->id,
                'query'           => $query,
            ]);

            return $this->buildDirectContractResponse(
                self::CUSTOMER_ANALYTICS_DENIAL_MESSAGE,
                'analytics_denied',
                $routingResult->confidence,
                true,
                'customer_analytics_blocked',
                $tStart,
                $routerLatencyMs
            );
        }

        // M2 Context Resolution & Ambiguity Clarification
        $contextResult = null;
        $contextResolutionMs = 0.0;
        $contextualSignal = null;
        if ($routingResult->isKnowledge() || $routingResult->isUncertain()) {
            $tCtxStart = microtime(true);
            $contextResult = $this->contextualQueryBuilder->resolveContext($query, $conversation);
            $contextResolutionMs = round((microtime(true) - $tCtxStart) * 1000, 2);
            $contextualSignal = $contextResult->resolvedQuery ?? ($contextResult->activeTopic ?? null);

            if ($contextResult->needsClarification()) {
                $tClarStart = microtime(true);
                $clarificationResult = $this->clarificationManager->handleAmbiguity(
                    conversation: $conversation,
                    rawQuery: $query,
                    contextResult: $contextResult,
                    workspaceId: $workspaceId,
                );
                $clarificationMs = round((microtime(true) - $tClarStart) * 1000, 2);
                $totalE2eMs = round((microtime(true) - $tStart) * 1000, 2);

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

        // M3 Memory & Live Business Context
        $memoryContext = null;
        $memoryRetrievalMs = 0.0;
        $businessContext = null;
        $businessContextMs = 0.0;
        if (! $routingResult->isAnalytics() && ! $routingResult->isAction()) {
            $tMemStart = microtime(true);
            $memoryContext = $this->memoryService->retrieveContext($conversation, $query, $workspaceId, $contextResult);
            $memoryRetrievalMs = round((microtime(true) - $tMemStart) * 1000, 2);

            $tBizStart = microtime(true);
            $effectiveBizQuery = ($contextResult !== null && $contextResult->isResolved() && ! empty($contextResult->resolvedQuery))
                ? $contextResult->resolvedQuery
                : $query;
            $businessContext = $this->businessService->buildBusinessContext($effectiveBizQuery, $conversation, $workspaceId);
            $businessContextMs = round((microtime(true) - $tBizStart) * 1000, 2);
        }

        // Knowledge Retrieval & Semantic Answerability Gate
        $retrievalHits = new Collection();
        $topHit = null;
        $answered = false;
        $answerabilityDecision = null;
        $groundedHits = new Collection();
        $knowledgeRetrievalMs = 0.0;
        $answerabilityMs = 0.0;

        if ($routingResult->isKnowledge() || $routingResult->isUncertain()) {
            $tRetStart = microtime(true);
            $retrievalHits = $this->knowledgeRetrievalTool->execute($query, $workspaceId, $conversation, $contextualSignal, 5);
            $knowledgeRetrievalMs = round((microtime(true) - $tRetStart) * 1000, 2);

            $tGateStart = microtime(true);
            $answerabilityDecision = $this->answerabilityGate->evaluate($contextualSignal ?? $query, $retrievalHits, $routingResult, $workspaceId);
            $answerabilityMs = round((microtime(true) - $tGateStart) * 1000, 2);

            $topHit = $answerabilityDecision->topHit();
            $answered = $answerabilityDecision->isConfident();
            $groundedHits = $answerabilityDecision->groundedHits;
        }

        // Dispatch Route Handler
        $tLlmStart = microtime(true);
        $analyticsClarificationOptions = [];
        $hasProductContext = $this->isProductOrInventoryQuery($query)
            || $this->isProductOrInventoryQuery($contextualSignal ?? '')
            || ($contextResult !== null && $contextResult->isResolved())
            || ! empty($conversation?->metadata['active_product']);

        $conv = $conversation ?? new Conversation();
        if (! $routingResult->isUncertain() && ! $routingResult->isOod()) {
            $this->resetUncertainCount($conv);
        }

        $replyText = match ($routingResult->route) {
            RouteType::KNOWLEDGE => ($answerabilityDecision !== null && $answerabilityDecision->isAmbiguous())
                ? $this->agentDispatcher->executeUncertainRoute($conv, $query, $routingResult)
                : (
                    ($answerabilityDecision !== null && $answerabilityDecision->isUnanswerable()
                        && empty($businessContext) && empty($memoryContext)
                        && ! $this->agentDispatcher->isMemoryOrIdentityQuery($query) && ! $hasProductContext)
                    ? $this->agentDispatcher->executeOodRoute($conversation)
                    : $this->agentDispatcher->processAgentFollowUp(
                        rawAgentOutput: $this->agentDispatcher->promptKnowledgeAgent(
                            $conversation,
                            $query,
                            $workspaceId,
                            $groundedHits,
                            $memoryContext,
                            $businessContext,
                            $this->defaultFallbackText()
                        ),
                        route: RouteType::KNOWLEDGE,
                        query: $query,
                        conversation: $conversation,
                        contextResult: $contextResult,
                        answerabilityDecision: $answerabilityDecision,
                        businessContext: $businessContext,
                    )
                ),
            RouteType::CHAT => $this->agentDispatcher->processAgentFollowUp(
                rawAgentOutput: $this->agentDispatcher->promptConversationalAgent(
                    $conversation,
                    $query,
                    $memoryContext,
                    $businessContext
                ),
                route: RouteType::CHAT,
                query: $query,
                conversation: $conversation,
                contextResult: $contextResult,
                businessContext: $businessContext,
            ),
            RouteType::ANALYTICS => (function () use ($conv, $query, $workspaceId, &$analyticsClarificationOptions) {
                $analyticsOut = $this->analyticsRouteHandler->execute(
                    conversation: $conv,
                    query: $query,
                    workspaceId: $workspaceId,
                    accessGuard: $this->accessGuard,
                    analyticsClient: $this->analyticsClient,
                    businessAnalyticsTool: $this->businessAnalyticsTool,
                    excelAnalyticsTool: $this->excelAnalyticsTool,
                    defaultFallbackText: $this->defaultFallbackText(),
                );
                $analyticsClarificationOptions = $analyticsOut['clarification_options'];

                return $analyticsOut['report'];
            })(),
            RouteType::ACTION => $this->sellerActionHandler->executeActionRoute($conv, $query, $workspaceId),
            RouteType::OOD => $this->agentDispatcher->executeOodRoute($conversation),
            RouteType::UNCERTAIN => $this->agentDispatcher->executeUncertainRoute($conv, $query, $routingResult),
        };
        $llmGenerationMs = round((microtime(true) - $tLlmStart) * 1000, 2);
        $totalE2eMs = round((microtime(true) - $tStart) * 1000, 2);

        $suggestions = ! empty($analyticsClarificationOptions)
            ? $analyticsClarificationOptions
            : ($routingResult->isUncertain() || ($answerabilityDecision !== null && $answerabilityDecision->isAmbiguous())
                ? $this->getClarificationSuggestions($query)
                : ($routingResult->isAction() && str_contains($replyText, 'মেইলটি পাঠাবো?')
                    ? ['হ্যাঁ, পাঠান', 'না, বাতিল করুন']
                    : []));
        $sources = $routingResult->isKnowledge() ? $this->formatGroundedSources($groundedHits, $query) : [];
        $isHandoff = (! empty($conversation?->metadata['handoff_to_human']))
            || (stripos($replyText, 'team member will contact you') !== false);

        $retrievalTelemetry = [];
        if ($routingResult->isKnowledge() && method_exists($this->faqSearch, 'getLastTelemetry')) {
            try {
                $retrievalTelemetry = (array) $this->faqSearch->getLastTelemetry();
            } catch (\Throwable) {
                $retrievalTelemetry = [];
            }
        }

        $usage = $this->agentDispatcher->lastLlmUsage;
        $agentPromptTokens = $usage?->promptTokens ?? 0;
        $agentCompletionTokens = $usage?->completionTokens ?? 0;
        $routerPromptTokens = (int) ($routingResult->routerUsage['prompt_tokens'] ?? 0);
        $routerCompletionTokens = (int) ($routingResult->routerUsage['completion_tokens'] ?? 0);
        $retPromptTokens = (int) ($retrievalTelemetry['llm_usage']['prompt_tokens'] ?? $retrievalTelemetry['prompt_tokens'] ?? 0);
        $retCompletionTokens = (int) ($retrievalTelemetry['llm_usage']['completion_tokens'] ?? $retrievalTelemetry['completion_tokens'] ?? 0);

        $promptTokens = $agentPromptTokens + $routerPromptTokens + $retPromptTokens;
        $completionTokens = $agentCompletionTokens + $routerCompletionTokens + $retCompletionTokens;
        $totalTokens = $promptTokens + $completionTokens;

        return [
            'reply'                  => $replyText ?: $this->defaultFallbackText(),
            'route'                  => $routingResult->route->value,
            'confidence'             => $routingResult->confidence,
            'suggestions'            => $suggestions,
            'sources'                => $sources,
            'is_handoff'             => $isHandoff,
            'memory_context'         => $memoryContext,
            'business_context'       => $businessContext,
            'retrieval_hits'         => $retrievalHits,
            'top_hit'                => $topHit,
            'answered'               => $answered,
            'answerability_decision' => $answerabilityDecision?->toArray(),
            'follow_up_decision'     => $this->getLastFollowUpDecision()?->toArray(),
            'raw_llm_response'       => [
                'provider'                 => config('ai.default', 'deepseek'),
                'model'                    => config('ai.default_model', 'deepseek-chat'),
                'raw_reply_text'           => $replyText,
                'prompt_tokens'            => $promptTokens,
                'completion_tokens'        => $completionTokens,
                'total_tokens'             => $totalTokens,
                'router_tokens'            => [
                    'prompt_tokens'     => $routerPromptTokens,
                    'completion_tokens' => $routerCompletionTokens,
                    'total_tokens'      => $routerPromptTokens + $routerCompletionTokens,
                ],
                'agent_tokens'             => [
                    'prompt_tokens'     => $agentPromptTokens,
                    'completion_tokens' => $agentCompletionTokens,
                    'total_tokens'      => $agentPromptTokens + $agentCompletionTokens,
                ],
                'grounded_documents_count' => $groundedHits->count(),
                'grounded_faq_questions'   => $groundedHits->map(fn ($h) => $h->faq?->question)->values()->all(),
            ],
            'routing_telemetry'      => array_merge($routingResult->toArray(), [
                'router_latency_ms' => $routerLatencyMs,
                'total_e2e_ms'      => $totalE2eMs,
            ]),
            'lexicon_telemetry'      => $retrievalTelemetry,
            'latency_breakdown'      => [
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

    public function getClarificationSuggestions(string $query): array
    {
        return $this->agentDispatcher->getClarificationSuggestions($query);
    }

    public function formatGroundedSources(Collection $retrievalHits, string $query = ''): array
    {
        return $this->agentDispatcher->formatGroundedSources($retrievalHits, $query);
    }

    public function isGeneralConceptualQuery(string $query): bool
    {
        return $this->agentDispatcher->isGeneralConceptualQuery($query);
    }

    public function isProductOrInventoryQuery(string $query): bool
    {
        return $this->agentDispatcher->isProductOrInventoryQuery($query);
    }

    public function isCustomerChannel(?Conversation $conversation): bool
    {
        return $this->accessGuard->isCustomerChannel($conversation);
    }

    public function hasInternalWorkforceOrFinancialIntent(string $query): bool
    {
        return InboundQuerySecurityGuard::hasInternalWorkforceOrFinancialIntent($query);
    }

    public function isAuthenticatedOwnerOrManager(?int $workspaceId = null): bool
    {
        return $this->accessGuard->isAuthenticatedOwnerOrManager($workspaceId);
    }

    public function isAuthorizedOwnerOrManager(int $workspaceId, ?Conversation $conversation = null): bool
    {
        return $this->accessGuard->isAuthorizedOwnerOrManager($workspaceId, $conversation);
    }

    public function parseAgentOutput(string $rawOutput): array
    {
        return AgentOutputParser::parse($rawOutput);
    }

    public function getLastFollowUpDecision(): ?FollowUpDecision
    {
        return $this->agentDispatcher->lastFollowUpDecision;
    }

    public function getFAQSearch(): FAQSearch
    {
        return $this->faqSearch;
    }

    public function getRetrievalClient(): \App\Services\Retrieval\RetrievalClient
    {
        return $this->faqSearch->getRetrievalClient();
    }

    private function executeAnalyticsRoute(
        Conversation $conversation,
        string $query,
        int $workspaceId,
        RoutingResult $routingResult,
    ): string {
        $analyticsOut = $this->analyticsRouteHandler->execute(
            conversation: $conversation,
            query: $query,
            workspaceId: $workspaceId,
            accessGuard: $this->accessGuard,
            analyticsClient: $this->analyticsClient,
            businessAnalyticsTool: $this->businessAnalyticsTool,
            excelAnalyticsTool: $this->excelAnalyticsTool,
            defaultFallbackText: $this->defaultFallbackText(),
        );

        return $analyticsOut['report'];
    }

    private function resetUncertainCount(Conversation $conversation): void
    {
        $metadata = $conversation->metadata ?? [];
        if ($conversation->exists && ! empty($metadata['uncertain_count'])) {
            $metadata['uncertain_count'] = 0;
            $conversation->metadata = $metadata;
            $conversation->save();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDirectContractResponse(
        string $replyText,
        string $route,
        float $confidence,
        bool $answered,
        string $intent,
        float $tStart,
        float $routerMs = 0.0
    ): array {
        $totalE2eMs = round((microtime(true) - $tStart) * 1000, 2);

        return [
            'reply'                  => $replyText,
            'route'                  => $route,
            'confidence'             => $confidence,
            'suggestions'            => [],
            'sources'                => [],
            'is_handoff'             => false,
            'memory_context'         => null,
            'business_context'       => null,
            'retrieval_hits'         => new Collection(),
            'top_hit'                => null,
            'answered'               => $answered,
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
                'route'        => $route,
                'confidence'   => $confidence,
                'intent'       => $intent,
                'total_e2e_ms' => $totalE2eMs,
            ],
            'lexicon_telemetry'      => [],
            'latency_breakdown'      => [
                'router_ms'    => $routerMs,
                'total_e2e_ms' => $totalE2eMs,
                'total_ms'     => $totalE2eMs,
            ],
        ];
    }

    private function defaultFallbackText(): string
    {
        return "I'm sorry, I couldn't find a direct answer to your question in our knowledge base. A support agent will be with you shortly!";
    }
}
