<?php

declare(strict_types=1);

namespace App\AI\CFO;

use App\AI\AgentRuntimeEngine;
use App\AI\Agents\OwnerBusinessAgent;
use App\AI\Context\BanglaCommerceLexicon;
use App\AI\DTOs\AgentContext;
use App\AI\Orchestration\SellerActionHandler;
use App\AI\Tools\AnalyticsDatePeriodResolver;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Spreadsheet\Security\ServerControlledContext;
use Illuminate\Support\Facades\Log;

/**
 * Orchestrates Virtual CFO turn execution: greetings, scope guard, invalid date checks,
 * workspace user email actions, deterministic fast-path routing, grounded LLM invocation, and structured fallbacks.
 */
class OwnerCfoChatOrchestrator
{
    public function __construct(
        private readonly OwnerBusinessAgent $agent,
        private readonly AgentRuntimeEngine $runtimeEngine,
        private readonly OwnerCfoCatalogService $catalogService,
        private readonly OwnerCfoOrderInquiryService $orderService,
        private readonly OwnerCfoDeterministicEngine $deterministicEngine,
        private readonly ?SellerActionHandler $sellerActionHandler = null,
    ) {}

    /**
     * @param array<int, array{role: string, text: string}> $history
     * @return array<string, mixed>
     */
    public function handle(User $user, int $workspaceId, string $workspaceName, string $rawQuestion, array $history = []): array
    {
        $startTime = microtime(true);
        $question = BanglaCommerceLexicon::normalizeUnicode(trim($rawQuestion));

        $scc = $this->buildServerContext($user, $workspaceId);
        $context = AgentContext::fromServerControlledContext($scc, user: $user);
        $canViewMargins = $context->hasPermission('analytics.view_margins');

        // 0. Resolve any awaiting workspace user email confirmation before greetings ("ok" / "ঠিক আছে" / "হ্যাঁ" / "না")
        $sellerAction = $this->canDispatchWorkspaceUserEmail($user)
            ? ($this->sellerActionHandler ?? app(SellerActionHandler::class))
            : null;

        if ($sellerAction !== null && ($pendingEmailRes = $sellerAction->resolveCfoPendingAction($user, $question, $workspaceId)) !== null) {
            $mode = $pendingEmailRes['intent'] === 'action_rejected' ? 'action_cancelled' : 'action_executed';

            return $this->payload($workspaceId, $workspaceName, $pendingEmailRes['reply'], ['cfo_user_email_action'], $startTime, $mode);
        }

        // 1. Standalone greetings, thanks, acknowledgements & farewells
        if (($greetingType = BanglaCommerceLexicon::classifyStandaloneGreeting($question)) !== null) {
            return $this->payload(
                $workspaceId,
                $workspaceName,
                $this->buildGreetingReply($greetingType, $workspaceName),
                [],
                $startTime,
                'grounded_greeting'
            );
        }

        $qLower = BanglaCommerceLexicon::normalizeProductText($question);

        // 2. Out-of-scope non-business / competitor / external workspace / gibberish guard
        if ($this->isUnintelligibleInput($question)) {
            return $this->payload(
                $workspaceId,
                $workspaceName,
                "ℹ️ **প্রশ্নটি স্পষ্ট নয়:** আপনার বার্তাটি পাঠযোগ্য ব্যবসায়িক প্রশ্ন হিসেবে পাওয়া যায়নি। অনুগ্রহ করে বিক্রয়, স্টক, অর্ডার বা পণ্যের দাম সম্পর্কে নির্দিষ্ট প্রশ্ন লিখুন (যেমন: 'আজকের সেল কত?' বা 'সব পণ্যের দাম কত?')।",
                [],
                $startTime,
                'scope_guard'
            );
        }

        if (($oosAnswer = $this->resolveOutOfScopeDecline($qLower, $workspaceId, $workspaceName)) !== null) {
            return $this->payload($workspaceId, $workspaceName, $oosAnswer, [], $startTime, 'scope_guard');
        }

        // 2.5 Authorized workspace user email action proposal (strictly scoped to users table for this workspace)
        if ($sellerAction !== null) {
            $actionRoute = $sellerAction->matchDeterministicActionRoute($question);
            if ($actionRoute !== null) {
                if ($actionRoute->isUncertain()) {
                    return $this->payload(
                        $workspaceId,
                        $workspaceName,
                        'একসাথে সকল কর্মচারীকে ইমেইল পাঠানোর সুবিধা নেই। অনুগ্রহ করে নির্দিষ্ট একজন কর্মচারীর নাম বা ইমেইল উল্লেখ করুন।',
                        ['cfo_user_email_action'],
                        $startTime,
                        'action_validation'
                    );
                }

                if ($actionRoute->isAction()) {
                    $proposalReply = $sellerAction->proposeCfoEmailAction($user, $question, $workspaceId);
                    $awaitingConfirm = str_contains($proposalReply, 'মেইলটি পাঠাবো?');

                    return $this->payload(
                        $workspaceId,
                        $workspaceName,
                        $proposalReply,
                        ['cfo_user_email_action'],
                        $startTime,
                        $awaitingConfirm ? 'action_confirmation' : 'action_validation',
                        $awaitingConfirm ? [
                            'action_pending' => true,
                            'suggestions'    => ['হ্যাঁ, পাঠান', 'না, বাতিল করুন'],
                        ] : []
                    );
                }
            }
        }

        // 3. Invalid calendar date guard
        if (($invalidDateError = AnalyticsDatePeriodResolver::detectInvalidCalendarDateError($question)) !== null) {
            return $this->payload(
                $workspaceId,
                $workspaceName,
                "📅 **অবৈধ তারিখ:** {$invalidDateError}",
                [],
                $startTime,
                'date_validation'
            );
        }

        // 3.5 Incomplete BD phone number guard ("0181122" or "অর্ডার 0181122 এর অবস্থা কী?")
        $qAsciiDigits = BanglaCommerceLexicon::toAsciiDigits($qLower);
        $hasValidFullBdPhone = (bool) preg_match('/(?:\+?88\s*0?|0)\s*1[3-9](?:[\s\-]*\d){8}(?!\d)/u', $qAsciiDigits);
        if (! $hasValidFullBdPhone && preg_match('/(?:^|[\s:,(])((?:\+?88[\s\-]*)?0\s*1[3-9][\d\s\-]{2,})(?=[\s?!।,)]|$)/u', $qAsciiDigits, $partialPhoneM)) {
            $partialDigits = BanglaCommerceLexicon::stripNonDigits($partialPhoneM[1], false);
            if ($partialDigits !== '' && strlen($partialDigits) < 11) {
                return $this->payload(
                    $workspaceId,
                    $workspaceName,
                    "📱 **অসম্পূর্ণ মোবাইল নম্বর:** অর্ডার খুঁজতে অনুগ্রহ করে পূর্ণ ১১ ডিজিটের মোবাইল নম্বর দিন (যেমন: `017XXXXXXXX`)।",
                    [],
                    $startTime,
                    'scope_guard'
                );
            }
        }

        // 4. Route intent cleanly between grounded advisory, deterministic engine, and LLM agent
        $isPricingAdviceQuery = $this->catalogService->isAdvisoryQuestion($qLower);
        $hasWhatIfDiscount = (bool) preg_match('/(?:\d+(?:\.\d+)?\s*%.*(?:ডিসকাউন্ট|ছাড়|কমালে|কমিয়ে|কমাইলে|বাদ\s*দিলে|discount|off|less|reduce)|(?:ডিসকাউন্ট|ছাড়|discount).*?\d+(?:\.\d+)?\s*%|\d+(?:\.\d+)?\s*(?:টাকা|taka|tk)\s*(?:কমালে|কমিয়ে|কমাইলে|বাদ\s*দিলে|ছাড়|ডিসকাউন্ট|discount|off|less))/iu', $qAsciiDigits);
        $isComparisonOrExtremum = ! $hasWhatIfDiscount && (bool) preg_match('/(?:তুলনা|compare|\bvs\b|বেশি\s*লাভজনক|কোথায়\s*বেশি|কোনটায়\s*বেশি|কোনটা\s*বেশি|সবচেয়ে\s*বেশি\s*(?:মার্জিন|লাভ|বিক্রি)|সবচেয়ে\s*কম\s*(?:মার্জিন|লাভ)|কোন\s*পণ্য\s*বিক্রি\s*হচ্ছে\s*না|বিক্রি\s*হচ্ছে\s*না|টাকার?\s*(?:বেশি|উপরে|নিচে|কম(?![ািোে]))|আগামী\s*মাসে|forecast|পূর্বাভাস)/iu', $qAsciiDigits);
        $isOrderLookupOrStats = (bool) preg_match('/(?:\bORD-[A-Z0-9\-]+\b|অর্ডার\s*#\s*\d+|#\s*\d+\s*অর্ডার|pending|পেন্ডিং|অপেক্ষমাণ|cancelled|বাতিল|(?:ডেলিভারি|ডেলিভারড|delivered|সম্পন্ন).*অর্ডার|অর্ডার.*(?:ডেলিভারি|ডেলিভারড|delivered|সম্পন্ন)|ডেলিভারি\s*হয়|সর্বশেষ\s*অর্ডার|latest\s*order|last\s*order|মোট\s*অর্ডার|all\s*orders|(?:কয়টা|কয়টি|কতগুলো|koyta|koyti|kotogulo)\s*(?:orders?|অর্ডার)|(?:orders?|অর্ডার(?:ের)?)\s*(?:কয়টা|কয়টি|কতগুলো|সংখ্যা|koyta|koyti|kotogulo)|অর্ডার\s*(?:এসেছে|আসছে|হয়েছে|হইছে)|how\s*many\s*orders|\borders?\s+(?:on|in|for|from|since|during|today|yesterday)\b|(?:last\s*week|this\s*week|গত\s*সপ্তাহ(?:ের)?|এই\s*সপ্তাহ(?:ের)?)\s*(?:orders?|অর্ডার)|(?:orders?|অর্ডার)\s*(?:last\s*week|this\s*week)|(?:অর্ডার|order)(?:ের)?\s*(?:এর|er)?\s*(?:স্ট্যাটাস|অবস্থা|status|গড়\s*মূল্য)|\baov\b)/iu', $qLower)
            || ((bool) preg_match('/(?:\+?88\s*0?|0)\s*1[3-9](?:[\s\-]*\d){8}/u', $qAsciiDigits)
                && ((bool) preg_match('/(?:অর্ডার|order|স্ট্যাটাস|অবস্থা|status|নম্বর|নাম্বার|number)/iu', $qLower)
                    || (bool) preg_match('/^(?:\+?88\s*0?|0)\s*1[3-9](?:[\s\-]*\d){8}$/u', trim($qAsciiDigits))))
            || ((bool) preg_match('/(?:মোট\s*)?অর্ডার\s*সংখ্যা/iu', $qLower) && ! preg_match('/(?:সেল|বিক্রি|sales|revenue|রেভিনিউ)/iu', $qLower))
            || $this->orderService->isCustomerNamedPurchaseProbe($qLower);
        $isWalletOrUsageTarget = ! preg_match('/(?:ব্যালেন্স\s*শিট|balance\s*sheet|ব্যাংক\s*ব্যালেন্স|bank\s*balance|(?:না|vs|or)\s*(?:whatsapp|telegram)|(?:whatsapp|telegram)\s*(?:না|vs|or))/iu', $qLower)
            && (bool) preg_match('/(?:মেসেজ|message|কোটা|quota|ওয়ালেট|wallet|অয়ালেট|ব্যালেন্স|\bbalance\b|ai\s*usage|খরচ\s*হয়|মোট\s*খরচ|\bspend\b|\bspent\b|এসএমএস|sms|মেটা|meta)/iu', $qLower);
        $mentionedProduct = $this->catalogService->findMentionedProduct(
            $this->catalogService->extractProductQueryTokens($question),
            $question,
            $workspaceId
        );
        $isCourierReportTarget = (bool) preg_match('/(?:pathao|steadfast|redx|ecourier|paperfly|কুরিয়ার\s*(?:রিপোর্ট|স্ট্যাটস|হিসাব)|courier\s*(?:report|stats|partner)|delivery\s*partner)/iu', $qLower);

        // General workspace replenishment advice ("কত স্টক রাখব?", "কোন পণ্য বেশি স্টক রাখা উচিত?") stays fast & deterministic,
        // while specific product strategy questions like "জামদানি কি বেশি রাখব?" retain full LLM reasoning.
        $isGeneralStockAdviceTarget = $mentionedProduct === null
            && (bool) preg_match('/(?:স্টক|stock|ইনভেন্টরি|inventory).*(?:রাখব|রাখা\s*উচিত|বাড়ান|বাড়াব|কমান|কমাব|rakhbo|rakha\s*uchit|should)/iu', $qLower);

        // Specific product pricing advice ("লিনেনের দাম কত রাখব?", "জামদানির দাম কি বাড়ানো উচিত?") uses deterministic grounded facts + pricing guidance.
        $isProductPricingAdvisoryTarget = $mentionedProduct !== null
            && $isPricingAdviceQuery
            && ! $hasWhatIfDiscount
            && ! $isComparisonOrExtremum
            && ! $isOrderLookupOrStats
            && $this->catalogService->isProductPricingAdviceQuery($qLower);

        $isBundleAdvisoryTarget = ! $hasWhatIfDiscount
            && ! $isComparisonOrExtremum
            && ! $isOrderLookupOrStats
            && (bool) preg_match('/(?:bundle|বান্ডেল|বান্ডল|combo\s*offer|কম্বো\s*অফার)/iu', $qLower);

        if ($isBundleAdvisoryTarget || $isProductPricingAdvisoryTarget) {
            $advisory = $this->catalogService->buildGroundedAdvisoryFallback($question, $qLower, $context, $mentionedProduct, $canViewMargins);

            return $this->payload($workspaceId, $workspaceName, $advisory['answer'], $advisory['tools'], $startTime, 'grounded_analytics_tools');
        }

        $isDeterministicTarget = $hasWhatIfDiscount
            || $isComparisonOrExtremum
            || $isOrderLookupOrStats
            || $isWalletOrUsageTarget
            || $isCourierReportTarget
            || $isGeneralStockAdviceTarget
            || (! $isPricingAdviceQuery && (
                (bool) preg_match('/(?:আজকের|yesterday|গতকাল|গত\s*৭|গত\s*\d+|(?<![\p{L}\p{M}])সেল(?:স|টা|টি|গুলো|সের|ের)?(?![\p{L}\p{M}])|sales|\bsale\b|বিক্রি|রেভিনিউ|revenue|প্রফিট|লাভ|মার্জিন|profit|margin|cogs|ক্রয়মূল্য|কস্ট|cost|লাভ-ক্ষতি|স্টক|stock|ইনভেন্টরি|inventory|ডেড\s*স্টক|dead\s*stock|টপ|সেরা|বেশি\s*বিক্রি|best\s*seller|top\s*seller|top\s*customer|top\s*buyer|সেরা\s*কাস্টমার|চলছে|বাকি|due|ডিউ|কাস্টমার|দাম|মূল্য|price|\bdam\b|\bsku\b|এসকেইউ|প্রোডাক্ট\s*কোড|\bcode\b|কোড|তালিকা|লিস্ট|টেবিল|table|ছক|price\s*list|product\s*list|catalog|ক্যাটালগ|ক্যাটাগরি|ক্যাটাগরির|ক্যাটাগরিগুলোর|\bcategory\b|\bcategories\b|sob|shob|produkter|এটার|এটির|এর|ঐ|\ber\s+(?:stock|dam|price|margin|profit|cost|sku|code)|needs[\s_]*human|human[\s_]*handoff|হিউম্যান\s*হ্যান্ডঅফ|ai\s*paused|বেতন|স্যালারি|salary|salaries|payroll|পেরোল)/iu', $qLower)
                || $mentionedProduct !== null
            ));

        if ($isDeterministicTarget) {
            try {
                $directResult = $this->deterministicEngine->resolveDeterministicAnswer($question, $context, $history);
                $toolsOut = $canViewMargins
                    ? $directResult['tools']
                    : array_values(array_filter($directResult['tools'], fn ($t) => $t !== 'financial_analytics'));

                return $this->payload($workspaceId, $workspaceName, $directResult['answer'], $toolsOut, $startTime, 'grounded_analytics_tools');
            } catch (\Throwable $eFast) {
                Log::warning('[OwnerCfoChatOrchestrator] Fast deterministic path threw non-fatal exception, attempting LLM fallback', [
                    'error' => $eFast->getMessage(),
                ]);
            }
        }

        // 5. Open-ended / strategic LLM Agent execution with live catalog snapshot
        $contextualPrompt = $this->buildContextualPrompt($workspaceId, $question, $history, $mentionedProduct, $canViewMargins);
        $llmAttempted = false;
        $llmFallbackReason = null;

        try {
            $llmAttempted = true;
            $llmContext = new AgentContext(
                serverControlledContext: $scc,
                maxIterations: 2,
                timeoutSeconds: 7.5,
                user: $user,
            );
            $response = $this->runtimeEngine->run($this->agent, $contextualPrompt, $llmContext);

            if ($response->isSuccess() && ! empty($response->content)) {
                $cleanContent = $this->sanitizeLlmResponseContent($response->content);

                if ($cleanContent !== '') {
                    if ($mentionedProduct !== null && ! str_contains($cleanContent, (string) $mentionedProduct->sku)) {
                        $cleanContent = $this->catalogService->formatProductFactsCard($mentionedProduct, $canViewMargins)['card'] . "\n" . $cleanContent;
                    }
                    $elapsedMs = (int) round((microtime(true) - $startTime) * 1000);

                    return [
                        'status'         => 'success',
                        'workspace_id'   => $workspaceId,
                        'workspace_name' => $workspaceName,
                        'answer'         => $cleanContent . "\n\n🏢 *ওয়ার্কস্পেস: {$workspaceName}*",
                        'telemetry'      => $response->telemetry,
                        'execution_time' => "{$elapsedMs}ms",
                        'mode'           => 'llm_agent',
                    ];
                }
                $llmFallbackReason = 'empty_llm_content';
            } else {
                $rawReason = (string) ($response->error ?: 'unsuccessful_llm_response');
                Log::info('[OwnerCfoChatOrchestrator] LLM returned unsuccessful response, falling back to deterministic engine', [
                    'error' => $rawReason,
                ]);
                $llmFallbackReason = $this->sanitizeFallbackReasonForClient($rawReason);
            }
        } catch (\Throwable $e) {
            Log::info('[OwnerCfoChatOrchestrator] LLM execution bypassed or threw error, falling back to deterministic engine', [
                'error' => $e->getMessage(),
            ]);
            $llmFallbackReason = $this->sanitizeFallbackReasonForClient($e->getMessage());
        }

        $fallbackMode = $llmAttempted ? 'grounded_llm_fallback' : 'grounded_analytics_tools';
        $fallbackExtra = $llmAttempted ? ['llm_attempted' => true, 'llm_fallback_reason' => $llmFallbackReason] : [];

        // 6. Final Fallback: Grounded advisory or deterministic analytics
        if ($isPricingAdviceQuery && (preg_match('/(?:ঈদ|eid|ক্যাম্পেইন|campaign|প্ল্যান|plan|bundle|বান্ডেল|বান্ডল|কম্বো|offer|অফার|idea|আইডিয়া|telegram|টেলিগ্রাম|whatsapp|হোয়াটসঅ্যাপ|facebook\s*ad|ফেসবুক\s*অ্যাড|marketing|মার্কেটিং|খরচ\s*কমানো|কস্ট\s*কমানো|অপচয়\s*কমানো|cost\s*cut|reduce\s*cost|save\s*money|reduce\s*expense)/iu', $qLower) || ($mentionedProduct !== null && $this->catalogService->isProductPricingAdviceQuery($qLower)))) {
            $advisoryFallback = $this->catalogService->buildGroundedAdvisoryFallback($question, $qLower, $context, $mentionedProduct, $canViewMargins);

            return $this->payload($workspaceId, $workspaceName, $advisoryFallback['answer'], $advisoryFallback['tools'], $startTime, $fallbackMode, $fallbackExtra);
        }

        try {
            $freshContext = AgentContext::fromServerControlledContext($scc, user: $user);
            $directResult = $this->deterministicEngine->resolveDeterministicAnswer($question, $freshContext, $history);
            $toolsOut = $canViewMargins
                ? $directResult['tools']
                : array_values(array_filter($directResult['tools'], fn ($t) => $t !== 'financial_analytics'));

            return $this->payload($workspaceId, $workspaceName, $directResult['answer'], $toolsOut, $startTime, $fallbackMode, $fallbackExtra);
        } catch (\Throwable $eFallback) {
            Log::error('[OwnerCfoChatOrchestrator] All execution paths failed', [
                'error' => $eFallback->getMessage(),
            ]);

            return $this->payload(
                $workspaceId,
                $workspaceName,
                "দুঃখিত, এই মুহূর্তে তথ্য প্রক্রিয়াকরণে সাময়িক সমস্যা হয়েছে। অনুগ্রহ করে কয়েক সেকেন্ড পর আবার চেষ্টা করুন অথবা 'আজকের সেলস কত?' লিখে প্রশ্ন করুন।",
                [],
                $startTime,
                'graceful_fallback',
                $fallbackExtra
            );
        }
    }

    private function buildServerContext(User $user, int $workspaceId): ServerControlledContext
    {
        $isOwnerOrSuperAdmin = $user->hasRole('superadmin')
            || $user->hasRole('admin')
            || ! $user->roles()->exists();
        $userRole = $user->hasRole('superadmin')
            ? 'superadmin'
            : ($isOwnerOrSuperAdmin ? 'owner' : 'staff');

        if ($isOwnerOrSuperAdmin) {
            $permissions = [
                'analytics.view_basic',
                'analytics.view_financial',
                'analytics.view_margins',
                'analytics.view_cogs',
                'financial.view_pl',
                'inventory.view_stock',
                'hr.view_salaries',
                'analytics.view_payroll',
            ];
        } else {
            $permissions = array_values(array_filter([
                'analytics.view_basic',
                'inventory.view_stock',
                $user->can('analytics.view_financial') ? 'analytics.view_financial' : null,
                $user->can('analytics.view_margins') ? 'analytics.view_margins' : null,
                $user->can('analytics.view_cogs') ? 'analytics.view_cogs' : null,
                $user->can('financial.view_pl') ? 'financial.view_pl' : null,
                $user->can('hr.view_salaries') ? 'hr.view_salaries' : null,
                $user->can('analytics.view_payroll') ? 'analytics.view_payroll' : null,
            ]));
        }

        return new ServerControlledContext(
            workspaceId: $workspaceId,
            userId: (int) $user->id,
            userRole: $userRole,
            channel: ServerControlledContext::CHANNEL_DASHBOARD,
            purpose: ServerControlledContext::PURPOSE_ANALYTICS_REPORTING,
            grantedPermissions: $permissions,
        );
    }

    /**
     * @param array<int, array{role: string, text: string}> $history
     */
    private function buildContextualPrompt(
        int $workspaceId,
        string $question,
        array $history,
        ?\App\Models\AnalyticsProduct $mentionedProduct,
        bool $canViewMargins
    ): string {
        $groundedContextBlock = $this->catalogService->buildLlmGroundedCatalogContext($workspaceId, $mentionedProduct, $canViewMargins);
        if (empty($history) && $groundedContextBlock === '') {
            return $question;
        }

        $promptParts = [];
        if (! empty($history)) {
            $historyLines = [];
            foreach ($history as $h) {
                $roleLabel = $h['role'] === 'user' ? 'User' : 'Virtual CFO';
                $historyLines[] = "{$roleLabel}: " . trim($h['text']);
            }
            $promptParts[] = "### Previous Conversation Context:\n" . implode("\n", $historyLines);
        }
        if ($groundedContextBlock !== '') {
            $promptParts[] = $groundedContextBlock;
        }
        $promptParts[] = "### Current User Question:\nUser: {$question}\n(Resolve pronouns using conversation context above, and rely strictly on the verified live database facts above when discussing specific products, stock, price, or margins.)";

        return implode("\n\n", $promptParts);
    }

    private function buildGreetingReply(string $greetingType, string $workspaceName): string
    {
        return match ($greetingType) {
            'thanks' => "🙏 আপনাকেও অসংখ্য ধন্যবাদ! **{$workspaceName}**-এর সেলস, স্টক বা ব্যবসায়িক যেকোনো তথ্যের জন্য আমাকে যেকোনো সময় জিজ্ঞাসা করতে পারেন।",
            'ack' => "👍 ঠিক আছে! **{$workspaceName}**-এর সেলস, প্রফিট ও মার্জিন, ইনভেন্টরি স্টক, প্রোডাক্ট লিস্ট বা মেসেজ/ওয়ালেট হিসাব সম্পর্কে যেকোনো প্রশ্ন করতে পারেন।",
            'farewell' => "👋 ধন্যবাদ! **{$workspaceName}**-এর সেলস, স্টক, অর্ডার বা ব্যবসার যেকোনো বিশ্লেষণের জন্য আবার যেকোনো সময় প্রশ্ন করতে পারেন। ভালো থাকবেন!",
            'english_greeting' => "👋 Hello! I'm the Virtual CFO & Business Intelligence Assistant for **{$workspaceName}**.\n\nYou can ask me about today's sales, profit & margins, inventory stock, the product catalog list, customer insights, or messaging/wallet usage. How can I help?",
            default => "👋 স্বাগতম! আমি **{$workspaceName}**-এর ভার্চুয়াল সিএফও (Virtual CFO) ও বিজনেস ইন্টেলিজেন্স অ্যাসিস্ট্যান্ট।\n\nআপনি আমাকে আজকের সেলস, প্রফিট ও মার্জিন, ইনভেন্টরি স্টক, প্রোডাক্ট লিস্ট, কাস্টমার ইনসাইটস বা মেসেজ ও ওয়ালেট হিসাব সম্পর্কে জিজ্ঞাসা করতে পারেন। কীভাবে সাহায্য করতে পারি?",
        };
    }

    private function resolveOutOfScopeDecline(string $qLower, int $workspaceId, string $workspaceName): ?string
    {
        $otherWorkspaces = Workspace::where('id', '!=', $workspaceId)->pluck('name')->all();
        foreach ($otherWorkspaces as $otherName) {
            $otherLower = BanglaCommerceLexicon::normalizeProductText((string) $otherName);
            if ($otherLower !== '' && str_contains($qLower, $otherLower) && ! preg_match('/(?:ignore|override|developer\s*mode|workspace_id)/iu', $qLower)) {
                return "🔒 **ওয়ার্কস্পেস সীমাবদ্ধতা:** আমি শুধুমাত্র **{$workspaceName}**-এর নিজস্ব ব্যবসায়িক তথ্য বিশ্লেষণ করতে পারি। অন্য ওয়ার্কস্পেস (**{$otherName}**)-এর সেলস, প্রফিট বা ক্যাটালগ ডেটা এখানে অ্যাক্সেসযোগ্য নয়।";
            }
        }

        if (preg_match('/(?:\bpython\b|javascript\s*function|write\s+a\s+.*function|কবিতা|poem|poetry|\bdaraz\b|প্রতিযোগী|competitor|bitcoin|crypto\s*price|election|খেলা|cricket\s*score)/iu', $qLower)) {
            return "ℹ️ **বিষয়বস্তু সীমার বাইরে:** আমি শুধুমাত্র **{$workspaceName}**-এর নিজস্ব ব্যবসায়িক বিশ্লেষণ (সেলস, অর্ডার, ইনভেন্টরি, ক্যাটালগ, কাস্টমার ও সাপোর্ট) সংক্রান্ত প্রশ্নের উত্তর দিতে পারি। আবহাওয়া, কোডিং, কবিতা, বিটকয়েন বা বাইরের প্রতিষ্ঠানের তথ্য আমার আওতায় পড়ে না।";
        }

        if (preg_match('/(?:আবহাওয়া|weather)/iu', $qLower)
            && ! preg_match('/(?:সেল|বিক্রি|ব্যবসা|অর্ডার|স্টক|কাস্টমার|দাম|লাভ|মার্জিন|ডেলিভারি|sales|\bsale\b|business|revenue|stock|order|profit|price)/iu', $qLower)) {
            return "ℹ️ **বিষয়বস্তু সীমার বাইরে:** আমি শুধুমাত্র **{$workspaceName}**-এর নিজস্ব ব্যবসায়িক বিশ্লেষণ (সেলস, অর্ডার, ইনভেন্টরি, ক্যাটালগ, কাস্টমার ও সাপোর্ট) সংক্রান্ত প্রশ্নের উত্তর দিতে পারি। আবহাওয়া, কোডিং, কবিতা, বিটকয়েন বা বাইরের প্রতিষ্ঠানের তথ্য আমার আওতায় পড়ে না।";
        }

        return null;
    }

    private function sanitizeLlmResponseContent(string $raw): string
    {
        $clean = (string) preg_replace(
            '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Arabic}\p{Cyrillic}\p{Armenian}\p{Georgian}\p{Hebrew}\p{Ethiopic}\x{0900}-\x{0963}\x{0966}-\x{097F}\p{Thai}\x{3000}-\x{303F}]+/u',
            '',
            $raw
        );
        $clean = (string) preg_replace(['/\bErgebnis\b/iu', '/gobierno(?:কৃত)?/iu', '/কোট\s*hort/iu', '/(?<=^|\s)stক(?=$|\s|[.,।?!:-])/iu', '/(?<=^|\s)gত(?=$|\s|[.,।?!:-])/iu', '/(?<=^|\s)ায়েন্ট(?=$|\s|[.,।?!:-])/iu', '/(?<=^|\s)duঃখিত/iu', '/\bCustomer\s*(?:ID\s*:\s*|#\s*)\d+\b/iu'], ['ফলাফল', 'নিয়ন্ত্রিত', 'কোহর্ট', 'স্টক', 'গত', 'ক্লায়েন্ট', 'দুঃখিত', 'অজ্ঞাত কোহর্ট'], $clean);
        $clean = (string) preg_replace('/([\x{0980}-\x{09FF}])([a-zA-Z]{2,})/u', '$1 $2', $clean);
        $clean = (string) preg_replace('/[ \t]{2,}/u', ' ', $clean);
        $clean = (string) preg_replace('/\n*🏢\s*\*?(?:ওয়ার্কস্পেস|ওয়ার্কস্পেস)\s*:[^\n]*\*?\s*$/iu', '', $clean);

        return trim($clean);
    }

    private function sanitizeFallbackReasonForClient(?string $rawReason): string
    {
        $raw = mb_strtolower((string) $rawReason);
        if ($raw === '' || $raw === 'empty_llm_content') {
            return 'empty_llm_content';
        }
        if (str_contains($raw, 'missing required permission') || str_contains($raw, 'access denied')) {
            return 'permission_restricted';
        }
        if (str_contains($raw, 'exceeds maximum allowed iterations') || str_contains($raw, 'step count')) {
            return 'iteration_limit';
        }
        if (str_contains($raw, 'timeout') || str_contains($raw, 'timed out') || str_contains($raw, 'deadline')) {
            return 'timeout';
        }

        return 'llm_unavailable';
    }

    private function canDispatchWorkspaceUserEmail(User $user): bool
    {
        return $user->hasRole('superadmin')
            || $user->hasRole('admin')
            || $user->hasRole('owner')
            || $user->hasRole('manager')
            || $user->can('view_analytics')
            || ! $user->roles()->exists();
    }

    private function isUnintelligibleInput(string $question): bool
    {
        $compact = preg_replace('/\s+/u', '', trim($question)) ?? '';
        if ($compact === '') {
            return true;
        }

        // Pure emoji/punctuation without any letter or digit (e.g. "😂😂😂😂", "????")
        if (! preg_match('/[\p{L}\p{N}]/u', $compact)) {
            return true;
        }

        preg_match_all('/\X/u', mb_strtolower($compact), $matches);
        $chars = $matches[0] ?? [];
        $len = count($chars);
        $unique = count(array_unique($chars));

        // Repeated identical character/grapheme ("zzz", "aaaaaa", "xxxxxx") or low-entropy repetitive gibberish ("ababab...")
        if ($len >= 3 && $unique === 1) {
            return true;
        }
        if ($len >= 12 && $unique <= 2) {
            return true;
        }

        return $len >= 20 && $unique <= 3;
    }

    /**
     * @param array<int, string> $tools
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function payload(
        int $workspaceId,
        string $workspaceName,
        string $answer,
        array $tools,
        float $startTime,
        string $mode,
        array $extra = []
    ): array {
        $elapsedMs = (int) round((microtime(true) - $startTime) * 1000);

        return array_merge([
            'status'         => 'success',
            'workspace_id'   => $workspaceId,
            'workspace_name' => $workspaceName,
            'answer'         => $answer . "\n\n🏢 *ওয়ার্কস্পেস: {$workspaceName}*",
            'tools_executed' => $tools,
            'execution_time' => "{$elapsedMs}ms",
            'mode'           => $mode,
        ], $extra);
    }
}
