<?php

namespace App\Services;

use App\Models\SalesDailySummary;
use App\Repositories\SalesRepository;
use Carbon\Carbon;

/**
 * Weekly units sold per product over a date range the buyer picks.
 *
 * The "Date range" control beside the Christmas sales toggle on the order
 * review and comparison pages: the same idea as ChristmasSalesService, for any
 * dates (Easter, a summer month). Read-only context; it changes no suggestion.
 */
class SalesRangeService
{
    /** Longest range served: half a year of weekly points is as much as a chart can carry. */
    public const MAX_WEEKS = 26;

    public function __construct(private SalesRepository $salesRepository) {}

    /**
     * The Monday-started weeks that overlap the range.
     *
     * Whole weeks, so each bucket compares like for like with the weekly
     * sales the order charts already plot; a part week would read as a dip.
     *
     * @return array<int, array{start: Carbon, end: Carbon, label: string}>
     */
    public function weeksBetween(Carbon $from, Carbon $to): array
    {
        $weekStart = $from->copy()->startOfWeek(Carbon::MONDAY);
        $lastWeekStart = $to->copy()->startOfWeek(Carbon::MONDAY);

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
     * Human label for the range as picked, e.g. "1 Jun – 28 Jun 2026".
     */
    public function label(Carbon $from, Carbon $to): string
    {
        return $from->format($from->year === $to->year ? 'j M' : 'j M Y').' – '.$to->format('j M Y');
    }

    /**
     * Weekly units per product over the range, with what went to the Coffee
     * and Kitchen departments alongside. Products with nothing are left out.
     *
     * @param  array<int, string>  $productIds
     * @return array{
     *     period: array{from: string, to: string, label: string, weeks: array<int, array{start: string, label: string}>},
     *     products: array<string, array<int, float>>,
     *     internal: array{coffee: array<string, array<int, float>>, kitchen: array<string, array<int, float>>}
     * }
     */
    public function weeklyFor(array $productIds, Carbon $from, Carbon $to): array
    {
        $payload = $this->weekly(
            $productIds === [] ? null : fn ($query) => $query->whereIn('product_id', $productIds),
            $from,
            $to
        );
        $payload['internal'] = $this->internalFor($productIds, $from, $to);

        return $payload;
    }

    /**
     * The same, for every product that sold in the given till categories over
     * the range. For pages with no saved order to take the products from (the
     * F&V order review). Till sales only.
     *
     * @param  array<int, string>  $categoryIds
     * @return array{period: array, products: array<string, array<int, float>>}
     */
    public function weeklyForCategories(array $categoryIds, Carbon $from, Carbon $to): array
    {
        return $this->weekly(
            $categoryIds === [] ? null : fn ($query) => $query->whereIn('category_id', $categoryIds),
            $from,
            $to
        );
    }

    /**
     * What went to the Coffee and Kitchen departments over the same weeks; the
     * sales summary holds till sales to customers only.
     *
     * @param  array<int, string>  $productIds
     * @return array{coffee: array<string, array<int, float>>, kitchen: array<string, array<int, float>>}
     */
    public function internalFor(array $productIds, Carbon $from, Carbon $to): array
    {
        $internal = ['coffee' => [], 'kitchen' => []];
        $weeks = $this->weeksBetween($from, $to);
        $rows = $this->salesRepository->getInternalCustomerDailySales($productIds, $weeks[0]['start'], end($weeks)['end']);

        foreach ($rows as $row) {
            $department = strtolower((string) $row->customer_name);
            $index = $this->weekIndex($weeks, Carbon::parse($row->sale_date));
            if ($index === null || ! isset($internal[$department])) {
                continue;
            }

            $productId = (string) $row->product_id;
            $internal[$department][$productId] ??= array_fill(0, count($weeks), 0.0);
            $internal[$department][$productId][$index] = round($internal[$department][$productId][$index] + (float) $row->total_units, 2);
        }

        return $internal;
    }

    /**
     * @param  (callable(\Illuminate\Database\Eloquent\Builder): mixed)|null  $scope  Which summary rows count; null for none.
     */
    private function weekly(?callable $scope, Carbon $from, Carbon $to): array
    {
        $weeks = $this->weeksBetween($from, $to);
        $products = [];

        if ($scope !== null) {
            // One query for the whole range, bucketed into weeks here: week
            // arithmetic in SQL differs between MySQL and the SQLite tests.
            $rows = SalesDailySummary::query()
                ->tap($scope)
                ->whereBetween('sale_date', [$weeks[0]['start'], end($weeks)['end']])
                ->groupBy('product_id', 'sale_date')
                ->selectRaw('product_id, sale_date, SUM(total_units) as units')
                ->toBase()
                ->get();

            foreach ($rows as $row) {
                $index = $this->weekIndex($weeks, Carbon::parse($row->sale_date));
                if ($index === null) {
                    continue;
                }

                $productId = (string) $row->product_id;
                $products[$productId] ??= array_fill(0, count($weeks), 0.0);
                $products[$productId][$index] = round($products[$productId][$index] + (float) $row->units, 2);
            }
        }

        return [
            'period' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'label' => $this->label($from, $to),
                'weeks' => array_map(fn ($week) => [
                    'start' => $week['start']->toDateString(),
                    'label' => $week['label'],
                ], $weeks),
            ],
            'products' => $products,
        ];
    }

    /**
     * @param  array<int, array{start: Carbon, end: Carbon, label: string}>  $weeks
     */
    private function weekIndex(array $weeks, Carbon $day): ?int
    {
        $index = (int) floor($weeks[0]['start']->diffInDays($day->copy()->startOfDay()) / 7);

        return $day->greaterThanOrEqualTo($weeks[0]['start']) && $index < count($weeks) ? $index : null;
    }
}
