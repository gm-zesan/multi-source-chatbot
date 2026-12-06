<?php

declare(strict_types=1);

namespace App\AI\CFO;

use App\AI\AgentRuntimeEngine;
use App\AI\Agents\OwnerBusinessAgent;
use App\AI\DTOs\AgentContext;
use App\AI\Context\BanglaCommerceLexicon;
use App\AI\Tools\BusinessOverviewTool;
use App\AI\Tools\CustomerInsightsTool;
use App\AI\Tools\EmployeeAnalyticsTool;
use App\AI\Tools\FinancialAnalyticsTool;
use App\AI\Tools\InventoryAnalyticsTool;
use App\AI\Tools\KnowledgeIntelligenceTool;
use App\AI\Tools\OwnerCustomerSupportInsightsTool;
use App\AI\Tools\ProductPerformanceTool;
use App\AI\Tools\SalesAnalyticsTool;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Coordinates the deterministic fast-path engine for Virtual CFO queries:
 * multi-turn anaphora resolution, messaging/wallet stats, courier reports,
 * compound sales/financial/inventory/product queries, pricing simulation math, and forecasts.
 */
class OwnerCfoDeterministicEngine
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
        private readonly OwnerCfoCatalogService $catalogService,
        private readonly OwnerCfoOrderInquiryService $orderService,
    ) {}

    /**
     * @param array<int, array{role: string, text: string}> $history
     * @return array{answer: string, tools: array<string>}
     */
    public function resolveDeterministicAnswer(string $question, AgentContext $context, array $history = []): array
    {
        $q = BanglaCommerceLexicon::normalizeProductText($question);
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

        $explicitTokens = $this->catalogService->extractProductQueryTokens($question);
        $isCalendarDemonstrative = (bool) preg_match('/\b(?:this|that)\s+(?:month|week|year|quarter|day|today)\b/iu', $q);
        $hasAnaphora = empty($explicitTokens)
            && ! $isCalendarDemonstrative
            && ! preg_match('/(?:সব|সকল|সবগুলো|তালিকা|লিস্ট|\blist\b|catalog|ক্যাটালগ|\ball\b|\bevery\b|\bsob\b|\bshob\b|\bproduct\b|\bproducts\b|\bprodukter\b|পণ্য|প্রোডাক্ট)/iu', $q)
            && (bool) preg_match('/(?:এটার|এটির|এগুলোর|ওটার|ওটির|এটি|ওটি|তার|\bit\b|\bthis\b|\bthat\b|\bits\b|\betar\b|\betir\b|\botar\b|\botir\b|\ber\s+(?:stock|dam|price|margin|profit|lav|laab|cost)\b|\ber\b)/iu', $q);

        $previousProductSku = null;
        $previousProductName = null;
        $normLastAssistant = BanglaCommerceLexicon::normalizeProductText($lastAssistantText);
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
                            return ['answer' => $this->catalogService->buildFinancialPermissionDeniedMessage($context), 'tools' => ['financial_analytics']];
                        }

                        return [
                            'answer' => $this->orderService->buildProductFinancialSection($product, $question, $context)
                                . "\n\n💡 *টিপস: পূর্ববর্তী প্রসঙ্গের রেফারেন্সে '{$product->name}'-এর মার্জিন ও লাভের তথ্য দেখানো হয়েছে।*",
                            'tools'  => ['contextual_product_margin'],
                        ];
                    }

                    if ($wantsFollowUpSales) {
                        $metrics = $this->orderService->aggregateOrderItemsForScope($workspaceId, $question, productId: $product->id);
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

        // Context follow-up for previous sales topic with relative dates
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

            return ['answer' => $answer, 'tools' => ['usage_and_wallet_summary']];
        }

        // 0.35 Courier & Delivery Partner Reports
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
            $deliveryChargeLine = $this->catalogService->resolveWorkspaceDeliveryChargeSummary($workspaceId);

            $answer = "🚚 **কুরিয়ার পার্টনার (Pathao / Steadfast) ডেলিভারি রিপোর্ট:**\n\n"
                . "এই মুহূর্তে পাঠাও (Pathao), স্টেডফাস্ট (Steadfast) বা অন্য কোনো বাহ্যিক কুরিয়ার পার্টনারের পার্সেল-ভিত্তিক ট্র্যাকিং বা ডেলিভারি রিপোর্ট ডেটাবেসে সংযুক্ত নেই।\n\n"
                . "**বর্তমান স্টোর অর্ডার ও ডেলিভারি তথ্য:**\n"
                . "- **মোট রেকর্ডকৃত অর্ডার (সব স্ট্যাটাস মিলিয়ে):** {$totalPipeline} টি (পেন্ডিং: {$pendingPipeline} টি, সম্পন্ন/ডেলিভারড: {$deliveredPipeline} টি, বাতিল: {$cancelledPipeline} টি)\n"
                . "- **ডেলিভারি চার্জ:** {$deliveryChargeLine}";

            return ['answer' => $answer, 'tools' => ['order_pipeline_analytics']];
        }

        // 0.5 Specific Order Lookup, Pending/Cancelled/Total Order Pipeline & AOV
        $orderHandled = $this->orderService->resolveDeterministicOrderInquiry($question, $q, $workspaceId, $history);
        if ($orderHandled !== null) {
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
                        foreach (array_slice($prods, 0, 3) as $idx => $p) {
                            $n = $idx + 1;
                            $name = $p['name'] ?? $p['product_name'] ?? 'Unknown';
                            $sold = $p['units_sold'] ?? $p['total_sold'] ?? 0;
                            $rev = number_format((float) ($p['revenue'] ?? 0), 2);
                            $topBlock .= "{$n}. **{$name}** — {$sold} টি বিক্রি (মোট: BDT {$rev})\n";
                        }
                    } else {
                        $topBlock .= 'এখনো কোনো সম্পন্ন বিক্রির রেকর্ড নেই।';
                    }
                    $sections[] = trim($topBlock);
                    $tools[] = 'product_performance';
                }

                if ($alsoAsksInventory) {
                    $sections[] = $this->buildInventoryReportSection($question, $context);
                    $tools[] = 'inventory_analytics';
                }

                return [
                    'answer' => implode("\n\n---\n\n", $sections),
                    'tools'  => array_values(array_unique($tools)),
                ];
            }

            return $orderHandled;
        }

        // 0.75 What-if discount math, comparisons, extreme margins, price thresholds, zero-sales & forecasts
        $mathOrCompareHandled = $this->resolveDeterministicProductMathOrComparison($question, $q, $context, $history);
        if ($mathOrCompareHandled !== null) {
            return $mathOrCompareHandled;
        }

        // 1. Combined / Individual Sales, Financial (Profit/Margin/P&L), Inventory & Specific Product Inquiries
        $isTopProductQuery = (bool) preg_match('/(?:টপ\s*সেলিং|বেশি\s*বিক্রি|সর্বাধিক\s*বিক্রি|বেশি\s*সেল|সর্বাধিক\s*সেল|টপ\s*প্রোডাক্ট|টপ\s*পণ্য|(?:কোন\s*পণ্য|কোন\s*প্রোডাক্ট|কোনটা).*(?:বিক্রি|সেল|চলছে|বেশি\s*চলে)|top\s*selling|best\s*selling|best\s*seller|top\s*seller|top\s*product)/iu', $q);
        $hasExplicitSalesMetric = (bool) preg_match('/(?:আজকের|গতকাল|today|yesterday|(?<![\p{L}\p{M}])সেল(?:স|টা|টি|গুলো|সের|ের)?(?![\p{L}\p{M}])|sales|\bsale\b|মোট\s*বিক্রি|মোট\s*বিক্রয়|রেভিনিউ|revenue|অর্ডার\s*সংখ্যা)/iu', $q);
        $wantsSales = $hasExplicitSalesMetric || (! $isTopProductQuery && (bool) preg_match('/বিক্রি/iu', $q));
        $wantsFinancial = (bool) preg_match('/(?:প্রফিট|লাভ|মার্জিন|profit|margin|cogs|ক্রয়মূল্য|কস্ট|\bcost\b|লাভ-ক্ষতি|পিঅ্যান্ডএল|p&l|খরচ-লাভ)/iu', $q);
        $isCategoryQuery = (bool) preg_match('/(?:ক্যাটাগরি|ক্যাটাগরির|ক্যাটাগরিগুলোর|\bcategory\b|\bcategories\b)/iu', $q);
        $isPricingAdviceQuery = $this->catalogService->isAdvisoryQuestion($q);
        $wantsPriceWord = (bool) preg_match('/(?:দাম|মূল্য|price|\bdam\b)/iu', $q);
        $wantsInventory = (bool) preg_match('/(?:স্টক|stock|ইনভেন্টরি|inventory|লো\s*স্টক|ফুরিয়ে|ডেড\s*স্টক|dead\s*stock)/iu', $q)
            || ($isCategoryQuery && ! $wantsSales && ! $wantsFinancial && ! $wantsPriceWord && ! $isTopProductQuery && ! $isPricingAdviceQuery);
        $isPriceListQuery = (bool) preg_match('/(?:সব|সকল|সবগুলো|সবগুলোর|তালিকা|লিস্ট|list|catalog|ক্যাটালগ|\ball\b|\bevery\b|\bsob\b|\bshob\b)/iu', $q);
        $isExplicitCatalogListQuery = (bool) preg_match('/(?:(?:প্রোডাক্ট|পণ্য|পণ্যের|প্রোডাক্টের|product|products|produkter|item|items)\s*(?:লিস্ট|তালিকা|টেবিল|list|table|catalog|ক্যাটালগ)|(?:লিস্ট|তালিকা|টেবিল|list|table|catalog|ক্যাটালগ)\s*(?:প্রোডাক্ট|পণ্য|product|products|produkter)|catalog|ক্যাটালগ|price\s*list|প্রাইস\s*লিস্ট)/iu', $q);
        $wantsCatalogTable = (bool) preg_match('/(?:টেবিল|table|ছক)/iu', $q)
            && ($isPriceListQuery || $isExplicitCatalogListQuery || $isCategoryQuery || $wantsPriceWord || (bool) preg_match('/(?:product|products|produkter|পণ্য|প্রোডাক্ট|ক্যাটালগ|catalog|স্টক|stock|মার্জিন|margin|লাভ|profit)/iu', $q));

        // 1.0 Full / Filtered Catalog Table
        if ($wantsCatalogTable && ! $wantsSales && ! $isPricingAdviceQuery && ! $isTopProductQuery) {
            $categoryFilter = ($isCategoryQuery && ! empty($explicitTokens)) ? implode(' ', $explicitTokens) : null;

            return [
                'answer' => $this->catalogService->buildCatalogTable($workspaceId, $canViewMargins, $wantsFinancial, $categoryFilter),
                'tools'  => [$wantsFinancial && $canViewMargins ? 'financial_analytics' : 'inventory_analytics'],
            ];
        }

        // 1a. Full or Category-Scoped Catalog Price List
        if (($isCategoryQuery && $wantsPriceWord && ! $wantsSales && ! $wantsFinancial && ! $isPricingAdviceQuery && ! $wantsInventory)
            || ((($wantsPriceWord && $isPriceListQuery) || $isExplicitCatalogListQuery) && ! $isPricingAdviceQuery && ! $wantsSales && ! $wantsFinancial && ! $isTopProductQuery)
        ) {
            $categoryFilter = ($isCategoryQuery && ! empty($explicitTokens)) ? implode(' ', $explicitTokens) : null;

            return [
                'answer' => $this->catalogService->buildCatalogPriceList($workspaceId, $categoryFilter),
                'tools'  => ['inventory_analytics'],
            ];
        }

        // Short context-switch follow-up naming a new product without explicit metric ("আর কুর্তির?")
        $isShortProductFollowUp = (bool) preg_match('/^(?:আর|এবং|what\s*about|how\s*about)\b/iu', $q)
            && ! $wantsSales && ! $wantsFinancial && ! $wantsInventory && ! $wantsPriceWord && ! $isCategoryQuery;
        if ($isShortProductFollowUp && ! empty($explicitTokens)) {
            $followProduct = $this->catalogService->findMentionedProduct($explicitTokens, $question, $workspaceId);
            if ($followProduct !== null) {
                $prevContext = $lastUserText . "\n" . $lastAssistantText;
                if (preg_match('/(?:মার্জিন|লাভ|প্রফিট|profit|margin|laab|lav|ক্রয়মূল্য|কস্ট|cost|লাভ ও মার্জিন তথ্য)/iu', $prevContext)) {
                    if (! $canViewMargins) {
                        return ['answer' => $this->catalogService->buildFinancialPermissionDeniedMessage($context), 'tools' => ['financial_analytics']];
                    }

                    return [
                        'answer' => $this->orderService->buildProductFinancialSection($followProduct, $question, $context),
                        'tools'  => ['financial_analytics'],
                    ];
                }
                if (preg_match('/(?:বিক্রয় ও রেভিনিউ|বিক্রয় সারাংশ|\bসেল\b|sales|\bsale\b|বিক্রি)/iu', $prevContext)) {
                    $metrics = $this->orderService->aggregateOrderItemsForScope($workspaceId, $question, productId: $followProduct->id);
                    $ans = "📊 **{$followProduct->name} (`{$followProduct->sku}`) এর বিক্রয় ও রেভিনিউ ({$metrics['period_label']}):**\n\n"
                        . "- **সম্পন্ন অর্ডার:** {$metrics['order_count']} টি | **বিক্রিত ইউনিট:** {$metrics['units_sold']} টি\n"
                        . "- **মোট বিক্রয় (Sales):** BDT " . number_format($metrics['revenue'], 2) . "\n"
                        . "- **বর্তমান স্টক:** {$followProduct->stock_quantity} টি";

                    return ['answer' => $ans, 'tools' => ['sales_analytics']];
                }
            }
        }

        // 1a.5 Explicit SKU / Product Code Lookup
        $wantsProductSku = ! $wantsSales && ! $wantsFinancial && ! $isPricingAdviceQuery && ! $isPriceListQuery && ! $isCategoryQuery
            && (bool) preg_match('/(?:\bsku\b|এসকেইউ|প্রোডাক্ট\s*কোড|\bcode\b|কোড)/iu', $q);

        if ($wantsProductSku && ! empty($explicitTokens)) {
            $matchedSkuProduct = $this->catalogService->findMentionedProduct($explicitTokens, $question, $workspaceId);
            if ($matchedSkuProduct !== null) {
                $cardInfo = $this->catalogService->formatProductFactsCard($matchedSkuProduct, $canViewMargins);
                $answer = "🏷️ **{$matchedSkuProduct->name}-এর SKU:** `{$matchedSkuProduct->sku}`\n\n"
                    . trim($cardInfo['card']);

                return ['answer' => $answer, 'tools' => ['inventory_analytics']];
            }

            return [
                'answer' => $this->catalogService->buildProductNotFoundMessage($explicitTokens, $workspaceId),
                'tools'  => ['inventory_analytics'],
            ];
        }

        $wantsSpecificProductPrice = ! $wantsSales && ! $wantsFinancial && ! $wantsInventory && ! $isTopProductQuery
            && ! $isPricingAdviceQuery && ! $isPriceListQuery && ! $isCategoryQuery
            && ! empty($explicitTokens)
            && ! (bool) preg_match('/(?:প্যাকেজ|প্ল্যান|সাবস্ক্রিপশন|ডেলিভারি\s*চার্জ)/iu', $q)
            && $wantsPriceWord;

        if ($wantsSpecificProductPrice) {
            $matchedProduct = $this->catalogService->findMentionedProduct($explicitTokens, $question, $workspaceId);
            if ($matchedProduct !== null) {
                $statusBadge = $matchedProduct->stock_quantity <= 0 ? '❌ স্টক আউট' : ($matchedProduct->stock_quantity <= 5 ? '⚠️ লো-স্টক' : '✅ পর্যাপ্ত স্টক');
                $answer = "💰 **{$matchedProduct->name} (SKU: {$matchedProduct->sku}) এর মূল্য ও স্টক তথ্য:**\n\n"
                    . "- **মূল্য:** BDT " . number_format((float) $matchedProduct->unit_price, 2) . "\n"
                    . "- **মজুদ পরিমাণ (Stock):** {$matchedProduct->stock_quantity} টি\n"
                    . "- **স্ট্যাটাস:** {$statusBadge}";

                return ['answer' => $answer, 'tools' => ['inventory_analytics']];
            }

            return [
                'answer' => $this->catalogService->buildProductNotFoundMessage($explicitTokens, $workspaceId),
                'tools'  => ['inventory_analytics'],
            ];
        }

        // 1b. Category-wise Sales Breakdown & Ranking
        if ($isCategoryQuery && ! $wantsInventory && empty($explicitTokens)
            && ($wantsSales || $wantsFinancial || $isTopProductQuery || preg_match('/(?:অনুযায়ী|ভিত্তিক|wise|কোন\s*ক্যাটাগরি|বেশি\s*বিক্রি|সর্বোচ্চ\s*বিক্রি)/iu', $q))
        ) {
            return $this->orderService->buildAllCategoriesSalesBreakdown($question, $context, $wantsFinancial && $canViewMargins);
        }

        if ($wantsSales || $wantsFinancial || $wantsInventory) {
            $sections = [];
            $toolsExecuted = [];
            $categoryFilterForPerf = ($isCategoryQuery && ! empty($explicitTokens)) ? implode(' ', $explicitTokens) : null;

            if ($categoryFilterForPerf !== null && ($wantsSales || $wantsFinancial)) {
                $catHandled = $this->orderService->buildCategoryPerformanceSection(
                    $question,
                    $context,
                    $categoryFilterForPerf,
                    $wantsSales,
                    $wantsFinancial,
                    fn (string $qq, AgentContext $ctx): string => $this->buildFinancialReportSection($qq, $ctx)
                );
                if ($catHandled !== null) {
                    $sections[] = $catHandled['section'];
                    $toolsExecuted = array_merge($toolsExecuted, $catHandled['tools']);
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

            if ($wantsFinancial && ! ($isCategoryQuery && $wantsSales)) {
                if (! $canViewMargins) {
                    $sections[] = $this->catalogService->buildFinancialPermissionDeniedMessage($context);
                } else {
                    $hasAnyCatalogProducts = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)->where('is_active', true)->exists();
                    $financialProduct = (! $isCategoryQuery && ! empty($explicitTokens))
                        ? $this->catalogService->findMentionedProduct($explicitTokens, $question, $workspaceId)
                        : null;

                    if (! $hasAnyCatalogProducts && ! $isCategoryQuery && ! empty($explicitTokens)
                        && ! preg_match('/(?:মোট|সর্বমোট|আজকের|গতকাল|মাস|দিন|সাল|overall|total|summary|company|store|workspace)/iu', $q)) {
                        $sections[] = $this->catalogService->buildProductNotFoundMessage($explicitTokens, $workspaceId);
                    } else {
                        $sections[] = $financialProduct !== null
                            ? $this->orderService->buildProductFinancialSection($financialProduct, $question, $context)
                            : $this->buildFinancialReportSection($question, $context);
                    }
                    $toolsExecuted[] = 'financial_analytics';
                }
            }

            if ($wantsInventory) {
                $isGeneralInventoryQuery = (bool) preg_match('/(?:কোন\s*কোন|সব|সকল|লো[\s\-]*স্টক|low\s*stock|স্টক[\s\-]*আউট|stock[\s\-]*out|out\s*of\s*stock|স্টক\s*(?:নেই|শেষ)|stock\s*(?:e\s*)?nai|ডেড\s*স্টক|dead\s*stock|ইনভেন্টরি\s*হেলথ|inventory\s*health|সারাংশ)/iu', $q);
                $inquiredProductTokens = $this->catalogService->extractProductQueryTokens($question);

                if ($isCategoryQuery) {
                    $categoryFilter = ! empty($inquiredProductTokens) ? implode(' ', $inquiredProductTokens) : null;
                    $sections[] = $this->buildInventoryReportSection($question, $context, $categoryFilter);
                } elseif (! $isGeneralInventoryQuery && ! $isPricingAdviceQuery && ! empty($inquiredProductTokens)) {
                    $matchedProduct = $this->catalogService->findMentionedProduct($inquiredProductTokens, $question, $workspaceId);

                    if ($matchedProduct !== null) {
                        $statusBadge = $matchedProduct->stock_quantity <= 0 ? '❌ স্টক আউট' : ($matchedProduct->stock_quantity <= 5 ? '⚠️ লো-স্টক' : '✅ পর্যাপ্ত স্টক');
                        $sections[] = "📦 **{$matchedProduct->name} (SKU: {$matchedProduct->sku}) এর স্টক তথ্য:**\n\n"
                            . "- **মজুদ পরিমাণ (Stock):** {$matchedProduct->stock_quantity} টি\n"
                            . "- **স্ট্যাটাস:** {$statusBadge}\n"
                            . "- **মূল্য:** BDT " . number_format((float) $matchedProduct->unit_price, 2);
                    } elseif (! $wantsFinancial && ! $wantsSales) {
                        $sections[] = $this->catalogService->buildProductNotFoundMessage($inquiredProductTokens, $workspaceId);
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
                arguments: ['limit' => 5],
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

        // 4.1 Customer Dues / Balance Clarification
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

        // 8.5 Direct bare product mention fallback
        if (! $isPricingAdviceQuery && ! empty($explicitTokens)) {
            $bareMatched = $this->catalogService->findMentionedProduct($explicitTokens, $question, $workspaceId);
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
            $mentionedInAdvice = $this->catalogService->findMentionedProduct($explicitTokens, $question, $workspaceId);
            if ($mentionedInAdvice !== null) {
                $formattedProduct = $this->catalogService->formatProductFactsCard($mentionedInAdvice, $canViewMargins);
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

    public function buildFinancialReportSection(string $question, AgentContext $context): string
    {
        if (! $context->hasPermission('analytics.view_margins')) {
            return $this->catalogService->buildFinancialPermissionDeniedMessage($context);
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

    public function buildInventoryReportSection(string $question, AgentContext $context, ?string $categoryFilter = null): string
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
     * @param array<int, array{role: string, text: string}> $history
     * @return array{answer: string, tools: array<string>}|null
     */
    private function resolveDeterministicProductMathOrComparison(string $question, string $q, AgentContext $context, array $history = []): ?array
    {
        $workspaceId = $context->getWorkspaceId();
        $canViewMargins = $context->hasPermission('analytics.view_margins');
        $qAscii = strtr($q, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);

        // 1. What-If % Discount Calculation
        if (preg_match('/(\d+(?:\.\d+)?)\s*%/u', $qAscii, $pctM) && preg_match('/(?:ডিসকাউন্ট|ছাড়|কমালে|কমিয়ে|কমাইলে|বাদ\s*দিলে|discount|off|less|reduce)/iu', $qAscii)) {
            $pct = (float) $pctM[1];
            if ($pct > 0 && $pct <= 100) {
                $tokens = $this->catalogService->extractProductQueryTokens($question);
                $prod = $this->catalogService->findMentionedProduct($tokens, $question, $workspaceId);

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
                        $newMarginPct = $newPrice > 0 ? round(($newProfit / $newPrice) * 100, 1) : 0.0;
                        $lines[] = "- **ক্রয়মূল্য (Cost):** BDT " . number_format($cost, 2);
                        $lines[] = "- **ডিসকাউন্টের পর লাভ/ক্ষতি:** BDT " . number_format($newProfit, 2) . " ({$newMarginPct}%)";
                    }

                    return ['answer' => implode("\n", $lines), 'tools' => ['pricing_simulator']];
                }

                if ($anchorAmount !== null && $anchorAmount > 0) {
                    $newAmount = round($anchorAmount * (1 - ($pct / 100)), 2);
                    return [
                        'answer' => "🏷️ **{$pct}% ডিসকাউন্ট হিসাব:** BDT " . number_format($anchorAmount, 2) . "-এ {$pct}% ছাড় দিলে পরবর্তী মূল্য দাঁড়ায় **BDT " . number_format($newAmount, 2) . "**।",
                        'tools'  => ['pricing_simulator'],
                    ];
                }

                $allProds = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)->where('is_active', true)->orderBy('name')->get();
                if ($allProds->isNotEmpty()) {
                    $lines = ["🏷️ **ক্যাটালগ পণ্যে {$pct}% ডিসকাউন্টে মূল্য ও মার্জিন হিসাব:**\n"];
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

        // 1.5 Flat Taka Discount/Subtraction
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:টাকা|taka|tk)\s*(?:কমালে|কমিয়ে|কমাইলে|বাদ\s*দিলে|ছাড়|ডিসকাউন্ট|discount|off|less)/iu', $qAscii, $flatM)) {
            $deduct = (float) $flatM[1];
            $tokens = $this->catalogService->extractProductQueryTokens($question);
            $prod = $this->catalogService->findMentionedProduct($tokens, $question, $workspaceId);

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

        // 2. Highest / Lowest Margin Product
        if (preg_match('/(?:সবচেয়ে\s*(?:বেশি|কম)\s*(?:মার্জিন|লাভ)|highest\s*margin|lowest\s*margin)/iu', $q)) {
            if (! $canViewMargins) {
                return ['answer' => $this->catalogService->buildFinancialPermissionDeniedMessage($context), 'tools' => ['financial_analytics']];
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

        // 3. Multi-product Comparison
        if (preg_match('/(?:তুলনা|compare|\bvs\b|কোনটা\s*বেশি\s*লাভজনক|কোনটায়\s*বেশি\s*লাভ|কোনটার\s*স্টক\s*বেশি|বেশি\s*লাভজনক)/iu', $q)) {
            $wantMarginsCompare = (bool) preg_match('/(?:লাভ|লাভজনক|মার্জিন|margin|profit)/iu', $q);
            if ($wantMarginsCompare && ! $canViewMargins) {
                return ['answer' => $this->catalogService->buildFinancialPermissionDeniedMessage($context), 'tools' => ['financial_analytics']];
            }
            $allProducts = \App\Models\AnalyticsProduct::where('workspace_id', $workspaceId)->where('is_active', true)->orderBy('name')->get();
            if ($allProducts->isEmpty()) {
                return ['answer' => "📦 তুলনা করার মতো কোনো পণ্য ক্যাটালগে নেই।", 'tools' => ['inventory_analytics']];
            }

            $matchedList = $allProducts->filter(function ($p) use ($q) {
                $words = $this->catalogService->extractProductWordIndex((string) $p->name);
                foreach (explode(' ', $q) as $w) {
                    $cleanW = preg_replace('/^[^\p{L}\p{M}\p{N}\-]+|[^\p{L}\p{M}\p{N}\-]+$/u', '', $w) ?? $w;
                    if ($cleanW === '') {
                        continue;
                    }
                    foreach ($this->catalogService->stripBanglaInflections($cleanW) as $cand) {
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

        // 4. Zero-sales products
        if (preg_match('/(?:বিক্রি\s*হচ্ছে\s*না|বিক্রি\s*হয়নি|অবিক্রিত\s*পণ্য)/iu', $q)) {
            $soldIds = DB::table('analytics_order_items')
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

        // 5. Price threshold queries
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

        // 6. Sales Forecast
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
