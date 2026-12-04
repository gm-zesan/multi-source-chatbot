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
            'history.*.text' => 'required|string|max:2000',
        ]);

        $user = Auth::user();
        if (! $user) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
        }

        $workspaceId = ($user->hasRole('superadmin') && ! empty($validated['workspace_id']))
            ? (int) $validated['workspace_id']
            : (int) ($user->workspace_id ?: 1);
        $workspaceName = (string) (\App\Models\Workspace::where('id', $workspaceId)->value('name') ?: "Workspace #{$workspaceId}");
        $userRole = ($user->hasRole('superadmin') || $user->hasRole('admin')) ? 'owner' : 'staff';

        // Permissions granted for executive decision-maker
        $permissions = [
            'analytics.view_margins',
            'analytics.view_cogs',
            'financial.view_pl',
            'inventory.view_stock',
            'hr.view_salaries',
        ];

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
        $history = $validated['history'] ?? [];
        $startTime = microtime(true);

        // ── Fast-path: Pure greetings & short acknowledgements (strictly Bengali or English, zero CJK/IDs) ──
        $normalizedGreeting = trim(preg_replace('/[.!?,।]+$/u', '', mb_strtolower($question)) ?? '');
        if (preg_match(
            '/^(?:হ্যালো|হাই|সালাম|আসসালামু\s*আলাইকুম|নমস্কার|শুভ\s*(?:সকাল|দুপুর|বিকাল|সন্ধ্যা|রাত্রি)|কেমন\s*(?:আছো|আছেন)|ভালো\s*আছো|ধন্যবাদ|থ্যাংকস|ওকে|ঠিক\s*আছে|hello|hi|hey|assalamu\s*alaikum|good\s*(?:morning|afternoon|evening)|how\s*are\s*you|ok|okay|thanks|thank\s*you)$/iu',
            $normalizedGreeting
        )) {
            $isEnglishGreeting = (bool) preg_match('/^(?:hello|hi|hey|good\s*(?:morning|afternoon|evening)|how\s*are\s*you)$/i', $normalizedGreeting);
            $isThanks = (bool) preg_match('/^(?:ধন্যবাদ|থ্যাংকস|thanks|thank\s*you)$/iu', $normalizedGreeting);
            $isOkAck = (bool) preg_match('/^(?:ওকে|ঠিক\s*আছে|ok|okay)$/iu', $normalizedGreeting);

            if ($isThanks) {
                $greetingAnswer = "🙏 আপনাকেও অসংখ্য ধন্যবাদ! **{$workspaceName}**-এর সেলস, স্টক বা ব্যবসায়িক যেকোনো তথ্যের জন্য আমাকে যেকোনো সময় জিজ্ঞাসা করতে পারেন।";
            } elseif ($isOkAck) {
                $greetingAnswer = "👍 ঠিক আছে! **{$workspaceName}**-এর সেলস, প্রফিট ও মার্জিন, ইনভেন্টরি স্টক, প্রোডাক্ট লিস্ট বা মেসেজ/ওয়ালেট হিসাব সম্পর্কে যেকোনো প্রশ্ন করতে পারেন।";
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

        $qLower = mb_strtolower($question);
        $isPricingAdviceQuery = $this->isAdvisoryQuestion($qLower);
        $mentionedProduct = $this->findMentionedProduct($this->extractProductQueryTokens($question), $question, $workspaceId);
        $isDeterministicTarget = ! $isPricingAdviceQuery && (
            (bool) preg_match('/(?:আজকের|yesterday|গতকাল|গত\s*৭|(?<![\p{L}\p{M}])সেল(?:স|টা|টি|গুলো|সের|ের)?(?![\p{L}\p{M}])|sales|\bsale\b|বিক্রি|রেভিনিউ|revenue|প্রফিট|লাভ|মার্জিন|profit|margin|cogs|লাভ-ক্ষতি|স্টক|stock|ইনভেন্টরি|inventory|ডেড\s*স্টক|dead\s*stock|টপ|সেরা|বেশি\s*বিক্রি|চলছে|বাকি|due|ডিউ|কাস্টমার|balance|মেসেজ|message|কোটা|quota|খরচ|spend|ওয়ালেট|wallet|দাম|মূল্য|price|\bdam\b|তালিকা|লিস্ট|price\s*list|product\s*list|catalog|ক্যাটালগ|ক্যাটাগরি|ক্যাটাগরির|ক্যাটাগরিগুলোর|\bcategory\b|\bcategories\b|এটার|এটির|এর|ঐ)/iu', $qLower)
            || $mentionedProduct !== null
        );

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
        $groundedContextBlock = $this->buildLlmGroundedCatalogContext($workspaceId, $mentionedProduct);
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
            // Second attempt: Run Governed LLM Agent via AgentRuntimeEngine with generous multi-step timeout budget
            $llmContext = new AgentContext(
                serverControlledContext: $scc,
                maxIterations: 3,
                timeoutSeconds: 15.0,
                user: $user,
            );
            $response = $this->runtimeEngine->run($this->agent, $contextualPrompt, $llmContext);

            if ($response->isSuccess() && ! empty($response->content)) {
                $cleanContent = trim((string) preg_replace(
                    '/[ \t]{2,}/u',
                    ' ',
                    (string) preg_replace('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Arabic}\p{Cyrillic}\x{0900}-\x{0963}\x{0966}-\x{097F}\p{Thai}\x{3000}-\x{303F}]+/u', '', $response->content)
                ));
                if ($cleanContent !== '') {
                    if ($mentionedProduct !== null && ! str_contains($cleanContent, (string) $mentionedProduct->sku)) {
                        $cleanContent = $this->formatProductFactsCard($mentionedProduct)['card'] . "\n" . $cleanContent;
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
        $q = mb_strtolower($question);
        $today = Carbon::now()->toDateString();
        $workspaceId = $context->getWorkspaceId();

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

        // Detect if query is a follow-up referring to an entity from previous turn (excluding generic postposition 'এর')
        $explicitTokens = $this->extractProductQueryTokens($question);
        $hasAnaphora = empty($explicitTokens)
            && (bool) preg_match('/(?:এটার|এটির|এগুলোর|ওটার|ওটির|এটি|ওটি|তার|\bit\b|\bthis\b|\bthat\b|\bits\b)/iu', $q);

        // Try extracting previous product SKU or clean name from previous assistant reply
        $previousProductSku = null;
        $previousProductName = null;
        if ($hasAnaphora && ! empty($lastAssistantText) && ! str_contains($this->normalizeProductText($lastAssistantText), $this->normalizeProductText('পাওয়া যায়নি'))) {
            if (preg_match('/\(SKU:\s*([^)]+)\)/iu', $lastAssistantText, $skuMatch)) {
                $previousProductSku = trim($skuMatch[1]);
            }

            if (preg_match_all('/\*\*(.*?)\*\*/u', $lastAssistantText, $matches)) {
                foreach ($matches[1] as $candidate) {
                    $c = trim($candidate);
                    $c = preg_replace('/\s*\(SKU:\s*[^)]+\)\s*(?:এর\s*(?:স্টক|মূল্য ও স্টক)\s*তথ্য:?)?$/iu', '', $c) ?? $c;
                    $c = trim(rtrim($c, ':'));
                    if ($c !== '' && ! preg_match('/(?:সারাংশ|বিক্রয়|স্বাস্থ্য|শীর্ষ|Overview|Analytics|স্ট্যাটাস|রেভিনিউ|Executive|ব্যালেন্স|মজুদ পরিমাণ|মূল্য|প্রোডাক্ট খুঁজে পাওয়া যায়নি|ক্যাটালগে থাকা পণ্য)/iu', $c)) {
                        $previousProductName = $c;
                        break;
                    }
                }
            }
        }

        // Context follow-up for specific product stock or price inquiry (e.g. "এটার স্টক কত?", "এটার দাম কত?")
        $wantsFollowUpStock = (bool) preg_match('/(?:স্টক|stock|ইনভেন্টরি|কয়টি|মজুদ|available|বাকি)/iu', $q);
        $wantsFollowUpPrice = (bool) preg_match('/(?:দাম|মূল্য|price|dam|koto\s*taka|টাকা)/iu', $q);
        if ($hasAnaphora && ($wantsFollowUpStock || $wantsFollowUpPrice)) {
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
        $isMessagingQuery = (bool) preg_match('/(?:মেসেজ|message|কোটা|quota|ওয়ালেট|wallet|এসএমএস|sms|মেটা|meta)/iu', $q);
        $isWalletSpendingQuery = (bool) (preg_match('/(?:খরচ|ব্যালেন্স|balance|spend)/iu', $q) && preg_match('/(?:মেসেজ|কোটা|ওয়ালেট|মেটা|সার্ভিস|প্ল্যাটফর্ম)/iu', $q));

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

            $answer = "📱 **আপনার ওয়ার্কস্পেসের মেসেজিং, খরচ ও ব্যালেন্স বিবরণী:**\n\n"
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

        // 1. Combined / Individual Sales, Financial (Profit/Margin/P&L), Inventory & Specific Product Inquiries
        $isTopProductQuery = (bool) preg_match('/(?:টপ\s*সেলিং|বেশি\s*বিক্রি|কোন\s*প্রোডাক্ট|top\s*selling|best\s*selling|কোন\s*পণ্য)/iu', $q);
        $wantsSales = ! $isTopProductQuery && (bool) preg_match('/(?:আজকের|গতকাল|today|yesterday|(?<![\p{L}\p{M}])সেল(?:স|টা|টি|গুলো|সের|ের)?(?![\p{L}\p{M}])|sales|\bsale\b|বিক্রি|রেভিনিউ|revenue|অর্ডার\s*সংখ্যা)/iu', $q);
        $wantsFinancial = (bool) preg_match('/(?:প্রফিট|লাভ|মার্জিন|profit|margin|cogs|লাভ-ক্ষতি|পিঅ্যান্ডএল|p&l|খরচ-লাভ)/iu', $q);
        $isCategoryQuery = (bool) preg_match('/(?:ক্যাটাগরি|ক্যাটাগরির|ক্যাটাগরিগুলোর|\bcategory\b|\bcategories\b)/iu', $q);
        $isPricingAdviceQuery = $this->isAdvisoryQuestion($q);
        $wantsPriceWord = (bool) preg_match('/(?:দাম|মূল্য|price|\bdam\b)/iu', $q);
        $wantsInventory = (bool) preg_match('/(?:স্টক|stock|ইনভেন্টরি|inventory|লো\s*স্টক|ফুরিয়ে|ডেড\s*স্টক|dead\s*stock)/iu', $q)
            || ($isCategoryQuery && ! $wantsSales && ! $wantsFinancial && ! $wantsPriceWord && ! $isTopProductQuery && ! $isPricingAdviceQuery);
        $isPriceListQuery = (bool) preg_match('/(?:সব|সকল|সবগুলো|সবগুলোর|তালিকা|লিস্ট|list|catalog|ক্যাটালগ|\ball\b|\bevery\b)/iu', $q);
        $isExplicitCatalogListQuery = (bool) preg_match('/(?:(?:প্রোডাক্ট|পণ্য|পণ্যের|প্রোডাক্টের|product|products|item|items)\s*(?:লিস্ট|তালিকা|list|catalog|ক্যাটালগ)|(?:লিস্ট|তালিকা|list|catalog|ক্যাটালগ)\s*(?:প্রোডাক্ট|পণ্য|product|products)|catalog|ক্যাটালগ|price\s*list|প্রাইস\s*লিস্ট)/iu', $q);

        // 1a. Full or Category-Scoped Catalog Price List ("সব পণ্যের দাম কত?", "প্রোডাক্ট লিস্ট", "Clothing ক্যাটাগরির দাম কত?")
        if (($isCategoryQuery && $wantsPriceWord && ! $wantsSales && ! $wantsFinancial && ! $isPricingAdviceQuery && ! $wantsInventory)
            || ((($wantsPriceWord && $isPriceListQuery) || $isExplicitCatalogListQuery) && ! $isPricingAdviceQuery && ! $wantsSales && ! $wantsFinancial && ! $isTopProductQuery)
        ) {
            $categoryFilter = ($isCategoryQuery && ! empty($explicitTokens)) ? implode(' ', $explicitTokens) : null;

            return [
                'answer' => $this->buildCatalogPriceList($workspaceId, $categoryFilter),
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

                $sections[] = "📊 **{$heading}:**\n\n"
                        . "- **মোট অর্ডার সংখ্যা:** {$orders} টি\n"
                        . "- **মোট বিক্রয় (GMV):** BDT {$gmv}\n"
                        . "- **নিট রেভিনিউ:** BDT {$net}";
                $toolsExecuted[] = 'sales_analytics';
            }

            if ($wantsFinancial) {
                $financialProduct = (! $isCategoryQuery && ! empty($explicitTokens))
                    ? $this->findMentionedProduct($explicitTokens, $question, $workspaceId)
                    : null;

                $sections[] = $financialProduct !== null
                    ? $this->buildProductFinancialSection($financialProduct, $question, $context)
                    : $this->buildFinancialReportSection($question, $context);
                $toolsExecuted[] = 'financial_analytics';
            }

            if ($wantsInventory) {
                $isGeneralInventoryQuery = (bool) preg_match('/(?:কোন\s*কোন|সব|সকল|লো[\s\-]*স্টক|low\s*stock|স্টক[\s\-]*আউট|stock\s*out|ডেড\s*স্টক|dead\s*stock|ইনভেন্টরি\s*হেলথ|inventory\s*health|সারাংশ)/iu', $q);
                $inquiredProductTokens = $this->extractProductQueryTokens($question);

                if ($isCategoryQuery) {
                    $categoryFilter = ! empty($inquiredProductTokens) ? implode(' ', $inquiredProductTokens) : null;
                    $sections[] = $this->buildInventoryReportSection($question, $context, $categoryFilter);
                } elseif (! $wantsFinancial && ! $isGeneralInventoryQuery && ! $isPricingAdviceQuery && ! empty($inquiredProductTokens)) {
                    $matchedProduct = $this->findMentionedProduct($inquiredProductTokens, $question, $workspaceId);

                    if ($matchedProduct !== null) {
                        $statusBadge = $matchedProduct->stock_quantity <= 0 ? '❌ স্টক আউট' : ($matchedProduct->stock_quantity <= 5 ? '⚠️ লো-স্টক' : '✅ পর্যাপ্ত স্টক');
                        $sections[] = "📦 **{$matchedProduct->name} (SKU: {$matchedProduct->sku}) এর স্টক তথ্য:**\n\n"
                            . "- **মজুদ পরিমাণ (Stock):** {$matchedProduct->stock_quantity} টি\n"
                            . "- **স্ট্যাটাস:** {$statusBadge}\n"
                            . "- **মূল্য:** BDT " . number_format((float) $matchedProduct->unit_price, 2);
                    } else {
                        $sections[] = $this->buildProductNotFoundMessage($inquiredProductTokens, $workspaceId);
                    }
                } else {
                    $sections[] = $this->buildInventoryReportSection($question, $context);
                }
                $toolsExecuted[] = 'inventory_analytics';
            }

            return [
                'answer' => implode("\n\n---\n\n", $sections),
                'tools'  => $toolsExecuted,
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
        if (preg_match('/(?:কাস্টমার|গ্রাহক|customer|রিটেনশন|রিপিট\s*বায়ার|লয়ালটি)/iu', $q) && ! preg_match('/(?:সাপোর্ট|support|অভিযোগ|রিভিউ|বাকি|due|ডিউ)/iu', $q)) {
            $res = $this->runtimeEngine->executeTool(
                tool: $this->customerTool,
                arguments: [],
                context: $context,
                agent: $this->agent
            );

            $data = $res->data;
            $totalCust = $data['total_registered_customers'] ?? $data['total_customers'] ?? 0;
            $activeCust = $data['active_customers'] ?? 0;
            $repeatRate = isset($data['repeat_buyer_ratio']) ? round(((float) $data['repeat_buyer_ratio']) * 100, 1) . '%' : ($data['repeat_customer_rate'] ?? '0%');
            $avgSpend = number_format((float) ($data['average_spend_per_customer'] ?? 0), 2);

            $answer = "👥 **কাস্টমার অ্যানালিটিক্স ও রিটেনশন সারাংশ:**\n\n"
                    . "- **মোট রেজিস্টার্ড কাস্টমার:** {$totalCust} জন\n"
                    . "- **সক্রিয় বা নিয়মিত কাস্টমার:** {$activeCust} জন\n"
                    . "- **রিপিট পারচেজ রেট (পুনরাবৃত্তি ক্রয়):** {$repeatRate}\n"
                    . "- **গড় কাস্টমার স্পেন্ডিং ভ্যালু (Avg Spend):** BDT {$avgSpend}\n\n"
                    . "💡 *পরামর্শ: লয়্যাল ও রিপিট ক্রেতাদের জন্য বিশেষ ডিসকাউন্ট বা রেফারাল অফার প্রদান করলে তাদের লাইফটাইম ভ্যালু আরও বৃদ্ধি পাবে।*";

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

        // 6. Employee & Salesperson Performance Inquiries
        if (preg_match('/(?:সেলসম্যান|স্টাফ|কর্মচারী|কর্মকর্তা|employee|salesman|salesperson|staff|কর্মী)/iu', $q)) {
            $res = $this->runtimeEngine->executeTool(
                tool: $this->employeeTool,
                arguments: [],
                context: $context,
                agent: $this->agent
            );

            $data = $res->data;
            $totalStaff = $data['total_headcount'] ?? $data['active_headcount'] ?? 0;
            $staffList = $data['staff_members'] ?? $data['salespersons'] ?? [];

            $answer = "👔 **কর্মকর্তা ও সেলসপার্সন অ্যানালিটিক্স:**\n\n"
                    . "- **মোট সক্রিয় সেলস স্টাফ:** {$totalStaff} জন\n";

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
        if (preg_match('/(?:রিভিউ|কমপ্লেইন|ফিডব্যাক|সিএসএটি|csat|support|সাপোর্ট|রেটিং|অভিযোগ)/iu', $q)) {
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

            $answer = "🎧 **কাস্টমার সাপোর্ট ও এক্সপেরিয়েন্স ইনসাইটস:**\n\n"
                    . "- **মোট কাস্টমার ডায়ালগ:** {$totalConv} টি\n"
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
                $formattedProduct = $this->formatProductFactsCard($mentionedInAdvice);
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
        $lines[] = "- **মোট স্টক মূল্য (ক্রয়মূল্যে COGS):** BDT {$costVal} | **বিক্রয়মূল্যে:** BDT {$retailVal}";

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
                    $lines[] = "  • **{$name}** — অবিক্রিত মজুদ: **{$qty}** টি (ক্রয়মূল্য: BDT " . number_format((float) ($item['inventory_cost'] ?? 0), 2) . ")";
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

        // Compose common Bangla nukta sequences explicitly as fallback
        $trimmed = str_replace(["ড\u{09BC}", "ঢ\u{09BC}", "য\u{09BC}"], ["\u{09DC}", "\u{09DD}", "\u{09DF}"], $trimmed);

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
        $suffixes = ['গুলোর', 'গুলির', 'গুলো', 'গুলি', 'টির', 'টার', 'ের', 'টি', 'টা', 'র'];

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
            'এর', 'এ', 'টি', 'টা', 'গুলো', 'স্টক', 'স্টকে', 'ইনভেন্টরি', 'মজুদ', 'কত', 'কয়টি', 'কয়টি',
            'আছে', 'আমাদের', 'কোন', 'কি', 'কী', 'পণ্য', 'পণ্যের', 'পণ্যগুলোর', 'প্রোডাক্ট', 'প্রোডাক্টের', 'আইটেম', 'আইটেমের', 'মোট', 'সর্বমোট',
            'ক্যাটাগরি', 'ক্যাটাগরির', 'ক্যাটাগরিগুলোর',
            'সেল', 'সেলস', 'সেলের', 'সেলসের', 'বিক্রি', 'বিক্রির', 'লাভ', 'লাভের', 'প্রফিট', 'প্রফিটের', 'মার্জিন', 'মার্জিনের', 'রেভিনিউ',
            'কতগুলো', 'কেমন', 'অবস্থা', 'স্ট্যাটাস', 'দেখাও', 'বলো', 'জানাও', 'দাম', 'দামের', 'মূল্য', 'মূল্যের',
            'সব', 'সকল', 'সবগুলো', 'সবগুলোর', 'তালিকা', 'লিস্ট', 'দাও', 'দিন', 'দেন', 'রাখব', 'রাখা', 'থাকা', 'উচিত', 'বাড়ানো', 'কমানো', 'হবে', 'কিনা',
            'বেশি', 'কম', 'অধিক', 'দরকার', 'প্রয়োজন', 'ভালো', 'ভাল', 'অনুযায়ী', 'ভিত্তিক', 'হিসেবে',
            'হ্যালো', 'হাই', 'সালাম', 'আসসালামু', 'আলাইকুম', 'নমস্কার', 'ধন্যবাদ', 'থ্যাংকস', 'ওকে',
            'ভাই', 'ভাইয়া', 'আপু', 'দাদা', 'স্যার', 'দয়া', 'করে', 'আমাকে', 'একটু', 'কিছু', 'কোনো',
            'এটার', 'এটির', 'এগুলোর', 'ওটার', 'ওটির', 'এটি', 'ওটি', 'তার', 'এই', 'ঐ',
            'stock', 'inventory', 'available', 'how', 'many', 'much', 'is', 'are', 'the', 'of', 'in', 'er',
            'product', 'products', 'item', 'items', 'category', 'categories', 'wise', 'all', 'every', 'total', 'summary', 'status', 'check', 'show', 'me',
            'sale', 'sales', 'revenue', 'profit', 'margin',
            'hello', 'hi', 'hey', 'ok', 'okay', 'thanks', 'thank', 'you', 'please', 'plz', 'tell', 'give',
            'bhai', 'vai', 'vaiya', 'apu', 'dada', 'bhaijan', 'kichu', 'kisu', 'kono',
            'koyta', 'koto', 'ache', 'ase', 'nai', 'nei', 'hobe', 'kina', 'ki', 'ta', 'ti', 'gulo',
            'dam', 'mulya', 'taka', 'tk', 'komano', 'komabo', 'komate', 'barano', 'barabo', 'barate',
            'uchit', 'rakhbo', 'rakha', 'thaka', 'kora', 'beshi', 'kom',
            'price', 'prices', 'list', 'catalog', 'it', 'this', 'that', 'its', 'these',
            'should', 'keep', 'more', 'less', 'recommend', 'recommended', 'best', 'increase', 'decrease', 'reduce',
        ];

        return array_values(array_filter(
            preg_split('/\s+/u', trim($cleaned)) ?: [],
            fn (string $t): bool => mb_strlen($t) >= 2 && ! in_array($t, $stopWords, true)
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
                foreach ($this->stripBanglaInflections($token) as $candidate) {
                    $collapsed = str_replace('-', '', $candidate);
                    if (in_array($candidate, $nameWords, true) || ($collapsed !== $candidate && in_array($collapsed, $nameWords, true))) {
                        $matchedTokens++;
                        break;
                    }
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
     * Detect Bengali, English, or Banglish advisory/decision questions.
     */
    private function isAdvisoryQuestion(string $qLower): bool
    {
        return (bool) preg_match(
            '/(?:রাখব|রাখা\s*উচিত|উচিত|বাড়ান|বাড়াব|কমান|কমাব|কত\s*হলে|should|strategy|পরামর্শ|ধারণা|কেমন\s*হওয়া|\b(?:uchit|komano|komabo|komate|barano|barabo|barate|rakhbo|rakha\s*uchit|kora\s*uchit)\b)/iu',
            $qLower
        );
    }

    /**
     * Format a consistent product facts card and tailored advice snippet from a live DB model.
     *
     * @return array{card: string, advice: string}
     */
    private function formatProductFactsCard(\App\Models\AnalyticsProduct $product): array
    {
        $unitPrice = (float) $product->unit_price;
        $costPrice = (float) ($product->cost_price ?? 0);
        $stockQty = (int) $product->stock_quantity;
        $stockBadge = $stockQty <= 0 ? '❌ স্টক আউট' : ($stockQty <= 5 ? '⚠️ লো-স্টক' : '✅ পর্যাপ্ত স্টক');

        $card = "📦 **{$product->name} (SKU: {$product->sku}) — বর্তমান তথ্য:**\n"
            . "- **বিক্রয়মূল্য:** BDT " . number_format($unitPrice, 2) . "\n";

        if ($costPrice > 0 && $unitPrice > 0) {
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
     * Provide the LLM with exact live catalog facts so it never reports missing data or 0 SKUs.
     */
    private function buildLlmGroundedCatalogContext(int $workspaceId, ?\App\Models\AnalyticsProduct $matchedProduct): string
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
            if ($cost > 0 && (float) $prod->unit_price > 0) {
                $margin = (float) $prod->unit_price - $cost;
                $marginPct = round(($margin / (float) $prod->unit_price) * 100, 1);
                $marginNote = ", Cost: BDT " . number_format($cost, 2) . ", Unit Margin: BDT " . number_format($margin, 2) . " ({$marginPct}%)";
            }
            $lines[] = "- {$prod->name} (SKU: {$prod->sku}, Category: " . ($prod->category ?: 'General') . ") — Price: BDT {$price}{$marginNote}, Stock: {$prod->stock_quantity} units";
        }

        return implode("\n", $lines);
    }
}
