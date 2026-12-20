<?php

namespace App\Services\Cash;

use App\Models\CashReconciliation;
use App\Models\POS\ClosedCash;
use App\Models\POS\Payment;
use App\Models\POS\Receipt;
use App\Models\Till;
use App\Models\TillCloseFix;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Finds till closes that went wrong (Till close check) and works out how to put
 * each one right. It only reads; TillCloseFixService does the writing.
 *
 * A close owns the receipts timed after its DATESTART up to and including its
 * DATEEND. Four things are looked for, per active till:
 *
 *  - merged:  Close Cash opened a new close but the till (then or on a later day)
 *             sold on the old one again, so the old close holds two days and a
 *             newer one was left open.
 *  - stale:   receipts written to a close after it had ended.
 *  - dates:   a close that starts after it ends (left by a fix made by hand).
 *  - noclose: two days in one close and no spare close to move a day into
 *             (Close Cash was not pressed). Flagged only; there is no fix.
 *
 * Problems are plain arrays so they can be cached. See docs/features/till-close-check.md.
 */
class TillCloseCheckService
{
    /** A close with this many receipts on more than one date holds two days. */
    public const DAY_RECEIPTS = 10;

    /** This many receipts timed after their close ended is a problem; fewer are ignored. */
    public const STALE_RECEIPTS = 5;

    /** How far back closes are checked. */
    public const LOOKBACK_YEARS = 4;

    private const CACHE_KEY = 'till-close-check.problems';

    private const CACHE_SECONDS = 300;

    private const CASH_TYPES = ['cash', 'cashrefund'];

    private const FORMAT = 'Y-m-d H:i:s';

    /** The timeline runs from 06:00 to 21:00. */
    private const AXIS_START = 6.0;

    private const AXIS_HOURS = 15.0;

    // ---------------------------------------------------------------- reading

    /**
     * Every problem found, including ones marked as checked. Cached for five
     * minutes; pass $fresh to read the till now.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function problems(bool $fresh = false): Collection
    {
        if ($fresh) {
            Cache::forget(self::CACHE_KEY);
        }

        return collect(Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => $this->detect()));
    }

    /**
     * Problems nobody has marked as checked.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function open(bool $fresh = false): Collection
    {
        $checked = TillCloseFix::standing()
            ->where('action', TillCloseFix::ACTION_CHECKED)
            ->pluck('signature')
            ->all();

        return $this->problems($fresh)
            ->reject(fn (array $p) => in_array($p['signature'], $checked, true))
            ->values();
    }

    /** @return array<string, mixed>|null */
    public function find(string $signature): ?array
    {
        return $this->problems(fresh: true)->firstWhere('signature', $signature);
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * What to tell whoever is counting this till. Null when the close being
     * counted (or, with none chosen, the till's open close) is in no open problem.
     * Never throws: the count must not fail because the check did.
     *
     * @return array{signature: string, title: string, text: string, detail: string}|null
     */
    public function warningFor(Till $till, ?ClosedCash $session): ?array
    {
        try {
            $money = $session?->MONEY ?? ClosedCash::where('HOST', $till->pos_host)
                ->whereNull('DATEEND')
                ->orderByDesc('DATESTART')
                ->value('MONEY');

            if ($money === null) {
                return null;
            }

            $problem = $this->open()->first(
                fn (array $p) => $p['kind'] !== 'dates' && $p['host'] === $till->pos_host && in_array($money, $p['monies'], true)
            );

            return $problem ? $this->warning($problem, $money) : null;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{signature: string, title: string, text: string, detail: string}
     */
    private function warning(array $p, string $money): array
    {
        $tell = 'Count the cash as usual and tell a manager.';

        if ($p['kind'] === 'stale') {
            $onOldClose = $money === $p['close'];
            $title = $onOldClose ? 'The till total below includes sales from another day.' : 'Some sales are missing from the till total below.';
            $text = $onOldClose
                ? "{$p['moved']} sales from {$p['moved_days']} were put on this close by mistake. {$tell}"
                : "{$p['moved']} sales from {$p['moved_days']} were put on an older close by mistake. {$tell}";
        } else {
            $title = 'The till total below covers more than one day.';
            $text = $p['kind'] === 'merged'
                ? "Close Cash did not take properly on {$p['till_name']}, so {$p['days_label']} are together in one close. {$tell}"
                : "Close Cash was not pressed on {$p['till_name']} in between, so {$p['days_label']} are together in one close. {$tell}";
        }

        return ['signature' => $p['signature'], 'title' => $title, 'text' => $text, 'detail' => $p['title']];
    }

    /**
     * The last closes of a till with their receipts and takings.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function recentCloses(Till $till, int $limit = 10): Collection
    {
        $closes = ClosedCash::where('HOST', $till->pos_host)->orderByDesc('DATESTART')->limit($limit)->get();
        $monies = $closes->pluck('MONEY')->all();

        $receipts = Receipt::whereIn('MONEY', $monies)
            ->selectRaw('MONEY, COUNT(*) as n')
            ->groupBy('MONEY')
            ->toBase()->pluck('n', 'MONEY');

        $takings = Payment::join('RECEIPTS', 'PAYMENTS.RECEIPT', '=', 'RECEIPTS.ID')
            ->whereIn('RECEIPTS.MONEY', $monies)
            ->where('PAYMENTS.PAYMENT', '!=', 'debtpaid')
            ->selectRaw('RECEIPTS.MONEY as money, SUM(PAYMENTS.TOTAL) as total')
            ->groupBy('RECEIPTS.MONEY')
            ->toBase()->pluck('total', 'money');

        $flagged = $this->open()->flatMap(fn (array $p) => $p['monies'])->all();

        return $closes->map(fn (ClosedCash $c) => [
            'seq' => $c->HOSTSEQUENCE,
            'start' => $c->DATESTART,
            'end' => $c->DATEEND,
            'receipts' => (int) ($receipts[$c->MONEY] ?? 0),
            'takings' => round((float) ($takings[$c->MONEY] ?? 0), 2),
            'flagged' => in_array($c->MONEY, $flagged, true),
        ]);
    }

    // ------------------------------------------------------------ diagnostics

    /**
     * The raw picture for a run of days, on every host: each close that started,
     * ended or took a sale in the period, and for each day which close its sales
     * went on. `text` is the same as plain text, for pasting elsewhere.
     *
     * @return array{from: string, until: string, closes: array<int, array<string, mixed>>, days: array<string, array<int, array<string, mixed>>>, text: string}
     */
    public function diagnostics(Carbon $until, int $days = 10): array
    {
        $from = $until->copy()->subDays($days - 1)->startOfDay()->format(self::FORMAT);
        $to = $until->copy()->endOfDay()->format(self::FORMAT);

        $perDay = Receipt::whereBetween('DATENEW', [$from, $to])
            ->selectRaw('MONEY as money, DATE(DATENEW) as d, COUNT(*) as n, MIN(DATENEW) as first, MAX(DATENEW) as last')
            ->groupBy('MONEY', DB::raw('DATE(DATENEW)'))
            ->toBase()->get();

        $paid = Payment::join('RECEIPTS', 'PAYMENTS.RECEIPT', '=', 'RECEIPTS.ID')
            ->whereBetween('RECEIPTS.DATENEW', [$from, $to])
            ->selectRaw('RECEIPTS.MONEY as money, DATE(RECEIPTS.DATENEW) as d, PAYMENTS.PAYMENT as type, SUM(PAYMENTS.TOTAL) as total')
            ->groupBy('RECEIPTS.MONEY', DB::raw('DATE(RECEIPTS.DATENEW)'), 'PAYMENTS.PAYMENT')
            ->toBase()->get()
            ->groupBy(fn ($r) => $r->money.'|'.$r->d);

        $rows = ClosedCash::whereIn('MONEY', $perDay->pluck('money')->unique()->all())
            ->orWhereBetween('DATESTART', [$from, $to])
            ->orWhereBetween('DATEEND', [$from, $to])
            ->orderBy('HOST')->orderBy('DATESTART')
            ->get();

        $totals = Receipt::whereIn('MONEY', $rows->pluck('MONEY')->all())
            ->selectRaw('MONEY as money, COUNT(*) as n, MIN(DATENEW) as first, MAX(DATENEW) as last')
            ->groupBy('MONEY')->toBase()->get()->keyBy('money');

        $newest = ClosedCash::selectRaw('HOST as host, MAX(DATESTART) as start')->groupBy('HOST')->toBase()->pluck('start', 'host');
        $label = [];
        $hostOf = $rows->pluck('HOST', 'MONEY');
        $closes = [];
        foreach ($rows as $c) {
            $label[$c->MONEY] = $c->HOST.' #'.$c->HOSTSEQUENCE;
            $t = $totals[$c->MONEY] ?? null;
            $closes[] = [
                'host' => $c->HOST,
                'seq' => $c->HOSTSEQUENCE,
                'money' => $c->MONEY,
                'start' => $c->DATESTART?->format(self::FORMAT),
                'end' => $c->DATEEND?->format(self::FORMAT),
                'nosales' => $c->NOSALES,
                'receipts' => (int) ($t->n ?? 0),
                'first' => $t ? Carbon::parse($t->first)->format(self::FORMAT) : null,
                'last' => $t ? Carbon::parse($t->last)->format(self::FORMAT) : null,
                'newest' => $c->DATESTART && Carbon::parse($newest[$c->HOST])->equalTo($c->DATESTART),
            ];
        }

        $byDay = [];
        foreach ($perDay->sortBy(fn ($r) => $r->d.'|'.$r->first) as $r) {
            $lines = $paid[$r->money.'|'.$r->d] ?? collect();
            $byDay[$r->d][] = [
                'close' => $label[$r->money] ?? 'no close row ('.substr($r->money, 0, 8).'…)',
                'money' => $r->money,
                'host' => $hostOf[$r->money] ?? null,
                'n' => (int) $r->n,
                'first' => substr((string) $r->first, 11, 8),
                'last' => substr((string) $r->last, 11, 8),
                'takings' => round((float) $lines->where('type', '!=', 'debtpaid')->sum('total'), 2),
                'cash' => round((float) $lines->whereIn('type', self::CASH_TYPES)->sum('total'), 2),
            ];
        }
        ksort($byDay);

        $text = ['Till closes '.substr($from, 0, 10).' to '.substr($to, 0, 10).' (read '.Carbon::now()->format(self::FORMAT).')', '', 'CLOSES'];
        foreach ($closes as $c) {
            $text[] = sprintf('%s #%s  %s  start %s  end %s  NOSALES %s  receipts %d  first %s  last %s%s',
                $c['host'], $c['seq'], $c['money'], $c['start'] ?? 'NULL', $c['end'] ?? 'NULL', $c['nosales'],
                $c['receipts'], $c['first'] ?? '-', $c['last'] ?? '-', $c['newest'] ? '  (newest on host)' : '');
        }
        $text[] = '';
        $text[] = 'SALES BY DAY';
        foreach ($byDay as $day => $lines) {
            $text[] = Carbon::parse($day)->format('D Y-m-d');
            foreach ($lines as $l) {
                $text[] = sprintf('  %s  %d receipts  %s to %s  takings %.2f  cash %.2f', $l['close'], $l['n'], $l['first'], $l['last'], $l['takings'], $l['cash']);
            }
        }

        return ['from' => substr($from, 0, 10), 'until' => substr($to, 0, 10), 'closes' => $closes, 'days' => $byDay, 'text' => implode("\n", $text)];
    }

    // -------------------------------------------------------------- detection

    /** @return array<int, array<string, mixed>> */
    private function detect(): array
    {
        $tills = Till::where('is_active', true)->get()->keyBy('pos_host');
        if ($tills->isEmpty()) {
            return [];
        }

        $from = Carbon::now()->subYears(self::LOOKBACK_YEARS)->startOfDay()->format(self::FORMAT);

        $closes = ClosedCash::whereIn('HOST', $tills->keys()->all())
            ->where('DATESTART', '>=', $from)
            ->orderBy('DATESTART')
            ->get()
            ->map(fn (ClosedCash $c) => [
                'money' => $c->MONEY,
                'host' => $c->HOST,
                'seq' => (int) $c->HOSTSEQUENCE,
                'start' => $c->DATESTART?->format(self::FORMAT),
                'end' => $c->DATEEND?->format(self::FORMAT),
            ])
            ->groupBy('host');

        // One row per close per date. Not joined to CLOSEDCASH so it stays on the DATENEW index.
        $days = Receipt::where('DATENEW', '>=', $from)
            ->selectRaw('MONEY as money, DATE(DATENEW) as d, COUNT(*) as n, MAX(DATENEW) as last')
            ->groupBy('MONEY', DB::raw('DATE(DATENEW)'))
            ->toBase()->get()
            ->groupBy('money');

        $problems = [];

        foreach ($closes as $host => $list) {
            $list = $list->values();
            $newest = $list->last()['money'];

            foreach ($list as $close) {
                $closeDays = $days[$close['money']] ?? collect();

                $problem = $this->stale($close, $closeDays, $list, $newest)
                    ?? $this->twoDays($close, $closeDays, $list)
                    ?? $this->datesOutOfOrder($close, $list);

                if ($problem !== null) {
                    $problems[] = $this->describe($problem, $close, $list, $tills[$host]);
                }
            }
        }

        usort($problems, fn ($a, $b) => strcmp($b['sort'], $a['sort']));

        return $problems;
    }

    /**
     * Receipts timed after this close ended, each given to the close that was
     * open when it was rung up.
     *
     * @param  array<string, mixed>  $close
     * @return array<string, mixed>|null
     */
    private function stale(array $close, Collection $closeDays, Collection $list, string $newest): ?array
    {
        if ($close['end'] === null || $close['start'] > $close['end']) {
            return null;
        }
        if (! $closeDays->contains(fn ($d) => (string) $d->last > $close['end'])) {
            return null;
        }

        $late = Receipt::where('MONEY', $close['money'])
            ->where('DATENEW', '>', $close['end'])
            ->toBase()->pluck('DATENEW')
            ->map(fn ($t) => Carbon::parse($t)->format(self::FORMAT));

        $ops = [];
        foreach ($late as $time) {
            $target = $list
                ->filter(fn ($t) => $t['money'] !== $close['money']
                    && $t['start'] < $time
                    && ($t['end'] === null
                        ? $t['money'] === $newest // an old close left open is never where a sale belongs
                        : $time <= $t['end']))
                ->last();
            if ($target === null) {
                continue;
            }

            $ops[$target['money']] ??= [
                'type' => 'receipts',
                'from' => $close['money'],
                'to' => $target['money'],
                'after' => max($target['start'], $close['end']),
                'until' => $target['end'],
                'count' => 0,
            ];
            $ops[$target['money']]['count']++;
        }

        $moved = array_sum(array_column($ops, 'count'));

        return $moved >= self::STALE_RECEIPTS ? ['kind' => 'stale', 'ops' => array_values($ops)] : null;
    }

    /**
     * A close with a full day's receipts on two dates. Any other close of the till
     * opened while this one was running proves Close Cash was pressed then, so the
     * close really ended at the first of them and its later sales belong on those
     * closes: merged, fixable when the last of them is still open (the one the
     * second Close Cash should have ended). With none, Close Cash was not pressed.
     *
     * @param  array<string, mixed>  $close
     * @return array<string, mixed>|null
     */
    private function twoDays(array $close, Collection $closeDays, Collection $list): ?array
    {
        if ($closeDays->filter(fn ($d) => (int) $d->n >= self::DAY_RECEIPTS)->count() < 2) {
            return null;
        }

        $inner = $close['end'] === null ? collect() : $list
            ->filter(fn ($s) => $s['money'] !== $close['money']
                && $s['start'] > $close['start']
                && $s['start'] < $close['end']
                && ($s['end'] === null || $s['start'] <= $s['end']))
            ->values();

        $spare = $inner->last();
        if ($spare === null || $spare['end'] !== null) {
            return ['kind' => 'noclose', 'ops' => []];
        }

        // Each close opened inside takes this close's sales from its own start to the next one's.
        $ops = [];
        foreach ($inner as $i => $target) {
            $until = $inner[$i + 1]['start'] ?? null;
            $count = Receipt::where('MONEY', $close['money'])
                ->where('DATENEW', '>', $target['start'])
                ->when($until, fn ($q) => $q->where('DATENEW', '<=', $until))
                ->count();
            if ($count > 0) {
                $ops[] = ['type' => 'receipts', 'from' => $close['money'], 'to' => $target['money'], 'after' => $target['start'], 'until' => $until, 'count' => $count];
            }
        }

        if ($ops === []) {
            return ['kind' => 'noclose', 'ops' => []];
        }

        $ops[] = ['type' => 'close', 'money' => $close['money'], 'column' => 'DATEEND', 'from' => $close['end'], 'to' => $inner->first()['start']];
        $ops[] = ['type' => 'close', 'money' => $spare['money'], 'column' => 'DATEEND', 'from' => null, 'to' => $close['end']];

        return ['kind' => 'merged', 'ops' => $ops, 'also' => $inner->pluck('money')->all(), 'pressed' => $inner->first()['start'], 'spare' => $spare['money']];
    }

    /**
     * A close that starts after it ends. It should start when the close before it
     * ended, and a neighbour that still spans it should start when it ended.
     *
     * @param  array<string, mixed>  $close
     * @return array<string, mixed>|null
     */
    private function datesOutOfOrder(array $close, Collection $list): ?array
    {
        if ($close['end'] === null || $close['start'] <= $close['end']) {
            return null;
        }

        $first = Receipt::where('MONEY', $close['money'])->min('DATENEW');
        $reference = $first ? min(Carbon::parse($first)->format(self::FORMAT), $close['end']) : $close['end'];

        $others = $list->filter(fn ($o) => $o['money'] !== $close['money']);
        $start = $others->filter(fn ($o) => $o['end'] !== null && $o['end'] <= $reference)->max('end');

        if ($start === null) {
            return null;
        }

        $ops = [['type' => 'close', 'money' => $close['money'], 'column' => 'DATESTART', 'from' => $close['start'], 'to' => $start]];

        foreach ($others as $o) {
            $spans = $o['end'] !== null && $o['start'] < $close['end'] && $o['end'] > $close['end'];
            if (! $spans) {
                continue;
            }
            $oFirst = Receipt::where('MONEY', $o['money'])->min('DATENEW');
            if ($oFirst === null || Carbon::parse($oFirst)->format(self::FORMAT) >= $close['end']) {
                $ops[] = ['type' => 'close', 'money' => $o['money'], 'column' => 'DATESTART', 'from' => $o['start'], 'to' => $close['end']];
            }
        }

        return ['kind' => 'dates', 'ops' => $ops];
    }

    // ------------------------------------------------------------ description

    /**
     * Everything the page shows for one problem: the closes involved, the days as
     * a timeline now and after, each close's totals before and after, the writes
     * in words, and any till counts that hang off the closes.
     *
     * @param  array<string, mixed>  $problem
     * @param  array<string, mixed>  $close
     * @return array<string, mixed>
     */
    private function describe(array $problem, array $close, Collection $list, Till $till): array
    {
        $ops = $problem['ops'];
        $byMoney = $list->keyBy('money');

        $monies = collect([$close['money']])
            ->merge(collect($ops)->flatMap(fn ($op) => $op['type'] === 'receipts' ? [$op['from'], $op['to']] : [$op['money']]))
            ->merge($problem['also'] ?? [])
            ->unique()->values();

        $palette = ['#60a5fa', '#c084fc', '#fbbf24', '#9ca3af'];
        $closes = [];
        foreach ($monies as $i => $money) {
            $closes[$money] = $byMoney[$money] + ['colour' => $palette[min($i, count($palette) - 1)]];
        }

        // For the picture only: every other close of the till that ran while this one
        // did, so a day that went onto another close is not simply missing.
        $windowEnd = $close['end'] ?? Carbon::now()->format(self::FORMAT);
        $alongside = $list
            ->filter(fn ($o) => ! $monies->contains($o['money'])
                && $o['start'] < $windowEnd
                && ($o['end'] ?? $o['start']) > $close['start'])
            ->take(-6);
        foreach ($alongside as $o) {
            $closes[$o['money']] = $o + ['colour' => '#9ca3af'];
        }

        $receipts = $this->receipts(array_keys($closes), $ops);
        $moved = $receipts->filter(fn ($r) => $r['now'] !== $r['after']);
        $movedDays = $moved->pluck('date')->unique()->sort()->values();

        $busyDays = $receipts->where('now', $close['money'])->groupBy('date')
            ->filter(fn ($rows) => $rows->count() >= self::DAY_RECEIPTS)->keys()->sort()->values();

        $seq = fn (string $money) => '#'.$closes[$money]['seq'];
        $daysLabel = $this->joinDays($busyDays);
        $movedLabel = $this->joinDays($movedDays);

        [$title, $sub, $what] = match ($problem['kind']) {
            'merged' => [
                "{$daysLabel} are in one close",
                "{$till->name} · close {$seq($close['money'])} holds both days · close {$seq($problem['spare'])} was opened and left open",
                'Close Cash was pressed at '.$this->at($problem['pressed']).', which ended close '.$seq($close['money']).', but the till later put more sales on it. The last Close Cash ended '.$seq($close['money']).' again, and close '.$seq($problem['spare']).', which those sales belong on, was never closed.',
            ],
            'stale' => [
                $moved->count()." sales from {$movedLabel} sit on a close that had ended",
                "{$till->name} · close {$seq($close['money'])} ended ".$this->at($close['end']).' · the sales belong on '.collect($ops)->map(fn ($op) => 'close '.$seq($op['to']))->join(', ', ' and '),
                $moved->count().' sales were written to close '.$seq($close['money']).' after it had ended. They are timed between '.$this->at($moved->min('time')).' and '.$this->at($moved->max('time')).'. A second till program still on the old close is the usual cause.',
            ],
            'dates' => [
                'Close '.$seq($close['money']).' ('.Carbon::parse($close['end'])->format('D j M Y').') starts after it ends',
                "{$till->name} · usually left by a fix made by hand · no sales are in the wrong place",
                'Close '.$seq($close['money']).' starts at '.$this->at($close['start']).' and ends at '.$this->at($close['end']).'. Its sales are where they belong; only the times are untidy, which can confuse anything that looks a close up by date.',
            ],
            default => [
                "{$daysLabel} share a close",
                "{$till->name} · close {$seq($close['money'])} · Close Cash was not pressed in between",
                'Close '.$seq($close['money']).' holds a full day of sales on more than one date and no spare close was opened in between, so Close Cash was not pressed. There is nothing to put back; mark it as checked and it stays off the list.',
            ],
        };

        $lastMoved = $moved->max('time');

        return [
            'signature' => $problem['kind'].':'.$close['money'],
            'kind' => $problem['kind'],
            'host' => $till->pos_host,
            'till_name' => $till->name,
            'close' => $close['money'],
            'monies' => $monies->all(),
            'title' => $title,
            'sub' => $sub,
            'what' => $what,
            'days_label' => $daysLabel,
            'moved' => $moved->count(),
            'moved_days' => $movedLabel,
            'still_happening' => $lastMoved !== null && Carbon::parse($lastMoved)->gt(Carbon::now()->subHours(3)),
            'fixable' => $ops !== [],
            'ops' => $ops,
            'writes' => $this->writes($ops, $closes),
            'closes' => $closes,
            'days' => $problem['kind'] === 'dates' ? [] : $this->timeline($receipts, $closes),
            'totals' => $moved->isEmpty() ? [] : $this->totals($receipts, $closes),
            'counts' => $this->counts($monies->all(), $closes),
            'sort' => $close['end'] ?? $close['start'],
        ];
    }

    /**
     * Every receipt on the closes involved, with the close it is on now and the
     * one it would be on after the fix, its takings and its cash.
     *
     * @param  array<int, string>  $monies
     * @param  array<int, array<string, mixed>>  $ops
     * @return Collection<int, array<string, mixed>>
     */
    private function receipts(array $monies, array $ops): Collection
    {
        $paid = Payment::join('RECEIPTS', 'PAYMENTS.RECEIPT', '=', 'RECEIPTS.ID')
            ->whereIn('RECEIPTS.MONEY', $monies)
            ->selectRaw('PAYMENTS.RECEIPT as receipt, PAYMENTS.PAYMENT as type, SUM(PAYMENTS.TOTAL) as total')
            ->groupBy('PAYMENTS.RECEIPT', 'PAYMENTS.PAYMENT')
            ->toBase()->get()
            ->groupBy('receipt');

        $moves = array_filter($ops, fn ($op) => $op['type'] === 'receipts');

        return Receipt::whereIn('MONEY', $monies)->orderBy('DATENEW')->toBase()->get(['ID', 'MONEY', 'DATENEW'])
            ->map(function ($r) use ($paid, $moves) {
                $time = Carbon::parse($r->DATENEW)->format(self::FORMAT);
                $after = $r->MONEY;
                foreach ($moves as $op) {
                    if ($op['from'] === $r->MONEY && $time > $op['after'] && ($op['until'] === null || $time <= $op['until'])) {
                        $after = $op['to'];
                        break;
                    }
                }
                $lines = $paid[$r->ID] ?? collect();

                return [
                    'time' => $time,
                    'date' => substr($time, 0, 10),
                    'now' => $r->MONEY,
                    'after' => $after,
                    'takings' => (float) $lines->where('type', '!=', 'debtpaid')->sum('total'),
                    'cash' => (float) $lines->whereIn('type', self::CASH_TYPES)->sum('total'),
                ];
            });
    }

    /**
     * One column per date; each run of receipts on a close is a bar from its
     * first to its last sale. Bars that overlap in time go on a second lane.
     *
     * @param  array<string, array<string, mixed>>  $closes
     * @return array<int, array<string, mixed>>
     */
    private function timeline(Collection $receipts, array $closes): array
    {
        $days = [];

        foreach ($receipts->groupBy('date')->sortKeys() as $date => $rows) {
            $segments = $rows->groupBy(fn ($r) => $r['now'].'|'.$r['after'])->map(function ($group) use ($closes) {
                $from = $group->min('time');
                $to = $group->max('time');
                $left = $this->position($from);

                return [
                    'now' => $closes[$group->first()['now']],
                    'after' => $closes[$group->first()['after']],
                    'moved' => $group->first()['now'] !== $group->first()['after'],
                    'from' => $from,
                    'to' => $to,
                    'left' => $left,
                    'width' => max(0.0, $this->position($to) - $left),
                    'n' => $group->count(),
                    'takings' => round($group->sum('takings'), 2),
                    'lane' => 0,
                ];
            })->sortBy('from')->values()->all();

            $lastEnd = null;
            foreach ($segments as $i => $segment) {
                if ($lastEnd !== null && $segment['from'] < $lastEnd) {
                    $segments[$i]['lane'] = 1;
                } else {
                    $lastEnd = $segment['to'];
                }
            }

            $marks = collect($closes)
                ->flatMap(fn ($c) => [$c['start'], $c['end']])
                ->filter(fn ($t) => $t !== null && str_starts_with($t, $date))
                ->unique()->sort()
                ->map(fn ($t) => ['time' => substr($t, 11, 5), 'left' => $this->position($t)])
                ->values()->all();

            $days[] = [
                'label' => Carbon::parse($date)->format('D j M'),
                'segments' => $segments,
                'marks' => $marks,
                'two' => collect($segments)->contains('lane', 1),
            ];
        }

        return $days;
    }

    /** Where a time sits on the 06:00 to 21:00 axis, as a percentage. */
    private function position(string $time): float
    {
        $hours = (int) substr($time, 11, 2) + (int) substr($time, 14, 2) / 60;

        return round(max(0.0, min(1.0, ($hours - self::AXIS_START) / self::AXIS_HOURS)) * 100, 1);
    }

    /**
     * @param  array<string, array<string, mixed>>  $closes
     * @return array<int, array<string, mixed>>
     */
    private function totals(Collection $receipts, array $closes): array
    {
        $out = [];
        foreach ($closes as $money => $close) {
            $now = $receipts->where('now', $money);
            $after = $receipts->where('after', $money);
            if ($now->count() === $after->count()) {
                continue;
            }
            $out[] = [
                'seq' => $close['seq'],
                'colour' => $close['colour'],
                'receipts' => [$now->count(), $after->count()],
                'takings' => [round($now->sum('takings'), 2), round($after->sum('takings'), 2)],
                'cash' => [round($now->sum('cash'), 2), round($after->sum('cash'), 2)],
            ];
        }

        return $out;
    }

    /**
     * The fix in words, one line per write, with the column change beside it.
     *
     * @param  array<int, array<string, mixed>>  $ops
     * @param  array<string, array<string, mixed>>  $closes
     * @return array<int, array{text: string, code: string}>
     */
    private function writes(array $ops, array $closes): array
    {
        $short = fn (?string $money) => $money === null ? 'NULL' : substr($money, 0, 8).'…';

        return array_map(function (array $op) use ($closes, $short) {
            if ($op['type'] === 'receipts') {
                $until = $op['until'] ? ' up to '.$this->at($op['until']) : '';

                return [
                    'text' => "{$op['count']} receipts timed after ".$this->at($op['after'])."{$until} move from close #{$closes[$op['from']]['seq']} to close #{$closes[$op['to']]['seq']}",
                    'code' => 'RECEIPTS.MONEY '.$short($op['from']).' → '.$short($op['to']),
                ];
            }

            return [
                'text' => "Close #{$closes[$op['money']]['seq']} ".($op['column'] === 'DATEEND' ? 'ends' : 'starts').' at '.$this->at($op['to']),
                'code' => "CLOSEDCASH.{$op['column']} ".($op['from'] ?? 'NULL').' → '.$op['to'],
            ];
        }, $ops);
    }

    /**
     * Till counts saved against the closes involved.
     *
     * @param  array<int, string>  $monies
     * @param  array<string, array<string, mixed>>  $closes
     * @return array<int, array<string, mixed>>
     */
    private function counts(array $monies, array $closes): array
    {
        return CashReconciliation::whereIn('closed_cash_id', $monies)->get()
            ->map(fn (CashReconciliation $r) => [
                'seq' => $closes[$r->closed_cash_id]['seq'],
                'date' => Carbon::parse($r->date)->format('D j M Y'),
                'counted' => $r->counted_at !== null,
                'variance' => (float) $r->variance,
            ])->all();
    }

    /** @param  Collection<int, string>  $dates */
    private function joinDays(Collection $dates): string
    {
        if ($dates->isEmpty()) {
            return 'Two days';
        }
        $last = Carbon::parse($dates->last());

        return $dates->slice(0, -1)->map(fn ($d) => Carbon::parse($d)->format('D j M'))
            ->push($last->format('D j M Y'))
            ->join(', ', ' and ');
    }

    private function at(string $time): string
    {
        return Carbon::parse($time)->format('D j M Y H:i:s');
    }
}
