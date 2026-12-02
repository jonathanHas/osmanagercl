<?php

namespace App\Services;

use App\Models\SalesDailySummary;
use App\Models\SupplierLink;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Weekly sales per product for one supplier (or a group of supplier ids, e.g.
 * the three Udea accounts), with the measures the Supplier Sales page uses to
 * pick out strong, consistent sellers.
 *
 * Reads the pre-aggregated sales_daily_summary table only. The supplier link
 * lives in the POS database, so barcodes are fetched first and used as a
 * filter (no cross-database join). Weeks are bucketed in PHP so the same code
 * runs on MySQL and on the SQLite test database.
 *
 * See docs/features/supplier-sales-analysis.md.
 */
class SupplierSalesAnalysisService
{
    /** Period lengths offered on the page, in weeks. */
    public const PERIODS = [13, 26, 52];

    /** "Strong": average weekly units in the top quarter of the supplier's sold products. */
    public const STRONG_PERCENTILE = 0.75;

    /** "Steady": sold in at least this share of its weeks... */
    public const STEADY_MIN_WEEKS_SOLD = 0.9;

    /**
     * ...with at least this steadiness (1 - standard deviation / mean)...
     *
     * Small weekly counts are noisy by nature: a line selling about 5 a week at
     * a perfectly even rate still scores around 55%. On the Udea range 50% left
     * out obvious regulars (yoghurt, chocolate bars at 40-49%), while lines under
     * 30% were visibly lumpy, so the bar sits between the two.
     */
    public const STEADY_MIN_STEADINESS = 0.35;

    /** ...and at least this many weeks since its first sale in the period. */
    public const MIN_HISTORY_WEEKS = 8;

    /** Later half against earlier half: beyond +/- this is rising / falling. */
    public const TREND_THRESHOLD = 0.15;

    /** "Occasional": sold in fewer than this share of its weeks. */
    public const OCCASIONAL_MAX_WEEKS_SOLD = 0.5;

    private const CACHE_MINUTES = 10;

    /**
     * The Sunday that ends the last complete Monday-Sunday week on or before $date.
     */
    public function weekEndOnOrBefore(Carbon $date): Carbon
    {
        $date = $date->copy()->startOfDay();

        return $date->isSunday() ? $date : $date->previous(Carbon::SUNDAY);
    }

    /**
     * The default period end: the last complete week the summary table has data for.
     */
    public function defaultWeekEnd(): Carbon
    {
        $latest = SalesDailySummary::max('sale_date');

        return $this->weekEndOnOrBefore($latest ? Carbon::parse($latest) : Carbon::now());
    }

    /**
     * Week buckets, oldest first, in the shape the sales sparkline expects (without units).
     *
     * @return array<int, array{week_start: string, week_end: string, label: string}>
     */
    public function weekBuckets(Carbon $weekEnd, int $weeks): array
    {
        $start = $weekEnd->copy()->subWeeks($weeks)->addDay()->startOfDay();
        $buckets = [];

        for ($i = 0; $i < $weeks; $i++) {
            $weekStart = $start->copy()->addWeeks($i);
            $buckets[] = [
                'week_start' => $weekStart->format('Y-m-d'),
                'week_end' => $weekStart->copy()->addDays(6)->format('Y-m-d'),
                'label' => $weekStart->format('d M'),
            ];
        }

        return $buckets;
    }

    /**
     * One row per product the supplier sold in the period.
     *
     * Row keys: product_id, code, name, category_id, supplier_code, units (float[]
     * per week, oldest first), total_units, revenue, last_sale, plus everything
     * score() returns and the flags strong / steady / occasional.
     *
     * @param  array<int, string|int>  $supplierIds
     * @return Collection<int, array<string, mixed>>
     */
    public function analyse(array $supplierIds, Carbon $weekEnd, int $weeks): Collection
    {
        $supplierIds = array_values(array_unique(array_map('strval', $supplierIds)));
        sort($supplierIds);

        if (empty($supplierIds)) {
            return collect();
        }

        $key = 'supplier-sales:'.md5(implode(',', $supplierIds).'|'.$weekEnd->format('Y-m-d').'|'.$weeks);

        $rows = Cache::remember($key, now()->addMinutes(self::CACHE_MINUTES), function () use ($supplierIds, $weekEnd, $weeks) {
            return $this->build($supplierIds, $weekEnd, $weeks);
        });

        return collect($rows);
    }

    /**
     * @param  array<int, string>  $supplierIds
     * @return array<int, array<string, mixed>>
     */
    private function build(array $supplierIds, Carbon $weekEnd, int $weeks): array
    {
        $supplierCodes = SupplierLink::whereIn('SupplierID', $supplierIds)
            ->pluck('SupplierCode', 'Barcode')
            ->all();

        if (empty($supplierCodes)) {
            return [];
        }

        $start = $weekEnd->copy()->subWeeks($weeks)->addDay()->startOfDay();

        // Date string => week index, so the per-row work is one array lookup.
        $weekOfDate = [];
        for ($day = 0; $day < $weeks * 7; $day++) {
            $weekOfDate[$start->copy()->addDays($day)->format('Y-m-d')] = intdiv($day, 7);
        }

        $products = [];
        $emptyWeeks = array_fill(0, $weeks, 0.0);

        foreach (array_chunk(array_map('strval', array_keys($supplierCodes)), 2000) as $barcodes) {
            $query = SalesDailySummary::query()
                ->whereIn('product_code', $barcodes)
                ->whereBetween('sale_date', [
                    $start->format('Y-m-d H:i:s'),
                    $weekEnd->copy()->endOfDay()->format('Y-m-d H:i:s'),
                ])
                ->select('product_id', 'product_code', 'product_name', 'category_id', 'sale_date', 'total_units', 'total_revenue')
                ->toBase();

            foreach ($query->cursor() as $sale) {
                $date = substr((string) $sale->sale_date, 0, 10);
                if (! isset($weekOfDate[$date])) {
                    continue;
                }

                $id = (string) $sale->product_id;
                if (! isset($products[$id])) {
                    $products[$id] = [
                        'product_id' => $id,
                        'code' => (string) $sale->product_code,
                        'name' => (string) $sale->product_name,
                        'category_id' => (string) $sale->category_id,
                        'supplier_code' => $supplierCodes[$sale->product_code] ?? null,
                        'units' => $emptyWeeks,
                        'revenue' => 0.0,
                        'last_sale' => $date,
                    ];
                }

                $products[$id]['units'][$weekOfDate[$date]] += (float) $sale->total_units;
                $products[$id]['revenue'] += (float) $sale->total_revenue;

                // Keep the name and category the product had at its latest sale.
                if ($date >= $products[$id]['last_sale']) {
                    $products[$id]['last_sale'] = $date;
                    $products[$id]['name'] = (string) $sale->product_name;
                    $products[$id]['category_id'] = (string) $sale->category_id;
                }
            }
        }

        $rows = [];
        foreach ($products as $product) {
            $product['units'] = array_map(static fn ($u) => round($u, 2), $product['units']);
            $product['total_units'] = round(array_sum($product['units']), 2);
            $product['revenue'] = round($product['revenue'], 2);

            if ($product['total_units'] <= 0) {
                continue; // refunds only
            }

            $rows[] = $product + $this->score($product['units']);
        }

        $strongFrom = $this->percentile(array_column($rows, 'avg_per_week'), self::STRONG_PERCENTILE);

        foreach ($rows as &$row) {
            $row['strong'] = $row['avg_per_week'] >= $strongFrom;
            $row['steady'] = $row['strong']
                && $row['history_weeks'] >= self::MIN_HISTORY_WEEKS
                && $row['weeks_sold_share'] >= self::STEADY_MIN_WEEKS_SOLD
                && $row['steadiness'] >= self::STEADY_MIN_STEADINESS;
            $row['occasional'] = $row['weeks_sold_share'] < self::OCCASIONAL_MAX_WEEKS_SOLD;
        }
        unset($row);

        return $rows;
    }

    /**
     * Consistency measures for one product's weekly units (oldest first).
     *
     * Everything is measured from the product's first week with a sale, so a
     * product that started mid-period is not marked down for the weeks before.
     *
     * @param  array<int, float|int>  $weeklyUnits
     * @return array{history_weeks: int, weeks_sold: int, weeks_sold_share: float, avg_per_week: float, peak: float, steadiness: float, trend: string, trend_change: ?float}
     */
    public function score(array $weeklyUnits): array
    {
        $weeklyUnits = array_values(array_map('floatval', $weeklyUnits));

        $first = null;
        foreach ($weeklyUnits as $i => $units) {
            if ($units > 0) {
                $first = $i;
                break;
            }
        }

        if ($first === null) {
            return [
                'history_weeks' => 0,
                'weeks_sold' => 0,
                'weeks_sold_share' => 0.0,
                'avg_per_week' => 0.0,
                'peak' => 0.0,
                'steadiness' => 0.0,
                'trend' => 'flat',
                'trend_change' => null,
            ];
        }

        $active = array_slice($weeklyUnits, $first);
        $n = count($active);
        $mean = array_sum($active) / $n;
        $weeksSold = count(array_filter($active, static fn ($u) => $u > 0));

        $variance = 0.0;
        foreach ($active as $units) {
            $variance += ($units - $mean) ** 2;
        }
        $deviation = sqrt($variance / $n);
        $steadiness = $mean > 0 ? max(0.0, 1 - $deviation / $mean) : 0.0;

        $trend = 'flat';
        $change = null;
        if ($n >= self::MIN_HISTORY_WEEKS) {
            $half = intdiv($n, 2);
            $earlier = array_sum(array_slice($active, 0, $half)) / $half;
            $later = array_sum(array_slice($active, $n - $half)) / $half;

            if ($earlier > 0) {
                $change = ($later - $earlier) / $earlier;
                $trend = $change > self::TREND_THRESHOLD ? 'up' : ($change < -self::TREND_THRESHOLD ? 'down' : 'flat');
            } elseif ($later > 0) {
                $trend = 'up';
            }
        }

        return [
            'history_weeks' => $n,
            'weeks_sold' => $weeksSold,
            'weeks_sold_share' => round($weeksSold / $n, 4),
            'avg_per_week' => round($mean, 2),
            'peak' => round(max($active), 2),
            'steadiness' => round($steadiness, 4),
            'trend' => $trend,
            'trend_change' => $change === null ? null : round($change, 4),
        ];
    }

    /**
     * @param  array<int, float>  $values
     */
    private function percentile(array $values, float $share): float
    {
        if (empty($values)) {
            return 0.0;
        }

        sort($values);

        return (float) $values[(int) floor((count($values) - 1) * $share)];
    }
}
