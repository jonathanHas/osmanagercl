<?php

namespace App\Services\Till;

use App\Models\TillBasket;
use App\Models\TillBasketLine;
use App\Models\TillPin;
use App\Models\User;
use Throwable;

/**
 * What the Till screens show of a basket: its lines at the till's prices of the
 * moment, the total, and where its ticket stands. Reads only; the till is
 * looked at for prices and, when the basket has been sent, for its ticket.
 */
class TillScreen
{
    public const BUILDING = 'building';

    public function __construct(private TillPinService $pins) {}

    /**
     * @return array<string, mixed>
     */
    public function basket(TillBasket $basket): array
    {
        $basket->load('lines');
        $preview = $this->pins->previewBasket($basket);

        $priced = collect($preview['lines'])->groupBy('row');
        $skipped = collect($preview['skipped'])->keyBy('row');

        $lines = $basket->lines->values()->map(function (TillBasketLine $line, int $index) use ($priced, $skipped) {
            $own = $priced->get($index, collect())->firstWhere('deposit', false);
            $deposit = $priced->get($index, collect())->firstWhere('deposit', true);

            return [
                'id' => $line->id,
                'code' => $line->product_code,
                'name' => $own['name'] ?? $line->name,
                'quantity' => (float) $line->quantity,
                'by_weight' => (bool) $line->by_weight,
                'unknown' => $line->isUnknown(),
                'barcode' => $line->unknown_barcode,
                'price' => $own['price'] ?? null,
                'value' => $own['value'] ?? 0.0,
                'deposit' => $deposit === null ? null : ['name' => $deposit['name'], 'value' => $deposit['value']],
                // Left off the ticket, and why: the product has gone from the till since it was added.
                'problem' => $skipped->get($index)['reason'] ?? null,
            ];
        })->all();

        $pin = $basket->tillPins()->with('pusher')->latest('id')->first();
        $state = self::BUILDING;

        if ($pin !== null && $pin->isLive()) {
            $this->pins->sync(collect([$pin]));
            $pin->refresh();
        }

        if ($pin !== null && $pin->removed_at === null) {
            $state = $this->pins->states([$pin])[$pin->id];
        }

        return [
            'id' => $basket->id,
            'number' => $basket->number(),
            'label' => $basket->label,
            'lines' => $lines,
            'count' => count($lines),
            'total' => $preview['total'],
            'state' => $state,
            'state_label' => $state === self::BUILDING ? 'Not sent yet' : TillPin::STATE_LABELS[$state],
            // On the till, and the basket (or a till price) has changed since.
            'stale' => $state === TillPin::STATE_PINNED && $this->pins->isStale($pin, $preview),
            'sent' => $state === self::BUILDING ? null : [
                'name' => $pin->name,
                'at' => $pin->pushed_at->format('H:i'),
                'by' => $pin->pusher?->name,
                'total' => (float) $pin->total,
                'payment' => $pin->paymentLabel(),
            ],
        ];
    }

    /**
     * Today's baskets, newest first, with where each stands. `error` is set
     * when the till could not be reached.
     *
     * @return list<array{id: int, number: string, label: ?string, time: string, state: string, state_label: string, total: float, payment: ?string, mine: bool}>
     */
    public function today(User $user, int $limit = 12): array
    {
        $baskets = TillBasket::query()
            ->current()
            ->whereDate('day', now()->toDateString())
            ->with(['tillPins', 'lines'])
            ->latest('id')
            ->limit($limit)
            ->get();

        $pins = $baskets->map(fn (TillBasket $basket) => $basket->tillPins->sortByDesc('id')->first())->filter()->values();

        try {
            $states = $this->pins->states($pins);
        } catch (Throwable $e) {
            report($e);
            $states = [];
        }

        return $baskets
            ->map(function (TillBasket $basket) use ($states, $user) {
                $pin = $basket->tillPins->sortByDesc('id')->first();
                $state = $pin === null || $pin->removed_at !== null ? self::BUILDING : ($states[$pin->id] ?? TillPin::STATE_OPEN);

                return [
                    'id' => $basket->id,
                    'number' => $basket->number(),
                    'label' => $basket->label,
                    'time' => ($pin?->pushed_at ?? $basket->created_at)->format('H:i'),
                    'state' => $state,
                    'state_label' => $state === self::BUILDING ? 'Not sent yet' : TillPin::STATE_LABELS[$state],
                    'total' => $pin === null || $state === self::BUILDING ? null : (float) ($pin->sold_total ?? $pin->total),
                    'payment' => $pin?->paymentLabel(),
                    'lines' => $basket->lines->count(),
                    'mine' => $basket->created_by === $user->id,
                ];
            })
            // An untouched, empty basket is noise.
            ->reject(fn (array $row) => $row['state'] === self::BUILDING && $row['lines'] === 0)
            // A paid basket is finished: leaving it listed invites someone to reopen it.
            ->reject(fn (array $row) => $row['state'] === TillPin::STATE_SOLD)
            ->values()
            ->all();
    }
}
