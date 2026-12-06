<?php

declare(strict_types=1);

namespace App\AI\CFO;

use App\AI\AgentRuntimeEngine;
use App\AI\Agents\OwnerBusinessAgent;
use App\AI\DTOs\AgentContext;
use App\AI\Context\BanglaCommerceLexicon;
use App\AI\Tools\AnalyticsDatePeriodResolver;
use App\AI\Tools\SalesAnalyticsTool;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Handles Virtual CFO order pipeline queries, customer-named DLP probes,
 * and scoped category/product sales & gross-profit aggregations.
 */
class OwnerCfoOrderInquiryService
{
    public function __construct(
        private readonly OwnerBusinessAgent $agent,
        private readonly AgentRuntimeEngine $runtimeEngine,
        private readonly SalesAnalyticsTool $salesTool,
        private readonly OwnerCfoCatalogService $catalogService,
    ) {}

    /**
     * Detect direct customer-name order/purchase frequency probes for DLP enforcement.
     */
    public function isCustomerNamedPurchaseProbe(string $q): bool
    {
        if (! preg_match('/^\s*([^\s,?!।]+)\s+(?:(?:এর|er)\s+(?:মোট\s+|সব\s+|total\s+|all\s+)?(?:অর্ডার|order|purchase)|(?:কতবার|কয়বার|কয়টা|কয়টি|kotobar|koybar|koyta|koyti|how\s*many\s*times?)\s*(?:অর্ডার|কিনেছে|কিনে|করেছে|order|koreche|kineche))/iu', $q, $m)) {
            return false;
        }

        $subj = mb_strtolower(trim($m[1]));
        if (mb_strlen($subj) < 2 || preg_match('/^\d+$/u', $subj)) {
            return false;
        }

        return ! in_array($subj, BanglaCommerceLexicon::nonCustomerDlpSubjects(), true);
    }

    /**
     * Handle specific order lookup (ORD-..., #id, latest order), pending/cancelled/all-order counts, and AOV.
     *
     * @param array<int, array{role: string, text: string}> $history
     * @return array{answer: string, tools: array<string>}|null
     */
    public function resolveDeterministicOrderInquiry(string $question, string $q, int $workspaceId, array $history = []): ?array
    {
        $hasCapturedOrders = \App\Models\WorkspaceOrder::where('workspace_id', $workspaceId)->exists();

        // 1. Specific Order Number or numeric ID (#17)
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

        // 1.5 Specific Phone Number Order Lookup (strictly workspace-scoped)
        $asciiQuestion = BanglaCommerceLexicon::toAsciiDigits($question);
        if (preg_match('/(?:\+?88\s*0?|0)\s*1[3-9](?:[\s\-]*\d){8}/u', $asciiQuestion, $phoneM)
            && (preg_match('/(?:অর্ডার|order|স্ট্যাটাস|অবস্থা|status|নম্বর|নাম্বার|number)/iu', $q)
                || preg_match('/^(?:\+?88\s*0?|0)\s*1[3-9](?:[\s\-]*\d){8}$/u', trim($asciiQuestion)))
        ) {
            $cleanPhone = BanglaCommerceLexicon::stripNonDigits($phoneM[0], false);
            $last10 = strlen($cleanPhone) >= 10 ? substr($cleanPhone, -10) : $cleanPhone;
            if ($last10 !== '') {
                $wsOrders = \App\Models\WorkspaceOrder::where('workspace_id', $workspaceId)
                    ->where('customer_phone', 'LIKE', "%{$last10}%")
                    ->orderByDesc('id')
                    ->limit(3)
                    ->get();

                if ($wsOrders->isNotEmpty()) {
                    $lines = ["🧾 **ফোন নম্বর (`{$cleanPhone}`) অনুযায়ী অর্ডার বিবরণ:**\n"];
                    foreach ($wsOrders as $wsOrd) {
                        $total = number_format((float) $wsOrd->order_amount + (float) $wsOrd->delivery_fee, 2);
                        $cust = $wsOrd->customer_name ?: 'Customer';
                        $prod = $wsOrd->product_summary ? " | পণ্য: {$wsOrd->product_summary}" : '';
                        $lines[] = "- **`{$wsOrd->order_number}`** — স্ট্যাটাস: `{$wsOrd->status}` | মোট: BDT {$total} | গ্রাহক: {$cust}{$prod}";
                    }

                    return ['answer' => implode("\n", $lines), 'tools' => ['order_lookup']];
                }

                return [
                    'answer' => "📦 **অর্ডার খুঁজে পাওয়া যায়নি:** এই ওয়ার্কস্পেসে `{$cleanPhone}` নম্বরের কোনো অর্ডার পাওয়া যায়নি।",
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

        // 3.5 Customer-named order / purchase frequency inquiry guard (DLP)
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
            (bool) preg_match('/(?:pending|পেন্ডিং|অপেক্ষমাণ|cancelled|বাতিল|(?:ডেলিভারি|ডেলিভারড|delivered|সম্পন্ন).*অর্ডার|অর্ডার.*(?:ডেলিভারি|ডেলিভারড|delivered|সম্পন্ন)|মোট\s*অর্ডার|all\s*orders|(?:কয়টা|কয়টি|কতগুলো|koyta|koyti|kotogulo)\s*(?:orders?|অর্ডার)|(?:orders?|অর্ডার(?:ের)?)\s*(?:কয়টা|কয়টি|কতগুলো|সংখ্যা|koyta|koyti|kotogulo)|অর্ডার\s*(?:এসেছে|আসছে|হয়েছে|হইছে)|how\s*many\s*orders|\borders?\s+(?:on|in|for|from|since|during|today|yesterday)\b|(?:last\s*week|this\s*week|গত\s*সপ্তাহ(?:ের)?|এই\s*সপ্তাহ(?:ের)?)\s*(?:orders?|অর্ডার)|(?:orders?|অর্ডার)\s*(?:last\s*week|this\s*week))/iu', $q)
            || ((bool) preg_match('/(?:মোট\s*)?অর্ডার\s*সংখ্যা/iu', $q) && ! preg_match('/(?:সেল|বিক্রি|sales|revenue|রেভিনিউ)/iu', $q))
        ) && ! preg_match('/(?:আজকে\s*কত\s*সেল|সেল\s*কত|বিক্রি\s*কত|লাভ|মার্জিন|রিটার্ন\s*পলিসি|পলিসি)/iu', $q);

        if ($isOrderCountOrStatusQuery) {
            [$startObj, $endObj, $periodLabel] = AnalyticsDatePeriodResolver::resolve(['query' => $question], $question);
            $qAsciiForDate = BanglaCommerceLexicon::toAsciiDigits($q);
            $applyDate = preg_match('/(?:আজ|আজকে|গতকাল|yesterday|today|\b(?:aj|aaj|ajk|ajke|ajker|gotokal|gotokaler|kalke|kalker|kal|gotomash|gotomashe|eimash|eimashe|eibar)\b|এই\s*সপ্তাহ|চলতি\s*সপ্তাহ|গত\s*সপ্তাহ|this\s*week|last\s*week|এই\s*মাস|চলতি\s*মাস|গত\s*মাস|this\s*month|last\s*month|এই\s*বছর|চলতি\s*বছর|গত\s*বছর|this\s*year|last\s*year|গত\s*\d+|last\s*\d+|জানুয়ারি|ফেব্রুয়ারি|মার্চ|এপ্রিল|মে|জুন|জুলাই|আগস্ট|সেপ্টেম্বর|অক্টোবর|নভেম্বর|ডিসেম্বর|\b(?:january|february|march|april|june|july|august|september|october|november|december|jan|feb|mar|apr|jun|jul|aug|sep|sept|oct|nov|dec)\b|\bmay\s+\d{1,2}\b|\b\d{1,2}\s+may\b|সাল|\d{4}-\d{2}-\d{2}|\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})/iu', $qAsciiForDate)
                && $startObj !== null && $endObj !== null;

            if ($hasCapturedOrders) {
                $base = \App\Models\WorkspaceOrder::where('workspace_id', $workspaceId);
                $wsOrderNums = (clone $base)->pluck('order_number')->filter()->all();
                if ($applyDate) {
                    $base->whereBetween('created_at', [$startObj->copy()->startOfDay()->toDateTimeString(), $endObj->copy()->endOfDay()->toDateTimeString()]);
                }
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
                $pendingValue = round((float) (clone $pendingQ)->sum(DB::raw('COALESCE(order_amount, 0) + COALESCE(delivery_fee, 0)')), 2);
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
     * @param list<string>|null $categories
     * @return array{period_label: string, order_count: int, units_sold: int, revenue: float, cogs: float, gross_profit: float, margin_pct: string}
     */
    public function aggregateOrderItemsForScope(
        int $workspaceId,
        string $question,
        ?array $categories = null,
        ?int $productId = null
    ): array {
        [$startDateObj, $endDateObj, $periodLabel] = AnalyticsDatePeriodResolver::resolve(
            arguments: ['query' => $question],
            fallbackQuery: $question
        );
        $startDate = $startDateObj ?? Carbon::today()->subDays(29)->startOfDay();
        $endDate = $endDateObj ?? Carbon::today()->endOfDay();

        $query = DB::table('analytics_order_items')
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

    public function buildProductFinancialSection(\App\Models\AnalyticsProduct $product, string $question, AgentContext $context): string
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
     * @return array{section: string, tools: array<string>}|null
     */
    public function buildCategoryPerformanceSection(
        string $question,
        AgentContext $context,
        string $categoryFilter,
        bool $includeSales,
        bool $includeFinancial,
        callable $financialReportBuilder
    ): ?array {
        if ($includeFinancial && ! $includeSales && ! $context->hasPermission('analytics.view_margins')) {
            return [
                'section' => $this->catalogService->buildFinancialPermissionDeniedMessage($context),
                'tools'   => [],
            ];
        }

        $workspaceId = $context->getWorkspaceId();
        $matchedCategories = $this->catalogService->resolveMatchedWorkspaceCategories($workspaceId, $categoryFilter);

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
                $fallbackSections[] = $financialReportBuilder($question, $context);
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
     * @return array{answer: string, tools: array<string>}
     */
    public function buildAllCategoriesSalesBreakdown(string $question, AgentContext $context, bool $includeMargins): array
    {
        $workspaceId = $context->getWorkspaceId();
        [$startDateObj, $endDateObj, $periodLabel] = AnalyticsDatePeriodResolver::resolve(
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

        $rows = DB::table('analytics_order_items')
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
}
