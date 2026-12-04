<?php

declare(strict_types=1);

namespace App\AI\Tools;

use App\Models\AnalyticsProduct;
use App\Models\StructuredRecord;
use App\AI\DTOs\AgentContext;
use App\AI\DTOs\ToolResult;
use App\AI\Exceptions\AgentExecutionTimeoutException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Stringable;

/**
 * InventoryAnalyticsTool (inventory_analytics).
 *
 * Governed inventory and stock tracking tool.
 * Evaluates warehouse stock levels, low-stock alerts, out-of-stock items,
 * and inventory commercial valuation across ingested structured records and catalog items.
 */
class InventoryAnalyticsTool extends AbstractGovernedTool
{
    public function name(): string
    {
        return 'inventory_analytics';
    }

    public function description(): Stringable|string
    {
        return 'Reports on warehouse inventory stock levels, identifying out-of-stock items, low-stock warnings, SKU counts, and total inventory commercial valuation.';
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function getRequiredPermissions(): array
    {
        return [];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'low_stock_threshold' => $schema->integer()
                ->description('Threshold quantity below which a product is considered low stock. Defaults to 10.'),
            'category' => $schema->string()
                ->description('Optional product category to filter inventory records.'),
            'limit' => $schema->integer()
                ->description('Maximum number of items to return in the detailed list (1-50). Defaults to 20.'),
        ];
    }

    public function execute(array $arguments, AgentContext $context): ToolResult
    {
        // 1. SLA Deadline Guard
        $remaining = $context->getRemainingSeconds();
        if ($remaining < 0.5) {
            throw new AgentExecutionTimeoutException(
                message: "Tool [{$this->name()}] execution aborted: remaining SLA budget ({$remaining}s) is below 0.5s threshold.",
                timeoutSeconds: $context->timeoutSeconds,
                elapsedSeconds: $context->timeoutSeconds - $remaining,
            );
        }

        $workspaceId = $context->getWorkspaceId();
        $threshold = max(1, (int) ($arguments['low_stock_threshold'] ?? 10));
        $category = !empty($arguments['category']) ? trim((string) $arguments['category']) : null;
        $limit = min(max(1, (int) ($arguments['limit'] ?? 20)), 50);

        // 2. Query Ingested Structured Inventory Records (only from active, non-deleted documents)
        $recordsQuery = StructuredRecord::where('workspace_id', $workspaceId)
            ->whereNotNull('canonical_quantity')
            ->where(function ($q) {
                $q->whereNull('document_id')
                    ->orWhereNotExists(function ($sub) {
                        $sub->select(DB::raw(1))
                            ->from('knowledge_documents')
                            ->whereColumn('knowledge_documents.id', 'structured_records.document_id')
                            ->where(function ($docQ) {
                                $docQ->whereNotNull('knowledge_documents.deleted_at')
                                    ->orWhere('knowledge_documents.is_active', false);
                            });
                    });
            });

        if ($category !== null && $category !== '') {
            $recordsQuery->where('canonical_category', $category);
        }

        $hasStructuredRecords = (clone $recordsQuery)->exists();

        if ($hasStructuredRecords) {
            return $this->aggregateFromStructuredRecords($recordsQuery, $threshold, $limit, $context);
        }

        // 3. Fallback to Live Analytics Products Catalog
        return $this->fallbackToProductCatalog($workspaceId, $category, $threshold, $limit, $context);
    }

    /**
     * Aggregate inventory metrics from ingested StructuredRecord dataset.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     */
    private function aggregateFromStructuredRecords(
        $query,
        int $threshold,
        int $limit,
        AgentContext $context
    ): ToolResult {
        $totalSkus = (int) (clone $query)->count();
        $totalStockUnits = (float) (clone $query)->sum('canonical_quantity');

        $outOfStockCount = (int) (clone $query)->where('canonical_quantity', '<=', 0)->count();
        $lowStockCount = (int) (clone $query)
            ->where('canonical_quantity', '>', 0)
            ->where('canonical_quantity', '<=', $threshold)
            ->count();

        // Inventory valuation = sum(quantity * amount/cost)
        $inventoryValuation = round((float) (clone $query)->sum(DB::raw('canonical_quantity * COALESCE(canonical_amount, 0)')), 2);

        $items = (clone $query)
            ->orderBy('canonical_quantity', 'asc')
            ->limit($limit)
            ->get()
            ->map(function (StructuredRecord $rec) use ($threshold) {
                $qty = (float) ($rec->canonical_quantity ?? 0);
                $unitCost = (float) ($rec->canonical_amount ?? 0);
                $status = $qty <= 0 ? 'out_of_stock' : ($qty <= $threshold ? 'low_stock' : 'in_stock');

                return [
                    'sku'                 => $rec->record_identifier,
                    'name'                => $rec->canonical_entity_name,
                    'category'            => $rec->canonical_category,
                    'quantity_available'  => $qty,
                    'stock_status'        => $status,
                    // Sensitive financial valuation fields (subject to policy projection)
                    'unit_cost'           => $unitCost,
                    'inventory_cost'      => round($qty * $unitCost, 2),
                ];
            })
            ->all();

        return ToolResult::success([
            'source'                     => 'structured_inventory_records',
            'total_skus'                 => $totalSkus,
            'total_stock_units'          => $totalStockUnits,
            'low_stock_threshold'        => $threshold,
            'low_stock_count'            => $lowStockCount,
            'out_of_stock_count'         => $outOfStockCount,
            // Sensitive financial cost field (scrubbed automatically by policy if unauthorized)
            'total_inventory_cost'       => $inventoryValuation,
            'items'                      => $items,
        ], [
            'execution_time_ms' => $context->getElapsedMs(),
            'tool_name'         => $this->name(),
        ]);
    }

    /**
     * Evaluate live product catalog inventory, stock-outs, low-stock alerts, and dead stock.
     */
    private function fallbackToProductCatalog(
        int $workspaceId,
        ?string $category,
        int $threshold,
        int $limit,
        AgentContext $context
    ): ToolResult {
        $catalogQuery = AnalyticsProduct::where('workspace_id', $workspaceId)
            ->where('is_active', true)
            ->whereNull('deleted_at');

        $products = null;
        $categoryFilterApplied = false;
        $categoryFilterUnmatched = null;
        if ($category !== null && $category !== '') {
            $escapedCategory = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $category);
            $filtered = (clone $catalogQuery)
                ->where(function ($q) use ($category, $escapedCategory) {
                    $q->where('category', $category)
                        ->orWhere('category', 'like', "%{$escapedCategory}%");
                })
                ->orderBy('stock_quantity', 'asc')
                ->get();

            if ($filtered->isNotEmpty()) {
                $products = $filtered;
                $categoryFilterApplied = true;
            } else {
                $categoryFilterUnmatched = $category;
            }
        }

        if ($products === null) {
            $products = (clone $catalogQuery)->orderBy('stock_quantity', 'asc')->get();
        }
        $skuCount = $products->count();

        if ($skuCount === 0) {
            return ToolResult::success([
                'source'                    => 'catalog_metadata_only',
                'status'                    => 'no_inventory_data_ingested',
                'catalog_sku_count'         => 0,
                'message'                   => 'No active products or inventory spreadsheets are currently configured for this workspace.',
                'total_stock_units'         => 0,
                'low_stock_count'           => 0,
                'out_of_stock_count'        => 0,
                'total_inventory_cost'      => 0.0,
                'total_inventory_valuation' => 0.0,
                'out_of_stock_items'        => [],
                'low_stock_items'           => [],
                'dead_stock_items'          => [],
                'items'                     => [],
            ], [
                'execution_time_ms' => $context->getElapsedMs(),
                'tool_name'         => $this->name(),
            ]);
        }

        // Identify recent order activity (last 30 days) for dead-stock detection
        $soldProductIds30d = DB::table('analytics_order_items')
            ->join('analytics_orders', 'analytics_orders.id', '=', 'analytics_order_items.order_id')
            ->where('analytics_orders.workspace_id', $workspaceId)
            ->whereNotIn('analytics_orders.status', ['cancelled', 'refunded'])
            ->where('analytics_orders.order_date', '>=', now()->subDays(30)->startOfDay()->toDateTimeString())
            ->pluck('analytics_order_items.product_id')
            ->unique()
            ->flip();

        $totalUnits = 0.0;
        $totalCostValuation = 0.0;
        $totalRetailValuation = 0.0;
        $outOfStockItems = [];
        $lowStockItems = [];
        $deadStockItems = [];
        $items = [];

        foreach ($products as $p) {
            $qty = (float) ($p->stock_quantity ?? 0);
            $cost = (float) ($p->cost_price ?? 0);
            $price = (float) ($p->unit_price ?? 0);

            $totalUnits += max(0.0, $qty);
            $totalCostValuation += max(0.0, $qty) * $cost;
            $totalRetailValuation += max(0.0, $qty) * $price;

            $status = $qty <= 0 ? 'out_of_stock' : ($qty <= $threshold ? 'low_stock' : 'in_stock');
            $entry = [
                'id'                 => $p->id,
                'sku'                => $p->sku ?: 'N/A',
                'name'               => $p->name,
                'category'           => $p->category,
                'quantity_available' => $qty,
                'stock_status'       => $status,
                'unit_price'         => round($price, 2),
                'unit_cost'          => round($cost, 2),
                'inventory_cost'     => round(max(0.0, $qty) * $cost, 2),
            ];

            if (count($items) < $limit) {
                $items[] = $entry;
            }
            if ($qty <= 0) {
                $outOfStockItems[] = $entry;
            } elseif ($qty <= $threshold) {
                $lowStockItems[] = $entry;
            }

            if ($qty > 0 && ! $soldProductIds30d->has($p->id)) {
                $deadStockItems[] = $entry;
            }
        }

        return ToolResult::success([
            'source'                    => 'live_product_catalog',
            'status'                    => 'live_catalog_active',
            'category_filter_applied'   => $categoryFilterApplied,
            'category_filter_unmatched' => $categoryFilterUnmatched,
            'total_skus'                => $skuCount,
            'total_stock_units'         => $totalUnits,
            'low_stock_threshold'       => $threshold,
            'low_stock_count'           => count($lowStockItems),
            'out_of_stock_count'        => count($outOfStockItems),
            'dead_stock_count'          => count($deadStockItems),
            'total_inventory_cost'      => round($totalCostValuation, 2),
            'total_inventory_valuation' => round($totalRetailValuation, 2),
            'out_of_stock_items'        => $outOfStockItems,
            'low_stock_items'           => $lowStockItems,
            'dead_stock_items'          => $deadStockItems,
            'items'                     => $items,
        ], [
            'execution_time_ms' => $context->getElapsedMs(),
            'tool_name'         => $this->name(),
        ]);
    }
}
