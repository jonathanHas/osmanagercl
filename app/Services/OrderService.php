<?php

namespace App\Services;

use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\OrderAdjustment;
use App\Models\OrderItem;
use App\Models\OrderSession;
use App\Models\Product;
use App\Models\ProductOrderSetting;
use App\Models\SalesDailySummary;
use App\Models\StockCurrent;
use App\Models\SupplierLink;
use App\Repositories\SalesRepository;
use App\Support\SpecialOrderCategories;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class OrderService
{
    protected SalesRepository $salesRepository;

    /**
     * Order generation only considers products sold within this many months.
     * The review page's "Not sold in 6 months" list shows the rest.
     */
    public const RECENT_SALES_MONTHS = 6;

    public function __construct(SalesRepository $salesRepository)
    {
        $this->salesRepository = $salesRepository;
    }

    /**
     * Generate order suggestions for a supplier.
     */
    public function generateOrderSuggestions(string $supplierId, Carbon $orderDate, array $options = [], ?callable $onProgress = null): OrderSession
    {
        $coverageDays = max(1, (int) ($options['coverage_days'] ?? 7));
        $coverageWeeks = ($options['coverage_weeks'] ?? null) !== null
            ? max(0.1, (float) $options['coverage_weeks'])
            : $coverageDays / 7;
        $salesHistoryWeeks = max(1, min(26, (int) ($options['sales_history_weeks'] ?? 8)));
        $coverageEndsOn = $this->normaliseCoverageEnd($options['coverage_ends_on'] ?? null, $orderDate, $coverageDays);

        $categoryGroups = $options['category_groups'] ?? SpecialOrderCategories::forSupplier($supplierId);
        $categoryOverrides = $options['category_overrides'] ?? [];

        $orderSession = OrderSession::create([
            'user_id' => Auth::id(),
            'supplier_id' => $supplierId,
            'order_date' => $orderDate,
            'coverage_days' => $coverageDays,
            'coverage_ends_on' => $coverageEndsOn,
            'coverage_overrides' => $categoryOverrides,
            'sales_history_weeks' => $salesHistoryWeeks,
            'christmas_comparison_enabled' => $options['christmas_comparison_enabled'] ?? false,
            'christmas_window_config' => $options['christmas_window_config'] ?? null,
            'status' => 'draft',
        ]);

        return $this->buildOrderItemsForSession($orderSession, [
            'coverage_days' => $coverageDays,
            'coverage_weeks' => $coverageWeeks,
            'coverage_ends_on' => $coverageEndsOn,
            'sales_history_weeks' => $salesHistoryWeeks,
            'category_groups' => $categoryGroups,
            'category_overrides' => $categoryOverrides,
            'christmas_comparison_enabled' => $orderSession->christmas_comparison_enabled,
            'christmas_window_config' => $orderSession->christmas_window_config,
        ], $onProgress);
    }

    /**
     * Recalculate an existing order session with updated configuration.
     */
    public function regenerateOrderSession(OrderSession $orderSession, array $options = []): OrderSession
    {
        if (! $orderSession->isEditable()) {
            throw new \RuntimeException('Only draft order sessions can be regenerated.');
        }

        $orderDate = $options['order_date'] ?? $orderSession->order_date ?? Carbon::now();
        if (! $orderDate instanceof Carbon) {
            $orderDate = Carbon::parse($orderDate);
        }

        $coverageDays = max(1, (int) ($options['coverage_days'] ?? $orderSession->coverage_days ?? 7));
        $coverageWeeks = ($options['coverage_weeks'] ?? null) !== null
            ? max(0.1, (float) $options['coverage_weeks'])
            : $coverageDays / 7;
        $salesHistoryWeeks = max(
            1,
            min(26, (int) ($options['sales_history_weeks'] ?? $orderSession->sales_history_weeks ?? 8))
        );
        $coverageEndsOn = $this->normaliseCoverageEnd(
            $options['coverage_ends_on'] ?? $orderSession->coverage_ends_on,
            $orderDate,
            $coverageDays
        );
        $categoryGroups = $options['category_groups'] ?? SpecialOrderCategories::forSupplier((string) $orderSession->supplier_id);
        $categoryOverrides = $options['category_overrides'] ?? ($orderSession->coverage_overrides ?? []);
        $rebuildGroupsOption = $options['rebuild_groups'] ?? null;
        $rebuildGroups = null;

        if (is_array($rebuildGroupsOption)) {
            $rebuildGroups = [];
            foreach ($rebuildGroupsOption as $groupKey) {
                if (is_string($groupKey) && array_key_exists($groupKey, $categoryGroups)) {
                    $rebuildGroups[] = $groupKey;
                }
            }
            $rebuildGroups = array_values(array_unique($rebuildGroups));
            if (empty($rebuildGroups)) {
                $rebuildGroups = null;
            }
        }

        $rebuiltProductIds = collect();

        if ($rebuildGroups === null) {
            $orderSession->items()->delete();
        } else {
            $itemsToRebuild = $orderSession->items()
                ->with('product')
                ->get()
                ->filter(function ($item) use ($categoryGroups, $rebuildGroups) {
                    $productCategory = $item->product->CATEGORY ?? null;
                    if ($productCategory === null) {
                        $contextGroup = $item->context_data['category_group_key'] ?? null;

                        return $contextGroup !== null && in_array($contextGroup, $rebuildGroups, true);
                    }

                    foreach ($rebuildGroups as $groupKey) {
                        $codes = $categoryGroups[$groupKey]['category_codes'] ?? [];
                        if (in_array($productCategory, $codes, true)) {
                            return true;
                        }
                    }

                    return false;
                });

            $rebuiltProductIds = $itemsToRebuild->pluck('product_id')
                ->filter()
                ->unique()
                ->values();

            if ($itemsToRebuild->isNotEmpty()) {
                OrderItem::whereIn('id', $itemsToRebuild->pluck('id'))->delete();
            }
        }

        $orderSession->update([
            'order_date' => $orderDate,
            'coverage_days' => $coverageDays,
            'coverage_ends_on' => $coverageEndsOn,
            'coverage_overrides' => $categoryOverrides,
            'sales_history_weeks' => $salesHistoryWeeks,
        ]);

        return $this->buildOrderItemsForSession($orderSession->fresh(), [
            'coverage_days' => $coverageDays,
            'coverage_weeks' => $coverageWeeks,
            'coverage_ends_on' => $coverageEndsOn,
            'sales_history_weeks' => $salesHistoryWeeks,
            'category_groups' => $categoryGroups,
            'category_overrides' => $categoryOverrides,
            'rebuild_groups' => $rebuildGroups,
            'target_product_ids' => $rebuiltProductIds->all(),
        ]);
    }

    /**
     * Build order items for a session (initial generation or regeneration).
     *
     * @param  array<string, mixed>  $options
     */
    protected function buildOrderItemsForSession(OrderSession $orderSession, array $options, ?callable $onProgress = null): OrderSession
    {
        $coverageDays = (int) ($options['coverage_days'] ?? 7);
        $coverageWeeks = (float) ($options['coverage_weeks'] ?? ($coverageDays / 7));
        $coverageEndsOn = $options['coverage_ends_on'] ?? null;
        $salesHistoryWeeks = (int) ($options['sales_history_weeks'] ?? 8);
        $categoryGroups = $options['category_groups'] ?? [];
        $categoryOverrides = $options['category_overrides'] ?? [];
        $rebuildGroups = $options['rebuild_groups'] ?? null;
        if (is_array($rebuildGroups)) {
            $rebuildGroups = array_values(array_unique(array_filter($rebuildGroups, static fn ($value) => $value !== null)));
            if (empty($rebuildGroups)) {
                $rebuildGroups = null;
            }
        } else {
            $rebuildGroups = null;
        }

        $categoryMap = [];
        foreach ($categoryGroups as $groupKey => $definition) {
            foreach ($definition['category_codes'] ?? [] as $code) {
                $categoryMap[(string) $code] = $groupKey;
            }
        }

        $targetProductIds = $options['target_product_ids'] ?? [];
        if (! is_array($targetProductIds)) {
            $targetProductIds = [];
        }
        $targetProductIds = array_values(array_unique(array_filter($targetProductIds, static fn ($id) => ! empty($id))));

        if ($onProgress) {
            $onProgress('fetching_products', 'Loading supplier products...', 20);
        }

        $productFetchStart = microtime(true);
        $products = $this->getSupplierProducts(
            $orderSession->supplier_id,
            $rebuildGroups,
            $categoryGroups,
            $targetProductIds
        );
        \Log::info('Order generation: getSupplierProducts took '.round((microtime(true) - $productFetchStart) * 1000).'ms for '.$products->count().' products');

        if ($onProgress) {
            $onProgress('fetching_sales_data', 'Fetching sales statistics for '.$products->count().' products...', 35);
        }

        // ============================================================================
        // BULK PRE-FETCHING: Fetch all data upfront to eliminate N+1 queries
        // This reduces 3,000-5,000+ queries down to ~10-20 queries
        // ============================================================================
        $startTime = microtime(true);
        $productIds = $products->pluck('ID')->toArray();
        \Log::info('Order generation: Starting bulk pre-fetch for '.count($productIds).' products');

        // Pre-fetch all ProductOrderSettings in one query
        $allSettings = ProductOrderSetting::whereIn('product_id', $productIds)
            ->get()
            ->keyBy('product_id');
        \Log::info('Order generation: Settings fetched in '.round((microtime(true) - $startTime) * 1000).'ms');

        // Pre-fetch all sales statistics in bulk
        $t1 = microtime(true);
        $allSalesStats = $this->salesRepository->getBulkProductSalesStatistics($productIds);
        \Log::info('Order generation: Sales stats fetched in '.round((microtime(true) - $t1) * 1000).'ms');

        // Pre-fetch all weekly sales in bulk
        $t2 = microtime(true);
        $allWeeklySales = $this->salesRepository->getBulkProductWeeklySales($productIds, $salesHistoryWeeks);
        \Log::info('Order generation: Weekly sales fetched in '.round((microtime(true) - $t2) * 1000).'ms');

        // Pre-fetch Coffee AND Kitchen customer weekly sales in ONE bulk query
        $tInternal = microtime(true);
        $internalSales = $this->salesRepository->getBulkInternalCustomerWeeklySales($productIds, $salesHistoryWeeks);
        $allCoffeeWeeklySales = $internalSales['coffee'];
        $allKitchenWeeklySales = $internalSales['kitchen'];
        \Log::info('Order generation: Internal customer weekly sales (Coffee+Kitchen) fetched in '.round((microtime(true) - $tInternal) * 1000).'ms');

        // Pre-fetch all stock levels in bulk (already eager loaded, but this ensures consistency)
        $t3 = microtime(true);
        $allStock = StockCurrent::whereIn('PRODUCT', $productIds)
            ->get()
            ->keyBy('PRODUCT');
        \Log::info('Order generation: Stock levels fetched in '.round((microtime(true) - $t3) * 1000).'ms');

        // Pre-fetch pending delivery quantities (deliveries ticked "Include in Orders",
        // or on a regenerate the ones this order already counted)
        $tPending = microtime(true);
        $incomingDeliveryIds = $this->resolveIncomingDeliveryIds($orderSession);
        $allPendingDeliveries = $this->getBulkPendingDeliveryQuantities($productIds, $incomingDeliveryIds);
        \Log::info('Order generation: Pending delivery quantities fetched in '.round((microtime(true) - $tPending) * 1000).'ms for '.count($allPendingDeliveries).' products');

        // Pre-fetch Christmas comparison data if enabled
        $allChristmasData = collect();
        $christmasEnabled = $options['christmas_comparison_enabled'] ?? false;
        $christmasConfig = $options['christmas_window_config'] ?? null;
        \Log::debug('Christmas pre-fetch check: enabled='.$christmasEnabled.', hasConfig='.($christmasConfig !== null));
        if ($christmasEnabled && $christmasConfig) {
            $years = $christmasConfig['comparison_years'] ?? [];
            $startDate = isset($christmasConfig['date_range']['start'])
                ? Carbon::parse($christmasConfig['date_range']['start'])
                : null;
            $endDate = isset($christmasConfig['date_range']['end'])
                ? Carbon::parse($christmasConfig['date_range']['end'])
                : null;

            \Log::debug('Christmas pre-fetch: years='.json_encode($years).', start='.$startDate.', end='.$endDate);

            if (! empty($years) && $startDate && $endDate) {
                $tChristmas = microtime(true);
                $allChristmasData = $this->salesRepository->getBulkChristmasWindowComparison(
                    $productIds,
                    $years,
                    $startDate,
                    $endDate
                );
                \Log::debug('Christmas pre-fetch completed in '.round((microtime(true) - $tChristmas) * 1000).'ms, got '.count($allChristmasData).' products');
            }
        }

        // Pre-fetch recent purchase prices in bulk
        $t4 = microtime(true);
        $allRecentPrices = $this->salesRepository->getBulkRecentPurchasePrices($productIds);
        \Log::info('Order generation: Recent prices fetched in '.round((microtime(true) - $t4) * 1000).'ms');

        // Pre-fetch sales history in bulk
        $t5 = microtime(true);
        $allSalesHistory = $this->salesRepository->getBulkProductSalesHistory($productIds, 6);
        \Log::info('Order generation: Sales history fetched in '.round((microtime(true) - $t5) * 1000).'ms');

        // Pre-fetch last sale dates in bulk
        $t6 = microtime(true);
        $allLastSaleDates = $this->salesRepository->getBulkLastSaleDates($productIds);
        \Log::info('Order generation: Last sale dates fetched in '.round((microtime(true) - $t6) * 1000).'ms');

        \Log::info('Order generation: Total bulk pre-fetch time: '.round((microtime(true) - $startTime) * 1000).'ms');

        if ($onProgress) {
            $onProgress('calculating_suggestions', 'Calculating order suggestions...', 60);
        }

        $loopStartTime = microtime(true);
        $orderItems = [];

        foreach ($products as $product) {
            try {
                $groupKey = $categoryMap[$product->CATEGORY ?? ''] ?? null;

                if ($rebuildGroups !== null && (! $groupKey || ! in_array($groupKey, $rebuildGroups, true))) {
                    continue;
                }

                $override = $groupKey ? ($categoryOverrides[$groupKey] ?? null) : null;

                $productCoverageDays = max(1, (int) ($override['coverage_days'] ?? $coverageDays));
                $productCoverageWeeks = ($override['coverage_days'] ?? null) !== null
                    ? max(0.1, (float) ($productCoverageDays / 7))
                    : $coverageWeeks;
                $productCoverageEnd = $override['coverage_ends_on'] ?? $coverageEndsOn;
                if ($productCoverageEnd !== null && ! $productCoverageEnd instanceof Carbon) {
                    $productCoverageEnd = Carbon::parse($productCoverageEnd);
                }

                // Get pre-fetched data for this product
                $prefetchedData = [
                    'settings' => $allSettings[$product->ID] ?? null,
                    'sales_stats' => $allSalesStats[$product->ID] ?? null,
                    'weekly_sales' => $allWeeklySales[$product->ID] ?? [],
                    'coffee_weekly_sales' => $allCoffeeWeeklySales[$product->ID] ?? [],
                    'kitchen_weekly_sales' => $allKitchenWeeklySales[$product->ID] ?? [],
                    'current_stock' => isset($allStock[$product->ID])
                        ? (float) ($allStock[$product->ID]->UNITS ?? 0)
                        : null,
                    'pending_delivery_qty' => $allPendingDeliveries[$product->ID] ?? 0,
                    'christmas_data' => $allChristmasData[$product->ID] ?? null,
                    'recent_purchase_price' => $allRecentPrices[$product->ID] ?? null,
                    'sales_history' => $allSalesHistory[$product->ID] ?? [],
                    'last_sale_date' => $allLastSaleDates[$product->ID] ?? null,
                ];

                $suggestion = $this->calculateProductSuggestion($product, [
                    'coverage_days' => $productCoverageDays,
                    'coverage_weeks' => $productCoverageWeeks,
                    'sales_history_weeks' => $salesHistoryWeeks,
                    'category_group_key' => $groupKey,
                    'category_group_label' => $groupKey
                        ? ($categoryGroups[$groupKey]['label'] ?? ucfirst($groupKey))
                        : null,
                    'coverage_override' => $override,
                    'coverage_ends_on' => $productCoverageEnd,
                    'christmas_comparison_enabled' => $options['christmas_comparison_enabled'] ?? false,
                    'christmas_window_config' => $options['christmas_window_config'] ?? null,
                ], $prefetchedData);

                if ($suggestion['suggested_quantity'] > 0 || $suggestion['force_include']) {
                    $orderItems[] = [
                        'order_session_id' => $orderSession->id,
                        'product_id' => $product->ID,
                        'suggested_quantity' => $suggestion['suggested_quantity'],
                        'final_quantity' => $suggestion['suggested_quantity'],
                        'case_units' => $suggestion['case_units'],
                        'suggested_cases' => $suggestion['suggested_cases'],
                        'final_cases' => $suggestion['suggested_cases'],
                        'unit_cost' => $suggestion['unit_cost'],
                        'total_cost' => $suggestion['suggested_quantity'] * $suggestion['unit_cost'],
                        'review_priority' => $suggestion['review_priority'],
                        'auto_approved' => $suggestion['auto_approved'] ? 1 : 0,
                        'context_data' => json_encode($suggestion['context_data']),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
            } catch (\Exception $e) {
                \Log::warning("Failed to calculate suggestion for product {$product->ID}: ".$e->getMessage());

                continue;
            }

            if (count($orderItems) >= 100) {
                OrderItem::insert($orderItems);
                $orderItems = [];
            }
        }

        if (! empty($orderItems)) {
            OrderItem::insert($orderItems);
        }

        \Log::info('Order generation: Loop processing time: '.round((microtime(true) - $loopStartTime) * 1000).'ms');
        \Log::info('Order generation: Total time: '.round((microtime(true) - $startTime) * 1000).'ms');

        if ($onProgress) {
            $onProgress('saving_order', 'Saving order...', 85);
        }

        // Only once the items are saved, so a failed generation leaves the deliveries ticked
        $this->markDeliveriesCounted($orderSession, $incomingDeliveryIds, $productIds);

        $orderSession->updateTotals();

        $orderSession = $orderSession->fresh(['items.product']);
        $sortedItems = $orderSession->items->sortByDesc(function ($item) {
            $salesTotal = $item->context_data['total_sales_6m'] ?? 0;

            return ($item->suggested_quantity * 10000) + $salesTotal;
        });

        $orderSession->setRelation('items', $sortedItems);

        return $orderSession;
    }

    /**
     * Normalise coverage end input into a Carbon instance.
     */
    protected function normaliseCoverageEnd(mixed $coverageEndsOn, Carbon $orderDate, int $coverageDays): Carbon
    {
        if ($coverageEndsOn instanceof Carbon) {
            return $coverageEndsOn->copy();
        }

        if ($coverageEndsOn instanceof \DateTimeInterface) {
            return Carbon::instance($coverageEndsOn);
        }

        if (is_string($coverageEndsOn)) {
            return Carbon::parse($coverageEndsOn);
        }

        return $orderDate->copy()->addDays(max(1, $coverageDays) - 1);
    }

    /**
     * Calculate suggestion for a single product.
     *
     * @param  Product  $product  The product to calculate suggestion for
     * @param  array  $options  Calculation options (coverage_days, etc.)
     * @param  array  $prefetchedData  Pre-fetched data to avoid N+1 queries (optional)
     */
    public function calculateProductSuggestion(Product $product, array $options = [], array $prefetchedData = []): array
    {
        // Use pre-fetched settings if available, otherwise query
        $settings = $prefetchedData['settings'] ?? ProductOrderSetting::where('product_id', $product->ID)->first();
        $safetyFactor = $settings?->safety_stock_factor ?? 1.5;
        $coverageDays = max(1, (int) ($options['coverage_days'] ?? 7));
        $coverageWeeks = ($options['coverage_weeks'] ?? null) !== null
            ? max(0.1, (float) $options['coverage_weeks'])
            : $coverageDays / 7;
        $salesHistoryWeeks = max(1, min(26, (int) ($options['sales_history_weeks'] ?? 8)));
        $targetWeeks = max($coverageWeeks, $safetyFactor);
        $categoryGroupKey = $options['category_group_key'] ?? null;
        $categoryGroupLabel = $options['category_group_label'] ?? null;
        $coverageOverride = $options['coverage_override'] ?? null;
        $coverageEndsOnOption = $options['coverage_ends_on'] ?? null;
        if ($coverageEndsOnOption !== null && ! $coverageEndsOnOption instanceof Carbon) {
            $coverageEndsOnOption = Carbon::parse($coverageEndsOnOption);
        }

        // Use pre-fetched sales data if available, otherwise query
        $salesStats = $prefetchedData['sales_stats'] ?? $this->salesRepository->getProductSalesStatistics($product->ID);
        $weeklySales = ! empty($prefetchedData['weekly_sales'])
            ? $prefetchedData['weekly_sales']
            : $this->salesRepository->getProductWeeklySales($product->ID, $salesHistoryWeeks);
        $weeklyUnits = array_map(static fn ($week) => (float) ($week['units'] ?? 0), $weeklySales);
        $weeksWindow = count($weeklyUnits);

        // Weeks since the product first sold within the window. The weekly series is zero-filled and
        // oldest-first, so leading zeros are weeks before the product existed and must not dilute the
        // average (otherwise a new product that sold 7 units last week averages 7/8 ≈ 0.9 and never reorders).
        // Internal zero weeks (a genuine no-sale week after launch) are kept.
        $firstActiveIndex = null;
        foreach ($weeklyUnits as $i => $units) {
            if ($units > 0) {
                $firstActiveIndex = $i;
                break;
            }
        }
        $activeWeeks = $firstActiveIndex === null ? $weeksWindow : ($weeksWindow - $firstActiveIndex);

        $avgWeeklySalesFromHistory = $activeWeeks > 0 ? array_sum($weeklyUnits) / $activeWeeks : null;
        $avgWeeklySales = $avgWeeklySalesFromHistory ?? ($salesStats['avg_monthly_sales'] / 4.33);
        $peakWeeklySales = ! empty($weeklyUnits) ? max($weeklyUnits) : 0;
        if ($peakWeeklySales <= 0 && $avgWeeklySales > 0) {
            $peakWeeklySales = $avgWeeklySales;
        }

        // Internal customer weekly sales (products sold/transferred to Coffee and Kitchen)
        $coffeeWeeklySales = $prefetchedData['coffee_weekly_sales'] ?? [];
        $kitchenWeeklySales = $prefetchedData['kitchen_weekly_sales'] ?? [];

        // Use pre-fetched stock if available, otherwise query
        $currentStock = $prefetchedData['current_stock'] ?? $this->getCurrentStock($product->ID);
        $pendingDeliveryQty = (float) ($prefetchedData['pending_delivery_qty'] ?? 0);
        $effectiveStock = $currentStock + $pendingDeliveryQty;
        $usableStock = max($effectiveStock, 0);

        // Base calculation: (Weekly Average × Target Weeks) - Current Stock
        $calculatedMin = $avgWeeklySales * $targetWeeks;

        // Check for user-specified minimum stock override
        $minStockOverride = $settings?->min_stock_override;

        // Use whichever is higher: calculated minimum or override
        $desiredUnits = $minStockOverride !== null
            ? max($calculatedMin, $minStockOverride)
            : $calculatedMin;

        $baseQuantity = max(0, $desiredUnits - $usableStock);

        // Christmas comparison logic (if enabled)
        $christmasData = null;
        if (($options['christmas_comparison_enabled'] ?? false) === true) {
            $config = $options['christmas_window_config'] ?? [];
            $years = $config['comparison_years'] ?? [];

            \Log::debug('Christmas calculation for product '.$product->ID.': years='.json_encode($years).', has prefetched='.isset($prefetchedData['christmas_data']));

            if (! empty($years) && isset($config['date_range']['start']) && isset($config['date_range']['end'])) {
                try {
                    // Use pre-fetched Christmas data if available, otherwise query
                    $christmasWindows = $prefetchedData['christmas_data']
                        ?? $this->salesRepository->getChristmasWindowComparison(
                            $product->ID,
                            $years,
                            Carbon::parse($config['date_range']['start']),
                            Carbon::parse($config['date_range']['end'])
                        );

                    \Log::debug('Christmas windows for '.$product->ID.': '.json_encode($christmasWindows));

                    // Calculate average Christmas weekly rate across all years
                    $weeklyRates = array_column($christmasWindows, 'weekly_average');
                    $avgChristmasWeekly = ! empty($weeklyRates)
                        ? array_sum($weeklyRates) / count($weeklyRates)
                        : 0;

                    // Calculate Christmas-based desired units
                    $desiredUnitsChristmas = $avgChristmasWeekly * $targetWeeks;
                    $baseQuantityChristmas = max(0, $desiredUnitsChristmas - $usableStock);

                    // Determine which to use (max mode)
                    $selectedQuantity = max($baseQuantity, $baseQuantityChristmas);
                    $selectedMode = $selectedQuantity === $baseQuantityChristmas ? 'christmas' : 'regular';

                    // Store Christmas comparison data for context
                    $christmasData = [
                        'enabled' => true,
                        'years' => $years,
                        'date_range' => $config['date_range'],
                        'christmas_windows' => $christmasWindows,
                        'stats' => [
                            'regular_weekly_avg' => round($avgWeeklySales, 2),
                            'christmas_weekly_avg' => round($avgChristmasWeekly, 2),
                            'regular_suggested' => round($baseQuantity, 2),
                            'christmas_suggested' => round($baseQuantityChristmas, 2),
                            'selected_quantity' => round($selectedQuantity, 2),
                            'selected_mode' => $selectedMode,
                            'delta' => round($baseQuantityChristmas - $baseQuantity, 2),
                        ],
                    ];

                    // Use the selected (higher) quantity
                    $baseQuantity = $selectedQuantity;
                } catch (\Exception $e) {
                    // If Christmas calculation fails, log and continue with regular calculation
                    \Log::warning('Christmas comparison failed for product '.$product->ID.': '.$e->getMessage());
                }
            }
        }

        // Apply learned adjustments
        $adjustedQuantity = $this->applyLearningAdjustments($product->ID, $baseQuantity);

        // Get supplier link for this product to access CaseUnits
        $supplierLink = $product->supplierLinks->first();
        $caseUnits = $supplierLink?->CaseUnits ?? 1;

        // Calculate case quantities
        if ($caseUnits > 1) {
            $suggestedCases = ceil($adjustedQuantity / $caseUnits);
            $finalUnitsAfterCaseRounding = $suggestedCases * $caseUnits;
        } else {
            $finalUnitsAfterCaseRounding = (int) ceil($adjustedQuantity);
            $suggestedCases = $finalUnitsAfterCaseRounding;
        }

        // Determine review priority
        $reviewPriority = $this->determineReviewPriority($product, $settings);

        // Get unit cost from multiple possible sources (prioritize purchase costs for ordering)
        // Note: PRICEBUY appears to be the purchase price per case/ordering unit, not per individual unit
        $unitCost = $product->PRICEBUY  // Primary: Purchase price per ordering unit (case)
                 ?? $supplierLink?->Cost // Secondary: Supplier-specific cost
                 ?? $product->SELLPRICE  // Tertiary: Retail price (least preferred)
                 ?? 0;

        // If cost is still 0, try to estimate from recent purchase data
        if ($unitCost == 0) {
            // Use pre-fetched recent purchase price if available, otherwise query
            $recentPurchasePrice = $prefetchedData['recent_purchase_price']
                ?? $this->getRecentPurchasePrice($product->ID);
            $unitCost = $recentPurchasePrice ?? 0;
        }

        // Use pre-fetched sales history if available, otherwise query
        $salesHistory = ! empty($prefetchedData['sales_history'])
            ? $prefetchedData['sales_history']
            : $this->salesRepository->getProductSalesHistory($product->ID, 6);
        $totalSales6m = array_sum(array_column($salesHistory, 'units'));

        // Use pre-fetched last sale date if available, otherwise query
        $lastSaleDate = array_key_exists('last_sale_date', $prefetchedData)
            ? $prefetchedData['last_sale_date']
            : $this->getLastSaleDate($product->ID);
        $weeklySalesTotal = array_sum($weeklyUnits);

        $suggestedQuantity = $caseUnits > 1
            ? round($finalUnitsAfterCaseRounding, 3)
            : (int) $finalUnitsAfterCaseRounding;
        $suggestedCasesValue = $caseUnits > 1
            ? round($suggestedCases, 3)
            : (int) $suggestedCases;

        return [
            'suggested_quantity' => $suggestedQuantity,
            'suggested_cases' => $suggestedCasesValue,
            'case_units' => $caseUnits,
            'unit_cost' => $unitCost,
            'review_priority' => $reviewPriority,
            'auto_approved' => $settings?->auto_approve ?? false,
            'force_include' => $baseQuantity > 0 || $avgWeeklySales > 0,
            'context_data' => [
                'avg_weekly_sales' => round($avgWeeklySales, 2),
                'current_stock' => $currentStock,
                'pending_delivery_qty' => $pendingDeliveryQty,
                'effective_stock' => $usableStock,
                'safety_factor' => $safetyFactor,
                'coverage_days' => $coverageDays,
                'coverage_weeks' => round($coverageWeeks, 2),
                'target_weeks' => round($targetWeeks, 2),
                'coverage_ends_on' => $coverageEndsOnOption?->toDateString(),
                'base_calculation' => round($baseQuantity, 3),
                'adjusted_calculation' => round($adjustedQuantity, 3),
                'case_units' => $caseUnits,
                'is_case_product' => $caseUnits > 1,
                'sales_trend' => $salesStats['trend'],
                'last_month_sales' => $salesStats['last_month_sales'],
                'total_sales_6m' => $totalSales6m,
                'sales_history' => $salesHistory,
                'weekly_sales' => $weeklySales,
                'coffee_weekly_sales' => $coffeeWeeklySales,
                'kitchen_weekly_sales' => $kitchenWeeklySales,
                'peak_weekly_sales' => round($peakWeeklySales, 2),
                'weekly_sales_total' => round($weeklySalesTotal, 2),
                'weekly_sales_window_weeks' => $weeksWindow,
                'sales_history_weeks' => $salesHistoryWeeks,
                'avg_weekly_sales_source' => $avgWeeklySalesFromHistory !== null ? 'weekly_history' : 'monthly_average',
                'last_sale_date' => $lastSaleDate,
                'stock_days_remaining' => $avgWeeklySales > 0 ? round(($currentStock / $avgWeeklySales) * 7, 1) : 999,
                'cost_source' => $this->getCostSource($supplierLink, $product, $unitCost),
                'cost_per_ordering_unit' => $unitCost,
                'units_per_case' => $caseUnits,
                'has_cost_data' => $unitCost > 0,
                'category_group_key' => $categoryGroupKey,
                'category_group_label' => $categoryGroupLabel,
                'coverage_override_applied' => ! empty($coverageOverride),
                'coverage_override' => $coverageOverride,
                'min_stock_override' => $minStockOverride,
                'calculated_min_stock' => round($calculatedMin, 2),
                'min_stock_override_active' => $minStockOverride !== null && $minStockOverride > $calculatedMin,
                'christmas_comparison' => $christmasData, // Christmas comparison data (if enabled)
            ],
        ];
    }

    /**
     * Apply learning adjustments based on historical user modifications.
     */
    protected function applyLearningAdjustments(string $productId, float $baseQuantity): float
    {
        // Get recent adjustments for this product
        $recentAdjustments = OrderAdjustment::where('product_id', $productId)
            ->where('user_id', Auth::id())
            ->where('order_date', '>=', Carbon::now()->subMonths(3))
            ->get();

        if ($recentAdjustments->isEmpty()) {
            return $baseQuantity;
        }

        // Calculate average adjustment factor
        $avgAdjustmentFactor = $recentAdjustments->avg('adjustment_factor');

        // Apply conservative learning (don't adjust too dramatically)
        $learningFactor = 0.7; // Use 70% of learned pattern
        $finalFactor = 1 + (($avgAdjustmentFactor - 1) * $learningFactor);

        return $baseQuantity * $finalFactor;
    }

    /**
     * Determine review priority for a product.
     */
    protected function determineReviewPriority(Product $product, ?ProductOrderSetting $settings): string
    {
        // Use manual setting if available
        if ($settings && $settings->review_priority) {
            return $settings->review_priority;
        }

        // Auto-classify based on product characteristics
        $shelfLifeDays = $settings?->shelf_life_days;
        $isShortDated = (bool) ($settings?->is_short_dated ?? false);
        $isCase = ($product->supplier?->CASEUNITS ?? 1) > 1;

        // High priority items (require careful review)
        if ($isShortDated || ($shelfLifeDays && $shelfLifeDays < 7)) {
            return 'review'; // Short-dated or short shelf life
        }

        if ($product->SELLPRICE > 50) {
            return 'review'; // High value items
        }

        // Safe items (long shelf life cases with stable sales)
        if ($isCase && (! $shelfLifeDays || $shelfLifeDays > 30)) {
            $salesVariance = $this->calculateSalesVariance($product->ID);
            if ($salesVariance < 0.3) { // Low variance in sales
                return 'safe';
            }
        }

        return 'standard';
    }

    /**
     * Get current stock for a product.
     */
    protected function getCurrentStock(string $productId): float
    {
        $stockRecord = StockCurrent::where('PRODUCT', $productId)->first();

        return $stockRecord?->UNITS ?? 0;
    }

    /**
     * Deliveries whose outstanding quantities count as incoming stock for an order.
     *
     * The first generation takes the supplier's active deliveries ticked "Include in
     * Orders"; after that the order keeps the list it recorded, so a regenerate still
     * counts them even though they have been unticked.
     *
     * @return array<int>
     */
    protected function resolveIncomingDeliveryIds(OrderSession $orderSession, bool $includeFlagged = true): array
    {
        if ($orderSession->incoming_deliveries !== null) {
            return array_map('intval', array_column($orderSession->incoming_deliveries, 'id'));
        }

        if (! $includeFlagged) {
            return [];
        }

        return Delivery::includedInOrderStock()
            ->active()
            ->where('supplier_id', $orderSession->supplier_id)
            ->pluck('id')
            ->all();
    }

    /**
     * Record on the order which deliveries it counted as incoming stock, and untick
     * them so they do not carry over to the next order. Only on first generation.
     *
     * @param  array<int>  $deliveryIds
     * @param  array<string>  $productIds
     */
    protected function markDeliveriesCounted(OrderSession $orderSession, array $deliveryIds, array $productIds): void
    {
        if ($orderSession->incoming_deliveries !== null) {
            return;
        }

        if (empty($deliveryIds)) {
            $orderSession->update(['incoming_deliveries' => []]);

            return;
        }

        $unitsByDelivery = DeliveryItem::query()
            ->select('delivery_id', DB::raw('SUM('.$this->pendingUnitsSql().') as pending_units'))
            ->whereIn('delivery_id', $deliveryIds)
            ->whereIn('product_id', $productIds)
            ->groupBy('delivery_id')
            ->pluck('pending_units', 'delivery_id');

        $deliveries = Delivery::whereIn('id', $deliveryIds)->orderBy('delivery_date')->get();

        $orderSession->update([
            'incoming_deliveries' => $deliveries->map(fn (Delivery $delivery) => [
                'id' => $delivery->id,
                'delivery_number' => $delivery->delivery_number,
                'delivery_date' => $delivery->delivery_date?->toDateString(),
                'units' => max(0, (float) ($unitsByDelivery[$delivery->id] ?? 0)),
            ])->values()->all(),
        ]);

        Delivery::whereIn('id', $deliveryIds)->update([
            'include_in_order_stock' => false,
            'counted_in_order_session_id' => $orderSession->id,
            'counted_in_order_at' => now(),
        ]);
    }

    /**
     * Outstanding units on a delivery item: ordered minus received, in units.
     */
    protected function pendingUnitsSql(): string
    {
        return '(COALESCE(delivery_items.case_ordered_quantity, 0) * COALESCE(delivery_items.supplier_case_units, delivery_items.units_per_case, 1) + COALESCE(delivery_items.unit_ordered_quantity, 0))
                - (COALESCE(delivery_items.case_received_quantity, 0) * COALESCE(delivery_items.supplier_case_units, delivery_items.units_per_case, 1) + COALESCE(delivery_items.unit_received_quantity, 0))';
    }

    /**
     * Get pending delivery quantities for products from the given deliveries.
     * Only draft and receiving deliveries count.
     *
     * @param  array<string>  $productIds  Product IDs to look up
     * @param  array<int>  $deliveryIds  Deliveries to count (see resolveIncomingDeliveryIds)
     * @return array<string, float> Keyed by product_id => pending units
     */
    protected function getBulkPendingDeliveryQuantities(array $productIds, array $deliveryIds): array
    {
        if (empty($productIds) || empty($deliveryIds)) {
            return [];
        }

        $query = DeliveryItem::query()
            ->select('delivery_items.product_id', DB::raw('SUM('.$this->pendingUnitsSql().') as pending_units'))
            ->join('deliveries', 'delivery_items.delivery_id', '=', 'deliveries.id')
            ->whereIn('deliveries.id', $deliveryIds)
            ->whereIn('deliveries.status', ['draft', 'receiving'])
            ->whereIn('delivery_items.product_id', $productIds)
            ->whereNotNull('delivery_items.product_id')
            ->groupBy('delivery_items.product_id');

        return $query->pluck('pending_units', 'product_id')
            ->map(fn ($value) => max(0, (float) $value))
            ->toArray();
    }

    /**
     * Get products for a supplier.
     * Optimized to use JOINs instead of slow whereHas() subqueries.
     */
    protected function getSupplierProducts(
        string $supplierId,
        ?array $groupFilter = null,
        array $categoryGroups = [],
        array $targetProductIds = []
    ): Collection {
        $stockedProductIds = $this->stockedSupplierProductIds($supplierId, $groupFilter, $categoryGroups, $targetProductIds);

        if (empty($stockedProductIds)) {
            return collect();
        }

        // Step 5: Get products with sales in the recent-sales window (using sales_daily_summary - pre-aggregated, much faster)
        $productsWithSales = $this->productIdsWithRecentSales($stockedProductIds);

        \Log::debug('getSupplierProducts Step 5: After sales filter ('.self::RECENT_SALES_MONTHS.'mo): '.count($productsWithSales).' products');

        if (empty($productsWithSales)) {
            return collect();
        }

        // Step 6: Fetch the actual Product models with eager loading
        return Product::whereIn('ID', $productsWithSales)
            ->with([
                'supplierLinks' => function ($query) use ($supplierId) {
                    $query->where('SupplierID', $supplierId);
                },
                'stockCurrent',
                'stocking',
            ])
            ->get();
    }

    /**
     * Product IDs that had at least one sale inside the recent-sales window.
     *
     * @param  array<int, string>  $productIds
     * @return array<int, string>
     */
    protected function productIdsWithRecentSales(array $productIds): array
    {
        if (empty($productIds)) {
            return [];
        }

        return SalesDailySummary::whereIn('product_id', $productIds)
            ->where('sale_date', '>=', Carbon::now()->subMonths(self::RECENT_SALES_MONTHS)->format('Y-m-d'))
            ->distinct()
            ->pluck('product_id')
            ->toArray();
    }

    /**
     * Stocked products of this supplier that order generation leaves out because
     * they have no sale inside the recent-sales window, and that are not on the
     * order yet. Sorted by name.
     *
     * @return Collection<int, Product>
     */
    public function dormantSupplierProducts(OrderSession $order): Collection
    {
        $stockedProductIds = $this->stockedSupplierProductIds((string) $order->supplier_id);

        if (empty($stockedProductIds)) {
            return collect();
        }

        $onOrder = $order->items()->pluck('product_id')->all();

        $dormantIds = array_values(array_diff(
            $stockedProductIds,
            $this->productIdsWithRecentSales($stockedProductIds),
            $onOrder
        ));

        if (empty($dormantIds)) {
            return collect();
        }

        return Product::whereIn('ID', $dormantIds)->orderBy('NAME')->get();
    }

    /**
     * IDs of the supplier's products that have a stocking record, optionally
     * narrowed to target products or category groups.
     *
     * @return array<int, string>
     */
    protected function stockedSupplierProductIds(
        string $supplierId,
        ?array $groupFilter = null,
        array $categoryGroups = [],
        array $targetProductIds = []
    ): array {
        // Step 1: Get product barcodes from supplier_link (links via Barcode to Product.CODE)
        $supplierBarcodes = DB::connection('pos')
            ->table('supplier_link')
            ->where('SupplierID', $supplierId)
            ->pluck('Barcode')
            ->toArray();

        \Log::debug('getSupplierProducts Step 1: Found '.count($supplierBarcodes).' barcodes for supplier '.$supplierId);

        if (empty($supplierBarcodes)) {
            return [];
        }

        // Step 2: Get product IDs from PRODUCTS table using CODE (barcode)
        $supplierProductIds = DB::connection('pos')
            ->table('PRODUCTS')
            ->whereIn('CODE', $supplierBarcodes)
            ->pluck('ID')
            ->toArray();

        \Log::debug('getSupplierProducts Step 2: Found '.count($supplierProductIds).' products matching barcodes');

        if (empty($supplierProductIds)) {
            return [];
        }

        // Step 3: Filter by target products or category codes if specified
        if (! empty($targetProductIds)) {
            $supplierProductIds = array_intersect($supplierProductIds, $targetProductIds);
            \Log::debug('getSupplierProducts Step 3a: After target filter: '.count($supplierProductIds).' products');
        } elseif ($groupFilter !== null) {
            $categoryCodes = [];
            foreach ($groupFilter as $groupKey) {
                $codes = $categoryGroups[$groupKey]['category_codes'] ?? [];
                foreach ($codes as $code) {
                    $categoryCodes[] = $code;
                }
            }
            $categoryCodes = array_values(array_unique(array_filter($categoryCodes)));

            \Log::debug('getSupplierProducts Step 3b: Category codes filter: '.implode(',', $categoryCodes));

            if (empty($categoryCodes)) {
                return [];
            }

            // Filter products by category
            $supplierProductIds = DB::connection('pos')
                ->table('PRODUCTS')
                ->whereIn('ID', $supplierProductIds)
                ->whereIn('CATEGORY', $categoryCodes)
                ->pluck('ID')
                ->toArray();

            \Log::debug('getSupplierProducts Step 3b: After category filter: '.count($supplierProductIds).' products');
        }

        if (empty($supplierProductIds)) {
            return [];
        }

        // Step 4: Get products that are stocked (have 'stocking' records - links via Barcode to Product.CODE)
        $stockedBarcodes = DB::connection('pos')
            ->table('stocking')
            ->whereIn('Barcode', $supplierBarcodes)
            ->distinct()
            ->pluck('Barcode')
            ->toArray();

        \Log::debug('getSupplierProducts Step 4: After stocked filter: '.count($stockedBarcodes).' barcodes');

        if (empty($stockedBarcodes)) {
            return [];
        }

        // Filter product IDs to only those with stocking records
        $stockedProductIds = DB::connection('pos')
            ->table('PRODUCTS')
            ->whereIn('CODE', $stockedBarcodes)
            ->pluck('ID')
            ->toArray();

        \Log::debug('getSupplierProducts Step 4b: Stocked product IDs: '.count($stockedProductIds));

        if (empty($stockedProductIds)) {
            return [];
        }

        return $stockedProductIds;
    }

    /**
     * Calculate sales variance for a product.
     */
    protected function calculateSalesVariance(string $productId): float
    {
        $salesHistory = $this->salesRepository->getProductSalesHistory($productId, 4);

        if (count($salesHistory) < 2) {
            return 1.0; // High variance for insufficient data
        }

        $sales = array_column($salesHistory, 'units');
        $mean = array_sum($sales) / count($sales);

        if ($mean == 0) {
            return 1.0;
        }

        $variance = array_sum(array_map(function ($x) use ($mean) {
            return pow($x - $mean, 2);
        }, $sales)) / count($sales);

        return sqrt($variance) / $mean; // Coefficient of variation
    }

    /**
     * Update order item quantity and track adjustment.
     */
    /**
     * Add a supplier catalogue product to an order on demand.
     *
     * Materialises an OrderItem using the same suggestion logic as generation,
     * marked as added via search. Idempotent: if the product is already on the
     * order the existing item is returned (and optionally re-quantified).
     *
     * @throws \InvalidArgumentException when the order is locked or the product
     *                                   does not belong to the order's supplier.
     */
    public function addProductToOrder(OrderSession $order, string $productId, ?float $quantity = null, bool $isCases = false): OrderItem
    {
        if (! $order->isEditable()) {
            throw new \InvalidArgumentException('Order is not editable.');
        }

        $product = Product::findOrFail($productId);

        // Ensure the product is actually offered by this order's supplier.
        $belongsToSupplier = SupplierLink::where('Barcode', $product->CODE)
            ->where('SupplierID', $order->supplier_id)
            ->exists();

        if (! $belongsToSupplier) {
            throw new \InvalidArgumentException('Product does not belong to this supplier.');
        }

        // Idempotency: never create a duplicate row for the same product.
        $existing = OrderItem::where('order_session_id', $order->id)
            ->where('product_id', $product->ID)
            ->first();

        if ($existing) {
            if ($quantity !== null) {
                // Surfacing a previously-unordered row via search and giving it a quantity is
                // effectively "adding" it — tag it so it lands in the Added group. A row that was
                // already actively ordered and just adjusted stays a generated item.
                $wasUnordered = (float) $existing->final_quantity <= 0;

                $updated = $isCases
                    ? $this->updateOrderItemCases($existing, $quantity)
                    : $this->updateOrderItemQuantity($existing, $quantity);

                if ($wasUnordered && (float) $updated->final_quantity > 0 && ! $updated->added_via_search) {
                    $updated->forceFill(['added_via_search' => true])->save();

                    return $updated->fresh();
                }

                return $updated;
            }

            return $existing;
        }

        $pending = $this->getBulkPendingDeliveryQuantities([$product->ID], $this->resolveIncomingDeliveryIds($order, false));
        $suggestion = $this->calculateProductSuggestion($product, [], [
            'pending_delivery_qty' => $pending[$product->ID] ?? 0,
        ]);
        $caseUnits = (int) ($suggestion['case_units'] ?? 1);
        $unitCost = (float) ($suggestion['unit_cost'] ?? 0);

        if ($quantity === null) {
            $finalQuantity = (float) $suggestion['suggested_quantity'];
            $finalCases = (float) $suggestion['suggested_cases'];
        } elseif ($caseUnits > 1) {
            // Case-ordered products always round up to whole cases.
            $finalCases = $isCases ? ceil($quantity) : ceil($quantity / $caseUnits);
            $finalQuantity = $finalCases * $caseUnits;
        } else {
            $finalQuantity = $quantity;
            $finalCases = $quantity;
        }

        $item = OrderItem::create([
            'order_session_id' => $order->id,
            'product_id' => $product->ID,
            'suggested_quantity' => $suggestion['suggested_quantity'],
            'final_quantity' => $finalQuantity,
            'case_units' => $caseUnits,
            'suggested_cases' => $suggestion['suggested_cases'],
            'final_cases' => $finalCases,
            'unit_cost' => $unitCost,
            'total_cost' => $finalQuantity * $unitCost,
            'review_priority' => $suggestion['review_priority'],
            'auto_approved' => $suggestion['auto_approved'] ? 1 : 0,
            'added_via_search' => true,
            'context_data' => $suggestion['context_data'],
        ]);

        $order->updateTotals();

        return $item->fresh();
    }

    /**
     * Items actually being ordered in a session, keyed by product.
     *
     * A session carries a row for every candidate product, most of them at
     * quantity zero, so "ordered" has to mean a positive final quantity or the
     * zero rows bury everything.
     *
     * product_id is a string column (PRODUCTS.ID), so keyBy is safe here.
     *
     * @return \Illuminate\Database\Eloquent\Collection<string, OrderItem>
     */
    public function orderedItemsByProduct(OrderSession $session): Collection
    {
        return $session->items
            ->filter(fn (OrderItem $item) => (float) $item->final_quantity > 0)
            ->keyBy('product_id');
    }

    /**
     * The shortfall of one order against another, as order_item attribute sets.
     *
     * For each product $from orders, the quantity $to leaves uncovered; products
     * $to does not order at all come across in full. Both the comparison page's
     * preview and the order it creates run through here, so the count on the
     * button is the count that gets created.
     *
     * @return Collection<string, array<string, mixed>>
     */
    public function differenceItems(OrderSession $from, OrderSession $to): Collection
    {
        return $this->differenceItemsFor(
            $this->orderedItemsByProduct($from),
            $this->orderedItemsByProduct($to),
        );
    }

    /**
     * differenceItems() over collections the caller has already keyed by product.
     *
     * @param  Collection<string, OrderItem>  $fromItems
     * @param  Collection<string, OrderItem>  $toItems
     * @return Collection<string, array<string, mixed>>
     */
    public function differenceItemsFor(Collection $fromItems, Collection $toItems): Collection
    {
        return $fromItems
            ->map(fn (OrderItem $source) => $this->differenceSpec($source, $toItems[$source->product_id] ?? null))
            ->filter();
    }

    /**
     * One line's shortfall against the other order's line for the same product.
     *
     * Null when $counterpart already covers $source. The difference card and a
     * single "order the difference" pick on the comparison page both run
     * through here, so they round the same way.
     *
     * @return array<string, mixed>|null
     */
    public function differenceSpec(OrderItem $source, ?OrderItem $counterpart): ?array
    {
        // The decimal casts hand back strings, so every quantity read here
        // needs an explicit (float).
        $covered = (float) ($counterpart->final_quantity ?? 0);
        $shortfall = (float) $source->final_quantity - $covered;

        // Same epsilon compare() splits "changed" from "unchanged" on.
        if ($shortfall < 0.001) {
            return null;
        }

        $caseUnits = max(1, (int) $source->case_units);

        if ($caseUnits > 1) {
            // Case products round up to whole cases, as updateOrderItemQuantity()
            // does. That can exceed the raw shortfall - a 25-unit gap on a
            // 12-pack is 3 cases - which is the honest answer, since part of
            // a case cannot be bought.
            $finalCases = ceil($shortfall / $caseUnits);
            $finalQuantity = $finalCases * $caseUnits;
        } else {
            // Unit products keep the raw shortfall, matching the unit branch
            // of updateOrderItemQuantity(), which also stores it unrounded.
            $finalQuantity = $shortfall;
            $finalCases = $shortfall;
        }

        return $this->copiedItemSpec($source, $finalQuantity, $finalCases, [
            'type' => 'order_difference',
            'from_quantity' => (float) $source->final_quantity,
            'to_quantity' => $covered,
            'raw_shortfall' => $shortfall,
        ]);
    }

    /**
     * Lines picked off the comparison page, copied at their ordered quantity.
     *
     * The lines may come from either compared order; the caller has already
     * checked that no product appears twice. Nothing is re-rounded: a stored
     * line is already case-aligned.
     *
     * @param  Collection<int, OrderItem>  $items
     * @return Collection<int, array<string, mixed>>
     */
    public function selectedItemSpecs(Collection $items): Collection
    {
        return $items
            ->map(function (OrderItem $source) {
                $caseUnits = max(1, (int) $source->case_units);
                $finalQuantity = (float) $source->final_quantity;
                $finalCases = $source->final_cases !== null
                    ? (float) $source->final_cases
                    : ($caseUnits > 1 ? $finalQuantity / $caseUnits : $finalQuantity);

                return $this->copiedItemSpec($source, $finalQuantity, $finalCases, [
                    'type' => 'order_selection',
                    'order_session_id' => $source->order_session_id,
                    'order_item_id' => $source->id,
                ]);
            })
            ->values();
    }

    /**
     * An order_item attribute set copied from a line of another order.
     *
     * Costs, case size, priority and the sales/stock snapshot come from the
     * source line; only the quantity is the caller's.
     *
     * @param  array<string, mixed>  $derivedFrom  Provenance stored under context_data.derived_from
     * @return array<string, mixed>
     */
    private function copiedItemSpec(OrderItem $source, float $finalQuantity, float $finalCases, array $derivedFrom): array
    {
        $caseUnits = max(1, (int) $source->case_units);
        $unitCost = (float) $source->unit_cost;

        return [
            'product_id' => $source->product_id,
            // Suggested matches final so the rows do not read as already
            // adjusted - nobody has changed anything on them yet.
            'suggested_quantity' => $finalQuantity,
            'final_quantity' => $finalQuantity,
            'suggested_cases' => $finalCases,
            'final_cases' => $finalCases,
            'case_units' => $caseUnits,
            'unit_cost' => $unitCost,
            'total_cost' => $finalQuantity * $unitCost,
            'review_priority' => $source->review_priority,
            // Neither flag is inherited: nobody has approved this quantity,
            // and these rows are the order's own content rather than ad-hoc
            // search additions.
            'auto_approved' => false,
            'added_via_search' => false,
            'adjustment_reason' => null,
            // The source's sales and stock snapshot carries over as-is - it
            // is what the buyer was looking at when they chose the line.
            'context_data' => array_merge((array) ($source->context_data ?? []), [
                'derived_from' => $derivedFrom,
            ]),
        ];
    }

    /**
     * Create a draft order holding what one compared order has over another.
     *
     * Returns null when there is nothing to order, i.e. $to already covers every
     * quantity in $from.
     */
    public function createOrderFromDifference(OrderSession $from, OrderSession $to, Carbon $orderDate): ?OrderSession
    {
        if ($from->supplier_id !== $to->supplier_id) {
            throw new \InvalidArgumentException('Orders from different suppliers cannot be differenced.');
        }

        $specs = $this->differenceItems($from, $to);

        if ($specs->isEmpty()) {
            return null;
        }

        $notes = sprintf(
            'Difference between order #%d and order #%d: %d products, %s units. '
            .'Regenerating this order would replace the difference with fresh suggestions.',
            $from->id,
            $to->id,
            $specs->count(),
            $this->formatUnits((float) $specs->sum('final_quantity')),
        );

        return $this->createOrderFromSpecs($from, $orderDate, $specs, $notes);
    }

    /**
     * Create a draft order from lines picked off the comparison page.
     *
     * $items may mix lines from both compared orders (one product at most once,
     * checked by the caller) and are copied at their ordered quantity.
     * $differenceSpecs are lines picked as "the difference between the two
     * orders", already built by differenceSpec(). $template lends its coverage
     * and sales-history settings, as the source order does for a difference.
     *
     * @param  Collection<int, OrderItem>  $items
     * @param  Collection<int, array<string, mixed>>|null  $differenceSpecs
     */
    public function createOrderFromSelectedItems(Collection $items, OrderSession $template, Carbon $orderDate, string $notes, ?Collection $differenceSpecs = null): OrderSession
    {
        $specs = $this->selectedItemSpecs($items)->concat($differenceSpecs ?? []);

        if ($specs->isEmpty()) {
            throw new \InvalidArgumentException('No lines were selected.');
        }

        return $this->createOrderFromSpecs($template, $orderDate, $specs, $notes);
    }

    /**
     * Whole number of units without trailing zeros: 12, 1.5, 0.25.
     */
    public function formatUnits(float $units): string
    {
        return rtrim(rtrim(number_format($units, 3, '.', ''), '0'), '.');
    }

    /**
     * Create a draft session under $template's supplier holding the given lines.
     *
     * @param  Collection<int|string, array<string, mixed>>  $specs  order_item attribute sets, without order_session_id
     */
    private function createOrderFromSpecs(OrderSession $template, Carbon $orderDate, Collection $specs, string $notes): OrderSession
    {
        return DB::transaction(function () use ($template, $orderDate, $specs, $notes) {
            $coverageDays = max(1, (int) ($template->coverage_days ?? 7));

            $orderSession = OrderSession::create([
                'user_id' => Auth::id(),
                'supplier_id' => $template->supplier_id,
                'order_date' => $orderDate,
                'coverage_days' => $coverageDays,
                // Re-anchored to the new delivery date the way duplicate() does:
                // the source order's window may already have closed.
                'coverage_ends_on' => $orderDate->copy()->addDays($coverageDays - 1),
                // Per-category overrides are dates anchored to the source order's
                // delivery date, so they are stale against this one.
                'coverage_overrides' => null,
                'sales_history_weeks' => $template->sales_history_weeks ?? 8,
                // show() diverts to the christmas review whenever this is set, and
                // that page frames items against a christmas window - the wrong
                // lens for an order copied line by line.
                'christmas_comparison_enabled' => false,
                'christmas_window_config' => null,
                'status' => 'draft',
                'notes' => $notes,
            ]);

            foreach ($specs as $spec) {
                // One create() per row rather than the chunked insert() generation
                // uses: these orders run to tens of rows, and the model casts
                // encode context_data for us.
                OrderItem::create($spec + ['order_session_id' => $orderSession->id]);
            }

            $orderSession->updateTotals();

            return $orderSession;
        });
    }

    public function updateOrderItemQuantity(OrderItem $orderItem, float $newQuantity, ?string $reason = null): OrderItem
    {
        $originalQuantity = $orderItem->final_quantity;

        // If this is a case product, calculate the case quantity from the unit quantity
        if ($orderItem->case_units > 1) {
            $newCases = ceil($newQuantity / $orderItem->case_units);
            $actualQuantity = $newCases * $orderItem->case_units;

            $orderItem->update([
                'final_cases' => $newCases,
                'final_quantity' => $actualQuantity,
                'total_cost' => $actualQuantity * $orderItem->unit_cost,
                'adjustment_reason' => $reason,
            ]);
        } else {
            // For unit products, update normally
            $orderItem->update([
                'final_cases' => $newQuantity,
                'final_quantity' => $newQuantity,
                'total_cost' => $newQuantity * $orderItem->unit_cost,
                'adjustment_reason' => $reason,
            ]);
        }

        // Track adjustment for learning. Skip when there is no suggested baseline:
        // the adjustment factor (final / suggested) is undefined for a zero suggestion,
        // would overflow adjustment_factor decimal(5,4), and would poison the learning average.
        if ($orderItem->suggested_quantity > 0 && abs($orderItem->final_quantity - $orderItem->suggested_quantity) > 0.001) {
            OrderAdjustment::create([
                'product_id' => $orderItem->product_id,
                'user_id' => Auth::id(),
                'original_quantity' => $orderItem->suggested_quantity,
                'adjusted_quantity' => $orderItem->final_quantity,
                'adjustment_factor' => $orderItem->final_quantity / max(0.001, $orderItem->suggested_quantity),
                'context_data' => $orderItem->context_data,
                'order_date' => $orderItem->orderSession->order_date,
                'reason' => $reason,
            ]);
        }

        // Update session totals
        $orderItem->orderSession->updateTotals();

        return $orderItem->fresh();
    }

    /**
     * Update order item by case quantity (for case products).
     */
    public function updateOrderItemCases(OrderItem $orderItem, float $newCases, ?string $reason = null): OrderItem
    {
        if ($orderItem->case_units <= 1) {
            // For unit products, treat cases as units
            return $this->updateOrderItemQuantity($orderItem, $newCases, $reason);
        }

        $newQuantity = $newCases * $orderItem->case_units;

        $orderItem->update([
            'final_cases' => $newCases,
            'final_quantity' => $newQuantity,
            'total_cost' => $newQuantity * $orderItem->unit_cost,
            'adjustment_reason' => $reason,
        ]);

        // Track adjustment for learning. Skip when there is no suggested baseline:
        // the adjustment factor (final / suggested) is undefined for a zero suggestion,
        // would overflow adjustment_factor decimal(5,4), and would poison the learning average.
        if ($orderItem->suggested_quantity > 0 && abs($orderItem->final_quantity - $orderItem->suggested_quantity) > 0.001) {
            OrderAdjustment::create([
                'product_id' => $orderItem->product_id,
                'user_id' => Auth::id(),
                'original_quantity' => $orderItem->suggested_quantity,
                'adjusted_quantity' => $orderItem->final_quantity,
                'adjustment_factor' => $orderItem->final_quantity / max(0.001, $orderItem->suggested_quantity),
                'context_data' => $orderItem->context_data,
                'order_date' => $orderItem->orderSession->order_date,
                'reason' => $reason,
            ]);
        }

        // Update session totals
        $orderItem->orderSession->updateTotals();

        return $orderItem->fresh();
    }

    /**
     * Update order item cost and recalculate totals.
     */
    public function updateOrderItemCost(OrderItem $orderItem, float $newCost): OrderItem
    {
        $orderItem->update([
            'unit_cost' => $newCost,
            'total_cost' => $orderItem->final_quantity * $newCost,
        ]);

        // Update session totals
        $orderItem->orderSession->updateTotals();

        return $orderItem->fresh();
    }

    /**
     * Export order session to CSV format.
     */
    public function exportToCsv(OrderSession $orderSession): string
    {
        $items = $orderSession->items()
            ->with('product')
            ->where('final_quantity', '>', 0)
            ->get();

        $items = $items->sortBy(function ($item) {
            return $item->case_units > 1 ? (float) $item->final_cases : 0;
        })->values();

        $csv = "Code,Cases,Units,Content,Description,Price,Sale,Total\n";

        foreach ($items as $item) {
            $product = $item->product;
            // A product deleted from the POS since generation cannot be ordered; skip it rather than crash.
            if (! $product) {
                continue;
            }
            $supplierLink = $product->supplierLinks
                ->where('SupplierID', $orderSession->supplier_id)
                ->first();

            $code = $supplierLink?->SupplierCode ?? $product->CODE;
            $description = $product->NAME;

            $caseDisplay = $item->case_units > 1 ? $item->final_cases : '';
            $unitDisplay = $item->final_quantity;

            $unitPrice = $item->unit_cost;
            $total = $item->total_cost;

            // Content description shows case information
            $content = $item->case_units > 1
                ? "Case of {$item->case_units}"
                : ($product->PACKAGE_SIZE ?? '1 unit');

            $csv .= sprintf(
                "%s,%.3f,%.3f,\"%s\",\"%s\",%.2f,%.2f,%.2f\n",
                $code,
                $caseDisplay !== '' ? $caseDisplay : 0,
                $unitDisplay,
                $content,
                $description,
                $unitPrice,
                $unitPrice, // Sale price (same as unit price for now)
                $total
            );
        }

        return $csv;
    }

    /**
     * Complete an order session.
     */
    public function completeOrderSession(OrderSession $orderSession): OrderSession
    {
        $orderSession->update(['status' => 'completed']);

        // Here you could add integration with external systems
        // such as submitting to supplier APIs, updating forecasts, etc.

        return $orderSession;
    }

    /**
     * Get last sale date for a product.
     */
    protected function getLastSaleDate(string $productId): ?string
    {
        $lastSale = \DB::connection('pos')
            ->table('STOCKDIARY')
            ->where('PRODUCT', $productId)
            ->where('REASON', -1) // Sales transactions
            ->orderBy('DATENEW', 'desc')
            ->first();

        return $lastSale ? Carbon::parse($lastSale->DATENEW)->format('Y-m-d') : null;
    }

    /**
     * Update product review priority setting.
     */
    public function updateProductPriority(string $productId, string $priority): ProductOrderSetting
    {
        $setting = ProductOrderSetting::firstOrNew(['product_id' => $productId]);

        $setting->review_priority = $priority;
        $setting->auto_approve = $priority === 'safe';
        $setting->last_updated = now();

        $setting->save();

        return $setting;
    }

    /**
     * Get recent purchase price from stock diary.
     */
    protected function getRecentPurchasePrice(string $productId): ?float
    {
        // Look for recent stock entries with positive REASON (purchases/deliveries)
        // and get the most recent PRICE
        $recentPurchase = \DB::connection('pos')
            ->table('STOCKDIARY')
            ->where('PRODUCT', $productId)
            ->where('REASON', '>', 0) // Positive reasons are typically purchases/stock increases
            ->where('PRICE', '>', 0) // Only entries with a valid price
            ->orderBy('DATENEW', 'desc')
            ->first();

        return $recentPurchase?->PRICE;
    }

    /**
     * Determine the source of cost data for debugging.
     */
    protected function getCostSource($supplierLink, $product, float $unitCost): string
    {
        if ($product->PRICEBUY > 0) {
            return 'purchase_price'; // Primary: Purchase price per unit
        }

        if ($supplierLink?->Cost > 0) {
            return 'supplier_link'; // Secondary: Supplier-specific cost
        }

        if ($product->SELLPRICE > 0) {
            return 'retail_price'; // Tertiary: Retail price (not ideal for ordering)
        }

        if ($unitCost > 0) {
            return 'recent_purchase'; // Fallback: From purchase history
        }

        return 'no_cost_data';
    }

    /**
     * Get order statistics.
     */
    public function getOrderStatistics(OrderSession $orderSession): array
    {
        $items = $orderSession->items;

        return [
            'total_items' => $items->count(),
            'review_items' => $items->where('review_priority', 'review')->count(),
            'safe_items' => $items->where('review_priority', 'safe')->count(),
            'standard_items' => $items->where('review_priority', 'standard')->count(),
            'auto_approved_items' => $items->where('auto_approved', true)->count(),
            'adjusted_items' => $items->filter(fn ($item) => $item->wasAdjusted())->count(),
            'total_value' => $orderSession->total_value,
            'avg_item_value' => $items->count() > 0 ? $orderSession->total_value / $items->count() : 0,
        ];
    }
}
