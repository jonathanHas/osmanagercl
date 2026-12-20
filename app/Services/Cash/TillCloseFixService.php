<?php

namespace App\Services\Cash;

use App\Models\CashReconciliation;
use App\Models\POS\ClosedCash;
use App\Models\POS\Receipt;
use App\Models\TillCloseFix;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Puts a till close right (Till close check). The only code in the app that
 * changes `RECEIPTS.MONEY` or the dates of a `CLOSEDCASH` row, and the only
 * writer of `till_close_fixes`.
 *
 * A fix is whatever TillCloseCheckService proposes for the problem, read fresh
 * at the moment of applying. Every row changed is written to the fix's
 * `changes` first-hand (receipt ids, old and new close times, the till counts
 * touched), so undo puts back exactly those rows and nothing else. A close
 * time is only changed when it still holds the value the page showed.
 */
class TillCloseFixService
{
    private const FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private readonly TillCloseCheckService $check,
        private readonly TillCountService $counts,
    ) {}

    public function apply(string $signature, User $user): TillCloseFix
    {
        $problem = $this->check->find($signature);

        if ($problem === null) {
            throw new RuntimeException('That problem is no longer there. Nothing was changed.');
        }
        if (! $problem['fixable']) {
            throw new RuntimeException('There is no fix for that problem. Nothing was changed.');
        }

        $fix = DB::connection('pos')->transaction(fn () => DB::transaction(function () use ($problem, $user) {
            $changes = [];

            foreach ($problem['ops'] as $op) {
                $changes[] = $op['type'] === 'receipts' ? $this->moveReceipts($op) : $this->setCloseTime($op);
            }

            $changes[] = ['type' => 'counts', 'rows' => $this->refreshCounts($problem)];

            return TillCloseFix::create([
                'signature' => $problem['signature'],
                'kind' => $problem['kind'],
                'action' => TillCloseFix::ACTION_FIX,
                'pos_host' => $problem['host'],
                'title' => $problem['title'],
                'detail' => collect($problem['writes'])->pluck('text')->join('; '),
                'changes' => $changes,
                'user_id' => $user->id,
            ]);
        }));

        $this->check->forget();

        return $fix;
    }

    public function undo(TillCloseFix $fix, User $user): void
    {
        if ($fix->undone_at !== null) {
            throw new RuntimeException('That has already been undone.');
        }

        if ($fix->action === TillCloseFix::ACTION_FIX) {
            DB::connection('pos')->transaction(fn () => DB::transaction(function () use ($fix, $user) {
                foreach (array_reverse($fix->changes ?? []) as $change) {
                    match ($change['type']) {
                        'receipts' => $this->returnReceipts($change),
                        'close' => $this->setCloseTime([
                            'money' => $change['money'], 'column' => $change['column'],
                            'from' => $change['to'], 'to' => $change['from'],
                        ]),
                        'counts' => $this->restoreCounts($change['rows']),
                    };
                }

                $fix->update(['undone_at' => now(), 'undone_by' => $user->id]);
            }));
        } else {
            $fix->update(['undone_at' => now(), 'undone_by' => $user->id]);
        }

        $this->check->forget();
    }

    /** Keep a problem off the list without changing anything on the till. */
    public function markChecked(string $signature, User $user): TillCloseFix
    {
        $problem = $this->check->find($signature);

        if ($problem === null) {
            throw new RuntimeException('That problem is no longer there.');
        }

        return TillCloseFix::create([
            'signature' => $problem['signature'],
            'kind' => $problem['kind'],
            'action' => TillCloseFix::ACTION_CHECKED,
            'pos_host' => $problem['host'],
            'title' => $problem['title'],
            'detail' => 'Marked as checked, nothing changed',
            'user_id' => $user->id,
        ]);
    }

    // ------------------------------------------------------------------ writes

    /**
     * @param  array<string, mixed>  $op
     * @return array<string, mixed>
     */
    private function moveReceipts(array $op): array
    {
        $ids = Receipt::where('MONEY', $op['from'])
            ->where('DATENEW', '>', $op['after'])
            ->when($op['until'], fn ($q, $until) => $q->where('DATENEW', '<=', $until))
            ->lockForUpdate()
            ->pluck('ID')
            ->all();

        foreach (array_chunk($ids, 500) as $chunk) {
            Receipt::whereIn('ID', $chunk)->where('MONEY', $op['from'])->update(['MONEY' => $op['to']]);
        }

        return ['type' => 'receipts', 'from' => $op['from'], 'to' => $op['to'], 'ids' => $ids];
    }

    /** @param  array<string, mixed>  $change */
    private function returnReceipts(array $change): void
    {
        foreach (array_chunk($change['ids'], 500) as $chunk) {
            Receipt::whereIn('ID', $chunk)->where('MONEY', $change['to'])->update(['MONEY' => $change['from']]);
        }
    }

    /**
     * Set a close's start or end, but only if it still holds the expected value.
     *
     * @param  array<string, mixed>  $op
     * @return array<string, mixed>
     */
    private function setCloseTime(array $op): array
    {
        $close = ClosedCash::lockForUpdate()->find($op['money']);
        $current = $close?->{$op['column']}?->format(self::FORMAT);

        if ($close === null || $current !== $op['from']) {
            throw new RuntimeException('A till close has changed since this page was loaded. Nothing was changed; reload and look again.');
        }

        $close->forceFill([$op['column'] => $op['to']])->save();

        return ['type' => 'close', 'money' => $op['money'], 'column' => $op['column'], 'from' => $op['from'], 'to' => $op['to']];
    }

    // -------------------------------------------------------------- till counts

    /**
     * Bring the till counts on the closes involved back in step: a count made
     * after the second Close Cash of a merged close belongs to the close that
     * now holds that day, and every count gets the till totals of its close as
     * they are now, then a fresh variance. Returns each row as it was.
     *
     * @param  array<string, mixed>  $problem
     * @return array<int, array<string, mixed>>
     */
    private function refreshCounts(array $problem): array
    {
        // Nothing moved (a dates-only fix): the counts' totals are unchanged, leave them be.
        if (! collect($problem['ops'])->contains('type', 'receipts')) {
            return [];
        }

        $rows = CashReconciliation::whereIn('closed_cash_id', $problem['monies'])->get();
        $before = $rows->map(fn (CashReconciliation $r) => [
            'id' => $r->id,
            'closed_cash_id' => $r->closed_cash_id,
            'pos_cash_total' => $r->pos_cash_total,
            'pos_card_total' => $r->pos_card_total,
            'variance' => $r->variance,
            'previous_float' => $r->previous_float,
            'previous_reconciliation_id' => $r->previous_reconciliation_id,
        ])->all();

        // A count made on the old close after the spare close had opened is a count
        // of the later day's cash, so it follows that day to the spare close.
        if ($problem['kind'] === 'merged') {
            $spare = collect($problem['ops'])->first(fn ($op) => $op['type'] === 'close' && $op['from'] === null);
            $spareStart = ClosedCash::find($spare['money'])?->DATESTART;
            $count = $rows->firstWhere('closed_cash_id', $problem['close']);

            if ($count && $spareStart
                && ! $rows->contains('closed_cash_id', $spare['money'])
                && $count->counted_at !== null && $count->counted_at->gt($spareStart)) {
                $count->closed_cash_id = $spare['money'];
                $count->saveQuietly();
            }
        }

        foreach ($rows as $row) {
            $pos = $this->counts->posTotals($row->closed_cash_id);
            $row->pos_cash_total = $pos['cash'];
            $row->pos_card_total = $pos['card'];
            $row->saveQuietly();
            $this->counts->recalculate($row);
        }

        return $before;
    }

    /** @param  array<int, array<string, mixed>>  $rows */
    private function restoreCounts(array $rows): void
    {
        foreach ($rows as $was) {
            $row = CashReconciliation::find($was['id']);
            if ($row === null) {
                continue;
            }
            $row->forceFill(collect($was)->except('id')->all())->saveQuietly();
        }
    }
}
