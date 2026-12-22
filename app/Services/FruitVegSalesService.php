<?php

namespace App\Services;

use App\Models\POS\TicketLine;
use App\Models\Product;
use App\Models\SalesImportLog;
use App\Repositories\OptimizedSalesRepository;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Figures for the F&V sales page (/fruit-veg/sales), right up to the last sale at the till.
 *
 * Finished days come from sales_daily_summary (fast, written by SalesImportService).
 * Today, and any recent day the import has not settled yet, is read straight from the
 * till's ticket lines on the same basis as the import: Kitchen / Coffee transfers left
 * out, refunds taken off, revenue net of VAT. The two never overlap, so a day is
 * counted once whichever source it comes from.
 *
 * Live lines are added up in PHP so the same code runs on the MySQL till database and
 * the SQLite test database.
 */
class FruitVegSalesService
{
    /** Till categories that make up fruit and veg. */
    public const CATEGORIES = [
        'SUB1' => 'Fruits',
        'SUB2' => 'Vegetables',
        'SUB3' => 'Veg Barcoded',
    ];

    /** Customers on a ticket that mark an internal stock transfer, not a sale. */
    public const INTERNAL_CUSTOMERS = ['Kitchen', 'Coffee'];

    /** How far back the live read may reach when imports have been missed. */
    public const MAX_LIVE_DAYS = 7;

    /** The longest period one request may ask for. */
    public const MAX_RANGE_DAYS = 731;

    public function __construct(private OptimizedSalesRepository $summary) {}

    /**
     * Everything the page shows for a period: product rows, headline figures, one point
     * per day for the chart, and today so far.
     *
     * @return array<string, mixed>
     */
    public function report(Carbon $startDate, Carbon $endDate): array
    {
        [$start, $end] = $this->normalise($startDate, $endDate);
        $now = Carbon::now();
        $today = $now->copy()->startOfDay();
        $liveFrom = $this->liveFrom();

        $products = [];
        $days = $this->emptyDays($start, $end);

        // Finished days, from the summary table.
        $summaryEnd = $end->min($liveFrom->copy()->subDay());
        if ($start->lte($summaryEnd)) {
            foreach ($this->summary->getFruitVegProductTotals($start, $summaryEnd) as $row) {
                $products[$row->product_id] = [
                    'product_id' => $row->product_id,
                    'product_code' => $row->product_code,
                    'product_name' => $row->product_name,
                    'category' => $row->category_id,
                    'total_units' => (float) $row->total_units,
                    'total_revenue' => (float) $row->total_revenue,
                    'lines' => (int) $row->line_count,
                    'today_units' => 0.0,
                    'today_revenue' => 0.0,
                ];
            }

            foreach ($this->summary->getFruitVegDayTotals($start, $summaryEnd) as $row) {
                $date = substr((string) $row->sale_date, 0, 10);
                if (isset($days[$date])) {
                    $days[$date]['daily_units'] = (float) $row->daily_units;
                    $days[$date]['daily_revenue'] = (float) $row->daily_revenue;
                    $days[$date]['products_sold'] = (int) $row->products_sold;
                }
            }
        }

        // Today and any unsettled day, from the till.
        $liveStart = $start->max($liveFrom);
        $liveEnd = $end->min($today);
        $lastSaleAt = null;
        $daySets = [];

        if ($liveStart->lte($liveEnd)) {
            $todayKey = $today->format('Y-m-d');

            foreach ($this->liveLines($liveStart, $liveEnd) as $line) {
                $date = substr((string) $line->sold_at, 0, 10);
                if (! isset($days[$date])) {
                    continue;
                }

                $units = (float) $line->units;
                $revenue = $units * (float) $line->price;
                $id = $line->product_id;

                $products[$id] ??= [
                    'product_id' => $id,
                    'product_code' => null,
                    'product_name' => null,
                    'category' => null,
                    'total_units' => 0.0,
                    'total_revenue' => 0.0,
                    'lines' => 0,
                    'today_units' => 0.0,
                    'today_revenue' => 0.0,
                ];
                $products[$id]['total_units'] += $units;
                $products[$id]['total_revenue'] += $revenue;
                $products[$id]['lines']++;

                if ($date === $todayKey) {
                    $products[$id]['today_units'] += $units;
                    $products[$id]['today_revenue'] += $revenue;
                }

                $days[$date]['daily_units'] += $units;
                $days[$date]['daily_revenue'] += $revenue;
                $days[$date]['live'] = true;
                $daySets[$date][$id] = true;

                if ($lastSaleAt === null || $line->sold_at > $lastSaleAt) {
                    $lastSaleAt = (string) $line->sold_at;
                }
            }

            foreach ($daySets as $date => $ids) {
                $days[$date]['products_sold'] = count($ids);
            }
        }

        $includesToday = $start->lte($today) && $end->gte($today);
        if ($includesToday) {
            $days[$today->format('Y-m-d')]['partial'] = true;
        }

        $sales = $this->finishProducts($products);

        return [
            'sales' => $sales,
            'stats' => $this->stats($sales),
            'daily_sales' => array_values(array_map(function (array $day) {
                $day['daily_units'] = round($day['daily_units'], 3);
                $day['daily_revenue'] = round($day['daily_revenue'], 2);

                return $day;
            }, $days)),
            'date_range' => [
                'start' => $start->format('Y-m-d'),
                'end' => $end->format('Y-m-d'),
                'days' => count($days),
            ],
            'live' => [
                'includes_today' => $includesToday,
                'today' => $today->format('Y-m-d'),
                'live_from' => $liveFrom->format('Y-m-d'),
                'as_of' => $now->format('H:i'),
                'last_sale_at' => $lastSaleAt,
            ],
            'today' => $this->todaySoFar($now),
        ];
    }

    /**
     * Today's F&V sales so far, beside the same weekday last week up to the same time
     * of day and over its whole day.
     *
     * @return array<string, mixed>
     */
    public function todaySoFar(?Carbon $now = null): array
    {
        $now = ($now ?? Carbon::now())->copy();
        $today = $now->copy()->startOfDay();
        $lastWeek = $today->copy()->subWeek();
        $cutOff = $lastWeek->format('Y-m-d').' '.$now->format('H:i:s');

        $current = ['units' => 0.0, 'revenue' => 0.0, 'lines' => 0, 'products' => [], 'last' => null];
        foreach ($this->liveLines($today, $today) as $line) {
            $units = (float) $line->units;
            $current['units'] += $units;
            $current['revenue'] += $units * (float) $line->price;
            $current['lines']++;
            $current['products'][$line->product_id] = true;
            if ($current['last'] === null || $line->sold_at > $current['last']) {
                $current['last'] = (string) $line->sold_at;
            }
        }

        $before = ['units' => 0.0, 'revenue' => 0.0, 'day_units' => 0.0, 'day_revenue' => 0.0];
        foreach ($this->liveLines($lastWeek, $lastWeek) as $line) {
            $units = (float) $line->units;
            $revenue = $units * (float) $line->price;
            $before['day_units'] += $units;
            $before['day_revenue'] += $revenue;
            if ((string) $line->sold_at <= $cutOff) {
                $before['units'] += $units;
                $before['revenue'] += $revenue;
            }
        }

        return [
            'date' => $today->format('Y-m-d'),
            'as_of' => $now->format('H:i'),
            'units' => round($current['units'], 3),
            'revenue' => round($current['revenue'], 2),
            'lines' => $current['lines'],
            'products' => count($current['products']),
            'last_sale_at' => $current['last'] ? substr($current['last'], 11, 5) : null,
            'last_week' => [
                'date' => $lastWeek->format('Y-m-d'),
                'label' => $lastWeek->format('D j M'),
                'units' => round($before['units'], 3),
                'revenue' => round($before['revenue'], 2),
                'day_units' => round($before['day_units'], 3),
                'day_revenue' => round($before['day_revenue'], 2),
            ],
        ];
    }

    /**
     * One product's sales per day over a period, every day present (zero when nothing sold).
     *
     * @return array<string, mixed>
     */
    public function productDaily(Product $product, Carbon $startDate, Carbon $endDate): array
    {
        [$start, $end] = $this->normalise($startDate, $endDate);
        $today = Carbon::today();
        $liveFrom = $this->liveFrom();
        $days = $this->emptyDays($start, $end);

        $summaryEnd = $end->min($liveFrom->copy()->subDay());
        if ($start->lte($summaryEnd)) {
            foreach ($this->summary->getFruitVegDayTotals($start, $summaryEnd, $product->ID) as $row) {
                $date = substr((string) $row->sale_date, 0, 10);
                if (isset($days[$date])) {
                    $days[$date]['daily_units'] = (float) $row->daily_units;
                    $days[$date]['daily_revenue'] = (float) $row->daily_revenue;
                }
            }
        }

        $liveStart = $start->max($liveFrom);
        $liveEnd = $end->min($today);
        if ($liveStart->lte($liveEnd)) {
            foreach ($this->liveLines($liveStart, $liveEnd, $product->ID) as $line) {
                $date = substr((string) $line->sold_at, 0, 10);
                if (isset($days[$date])) {
                    $units = (float) $line->units;
                    $days[$date]['daily_units'] += $units;
                    $days[$date]['daily_revenue'] += $units * (float) $line->price;
                    $days[$date]['live'] = true;
                }
            }
        }

        $todayKey = $today->format('Y-m-d');
        if (isset($days[$todayKey])) {
            $days[$todayKey]['partial'] = true;
        }

        $daily = array_values(array_map(function (array $day) {
            unset($day['products_sold']);
            $day['daily_units'] = round($day['daily_units'], 3);
            $day['daily_revenue'] = round($day['daily_revenue'], 2);

            return $day;
        }, $days));

        $selling = array_filter($daily, fn (array $day) => $day['daily_units'] != 0.0);
        $units = array_sum(array_column($daily, 'daily_units'));
        $revenue = array_sum(array_column($daily, 'daily_revenue'));

        return [
            'daily_sales' => $daily,
            'summary' => [
                'total_units' => round($units, 3),
                'total_revenue' => round($revenue, 2),
                'days_with_sales' => count($selling),
                'avg_daily_units' => count($selling) > 0 ? round($units / count($selling), 2) : 0,
            ],
            'date_range' => [
                'start' => $start->format('Y-m-d'),
                'end' => $end->format('Y-m-d'),
            ],
        ];
    }

    /**
     * The first day read from the till instead of the summary table.
     *
     * A day is settled once a daily import covering it finished on a later day; the
     * same-day import at 20:00 leaves a partial row, so it does not settle its day.
     * Everything from the first unsettled day onwards is read live, never further
     * back than MAX_LIVE_DAYS.
     */
    public function liveFrom(): Carbon
    {
        $today = Carbon::today();
        $floor = $today->copy()->subDays(self::MAX_LIVE_DAYS);

        $imports = SalesImportLog::query()
            ->where('import_type', 'daily')
            ->where('status', 'completed')
            ->where('end_date', '>=', $floor->format('Y-m-d'))
            ->get(['start_date', 'end_date', 'updated_at']);

        for ($day = $floor->copy(); $day->lt($today); $day->addDay()) {
            $settled = $imports->contains(fn (SalesImportLog $log) => $log->start_date->startOfDay()->lte($day)
                && $log->end_date->startOfDay()->gte($day)
                && $log->updated_at !== null
                && $log->updated_at->copy()->startOfDay()->gt($day));

            if (! $settled) {
                return $day;
            }
        }

        return $today;
    }

    /**
     * F&V ticket lines sold at the till between two days (both included), internal
     * transfers left out. One indexed range read on RECEIPTS.DATENEW.
     */
    private function liveLines(Carbon $from, Carbon $to, ?string $productId = null): Collection
    {
        return TicketLine::query()
            ->from('TICKETLINES as tl')
            ->join('TICKETS as tk', 'tl.TICKET', '=', 'tk.ID')
            ->join('RECEIPTS as r', 'tk.ID', '=', 'r.ID')
            ->join('PRODUCTS as p', 'tl.PRODUCT', '=', 'p.ID')
            ->leftJoin('CUSTOMERS as c', 'tk.CUSTOMER', '=', 'c.ID')
            ->where('r.DATENEW', '>=', $from->format('Y-m-d').' 00:00:00')
            ->where('r.DATENEW', '<', $to->copy()->addDay()->format('Y-m-d').' 00:00:00')
            ->whereIn('p.CATEGORY', array_keys(self::CATEGORIES))
            ->when($productId !== null, fn ($query) => $query->where('tl.PRODUCT', $productId))
            ->where(function ($query) {
                $query->whereNull('c.NAME')
                    ->orWhereNotIn('c.NAME', self::INTERNAL_CUSTOMERS);
            })
            ->toBase()
            ->get(['tl.PRODUCT as product_id', 'r.DATENEW as sold_at', 'tl.UNITS as units', 'tl.PRICE as price']);
    }

    /**
     * Name, code and category as the till has them now, so a product renamed inside
     * the period is one row under its current name.
     *
     * @param  array<string, array<string, mixed>>  $products
     * @return array<int, array<string, mixed>>
     */
    private function finishProducts(array $products): array
    {
        $current = collect(array_keys($products))
            ->chunk(500)
            ->flatMap(fn (Collection $ids) => Product::query()
                ->whereIn('ID', $ids->all())
                ->get(['ID', 'CODE', 'NAME', 'CATEGORY']))
            ->keyBy('ID');

        $rows = [];
        foreach ($products as $id => $row) {
            if ($till = $current->get($id)) {
                $row['product_code'] = $till->CODE;
                $row['product_name'] = $till->NAME;
                $row['category'] = $till->CATEGORY;
            }

            $row['product_code'] = (string) ($row['product_code'] ?? '');
            $row['product_name'] = (string) ($row['product_name'] ?? 'Unknown product');
            $row['category_name'] = self::CATEGORIES[$row['category']] ?? 'Other';
            $row['total_units'] = round($row['total_units'], 3);
            $row['total_revenue'] = round($row['total_revenue'], 2);
            $row['today_units'] = round($row['today_units'], 3);
            $row['today_revenue'] = round($row['today_revenue'], 2);
            $row['avg_price'] = $row['total_units'] > 0 ? round($row['total_revenue'] / $row['total_units'], 2) : 0.0;

            $rows[] = $row;
        }

        usort($rows, fn (array $a, array $b) => $b['total_revenue'] <=> $a['total_revenue']);

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $sales
     * @return array<string, mixed>
     */
    private function stats(array $sales): array
    {
        $breakdown = [];
        foreach (self::CATEGORIES as $name) {
            $breakdown[$name] = ['units' => 0.0, 'revenue' => 0.0];
        }

        foreach ($sales as $row) {
            $name = $row['category_name'];
            $breakdown[$name] ??= ['units' => 0.0, 'revenue' => 0.0];
            $breakdown[$name]['units'] += $row['total_units'];
            $breakdown[$name]['revenue'] += $row['total_revenue'];
        }

        foreach ($breakdown as $name => $figures) {
            $breakdown[$name] = ['units' => round($figures['units'], 3), 'revenue' => round($figures['revenue'], 2)];
        }

        return [
            'total_units' => round(array_sum(array_column($sales, 'total_units')), 3),
            'total_revenue' => round(array_sum(array_column($sales, 'total_revenue')), 2),
            'unique_products' => count($sales),
            // Till lines, as the summary table counts them: one per product per ticket line.
            'total_transactions' => array_sum(array_column($sales, 'lines')),
            'category_breakdown' => $breakdown,
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function emptyDays(Carbon $start, Carbon $end): array
    {
        $days = [];
        for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
            $days[$day->format('Y-m-d')] = [
                'sale_date' => $day->format('Y-m-d'),
                'daily_units' => 0.0,
                'daily_revenue' => 0.0,
                'products_sold' => 0,
                'live' => false,
                'partial' => false,
            ];
        }

        return $days;
    }

    /**
     * Whole days, in order, no later than today and no longer than MAX_RANGE_DAYS.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function normalise(Carbon $startDate, Carbon $endDate): array
    {
        $start = $startDate->copy()->startOfDay();
        $end = $endDate->copy()->startOfDay();

        if ($start->gt($end)) {
            [$start, $end] = [$end, $start];
        }

        $end = $end->min(Carbon::today());
        $start = $start->min($end);

        if ($start->diffInDays($end) >= self::MAX_RANGE_DAYS) {
            $start = $end->copy()->subDays(self::MAX_RANGE_DAYS - 1);
        }

        return [$start, $end];
    }
}
