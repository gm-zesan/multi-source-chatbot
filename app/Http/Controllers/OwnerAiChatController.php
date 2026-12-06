<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\AI\AgentRuntimeEngine;
use App\AI\Agents\OwnerBusinessAgent;
use App\AI\CFO\OwnerCfoCatalogService;
use App\AI\CFO\OwnerCfoDeterministicEngine;
use App\AI\CFO\OwnerCfoOrderInquiryService;
use App\AI\DTOs\AgentContext;
use App\AI\Context\BanglaCommerceLexicon;
use App\AI\Tools\AnalyticsDatePeriodResolver;
use App\Services\Spreadsheet\Security\ServerControlledContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class OwnerAiChatController extends Controller
{
    public function __construct(
        private readonly OwnerBusinessAgent $agent,
        private readonly AgentRuntimeEngine $runtimeEngine,
        private readonly OwnerCfoCatalogService $catalogService,
        private readonly OwnerCfoOrderInquiryService $orderService,
        private readonly OwnerCfoDeterministicEngine $deterministicEngine,
    ) {}

    /**
     * Ask a question to the Virtual CFO / Owner Business Intelligence Agent.
     */
    public function ask(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'question'       => 'required|string|max:1000',
            'workspace_id'   => 'nullable|integer|exists:workspaces,id',
            'history'        => 'nullable|array|max:10',
            'history.*.role' => 'required|string|in:user,assistant',
            'history.*.text' => 'nullable|string|max:10000',
        ]);

        $user = Auth::user();
        if (! $user) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
        }

        $workspaceId = ($user->hasRole('superadmin') && ! empty($validated['workspace_id']))
            ? (int) $validated['workspace_id']
            : (int) ($user->workspace_id ?: 1);
        $workspaceName = (string) (\App\Models\Workspace::where('id', $workspaceId)->value('name') ?: "Workspace #{$workspaceId}");

        $isOwnerOrSuperAdmin = $user->hasRole('superadmin')
            || $user->hasRole('admin')
            || ! $user->roles()->exists();
        $userRole = $user->hasRole('superadmin')
            ? 'superadmin'
            : ($isOwnerOrSuperAdmin ? 'owner' : 'staff');

        // Enforce strict RBAC: only owner/superadmin or explicitly authorized users hold financial/margin permissions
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

        $scc = new ServerControlledContext(
            workspaceId: $workspaceId,
            userId: (int) $user->id,
            userRole: $userRole,
            channel: ServerControlledContext::CHANNEL_DASHBOARD,
            purpose: ServerControlledContext::PURPOSE_ANALYTICS_REPORTING,
            grantedPermissions: $permissions,
        );
        $context = AgentContext::fromServerControlledContext($scc, user: $user);

        $question = BanglaCommerceLexicon::normalizeUnicode(trim($validated['question']));
        $history = array_values(array_filter(
            array_map(
                fn ($item) => [
                    'role' => $item['role'],
                    'text' => trim(mb_substr((string) ($item['text'] ?? ''), 0, 2000)),
                ],
                $validated['history'] ?? []
            ),
            fn ($item) => $item['text'] !== ''
        ));
        $startTime = microtime(true);

        // ── Fast-path: Pure greetings, thanks & farewells ──
        if (($greetingType = BanglaCommerceLexicon::classifyStandaloneGreeting($question)) !== null) {
            $greetingAnswer = match ($greetingType) {
                'thanks' => "🙏 আপনাকেও অসংখ্য ধন্যবাদ! **{$workspaceName}**-এর সেলস, স্টক বা ব্যবসায়িক যেকোনো তথ্যের জন্য আমাকে যেকোনো সময় জিজ্ঞাসা করতে পারেন।",
                'ack' => "👍 ঠিক আছে! **{$workspaceName}**-এর সেলস, প্রফিট ও মার্জিন, ইনভেন্টরি স্টক, প্রোডাক্ট লিস্ট বা মেসেজ/ওয়ালেট হিসাব সম্পর্কে যেকোনো প্রশ্ন করতে পারেন।",
                'farewell' => "👋 ধন্যবাদ! **{$workspaceName}**-এর সেলস, স্টক, অর্ডার বা ব্যবসার যেকোনো বিশ্লেষণের জন্য আবার যেকোনো সময় প্রশ্ন করতে পারেন। ভালো থাকবেন!",
                'english_greeting' => "👋 Hello! I'm the Virtual CFO & Business Intelligence Assistant for **{$workspaceName}**.\n\nYou can ask me about today's sales, profit & margins, inventory stock, the product catalog list, customer insights, or messaging/wallet usage. How can I help?",
                default => "👋 স্বাগতম! আমি **{$workspaceName}**-এর ভার্চুয়াল সিএফও (Virtual CFO) ও বিজনেস ইন্টেলিজেন্স অ্যাসিস্ট্যান্ট।\n\nআপনি আমাকে আজকের সেলস, প্রফিট ও মার্জিন, ইনভেন্টরি স্টক, প্রোডাক্ট লিস্ট, কাস্টমার ইনসাইটস বা মেসেজ ও ওয়ালেট হিসাব সম্পর্কে জিজ্ঞাসা করতে পারেন। কীভাবে সাহায্য করতে পারি?",
            };

            $elapsedMs = (int) round((microtime(true) - $startTime) * 1000);

            return response()->json([
                'status'         => 'success',
                'workspace_id'   => $workspaceId,
                'workspace_name' => $workspaceName,
                'answer'         => $greetingAnswer . "\n\n🏢 *ওয়ার্কস্পেস: {$workspaceName}*",
                'tools_executed' => [],
                'execution_time' => "{$elapsedMs}ms",
                'mode'           => 'grounded_greeting',
            ]);
        }

        $qLower = BanglaCommerceLexicon::normalizeProductText($question);

        // ── Fast-path: Out-of-scope non-business / competitor / external workspace queries ──
        if (($oosAnswer = $this->resolveOutOfScopeDecline($qLower, $workspaceId, $workspaceName)) !== null) {
            $elapsedMs = (int) round((microtime(true) - $startTime) * 1000);
            return response()->json([
                'status'         => 'success',
                'workspace_id'   => $workspaceId,
                'workspace_name' => $workspaceName,
                'answer'         => $oosAnswer . "\n\n🏢 *ওয়ার্কস্পেস: {$workspaceName}*",
                'tools_executed' => [],
                'execution_time' => "{$elapsedMs}ms",
                'mode'           => 'scope_guard',
            ]);
        }

        // ── Fast-path: Invalid calendar date guard ──
        if (($invalidDateError = AnalyticsDatePeriodResolver::detectInvalidCalendarDateError($question)) !== null) {
            $elapsedMs = (int) round((microtime(true) - $startTime) * 1000);
            return response()->json([
                'status'         => 'success',
                'workspace_id'   => $workspaceId,
                'workspace_name' => $workspaceName,
                'answer'         => "📅 **অবৈধ তারিখ:** {$invalidDateError}\n\n🏢 *ওয়ার্কস্পেস: {$workspaceName}*",
                'tools_executed' => [],
                'execution_time' => "{$elapsedMs}ms",
                'mode'           => 'date_validation',
            ]);
        }

        $qAsciiDigits = strtr($qLower, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        $isPricingAdviceQuery = $this->catalogService->isAdvisoryQuestion($qLower);
        $hasWhatIfDiscount = (bool) preg_match('/(?:\d+(?:\.\d+)?\s*%.*(?:ডিসকাউন্ট|ছাড়|কমালে|কমিয়ে|কমাইলে|বাদ\s*দিলে|discount|off|less|reduce)|(?:ডিসকাউন্ট|ছাড়|discount).*?\d+(?:\.\d+)?\s*%|\d+(?:\.\d+)?\s*(?:টাকা|taka|tk)\s*(?:কমালে|কমিয়ে|কমাইলে|বাদ\s*দিলে|ছাড়|ডিসকাউন্ট|discount|off|less))/iu', $qAsciiDigits);
        $isComparisonOrExtremum = ! $hasWhatIfDiscount && (bool) preg_match('/(?:তুলনা|compare|\bvs\b|বেশি\s*লাভজনক|কোথায়\s*বেশি|কোনটায়\s*বেশি|কোনটা\s*বেশি|সবচেয়ে\s*বেশি\s*(?:মার্জিন|লাভ|বিক্রি)|সবচেয়ে\s*কম\s*(?:মার্জিন|লাভ)|কোন\s*পণ্য\s*বিক্রি\s*হচ্ছে\s*না|বিক্রি\s*হচ্ছে\s*না|টাকার?\s*(?:বেশি|উপরে|নিচে|কম(?![ািোে]))|আগামী\s*মাসে|forecast|পূর্বাভাস)/iu', $qAsciiDigits);
        $isOrderLookupOrStats = (bool) preg_match('/(?:\bORD-[A-Z0-9\-]+\b|অর্ডার\s*#\s*\d+|#\s*\d+\s*অর্ডার|pending|পেন্ডিং|অপেক্ষমাণ|cancelled|বাতিল|(?:ডেলিভারি|ডেলিভারড|delivered|সম্পন্ন).*অর্ডার|অর্ডার.*(?:ডেলিভারি|ডেলিভারড|delivered|সম্পন্ন)|ডেলিভারি\s*হয়|সর্বশেষ\s*অর্ডার|latest\s*order|last\s*order|মোট\s*অর্ডার|all\s*orders|(?:কয়টা|কয়টি|কতগুলো|koyta|koyti|kotogulo)\s*(?:orders?|অর্ডার)|অর্ডার\s*(?:এসেছে|আসছে|হয়েছে|হইছে)|how\s*many\s*orders|\borders?\s+(?:on|in|for|from|since|during|today|yesterday)\b|(?:last\s*week|this\s*week|গত\s*সপ্তাহ(?:ের)?|এই\s*সপ্তাহ(?:ের)?)\s*(?:orders?|অর্ডার)|(?:orders?|অর্ডার)\s*(?:last\s*week|this\s*week)|(?:অর্ডার|order)(?:ের)?\s*(?:এর|er)?\s*(?:স্ট্যাটাস|অবস্থা|status|গড়\s*মূল্য)|\baov\b)/iu', $qLower)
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
        $isDeterministicTarget = $hasWhatIfDiscount
            || $isComparisonOrExtremum
            || $isOrderLookupOrStats
            || $isWalletOrUsageTarget
            || $isCourierReportTarget
            || (! $isPricingAdviceQuery && (
                (bool) preg_match('/(?:আজকের|yesterday|গতকাল|গত\s*৭|গত\s*\d+|(?<![\p{L}\p{M}])সেল(?:স|টা|টি|গুলো|সের|ের)?(?![\p{L}\p{M}])|sales|\bsale\b|বিক্রি|রেভিনিউ|revenue|প্রফিট|লাভ|মার্জিন|profit|margin|cogs|ক্রয়মূল্য|কস্ট|cost|লাভ-ক্ষতি|স্টক|stock|ইনভেন্টরি|inventory|ডেড\s*স্টক|dead\s*stock|টপ|সেরা|বেশি\s*বিক্রি|best\s*seller|top\s*seller|top\s*customer|top\s*buyer|সেরা\s*কাস্টমার|চলছে|বাকি|due|ডিউ|কাস্টমার|দাম|মূল্য|price|\bdam\b|\bsku\b|এসকেইউ|প্রোডাক্ট\s*কোড|\bcode\b|কোড|তালিকা|লিস্ট|টেবিল|table|ছক|price\s*list|product\s*list|catalog|ক্যাটালগ|ক্যাটাগরি|ক্যাটাগরির|ক্যাটাগরিগুলোর|\bcategory\b|\bcategories\b|sob|shob|produkter|এটার|এটির|এর|ঐ|\ber\s+(?:stock|dam|price|margin|profit|cost|sku|code)|needs[\s_]*human|human[\s_]*handoff|হিউম্যান\s*হ্যান্ডঅফ|ai\s*paused|বেতন|স্যালারি|salary|salaries|payroll|পেরোল)/iu', $qLower)
                || $mentionedProduct !== null
            ));

        $canViewMargins = $context->hasPermission('analytics.view_margins');
        $isBundleAdvisoryTarget = ! $hasWhatIfDiscount
            && ! $isComparisonOrExtremum
            && ! $isOrderLookupOrStats
            && (bool) preg_match('/(?:bundle|বান্ডেল|বান্ডল|combo\s*offer|কম্বো\s*অফার)/iu', $qLower);

        if ($isBundleAdvisoryTarget) {
            $bundleAdvisory = $this->catalogService->buildGroundedAdvisoryFallback($question, $qLower, $context, $mentionedProduct, $canViewMargins);
            $elapsedMs = (int) round((microtime(true) - $startTime) * 1000);

            return response()->json([
                'status'         => 'success',
                'workspace_id'   => $workspaceId,
                'workspace_name' => $workspaceName,
                'answer'         => $bundleAdvisory['answer'] . "\n\n🏢 *ওয়ার্কস্পেস: {$workspaceName}*",
                'tools_executed' => $bundleAdvisory['tools'],
                'execution_time' => "{$elapsedMs}ms",
                'mode'           => 'grounded_analytics_tools',
            ]);
        }

        // ── Fast-path: Grounded Analytics & CFO Engine ──
        if ($isDeterministicTarget) {
            try {
                $directResult = $this->deterministicEngine->resolveDeterministicAnswer($question, $context, $history);
                $elapsedMs = (int) round((microtime(true) - $startTime) * 1000);

                return response()->json([
                    'status'         => 'success',
                    'workspace_id'   => $workspaceId,
                    'workspace_name' => $workspaceName,
                    'answer'         => $directResult['answer'] . "\n\n🏢 *ওয়ার্কস্পেস: {$workspaceName}*",
                    'tools_executed' => $directResult['tools'],
                    'execution_time' => "{$elapsedMs}ms",
                    'mode'           => 'grounded_analytics_tools',
                ]);
            } catch (\Throwable $eFast) {
                Log::warning('[OwnerAiChatController] Fast deterministic path threw non-fatal exception, attempting fallback', [
                    'error' => $eFast->getMessage(),
                ]);
            }
        }

        // Build contextual prompt for LLM Agent with verified live catalog snapshot
        $contextualPrompt = $question;
        $groundedContextBlock = $this->catalogService->buildLlmGroundedCatalogContext($workspaceId, $mentionedProduct, $canViewMargins);
        if (! empty($history) || $groundedContextBlock !== '') {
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
            $contextualPrompt = implode("\n\n", $promptParts);
        }

        try {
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
                    return response()->json([
                        'status'         => 'success',
                        'workspace_id'   => $workspaceId,
                        'workspace_name' => $workspaceName,
                        'answer'         => $cleanContent . "\n\n🏢 *ওয়ার্কস্পেস: {$workspaceName}*",
                        'telemetry'      => $response->telemetry,
                        'execution_time' => "{$elapsedMs}ms",
                        'mode'           => 'llm_agent',
                    ]);
                }
            }
        } catch (\Throwable $e) {
            Log::info('[OwnerAiChatController] LLM execution bypassed or threw error, falling back to deterministic tool engine', [
                'error' => $e->getMessage(),
            ]);
        }

        // ── Final Fallback: Advisory fallback or deterministic engine ──
        if ($isPricingAdviceQuery && preg_match('/(?:ঈদ|eid|ক্যাম্পেইন|campaign|প্ল্যান|plan|bundle|বান্ডেল|বান্ডল|কম্বো|offer|অফার|idea|আইডিয়া|telegram|টেলিগ্রাম|whatsapp|হোয়াটসঅ্যাপ|facebook\s*ad|ফেসবুক\s*অ্যাড|marketing|মার্কেটিং|খরচ\s*কমানো|কস্ট\s*কমানো|অপচয়\s*কমানো|cost\s*cut|reduce\s*cost|save\s*money|reduce\s*expense|(?:দাম|মূল্য|price|\bdam\b)\s*(?:কমালে|বাড়ালে|কত|রাখ|komale|barale|rakhle|koto)|(?:কমালে|বাড়ালে|রাখলে|komale|barale|rakhle)\s*(?:কেমন|কী|কি|ভালো|ভাল|হবে|kemon|ki|hobe|hoy|bhalo|valo))/iu', $qLower)) {
            $advisoryFallback = $this->catalogService->buildGroundedAdvisoryFallback($question, $qLower, $context, $mentionedProduct, $canViewMargins);
            $elapsedMs = (int) round((microtime(true) - $startTime) * 1000);

            return response()->json([
                'status'         => 'success',
                'workspace_id'   => $workspaceId,
                'workspace_name' => $workspaceName,
                'answer'         => $advisoryFallback['answer'] . "\n\n🏢 *ওয়ার্কস্পেস: {$workspaceName}*",
                'tools_executed' => $advisoryFallback['tools'],
                'execution_time' => "{$elapsedMs}ms",
                'mode'           => 'grounded_analytics_tools',
            ]);
        }

        try {
            $freshContext = AgentContext::fromServerControlledContext($scc, user: $user);
            $directResult = $this->deterministicEngine->resolveDeterministicAnswer($question, $freshContext, $history);
            $elapsedMs = (int) round((microtime(true) - $startTime) * 1000);

            return response()->json([
                'status'         => 'success',
                'workspace_id'   => $workspaceId,
                'workspace_name' => $workspaceName,
                'answer'         => $directResult['answer'] . "\n\n🏢 *ওয়ার্কস্পেস: {$workspaceName}*",
                'tools_executed' => $directResult['tools'],
                'execution_time' => "{$elapsedMs}ms",
                'mode'           => 'grounded_analytics_tools',
            ]);
        } catch (\Throwable $eFallback) {
            Log::error('[OwnerAiChatController] All execution paths failed', [
                'error' => $eFallback->getMessage(),
            ]);

            return response()->json([
                'status'         => 'success',
                'workspace_id'   => $workspaceId,
                'workspace_name' => $workspaceName,
                'answer'         => "দুঃখিত, এই মুহূর্তে তথ্য প্রক্রিয়াকরণে সাময়িক সমস্যা হয়েছে। অনুগ্রহ করে কয়েক সেকেন্ড পর আবার চেষ্টা করুন অথবা 'আজকের সেলস কত?' লিখে প্রশ্ন করুন।\n\n🏢 *ওয়ার্কস্পেস: {$workspaceName}*",
                'tools_executed' => [],
                'execution_time' => round((microtime(true) - $startTime) * 1000) . 'ms',
                'mode'           => 'graceful_fallback',
            ]);
        }
    }

    /**
     * Suggested quick prompts for the Virtual CFO widget.
     */
    public function suggestions(): JsonResponse
    {
        return response()->json([
            'status'      => 'success',
            'suggestions' => [
                [
                    'text'  => 'আমার কয়টা মেসেজ গেছে এবং কত টাকা খরচ হয়েছে?',
                    'label' => '💬 মেসেজ ও ব্যালেন্স হিসাব',
                ],
                [
                    'text'  => 'আজকের মোট সেলস ও রেভিনিউ কত?',
                    'label' => '💰 আজকের সেলস',
                ],
                [
                    'text'  => 'কোন প্রোডাক্টটি সবচেয়ে বেশি বিক্রি হচ্ছে?',
                    'label' => '🔥 টপ সেলিং প্রোডাক্ট',
                ],
                [
                    'text'  => 'কোন কোন আইটেমের স্টক কম রয়েছে?',
                    'label' => '⚠️ লো-স্টক ইনভেন্টরি',
                ],
                [
                    'text'  => 'চলতি মাসের নিট লাভ বা মার্জিন কত?',
                    'label' => '📈 লাভ ও মার্জিন',
                ],
                [
                    'text'  => 'আমাদের নিয়মিত ও রিপিট কাস্টমার কেমন?',
                    'label' => '👥 কাস্টমার এনগেজমেন্ট',
                ],
            ],
        ]);
    }

    private function resolveOutOfScopeDecline(string $qLower, int $workspaceId, string $workspaceName): ?string
    {
        $otherWorkspaces = \App\Models\Workspace::where('id', '!=', $workspaceId)->pluck('name')->all();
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
}
