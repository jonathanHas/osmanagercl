<?php

namespace App\Repositories;

use App\Models\Product;
use App\Models\SalesDailySummary;
use App\Models\SalesMonthlySummary;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OptimizedSalesRepository
{
    /**
     * Get ALL STORE sales data for date range - 100x faster than cross-database queries
     */
    public function getAllSalesByDateRange(Carbon $startDate, Carbon $endDate): Collection
    {
        return SalesDailySummary::forDateRange($startDate, $endDate)
            ->orderBy('sale_date', 'asc')
            ->orderBy('total_revenue', 'desc')
            ->get();
    }

    /**
     * Units and revenue per F&V product over a period, for the F&V order.
     *
     * One row per product_id. The summary stores the product's name, code and category
     * as they were on each day, so grouping by any of them splits a product that was
     * renamed inside the period into two rows. Take those from the live product instead.
     */
    public function getFruitVegOrderTotals(Carbon $startDate, Carbon $endDate): Collection
    {
        return SalesDailySummary::query()
            ->whereIn('category_id', ['SUB1', 'SUB2', 'SUB3'])
            ->whereBetween('sale_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->selectRaw('product_id, SUM(total_units) as total_units, SUM(total_revenue) as total_revenue')
            ->groupBy('product_id')
            ->toBase()
            ->get();
    }

    /**
     * Summarised F&V sales per product for the F&V sales page, both days included.
     *
     * One row per product_id (see getFruitVegOrderTotals for why). The stored name, code
     * and category are returned only as a fallback for a product since deleted from the till.
     */
    public function getFruitVegProductTotals(Carbon $startDate, Carbon $endDate): Collection
    {
        return $this->fruitVegBetween($startDate, $endDate)
            ->selectRaw('
                product_id,
                MAX(product_code) as product_code,
                MAX(product_name) as product_name,
                MAX(category_id) as category_id,
                SUM(total_units) as total_units,
                SUM(total_revenue) as total_revenue,
                SUM(transaction_count) as line_count
            ')
            ->groupBy('product_id')
            ->toBase()
            ->get();
    }

    /**
     * Summarised F&V sales per day, both days included; one product's when $productId is given.
     */
    public function getFruitVegDayTotals(Carbon $startDate, Carbon $endDate, ?string $productId = null): Collection
    {
        return $this->fruitVegBetween($startDate, $endDate)
            ->when($productId !== null, fn ($query) => $query->where('product_id', $productId))
            ->selectRaw('
                sale_date,
                SUM(total_units) as daily_units,
                SUM(total_revenue) as daily_revenue,
                SUM(transaction_count) as line_count,
                COUNT(DISTINCT product_id) as products_sold
            ')
            ->groupBy('sale_date')
            ->orderBy('sale_date')
            ->toBase()
            ->get();
    }

    /**
     * Half-open date range, so it reads the same whether sale_date is stored as a date
     * (MySQL) or a date-time string (SQLite tests), and can use the sale_date index.
     */
    private function fruitVegBetween(Carbon $startDate, Carbon $endDate)
    {
        return SalesDailySummary::fruitVeg()
            ->where('sale_date', '>=', $startDate->format('Y-m-d'))
            ->where('sale_date', '<', $endDate->copy()->addDay()->format('Y-m-d'));
    }

    /**
     * Get aggregated ALL STORE sales statistics - instant response
     */
    public function getAllSalesStats(Carbon $startDate, Carbon $endDate): array
    {
        $stats = SalesDailySummary::forDateRange($startDate, $endDate)
            ->selectRaw('
                SUM(total_units) as total_units,
                SUM(total_revenue) as total_revenue,
                AVG(avg_price) as avg_price,
                COUNT(DISTINCT product_id) as unique_products,
                SUM(transaction_count) as total_transactions
            ')
            ->first();

        $categoryBreakdown = SalesDailySummary::forDateRange($startDate, $endDate)
            ->selectRaw('category_id, SUM(total_revenue) as revenue, COUNT(DISTINCT product_id) as products')
            ->groupBy('category_id')
            ->orderBy('revenue', 'desc')
            ->get()
            ->map(function ($item) {
                return [
                    'category_id' => $item->category_id,
                    'category_name' => $this->getCategoryName($item->category_id),
                    'revenue' => (float) $item->revenue,
                    'products' => (int) $item->products,
                ];
            });

        return [
            'total_units' => (float) $stats->total_units ?? 0,
            'total_revenue' => (float) $stats->total_revenue ?? 0,
            'avg_price' => (float) $stats->avg_price ?? 0,
            'unique_products' => (int) $stats->unique_products ?? 0,
            'total_transactions' => (int) $stats->total_transactions ?? 0,
            'category_breakdown' => $categoryBreakdown,
        ];
    }

    /**
     * Get ALL STORE daily sales for charts - instant response
     */
    public function getAllDailySales(Carbon $startDate, Carbon $endDate): Collection
    {
        return SalesDailySummary::forDateRange($startDate, $endDate)
            ->selectRaw('
                DATE(sale_date) as sale_date,
                SUM(total_units) as daily_units,
                SUM(total_revenue) as daily_revenue,
                COUNT(DISTINCT product_id) as daily_products,
                SUM(transaction_count) as daily_transactions
            ')
            ->groupByRaw('DATE(sale_date)')
            ->orderByRaw('DATE(sale_date) asc')
            ->get();
    }

    /**
     * Get top selling ALL STORE products - instant response
     */
    public function getTopAllProducts(Carbon $startDate, Carbon $endDate, int $limit = 10): Collection
    {
        return SalesDailySummary::forDateRange($startDate, $endDate)
            ->selectRaw('
                product_id,
                product_code,
                product_name,
                category_id,
                SUM(total_units) as total_units,
                SUM(total_revenue) as total_revenue,
                SUM(transaction_count) as total_transactions,
                AVG(avg_price) as avg_price
            ')
            ->groupBy('product_id', 'product_code', 'product_name', 'category_id')
            ->orderBy('total_revenue', 'desc')
            ->limit($limit)
            ->get()
            ->map(function ($product) {
                $product->category_name = $this->getCategoryName($product->category_id);

                return $product;
            });
    }

    /**
     * Get category performance for ALL STORE - instant response
     */
    public function getAllCategoryPerformance(Carbon $startDate, Carbon $endDate): Collection
    {
        return SalesDailySummary::forDateRange($startDate, $endDate)
            ->selectRaw('
                category_id,
                SUM(total_units) as total_units,
                SUM(total_revenue) as total_revenue,
                COUNT(DISTINCT product_id) as unique_products,
                SUM(transaction_count) as total_transactions,
                AVG(avg_price) as avg_price
            ')
            ->groupBy('category_id')
            ->orderBy('total_revenue', 'desc')
            ->get()
            ->map(function ($category) {
                $category->category_name = $this->getCategoryName($category->category_id);

                return $category;
            });
    }

    /**
     * Get category name mapping
     */
    private function getCategoryName(string $categoryId): string
    {
        return match ($categoryId) {
            'SUB1' => 'Fruits',
            'SUB2' => 'Vegetables',
            'SUB3' => 'Veg Barcoded',
            default => 'Category '.$categoryId
        };
    }

    /**
     * Get F&V sales data for date range - 100x faster than cross-database queries
     *
     * @deprecated Use getAllSalesByDateRange for full store data
     */
    public function getFruitVegSalesByDateRange(Carbon $startDate, Carbon $endDate): Collection
    {
        return SalesDailySummary::fruitVeg()
            ->forDateRange($startDate, $endDate)
            ->orderBy('sale_date', 'asc')
            ->orderBy('total_units', 'desc')
            ->get();
    }

    /**
     * Get aggregated F&V sales statistics - instant response
     */
    public function getFruitVegSalesStats(Carbon $startDate, Carbon $endDate): array
    {
        $stats = SalesDailySummary::fruitVeg()
            ->forDateRange($startDate, $endDate)
            ->selectRaw('
                SUM(total_units) as total_units,
                SUM(total_revenue) as total_revenue,
                COUNT(DISTINCT product_id) as unique_products,
                SUM(transaction_count) as total_transactions
            ')
            ->first();

        $categoryBreakdown = SalesDailySummary::fruitVeg()
            ->forDateRange($startDate, $endDate)
            ->selectRaw('
                category_id,
                SUM(total_units) as category_units,
                SUM(total_revenue) as category_revenue
            ')
            ->groupBy('category_id')
            ->get()
            ->mapWithKeys(function ($item) {
                $categoryName = match ($item->category_id) {
                    'SUB1' => 'Fruits',
                    'SUB2' => 'Vegetables',
                    'SUB3' => 'Veg Barcoded',
                    default => 'Other'
                };

                return [$categoryName => [
                    'units' => (float) $item->category_units,
                    'revenue' => (float) $item->category_revenue,
                ]];
            });

        return [
            'total_units' => (float) ($stats->total_units ?? 0),
            'total_revenue' => (float) ($stats->total_revenue ?? 0),
            'unique_products' => (int) ($stats->unique_products ?? 0),
            'total_transactions' => (int) ($stats->total_transactions ?? 0),
            'category_breakdown' => $categoryBreakdown,
        ];
    }

    /**
     * Get daily sales breakdown - optimized for charts
     */
    public function getFruitVegDailySales(Carbon $startDate, Carbon $endDate): Collection
    {
        return SalesDailySummary::fruitVeg()
            ->forDateRange($startDate, $endDate)
            ->selectRaw('
                sale_date,
                SUM(total_units) as daily_units,
                SUM(total_revenue) as daily_revenue,
                COUNT(DISTINCT product_id) as products_sold
            ')
            ->groupBy('sale_date')
            ->orderBy('sale_date', 'asc')
            ->get();
    }

    /**
     * Get top selling F&V products - instant response
     */
    public function getTopFruitVegProducts(Carbon $startDate, Carbon $endDate, int $limit = 10): Collection
    {
        return SalesDailySummary::fruitVeg()
            ->forDateRange($startDate, $endDate)
            ->selectRaw('
                product_id,
                product_code,
                product_name,
                category_id,
                SUM(total_units) as total_units,
                SUM(total_revenue) as total_revenue,
                AVG(avg_price) as avg_price
            ')
            ->groupBy('product_id', 'product_code', 'product_name', 'category_id')
            ->orderByDesc('total_units')
            ->limit($limit)
            ->get();
    }

    /**
     * Get monthly sales trends - optimized using monthly summaries
     */
    public function getMonthlyFruitVegTrends(int $year): Collection
    {
        return SalesMonthlySummary::fruitVeg()
            ->where('year', $year)
            ->selectRaw('
                month,
                SUM(total_units) as monthly_units,
                SUM(total_revenue) as monthly_revenue,
                COUNT(DISTINCT product_id) as unique_products
            ')
            ->groupBy('month')
            ->orderBy('month')
            ->get();
    }

    /**
     * Get category performance comparison
     */
    public function getCategoryPerformance(Carbon $startDate, Carbon $endDate): Collection
    {
        return SalesDailySummary::fruitVeg()
            ->forDateRange($startDate, $endDate)
            ->selectRaw('
                category_id,
                SUM(total_units) as total_units,
                SUM(total_revenue) as total_revenue,
                AVG(avg_price) as avg_price,
                COUNT(DISTINCT product_id) as unique_products,
                COUNT(DISTINCT sale_date) as active_days
            ')
            ->groupBy('category_id')
            ->orderByDesc('total_revenue')
            ->get()
            ->map(function ($item) {
                $item->category_name = match ($item->category_id) {
                    'SUB1' => 'Fruits',
                    'SUB2' => 'Vegetables',
                    'SUB3' => 'Veg Barcoded',
                    default => 'Other'
                };

                return $item;
            });
    }

    /**
     * Get product performance over time
     */
    public function getProductTrends(string $productId, Carbon $startDate, Carbon $endDate): Collection
    {
        return SalesDailySummary::where('product_id', $productId)
            ->forDateRange($startDate, $endDate)
            ->select('sale_date', 'total_units', 'total_revenue', 'avg_price', 'transaction_count')
            ->orderBy('sale_date')
            ->get();
    }

    /**
     * Get daily sales data for a specific product
     */
    public function getProductDailySales(string $productId, Carbon $startDate, Carbon $endDate): Collection
    {
        return SalesDailySummary::where('product_id', $productId)
            ->forDateRange($startDate, $endDate)
            ->select('sale_date', 'total_units as daily_units', 'total_revenue as daily_revenue', 'avg_price', 'transaction_count')
            ->orderBy('sale_date')
            ->get();
    }

    /**
     * Get sales summary for date range with totals
     */
    public function getSalesSummary(Carbon $startDate, Carbon $endDate): array
    {
        $summary = SalesDailySummary::fruitVeg()
            ->forDateRange($startDate, $endDate)
            ->selectRaw('
                COUNT(DISTINCT sale_date) as active_days,
                COUNT(DISTINCT product_id) as unique_products,
                SUM(total_units) as total_units,
                SUM(total_revenue) as total_revenue,
                SUM(transaction_count) as total_transactions,
                AVG(avg_price) as overall_avg_price
            ')
            ->first();

        $dailyAverage = $summary->active_days > 0 ? [
            'daily_units' => $summary->total_units / $summary->active_days,
            'daily_revenue' => $summary->total_revenue / $summary->active_days,
            'daily_transactions' => $summary->total_transactions / $summary->active_days,
        ] : [
            'daily_units' => 0,
            'daily_revenue' => 0,
            'daily_transactions' => 0,
        ];

        return [
            'period' => [
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
                'days' => $startDate->diffInDays($endDate) + 1,
                'active_days' => (int) $summary->active_days,
            ],
            'totals' => [
                'units' => (float) $summary->total_units,
                'revenue' => (float) $summary->total_revenue,
                'transactions' => (int) $summary->total_transactions,
                'unique_products' => (int) $summary->unique_products,
                'avg_price' => (float) $summary->overall_avg_price,
            ],
            'daily_averages' => [
                'units' => round($dailyAverage['daily_units'], 2),
                'revenue' => round($dailyAverage['daily_revenue'], 2),
                'transactions' => round($dailyAverage['daily_transactions'], 2),
            ],
        ];
    }

    // ============================================================================
    // Coffee-Specific Methods
    // ============================================================================

    /**
     * Get coffee sales by date range - optimized with pre-aggregated data
     */
    public function getCoffeeSalesByDateRange(Carbon $startDate, Carbon $endDate): Collection
    {
        return SalesDailySummary::coffee()
            ->forDateRange($startDate, $endDate)
            ->orderBy('sale_date', 'asc')
            ->orderBy('total_units', 'desc')
            ->get();
    }

    /**
     * Get coffee sales statistics - instant response
     */
    public function getCoffeeSalesStats(Carbon $startDate, Carbon $endDate): array
    {
        $stats = SalesDailySummary::coffee()
            ->forDateRange($startDate, $endDate)
            ->selectRaw('
                SUM(total_units) as total_units,
                SUM(total_revenue) as total_revenue,
                COUNT(DISTINCT product_id) as unique_products,
                SUM(transaction_count) as total_transactions
            ')
            ->first();

        // Get category breakdown for coffee types
        $categoryBreakdown = SalesDailySummary::coffee()
            ->forDateRange($startDate, $endDate)
            ->selectRaw('
                category_id,
                SUM(total_units) as category_units,
                SUM(total_revenue) as category_revenue
            ')
            ->groupBy('category_id')
            ->get()
            ->mapWithKeys(function ($item) {
                $categoryName = match ($item->category_id) {
                    '080' => 'Coffee',
                    '081' => 'Coffee Fresh',
                    default => 'Other Coffee'
                };

                return [$categoryName => [
                    'units' => (float) $item->category_units,
                    'revenue' => (float) $item->category_revenue,
                ]];
            });

        return [
            'total_units' => (float) ($stats->total_units ?? 0),
            'total_revenue' => (float) ($stats->total_revenue ?? 0),
            'unique_products' => (int) ($stats->unique_products ?? 0),
            'total_transactions' => (int) ($stats->total_transactions ?? 0),
            'category_breakdown' => $categoryBreakdown,
        ];
    }

    /**
     * Get daily coffee sales breakdown - optimized for charts
     */
    public function getCoffeeDailySales(Carbon $startDate, Carbon $endDate): Collection
    {
        return SalesDailySummary::coffee()
            ->forDateRange($startDate, $endDate)
            ->selectRaw('
                sale_date,
                SUM(total_units) as daily_units,
                SUM(total_revenue) as daily_revenue,
                COUNT(DISTINCT product_id) as products_sold
            ')
            ->groupBy('sale_date')
            ->orderBy('sale_date', 'asc')
            ->get();
    }

    /**
     * Get top selling coffee products - instant response
     */
    public function getTopCoffeeProducts(Carbon $startDate, Carbon $endDate, int $limit = 10): Collection
    {
        return SalesDailySummary::coffee()
            ->forDateRange($startDate, $endDate)
            ->selectRaw('
                product_id,
                product_code,
                product_name,
                category_id,
                SUM(total_units) as total_units,
                SUM(total_revenue) as total_revenue,
                AVG(avg_price) as avg_price
            ')
            ->groupBy('product_id', 'product_code', 'product_name', 'category_id')
            ->orderByDesc('total_units')
            ->limit($limit)
            ->get();
    }

    /**
     * Get monthly coffee sales trends - optimized using monthly summaries
     */
    public function getMonthlyCoffeeTrends(int $year): Collection
    {
        return SalesMonthlySummary::coffee()
            ->where('year', $year)
            ->selectRaw('
                month,
                SUM(total_units) as monthly_units,
                SUM(total_revenue) as monthly_revenue,
                COUNT(DISTINCT product_id) as unique_products
            ')
            ->groupBy('month')
            ->orderBy('month')
            ->get();
    }

    /**
     * Get coffee category performance comparison
     */
    public function getCoffeeCategoryPerformance(Carbon $startDate, Carbon $endDate): Collection
    {
        return SalesDailySummary::coffee()
            ->forDateRange($startDate, $endDate)
            ->selectRaw('
                category_id,
                SUM(total_units) as total_units,
                SUM(total_revenue) as total_revenue,
                AVG(avg_price) as avg_price,
                COUNT(DISTINCT product_id) as unique_products,
                COUNT(DISTINCT sale_date) as active_days
            ')
            ->groupBy('category_id')
            ->orderByDesc('total_revenue')
            ->get()
            ->map(function ($item) {
                $item->category_name = match ($item->category_id) {
                    '080' => 'Coffee',
                    '081' => 'Coffee Fresh',
                    default => 'Other Coffee'
                };

                return $item;
            });
    }

    /**
     * Generic category sales statistics - works with any category
     */
    public function getCategorySalesStats(array $categoryIds, Carbon $startDate, Carbon $endDate): array
    {
        $stats = SalesDailySummary::whereIn('category_id', $categoryIds)
            ->forDateRange($startDate, $endDate)
            ->selectRaw('
                SUM(total_units) as total_units,
                SUM(total_revenue) as total_revenue,
                COUNT(DISTINCT product_id) as unique_products,
                SUM(transaction_count) as total_transactions
            ')
            ->first();

        return [
            'total_units' => (float) ($stats->total_units ?? 0),
            'total_revenue' => (float) ($stats->total_revenue ?? 0),
            'unique_products' => (int) ($stats->unique_products ?? 0),
            'total_transactions' => (int) ($stats->total_transactions ?? 0),
            'avg_transaction_value' => $stats->total_transactions > 0
                ? round($stats->total_revenue / $stats->total_transactions, 2)
                : 0,
        ];
    }

    /**
     * Get top selling products for any category
     */
    public function getTopCategoryProducts(array $categoryIds, Carbon $startDate, Carbon $endDate, int $limit = 50): Collection
    {
        return SalesDailySummary::whereIn('category_id', $categoryIds)
            ->forDateRange($startDate, $endDate)
            ->selectRaw('
                product_id,
                product_code,
                product_name,
                category_id,
                SUM(total_units) as total_units,
                SUM(total_revenue) as total_revenue,
                AVG(avg_price) as avg_price
            ')
            ->groupBy('product_id', 'product_code', 'product_name', 'category_id')
            ->orderByDesc('total_units')
            ->limit($limit)
            ->get();
    }

    /**
     * Get daily sales breakdown for any category
     */
    public function getCategoryDailySales(array $categoryIds, Carbon $startDate, Carbon $endDate): Collection
    {
        return SalesDailySummary::whereIn('category_id', $categoryIds)
            ->forDateRange($startDate, $endDate)
            ->selectRaw('
                sale_date,
                SUM(total_units) as daily_units,
                SUM(total_revenue) as daily_revenue,
                COUNT(DISTINCT product_id) as products_sold
            ')
            ->groupBy('sale_date')
            ->orderBy('sale_date')
            ->get();
    }

    /**
     * Get all products with sales data for a category (not just top sellers)
     */
    public function getAllCategoryProductsSales(array $categoryIds, Carbon $startDate, Carbon $endDate): Collection
    {
        // First get products with sales
        $productsWithSales = SalesDailySummary::whereIn('category_id', $categoryIds)
            ->forDateRange($startDate, $endDate)
            ->selectRaw('
                product_id,
                product_code,
                product_name,
                category_id,
                SUM(total_units) as total_units,
                SUM(total_revenue) as total_revenue,
                AVG(avg_price) as avg_price
            ')
            ->groupBy('product_id', 'product_code', 'product_name', 'category_id')
            ->orderByDesc('total_units')
            ->get();

        // Then get all products from the category (including those without sales)
        $allProducts = Product::whereIn('CATEGORY', $categoryIds)
            ->get()
            ->map(function ($product) use ($productsWithSales) {
                // Check if this product has sales data
                $salesData = $productsWithSales->firstWhere('product_id', $product->ID);

                if ($salesData) {
                    return $salesData;
                }

                // If no sales, return product with zero sales
                return (object) [
                    'product_id' => $product->ID,
                    'product_code' => $product->CODE,
                    'product_name' => $product->NAME,
                    'category_id' => $product->CATEGORY,
                    'total_units' => 0,
                    'total_revenue' => 0,
                    'avg_price' => $product->PRICESELL * (1 + $product->getVatRate()),
                ];
            });

        // Sort by units sold (descending), then by name
        return $allProducts->sortBy([
            ['total_units', 'desc'],
            ['product_name', 'asc'],
        ])->values();
    }

    /**
     * Get monthly trends for any category
     */
    public function getMonthlyCategoryTrends(array $categoryIds, int $year): Collection
    {
        return SalesMonthlySummary::whereIn('category_id', $categoryIds)
            ->where('year', $year)
            ->selectRaw('
                month,
                SUM(total_units) as monthly_units,
                SUM(total_revenue) as monthly_revenue,
                COUNT(DISTINCT product_id) as unique_products
            ')
            ->groupBy('month')
            ->orderBy('month')
            ->get();
    }

    /**
     * Get category performance comparison across multiple categories
     */
    public function getCategoryPerformanceComparison(array $categoryIds, Carbon $startDate, Carbon $endDate): Collection
    {
        return SalesDailySummary::whereIn('category_id', $categoryIds)
            ->forDateRange($startDate, $endDate)
            ->selectRaw('
                category_id,
                SUM(total_units) as total_units,
                SUM(total_revenue) as total_revenue,
                AVG(avg_price) as avg_price,
                COUNT(DISTINCT product_id) as unique_products,
                COUNT(DISTINCT sale_date) as active_days
            ')
            ->groupBy('category_id')
            ->orderByDesc('total_revenue')
            ->get();
    }

    // ============================================================================
    // Product Health Dashboard Methods
    // ============================================================================

    /**
     * Get "Good Sellers Gone Silent" - high historical performers with no recent sales
     * Critical for identifying operational issues with proven sellers
     */
    public function getGoodSellersGoneSilent(array $categoryIds, int $limit = 8): Collection
    {
        // Get historical high performers (top quartile from last 6 months)
        $sixMonthsAgo = Carbon::now()->subMonths(6);
        $twoWeeksAgo = Carbon::now()->subWeeks(2);

        // Find products with strong historical performance
        $historicalPerformers = SalesDailySummary::whereIn('category_id', $categoryIds)
            ->forDateRange($sixMonthsAgo, $twoWeeksAgo)
            ->selectRaw('
                product_id,
                product_code,
                product_name,
                category_id,
                SUM(total_units) as historical_units,
                MAX(sale_date) as last_sale_date,
                COUNT(DISTINCT sale_date) as active_days
            ')
            ->groupBy('product_id', 'product_code', 'product_name', 'category_id')
            ->having('active_days', '>=', 30) // Must have sold on at least 30 days
            ->having('historical_units', '>=', 50) // Must have sold at least 50 units total
            ->get();

        // Filter to those with NO sales in last 7 days
        $sevenDaysAgo = Carbon::now()->subDays(7);
        $recentSalesProductIds = SalesDailySummary::whereIn('category_id', $categoryIds)
            ->forDateRange($sevenDaysAgo, Carbon::now())
            ->pluck('product_id')
            ->unique();

        return $historicalPerformers
            ->reject(function ($product) use ($recentSalesProductIds) {
                return $recentSalesProductIds->contains($product->product_id);
            })
            ->sortByDesc('historical_units')
            ->take($limit)
            ->values()
            ->map(function ($product) {
                $product->days_since_last_sale = Carbon::parse($product->last_sale_date)->diffInDays(Carbon::now());
                $product->daily_average = round($product->historical_units / $product->active_days, 2);

                // Add stock level
                $productModel = Product::find($product->product_id);
                $product->current_stock = $productModel ? $productModel->getCurrentStock() : null;

                return $product;
            });
    }

    /**
     * Get "Slow Movers" - products with lowest sales velocity currently in stock
     */
    public function getSlowMovingProducts(array $categoryIds, int $limit = 8): Collection
    {
        $twoMonthsAgo = Carbon::now()->subMonths(2);

        return SalesDailySummary::whereIn('category_id', $categoryIds)
            ->forDateRange($twoMonthsAgo, Carbon::now())
            ->selectRaw('
                product_id,
                product_code,
                product_name,
                category_id,
                SUM(total_units) as total_units,
                COUNT(DISTINCT sale_date) as active_days,
                SUM(total_revenue) as total_revenue
            ')
            ->groupBy('product_id', 'product_code', 'product_name', 'category_id')
            ->having('total_units', '>', 0) // Must have some sales
            ->get()
            ->map(function ($product) {
                $product->daily_velocity = round($product->total_units / 60, 3); // Units per day over 60 days

                // Add stock level
                $productModel = Product::find($product->product_id);
                $product->current_stock = $productModel ? $productModel->getCurrentStock() : null;

                return $product;
            })
            ->sortBy('daily_velocity')
            ->take($limit)
            ->values();
    }

    /**
     * Get "Stagnant Stock" - products with zero sales in last 30 days
     */
    public function getStagnantStock(array $categoryIds, int $limit = 8): Collection
    {
        $thirtyDaysAgo = Carbon::now()->subDays(30);
        $sixtyDaysAgo = Carbon::now()->subDays(60);

        // Get products that had sales 30-60 days ago
        $previousPeriodProducts = SalesDailySummary::whereIn('category_id', $categoryIds)
            ->forDateRange($sixtyDaysAgo, $thirtyDaysAgo)
            ->selectRaw('
                product_id,
                product_code,
                product_name,
                category_id,
                MAX(sale_date) as last_sale_date,
                SUM(total_units) as previous_units
            ')
            ->groupBy('product_id', 'product_code', 'product_name', 'category_id')
            ->get();

        // Filter out products that had sales in last 30 days
        $recentSalesProductIds = SalesDailySummary::whereIn('category_id', $categoryIds)
            ->forDateRange($thirtyDaysAgo, Carbon::now())
            ->pluck('product_id')
            ->unique();

        return $previousPeriodProducts
            ->reject(function ($product) use ($recentSalesProductIds) {
                return $recentSalesProductIds->contains($product->product_id);
            })
            ->sortByDesc('previous_units')
            ->take($limit)
            ->values()
            ->map(function ($product) {
                $product->days_since_last_sale = Carbon::parse($product->last_sale_date)->diffInDays(Carbon::now());

                // Add stock level
                $productModel = Product::find($product->product_id);
                $product->current_stock = $productModel ? $productModel->getCurrentStock() : null;

                return $product;
            });
    }

    /**
     * Get "Inventory Alerts" - reorder alerts and overstock alerts
     */
    public function getInventoryAlerts(array $categoryIds, int $limit = 8): Collection
    {
        $thirtyDaysAgo = Carbon::now()->subDays(30);

        // Get products with sales velocity data
        $productsWithVelocity = SalesDailySummary::whereIn('category_id', $categoryIds)
            ->forDateRange($thirtyDaysAgo, Carbon::now())
            ->selectRaw('
                product_id,
                product_code,
                product_name,
                category_id,
                SUM(total_units) as monthly_units,
                COUNT(DISTINCT sale_date) as active_days
            ')
            ->groupBy('product_id', 'product_code', 'product_name', 'category_id')
            ->having('monthly_units', '>', 10) // Only products with decent velocity
            ->get()
            ->map(function ($product) {
                $product->daily_velocity = round($product->monthly_units / 30, 2);
                $product->alert_type = 'velocity_check'; // Will be updated based on stock levels

                // Add stock level
                $productModel = Product::find($product->product_id);
                $product->current_stock = $productModel ? $productModel->getCurrentStock() : null;

                return $product;
            })
            ->sortByDesc('daily_velocity')
            ->take($limit)
            ->values();

        return $productsWithVelocity;
    }

    // ============================================================================
    // Financial Dashboard Methods - Using Pre-Aggregated pos_daily_summaries
    // ============================================================================

    /**
     * Get daily financial metrics from pre-aggregated data (single query)
     * Replaces the slow cross-database query in FinancialDashboardController::getDailyMetrics()
     */
    public function getDailyFinancialMetrics(Carbon $date): array
    {
        $summary = DB::table('pos_daily_summaries')
            ->where('sale_date', $date->format('Y-m-d'))
            ->first();

        if (! $summary) {
            return $this->getEmptyFinancialMetrics();
        }

        $netCashSales = $summary->cash_sales - $summary->cash_refunds;
        $netCardSales = $summary->card_sales - $summary->card_refunds;
        $totalSales = $summary->cash_sales + $summary->card_sales + $summary->debt_sales + $summary->free_sales;
        $totalRefunds = $summary->cash_refunds + $summary->card_refunds;
        $netSales = $totalSales - $totalRefunds;

        return [
            'sales' => $totalSales,
            'refunds' => $totalRefunds,
            'net_sales' => $netSales,
            'transactions' => $summary->total_transactions,
            'avg_transaction' => $summary->total_transactions > 0 ? $netSales / $summary->total_transactions : 0,
            'cash_sales' => $netCashSales,
            'card_sales' => $netCardSales,
            'debt_sales' => $summary->debt_sales,
            'free_sales' => $summary->free_sales,
        ];
    }

    /**
     * Get financial metrics for multiple dates in a single batch query
     * Reduces 7 queries to 1 for the sales trend
     */
    public function getFinancialMetricsBatch(Carbon $startDate, Carbon $endDate): Collection
    {
        return DB::table('pos_daily_summaries')
            ->whereBetween('sale_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->orderBy('sale_date')
            ->get()
            ->keyBy('sale_date');
    }

    /**
     * Get 7-day sales trend data in a single query
     * Replaces getSalesTrend() loop of 7 individual queries
     *
     * @param  int  $days  Number of days to include in trend
     * @param  Carbon|null  $endDate  End date for the trend (defaults to today)
     */
    public function getSalesTrendOptimized(int $days = 7, ?Carbon $endDate = null): array
    {
        $endDate = $endDate ?? Carbon::now();
        $startDate = $endDate->copy()->subDays($days - 1);

        $summaries = DB::table('pos_daily_summaries')
            ->whereBetween('sale_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->orderBy('sale_date')
            ->get()
            ->keyBy('sale_date');

        $trend = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = $endDate->copy()->subDays($i);
            $dateKey = $date->format('Y-m-d');
            $summary = $summaries->get($dateKey);

            if ($summary) {
                $netSales = ($summary->cash_sales + $summary->card_sales + $summary->debt_sales + $summary->free_sales)
                          - ($summary->cash_refunds + $summary->card_refunds);
            } else {
                $netSales = 0;
            }

            $trend[] = [
                'date' => $date->format('M j'),
                'sales' => $netSales,
            ];
        }

        return $trend;
    }

    /**
     * Get 7-day cash flow trend data in a single query
     * Replaces getCashFlowTrend() loop of 7 individual queries
     *
     * @param  int  $days  Number of days to include in trend
     * @param  Carbon|null  $endDate  End date for the trend (defaults to today)
     */
    public function getCashFlowTrendOptimized(int $days = 7, ?Carbon $endDate = null): array
    {
        $endDate = $endDate ?? Carbon::now();
        $startDate = $endDate->copy()->subDays($days - 1);

        $summaries = DB::table('pos_daily_summaries')
            ->whereBetween('sale_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->orderBy('sale_date')
            ->get()
            ->keyBy('sale_date');

        // Get cash payments for the period
        $payments = DB::table('cash_reconciliation_payments')
            ->whereBetween('created_at', [$startDate, $endDate->copy()->endOfDay()])
            ->selectRaw('DATE(created_at) as payment_date, SUM(amount) as total_out')
            ->groupBy('payment_date')
            ->get()
            ->keyBy('payment_date');

        $trend = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = $endDate->copy()->subDays($i);
            $dateKey = $date->format('Y-m-d');
            $summary = $summaries->get($dateKey);
            $payment = $payments->get($dateKey);

            $cashIn = $summary ? ($summary->cash_sales - $summary->cash_refunds) : 0;
            $cashOut = $payment->total_out ?? 0;

            $trend[] = [
                'date' => $date->format('M j'),
                'in' => $cashIn,
                'out' => $cashOut,
                'net' => $cashIn - $cashOut,
            ];
        }

        return $trend;
    }

    /**
     * Get week financial metrics in a single query
     * Replaces getWeekMetrics() cross-database query
     */
    public function getWeekFinancialMetrics(Carbon $date): array
    {
        $startOfWeek = $date->copy()->startOfWeek();
        $endOfWeek = $date->copy()->endOfWeek();

        $summary = DB::table('pos_daily_summaries')
            ->whereBetween('sale_date', [$startOfWeek->format('Y-m-d'), $endOfWeek->format('Y-m-d')])
            ->selectRaw('
                SUM(cash_sales + card_sales + debt_sales + free_sales) as total_sales,
                SUM(cash_refunds + card_refunds) as total_refunds,
                COUNT(DISTINCT sale_date) as days_traded
            ')
            ->first();

        $supplierPayments = DB::table('cash_reconciliation_payments')
            ->whereBetween('created_at', [$startOfWeek, $endOfWeek->endOfDay()])
            ->sum('amount');

        $netSales = ($summary->total_sales ?? 0) - ($summary->total_refunds ?? 0);
        $dayTraded = $summary->days_traded ?? 0;

        return [
            'net_sales' => $netSales,
            'days_traded' => $dayTraded,
            'daily_average' => $dayTraded > 0 ? $netSales / $dayTraded : 0,
            'supplier_payments' => $supplierPayments,
        ];
    }

    /**
     * Get month financial metrics in a single query (with comparison)
     * Replaces getMonthMetrics() which made 2 cross-database queries
     */
    public function getMonthFinancialMetrics(Carbon $date): array
    {
        $startOfMonth = $date->copy()->startOfMonth();
        $endOfMonth = $date->copy()->endOfMonth();
        $lastMonthStart = $startOfMonth->copy()->subMonth();
        $lastMonthEnd = $endOfMonth->copy()->subMonth();

        // Get both months in a single query
        $summaries = DB::table('pos_daily_summaries')
            ->whereBetween('sale_date', [$lastMonthStart->format('Y-m-d'), $endOfMonth->format('Y-m-d')])
            ->selectRaw('
                CASE
                    WHEN sale_date >= ? AND sale_date <= ? THEN "current"
                    ELSE "previous"
                END as period,
                SUM(cash_sales + card_sales + debt_sales + free_sales) as total_sales,
                SUM(cash_refunds + card_refunds) as total_refunds
            ', [$startOfMonth->format('Y-m-d'), $endOfMonth->format('Y-m-d')])
            ->groupBy('period')
            ->get()
            ->keyBy('period');

        $currentMonth = $summaries->get('current');
        $previousMonth = $summaries->get('previous');

        $currentNetSales = $currentMonth ? ($currentMonth->total_sales - $currentMonth->total_refunds) : 0;
        $previousNetSales = $previousMonth ? ($previousMonth->total_sales - $previousMonth->total_refunds) : 0;

        $growth = 0;
        if ($previousNetSales > 0) {
            $growth = (($currentNetSales - $previousNetSales) / $previousNetSales) * 100;
        }

        return [
            'net_sales' => $currentNetSales,
            'last_month_sales' => $previousNetSales,
            'growth' => $growth,
        ];
    }

    /**
     * Get empty financial metrics (for days with no data)
     */
    private function getEmptyFinancialMetrics(): array
    {
        return [
            'sales' => 0,
            'refunds' => 0,
            'net_sales' => 0,
            'transactions' => 0,
            'avg_transaction' => 0,
            'cash_sales' => 0,
            'card_sales' => 0,
            'debt_sales' => 0,
            'free_sales' => 0,
        ];
    }
}
