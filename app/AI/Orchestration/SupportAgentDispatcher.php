<?php

declare(strict_types=1);

namespace App\AI\Orchestration;

use App\AI\Agents\ConversationalSupportAgent;
use App\AI\Agents\KnowledgeSupportAgent;
use App\AI\Context\ClarificationManager;
use App\AI\DTOs\ContextualResolutionResult;
use App\AI\DTOs\FollowUpDecision;
use App\AI\Guards\FollowUpPolicyManager;
use App\AI\LLM\AgentOutputParser;
use App\AI\Routing\RouteType;
use App\AI\Routing\RoutingResult;
use App\Models\Conversation;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Dispatches Knowledge, Chat, Uncertain, and OOD agent turns with multi-provider fallback,
 * grounded source formatting, and follow-up policy evaluation.
 */
class SupportAgentDispatcher
{
    public ?\Laravel\Ai\Responses\Data\Usage $lastLlmUsage = null;
    public ?FollowUpDecision $lastFollowUpDecision = null;

    public function __construct(
        private readonly ClarificationManager $clarificationManager,
        private readonly FollowUpPolicyManager $followUpPolicyManager,
    ) {}

    public function promptKnowledgeAgent(
        ?Conversation $conversation,
        string $query,
        int $workspaceId,
        Collection $retrievedHits,
        ?string $memoryContext = null,
        ?string $businessContext = null,
        string $defaultFallbackText = '',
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

        try {
            $response = $agent->prompt($query, provider: $primaryProvider, model: $primaryModel);
            $this->lastLlmUsage = $response->usage ?? null;

            return KnowledgeSupportAgent::sanitizeUnsupportedContactDetails(
                (string) $response,
                $retrievedHits,
                $businessContext
            );
        } catch (\Throwable $ePrimary) {
            Log::warning('[SupportAgentDispatcher] Primary provider failed, attempting fallback provider', [
                'primary_provider'  => $primaryProvider,
                'fallback_provider' => $fallbackProvider,
                'error'             => $ePrimary->getMessage(),
                'workspace_id'      => $workspaceId,
            ]);

            if (! empty($fallbackProvider) && $fallbackProvider !== $primaryProvider) {
                try {
                    $response = $agent->prompt($query, provider: $fallbackProvider, model: $fallbackModel);

                    return KnowledgeSupportAgent::sanitizeUnsupportedContactDetails(
                        (string) $response,
                        $retrievedHits,
                        $businessContext
                    );
                } catch (\Throwable $eFallback) {
                    Log::warning('[SupportAgentDispatcher] Fallback provider also failed', [
                        'fallback_provider' => $fallbackProvider,
                        'error'             => $eFallback->getMessage(),
                    ]);
                }
            }

            return $this->buildDeterministicKnowledgeFallback($retrievedHits, $businessContext, $defaultFallbackText);
        }
    }

    public function promptConversationalAgent(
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

        try {
            $response = $agent->prompt($query, provider: $primaryProvider, model: $primaryModel);
            $this->lastLlmUsage = $response->usage ?? null;
            $text = trim((string) preg_replace('/<think>.*?<\/think>\s*/is', '', trim((string) $response)));
            if ($text !== '') {
                return $text;
            }
        } catch (\Throwable $ePrimary) {
            Log::warning('[SupportAgentDispatcher] Primary conversational agent failed, attempting fallback', [
                'primary_provider'  => $primaryProvider,
                'fallback_provider' => $fallbackProvider,
                'error'             => $ePrimary->getMessage(),
            ]);
        }

        if (! empty($fallbackProvider) && $fallbackProvider !== $primaryProvider) {
            try {
                $fallbackResp = $agent->prompt($query, provider: $fallbackProvider, model: $fallbackModel);
                $fallbackText = trim((string) preg_replace('/<think>.*?<\/think>\s*/is', '', trim((string) $fallbackResp)));
                if ($fallbackText !== '') {
                    return $fallbackText;
                }
            } catch (\Throwable $eFallback) {
                Log::warning('[SupportAgentDispatcher] Fallback conversational provider also failed', [
                    'fallback_provider' => $fallbackProvider,
                    'error'             => $eFallback->getMessage(),
                ]);
            }
        }

        return 'হ্যালো! আপনাকে কীভাবে সাহায্য করতে পারি?';
    }

    public function executeOodRoute(?Conversation $conversation): string
    {
        if ($conversation !== null && $conversation->exists && ! empty($conversation->metadata['pending_clarification'])) {
            $metadata = $conversation->metadata;
            unset($metadata['pending_clarification']);
            $conversation->metadata = $metadata;
            $conversation->save();
        }

        if ($conversation?->workspace_id) {
            $wsId = (int) $conversation->workspace_id;
            $custom = Cache::remember("ws_{$wsId}_ood_msg", 60, function () use ($wsId) {
                $ws = Workspace::find($wsId);

                return $ws?->settings['ood_refusal_message'] ?? null;
            });
            if (! empty($custom) && is_string($custom)) {
                return trim($custom);
            }
        }

        return 'দুঃখিত, এই বিষয়টি আমাদের কাস্টমার সাপোর্ট নলেজ বেসের আওতাভুক্ত নয়। আমাদের সার্ভিস বা অ্যাকাউন্ট সম্পর্কিত কোনো প্রশ্ন থাকলে জানান, অথবা আমি আপনাকে একজন সাপোর্ট স্পেশালিস্টের সাথে যুক্ত করে দিতে পারি।';
    }

    public function executeUncertainRoute(
        Conversation $conversation,
        string $query,
        RoutingResult $routingResult,
    ): string {
        if ($routingResult->securityStatus === 'blocked_mutation') {
            return 'এই ধরনের পরিবর্তন করার সুবিধা বর্তমানে সক্রিয় নেই।';
        }

        $metadata = $conversation->metadata ?? [];
        $uncertainCount = ($metadata['uncertain_count'] ?? 0) + 1;
        $metadata['uncertain_count'] = $uncertainCount;

        if ($uncertainCount >= 3) {
            $metadata['uncertain_count'] = 0;
            $metadata['handoff_to_human'] = true;
            $metadata['handoff_reason'] = '3_consecutive_uncertain_turns';
            $conversation->metadata = $metadata;
            if ($conversation->exists) {
                $conversation->save();
            }

            return 'Our team member will contact you soon.';
        }

        $conversation->metadata = $metadata;
        if ($conversation->exists) {
            $conversation->save();
        }

        $clarification = $routingResult->signals['clarification'] ?? null;
        if (is_array($clarification) && ! empty($clarification['question'])) {
            return (string) $clarification['question'];
        }

        return $this->clarificationManager->handleAnalyticAmbiguity(
            conversation: $conversation,
            rawQuery: $query,
            routingResult: $routingResult,
        );
    }

    public function processAgentFollowUp(
        string $rawAgentOutput,
        RouteType|string $route,
        string $query,
        ?Conversation $conversation = null,
        ?ContextualResolutionResult $contextResult = null,
        ?object $answerabilityDecision = null,
        ?string $businessContext = null,
    ): string {
        $parsed = AgentOutputParser::parse($rawAgentOutput);
        $proposedFollowUp = $parsed['proposed_follow_up'];
        $followUpType = $parsed['follow_up_type'];

        $routeStr = $route instanceof RouteType ? $route->value : strtolower((string) $route);
        if ($proposedFollowUp === null && $routeStr === RouteType::KNOWLEDGE->value) {
            $proposal = $this->followUpPolicyManager->buildDeterministicProposal($query, $parsed['answer'], $businessContext);
            $proposedFollowUp = $proposal['proposed_follow_up'];
            $followUpType = $proposal['follow_up_type'];
        }

        $decision = $this->followUpPolicyManager->evaluate(
            rawAnswer: $parsed['answer'],
            proposedFollowUp: $proposedFollowUp,
            followUpType: $followUpType,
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
     * @return array<int, array{id: string, question: string, category: string, score: float}>
     */
    public function formatGroundedSources(Collection $retrievalHits, string $query = ''): array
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

    public function isGeneralConceptualQuery(string $query): bool
    {
        $qLower = mb_strtolower(trim($query));

        if (preg_match('/\b(same|ek jinish|ek|different|alada|difference|versus|vs|তুলনা|পার্থক্য)\b/u', $qLower)
            && preg_match('/\b(login|signin|sign in|signup|sign up|register|registration|api|webhook|json|xml|http|https|rest|graphql|sync|async)\b/u', $qLower)) {
            return true;
        }

        if (preg_match('/^(what is|what are|what does|explain|how does|ki|কী|কাকে বলে|বলতে কি বোঝায়)\s+([\p{L}\p{M}\w\s-]{0,25}\s+)?(json|api|webhook|rest|graphql|sla|uptime|oauth|jwt|http|https|tls|ssl|mvc|orm|database|cloud|saas|paas|iaas)\b/u', $qLower)) {
            return true;
        }

        if (preg_match('/^(tahole|taile|তাহলে|and|ar|আর|what about|how about)\s+(ki\s+)?(login|signin|sign in|signup|sign up|register|registration|api|webhook|json|xml|http|https|rest|graphql)\b/u', $qLower)) {
            return true;
        }

        return false;
    }

    public function isMemoryOrIdentityQuery(string $query): bool
    {
        return (bool) preg_match('/(আমার\s*(?:পূর্বের|আগের|বর্তমান|পছন্দের|ডিফল্ট)?\s*(?:তথ্য|অর্ডার|পছন্দ|প্রোফাইল|হিস্ট্রি|রেকর্ড)|amar\s*(?:order|profile|preference|history|record)|আমার\s*প্রোফাইল|amar\s*profile|মনে\s*আছে|mone\s*ache|previous\s*order|my\s*order|my\s*profile|my\s*preference|my\s*history|remember\s*me|who\s*am\s*i|amar\s*nam|আমার\s*নাম)/ui', $query);
    }

    public function isProductOrInventoryQuery(string $query): bool
    {
        return (bool) preg_match('/(?:^|[^\p{L}\p{N}])(?:(?:ki\s*ki|কি\s*কি|kono|কোনো|কোন)\s+[\p{L}\p{N}\-_]+(?:\s+[\p{L}\p{N}\-_]+)?\s+(?:ache|pawa\s*jabe|available|আছে|পাওয়া\s*যাবে)|[\p{L}\p{N}\-_]+\s+(?:ache(?:\s*kina)?|pawa\s*jabe|pawa\s*jay|available(?:\s*ache)?|আছে(?:\s*কিনা)?|পাওয়া\s*যাবে|পাওয়া\s*যায়|পাওয়া\s*যাবে|পাওয়া\s*যায়)|product|প্রোডাক্ট|পণ্য|আইটেম|item|items|stock|স্টক|দাম|price|dam|মূল্য|cost|rate|available|এভেইলেবল|upload|file|sheet|excel|inventory|ইনভেনটরি|catalog|ক্যাটালগ|collection|কালেকশন|tell\s*me\s*about|do\s*you\s*have|sale|sell|সেল|বিক্রি|kinte|kinbo|buy|purchase|কেনা|কিনতে|linnen|linen|kurtti|kurtis|kurti|jamdani|saree|sarees|sharee|sharees|লিনেন|কুর্তি|জামদানি|শাড়ি|শাড়ি)(?:$|[^\p{L}\p{N}])/ui', $query);
    }

    private function buildDeterministicKnowledgeFallback(
        Collection $retrievedHits,
        ?string $businessContext,
        string $defaultFallbackText,
    ): string {
        if (! empty($businessContext)) {
            $categoriesNotice = '';
            if (preg_match('/Available Categories:\s*([^\n]+)/u', $businessContext, $mCats)) {
                $categoriesNotice = ' আমাদের স্টোরে ' . trim($mCats[1]) . ' পাওয়া যাচ্ছে।';
            }

            $topHit = $retrievedHits->first();
            $hasHighQualityHit = $topHit && ($topHit->finalScore ?? 0.0) >= 0.65;

            if (str_contains($businessContext, 'UNAVAILABLE / NOT FOUND') && ! $hasHighQualityHit) {
                return 'দুঃখিত, আপনার কাঙ্ক্ষিত পণ্যটি বর্তমানে আমাদের স্টোরে উপলব্ধ নেই।' . $categoriesNotice;
            }
            if (str_contains($businessContext, 'Central Product Catalog') || str_contains($businessContext, 'Available Products in Store')) {
                if ($categoriesNotice !== '') {
                    return 'আমাদের স্টোরে' . $categoriesNotice . ' আপনি কোন পণ্যটি সম্পর্কে জানতে চান?';
                }

                return 'আমাদের স্টোরে আপনার কাঙ্ক্ষিত পণ্যটি সম্পর্কিত বিস্তারিত তথ্যের জন্য আমাদের প্রোডাক্ট ক্যাটালগ দেখতে পারেন অথবা কাস্টমার কেয়ারে যোগাযোগ করতে পারেন।';
            }
        }

        $topHit = $retrievedHits->first();
        if ($topHit && ($topHit->finalScore ?? 0.0) >= 0.35) {
            $content = $topHit->faq?->answer
                ?? $topHit->content
                ?? $topHit->document_content
                ?? $topHit->answer
                ?? null;

            if (! empty($content) && is_string($content) && trim($content) !== '') {
                return trim($content);
            }
        }

        return $defaultFallbackText;
    }
}
