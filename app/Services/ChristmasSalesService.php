<?php

namespace App\Services;

use App\Models\SalesDailySummary;
use App\Repositories\SalesRepository;
use Carbon\Carbon;

/**
 * Weekly units sold per product over the last two Christmases.
 *
 * An opt-in extra on the order review and comparison pages: the sparkline shows
 * the last few weeks, which in December says nothing about the rush, so the
 * Christmas weeks are plotted after them on the same chart. Read-only context,
 * separate from the Christmas comparison mode that changes suggestions
 * (OrderSession::christmas_window_config).
 */
class ChristmasSalesService
{
    /** Same default window the Christmas comparison form offers. */
    public const WINDOW_START = '12-10';

    public const WINDOW_END = '12-26';

    public const YEARS = 2;

    public function __construct(private SalesRepository $salesRepository) {}

    /**
     * The last two Christmases that have already happened, latest first.
     *
     * Until the window has closed this year, "last Christmas" is last year's.
     *
     * @return array<int, int>
     */
    public function years(?Carbon $today = null): array
    {
        $today = $today ?? Carbon::today();
        $windowEnd = Carbon::parse($today->year.'-'.self::WINDOW_END);
        $last = $today->greaterThan($windowEnd) ? $today->year : $today->year - 1;

        return range($last, $last - self::YEARS + 1);
    }

    /**
     * Human label for the window, e.g. "10–26 Dec".
     */
    public function windowLabel(): string
    {
        $start = Carbon::parse('2000-'.self::WINDOW_START);
        $end = Carbon::parse('2000-'.self::WINDOW_END);

        return $start->format('j').'–'.$end->format('j M');
    }

    /**
     * The Monday-started weeks that overlap the window in a given year.
     *
     * Whole weeks, so each bucket compares like for like with the weekly
     * sales the order charts already plot; a part week would read as a dip.
     *
     * @return array<int, array{start: Carbon, end: Carbon, label: string}>
     */
    public function weeksFor(int $year): array
    {
        $weekStart = Carbon::parse($year.'-'.self::WINDOW_START)->startOfWeek(Carbon::MONDAY);
        $lastWeekStart = Carbon::parse($year.'-'.self::WINDOW_END)->startOfWeek(Carbon::MONDAY);

        $weeks = [];
        while ($weekStart->lessThanOrEqualTo($lastWeekStart)) {
            $weeks[] = [
                'start' => $weekStart->copy()->startOfDay(),
                'end' => $weekStart->copy()->addDays(6)->endOfDay(),
                'label' => $weekStart->format('d M'),
            ];
            $weekStart->addWeek();
        }

        return $weeks;
    }

    /**
     * Weekly units per product for the last two Christmases, oldest year first
     * so the charts read left to right in time. Products with no sales in any
     * week are left out, so a 1,200-row order sends a short payload.
     *
     * @param  array<int, string>  $productIds
     * @return array{
     *     years: array<int, array{year: int, weeks: array<int, array{start: string, label: string}>}>,
     *     window: string,
     *     products: array<string, array<int, array<int, float>>>,
     *     internal: array{coffee: array, kitchen: array}
     * }
     */
    public function weeklyFor(array $productIds, ?Carbon $today = null): array
    {
        $payload = $this->weekly(
            $productIds === [] ? null : fn ($query) => $query->whereIn('product_id', $productIds),
            $today
        );
        $payload['internal'] = $this->internalFor($productIds, $today);

        return $payload;
    }

    /**
     * What went to the Coffee and Kitchen departments over the same weeks.
     *
     * The sales summary holds till sales to customers only, so a product the
     * coffee dock gets through (2L milk) would otherwise show its retail sales
     * alone at Christmas while the recent weeks on the same chart show both.
     * Same shape as "products", one map per department; a product appears only
     * where it has something.
     *
     * @param  array<int, string>  $productIds
     * @return array{coffee: array<string, array<int, array<int, float>>>, kitchen: array<string, array<int, array<int, float>>>}
     */
    public function internalFor(array $productIds, ?Carbon $today = null): array
    {
        $internal = ['coffee' => [], 'kitchen' => []];

        foreach (array_reverse($this->years($today)) as $year) {
            $weeks = $this->weeksFor($year);
            $rows = $this->salesRepository->getInternalCustomerDailySales($productIds, $weeks[0]['start'], end($weeks)['end']);

            foreach ($rows as $row) {
                $department = strtolower((string) $row->customer_name);
                $day = Carbon::parse($row->sale_date);

                foreach ($weeks as $index => $week) {
                    if ($day->betweenIncluded($week['start'], $week['end'])) {
                        $internal[$department][(string) $row->product_id][$year] ??= array_fill(0, count($weeks), 0.0);
                        $internal[$department][(string) $row->product_id][$year][$index] = round(
                            $internal[$department][(string) $row->product_id][$year][$index] + (float) $row->total_units,
                            2
                        );
                        break;
                    }
                }
            }
        }

        return $internal;
    }

    /**
     * The same, for every product that sold in the given till categories over
     * those weeks. For pages with no saved order to take the products from
     * (the F&V order review), and it also finds what sold at Christmas but
     * is not on the page.
     *
     * @param  array<int, string>  $categoryIds
     * @return array{years: array, window: string, products: array<string, array<int, array<int, float>>>}
     */
    public function weeklyForCategories(array $categoryIds, ?Carbon $today = null): array
    {
        return $this->weekly(
            $categoryIds === [] ? null : fn ($query) => $query->whereIn('category_id', $categoryIds),
            $today
        );
    }

    /**
     * Name, till code and category of each product as recorded in the sales
     * summary over those Christmas weeks (the latest wins), for listing products
     * that are not on the page. Read from the summary rather than the till so a
     * product since removed still shows.
     *
     * @param  array<int, string>  $productIds
     * @return array<string, array{name: string, code: string, category: string}>
     */
    public function describe(array $productIds, ?Carbon $today = null): array
    {
        $details = [];

        if ($productIds === []) {
            return $details;
        }

        foreach (array_reverse($this->years($today)) as $year) {
            $weeks = $this->weeksFor($year);

            SalesDailySummary::query()
                ->whereIn('product_id', $productIds)
                ->whereBetween('sale_date', [$weeks[0]['start'], end($weeks)['end']])
                ->orderBy('sale_date')
                ->get(['product_id', 'product_name', 'product_code', 'category_id'])
                ->each(function ($row) use (&$details) {
                    $details[(string) $row->product_id] = [
                        'name' => (string) $row->product_name,
                        'code' => (string) $row->product_code,
                        'category' => (string) $row->category_id,
                    ];
                });
        }

        return $details;
    }

    /**
     * @param  (callable(\Illuminate\Database\Eloquent\Builder): mixed)|null  $scope  Which summary rows count; null for none.
     */
    private function weekly(?callable $scope, ?Carbon $today): array
    {
        $years = array_reverse($this->years($today));
        $yearsOut = [];
        $products = [];

        foreach ($years as $year) {
            $weeks = $this->weeksFor($year);
            $yearsOut[] = [
                'year' => $year,
                'weeks' => array_map(fn ($week) => [
                    'start' => $week['start']->toDateString(),
                    'label' => $week['label'],
                ], $weeks),
            ];

            if ($scope === null) {
                continue;
            }

            foreach ($weeks as $index => $week) {
                // One small indexed query per week (six in all) keeps this
                // portable across MySQL and the SQLite test database.
                $rows = SalesDailySummary::query()
                    ->tap($scope)
                    ->whereBetween('sale_date', [$week['start'], $week['end']])
                    ->groupBy('product_id')
                    ->selectRaw('product_id, SUM(total_units) as units')
                    ->pluck('units', 'product_id');

                foreach ($rows as $productId => $units) {
                    $products[(string) $productId][$year] ??= array_fill(0, count($weeks), 0.0);
                    $products[(string) $productId][$year][$index] = round((float) $units, 2);
                }
            }
        }

        return [
            'years' => $yearsOut,
            'window' => $this->windowLabel(),
            'products' => $products,
        ];
    }
}
