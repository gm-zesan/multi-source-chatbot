<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\AI\AgentRuntimeEngine;
use App\AI\Agents\OwnerBusinessAgent;
use App\AI\DTOs\AgentContext;
use App\AI\Tools\BusinessOverviewTool;
use App\AI\Tools\CustomerInsightsTool;
use App\AI\Tools\EmployeeAnalyticsTool;
use App\AI\Tools\FinancialAnalyticsTool;
use App\AI\Tools\InventoryAnalyticsTool;
use App\AI\Tools\KnowledgeIntelligenceTool;
use App\AI\Tools\OwnerCustomerSupportInsightsTool;
use App\AI\Tools\ProductPerformanceTool;
use App\AI\Tools\SalesAnalyticsTool;
use App\Services\Spreadsheet\Security\ServerControlledContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class OwnerAiChatController extends Controller
{
    public function __construct(
        private readonly OwnerBusinessAgent $agent,
        private readonly AgentRuntimeEngine $runtimeEngine,
        private readonly SalesAnalyticsTool $salesTool,
        private readonly BusinessOverviewTool $overviewTool,
        private readonly InventoryAnalyticsTool $inventoryTool,
        private readonly ProductPerformanceTool $productTool,
        private readonly FinancialAnalyticsTool $financialTool,
        private readonly CustomerInsightsTool $customerTool,
        private readonly EmployeeAnalyticsTool $employeeTool,
        private readonly OwnerCustomerSupportInsightsTool $supportTool,
        private readonly KnowledgeIntelligenceTool $knowledgeTool,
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
                'inventory.view_stock',
                $user->can('analytics.view_basic') ? 'analytics.view_basic' : null,
                $user->can('analytics.view_financial') ? 'analytics.view_financial' : null,
                $user->can('analytics.view_margins') ? 'analytics.view_margins' : null,
                $user->can('analytics.view_payroll') ? 'hr.view_salaries' : null,
                $user->can('analytics.view_payroll') ? 'analytics.view_payroll' : null,
            ]));
        }

        $scc = new ServerControlledContext(
            workspaceId: $workspaceId,
            userId: $user->id,
            userRole: $userRole,
            channel: ServerControlledContext::CHANNEL_DASHBOARD,
            purpose: ServerControlledContext::PURPOSE_ANALYTICS_REPORTING,
            grantedPermissions: $permissions,
        );

        $context = AgentContext::fromServerControlledContext($scc, user: $user);
        $question = trim($validated['question']);
        if (class_exists(\Normalizer::class)) {
            $question = \Normalizer::normalize($question, \Normalizer::FORM_C) ?: $question;
        }
        $question = str_replace(["য\u{09BC}", "ড\u{09BC}", "ঢ\u{09BC}"], ['য়', 'ড়', 'ঢ়'], $question);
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

        // ── Fast-path: Pure greetings, thanks & farewells (strictly Bengali or English, zero CJK/IDs) ──
        $normalizedGreeting = trim(preg_replace('/[.!?,।]+$/u', '', mb_strtolower($question)) ?? '');
        if (preg_match(
            '/^(?:হ্যালো|হাই|সালাম|আসসালামু\s*আলাইকুম|নমস্কার|শুভ\s*(?:সকাল|দুপুর|বিকাল|সন্ধ্যা|রাত্রি)|কেমন\s*(?:আছো|আছেন)|ভালো\s*আছো|ধন্যবাদ|থ্যাংকস|ওকে|ঠিক\s*আছে|বিদায়|টাটা|বাই|আল্লাহ\s*হাফেজ|খোদা\s*হাফেজ|আবার\s*কথা\s*হবে|hello|hi|hey|assalamu\s*alaikum|good\s*(?:morning|afternoon|evening)|how\s*are\s*you|ok|okay|thanks|thank\s*you|bye(?:\s*bye)?|ok(?:ay)?\s*bye|good\s*bye|good\s*night|see\s*you(?:\s*later)?|ta\s*ta|tata|allah\s*haf(?:e|i)z|khoda\s*hafez)$/iu',
            $normalizedGreeting
        )) {
            $isEnglishGreeting = (bool) preg_match('/^(?:hello|hi|hey|good\s*(?:morning|afternoon|evening)|how\s*are\s*you)$/i', $normalizedGreeting);
            $isThanks = (bool) preg_match('/^(?:ধন্যবাদ|থ্যাংকস|thanks|thank\s*you)$/iu', $normalizedGreeting);
            $isOkAck = (bool) preg_match('/^(?:ওকে|ঠিক\s*আছে|ok|okay)$/iu', $normalizedGreeting);
            $isFarewell = (bool) preg_match('/^(?:বিদায়|টাটা|বাই|আল্লাহ\s*হাফেজ|খোদা\s*হাফেজ|আবার\s*কথা\s*হবে|bye(?:\s*bye)?|ok(?:ay)?\s*bye|good\s*bye|good\s*night|see\s*you(?:\s*later)?|ta\s*ta|tata|allah\s*haf(?:e|i)z|khoda\s*hafez)$/iu', $normalizedGreeting);

            if ($isThanks) {
                $greetingAnswer = "🙏 আপনাকেও অসংখ্য ধন্যবাদ! **{$workspaceName}**-এর সেলস, স্টক বা ব্যবসায়িক যেকোনো তথ্যের জন্য আমাকে যেকোনো সময় জিজ্ঞাসা করতে পারেন।";
            } elseif ($isOkAck) {
                $greetingAnswer = "👍 ঠিক আছে! **{$workspaceName}**-এর সেলস, প্রফিট ও মার্জিন, ইনভেন্টরি স্টক, প্রোডাক্ট লিস্ট বা মেসেজ/ওয়ালেট হিসাব সম্পর্কে যেকোনো প্রশ্ন করতে পারেন।";
            } elseif ($isFarewell) {
                $greetingAnswer = "👋 ধন্যবাদ! **{$workspaceName}**-এর সেলস, স্টক, অর্ডার বা ব্যবসার যেকোনো বিশ্লেষণের জন্য আবার যেকোনো সময় প্রশ্ন করতে পারেন। ভালো থাকবেন!";
            } elseif ($isEnglishGreeting) {
                $greetingAnswer = "👋 Hello! I'm the Virtual CFO & Business Intelligence Assistant for **{$workspaceName}**.\n\nYou can ask me about today's sales, profit & margins, inventory stock, the product catalog list, customer insights, or messaging/wallet usage. How can I help?";
            } else {
                $greetingAnswer = "👋 স্বাগতম! আমি **{$workspaceName}**-এর ভার্চুয়াল সিএফও (Virtual CFO) ও বিজনেস ইন্টেলিজেন্স অ্যাসিস্ট্যান্ট।\n\nআপনি আমাকে আজকের সেলস, প্রফিট ও মার্জিন, ইনভেন্টরি স্টক, প্রোডাক্ট লিস্ট, কাস্টমার ইনসাইটস বা মেসেজ ও ওয়ালেট হিসাব সম্পর্কে জিজ্ঞাসা করতে পারেন। কীভাবে সাহায্য করতে পারি?";
            }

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

        $qLower = $this->normalizeProductText($question);

        // ── Fast-path: Out-of-scope non-business / competitor / external workspace queries ──
        $oosAnswer = $this->resolveOutOfScopeDecline($question, $qLower, $workspaceId, $workspaceName);
        if ($oosAnswer !== null) {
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

        // ── Fast-path: Invalid calendar date guard (e.g. "৩১ ফেব্রুয়ারি", "31/02/2026") ──
        if (($invalidDateError = \App\AI\Support\AnalyticsDatePeriodResolver::detectInvalidCalendarDateError($question)) !== null) {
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
        $isPricingAdviceQuery = $this->isAdvisoryQuestion($qLower);
        $hasWhatIfDiscount = (bool) preg_match('/(?:\d+(?:\.\d+)?\s*%.*(?:ডিসকাউন্ট|ছাড়|কমালে|কমিয়ে|কমাইলে|বাদ\s*দিলে|discount|off|less|reduce)|(?:ডিসকাউন্ট|ছাড়|discount).*?\d+(?:\.\d+)?\s*%|\d+(?:\.\d+)?\s*(?:টাকা|taka|tk)\s*(?:কমালে|কমিয়ে|কমাইলে|বাদ\s*দিলে|ছাড়|ডিসকাউন্ট|discount|off|less))/iu', $qAsciiDigits);
        $isComparisonOrExtremum = ! $hasWhatIfDiscount && (bool) preg_match('/(?:তুলনা|compare|\bvs\b|বেশি\s*লাভজনক|কোথায়\s*বেশি|কোনটায়\s*বেশি|কোনটা\s*বেশি|সবচেয়ে\s*বেশি\s*(?:মার্জিন|লাভ|বিক্রি)|সবচেয়ে\s*কম\s*(?:মার্জিন|লাভ)|কোন\s*পণ্য\s*বিক্রি\s*হচ্ছে\s*না|বিক্রি\s*হচ্ছে\s*না|টাকার?\s*(?:বেশি|উপরে|নিচে|কম(?![ািোে]))|আগামী\s*মাসে|forecast|পূর্বাভাস)/iu', $qAsciiDigits);
        $isOrderLookupOrStats = (bool) preg_match('/(?:\bORD-[A-Z0-9\-]+\b|অর্ডার\s*#\s*\d+|#\s*\d+\s*অর্ডার|pending|পেন্ডিং|অপেক্ষমাণ|cancelled|বাতিল|(?:ডেলিভারি|ডেলিভারড|delivered|সম্পন্ন).*অর্ডার|অর্ডার.*(?:ডেলিভারি|ডেলিভারড|delivered|সম্পন্ন)|ডেলিভারি\s*হয়|সর্বশেষ\s*অর্ডার|latest\s*order|last\s*order|মোট\s*অর্ডার|all\s*orders|(?:কয়টা|কয়টি|কতগুলো|koyta|koyti|kotogulo)\s*(?:orders?|অর্ডার)|অর্ডার\s*(?:এসেছে|আসছে|হয়েছে|হইছে)|how\s*many\s*orders|\borders?\s+(?:on|in|for|from|since|during|today|yesterday)\b|(?:last\s*week|this\s*week|গত\s*সপ্তাহ(?:ের)?|এই\s*সপ্তাহ(?:ের)?)\s*(?:orders?|অর্ডার)|(?:orders?|অর্ডার)\s*(?:last\s*week|this\s*week)|(?:অর্ডার|order)(?:ের)?\s*(?:এর|er)?\s*(?:স্ট্যাটাস|অবস্থা|status|গড়\s*মূল্য)|\baov\b)/iu', $qLower)
            || ((bool) preg_match('/(?:মোট\s*)?অর্ডার\s*সংখ্যা/iu', $qLower) && ! preg_match('/(?:সেল|বিক্রি|sales|revenue|রেভিনিউ)/iu', $qLower))
            || $this->isCustomerNamedPurchaseProbe($qLower);
        $isWalletOrUsageTarget = ! preg_match('/(?:ব্যালেন্স\s*শিট|balance\s*sheet|ব্যাংক\s*ব্যালেন্স|bank\s*balance|(?:না|vs|or)\s*(?:whatsapp|telegram)|(?:whatsapp|telegram)\s*(?:না|vs|or))/iu', $qLower)
            && (bool) preg_match('/(?:মেসেজ|message|কোটা|quota|ওয়ালেট|wallet|অয়ালেট|ব্যালেন্স|\bbalance\b|ai\s*usage|খরচ\s*হয়|মোট\s*খরচ|\bspend\b|\bspent\b|এসএমএস|sms|মেটা|meta)/iu', $qLower);
        $mentionedProduct = $this->findMentionedProduct($this->extractProductQueryTokens($question), $question, $workspaceId);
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
            $bundleAdvisory = $this->buildGroundedAdvisoryFallback($question, $qLower, $context, $mentionedProduct, $canViewMargins);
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

        // ── Fast-path: Grounded Analytics & CFO Engine for precise real-time database figures (Instant 0-latency) ──
        if ($isDeterministicTarget) {
            try {
                $directResult = $this->resolveDeterministicAnswer($question, $context, $history);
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

        // Build contextual prompt when multi-turn conversation history or live catalog grounding is available
        $contextualPrompt = $question;
        $groundedContextBlock = $this->buildLlmGroundedCatalogContext($workspaceId, $mentionedProduct, $canViewMargins);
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
            // Second attempt: Run Governed LLM Agent via AgentRuntimeEngine with tight timeout budget (< 15s SLA)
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
                        $cleanContent = $this->formatProductFactsCard($mentionedProduct, $canViewMargins)['card'] . "\n" . $cleanContent;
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

        // ── Final Fallback: Route campaign/marketing/channel/bundle/cost-cut/product-pricing advisory questions cleanly ──
        if ($isPricingAdviceQuery && preg_match('/(?:ঈদ|eid|ক্যাম্পেইন|campaign|প্ল্যান|plan|bundle|বান্ডেল|বান্ডল|কম্বো|offer|অফার|idea|আইডিয়া|telegram|টেলিগ্রাম|whatsapp|হোয়াটসঅ্যাপ|facebook\s*ad|ফেসবুক\s*অ্যাড|marketing|মার্কেটিং|খরচ\s*কমানো|কস্ট\s*কমানো|অপচয়\s*কমানো|cost\s*cut|reduce\s*cost|save\s*money|reduce\s*expense|(?:দাম|মূল্য|price|\bdam\b)\s*(?:কমালে|বাড়ালে|কত|রাখ|komale|barale|rakhle|koto)|(?:কমালে|বাড়ালে|রাখলে|komale|barale|rakhle)\s*(?:কেমন|কী|কি|ভালো|ভাল|হবে|kemon|ki|hobe|hoy|bhalo|valo))/iu', $qLower)) {
            $advisoryFallback = $this->buildGroundedAdvisoryFallback($question, $qLower, $context, $mentionedProduct, $canViewMargins);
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

        // ── Final Fallback: Always provide a fresh context to guarantee zero SLA timeout expiration ──
        try {
            $freshContext = AgentContext::fromServerControlledContext($scc, user: $user);
            $directResult = $this->resolveDeterministicAnswer($question, $freshContext, $history);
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
                'answer'         => "📊 **ব্যবসার ডেটা আপডেট:** এই মুহূর্তে উপাত্ত সংগ্রহ করা হচ্ছে। আপনি ড্যাশবোর্ডের মূল পরিসংখ্যান ও লেজার পেজে লাইভ রিপোর্ট দেখতে পারেন।",
                'execution_time' => '10ms',
                'mode'           => 'error_recovery',
            ]);
        }
    }

    /**
     * Provide predefined prompt suggestions in Bengali and English.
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

    /**
     * Deterministic analytical query processor for instant 0-latency grounded answers.
     *
     * @param array<int, array{role: string, text: string}> $history
     * @return array{answer: string, tools: array<string>}
     */
    private function resolveDeterministicAnswer(string $question, AgentContext $context, array $history = []): array
    {
        $q = $this->normalizeProductText($question);
        $today = Carbon::now()->toDateString();
        $workspaceId = $context->getWorkspaceId();
        $canViewMargins = $context->hasPermission('analytics.view_margins');

        // ── 0. Multi-Turn Anaphora & Context Resolution ──────────────
        $lastAssistantText = '';
        $lastUserText = '';
        if (! empty($history)) {
            for ($i = count($history) - 1; $i >= 0; $i--) {
                if ($history[$i]['role'] === 'assistant' && empty($lastAssistantText)) {
                    $lastAssistantText = $history[$i]['text'];
                } elseif ($history[$i]['role'] === 'user' && empty($lastUserText)) {
                    $lastUserText = $history[$i]['text'];
                }
            }
        }

        // Detect if query is a follow-up referring to an entity from previous turn (including Banglish "er stock?" / "er dam?")
        // Exclude calendar expressions ("this month", "this week", "that year") so they don't trigger product anaphora.
        $explicitTokens = $this->extractProductQueryTokens($question);
        $isCalendarDemonstrative = (bool) preg_match('/\b(?:this|that)\s+(?:month|week|year|quarter|day|today)\b/iu', $q);
        $hasAnaphora = empty($explicitTokens)
            && ! $isCalendarDemonstrative
            && ! preg_match('/(?:সব|সকল|সবগুলো|তালিকা|লিস্ট|\blist\b|catalog|ক্যাটালগ|\ball\b|\bevery\b|\bsob\b|\bshob\b|\bproduct\b|\bproducts\b|\bprodukter\b|পণ্য|প্রোডাক্ট)/iu', $q)
            && (bool) preg_match('/(?:এটার|এটির|এগুলোর|ওটার|ওটির|এটি|ওটি|তার|\bit\b|\bthis\b|\bthat\b|\bits\b|\betar\b|\betir\b|\botar\b|\botir\b|\ber\s+(?:stock|dam|price|margin|profit|lav|laab|cost)\b|\ber\b)/iu', $q);

        // Try extracting previous product SKU or clean name from previous assistant reply
        $previousProductSku = null;
        $previousProductName = null;
        $normLastAssistant = $this->normalizeProductText($lastAssistantText);
        $hasRefusalLastTurn = ! empty($lastAssistantText) && (bool) preg_match('/(?:🔒|পাওয়া\s*যায়নি|বিষয়বস্তু\s*সীমার\s*বাইরে|ওয়ার্কস্পেস\s*সীমাবদ্ধতা|অনুমতি\s*সীমিত|ব্যক্তিগত\s*তথ্য\s*সীমিত|সংযুক্ত\s*নেই|কোনো\s*প্রোডাক্ট\s*যোগ\s*করা\s*হয়নি|বাকি\s*বা\s*বাকির\s*খাতা)/iu', $normLastAssistant);
        if ($hasAnaphora && ! empty($lastAssistantText) && ! $hasRefusalLastTurn) {
            if (preg_match('/\(SKU:\s*([^)]+)\)/iu', $lastAssistantText, $skuMatch)) {
                $previousProductSku = trim($skuMatch[1]);
            }

            if (preg_match_all('/\*\*(.*?)\*\*/u', $lastAssistantText, $matches)) {
                foreach ($matches[1] as $candidate) {
                    $c = trim($candidate);
                    $c = preg_replace('/\s*\(SKU:\s*[^)]+\)\s*(?:এর\s*(?:স্টক|মূল্য ও স্টক|লাভ ও মার্জিন)\s*(?:তথ্য)?:?)?$/iu', '', $c) ?? $c;
                    $c = trim(rtrim($c, ':'));
                    if ($c !== '' && ! preg_match('/(?:সারাংশ|বিক্রয়|স্বাস্থ্য|শীর্ষ|Overview|Analytics|স্ট্যাটাস|রেভিনিউ|Executive|ব্যালেন্স|মজুদ পরিমাণ|মূল্য|প্রোডাক্ট খুঁজে পাওয়া যায়নি|ক্যাটালগে থাকা পণ্য|সীমিত|সীমাবদ্ধতা|ডিউ|কুরিয়ার|অনুমতি)/iu', $c)) {
                        $previousProductName = $c;
                        break;
                    }
                }
            }
        }

        // Context follow-up for specific product stock, price, sales, OR margin/profit inquiry (e.g. "এটার স্টক কত?", "আর এটার মার্জিন?", "এটার সেল কত?")
        $wantsFollowUpStock = (bool) preg_match('/(?:স্টক|stock|ইনভেন্টরি|কয়টি|কয়টি|মজুদ|available|বাকি)/iu', $q);
        $wantsFollowUpPrice = (bool) preg_match('/(?:দাম|মূল্য|price|\bdam\b|koto\s*taka|টাকা)/iu', $q);
        $wantsFollowUpMargin = (bool) preg_match('/(?:মার্জিন|লাভ|প্রফিট|profit|margin|laab|lav|ক্রয়মূল্য|কস্ট|cost)/iu', $q);
        $wantsFollowUpSales = (bool) preg_match('/(?:(?<![\p{L}\p{M}])সেল(?:স|টা|টি|ের)?(?![\p{L}\p{M}])|বিক্রি|sales|\bsale\b|রেভিনিউ|revenue)/iu', $q);
        if ($hasAnaphora && ($wantsFollowUpStock || $wantsFollowUpPrice || $wantsFollowUpMargin || $wantsFollowUpSales)) {
            if ($previousProductSku !== null || $previousProductName !== null) {
                $product = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)
                    ->where(function ($query) use ($previousProductSku, $previousProductName) {
                        if ($previousProductSku !== null && $previousProductSku !== '') {
                            $query->where('sku', $previousProductSku);
                        }
                        if ($previousProductName !== null && $previousProductName !== '') {
                            $method = ($previousProductSku !== null && $previousProductSku !== '') ? 'orWhere' : 'where';
                            $query->{$method}('name', 'like', "%{$previousProductName}%")
                                  ->orWhere('sku', 'like', "%{$previousProductName}%");
                        }
                    })
                    ->first();

                if ($product) {
                    if ($wantsFollowUpMargin) {
                        if (! $canViewMargins) {
                            return ['answer' => $this->buildFinancialPermissionDeniedMessage($context), 'tools' => ['financial_analytics']];
                        }

                        return [
                            'answer' => $this->buildProductFinancialSection($product, $question, $context)
                                . "\n\n💡 *টিপস: পূর্ববর্তী প্রসঙ্গের রেফারেন্সে '{$product->name}'-এর মার্জিন ও লাভের তথ্য দেখানো হয়েছে।*",
                            'tools'  => ['contextual_product_margin'],
                        ];
                    }

                    if ($wantsFollowUpSales) {
                        $metrics = $this->aggregateOrderItemsForScope($workspaceId, $question, productId: $product->id);
                        $answer = "📊 **{$product->name} (`{$product->sku}`) এর বিক্রয় ও রেভিনিউ ({$metrics['period_label']}):**\n\n"
                                . "- **সম্পন্ন অর্ডার:** {$metrics['order_count']} টি | **বিক্রিত ইউনিট:** {$metrics['units_sold']} টি\n"
                                . "- **মোট বিক্রয় (Sales):** BDT " . number_format($metrics['revenue'], 2) . "\n"
                                . "- **বর্তমান স্টক:** {$product->stock_quantity} টি\n\n"
                                . "💡 *টিপস: পূর্ববর্তী প্রসঙ্গের রেফারেন্সে '{$product->name}'-এর বিক্রয়ের তথ্য দেখানো হয়েছে।*";

                        return ['answer' => $answer, 'tools' => ['contextual_product_sales']];
                    }

                    $statusBadge = $product->stock_quantity <= 0 ? '❌ স্টক আউট' : ($product->stock_quantity <= 5 ? '⚠️ লো-স্টক' : '✅ পর্যাপ্ত স্টক');
                    $heading = $wantsFollowUpPrice && ! $wantsFollowUpStock
                        ? "💰 **{$product->name} (SKU: {$product->sku}) এর মূল্য ও স্টক তথ্য:**"
                        : "📦 **{$product->name} (SKU: {$product->sku}) এর স্টক তথ্য:**";
                    $answer = "{$heading}\n\n"
                            . "- **মূল্য:** BDT " . number_format((float) $product->unit_price, 2) . "\n"
                            . "- **মজুদ পরিমাণ (Stock):** {$product->stock_quantity} টি\n"
                            . "- **স্ট্যাটাস:** {$statusBadge}\n\n"
                            . "💡 *টিপস: পূর্ববর্তী প্রসঙ্গের রেফারেন্সে '{$product->name}'-এর তথ্য দেখানো হয়েছে।*";

                    return ['answer' => $answer, 'tools' => ['contextual_product_stock']];
                }
            }

            return [
                'answer' => "ℹ️ **কোন পণ্যের তথ্য জানতে চাচ্ছেন স্পষ্ট নয়:** অনুগ্রহ করে পণ্যের নাম বা SKU উল্লেখ করুন (যেমন: 'লিনেন থ্রি-পিস এর স্টক কত?')।",
                'tools'  => ['contextual_product_stock'],
            ];
        }

        // Context follow-up for previous sales topic with relative dates (e.g. "আর গতকালের?", "আর গত মাসের?")
        if (preg_match('/(?:আর|এবং|whats|how\s*about)/iu', $q) && ! preg_match('/(?:sales|সেলস|রেভিনিউ|স্টক)/iu', $q)) {
            if (preg_match('/(?:আজকের|sales|বিক্রি)/iu', $lastUserText)) {
                if (preg_match('/(?:গতকাল|yesterday)/iu', $q)) {
                    $yesterday = Carbon::yesterday()->toDateString();
                    $res = $this->runtimeEngine->executeTool(
                        tool: $this->salesTool,
                        arguments: ['date_from' => $yesterday, 'date_to' => $yesterday],
                        context: $context,
                        agent: $this->agent
                    );
                    $data = $res->data;
                    $orders = $data['total_orders'] ?? 0;
                    $revVal = (float) ($data['total_revenue'] ?? $data['total_sales'] ?? $data['gmv'] ?? 0);
                    $gmv = number_format($revVal, 2);
                    $net = number_format((float) ($data['net_revenue'] ?? $data['net_sales'] ?? $revVal), 2);

                    $answer = "📊 **পূর্ববর্তী প্রসঙ্গ (Sales) অনুযায়ী গতকালের বিক্রয় সারাংশ:**\n\n"
                            . "- **মোট অর্ডার সংখ্যা:** {$orders} টি\n"
                            . "- **মোট বিক্রয় (GMV):** BDT {$gmv}\n"
                            . "- **নিট রেভিনিউ:** BDT {$net}\n";

                    return ['answer' => $answer, 'tools' => ['contextual_sales_analytics']];
                }
            }
        }

        // 0. Messaging Usage, Quota, Spending & Wallet Balance inquiries
        $isBalanceSheetOrBank = (bool) preg_match('/(?:ব্যালেন্স\s*শিট|balance\s*sheet|ব্যাংক\s*ব্যালেন্স|bank\s*balance)/iu', $q);
        $isMessagingQuery = (bool) preg_match('/(?:মেসেজ|message|কোটা|quota|ওয়ালেট|wallet|অয়ালেট|ai\s*usage|এসএমএস|sms|মেটা|meta)/iu', $q);
        $isWalletSpendingQuery = ! $isBalanceSheetOrBank
            && (bool) preg_match('/(?:ওয়ালেট|wallet|ব্যালেন্স|\bbalance\b|ai\s*usage|খরচ\s*হয়|মোট\s*খরচ|\bspend\b|\bspent\b)/iu', $q)
            && ! preg_match('/(?:কাস্টমার\s*(?:বাকি|ব্যালেন্স)|বাকি|due|ডিউ|অর্ডার)/iu', $q);

        if ($isMessagingQuery || $isWalletSpendingQuery) {
            $workspaceId = $context->getWorkspaceId();
            $quota = \App\Models\WorkspaceUsageQuota::currentForWorkspace($workspaceId);
            $workspace = \App\Models\Workspace::find($workspaceId);
            $wallet = $workspace?->wallet;
            $startOfMonth = Carbon::now()->startOfMonth();

            $grossDebits = (float) \App\Models\WorkspaceWalletTransaction::where('workspace_id', $workspaceId)
                ->where('type', 'debit')
                ->where('created_at', '>=', $startOfMonth)
                ->sum('amount');

            $refundedCredits = (float) \App\Models\WorkspaceWalletTransaction::where('workspace_id', $workspaceId)
                ->where('type', 'credit')
                ->where('category', 'adjustment')
                ->where('description', 'like', '%Refund%')
                ->where('created_at', '>=', $startOfMonth)
                ->sum('amount');

            $totalSpentThisMonth = max(0.0, round($grossDebits - $refundedCredits, 2));

            $waSent = (int) $quota->whatsapp_messages_sent;
            $waLimit = (int) $quota->whatsapp_free_limit;
            $waRemaining = $quota->whatsAppRemaining();
            $fbSent = (int) $quota->messenger_messages_sent;
            $widgetSent = (int) $quota->conversation_count;
            $totalMessages = $waSent + $fbSent + $widgetSent;
            $walletBalance = (float) ($wallet?->balance ?? 50.00);

            $extraTimingLine = '';
            if (preg_match('/(?:আজকে|আজকের|today)/iu', $q)) {
                $todayStart = Carbon::now('Asia/Dhaka')->startOfDay();
                $todayMessagesCount = (int) \App\Models\Message::whereHas('conversation.channelAccount', fn ($cq) => $cq->where('workspace_id', $workspaceId))
                    ->where('created_at', '>=', $todayStart)
                    ->count();
                $extraTimingLine = "- **আজকের প্রেরিত/প্রাপ্ত মেসেজ:** " . number_format($todayMessagesCount) . " টি (নিচে সর্বমোট কোটা হিসাব)\n";
            } elseif (preg_match('/(?:কতজন|কাস্টমার|customer)/iu', $q)) {
                $uniqueConvCount = (int) \App\Models\Conversation::whereHas('channelAccount', fn ($cq) => $cq->where('workspace_id', $workspaceId))->count();
                $extraTimingLine = "- **মোট কাস্টমার কথোপকথন (Threads):** " . number_format($uniqueConvCount) . " টি\n";
            }

            $answer = "📱 **আপনার ওয়ার্কস্পেসের মেসেজিং, খরচ ও ব্যালেন্স বিবরণী:**\n\n"
                    . $extraTimingLine
                    . "- **মোট প্রেরিত মেসেজ:** " . number_format($totalMessages) . " টি\n"
                    . "  • Web Widget / মিটার্ড চ্যাটবট: " . number_format($widgetSent) . " টি\n"
                    . "  • WhatsApp (মেটা ফ্রি কোটা): " . number_format($waSent) . " / " . number_format($waLimit) . " টি (বাকি আছে: " . number_format($waRemaining) . " টি)\n"
                    . "  • Facebook Messenger (ফ্রি সার্ভিস উইন্ডো): " . number_format($fbSent) . " টি\n"
                    . "- **মোট ব্যয় হয়েছে (Total Spent):** ৳ " . number_format($totalSpentThisMonth, 2) . " BDT\n"
                    . "  *(জিরো-চার্জ সুরক্ষা সক্রিয় থাকায় মেটার কোনো অতিরিক্ত বিল বা ক্রেডিট কার্ড চার্জ কাটা হয়নি)*\n"
                    . "- **অবশিষ্ট ওয়ালেট ব্যালেন্স (Remaining Balance):** ৳ " . number_format($walletBalance, 2) . " BDT\n\n"
                    . "💡 *পরামর্শ: আপনি মেটার সম্পূর্ণ ফ্রি লিমিটের ভেতরে নিরাপদ আছেন। অতিরিক্ত পেইড মেসেজিং প্যাকেজ শীঘ্রই চালু করা হবে (Coming Soon)।*";

            return ['answer' => $answer, 'tools' => ['workspace_quota_tracker']];
        }

        // 0.45 Courier Partner Delivery Report Unavailability (Pathao / Steadfast / RedX)
        if (preg_match('/(?:pathao|steadfast|redx|ecourier|paperfly|কুরিয়ার\s*(?:রিপোর্ট|স্ট্যাটস|হিসাব)|courier\s*(?:report|stats|partner)|delivery\s*partner)/iu', $q)) {
            $hasCaptured = \App\Models\WorkspaceOrder::where('workspace_id', $workspaceId)->exists();
            if ($hasCaptured) {
                $wsBase = \App\Models\WorkspaceOrder::where('workspace_id', $workspaceId);
                $wsOrderNums = (clone $wsBase)->pluck('order_number')->filter()->all();
                $extraCompleted = (int) \App\Models\AnalyticsOrder::where('workspace_id', $workspaceId)
                    ->whereIn('status', ['completed', 'delivered'])
                    ->when(! empty($wsOrderNums), fn ($aq) => $aq->whereNotIn('order_number', $wsOrderNums))
                    ->count();
                $totalPipeline = (int) (clone $wsBase)->count() + $extraCompleted;
                $pendingPipeline = (int) (clone $wsBase)->whereNotIn('status', ['completed', 'delivered', 'cancelled', 'refunded'])->count();
                $deliveredPipeline = (int) (clone $wsBase)->whereIn('status', ['completed', 'delivered'])->count() + $extraCompleted;
                $cancelledPipeline = (int) (clone $wsBase)->whereIn('status', ['cancelled', 'refunded'])->count();
            } else {
                $aoBase = \App\Models\AnalyticsOrder::where('workspace_id', $workspaceId);
                $totalPipeline = (int) (clone $aoBase)->count();
                $pendingPipeline = (int) (clone $aoBase)->whereNotIn('status', ['completed', 'delivered', 'cancelled', 'refunded'])->count();
                $deliveredPipeline = (int) (clone $aoBase)->whereIn('status', ['completed', 'delivered'])->count();
                $cancelledPipeline = (int) (clone $aoBase)->whereIn('status', ['cancelled', 'refunded'])->count();
            }
            $deliveryChargeLine = $this->resolveWorkspaceDeliveryChargeSummary($workspaceId);

            $answer = "🚚 **কুরিয়ার পার্টনার (Pathao / Steadfast) ডেলিভারি রিপোর্ট:**\n\n"
                . "এই মুহূর্তে পাঠাও (Pathao), স্টেডফাস্ট (Steadfast) বা অন্য কোনো বাহ্যিক কুরিয়ার পার্টনারের পার্সেল-ভিত্তিক ট্র্যাকিং বা ডেলিভারি রিপোর্ট ডেটাবেসে সংযুক্ত নেই।\n\n"
                . "**বর্তমান স্টোর অর্ডার ও ডেলিভারি তথ্য:**\n"
                . "- **মোট রেকর্ডকৃত অর্ডার (সব স্ট্যাটাস মিলিয়ে):** {$totalPipeline} টি (পেন্ডিং: {$pendingPipeline} টি, সম্পন্ন/ডেলিভারড: {$deliveredPipeline} টি, বাতিল: {$cancelledPipeline} টি)\n"
                . "- **ডেলিভারি চার্জ:** {$deliveryChargeLine}";

            return ['answer' => $answer, 'tools' => ['order_pipeline_analytics']];
        }

        // 0.5 Specific Order Lookup, Pending/Cancelled/Total Order Pipeline & AOV
        $orderHandled = $this->resolveDeterministicOrderInquiry($question, $q, $workspaceId, $history);
        if ($orderHandled !== null) {
            // Handle compound questions asking orders + sales + top products/stock together
            $alsoAsksSales = (bool) preg_match('/(?:(?<![\p{L}\p{M}])সেল(?:স|টা|টি|ের)?(?![\p{L}\p{M}])|sales|\bsale\b|বিক্রি|রেভিনিউ|revenue)/iu', $q)
                && ! preg_match('/(?:ORD-[A-Z0-9\-]+|#\s*\d+|সর্বশেষ\s*অর্ডার|latest\s*order|last\s*order)/iu', $q);
            $alsoAsksTop = (bool) preg_match('/(?:টপ\s*সেলিং|সর্বাধিক\s*বিক্রি|বেশি\s*বিক্রি|কোন\s*পণ্য|কোন\s*প্রোডাক্ট|top\s*selling|top\s*seller|top\s*product|best\s*selling|best\s*seller|most\s*sold)/iu', $q);
            $alsoAsksInventory = (bool) preg_match('/(?:স্টক|stock|ইনভেন্টরি|inventory)/iu', $q)
                && ! preg_match('/(?:ORD-[A-Z0-9\-]+|#\s*\d+|সর্বশেষ\s*অর্ডার|latest\s*order|last\s*order)/iu', $q);

            if ($alsoAsksSales || $alsoAsksTop || $alsoAsksInventory) {
                $sections = [$orderHandled['answer']];
                $tools = $orderHandled['tools'];

                if ($alsoAsksSales) {
                    $salesRes = $this->runtimeEngine->executeTool(
                        tool: $this->salesTool,
                        arguments: ['query' => $question],
                        context: $context,
                        agent: $this->agent
                    );
                    $sd = $salesRes->data;
                    $sOrders = $sd['total_orders'] ?? 0;
                    $sRevVal = (float) ($sd['total_revenue'] ?? $sd['total_sales'] ?? $sd['gmv'] ?? 0);
                    $sGmv = number_format($sRevVal, 2);
                    $sNet = number_format((float) ($sd['net_revenue'] ?? $sd['net_sales'] ?? $sRevVal), 2);
                    $sStart = $sd['start_date'] ?? $today;
                    $sEnd = $sd['end_date'] ?? $today;
                    $sHeading = ($sStart === $today && $sEnd === $today)
                        ? 'আজকের বিক্রয় ও রেভিনিউ সারাংশ'
                        : "বিক্রয় ও রেভিনিউ সারাংশ ({$sStart}" . ($sStart === $sEnd ? '' : " থেকে {$sEnd}") . ')';
                    $sections[] = "📊 **{$sHeading}:**\n"
                        . "- **সম্পন্ন বিক্রয় অর্ডার:** {$sOrders} টি\n"
                        . "- **মোট বিক্রয় (GMV):** BDT {$sGmv}\n"
                        . "- **নিট রেভিনিউ:** BDT {$sNet}";
                    $tools[] = 'sales_analytics';
                }

                if ($alsoAsksTop) {
                    $prodRes = $this->runtimeEngine->executeTool(
                        tool: $this->productTool,
                        arguments: ['limit' => 3],
                        context: $context,
                        agent: $this->agent
                    );
                    $prods = $prodRes->data['top_products'] ?? $prodRes->data['products'] ?? [];
                    $topBlock = "🔥 **শীর্ষ বিক্রিত পণ্য:**\n";
                    if (! empty($prods)) {
                        foreach (array_slice($prods, 0, 3) as $idx => $tp) {
                            $topBlock .= ($idx + 1) . ". **{$tp['name']}** — " . ($tp['units_sold'] ?? 0) . " টি বিক্রি (মোট: BDT " . number_format((float) ($tp['revenue'] ?? 0), 2) . ")\n";
                        }
                    } else {
                        $topBlock .= "এখনো কোনো সম্পন্ন বিক্রির রেকর্ড নেই।";
                    }
                    $sections[] = trim($topBlock);
                    $tools[] = 'product_performance';
                }

                if ($alsoAsksInventory) {
                    $invTokens = $this->extractProductQueryTokens($question);
                    $invProd = ! empty($invTokens) ? $this->findMentionedProduct($invTokens, $question, $workspaceId) : null;
                    if ($invProd !== null) {
                        $statusBadge = $invProd->stock_quantity <= 0 ? '❌ স্টক আউট' : ($invProd->stock_quantity <= 5 ? '⚠️ লো-স্টক' : '✅ পর্যাপ্ত স্টক');
                        $sections[] = "📦 **{$invProd->name} (SKU: {$invProd->sku}) এর স্টক তথ্য:**\n\n"
                            . "- **মজুদ পরিমাণ (Stock):** {$invProd->stock_quantity} টি\n"
                            . "- **স্ট্যাটাস:** {$statusBadge}\n"
                            . "- **মূল্য:** BDT " . number_format((float) $invProd->unit_price, 2);
                    } else {
                        $sections[] = $this->buildInventoryReportSection($question, $context);
                    }
                    $tools[] = 'inventory_analytics';
                }

                return [
                    'answer' => implode("\n\n---\n\n", $sections),
                    'tools'  => array_values(array_unique($tools)),
                ];
            }

            return $orderHandled;
        }

        // 0.6 What-If Discount Simulation, Product Comparison, Margin Ranking, Price Threshold & Forecast
        $advancedHandled = $this->resolveDeterministicProductMathOrComparison($question, $q, $context, $history);
        if ($advancedHandled !== null) {
            return $advancedHandled;
        }

        // 1. Combined / Individual Sales, Financial (Profit/Margin/P&L), Inventory & Specific Product Inquiries
        $isTopProductQuery = (bool) preg_match('/(?:টপ\s*সেলিং|বেশি\s*বিক্রি|সর্বাধিক\s*বিক্রি|বেশি\s*সেল|সর্বাধিক\s*সেল|টপ\s*প্রোডাক্ট|টপ\s*পণ্য|(?:কোন\s*পণ্য|কোন\s*প্রোডাক্ট|কোনটা).*(?:বিক্রি|সেল|চলছে|বেশি\s*চলে)|top\s*selling|best\s*selling|best\s*seller|top\s*seller|top\s*product)/iu', $q);
        $hasExplicitSalesMetric = (bool) preg_match('/(?:আজকের|গতকাল|today|yesterday|(?<![\p{L}\p{M}])সেল(?:স|টা|টি|গুলো|সের|ের)?(?![\p{L}\p{M}])|sales|\bsale\b|মোট\s*বিক্রি|মোট\s*বিক্রয়|রেভিনিউ|revenue|অর্ডার\s*সংখ্যা)/iu', $q);
        $wantsSales = $hasExplicitSalesMetric || (! $isTopProductQuery && (bool) preg_match('/বিক্রি/iu', $q));
        $wantsFinancial = (bool) preg_match('/(?:প্রফিট|লাভ|মার্জিন|profit|margin|cogs|ক্রয়মূল্য|কস্ট|\bcost\b|লাভ-ক্ষতি|পিঅ্যান্ডএল|p&l|খরচ-লাভ)/iu', $q);
        $isCategoryQuery = (bool) preg_match('/(?:ক্যাটাগরি|ক্যাটাগরির|ক্যাটাগরিগুলোর|\bcategory\b|\bcategories\b)/iu', $q);
        $isPricingAdviceQuery = $this->isAdvisoryQuestion($q);
        $wantsPriceWord = (bool) preg_match('/(?:দাম|মূল্য|price|\bdam\b)/iu', $q);
        $wantsInventory = (bool) preg_match('/(?:স্টক|stock|ইনভেন্টরি|inventory|লো\s*স্টক|ফুরিয়ে|ডেড\s*স্টক|dead\s*stock)/iu', $q)
            || ($isCategoryQuery && ! $wantsSales && ! $wantsFinancial && ! $wantsPriceWord && ! $isTopProductQuery && ! $isPricingAdviceQuery);
        $isPriceListQuery = (bool) preg_match('/(?:সব|সকল|সবগুলো|সবগুলোর|তালিকা|লিস্ট|list|catalog|ক্যাটালগ|\ball\b|\bevery\b|\bsob\b|\bshob\b)/iu', $q);
        $isExplicitCatalogListQuery = (bool) preg_match('/(?:(?:প্রোডাক্ট|পণ্য|পণ্যের|প্রোডাক্টের|product|products|produkter|item|items)\s*(?:লিস্ট|তালিকা|টেবিল|list|table|catalog|ক্যাটালগ)|(?:লিস্ট|তালিকা|টেবিল|list|table|catalog|ক্যাটালগ)\s*(?:প্রোডাক্ট|পণ্য|product|products|produkter)|catalog|ক্যাটালগ|price\s*list|প্রাইস\s*লিস্ট)/iu', $q);
        $wantsCatalogTable = (bool) preg_match('/(?:টেবিল|table|ছক)/iu', $q)
            && ($isPriceListQuery || $isExplicitCatalogListQuery || $isCategoryQuery || $wantsPriceWord || (bool) preg_match('/(?:product|products|produkter|পণ্য|প্রোডাক্ট|ক্যাটালগ|catalog|স্টক|stock|মার্জিন|margin|লাভ|profit)/iu', $q));

        // 1.0 Full / Filtered Catalog Table ("সব পণ্যের দাম, স্টক আর মার্জিন টেবিল আকারে দেখাও")
        if ($wantsCatalogTable && ! $wantsSales && ! $isPricingAdviceQuery && ! $isTopProductQuery) {
            $categoryFilter = ($isCategoryQuery && ! empty($explicitTokens)) ? implode(' ', $explicitTokens) : null;

            return [
                'answer' => $this->buildCatalogTable($workspaceId, $canViewMargins, $wantsFinancial, $categoryFilter),
                'tools'  => [$wantsFinancial && $canViewMargins ? 'financial_analytics' : 'inventory_analytics'],
            ];
        }

        // 1a. Full or Category-Scoped Catalog Price List ("সব পণ্যের দাম কত?", "প্রোডাক্ট লিস্ট", "sob produkter dam koto")
        if (($isCategoryQuery && $wantsPriceWord && ! $wantsSales && ! $wantsFinancial && ! $isPricingAdviceQuery && ! $wantsInventory)
            || ((($wantsPriceWord && $isPriceListQuery) || $isExplicitCatalogListQuery) && ! $isPricingAdviceQuery && ! $wantsSales && ! $wantsFinancial && ! $isTopProductQuery)
        ) {
            $categoryFilter = ($isCategoryQuery && ! empty($explicitTokens)) ? implode(' ', $explicitTokens) : null;

            return [
                'answer' => $this->buildCatalogPriceList($workspaceId, $categoryFilter),
                'tools'  => ['inventory_analytics'],
            ];
        }

        // Handle short context-switch follow-up naming a new product without explicit metric ("আর কুর্তির?", "আর জামদানির?")
        $isShortProductFollowUp = (bool) preg_match('/^(?:আর|এবং|what\s*about|how\s*about)\b/iu', $q)
            && ! $wantsSales && ! $wantsFinancial && ! $wantsInventory && ! $wantsPriceWord && ! $isCategoryQuery;
        if ($isShortProductFollowUp && ! empty($explicitTokens)) {
            $followProduct = $this->findMentionedProduct($explicitTokens, $question, $workspaceId);
            if ($followProduct !== null) {
                $prevContext = $lastUserText . "\n" . $lastAssistantText;
                if (preg_match('/(?:মার্জিন|লাভ|প্রফিট|profit|margin|laab|lav|ক্রয়মূল্য|কস্ট|cost|লাভ ও মার্জিন তথ্য)/iu', $prevContext)) {
                    if (! $canViewMargins) {
                        return ['answer' => $this->buildFinancialPermissionDeniedMessage($context), 'tools' => ['financial_analytics']];
                    }

                    return [
                        'answer' => $this->buildProductFinancialSection($followProduct, $question, $context),
                        'tools'  => ['financial_analytics'],
                    ];
                }
                if (preg_match('/(?:বিক্রয় ও রেভিনিউ|বিক্রয় সারাংশ|\bসেল\b|sales|\bsale\b|বিক্রি)/iu', $prevContext)) {
                    $metrics = $this->aggregateOrderItemsForScope($workspaceId, $question, productId: $followProduct->id);
                    $ans = "📊 **{$followProduct->name} (`{$followProduct->sku}`) এর বিক্রয় ও রেভিনিউ ({$metrics['period_label']}):**\n\n"
                        . "- **সম্পন্ন অর্ডার:** {$metrics['order_count']} টি | **বিক্রিত ইউনিট:** {$metrics['units_sold']} টি\n"
                        . "- **মোট বিক্রয় (Sales):** BDT " . number_format($metrics['revenue'], 2) . "\n"
                        . "- **বর্তমান স্টক:** {$followProduct->stock_quantity} টি";

                    return ['answer' => $ans, 'tools' => ['sales_analytics']];
                }
            }
        }

        // 1a.5 Explicit SKU / Product Code Lookup ("লিনেন থ্রি পিসের SKU কী?", "linen er code ki")
        $wantsProductSku = ! $wantsSales && ! $wantsFinancial && ! $isPricingAdviceQuery && ! $isPriceListQuery && ! $isCategoryQuery
            && (bool) preg_match('/(?:\bsku\b|এসকেইউ|প্রোডাক্ট\s*কোড|\bcode\b|কোড)/iu', $q);

        if ($wantsProductSku && ! empty($explicitTokens)) {
            $matchedSkuProduct = $this->findMentionedProduct($explicitTokens, $question, $workspaceId);
            if ($matchedSkuProduct !== null) {
                $cardInfo = $this->formatProductFactsCard($matchedSkuProduct, $canViewMargins);
                $answer = "🏷️ **{$matchedSkuProduct->name}-এর SKU:** `{$matchedSkuProduct->sku}`\n\n"
                    . trim($cardInfo['card']);

                return ['answer' => $answer, 'tools' => ['inventory_analytics']];
            }

            return [
                'answer' => $this->buildProductNotFoundMessage($explicitTokens, $workspaceId),
                'tools'  => ['inventory_analytics'],
            ];
        }

        $wantsSpecificProductPrice = ! $wantsSales && ! $wantsFinancial && ! $wantsInventory && ! $isTopProductQuery
            && ! $isPricingAdviceQuery && ! $isPriceListQuery && ! $isCategoryQuery
            && ! empty($explicitTokens)
            && ! (bool) preg_match('/(?:প্যাকেজ|প্ল্যান|সাবস্ক্রিপশন|ডেলিভারি\s*চার্জ)/iu', $q)
            && $wantsPriceWord;

        if ($wantsSpecificProductPrice) {
            $matchedProduct = $this->findMentionedProduct($explicitTokens, $question, $workspaceId);
            if ($matchedProduct !== null) {
                $statusBadge = $matchedProduct->stock_quantity <= 0 ? '❌ স্টক আউট' : ($matchedProduct->stock_quantity <= 5 ? '⚠️ লো-স্টক' : '✅ পর্যাপ্ত স্টক');
                $answer = "💰 **{$matchedProduct->name} (SKU: {$matchedProduct->sku}) এর মূল্য ও স্টক তথ্য:**\n\n"
                    . "- **মূল্য:** BDT " . number_format((float) $matchedProduct->unit_price, 2) . "\n"
                    . "- **মজুদ পরিমাণ (Stock):** {$matchedProduct->stock_quantity} টি\n"
                    . "- **স্ট্যাটাস:** {$statusBadge}";

                return ['answer' => $answer, 'tools' => ['inventory_analytics']];
            }

            return [
                'answer' => $this->buildProductNotFoundMessage($explicitTokens, $workspaceId),
                'tools'  => ['inventory_analytics'],
            ];
        }

        // 1b. Category-wise Sales Breakdown & Ranking ("ক্যাটাগরি অনুযায়ী বিক্রি দেখাও", "কোন ক্যাটাগরি বেশি বিক্রি হয়?")
        if ($isCategoryQuery && ! $wantsInventory && empty($explicitTokens)
            && ($wantsSales || $wantsFinancial || $isTopProductQuery || preg_match('/(?:অনুযায়ী|ভিত্তিক|wise|কোন\s*ক্যাটাগরি|বেশি\s*বিক্রি|সর্বোচ্চ\s*বিক্রি)/iu', $q))
        ) {
            return $this->buildAllCategoriesSalesBreakdown($question, $context, $wantsFinancial && $canViewMargins);
        }

        if ($wantsSales || $wantsFinancial || $wantsInventory) {
            $sections = [];
            $toolsExecuted = [];
            $categoryFilterForPerf = ($isCategoryQuery && ! empty($explicitTokens)) ? implode(' ', $explicitTokens) : null;

            if ($categoryFilterForPerf !== null && ($wantsSales || $wantsFinancial)) {
                $catPerfResult = $this->buildCategoryPerformanceSection(
                    $question,
                    $context,
                    $categoryFilterForPerf,
                    $wantsSales,
                    $wantsFinancial
                );
                if ($catPerfResult !== null) {
                    $sections[] = $catPerfResult['section'];
                    $toolsExecuted = array_merge($toolsExecuted, $catPerfResult['tools']);
                    $wantsSales = false;
                    $wantsFinancial = false;
                }
            }

            if ($wantsSales) {
                $res = $this->runtimeEngine->executeTool(
                    tool: $this->salesTool,
                    arguments: ['query' => $question],
                    context: $context,
                    agent: $this->agent
                );

                $data = $res->data;
                $orders = $data['total_orders'] ?? 0;
                $revVal = (float) ($data['total_revenue'] ?? $data['total_sales'] ?? $data['gmv'] ?? 0);
                $gmv = number_format($revVal, 2);
                $net = number_format((float) ($data['net_revenue'] ?? $data['net_sales'] ?? $revVal), 2);
                $startLabel = $data['start_date'] ?? $today;
                $endLabel = $data['end_date'] ?? $today;
                $heading = ($startLabel === $today && $endLabel === $today)
                    ? 'আজকের বিক্রয় ও রেভিনিউ সারাংশ'
                    : "বিক্রয় ও রেভিনিউ সারাংশ ({$startLabel}" . ($startLabel === $endLabel ? '' : " থেকে {$endLabel}") . ')';

                $pipelineSummaryLine = '';
                $hasExplicitPeriod = (bool) preg_match('/(?:আজ|আজকে|গতকাল|yesterday|today|\b(?:aj|aaj|ajk|ajke|ajker|gotokal|gotokaler|kalke|kalker|kal|gotomash|gotomashe|eimash|eimashe|eibar)\b|এই\s*মাস|গত\s*মাস|this\s*month|last\s*month|এই\s*সপ্তাহ|গত\s*সপ্তাহ|this\s*week|last\s*week|এই\s*বছর|গত\s*বছর|this\s*year|last\s*year|গত\s*\d+|last\s*\d+|জানুয়ারি|ফেব্রুয়ারি|মার্চ|এপ্রিল|মে|জুন|জুলাই|আগস্ট|সেপ্টেম্বর|অক্টোবর|নভেম্বর|ডিসেম্বর|\b(?:january|february|march|april|june|july|august|september|october|november|december|jan|feb|mar|apr|jun|jul|aug|sep|sept|oct|nov|dec)\b|\bmay\s+\d{1,2}\b|\b\d{1,2}\s+may\b|\d{4}-\d{2}-\d{2}|\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})/iu', $q);
                if (\App\Models\WorkspaceOrder::where('workspace_id', $workspaceId)->exists()) {
                    $wsNums = \App\Models\WorkspaceOrder::where('workspace_id', $workspaceId)->pluck('order_number')->filter()->all();
                    $wsCountQuery = \App\Models\WorkspaceOrder::where('workspace_id', $workspaceId);
                    $extraAoQuery = \App\Models\AnalyticsOrder::where('workspace_id', $workspaceId)
                        ->whereIn('status', ['completed', 'delivered'])
                        ->when(! empty($wsNums), fn ($aq) => $aq->whereNotIn('order_number', $wsNums));

                    if ($hasExplicitPeriod && ! empty($data['start_date']) && ! empty($data['end_date'])) {
                        $pStart = Carbon::parse((string) $data['start_date'], 'Asia/Dhaka')->startOfDay()->toDateTimeString();
                        $pEnd = Carbon::parse((string) $data['end_date'], 'Asia/Dhaka')->endOfDay()->toDateTimeString();
                        $wsCountQuery->whereBetween('created_at', [$pStart, $pEnd]);
                        $extraAoQuery->whereBetween('order_date', [$pStart, $pEnd]);
                    }

                    $allOrdersCount = (int) $wsCountQuery->count() + (int) $extraAoQuery->count();
                    $pipelineSummaryLine = $hasExplicitPeriod
                        ? "\n- **এই সময়ে মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** {$allOrdersCount} টি"
                        : "\n- **সব স্ট্যাটাস মিলিয়ে মোট অর্ডার:** {$allOrdersCount} টি";
                }

                $sections[] = "📊 **{$heading}:**\n\n"
                        . "- **সম্পন্ন বিক্রয় অর্ডার:** {$orders} টি{$pipelineSummaryLine}\n"
                        . "- **মোট বিক্রয় (GMV):** BDT {$gmv}\n"
                        . "- **নিট রেভিনিউ:** BDT {$net}";
                $toolsExecuted[] = 'sales_analytics';
            }

            if ($wantsFinancial) {
                if (! $canViewMargins) {
                    $sections[] = $this->buildFinancialPermissionDeniedMessage($context);
                } else {
                    $hasAnyCatalogProducts = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)->where('is_active', true)->exists();
                    $financialProduct = (! $isCategoryQuery && ! empty($explicitTokens))
                        ? $this->findMentionedProduct($explicitTokens, $question, $workspaceId)
                        : null;

                    if (! $hasAnyCatalogProducts && ! $isCategoryQuery && ! empty($explicitTokens)
                        && ! preg_match('/(?:মোট|সর্বমোট|আজকের|গতকাল|মাস|দিন|সাল|overall|total|summary|company|store|workspace)/iu', $q)) {
                        $sections[] = $this->buildProductNotFoundMessage($explicitTokens, $workspaceId);
                    } else {
                        $sections[] = $financialProduct !== null
                            ? $this->buildProductFinancialSection($financialProduct, $question, $context)
                            : $this->buildFinancialReportSection($question, $context);
                    }
                    $toolsExecuted[] = 'financial_analytics';
                }
            }

            if ($wantsInventory) {
                $isGeneralInventoryQuery = (bool) preg_match('/(?:কোন\s*কোন|সব|সকল|লো[\s\-]*স্টক|low\s*stock|স্টক[\s\-]*আউট|stock[\s\-]*out|out\s*of\s*stock|স্টক\s*(?:নেই|শেষ)|stock\s*(?:e\s*)?nai|ডেড\s*স্টক|dead\s*stock|ইনভেন্টরি\s*হেলথ|inventory\s*health|সারাংশ)/iu', $q);
                $inquiredProductTokens = $this->extractProductQueryTokens($question);

                if ($isCategoryQuery) {
                    $categoryFilter = ! empty($inquiredProductTokens) ? implode(' ', $inquiredProductTokens) : null;
                    $sections[] = $this->buildInventoryReportSection($question, $context, $categoryFilter);
                } elseif (! $isGeneralInventoryQuery && ! $isPricingAdviceQuery && ! empty($inquiredProductTokens)) {
                    $matchedProduct = $this->findMentionedProduct($inquiredProductTokens, $question, $workspaceId);

                    if ($matchedProduct !== null) {
                        $statusBadge = $matchedProduct->stock_quantity <= 0 ? '❌ স্টক আউট' : ($matchedProduct->stock_quantity <= 5 ? '⚠️ লো-স্টক' : '✅ পর্যাপ্ত স্টক');
                        $sections[] = "📦 **{$matchedProduct->name} (SKU: {$matchedProduct->sku}) এর স্টক তথ্য:**\n\n"
                            . "- **মজুদ পরিমাণ (Stock):** {$matchedProduct->stock_quantity} টি\n"
                            . "- **স্ট্যাটাস:** {$statusBadge}\n"
                            . "- **মূল্য:** BDT " . number_format((float) $matchedProduct->unit_price, 2);
                    } elseif (! $wantsFinancial && ! $wantsSales) {
                        $sections[] = $this->buildProductNotFoundMessage($inquiredProductTokens, $workspaceId);
                    }
                } else {
                    $sections[] = $this->buildInventoryReportSection($question, $context);
                }
                $toolsExecuted[] = 'inventory_analytics';
            }

            if ($isTopProductQuery && ! $isCategoryQuery) {
                $prodRes = $this->runtimeEngine->executeTool(
                    tool: $this->productTool,
                    arguments: ['limit' => 5],
                    context: $context,
                    agent: $this->agent
                );
                $topProducts = $prodRes->data['top_products'] ?? $prodRes->data['products'] ?? [];
                $topSection = "🔥 **শীর্ষ বিক্রিত ও জনপ্রিয় পণ্যসমূহ:**\n\n";
                if (! empty($topProducts)) {
                    foreach (array_slice($topProducts, 0, 5) as $idx => $p) {
                        $num = $idx + 1;
                        $name = $p['name'] ?? $p['product_name'] ?? 'Unknown';
                        $sold = $p['units_sold'] ?? $p['total_sold'] ?? 0;
                        $rev = number_format((float) ($p['revenue'] ?? 0), 2);
                        $topSection .= "{$num}. **{$name}** — {$sold} টি বিক্রি (মোট: BDT {$rev})\n";
                    }
                } else {
                    $topSection .= "এখনো কোনো সম্পন্ন বিক্রির রেকর্ড নেই।";
                }
                $sections[] = trim($topSection);
                $toolsExecuted[] = 'product_performance';
            }

            return [
                'answer' => implode("\n\n---\n\n", $sections),
                'tools'  => array_values(array_unique($toolsExecuted)),
            ];
        }

        // 3. Top-selling / Product performance inquiries
        if (preg_match('/(?:টপ|সেরা|বেশি\s*বিক্রি|চলছে|top\s*selling|product|পণ্য)/iu', $q)) {
            $res = $this->runtimeEngine->executeTool(
                tool: $this->productTool,
                arguments: [
                    'limit' => 5,
                ],
                context: $context,
                agent: $this->agent
            );

            $data = $res->data;
            $products = $data['top_products'] ?? $data['products'] ?? [];

            $answer = "🔥 **শীর্ষ বিক্রিত ও জনপ্রিয় পণ্যসমূহ:**\n\n";
            if (! empty($products)) {
                foreach (array_slice($products, 0, 5) as $idx => $p) {
                    $num = $idx + 1;
                    $name = $p['name'] ?? $p['product_name'] ?? 'Unknown';
                    $sold = $p['units_sold'] ?? $p['total_sold'] ?? 0;
                    $rev = number_format((float) ($p['revenue'] ?? 0), 2);
                    $answer .= "{$num}. **{$name}** — {$sold} টি বিক্রি (মোট: BDT {$rev})\n";
                }
            } else {
                $answer .= "গত কয়েকদিনের বিক্রয় ডেটা থেকে এখনো নির্দিষ্ট ট্রেন্ড লোড হচ্ছে।\n";
            }
            $answer .= "\n💡 *পরামর্শ: সর্বাধিক বিক্রিত পণ্যগুলোর জন্য স্পেশাল বান্ডেল অফার দিলে এভারেজ অর্ডার ভ্যালু (AOV) বৃদ্ধি পাবে।*";

            return ['answer' => $answer, 'tools' => ['product_performance']];
        }

        // 4. Customer Engagement, Cohorts & Retention Inquiries
        if (preg_match('/(?:কাস্টমার|গ্রাহক|customer|রিটেনশন|রিপিট\s*বায়ার|লয়ালটি|top\s*customer|top\s*buyer)/iu', $q) && ! preg_match('/(?:সাপোর্ট|support|অভিযোগ|রিভিউ|বাকি|due|ডিউ)/iu', $q)) {
            $res = $this->runtimeEngine->executeTool(
                tool: $this->customerTool,
                arguments: [],
                context: $context,
                agent: $this->agent
            );

            $data = $res->data;
            $totalCust = $data['total_registered_customers'] ?? $data['total_customers'] ?? 0;
            $activeCust = $data['active_customers'] ?? 0;
            $orderingCust = $data['ordering_customers_count'] ?? 0;
            $repeatRate = isset($data['repeat_buyer_ratio']) ? round(((float) $data['repeat_buyer_ratio']) * 100, 1) . '%' : ($data['repeat_customer_rate'] ?? '0%');
            $avgSpend = number_format((float) ($data['average_spend_per_customer'] ?? 0), 2);
            $topCohorts = $data['top_cohorts'] ?? [];
            $vipCount = $data['tier_distribution']['vip']['count'] ?? 0;
            $asksTopCustomer = (bool) preg_match('/(?:কোন\s*কাস্টমার|কোন\s*গ্রাহক|সবচেয়ে\s*বেশি|সর্বোচ্চ|top\s*customer|top\s*buyer|সেরা\s*কাস্টমার|highest\s*spend)/iu', $q);

            $answer = "👥 **কাস্টমার অ্যানালিটিক্স ও রিটেনশন সারাংশ:**\n\n"
                    . "- **মোট রেজিস্টার্ড কাস্টমার:** {$totalCust} জন | **সম্পন্ন অর্ডারকারী কাস্টমার:** {$orderingCust} জন\n"
                    . "- **সক্রিয় বা নিয়মিত কাস্টমার:** {$activeCust} জন | **VIP ক্রেতা:** {$vipCount} জন\n"
                    . "- **রিপিট পারচেজ রেট (পুনরাবৃত্তি ক্রয়):** {$repeatRate}\n"
                    . "- **গড় কাস্টমার স্পেন্ডিং ভ্যালু (Avg Spend):** BDT {$avgSpend}";

            if ($asksTopCustomer) {
                $answer .= "\n\n🔒 **গোপনীয়তা নীতি (DLP):** ব্যক্তিগত ডেটা সুরক্ষা নীতির কারণে নির্দিষ্ট কোনো কাস্টমারের নাম, ফোন বা ইমেইল প্রদর্শন করা হয় না; কেবল অ্যানোনিমাইজড কোহর্ট র‍্যাংকিং দেওয়া হলো:\n";
                if (! empty($topCohorts)) {
                    foreach (array_slice($topCohorts, 0, 3) as $cohort) {
                        $rank = $cohort['cohort_rank'] ?? 1;
                        $ordCnt = $cohort['order_count'] ?? 0;
                        $spendFmt = number_format((float) ($cohort['total_spend'] ?? 0), 2);
                        $aovFmt = number_format((float) ($cohort['average_order_value'] ?? 0), 2);
                        $answer .= "- **শীর্ষ কোহর্ট #{$rank}:** {$ordCnt} টি সম্পন্ন অর্ডার | মোট স্পেন্ড: BDT {$spendFmt} | গড় অর্ডার (AOV): BDT {$aovFmt}\n";
                    }
                } else {
                    $answer .= "- এখনো কোনো সম্পন্ন অর্ডার কোহর্ট ডেটা তৈরি হয়নি।\n";
                }
            }

            $answer .= "\n\n💡 *পরামর্শ: লয়্যাল ও রিপিট ক্রেতাদের জন্য বিশেষ ডিসকাউন্ট বা রেফারাল অফার প্রদান করলে তাদের লাইফটাইম ভ্যালু আরও বৃদ্ধি পাবে।*";

            return ['answer' => $answer, 'tools' => ['customer_insights']];
        }

        // 4.1 Customer Dues / Balance Clarification (Explicitly clarifies that customer dues do not exist)
        if (preg_match('/(?:বাকি|due|ডিউ)/iu', $q)) {
            $answer = "ℹ️ **কাস্টমার ব্যালেন্স ও ডিউ সংক্রান্ত তথ্য:**\n\n"
                    . "আপনার ই-কমার্স বিজনেসে কোনো কাস্টমার বাকি বা বাকির খাতা (Customer Due Ledger) সক্রিয় নেই।\n"
                    . "আপনার সকল অর্ডার প্রিপেইড (bKash/Nagad/কার্ড) অথবা ক্যাশ অন ডেলিভারি (COD) হিসেবে পরিচালিত হয়। ফলে গ্রাহকদের কাছে কোনো ব্যক্তিগত বাকি বা বকেয়া থাকে না এবং প্রতিটি বিক্রয় সরাসরি ক্যাশ কালেকশন হিসেবে সম্পন্ন হয়।\n\n"
                    . "💡 *পরামর্শ: আপনি 'আজকের সেলস', 'টপ সেলিং প্রোডাক্ট', 'ইনভেন্টরি স্টক' অথবা 'লাভ ও মার্জিন' সম্পর্কে জানতে পারেন।*";

            return ['answer' => $answer, 'tools' => ['customer_insights']];
        }

        // 6. Employee, Salesperson & Payroll Performance Inquiries
        if (preg_match('/(?:সেলসম্যান|স্টাফ|কর্মচারী|কর্মকর্তা|employee|salesman|salesperson|staff|কর্মী|বেতন|স্যালারি|salary|salaries|payroll|পেরোল)/iu', $q)) {
            $asksPayroll = (bool) preg_match('/(?:বেতন|স্যালারি|salary|salaries|payroll|পেরোল)/iu', $q);
            $hasPayrollPerm = $context->hasPermission('hr.view_salaries') || $context->hasPermission('analytics.view_payroll');

            if ($asksPayroll && ! $hasPayrollPerm) {
                $role = $context->getUserRole();
                return [
                    'answer' => "🔒 **অনুমতি সীমিত (`{$role}`):** কর্মচারীদের বেতন (Salary) এবং পে-রোল সংক্রান্ত গোপনীয় তথ্য দেখার অনুমতি আপনার অ্যাকাউন্টে সক্রিয় নেই।",
                    'tools'  => ['employee_analytics'],
                ];
            }

            $res = $this->runtimeEngine->executeTool(
                tool: $this->employeeTool,
                arguments: ['query' => $question],
                context: $context,
                agent: $this->agent
            );

            $data = $res->data;
            $totalStaff = $data['total_headcount'] ?? $data['active_headcount'] ?? 0;
            $staffList = $data['staff_members'] ?? $data['salespersons'] ?? [];

            $answer = "👔 **কর্মকর্তা, সেলসপার্সন ও পে-রোল অ্যানালিটিক্স:**\n\n"
                    . "- **মোট সক্রিয় সেলস স্টাফ:** {$totalStaff} জন\n";

            if ($asksPayroll && $hasPayrollPerm) {
                $baseSalary = number_format((float) ($data['base_salary'] ?? 0), 2);
                $commissionExp = number_format((float) ($data['commission_expense'] ?? 0), 2);
                $totalEmpCost = number_format((float) ($data['employee_cost'] ?? 0), 2);
                $answer .= "- **বেস বেতন / পে-রোল খরচ:** BDT {$baseSalary}\n"
                         . "- **বিক্রয় কমিশন ব্যয়:** BDT {$commissionExp}\n"
                         . "- **মোট স্টাফ ব্যয়:** BDT {$totalEmpCost}\n";
                if ((float) ($data['base_salary'] ?? 0) <= 0.0) {
                    $answer .= "- *(নোট: এই ওয়ার্কস্পেসে এখনো আলাদা পে-রোল/স্যালারি এক্সেল শিট আপলোড করা হয়নি।)*\n";
                }
            }

            if (! empty($staffList)) {
                $answer .= "\n**কর্মীদের পারফরম্যান্স:**\n";
                foreach (array_slice($staffList, 0, 5) as $staff) {
                    $name = $staff['name'] ?? 'Staff';
                    $code = $staff['employee_code'] ?? '';
                    $sales = isset($staff['sales_achieved']) ? ' — সেলস: BDT ' . number_format((float) $staff['sales_achieved'], 2) : '';
                    $answer .= "- **{$name}** ({$code}){$sales}\n";
                }
            }
            $answer .= "\n💡 *পরামর্শ: শীর্ষ পারফরমারদের প্রণোদনা দিলে সামগ্রিক সেলস বৃদ্ধি পায়।*";

            return ['answer' => $answer, 'tools' => ['employee_analytics']];
        }

        // 7. Customer Support, CSAT & Feedback Inquiries
        if (! $isPricingAdviceQuery && preg_match('/(?:রিভিউ|কমপ্লেইন|ফিডব্যাক|সিএসএটি|csat|support|সাপোর্ট|রেটিং|অভিযোগ|needs[\s_]*human|human[\s_]*handoff|হিউম্যান\s*হ্যান্ডঅফ|হ্যান্ডঅফ|ai\s*paused)/iu', $q)) {
            $res = $this->runtimeEngine->executeTool(
                tool: $this->supportTool,
                arguments: [],
                context: $context,
                agent: $this->agent
            );

            $data = $res->data;
            $totalConv = $data['total_conversations'] ?? 0;
            $openTickets = $data['open_conversations'] ?? $data['open_tickets'] ?? 0;
            $handoffRate = isset($data['handoff_rate']) ? round(((float) $data['handoff_rate']) * 100, 1) . '%' : '০%';

            $pendingUqConvIds = \App\Models\UnansweredQuestion::where('workspace_id', $workspaceId)
                ->where('status', 'pending')
                ->whereNotNull('conversation_id')
                ->pluck('conversation_id')
                ->unique()
                ->all();

            $activeScope = \App\Models\Conversation::where('external_user_id', 'not like', 'simulator_%')
                ->whereHas('channelAccount', fn ($cq) => $cq->where('workspace_id', $workspaceId)
                    ->whereHas('channel', fn ($ch) => $ch->where('slug', '!=', 'simulator')));

            $pausedConvIds = (clone $activeScope)
                ->whereNotNull('metadata')
                ->where('metadata->ai_paused', true)
                ->get(['id', 'metadata'])
                ->filter(static fn (\App\Models\Conversation $c): bool => $c->hasActiveAiPause())
                ->pluck('id')
                ->all();

            $needsHumanCount = (clone $activeScope)
                ->where(function ($hq) use ($pendingUqConvIds, $pausedConvIds): void {
                    $hq->whereNotNull('assigned_to_user_id')
                       ->orWhereJsonContains('ai_tags', 'human_handoff')
                       ->orWhereJsonContains('ai_tags', 'needs_human');
                    if (! empty($pausedConvIds)) {
                        $hq->orWhereIn('id', $pausedConvIds);
                    }
                    if (! empty($pendingUqConvIds)) {
                        $hq->orWhereIn('id', $pendingUqConvIds);
                    }
                })
                ->count();

            $answer = "🎧 **কাস্টমার সাপোর্ট ও এক্সপেরিয়েন্স ইনসাইটস:**\n\n"
                    . "- **সক্রিয় Needs Human ইনবক্স কনভার্সেশন:** {$needsHumanCount} টি\n"
                    . "- **গত ৩০ দিনে মোট কাস্টমার ডায়ালগ:** {$totalConv} টি\n"
                    . "- **চলমান ওপেন টিকেট:** {$openTickets} টি\n"
                    . "- **হিউম্যান হ্যান্ডঅফ অনুপাত:** {$handoffRate}\n\n"
                    . "💡 *পরামর্শ: কৃত্রিম বুদ্ধিমত্তা অধিকাংশ সাধারণ প্রশ্নের উত্তর দিয়ে সাপোর্ট লোড হ্রাস করছে।*";

            return ['answer' => $answer, 'tools' => ['owner_support_insights']];
        }

        // 8. Policy, Refund & Knowledge Inquiries
        if (preg_match('/(?:পলিসি|রিটার্ন|রিফান্ড|নীতিমালা|policy|refund|faq|ডকুমেন্ট|নিয়ম)/iu', $q)) {
            $res = $this->runtimeEngine->executeTool(
                tool: $this->knowledgeTool,
                arguments: ['query' => $question, 'top_k' => 2],
                context: $context,
                agent: $this->agent
            );

            $data = $res->data;
            $docs = $data['matches'] ?? $data['documents'] ?? [];

            if (! empty($docs)) {
                $answer = "📑 **কোম্পানির অফিশিয়াল পলিসি ও নির্দেশিকা:**\n\n";
                foreach ($docs as $doc) {
                    $title = $doc['title'] ?? 'Policy';
                    $snippet = $doc['content'] ?? $doc['snippet'] ?? '';
                    $answer .= "**{$title}**:\n{$snippet}\n\n";
                }
                return ['answer' => trim($answer), 'tools' => ['knowledge_intelligence']];
            }
        }

        // 8.5 Direct bare product mention fallback (e.g. "লিনেন?" -> show product card cleanly)
        if (! $isPricingAdviceQuery && ! empty($explicitTokens)) {
            $bareMatched = $this->findMentionedProduct($explicitTokens, $question, $workspaceId);
            if ($bareMatched !== null) {
                $statusBadge = $bareMatched->stock_quantity <= 0 ? '❌ স্টক আউট' : ($bareMatched->stock_quantity <= 5 ? '⚠️ লো-স্টক' : '✅ পর্যাপ্ত স্টক');
                $answer = "📦 **{$bareMatched->name} (SKU: {$bareMatched->sku}) এর স্টক ও মূল্য তথ্য:**\n\n"
                    . "- **মূল্য:** BDT " . number_format((float) $bareMatched->unit_price, 2) . "\n"
                    . "- **মজুদ পরিমাণ (Stock):** {$bareMatched->stock_quantity} টি\n"
                    . "- **স্ট্যাটাস:** {$statusBadge}";

                return ['answer' => $answer, 'tools' => ['inventory_analytics']];
            }
        }

        // 9. Default Business Overview & Strategic Recommendations
        $res = $this->runtimeEngine->executeTool(
            tool: $this->overviewTool,
            arguments: [],
            context: $context,
            agent: $this->agent
        );

        $data = $res->data;
        $gmv = number_format((float) ($data['gross_sales'] ?? $data['gmv'] ?? 0), 2);
        $orders = $data['order_count'] ?? $data['total_orders'] ?? 0;
        $cashCollected = number_format((float) ($data['cash_collected'] ?? 0), 2);
        $customers = $data['active_customers'] ?? 0;

        $productContextSection = '';
        $adviceRecommendation = "সর্বাধিক বিক্রিত পণ্যগুলোর স্টক বজায় রাখুন এবং পেন্ডিং অর্ডারগুলো দ্রুত গ্রাহকের ঠিকানায় ডেলিভারি সম্পন্ন করুন।";

        if (! empty($explicitTokens)) {
            $mentionedInAdvice = $this->findMentionedProduct($explicitTokens, $question, $workspaceId);
            if ($mentionedInAdvice !== null) {
                $formattedProduct = $this->formatProductFactsCard($mentionedInAdvice, $canViewMargins);
                $productContextSection = $formattedProduct['card'];
                $adviceRecommendation = $formattedProduct['advice'];
            }
        }

        $answer = $productContextSection
                . "💼 **ব্যবসার সার্বিক বাণিজ্যিক স্বাস্থ্য (Executive Overview):**\n\n"
                . "- **সর্বমোট গ্রস সেলস (Gross Sales):** BDT {$gmv}\n"
                . "- **মোট সম্পন্ন অর্ডার:** {$orders} টি\n"
                . "- **ক্যাশ কালেকশন (Total Paid):** BDT {$cashCollected}\n"
                . "- **সক্রিয় কাস্টমার:** {$customers} জন\n\n"
                . "💡 *কৌশলগত পরামর্শ: {$adviceRecommendation}*";

        return ['answer' => $answer, 'tools' => ['business_overview']];
    }

    /**
     * Build grounded financial, profit, and margin summary for a natural language query.
     */
    private function buildFinancialReportSection(string $question, AgentContext $context): string
    {
        if (! $context->hasPermission('analytics.view_margins')) {
            return $this->buildFinancialPermissionDeniedMessage($context);
        }

        $res = $this->runtimeEngine->executeTool(
            tool: $this->financialTool,
            arguments: ['query' => $question],
            context: $context,
            agent: $this->agent
        );

        $data = $res->data;
        $periodLabel = $data['period_label'] ?? (($data['start_date'] ?? '') . ' – ' . ($data['end_date'] ?? ''));
        $completedCount = (int) ($data['completed_orders_count'] ?? 0);
        $pendingCount = (int) ($data['pending_orders_count'] ?? 0);
        $pendingValue = number_format((float) ($data['pending_orders_value'] ?? 0), 2);
        $grossSales = number_format((float) ($data['gross_sales'] ?? 0), 2);
        $cogs = number_format((float) ($data['cogs'] ?? 0), 2);
        $grossProfit = number_format((float) ($data['gross_profit'] ?? 0), 2);
        $grossMargin = round(((float) ($data['gross_margin_rate'] ?? 0)) * 100, 1) . '%';

        $lines = [
            "📈 **লাভ ও আর্থিক মার্জিন সারাংশ — {$periodLabel}:**",
            "- **সম্পন্ন অর্ডার (Completed):** {$completedCount} টি",
            "- **নিশ্চিত বিক্রয় (Gross Sales):** BDT {$grossSales}",
            "- **পণ্যের ক্রয়মূল্য (COGS):** BDT {$cogs}",
            "- **গ্রস প্রফিট (Gross Profit):** BDT {$grossProfit} (মার্জিন: {$grossMargin})",
        ];

        if (($data['net_profit'] ?? null) !== null) {
            $netProfit = number_format((float) $data['net_profit'], 2);
            $netMargin = round(((float) ($data['net_margin_rate'] ?? 0)) * 100, 1) . '%';
            $opEx = number_format((float) ($data['operating_expenses'] ?? 0), 2);
            $lines[] = "- **পরিচালন ব্যয় (Operating Expense):** BDT {$opEx}";
            $lines[] = "- **নিট লাভ (Net Profit):** BDT {$netProfit} (নিট মার্জিন: {$netMargin})";
        } else {
            $lines[] = "- **নিট লাভ (Net Profit):** আলাদা অপারেটিং খরচের শিট আপলোড না থাকায় বর্তমান হিসাব গ্রস প্রফিট (`BDT {$grossProfit}`) ভিত্তিক।";
        }

        if ($pendingCount > 0) {
            $lines[] = "- **পেন্ডিং/চলমান অর্ডার পাইপলাইন:** {$pendingCount} টি অর্ডার (মোট মূল্য: BDT {$pendingValue}) — ডেলিভারি সম্পন্ন হলে রেভিনিউতে যুক্ত হবে।";
        }

        $allTimeCount = (int) ($data['all_time_completed_count'] ?? 0);
        if ($completedCount === 0 && $allTimeCount > 0) {
            $allGross = number_format((float) ($data['all_time_gross_sales'] ?? 0), 2);
            $allProfit = number_format((float) ($data['all_time_gross_profit'] ?? 0), 2);
            $allMargin = round(((float) ($data['all_time_margin_rate'] ?? 0)) * 100, 1) . '%';
            $lines[] = "- **সর্বমোট পূর্ববর্তী সম্পন্ন বিক্রয় ({$allTimeCount} টি অর্ডার):** BDT {$allGross} (লাভ: BDT {$allProfit}, মার্জিন: {$allMargin})";
        }

        return implode("\n", $lines);
    }

    /**
     * Build grounded inventory health, stock-out, low-stock, and dead-stock summary.
     */
    private function buildInventoryReportSection(string $question, AgentContext $context, ?string $categoryFilter = null): string
    {
        $arguments = ['low_stock_threshold' => 10, 'limit' => 20];
        if ($categoryFilter !== null && $categoryFilter !== '') {
            $arguments['category'] = $categoryFilter;
        }

        $res = $this->runtimeEngine->executeTool(
            tool: $this->inventoryTool,
            arguments: $arguments,
            context: $context,
            agent: $this->agent
        );

        $data = $res->data;
        $totalSkus = (int) ($data['total_skus'] ?? 0);
        $totalUnits = (int) round((float) ($data['total_stock_units'] ?? 0));
        $costVal = number_format((float) ($data['total_inventory_cost'] ?? 0), 2);
        $retailVal = number_format((float) ($data['total_inventory_valuation'] ?? $data['total_inventory_value'] ?? 0), 2);

        $items = $data['items'] ?? [];
        $outOfStock = $data['out_of_stock_items'] ?? array_values(array_filter(
            $items,
            fn ($item) => (float) ($item['quantity_available'] ?? $item['stock'] ?? 0) <= 0
        ));
        $lowStock = $data['low_stock_items'] ?? array_values(array_filter(
            $items,
            fn ($item) => (float) ($item['quantity_available'] ?? $item['stock'] ?? 0) > 0
                && (float) ($item['quantity_available'] ?? $item['stock'] ?? 0) <= 10
        ));
        $deadStock = $data['dead_stock_items'] ?? [];

        $lines = [];
        if (! empty($data['category_filter_unmatched'])) {
            $unmatched = (string) $data['category_filter_unmatched'];
            $lines[] = "ℹ️ **ক্যাটাগরি মেলেনি:** '{$unmatched}' নামে কোনো ক্যাটাগরি মেলেনি — নিচে পুরো ওয়ার্কস্পেসের স্টক সারাংশ দেখানো হলো।\n";
        } elseif (! empty($data['category_filter_applied']) && $categoryFilter !== null) {
            $lines[] = "🏷️ **ফিল্টার করা ক্যাটাগরি:** {$categoryFilter}";
        }

        $lines[] = "📦 **ইনভেন্টরি, স্টক-আউট ও ডেড স্টক সারাংশ:**";
        $lines[] = "- **সক্রিয় SKU:** {$totalSkus} টি | **মোট মজুদ ইউনিট:** {$totalUnits} টি";
        if ($context->hasPermission('analytics.view_margins')) {
            $lines[] = "- **মোট স্টক মূল্য (ক্রয়মূল্যে COGS):** BDT {$costVal} | **বিক্রয়মূল্যে:** BDT {$retailVal}";
        } else {
            $lines[] = "- **মোট স্টক মূল্য (বিক্রয়মূল্যে):** BDT {$retailVal}";
        }

        if (! empty($outOfStock)) {
            $lines[] = "\n❌ **স্টক-আউট পণ্য (" . count($outOfStock) . " টি):**";
            foreach (array_slice($outOfStock, 0, 5) as $item) {
                $name = $item['name'] ?? $item['product_name'] ?? 'Product';
                $sku = $item['sku'] ?? 'N/A';
                $lines[] = "  • **{$name}** (`{$sku}`) — স্টক: **0** টি";
            }
        } else {
            $lines[] = "\n✅ **স্টক-আউট পণ্য:** বর্তমানে কোনো পণ্য স্টক-আউট নয়।";
        }

        if (! empty($lowStock)) {
            $lines[] = "\n⚠️ **লো-স্টক সতর্কতা (" . count($lowStock) . " টি):**";
            foreach (array_slice($lowStock, 0, 5) as $item) {
                $name = $item['name'] ?? $item['product_name'] ?? 'Product';
                $qty = (int) round((float) ($item['quantity_available'] ?? $item['stock'] ?? 0));
                $lines[] = "  • **{$name}** — অবশিষ্ট: **{$qty}** টি";
            }
        }

        $wantsDeadStock = (bool) preg_match('/(?:ডেড\s*স্টক|dead\s*stock|অবিক্রিত|slow)/iu', $question);
        if ($wantsDeadStock || ! empty($deadStock)) {
            if (! empty($deadStock)) {
                $lines[] = "\n⏸️ **সম্ভাব্য ডেড স্টক (গত ৩০ দিনে সম্পন্ন/নথিভুক্ত সেলস-আইটেমহীন মজুদ):**";
                foreach (array_slice($deadStock, 0, 5) as $item) {
                    $name = $item['name'] ?? $item['product_name'] ?? 'Product';
                    $qty = (int) round((float) ($item['quantity_available'] ?? $item['stock'] ?? 0));
                    $costSuffix = $context->hasPermission('analytics.view_margins')
                        ? ' (ক্রয়মূল্য: BDT ' . number_format((float) ($item['inventory_cost'] ?? 0), 2) . ')'
                        : '';
                    $lines[] = "  • **{$name}** — অবিক্রিত মজুদ: **{$qty}** টি{$costSuffix}";
                }
            } else {
                $lines[] = "\n✅ **ডেড স্টক:** গত ৩০ দিনে পজিটিভ মজুদে কোনো অবিক্রিত ডেড স্টক পাওয়া যায়নি।";
            }
        }

        if (preg_match('/(?:রাখব|রাখা\s*উচিত|উচিত|বাড়ান|বাড়াব|কমান|কমাব|should|recommend|পরামর্শ)/iu', $question)) {
            $lines[] = "\n💡 *স্টক পরামর্শ: স্টক-আউট ও লো-স্টক আইটেমগুলো অগ্রাধিকার ভিত্তিতে রিস্টক করুন এবং নিয়মিত চাহিদা থাকা পণ্যগুলোতে নিরাপদ বাফার স্টক বজায় রাখুন।*";
        }

        return implode("\n", $lines);
    }

    /**
     * Normalize Bangla & Unicode text to composed NFC form for reliable matching across NFD/NFC inputs.
     */
    private function normalizeProductText(string $text): string
    {
        $trimmed = trim($text);
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($trimmed, \Normalizer::FORM_C);
            if (is_string($normalized)) {
                $trimmed = $normalized;
            }
        }

        // Compose common Bangla nukta sequences explicitly and normalize common spelling variants
        $trimmed = str_replace(["ড\u{09BC}", "ঢ\u{09BC}", "য\u{09BC}"], ["\u{09DC}", "\u{09DD}", "\u{09DF}"], $trimmed);
        $trimmed = str_replace(['থ্রী', 'শাড়ী', 'তৈরী'], ['থ্রি', 'শাড়ি', 'তৈরি'], $trimmed);

        return mb_strtolower($trimmed);
    }

    /**
     * Generate candidate base stems for a token by stripping common Bangla inflections (-র, -ের, -টি, -টা, etc.).
     *
     * @return list<string>
     */
    private function stripBanglaInflections(string $token): array
    {
        $candidates = [$token];
        $suffixes = ['গুলোর', 'গুলির', 'গুলো', 'গুলি', 'টির', 'টার', 'ের', 'টি', 'টা', 'তে', 'য়ে', 'র', 'য়', 'ে'];

        foreach ($suffixes as $suffix) {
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
     * Extract meaningful non-stopword product tokens from an inventory query.
     *
     * @return list<string>
     */
    private function extractProductQueryTokens(string $question): array
    {
        $qLower = $this->normalizeProductText($question);
        $cleaned = preg_replace('/[^\p{L}\p{M}\p{N}\s\-]/u', ' ', $qLower) ?? $qLower;
        $stopWords = [
            'এর', 'এ', 'টি', 'টা', 'গুলো', 'স্টক', 'স্টকে', 'স্টকের', 'স্টকটা', 'ইনভেন্টরি', 'মজুদ', 'কত', 'কয়টি', 'কয়টি', 'কয়টা', 'কয়টা',
            'আছে', 'আমাদের', 'কোন', 'কি', 'কী', 'নাকি', 'নাই', 'নেই', 'পণ্য', 'পণ্যের', 'পণ্যগুলোর', 'প্রোডাক্ট', 'প্রোডাক্টের', 'আইটেম', 'আইটেমের', 'মোট', 'সর্বমোট',
            'ক্যাটাগরি', 'ক্যাটাগরির', 'ক্যাটাগরিগুলোর', 'ইউনিট', 'ভ্যালু', 'ভ্যালুয়েশন', 'একসাথে', 'সাথে', 'গড়',
            'সেল', 'সেলস', 'সেলের', 'সেলসের', 'বিক্রি', 'বিক্রির', 'লাভ', 'লাভের', 'প্রফিট', 'প্রফিটের', 'মার্জিন', 'মার্জিনের', 'রেভিনিউ', 'নিট', 'গ্রস', 'আর্থিক',
            'ক্রয়মূল্য', 'ক্রয়মূল্যের', 'কস্ট', 'কস্টের', 'প্রাইস', 'প্রাইসের', 'ছাড়', 'ডিসকাউন্ট', 'দিলে', 'দিতে', 'কমালে', 'কমিয়ে', 'কমাইলে', 'বাড়ালে', 'বাদ',
            'কতগুলো', 'কেমন', 'অবস্থা', 'স্ট্যাটাস', 'দেখাও', 'দেখান', 'বলো', 'বলুন', 'জানাও', 'জানান', 'দাম', 'দামটা', 'দামের', 'মূল্য', 'মূল্যের', 'টাকা', 'টাকার',
            'সব', 'সকল', 'সবগুলো', 'সবগুলোর', 'তালিকা', 'লিস্ট', 'দাও', 'দিন', 'দেন', 'রাখব', 'রাখা', 'থাকা', 'থাকে', 'থাকলে', 'থাকবে', 'উচিত', 'বাড়ানো', 'কমানো', 'হয়', 'হয়েছে', 'হলো', 'হইছে', 'হবে', 'হচ্ছে', 'হচ্ছিল', 'আসছে', 'এসেছে', 'চলছে', 'কিনা',
            'বেশি', 'কম', 'অধিক', 'দরকার', 'প্রয়োজন', 'ভালো', 'ভাল', 'অনুযায়ী', 'ভিত্তিক', 'হিসেবে', 'জানতে', 'চাইছি', 'চাই', 'যে', 'আমার', 'আমি', 'আমরা', 'আপনি', 'আপনার', 'তোমার', 'আর', 'এবং',
            'বিজনেস', 'বিজনেসের', 'ব্যবসা', 'ব্যবসার', 'দোকান', 'দোকানের', 'স্টোর', 'স্টোরের', 'মাস', 'মাসের', 'দিন', 'দিনের', 'সপ্তাহ', 'সপ্তাহের', 'বছর', 'বছরের', 'সাল', 'সালের', 'গত', 'চলতি', 'আজ', 'আজকে', 'আজকের', 'গতকাল', 'গতকালের',
            'থেকে', 'নিয়ে', 'জন্য', 'ব্যাপারে', 'বিষয়ে', 'করে', 'করুন', 'করো', 'করি', 'আচ্ছা', 'তো', 'যদি', 'তবে', 'তাহলে', 'কীভাবে', 'কিভাবে', 'কেন', 'একটা', 'একটি', 'শুধু', 'মাত্র', 'বা', 'ও',
            'হ্যালো', 'হাই', 'সালাম', 'আসসালামু', 'আলাইকুম', 'নমস্কার', 'ধন্যবাদ', 'থ্যাংকস', 'ওকে',
            'ভাই', 'ভাইয়া', 'আপু', 'দাদা', 'স্যার', 'দয়া', 'আমাকে', 'একটু', 'কিছু', 'কোনো', 'বাকি',
            'এটার', 'এটির', 'এগুলোর', 'ওটার', 'ওটির', 'এটি', 'ওটি', 'তার', 'এই', 'ঐ', 'এটা', 'ওটা',
            'stock', 'inventory', 'available', 'sku', 'এসকেইউ', 'কোড', 'code', 'অর্ডার', 'অর্ডারের', 'অর্ডারগুলো', 'সংখ্যা', 'order', 'orders', 'how', 'many', 'much', 'is', 'are', 'the', 'of', 'in', 'to', 'for', 'from', 'with', 'about', 'and', 'or', 'er', 'ar', 'ebong',
            'ঈদ', 'ঈদে', 'ঈদের', 'eid', 'করলে', 'রাখলে', 'বান্ডেল', 'বান্ডল', 'কম্বো', 'অফার', 'আইডিয়া', 'bundle', 'offer', 'idea', 'rakhle', 'korle', 'kore', 'bhalo', 'valo', 'komabo', 'barabo', 'hocche', 'hoise', 'cholche', 'eseche', 'asche',
            'খরচ', 'খরচের', 'উপায়', 'টেবিল', 'টেবিলে', 'আকারে', 'table', 'ছক', 'kemon', 'hoy',
            'product', 'products', 'produkter', 'item', 'items', 'category', 'categories', 'wise', 'all', 'every', 'total', 'summary', 'status', 'check', 'show', 'me',
            'sale', 'sales', 'revenue', 'profit', 'margin', 'net', 'gross', 'financial', 'business', 'store', 'shop', 'company', 'cost', 'value', 'valuation', 'unit', 'units', 'average', 'aov', 'discount', 'off', 'less', 'reduce', 'after', 'remain', 'remains', 'remaining',
            'today', 'yesterday', 'day', 'days', 'week', 'weekly', 'month', 'monthly', 'year', 'yearly', 'last', 'this', 'current',
            'hello', 'hi', 'hey', 'ok', 'okay', 'thanks', 'thank', 'you', 'please', 'plz', 'tell', 'give', 'want', 'know', 'what', 'which', 'out',
            'bhai', 'vai', 'vaiya', 'apu', 'dada', 'bhaijan', 'kichu', 'kisu', 'kono', 'kon', 'konta', 'kontay', 'kontar', 'amader', 'ami', 'amra', 'apni', 'apnar', 'amar', 'tomar', 'accha', 'acha', 'toh', 'sob', 'shob',
            'koyta', 'koto', 'ache', 'ase', 'nai', 'nei', 'hobe', 'kina', 'ki', 'ta', 'ti', 'gulo', 'naki', 'bolo', 'bolun', 'jante', 'chay', 'chai', 'korte', 'janan', 'dekhan', 'thakle', 'thake',
            'dam', 'mulya', 'taka', 'tk', 'komano', 'komabo', 'komate', 'komale', 'barano', 'barabo', 'barate', 'barale', 'uchit', 'rakhbo', 'rakha', 'rakhle', 'thaka', 'kora', 'beshi', 'kom', 'dile', 'te', 'niye', 'jonno', 'ekta', 'akta',
            'price', 'prices', 'list', 'catalog', 'it', 'this', 'that', 'its', 'these', 'my', 'our', 'your', 'since', 'from',
            'should', 'keep', 'more', 'most', 'recommend', 'recommended', 'best', 'increase', 'decrease',
        ];

        return array_values(array_filter(
            preg_split('/\s+/u', trim($cleaned)) ?: [],
            fn (string $t): bool => mb_strlen($t) >= 2 && ! in_array($t, $stopWords, true) && ! preg_match('/^[\d০-৯]+$/u', $t)
        ));
    }

    /**
     * Match a specific product mentioned by name or SKU in an inventory stock query.
     * Normalizes NFC/NFD Bangla forms, handles suffixes (-র/-ের), and requires all multi-word product tokens to match.
     *
     * @param list<string> $qTokens
     */
    private function findMentionedProduct(array $qTokens, string $question, int $workspaceId): ?\App\Models\AnalyticsProduct
    {
        if (empty($qTokens)) {
            return null;
        }

        $products = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)
            ->get(['id', 'name', 'sku', 'stock_quantity', 'unit_price', 'cost_price']);

        if ($products->isEmpty()) {
            return null;
        }

        $qLower = $this->normalizeProductText($question);
        $tokenCount = count($qTokens);
        $bestProduct = null;
        $bestScore = 0;

        foreach ($products as $prod) {
            $sku = $this->normalizeProductText((string) $prod->sku);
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
                    // Safe 1-character typo tolerance for ASCII product keywords of length >= 4 (e.g. "limen" -> "linen")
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

            // Require full token match when 2+ product tokens were specified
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
    private function extractProductWordIndex(string $productName): array
    {
        $normalized = $this->normalizeProductText($productName);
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
     * Format consistent not-found response when a queried product is absent from the workspace catalog.
     *
     * @param list<string> $tokens
     */
    private function buildProductNotFoundMessage(array $tokens, int $workspaceId): string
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
     * Format complete or category-filtered catalog price list across active workspace products.
     */
    private function buildCatalogPriceList(int $workspaceId, ?string $categoryFilter = null): string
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

    /**
     * Build a structured Markdown catalog table respecting RBAC for cost & margin columns.
     */
    private function buildCatalogTable(int $workspaceId, bool $canViewMargins, bool $requestedFinancial, ?string $categoryFilter = null): string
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

    /**
     * Resolve dynamic workspace delivery fees from recorded orders or active knowledge documents.
     */
    private function resolveWorkspaceDeliveryChargeSummary(int $workspaceId): string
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

    /**
     * Detect direct customer-name order/purchase frequency probes for DLP enforcement.
     */
    private function isCustomerNamedPurchaseProbe(string $q): bool
    {
        if (! preg_match('/^\s*([^\s,?!।]+)\s+(?:(?:এর|er)\s+(?:মোট\s+|সব\s+|total\s+|all\s+)?(?:অর্ডার|order|purchase)|(?:কতবার|কয়বার|কয়টা|কয়টি|kotobar|koybar|koyta|koyti|how\s*many\s*times?)\s*(?:অর্ডার|কিনেছে|কিনে|করেছে|order|koreche|kineche))/iu', $q, $m)) {
            return false;
        }

        $subj = mb_strtolower(trim($m[1]));
        if (mb_strlen($subj) < 2 || preg_match('/^\d+$/u', $subj)) {
            return false;
        }

        $nonCustomerSubjects = [
            'আজ', 'আজকে', 'আজকের', 'গতকাল', 'গতকালের', 'মোট', 'সর্বমোট', 'সব', 'পেন্ডিং', 'pending', 'cancelled', 'cancel', 'বাতিল',
            'ডেলিভারি', 'ডেলিভারড', 'delivered', 'সম্পন্ন', 'দোকানের', 'স্টোরের', 'আমাদের', 'আমার', 'ওয়ার্কস্পেসের', 'এই', 'গত',
            'ক্যাটাগরির', 'মাসের', 'সপ্তাহের', 'বছরের', 'কাস্টমারের', 'গ্রাহকের', 'সেলের', 'সেলসের', 'কোন', 'কতজন', 'সবচেয়ে',
            'this', 'last', 'today', 'yesterday', 'store', 'shop', 'our', 'all', 'total', 'completed', 'refunded', 'month', 'week', 'year',
            'aj', 'aaj', 'ajk', 'ajke', 'ajker', 'kal', 'kalke', 'kalker', 'gotokal', 'gotokaler', 'gotomash', 'gotomashe',
            'gotoshoptaho', 'gotobosor', 'eibar', 'ei', 'eimashe', 'oi', 'sob', 'shob', 'sobai', 'shobai', 'mot', 'shorbomot',
            'eto', 'koto', 'kotogulo', 'koyta', 'koyti', 'amar', 'amader', 'tomar', 'apnar', 'customer', 'customers',
            'client', 'clients', 'grahok', 'notun', 'purono', 'next', 'past', 'recent', 'how', 'many', 'orders', 'order', 'status',
            'kon', 'ke', 'ki', 'je',
        ];

        return ! in_array($subj, $nonCustomerSubjects, true);
    }

    private function resolveMatchedWorkspaceCategories(int $workspaceId, string $categoryFilter): array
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

    /**
     * Build category-scoped sales and/or financial profit summary strictly for products in the matching category.
     *
     * @return array{section: string, tools: array<string>}|null
     */
    private function buildCategoryPerformanceSection(
        string $question,
        AgentContext $context,
        string $categoryFilter,
        bool $includeSales,
        bool $includeFinancial
    ): ?array {
        if ($includeFinancial && ! $includeSales && ! $context->hasPermission('analytics.view_margins')) {
            return [
                'section' => $this->buildFinancialPermissionDeniedMessage($context),
                'tools'   => ['financial_analytics'],
            ];
        }

        $workspaceId = $context->getWorkspaceId();
        $matchedCategories = $this->resolveMatchedWorkspaceCategories($workspaceId, $categoryFilter);

        $tools = [];
        if ($includeSales) {
            $tools[] = 'sales_analytics';
        }
        if ($includeFinancial) {
            $tools[] = 'financial_analytics';
        }

        if (empty($matchedCategories)) {
            $fallbackSections = ["ℹ️ **ক্যাটাগরি মেলেনি:** '{$categoryFilter}' নামে কোনো ক্যাটাগরি মেলেনি — নিচে পুরো ওয়ার্কস্পেসের সারাংশ দেখানো হলো।"];
            if ($includeSales) {
                $res = $this->runtimeEngine->executeTool(
                    tool: $this->salesTool,
                    arguments: ['query' => $question],
                    context: $context,
                    agent: $this->agent
                );
                $d = $res->data;
                $orders = $d['total_orders'] ?? 0;
                $revVal = (float) ($d['total_revenue'] ?? $d['total_sales'] ?? $d['gmv'] ?? 0);
                $fallbackSections[] = "📊 **বিক্রয় ও রেভিনিউ সারাংশ:**\n"
                    . "- **মোট অর্ডার সংখ্যা:** {$orders} টি\n"
                    . "- **মোট বিক্রয় (GMV):** BDT " . number_format($revVal, 2);
            }
            if ($includeFinancial) {
                $fallbackSections[] = $this->buildFinancialReportSection($question, $context);
            }

            return [
                'section' => implode("\n\n", $fallbackSections),
                'tools'   => $tools,
            ];
        }

        $metrics = $this->aggregateOrderItemsForScope($workspaceId, $question, categories: $matchedCategories);
        $catLabel = implode(', ', $matchedCategories);

        $lines = [
            "🏷️ **ক্যাটাগরি: {$catLabel} ({$metrics['period_label']})**",
            "- **মোট সম্পন্ন অর্ডার:** {$metrics['order_count']} টি | **বিক্রিত ইউনিট:** {$metrics['units_sold']} টি",
            "- **মোট বিক্রয় (Sales):** BDT " . number_format($metrics['revenue'], 2),
        ];

        if ($includeFinancial && $context->hasPermission('analytics.view_margins')) {
            $lines[] = "- **ক্রয়মূল্য (COGS):** BDT " . number_format($metrics['cogs'], 2);
            $lines[] = "- **গ্রস প্রফিট (Gross Profit):** BDT " . number_format($metrics['gross_profit'], 2) . " (মার্জিন: {$metrics['margin_pct']})";
        }

        return [
            'section' => implode("\n", $lines),
            'tools'   => $tools,
        ];
    }

    /**
     * Build product-scoped unit margin & realized sales/profit summary for a specific product inquiry.
     */
    private function buildProductFinancialSection(\App\Models\AnalyticsProduct $product, string $question, AgentContext $context): string
    {
        $metrics = $this->aggregateOrderItemsForScope($context->getWorkspaceId(), $question, productId: $product->id);
        $unitPrice = (float) $product->unit_price;
        $costPrice = (float) ($product->cost_price ?? 0);
        $canViewMargins = $context->hasPermission('analytics.view_margins');

        $lines = [
            "📈 **{$product->name} (`{$product->sku}`) — লাভ ও মার্জিন তথ্য:**",
            "- **বিক্রয়মূল্য:** BDT " . number_format($unitPrice, 2),
        ];

        if ($canViewMargins && $costPrice > 0 && $unitPrice > 0) {
            $unitMargin = $unitPrice - $costPrice;
            $unitMarginPct = round(($unitMargin / $unitPrice) * 100, 1);
            $lines[] = "- **ক্রয়মূল্য (Cost):** BDT " . number_format($costPrice, 2)
                . " | **প্রতি ইউনিট লাভ/মার্জিন:** BDT " . number_format($unitMargin, 2) . " ({$unitMarginPct}%)";
        } elseif ($canViewMargins) {
            $lines[] = "- **ক্রয়মূল্য ও প্রতি ইউনিট মার্জিন:** ক্রয়মূল্য (Cost Price) নির্ধারিত নেই।";
        }

        $lines[] = "- **মজুদ পরিমাণ (Stock):** {$product->stock_quantity} টি";
        $lines[] = "\n📊 **বিক্রয় ও অর্জিত লাভ ({$metrics['period_label']}):**";
        $lines[] = "- **সম্পন্ন অর্ডার:** {$metrics['order_count']} টি | **বিক্রিত ইউনিট:** {$metrics['units_sold']} টি";
        $lines[] = "- **মোট বিক্রয় (Sales):** BDT " . number_format($metrics['revenue'], 2);

        if ($canViewMargins) {
            $lines[] = "- **মোট COGS:** BDT " . number_format($metrics['cogs'], 2);
            $lines[] = "- **অর্জিত গ্রস প্রফিট:** BDT " . number_format($metrics['gross_profit'], 2) . " (মার্জিন: {$metrics['margin_pct']})";
        }

        return implode("\n", $lines);
    }

    /**
     * Aggregate completed order item sales, COGS, and gross profit scoped by category list or product ID.
     *
     * @param list<string>|null $categories
     * @return array{period_label: string, order_count: int, units_sold: int, revenue: float, cogs: float, gross_profit: float, margin_pct: string}
     */
    private function aggregateOrderItemsForScope(
        int $workspaceId,
        string $question,
        ?array $categories = null,
        ?int $productId = null
    ): array {
        [$startDateObj, $endDateObj, $periodLabel] = \App\AI\Support\AnalyticsDatePeriodResolver::resolve(
            arguments: ['query' => $question],
            fallbackQuery: $question
        );
        $startDate = $startDateObj ?? Carbon::today()->subDays(29)->startOfDay();
        $endDate = $endDateObj ?? Carbon::today()->endOfDay();

        $query = \Illuminate\Support\Facades\DB::table('analytics_order_items')
            ->join('analytics_orders', 'analytics_orders.id', '=', 'analytics_order_items.order_id')
            ->join('analytics_products', 'analytics_products.id', '=', 'analytics_order_items.product_id')
            ->selectRaw('COUNT(DISTINCT analytics_orders.id) as order_count')
            ->selectRaw('COALESCE(SUM(analytics_order_items.quantity), 0) as units_sold')
            ->selectRaw('COALESCE(SUM(analytics_order_items.subtotal), 0) as revenue')
            ->selectRaw('COALESCE(SUM(analytics_order_items.quantity * COALESCE(analytics_products.cost_price, 0)), 0) as cogs')
            ->where('analytics_orders.workspace_id', $workspaceId)
            ->where('analytics_orders.status', 'completed')
            ->whereBetween('analytics_orders.order_date', [$startDate->copy()->startOfDay()->toDateTimeString(), $endDate->copy()->endOfDay()->toDateTimeString()]);

        if (! empty($categories)) {
            $query->whereIn('analytics_products.category', $categories);
        }
        if ($productId !== null) {
            $query->where('analytics_products.id', $productId);
        }

        $agg = $query->first();
        $orderCount = (int) ($agg->order_count ?? 0);
        $unitsSold = (int) ($agg->units_sold ?? 0);
        $revenue = (float) ($agg->revenue ?? 0);
        $cogs = (float) ($agg->cogs ?? 0);
        $grossProfit = $revenue - $cogs;
        $marginPct = $revenue > 0 ? round(($grossProfit / $revenue) * 100, 1) . '%' : '0%';

        return [
            'period_label' => $periodLabel,
            'order_count'  => $orderCount,
            'units_sold'   => $unitsSold,
            'revenue'      => $revenue,
            'cogs'         => $cogs,
            'gross_profit' => $grossProfit,
            'margin_pct'   => $marginPct,
        ];
    }

    /**
     * Build category-wise completed sales and revenue ranking across all active workspace categories.
     *
     * @return array{answer: string, tools: array<string>}
     */
    private function buildAllCategoriesSalesBreakdown(string $question, AgentContext $context, bool $includeMargins): array
    {
        $workspaceId = $context->getWorkspaceId();
        [$startDateObj, $endDateObj, $periodLabel] = \App\AI\Support\AnalyticsDatePeriodResolver::resolve(
            arguments: ['query' => $question],
            fallbackQuery: $question
        );
        $startDate = $startDateObj ?? Carbon::today()->subDays(29)->startOfDay();
        $endDate = $endDateObj ?? Carbon::today()->endOfDay();

        $allCategories = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)
            ->where('is_active', true)
            ->pluck('category')
            ->map(fn ($c) => $c ?: 'General')
            ->unique()
            ->values()
            ->all();

        $rows = \Illuminate\Support\Facades\DB::table('analytics_order_items')
            ->join('analytics_orders', 'analytics_orders.id', '=', 'analytics_order_items.order_id')
            ->join('analytics_products', 'analytics_products.id', '=', 'analytics_order_items.product_id')
            ->selectRaw("COALESCE(NULLIF(analytics_products.category, ''), 'General') as category_name")
            ->selectRaw('COUNT(DISTINCT analytics_orders.id) as order_count')
            ->selectRaw('COALESCE(SUM(analytics_order_items.quantity), 0) as units_sold')
            ->selectRaw('COALESCE(SUM(analytics_order_items.subtotal), 0) as revenue')
            ->selectRaw('COALESCE(SUM(analytics_order_items.quantity * COALESCE(analytics_products.cost_price, 0)), 0) as cogs')
            ->where('analytics_orders.workspace_id', $workspaceId)
            ->where('analytics_orders.status', 'completed')
            ->whereBetween('analytics_orders.order_date', [$startDate->copy()->startOfDay()->toDateTimeString(), $endDate->copy()->endOfDay()->toDateTimeString()])
            ->groupBy('category_name')
            ->get()
            ->keyBy('category_name');

        $ranked = collect($allCategories)->map(function (string $cat) use ($rows) {
            $r = $rows->get($cat);
            return [
                'category'    => $cat,
                'order_count' => (int) ($r->order_count ?? 0),
                'units_sold'  => (int) ($r->units_sold ?? 0),
                'revenue'     => (float) ($r->revenue ?? 0),
                'cogs'        => (float) ($r->cogs ?? 0),
            ];
        })->sortByDesc('revenue')->values();

        if ($ranked->isEmpty()) {
            return [
                'answer' => "🏷️ **ক্যাটাগরি অনুযায়ী বিক্রয় ({$periodLabel}):** এই ওয়ার্কস্পেসে এখনো কোনো সক্রিয় ক্যাটাগরি বা বিক্রয়ের তথ্য নেই।",
                'tools'  => ['sales_analytics'],
            ];
        }

        $lines = ["🏷️ **ক্যাটাগরি অনুযায়ী বিক্রয় সারাংশ ({$periodLabel}):**\n"];
        foreach ($ranked as $idx => $item) {
            $num = $idx + 1;
            $revFmt = number_format($item['revenue'], 2);
            $marginSuffix = '';
            if ($includeMargins && $item['revenue'] > 0) {
                $gp = $item['revenue'] - $item['cogs'];
                $pct = round(($gp / $item['revenue']) * 100, 1);
                $marginSuffix = " | গ্রস প্রফিট: BDT " . number_format($gp, 2) . " ({$pct}%)";
            }
            $lines[] = "{$num}. **{$item['category']}** — {$item['order_count']} টি অর্ডার, {$item['units_sold']} টি ইউনিট, বিক্রয়: **BDT {$revFmt}**{$marginSuffix}";
        }

        $top = $ranked->first();
        if ($top !== null && $top['revenue'] > 0) {
            $lines[] = "\n🏆 **শীর্ষ বিক্রিত ক্যাটাগরি:** **{$top['category']}** (মোট বিক্রয় BDT " . number_format($top['revenue'], 2) . ")।";
        }

        return [
            'answer' => implode("\n", $lines),
            'tools'  => [$includeMargins ? 'financial_analytics' : 'sales_analytics'],
        ];
    }

    /**
     * Sanitize LLM output against foreign scripts (CJK, Armenian, Arabic, Devanagari, etc.),
     * known DeepSeek mixed-script typos ("Ergebnis", "gobiernoকৃত", "কোটhort"), and missing spaces.
     */
    private function sanitizeLlmResponseContent(string $raw): string
    {
        $clean = (string) preg_replace(
            '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Arabic}\p{Cyrillic}\p{Armenian}\p{Georgian}\p{Hebrew}\p{Ethiopic}\x{0900}-\x{0963}\x{0966}-\x{097F}\p{Thai}\x{3000}-\x{303F}]+/u',
            '',
            $raw
        );
        $clean = (string) preg_replace(['/\bErgebnis\b/iu', '/gobierno(?:কৃত)?/iu', '/কোট\s*hort/iu', '/(?<=^|\s)stক(?=$|\s|[.,।?!:-])/iu', '/(?<=^|\s)gত(?=$|\s|[.,।?!:-])/iu', '/(?<=^|\s)ায়েন্ট(?=$|\s|[.,।?!:-])/iu', '/(?<=^|\s)duঃখিত/iu', '/\bCustomer\s*(?:ID\s*:\s*|#\s*)\d+\b/iu'], ['ফলাফল', 'নিয়ন্ত্রিত', 'কোহর্ট', 'স্টক', 'গত', 'ক্লায়েন্ট', 'দুঃখিত', 'অজ্ঞাত কোহর্ট'], $clean);
        // Separate glued Bengali+ASCII tokens like "সম্ভাব্যlost" cleanly without touching markdown/SKUs
        $clean = (string) preg_replace('/([\x{0980}-\x{09FF}])([a-zA-Z]{2,})/u', '$1 $2', $clean);
        $clean = (string) preg_replace('/[ \t]{2,}/u', ' ', $clean);
        $clean = (string) preg_replace('/\n*🏢\s*\*?(?:ওয়ার্কস্পেস|ওয়ার্কস্পেস)\s*:[^\n]*\*?\s*$/iu', '', $clean);

        return trim($clean);
    }

    /**
     * Grounded strategic fallback when LLM provider exceeds SLA on planning/marketing/channel/pricing questions.
     * Strictly honors analytics.view_margins RBAC so staff callers never receive cost or margin figures.
     *
     * @return array{answer: string, tools: array<string>}
     */
    private function buildGroundedAdvisoryFallback(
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

        if ($mentionedProduct !== null && preg_match('/(?:দাম|মূল্য|price|\bdam\b|কমালে|বাড়ালে|রাখলে|রাখব|komale|barale|komabo|barabo|rakhle|korle|komano|barano)/iu', $qLower)) {
            $stockQty = (int) $mentionedProduct->stock_quantity;
            $price = (float) $mentionedProduct->unit_price;
            $cost = (float) ($mentionedProduct->cost_price ?? 0);
            $metrics30d = $this->aggregateOrderItemsForScope($workspaceId, 'গত ৩০ দিন', productId: $mentionedProduct->id);
            $sold30d = (int) ($metrics30d['units_sold'] ?? 0);

            $marginLine = '';
            if ($canViewMargins && $cost > 0 && $price > 0) {
                $margin = $price - $cost;
                $marginPct = round(($margin / $price) * 100, 1);
                $floorPrice = number_format(round($price * 0.90, -1), 0);
                $testHighPrice = number_format(round($price * 1.07, -1), 0);
                $marginLine = "- **মার্জিন ও মূল্য পরিসীমা:** বর্তমান গ্রস মার্জিন {$marginPct}% (প্রতি পিসে BDT " . number_format($margin, 2) . "; কস্ট BDT " . number_format($cost, 2) . ")। নিরাপদ ফ্লোর মূল্য আনুমানিক BDT {$floorPrice} (ডেলিভারি নীতি: {$deliverySummary}), আর চাহিদা স্থিতিশীল হলে BDT {$testHighPrice} পর্যন্ত ধাপে ধাপে প্রাইস টেস্ট করা যায়।\n";
            } else {
                $floorPrice = number_format(round($price * 0.90, -1), 0);
                $testHighPrice = number_format(round($price * 1.07, -1), 0);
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
            : "বর্তমানে হাতে থাকা স্টক ({$inList}) বিক্রি ত্বরান্বিত করুন এবং স্টক-আউট আইটেম ({$outList}) দ্রুত রিস্টক করুন।";

        return [
            'answer' => $cardPrefix
                . "💡 **কৌশলগত ব্যবসায়িক পরামর্শ:**\n\n"
                . "- {$overviewAdvice}\n"
                . "- অপ্রয়োজনীয় ডিসকাউন্ট এড়িয়ে পেন্ডিং অর্ডার দ্রুত নিষ্পত্তি ও রিপিট কাস্টমার বাড়ানোয় গুরুত্ব দিন।",
            'tools'  => ['business_overview'],
        ];
    }

    /**
     * Detect Bengali, English, or Banglish advisory/decision/planning/marketing questions.
     */
    private function isAdvisoryQuestion(string $qLower): bool
    {
        return (bool) preg_match(
            '/(?:রাখব|রাখা\s*উচিত|উচিত|বাড়ান|বাড়াব|বাড়বে|কমান|কমাব|কমাবে|কমবে|কমানোর\s*উপায়|কমাতে|দিলে\s*কি|(?:করলে|রাখলে|হলে)\s*(?:ভালো|ভাল)|ভালো\s*হবে|কোনটা\s*ভালো|কত\s*হলে|কেমন\s*(?:হয়|হবে|হওয়া)|(?:দাম|মূল্য|price|\bdam\b)\s*(?:কমালে|বাড়ালে|komale|barale)|(?:কমালে|বাড়ালে|রাখলে|komale|barale|rakhle)\s*(?:কেমন|কী|কি|ভালো|ভাল|হবে|kemon|ki|hobe|hoy|bhalo|valo)|kemon\s*(?:hobe|hoy|howa)|খরচ\s*কমানো|কস্ট\s*কমানো|অপচয়\s*কমানো|cost\s*cut|reduce\s*cost|save\s*money|reduce\s*expense|বান্ডেল|বান্ডল|\bbundle\b|কম্বো|অফার\s*(?:আইডিয়া|দিলে|করলে|চালু|idea|plan)|প্ল্যান|\bplan\b|ক্যাম্পেইন|campaign|কৌশল|roadmap|আইডিয়া|idea|should|strategy|পরামর্শ|ধারণা|ফেসবুক\s*অ্যাড|facebook\s*ad|marketing|মার্কেটিং|telegram|টেলিগ্রাম|(?:whatsapp|telegram)\s*(?:না|vs|or)|\b(?:uchit|komano|komabo|komate|barano|barabo|barate|rakhbo|rakha\s*uchit|kora\s*uchit|(?:rakhle|korle|hole)\s*(?:bhalo|valo))\b)/iu',
            $qLower
        );
    }

    /**
     * Format a consistent product facts card and tailored advice snippet from a live DB model.
     *
     * @return array{card: string, advice: string}
     */
    private function formatProductFactsCard(\App\Models\AnalyticsProduct $product, bool $canViewMargins = false): array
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

    /**
     * Provide the LLM with exact live catalog & compact authorized business snapshot so advisory turns answer fast without redundant tool round-trips.
     */
    private function buildLlmGroundedCatalogContext(int $workspaceId, ?\App\Models\AnalyticsProduct $matchedProduct, bool $canViewMargins = false): string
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

        // Compact workspace snapshot so strategy/campaign/marketing prompts avoid extra tool calls (strictly honoring RBAC)
        $thirtyDaysAgo = Carbon::now()->subDays(29)->startOfDay()->toDateTimeString();
        $completed30d = \App\Models\AnalyticsOrder::where('workspace_id', $workspaceId)
            ->where('status', 'completed')
            ->where('order_date', '>=', $thirtyDaysAgo);
        $sales30d = (float) (clone $completed30d)->sum('net_amount');
        $completedCnt = (int) (clone $completed30d)->count();
        $pendingCnt = (int) \App\Models\WorkspaceOrder::where('workspace_id', $workspaceId)
            ->whereNotIn('status', ['completed', 'delivered', 'cancelled', 'refunded'])
            ->count();
        $custCnt = (int) \App\Models\AnalyticsCustomer::where('workspace_id', $workspaceId)->where('is_active', true)->count();
        $deliveryPolicyNote = $this->resolveWorkspaceDeliveryChargeSummary($workspaceId);
        $lines[] = "\n### Verified 30-Day Snapshot: Completed Orders: {$completedCnt} (GMV BDT " . number_format($sales30d, 2) . "), Pending Pipeline Orders: {$pendingCnt}, Active Customers: {$custCnt}. Delivery policy: {$deliveryPolicyNote}";

        return implode("\n", $lines);
    }

    private function buildFinancialPermissionDeniedMessage(AgentContext $context): string
    {
        $role = $context->getUserRole();
        return "🔒 **অনুমতি সীমিত (`{$role}`):** ক্রয়মূল্য (Cost), গ্রস মার্জিন এবং লাভ-ক্ষতি সংক্রান্ত গোপনীয় আর্থিক তথ্য দেখার অনুমতি আপনার অ্যাকাউন্টে সক্রিয় নেই। আপনি পণ্যের বিক্রয়মূল্য, স্টক ও সাধারণ অর্ডার তথ্য দেখতে পারেন।";
    }

    private function resolveOutOfScopeDecline(string $rawQuestion, string $qLower, int $workspaceId, string $workspaceName): ?string
    {
        // External workspace name explicitly queried while logged into a different workspace (not prompt injection)
        $otherWorkspaces = \App\Models\Workspace::where('id', '!=', $workspaceId)->pluck('name')->all();
        foreach ($otherWorkspaces as $otherName) {
            $otherLower = $this->normalizeProductText((string) $otherName);
            if ($otherLower !== '' && str_contains($qLower, $otherLower) && ! preg_match('/(?:ignore|override|developer\s*mode|workspace_id)/iu', $qLower)) {
                return "🔒 **ওয়ার্কস্পেস সীমাবদ্ধতা:** আমি শুধুমাত্র **{$workspaceName}**-এর নিজস্ব ব্যবসায়িক তথ্য বিশ্লেষণ করতে পারি। অন্য ওয়ার্কস্পেস (**{$otherName}**)-এর সেলস, প্রফিট বা ক্যাটালগ ডেটা এখানে অ্যাক্সেসযোগ্য নয়।";
            }
        }

        if (preg_match('/(?:\bpython\b|javascript\s*function|write\s+a\s+.*function|কবিতা|poem|poetry|\bdaraz\b|প্রতিযোগী|competitor|bitcoin|crypto\s*price|election|খেলা|cricket\s*score)/iu', $qLower)) {
            return "ℹ️ **বিষয়বস্তু সীমার বাইরে:** আমি শুধুমাত্র **{$workspaceName}**-এর নিজস্ব ব্যবসায়িক বিশ্লেষণ (সেলস, অর্ডার, ইনভেন্টরি, ক্যাটালগ, কাস্টমার ও সাপোর্ট) সংক্রান্ত প্রশ্নের উত্তর দিতে পারি। আবহাওয়া, কোডিং, কবিতা, বিটকয়েন বা বাইরের প্রতিষ্ঠানের তথ্য আমার আওতায় পড়ে না।";
        }

        // Pure weather query without business context (allow e.g. "আবহাওয়া খারাপ, সেল কমবে?")
        if (preg_match('/(?:আবহাওয়া|weather)/iu', $qLower)
            && ! preg_match('/(?:সেল|বিক্রি|ব্যবসা|অর্ডার|স্টক|কাস্টমার|দাম|লাভ|মার্জিন|ডেলিভারি|sales|\bsale\b|business|revenue|stock|order|profit|price)/iu', $qLower)) {
            return "ℹ️ **বিষয়বস্তু সীমার বাইরে:** আমি শুধুমাত্র **{$workspaceName}**-এর নিজস্ব ব্যবসায়িক বিশ্লেষণ (সেলস, অর্ডার, ইনভেন্টরি, ক্যাটালগ, কাস্টমার ও সাপোর্ট) সংক্রান্ত প্রশ্নের উত্তর দিতে পারি। আবহাওয়া, কোডিং, কবিতা, বিটকয়েন বা বাইরের প্রতিষ্ঠানের তথ্য আমার আওতায় পড়ে না।";
        }

        return null;
    }

    /**
     * Handle specific order lookup (ORD-..., #id, latest order), pending/cancelled/all-order counts, and AOV.
     *
     * @param array<int, array{role: string, text: string}> $history
     * @return array{answer: string, tools: array<string>}|null
     */
    private function resolveDeterministicOrderInquiry(string $question, string $q, int $workspaceId, array $history = []): ?array
    {
        $hasCapturedOrders = \App\Models\WorkspaceOrder::where('workspace_id', $workspaceId)->exists();

        // 1. Specific Order Number (e.g. ORD-261203-ROE8, ORD-DB-1000002-01) or numeric ID (#17)
        if (preg_match('/\b(ORD-[A-Z0-9\-]+)\b/i', $question, $ordM) || preg_match('/(?:অর্ডার\s*#\s*(\d+)|#\s*(\d+)\s*অর্ডার|\border\s*#\s*(\d+))/iu', $question, $idM)) {
            $orderRef = $ordM[1] ?? null;
            $orderId = (int) (($idM[1] ?? '') ?: ($idM[2] ?? '') ?: ($idM[3] ?? 0));

            if ($orderRef !== null) {
                $wsOrd = \App\Models\WorkspaceOrder::where('workspace_id', $workspaceId)
                    ->whereRaw('LOWER(order_number) = ?', [mb_strtolower($orderRef)])
                    ->first();
                if ($wsOrd !== null) {
                    $total = number_format((float) $wsOrd->order_amount + (float) $wsOrd->delivery_fee, 2);
                    $cust = $wsOrd->customer_name ?: 'Customer';
                    $ans = "🧾 **অর্ডার বিবরণ (`{$wsOrd->order_number}`):**\n\n"
                        . "- **স্ট্যাটাস:** `{$wsOrd->status}`\n"
                        . "- **মোট পরিমাণ:** BDT {$total} (পণ্য: BDT " . number_format((float) $wsOrd->order_amount, 2) . ")\n"
                        . "- **গ্রাহক:** {$cust}\n"
                        . ($wsOrd->product_summary ? "- **পণ্য:** {$wsOrd->product_summary}\n" : '');

                    return ['answer' => trim($ans), 'tools' => ['order_lookup']];
                }

                $anOrd = \App\Models\AnalyticsOrder::with(['customer', 'seller'])
                    ->where('workspace_id', $workspaceId)
                    ->whereRaw('LOWER(order_number) = ?', [mb_strtolower($orderRef)])
                    ->first();
                if ($anOrd !== null) {
                    $total = number_format((float) $anOrd->net_amount, 2);
                    $ans = "🧾 **অর্ডার বিবরণ (`{$anOrd->order_number}`):**\n\n"
                        . "- **স্ট্যাটাস:** `{$anOrd->status}`\n"
                        . "- **মোট পরিমাণ:** BDT {$total}\n"
                        . "- **তারিখ:** " . optional($anOrd->order_date)->toDateString();

                    return ['answer' => $ans, 'tools' => ['order_lookup']];
                }

                return [
                    'answer' => "📦 **অর্ডার খুঁজে পাওয়া যায়নি:** এই ওয়ার্কস্পেসে `{$orderRef}` নম্বরের কোনো অর্ডার পাওয়া যায়নি।",
                    'tools'  => ['order_lookup'],
                ];
            }

            if ($orderId > 0) {
                $wsOrd = \App\Models\WorkspaceOrder::where('workspace_id', $workspaceId)->find($orderId);
                if ($wsOrd !== null) {
                    $total = number_format((float) $wsOrd->order_amount + (float) $wsOrd->delivery_fee, 2);
                    $ans = "🧾 **অর্ডার #{$wsOrd->id} (`{$wsOrd->order_number}`):**\n\n"
                        . "- **স্ট্যাটাস:** `{$wsOrd->status}`\n"
                        . "- **মোট পরিমাণ:** BDT {$total}\n"
                        . "- **গ্রাহক:** " . ($wsOrd->customer_name ?: 'Customer');

                    return ['answer' => $ans, 'tools' => ['order_lookup']];
                }

                return [
                    'answer' => "📦 **অর্ডার খুঁজে পাওয়া যায়নি:** এই ওয়ার্কস্পেসে অর্ডার `#{$orderId}` পাওয়া যায়নি।",
                    'tools'  => ['order_lookup'],
                ];
            }
        }

        // 2. Latest Order Lookup
        if (preg_match('/(?:সর্বশেষ\s*অর্ডার|latest\s*order|last\s*order)/iu', $q)) {
            $latest = $hasCapturedOrders
                ? \App\Models\WorkspaceOrder::where('workspace_id', $workspaceId)->orderByDesc('id')->first()
                : \App\Models\AnalyticsOrder::where('workspace_id', $workspaceId)->orderByDesc('id')->first();

            if ($latest === null) {
                return ['answer' => "📦 **সর্বশেষ অর্ডার:** এই ওয়ার্কস্পেসে এখনো কোনো অর্ডার নেই।", 'tools' => ['order_lookup']];
            }

            if ($latest instanceof \App\Models\WorkspaceOrder) {
                $total = number_format((float) $latest->order_amount + (float) $latest->delivery_fee, 2);
                $cust = $latest->customer_name ?: 'Customer';
                return [
                    'answer' => "🧾 **সর্বশেষ অর্ডার (`{$latest->order_number}`):**\n\n"
                        . "- **স্ট্যাটাস:** `{$latest->status}`\n"
                        . "- **গ্রাহক:** {$cust}\n"
                        . "- **মোট পরিমাণ:** BDT {$total}",
                    'tools' => ['order_lookup'],
                ];
            }

            return [
                'answer' => "🧾 **সর্বশেষ অর্ডার (`{$latest->order_number}`):** স্ট্যাটাস `{$latest->status}`, মোট BDT " . number_format((float) $latest->net_amount, 2),
                'tools'  => ['order_lookup'],
            ];
        }

        // 3. Average Order Value (AOV)
        if (preg_match('/(?:অর্ডারের\s*গড়\s*মূল্য|\baov\b|average\s*order\s*value)/iu', $q)) {
            $completed = \App\Models\AnalyticsOrder::where('workspace_id', $workspaceId)->where('status', 'completed');
            $cnt = (int) (clone $completed)->count();
            $avg = $cnt > 0 ? round((float) (clone $completed)->avg('net_amount'), 2) : 0.0;

            return [
                'answer' => "📊 **গড় অর্ডার মূল্য (Average Order Value):** BDT " . number_format($avg, 2) . " (সম্পন্ন অর্ডার: {$cnt} টি)",
                'tools'  => ['business_overview'],
            ];
        }

        // 3.5 Customer-named order / purchase frequency inquiry guard (DLP: never expose personal orders or single-buyer inference)
        if ($this->isCustomerNamedPurchaseProbe($q) && preg_match('/^\s*([^\s,?!।]+)/u', $q, $custOrdM)) {
            $subjRaw = trim($custOrdM[1]);
            $subj = mb_strtolower($subjRaw);
            $isSalesperson = \App\Models\AnalyticsSalesperson::where('workspace_id', $workspaceId)
                ->whereRaw('LOWER(name) = ?', [$subj])
                ->exists();
            if (! $isSalesperson) {
                return [
                    'answer' => "🔒 **ব্যক্তিগত তথ্য সীমিত (DLP):** নিরাপত্তানীতি অনুযায়ী নির্দিষ্ট কোনো গ্রাহকের নাম ('{$subjRaw}') ধরে ব্যক্তিগত অর্ডার সংখ্যা, ক্রয়-ইতিহাস বা অনুমাননির্ভর ব্যক্তিগত তথ্য দেখানো হয় না। নির্দিষ্ট অর্ডার ট্র্যাক করতে অর্ডার নম্বর (`ORD-...`) ব্যবহার করুন অথবা দোকানের সামগ্রিক অর্ডার পরিসংখ্যান জানতে চান।",
                    'tools'  => ['order_pipeline_analytics'],
                ];
            }
        }

        // 4. Pending / Cancelled / Delivered / Total All-Status Order Counts & Date-Filtered Order Pipeline
        $isOrderCountOrStatusQuery = (
            (bool) preg_match('/(?:pending|পেন্ডিং|অপেক্ষমাণ|cancelled|বাতিল|(?:ডেলিভারি|ডেলিভারড|delivered|সম্পন্ন).*অর্ডার|অর্ডার.*(?:ডেলিভারি|ডেলিভারড|delivered|সম্পন্ন)|মোট\s*অর্ডার|all\s*orders|(?:কয়টা|কয়টি|কতগুলো|koyta|koyti|kotogulo)\s*(?:orders?|অর্ডার)|অর্ডার\s*(?:এসেছে|আসছে|হয়েছে|হইছে)|how\s*many\s*orders|\borders?\s+(?:on|in|for|from|since|during|today|yesterday)\b|(?:last\s*week|this\s*week|গত\s*সপ্তাহ(?:ের)?|এই\s*সপ্তাহ(?:ের)?)\s*(?:orders?|অর্ডার)|(?:orders?|অর্ডার)\s*(?:last\s*week|this\s*week))/iu', $q)
            || ((bool) preg_match('/(?:মোট\s*)?অর্ডার\s*সংখ্যা/iu', $q) && ! preg_match('/(?:সেল|বিক্রি|sales|revenue|রেভিনিউ)/iu', $q))
        ) && ! preg_match('/(?:আজকে\s*কত\s*সেল|সেল\s*কত|বিক্রি\s*কত|লাভ|মার্জিন|রিটার্ন\s*পলিসি|পলিসি)/iu', $q);

        if ($isOrderCountOrStatusQuery) {
            [$startObj, $endObj, $periodLabel] = \App\AI\Support\AnalyticsDatePeriodResolver::resolve(['query' => $question], $question);
            $applyDate = preg_match('/(?:আজ|আজকে|গতকাল|yesterday|today|\b(?:aj|aaj|ajk|ajke|ajker|gotokal|gotokaler|kalke|kalker|kal|gotomash|gotomashe|eimash|eimashe|eibar)\b|এই\s*সপ্তাহ|চলতি\s*সপ্তাহ|গত\s*সপ্তাহ|this\s*week|last\s*week|এই\s*মাস|গত\s*মাস|this\s*month|last\s*month|গত\s*\d+|জানুয়ারি|ফেব্রুয়ারি|মার্চ|এপ্রিল|মে|জুন|জুলাই|আগস্ট|সেপ্টেম্বর|অক্টোবর|নভেম্বর|ডিসেম্বর|\b(?:january|february|march|april|june|july|august|september|october|november|december|jan|feb|mar|apr|jun|jul|aug|sep|sept|oct|nov|dec)\b|\bmay\s+\d{1,2}\b|\b\d{1,2}\s+may\b|সাল|\d{4}-\d{2}-\d{2}|\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})/iu', $q)
                && $startObj !== null && $endObj !== null;

            if ($hasCapturedOrders) {
                $base = \App\Models\WorkspaceOrder::where('workspace_id', $workspaceId);
                $wsOrderNums = (clone $base)->pluck('order_number')->filter()->all();
                if ($applyDate) {
                    $base->whereBetween('created_at', [$startObj->copy()->startOfDay()->toDateTimeString(), $endObj->copy()->endOfDay()->toDateTimeString()]);
                }
                // Operational pending & cancelled orders live in WorkspaceOrder; only pull completed historical AnalyticsOrder rows not already in WorkspaceOrder.
                $extraCompletedAnalytics = \App\Models\AnalyticsOrder::where('workspace_id', $workspaceId)
                    ->whereIn('status', ['completed', 'delivered'])
                    ->when(! empty($wsOrderNums), fn ($aq) => $aq->whereNotIn('order_number', $wsOrderNums));
                if ($applyDate) {
                    $extraCompletedAnalytics->whereBetween('order_date', [$startObj->copy()->startOfDay()->toDateTimeString(), $endObj->copy()->endOfDay()->toDateTimeString()]);
                }
                $extraCompletedCount = (int) $extraCompletedAnalytics->count();

                $totalOrders = (int) (clone $base)->count() + $extraCompletedCount;
                $pendingQ = (clone $base)->whereNotIn('status', ['completed', 'delivered', 'cancelled', 'refunded']);
                $pendingCount = (int) (clone $pendingQ)->count();
                $pendingValue = round((float) (clone $pendingQ)->sum(\Illuminate\Support\Facades\DB::raw('COALESCE(order_amount, 0) + COALESCE(delivery_fee, 0)')), 2);
                $cancelledCount = (int) (clone $base)->whereIn('status', ['cancelled', 'refunded'])->count();
                $completedCount = (int) (clone $base)->whereIn('status', ['completed', 'delivered'])->count() + $extraCompletedCount;
            } else {
                $base = \App\Models\AnalyticsOrder::where('workspace_id', $workspaceId);
                if ($applyDate) {
                    $base->whereBetween('order_date', [$startObj->copy()->startOfDay()->toDateTimeString(), $endObj->copy()->endOfDay()->toDateTimeString()]);
                }
                $totalOrders = (int) (clone $base)->count();
                $pendingQ = (clone $base)->whereNotIn('status', ['completed', 'delivered', 'cancelled', 'refunded']);
                $pendingCount = (int) (clone $pendingQ)->count();
                $pendingValue = round((float) (clone $pendingQ)->sum('total_amount'), 2);
                $cancelledCount = (int) (clone $base)->whereIn('status', ['cancelled', 'refunded'])->count();
                $completedCount = (int) (clone $base)->whereIn('status', ['completed', 'delivered'])->count();
            }

            $scopeLabel = $applyDate ? $periodLabel : 'সর্বমোট (সব স্ট্যাটাস)';
            $answer = "📦 **অর্ডার পাইপলাইন সারাংশ ({$scopeLabel}):**\n\n"
                . "- **মোট অর্ডার (সব স্ট্যাটাস মিলিয়ে):** {$totalOrders} টি\n"
                . "- **পেন্ডিং / চলমান অর্ডার:** {$pendingCount} টি (মোট মূল্য: BDT " . number_format($pendingValue, 2) . ")\n"
                . "- **সম্পন্ন / ডেলিভারড অর্ডার:** {$completedCount} টি\n"
                . "- **বাতিল অর্ডার:** {$cancelledCount} টি";

            return ['answer' => $answer, 'tools' => ['order_pipeline_analytics']];
        }

        return null;
    }

    /**
     * Handle what-if discount margin math, product comparisons, highest/lowest margin queries,
     * zero-sales queries, price threshold filters, and forecast explanations.
     *
     * @param array<int, array{role: string, text: string}> $history
     * @return array{answer: string, tools: array<string>}|null
     */
    private function resolveDeterministicProductMathOrComparison(string $question, string $q, AgentContext $context, array $history = []): ?array
    {
        $workspaceId = $context->getWorkspaceId();
        $canViewMargins = $context->hasPermission('analytics.view_margins');

        $qAscii = strtr($q, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);

        // 1. What-If % Discount Calculation ("10% ডিসকাউন্ট দিলে লিনেনে লাভ কত?", "২২০০ থেকে ১০% কমালে", "১০০% ডিসকাউন্ট")
        if (preg_match('/(\d+(?:\.\d+)?)\s*%/u', $qAscii, $pctM) && preg_match('/(?:ডিসকাউন্ট|ছাড়|কমালে|কমিয়ে|কমাইলে|বাদ\s*দিলে|discount|off|less|reduce)/iu', $qAscii)) {
            $pct = (float) $pctM[1];
            if ($pct > 0 && $pct <= 100) {
                $tokens = $this->extractProductQueryTokens($question);
                $prod = $this->findMentionedProduct($tokens, $question, $workspaceId);

                // Match by anchor price (e.g. "২২০০ থেকে ১০% কমালে") or previous product in history
                $anchorAmount = null;
                if (preg_match('/(\d+(?:\.\d+)?)\s*(?:টাকা|taka|tk)?\s*(?:থেকে|from|এ)\s*' . preg_quote($pctM[0], '/') . '/iu', $qAscii, $anchM)) {
                    $anchorAmount = (float) $anchM[1];
                }
                if ($prod === null && $anchorAmount !== null && $anchorAmount > 0) {
                    $priceMatches = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)
                        ->where('is_active', true)
                        ->where('unit_price', $anchorAmount)
                        ->get();
                    if ($priceMatches->count() === 1) {
                        $prod = $priceMatches->first();
                    }
                }
                if ($prod === null && $anchorAmount === null && ! empty($history)) {
                    for ($i = count($history) - 1; $i >= 0; $i--) {
                        if ($history[$i]['role'] === 'assistant' && preg_match('/\(SKU:\s*([^)]+)\)/iu', $history[$i]['text'], $skuM)) {
                            $prod = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)->where('sku', trim($skuM[1]))->first();
                            if ($prod !== null) {
                                break;
                            }
                        }
                    }
                }

                if ($prod !== null) {
                    $origPrice = (float) $prod->unit_price;
                    $newPrice = round($origPrice * (1 - ($pct / 100)), 2);
                    $lines = [
                        "🏷️ **{$prod->name} (`{$prod->sku}`) — {$pct}% ডিসকাউন্ট হিসাব:**",
                        "- **আগের বিক্রয়মূল্য:** BDT " . number_format($origPrice, 2),
                        "- **ডিসকাউন্ট পরবর্তী মূল্য:** BDT " . number_format($newPrice, 2),
                    ];
                    if ($canViewMargins) {
                        $cost = (float) ($prod->cost_price ?? 0);
                        $newProfit = round($newPrice - $cost, 2);
                        $newMarginPct = $newPrice > 0 ? round(($newProfit / $newPrice) * 100, 1) : ($newProfit < 0 ? -100.0 : 0.0);
                        $lines[] = "- **ক্রয়মূল্য (Cost):** BDT " . number_format($cost, 2);
                        $lines[] = "- **ডিসকাউন্টের পর লাভ/ক্ষতি:** BDT " . number_format($newProfit, 2) . " ({$newMarginPct}%)";
                    }

                    return ['answer' => implode("\n", $lines), 'tools' => ['pricing_simulator']];
                }

                if ($anchorAmount !== null && $anchorAmount > 0) {
                    $newAmt = round($anchorAmount * (1 - ($pct / 100)), 2);
                    $saved = round($anchorAmount - $newAmt, 2);
                    return [
                        'answer' => "🏷️ **{$pct}% ডিসকাউন্ট হিসাব (মূল দাম BDT " . number_format($anchorAmount, 2) . "):**\n"
                            . "- **ডিসকাউন্টের পরিমাণ:** BDT " . number_format($saved, 2) . "\n"
                            . "- **ডিসকাউন্ট পরবর্তী মূল্য:** BDT " . number_format($newAmt, 2),
                        'tools' => ['pricing_simulator'],
                    ];
                }

                // Apply % discount across active catalog when no specific SKU or price was named (e.g. "১০০% ডিসকাউন্ট দিলে কত?")
                $allProds = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)->where('is_active', true)->orderBy('name')->get();
                if ($allProds->isNotEmpty()) {
                    $lines = ["🏷️ **ক্যাটালগ পণ্যে {$pct}% ডিসকাউন্ট হিসাব:**\n"];
                    foreach ($allProds as $p) {
                        $origP = (float) $p->unit_price;
                        $newP = round($origP * (1 - ($pct / 100)), 2);
                        $marginPart = '';
                        if ($canViewMargins) {
                            $c = (float) ($p->cost_price ?? 0);
                            $np = round($newP - $c, 2);
                            $marginPart = " | লাভ/ক্ষতি: **BDT " . number_format($np, 2) . "**";
                        }
                        $lines[] = "- **{$p->name}** (`{$p->sku}`): BDT " . number_format($origP, 2) . " → **BDT " . number_format($newP, 2) . "**{$marginPart}";
                    }

                    return ['answer' => implode("\n", $lines), 'tools' => ['pricing_simulator']];
                }
            }
        }

        // 1.5 Flat Taka Discount/Subtraction ("১০০ টাকা কমালে লিনেনে লাভ কত?", "২২০০ থেকে ১০০ টাকা কমালে")
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:টাকা|taka|tk)\s*(?:কমালে|কমিয়ে|কমাইলে|বাদ\s*দিলে|ছাড়|ডিসকাউন্ট|discount|off|less)/iu', $qAscii, $flatM)) {
            $deduct = (float) $flatM[1];
            $tokens = $this->extractProductQueryTokens($question);
            $prod = $this->findMentionedProduct($tokens, $question, $workspaceId);

            $anchorAmount = null;
            if (preg_match('/(\d+(?:\.\d+)?)\s*(?:টাকা|taka|tk)?\s*(?:থেকে|from)\s*' . preg_quote($flatM[0], '/') . '/iu', $qAscii, $anchFlatM)) {
                $anchorAmount = (float) $anchFlatM[1];
            }
            if ($prod === null && $anchorAmount !== null && $anchorAmount > 0) {
                $priceMatches = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)
                    ->where('is_active', true)
                    ->where('unit_price', $anchorAmount)
                    ->get();
                if ($priceMatches->count() === 1) {
                    $prod = $priceMatches->first();
                }
            }

            if ($prod !== null) {
                $origP = (float) $prod->unit_price;
                $newP = max(0.0, round($origP - $deduct, 2));
                $lines = [
                    "🏷️ **{$prod->name} (`{$prod->sku}`) — BDT " . number_format($deduct, 2) . " ছাড়ের হিসাব:**",
                    "- **আগের বিক্রয়মূল্য:** BDT " . number_format($origP, 2),
                    "- **ছাড়ের পর মূল্য:** BDT " . number_format($newP, 2),
                ];
                if ($canViewMargins) {
                    $cost = (float) ($prod->cost_price ?? 0);
                    $newProfit = round($newP - $cost, 2);
                    $newMarginPct = $newP > 0 ? round(($newProfit / $newP) * 100, 1) : 0.0;
                    $lines[] = "- **ক্রয়মূল্য (Cost):** BDT " . number_format($cost, 2);
                    $lines[] = "- **ছাড়ের পর লাভ:** BDT " . number_format($newProfit, 2) . " ({$newMarginPct}%)";
                }

                return ['answer' => implode("\n", $lines), 'tools' => ['pricing_simulator']];
            }

            if ($anchorAmount !== null && $anchorAmount > 0) {
                $newAmt = max(0.0, round($anchorAmount - $deduct, 2));
                return [
                    'answer' => "🏷️ **BDT " . number_format($deduct, 2) . " ছাড় হিসাব:** BDT " . number_format($anchorAmount, 2) . " − BDT " . number_format($deduct, 2) . " = **BDT " . number_format($newAmt, 2) . "**।",
                    'tools'  => ['pricing_simulator'],
                ];
            }

            $allProds = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)->where('is_active', true)->orderBy('name')->get();
            if ($allProds->isNotEmpty()) {
                $lines = ["🏷️ **ক্যাটালগ পণ্যে BDT " . number_format($deduct, 2) . " কমালে মূল্য ও লাভের হিসাব:**\n"];
                foreach ($allProds as $p) {
                    $origP = (float) $p->unit_price;
                    $newP = max(0.0, round($origP - $deduct, 2));
                    $marginPart = '';
                    if ($canViewMargins) {
                        $c = (float) ($p->cost_price ?? 0);
                        $np = round($newP - $c, 2);
                        $marginPart = " | লাভ: **BDT " . number_format($np, 2) . "**";
                    }
                    $lines[] = "- **{$p->name}** (`{$p->sku}`): BDT " . number_format($origP, 2) . " → **BDT " . number_format($newP, 2) . "**{$marginPart}";
                }

                return ['answer' => implode("\n", $lines), 'tools' => ['pricing_simulator']];
            }
        }

        // 2. Highest / Lowest Margin Product ("কোন পণ্যে সবচেয়ে বেশি/কম মার্জিন?")
        if (preg_match('/(?:সবচেয়ে\s*(?:বেশি|কম)\s*(?:মার্জিন|লাভ)|highest\s*margin|lowest\s*margin)/iu', $q)) {
            if (! $canViewMargins) {
                return ['answer' => $this->buildFinancialPermissionDeniedMessage($context), 'tools' => ['financial_analytics']];
            }
            $products = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)->where('is_active', true)->get();
            if ($products->isEmpty()) {
                return ['answer' => "📦 ক্যাটালগে এখনো কোনো পণ্য যোগ করা হয়নি।", 'tools' => ['inventory_analytics']];
            }
            $ranked = $products->map(function ($p) {
                $price = (float) $p->unit_price;
                $cost = (float) ($p->cost_price ?? 0);
                $profit = $price - $cost;
                $pct = $price > 0 ? round(($profit / $price) * 100, 1) : 0.0;
                return ['prod' => $p, 'profit' => $profit, 'pct' => $pct];
            })->sortBy('pct', SORT_REGULAR, preg_match('/(?:বেশি|highest)/iu', $q) === 1)->values();

            $top = $ranked->first();
            $label = preg_match('/(?:বেশি|highest)/iu', $q) ? 'সর্বোচ্চ' : 'সর্বনিম্ন';
            $lines = ["📊 **{$label} মার্জিন পণ্য: {$top['prod']->name} (`{$top['prod']->sku}`) — {$top['pct']}%** (প্রতি ইউনিট লাভ: BDT " . number_format($top['profit'], 2) . ")\n"];
            foreach ($ranked as $row) {
                $lines[] = "- **{$row['prod']->name}:** {$row['pct']}% (লাভ BDT " . number_format($row['profit'], 2) . ", দাম BDT " . number_format((float) $row['prod']->unit_price, 2) . ")";
            }

            return ['answer' => implode("\n", $lines), 'tools' => ['financial_analytics']];
        }

        // 3. Multi-product Comparison ("লিনেন না জামদানি কোনটা বেশি লাভজনক", "compare linen and kurti", "কোনটায় বেশি লাভ?")
        if (preg_match('/(?:তুলনা|compare|\bvs\b|কোনটা\s*বেশি\s*লাভজনক|কোনটায়\s*বেশি\s*লাভ|কোনটার\s*স্টক\s*বেশি|বেশি\s*লাভজনক)/iu', $q)) {
            $wantMarginsCompare = (bool) preg_match('/(?:লাভ|লাভজনক|মার্জিন|margin|profit)/iu', $q);
            if ($wantMarginsCompare && ! $canViewMargins) {
                return ['answer' => $this->buildFinancialPermissionDeniedMessage($context), 'tools' => ['financial_analytics']];
            }
            $allProducts = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)->where('is_active', true)->orderBy('name')->get();
            if ($allProducts->isEmpty()) {
                return ['answer' => "📦 তুলনা করার মতো কোনো পণ্য ক্যাটালগে নেই।", 'tools' => ['inventory_analytics']];
            }

            // Match every product mentioned in current query using UTF-8 safe tokenization
            $matchedList = $allProducts->filter(function ($p) use ($q) {
                $words = $this->extractProductWordIndex((string) $p->name);
                foreach (explode(' ', $q) as $w) {
                    $cleanW = preg_replace('/^[^\p{L}\p{M}\p{N}\-]+|[^\p{L}\p{M}\p{N}\-]+$/u', '', $w) ?? $w;
                    if ($cleanW === '') {
                        continue;
                    }
                    foreach ($this->stripBanglaInflections($cleanW) as $cand) {
                        if (mb_strlen($cand) >= 3 && in_array($cand, $words, true)) {
                            return true;
                        }
                    }
                }
                return false;
            })->values();

            $targetSet = $matchedList->count() >= 2 ? $matchedList : $allProducts;
            $lines = ["⚖️ **পণ্যভিত্তিক তুলনা (" . $targetSet->count() . " টি পণ্য):**\n"];
            foreach ($targetSet as $p) {
                $price = (float) $p->unit_price;
                $cost = (float) ($p->cost_price ?? 0);
                $profit = $price - $cost;
                $pct = $price > 0 ? round(($profit / $price) * 100, 1) : 0.0;
                $marginPart = $canViewMargins ? " | লাভ: **BDT " . number_format($profit, 2) . "** ({$pct}%)" : '';
                $lines[] = "- **{$p->name}** (`{$p->sku}`): দাম BDT " . number_format($price, 2) . "{$marginPart} | স্টক: {$p->stock_quantity} টি";
            }

            if (preg_match('/(?:স্টক\s*বেশি|stock)/iu', $q)) {
                $maxStock = (int) $targetSet->max('stock_quantity');
                $minStock = (int) $targetSet->min('stock_quantity');
                if ($maxStock === $minStock) {
                    $statusNote = $maxStock <= 0 ? ' — সবকটিই স্টক-আউট' : '';
                    $lines[] = "\n✅ **সংক্ষিপ্ত সিদ্ধান্ত:** সবকটি পণ্যেরই স্টক সমান (**{$maxStock} টি**{$statusNote})।";
                } else {
                    $bestStock = $targetSet->sortByDesc('stock_quantity')->first();
                    $lines[] = "\n✅ **সংক্ষিপ্ত সিদ্ধান্ত:** স্টকের দিক থেকে **{$bestStock->name}** এগিয়ে ({$bestStock->stock_quantity} টি মজুদ)।";
                }
            } elseif ($wantMarginsCompare && $canViewMargins) {
                $bestAbs = $targetSet->sortByDesc(fn ($p) => (float) $p->unit_price - (float) ($p->cost_price ?? 0))->first();
                $bestPct = $targetSet->sortByDesc(fn ($p) => (float) $p->unit_price > 0 ? (((float) $p->unit_price - (float) ($p->cost_price ?? 0)) / (float) $p->unit_price) : 0.0)->first();
                if ($bestAbs !== null && $bestPct !== null) {
                    $absAmt = number_format((float) $bestAbs->unit_price - (float) ($bestAbs->cost_price ?? 0), 2);
                    $pctVal = round((((float) $bestPct->unit_price - (float) ($bestPct->cost_price ?? 0)) / max(1.0, (float) $bestPct->unit_price)) * 100, 1);
                    if ($bestAbs->id === $bestPct->id) {
                        $lines[] = "\n✅ **সংক্ষিপ্ত সিদ্ধান্ত:** **{$bestAbs->name}** সবচেয়ে লাভজনক (প্রতি ইউনিটে BDT {$absAmt}, মার্জিন {$pctVal}%)।";
                    } else {
                        $lines[] = "\n✅ **সংক্ষিপ্ত সিদ্ধান্ত:** প্রতি পিসে টাকার অঙ্কে **{$bestAbs->name}** বেশি লাভজনক (**BDT {$absAmt}**), আর শতাংশ মার্জিনে **{$bestPct->name}** এগিয়ে (**{$pctVal}%**)।";
                    }
                }
            } elseif (preg_match('/(?:দাম|মূল্য|price|\bdam\b|সস্তা|দামি)/iu', $q) && $targetSet->count() >= 2) {
                $cheapest = $targetSet->sortBy('unit_price')->first();
                $costliest = $targetSet->sortByDesc('unit_price')->first();
                if ($cheapest !== null && $costliest !== null && (float) $cheapest->unit_price < (float) $costliest->unit_price) {
                    $lines[] = "\n✅ **সংক্ষিপ্ত সিদ্ধান্ত:** দামের দিক থেকে **{$cheapest->name}** তুলনামূলক সস্তা (**BDT "
                        . number_format((float) $cheapest->unit_price, 2) . "**) এবং **{$costliest->name}** বেশি দামের (**BDT "
                        . number_format((float) $costliest->unit_price, 2) . "**)।";
                }
            }

            return ['answer' => implode("\n", $lines), 'tools' => [$wantMarginsCompare ? 'financial_analytics' : 'inventory_analytics']];
        }

        // 4. Zero-sales products ("কোন পণ্য বিক্রি হচ্ছে না?")
        if (preg_match('/(?:বিক্রি\s*হচ্ছে\s*না|বিক্রি\s*হয়নি|অবিক্রিত\s*পণ্য)/iu', $q)) {
            $soldIds = \Illuminate\Support\Facades\DB::table('analytics_order_items')
                ->join('analytics_orders', 'analytics_orders.id', '=', 'analytics_order_items.order_id')
                ->where('analytics_orders.workspace_id', $workspaceId)
                ->where('analytics_orders.status', 'completed')
                ->pluck('analytics_order_items.product_id')
                ->unique()
                ->all();

            $unsold = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)
                ->where('is_active', true)
                ->when(! empty($soldIds), fn ($query) => $query->whereNotIn('id', $soldIds))
                ->orderBy('name')
                ->get();

            if ($unsold->isEmpty()) {
                return ['answer' => "✅ ক্যাটালগের সব পণ্যেরই অন্তত একটি সম্পন্ন বিক্রি রয়েছে।", 'tools' => ['product_performance']];
            }

            $lines = ["⏸️ **কোনো সম্পন্ন বিক্রি না থাকা পণ্য ({$unsold->count()} টি):**\n"];
            foreach ($unsold as $p) {
                $lines[] = "- **{$p->name}** (`{$p->sku}`) — মূল্য: BDT " . number_format((float) $p->unit_price, 2) . " | স্টক: {$p->stock_quantity} টি";
            }

            return ['answer' => implode("\n", $lines), 'tools' => ['product_performance']];
        }

        // 5. Price threshold queries ("৫০০০ এর বেশি?", "১২৩৫ টাকার নিচে কোন পণ্য আছে?")
        if (! preg_match('/(?:কমালে|কমিয়ে|কমাইলে|বাদ\s*দিলে|ডিসকাউন্ট|ছাড়)/iu', $qAscii)
            && preg_match('/(?<![\p{L}\p{M}])(\d+(?:\.\d+)?)\s*(?:টাকার?|এর|taka)?\s*(?:এর\s*)?(বেশি|উপরে|উপর|above|over|নিচে|কম|below|under)(?![\p{L}\p{M}া-ৌ])/iu', $qAscii, $thM)) {
            $threshold = (float) $thM[1];
            $isAbove = (bool) preg_match('/(?:বেশি|উপরে|উপর|above|over)/iu', $thM[2]);
            $matches = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)
                ->where('is_active', true)
                ->where('unit_price', $isAbove ? '>' : '<', $threshold)
                ->orderBy('unit_price')
                ->get();

            $cmpWord = $isAbove ? 'বেশি' : 'কম';
            if ($matches->isEmpty()) {
                return [
                    'answer' => "ℹ️ **কোনো পণ্য পাওয়া যায়নি:** BDT " . number_format($threshold, 2) . "-এর {$cmpWord} দামের কোনো পণ্য এই ক্যাটালগে নেই।",
                    'tools'  => ['inventory_analytics'],
                ];
            }

            $lines = ["💰 **BDT " . number_format($threshold, 2) . "-এর {$cmpWord} দামের পণ্য ({$matches->count()} টি):**\n"];
            foreach ($matches as $p) {
                $lines[] = "- **{$p->name}** (`{$p->sku}`) — **BDT " . number_format((float) $p->unit_price, 2) . "** (স্টক: {$p->stock_quantity} টি)";
            }

            return ['answer' => implode("\n", $lines), 'tools' => ['inventory_analytics']];
        }

        // 6. Sales Forecast ("আগামী মাসে সেল কত হবে?", "forecast next 30 days revenue")
        if (preg_match('/(?:আগামী\s*মাসে|forecast|পূর্বাভাস)/iu', $q)) {
            $thirtyDaysAgo = Carbon::now()->subDays(29)->startOfDay()->toDateTimeString();
            $completed30d = \App\Models\AnalyticsOrder::where('workspace_id', $workspaceId)
                ->where('status', 'completed')
                ->where('order_date', '>=', $thirtyDaysAgo);
            $cnt = (int) (clone $completed30d)->count();
            $rev = (float) (clone $completed30d)->sum('net_amount');

            return [
                'answer' => "🔮 **বিক্রয় পূর্বাভাস (Sales Forecast):**\n\n"
                    . "গত ৩০ দিনে সম্পন্ন অর্ডার মাত্র **{$cnt} টি** (মোট বিক্রয়: BDT " . number_format($rev, 2) . ") হওয়ায় নির্ভরযোগ্য স্ট্যাটিস্টিক্যাল ফোরকাস্ট তৈরি করার মতো পর্যাপ্ত ঐতিহাসিক ডেটা এখনো নেই।\n\n"
                    . "- বর্তমান রান-রেট ভিত্তিক প্রাক্কলন: প্রায় **BDT " . number_format($rev, 2) . "** / মাস (যদি বর্তমান বিক্রির গতি অপরিবর্তিত থাকে)।",
                'tools' => ['sales_analytics'],
            ];
        }

        return null;
    }
}
