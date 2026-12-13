<?php

namespace App\Services;

use App\Models\POS\Payment;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Till takings (inc. VAT) per hour for a hand-picked set of days: the
 * "Sales by hour" grid on Sales Review.
 *
 * Read straight from the till's PAYMENTS, one indexed day-range query per day.
 * Hours are bucketed in PHP so the same code runs on the MySQL till database
 * and the SQLite test database, and finished days are cached.
 */
class HourlySalesService
{
    /**
     * Payment types that are not money taken for goods: internal Kitchen/Coffee
     * transfers, customers settling their account, and gift voucher redemptions
     * (the voucher was counted when it was sold).
     */
    public const EXCLUDED_PAYMENTS = ['free', 'debtpaid', 'paperin'];

    /** The most days one request may ask for. */
    public const MAX_DAYS = 62;

    private const PAST_DAY_TTL_HOURS = 24;

    /**
     * @param  array<int, string>  $dates  Y-m-d
     * @return array{hours: array<int, int>, days: array<int, array<string, mixed>>, average: ?array<string, mixed>, total: float, transactions: int, trading_days: int, max: float, busiest: ?array<string, mixed>, quietest: ?array<string, mixed>}
     */
    public function forDates(array $dates): array
    {
        $dates = collect($dates)->unique()->sort()->take(self::MAX_DAYS)->values();

        $buckets = $dates->mapWithKeys(fn (string $date) => [$date => $this->day($date)]);

        $activeHours = $buckets->flatMap(fn (array $day) => array_keys($day['hours']));
        $hours = $activeHours->isEmpty() ? [] : range($activeHours->min(), $activeHours->max());

        $days = $buckets->map(function (array $day, string $date) use ($hours) {
            return [
                'date' => $date,
                'label' => Carbon::parse($date)->format('D j M'),
                'amounts' => array_map(fn (int $hour) => round($day['hours'][$hour] ?? 0, 2), $hours),
                'total' => round($day['total'], 2),
                'transactions' => $day['transactions'],
            ];
        })->values();

        // A closed day would drag every hour's average down, so only days that traded count.
        $trading = $days->filter(fn (array $day) => $day['transactions'] > 0)->values();
        $count = $trading->count();

        $averages = [];
        foreach ($hours as $i => $hour) {
            $averages[$i] = $count > 0 ? round($trading->sum(fn (array $day) => $day['amounts'][$i]) / $count, 2) : 0.0;
        }

        $total = round($days->sum('total'), 2);

        return [
            'hours' => $hours,
            'days' => $days->all(),
            'average' => $count > 0 ? ['amounts' => $averages, 'total' => round($total / $count, 2)] : null,
            'total' => $total,
            'transactions' => (int) $days->sum('transactions'),
            'trading_days' => $count,
            'max' => (float) ($days->flatMap(fn (array $day) => $day['amounts'])->max() ?? 0),
            'busiest' => $this->pick($hours, $averages, 'max'),
            'quietest' => $this->pick($hours, $averages, 'min'),
        ];
    }

    /**
     * @param  array<int, int>  $hours
     * @param  array<int, float>  $averages
     */
    private function pick(array $hours, array $averages, string $which): ?array
    {
        if ($averages === []) {
            return null;
        }

        $amount = $which === 'max' ? max($averages) : min($averages);
        $hour = $hours[array_search($amount, $averages, true)];

        return ['hour' => $hour, 'amount' => $amount];
    }

    /**
     * One day's takings by hour. Finished days do not change, so they are cached.
     *
     * @return array{hours: array<int, float>, total: float, transactions: int}
     */
    private function day(string $date): array
    {
        if ($date >= now()->toDateString()) {
            return $this->queryDay($date);
        }

        return Cache::remember(
            "hourly-sales:v1:{$date}",
            now()->addHours(self::PAST_DAY_TTL_HOURS),
            fn () => $this->queryDay($date)
        );
    }

    private function queryDay(string $date): array
    {
        $rows = Payment::query()
            ->join('RECEIPTS', 'RECEIPTS.ID', '=', 'PAYMENTS.RECEIPT')
            ->where('RECEIPTS.DATENEW', '>=', $date.' 00:00:00')
            ->where('RECEIPTS.DATENEW', '<', Carbon::parse($date)->addDay()->toDateString().' 00:00:00')
            ->whereNotIn('PAYMENTS.PAYMENT', self::EXCLUDED_PAYMENTS)
            ->toBase()
            ->get(['RECEIPTS.DATENEW as taken_at', 'PAYMENTS.TOTAL as total', 'PAYMENTS.RECEIPT as receipt']);

        $hours = [];
        $receipts = [];

        foreach ($rows as $row) {
            // DATENEW is the till's local time, e.g. "2026-10-06 12:41:07".
            $hour = (int) substr((string) $row->taken_at, 11, 2);
            $hours[$hour] = ($hours[$hour] ?? 0) + (float) $row->total;
            $receipts[$row->receipt] = true;
        }

        ksort($hours);

        return [
            'hours' => $hours,
            'total' => array_sum($hours),
            'transactions' => count($receipts),
        ];
    }
}
