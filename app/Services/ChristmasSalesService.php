<?php

namespace App\Services;

use App\Models\SalesDailySummary;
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
     *     products: array<string, array<int, array<int, float>>>
     * }
     */
    public function weeklyFor(array $productIds, ?Carbon $today = null): array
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

            if ($productIds === []) {
                continue;
            }

            foreach ($weeks as $index => $week) {
                // One small indexed query per week (six in all) keeps this
                // portable across MySQL and the SQLite test database.
                $rows = SalesDailySummary::query()
                    ->whereIn('product_id', $productIds)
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
