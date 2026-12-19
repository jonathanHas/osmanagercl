<?php

namespace App\Services\Till;

use App\Models\CustomerRequest;
use App\Models\CustomerRequestItem;
use App\Models\POS\Payment;
use App\Models\POS\SharedTicket;
use App\Models\POS\TicketLine;
use App\Models\TillBasket;
use App\Models\TillBasketLine;
use App\Models\TillPin;
use App\Models\TillStoredTicket;
use App\Models\User;
use App\Services\ChristmasOrderService;
use App\Support\PosProductAttributes;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Puts a hamper order, a sample hamper or a basket built in the Till section
 * on the till's pinned list as a ready-made ticket, and follows it: still
 * pinned, open at a till, sold. TillTicketBuilder prices the lines.
 *
 * The only writer of the POS table SHAREDTICKETS. It inserts new rows, and
 * updates or deletes only rows it made itself (those listed in `till_pins`);
 * tickets pinned at the till are never touched. Every write is refused unless
 * `till.pins_enabled` is on.
 *
 * Each line of a pushed ticket carries `osm.pin` (the pin's uuid). uniCenta
 * saves a line's properties with the sale, so the receipt can be found later
 * and the order marked paid.
 */
class TillPinService
{
    public const PROP_PIN = 'osm.pin';

    public const PROP_ORDER = 'osm.order';

    public const PROP_BASKET = 'osm.basket';

    /**
     * How long a ticket that has left the pinned list is looked for among the
     * sales. One deleted at the till never sells; without a limit it would
     * widen the search through the receipts for ever.
     */
    public const SYNC_DAYS = 45;

    /** Tenders that settle an order's payment status on their own. */
    private const TENDERS = [
        'cash' => CustomerRequest::PAYMENT_CASH,
        'magcard' => CustomerRequest::PAYMENT_CARD,
    ];

    public function __construct(
        private SharedTicketEncoder $encoder,
        private TillTicketBuilder $builder,
        private ChristmasOrderService $orders,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('till.pins_enabled');
    }

    /**
     * What would go to the till for this order now, at current till prices.
     *
     * `lines` is for the screen (and is what gets remembered on the pin),
     * `skipped` are order lines that cannot be sent, `ticket` the till lines
     * themselves, without the pin's own reference.
     *
     * @return array{
     *     lines: list<array{name: string, quantity: float, by_weight: bool, price: float, value: float, deposit: bool}>,
     *     skipped: list<array{name: string, reason: string}>,
     *     total: float,
     *     hash: string,
     *     ticket: list<TillTicketLine>,
     * }
     */
    public function preview(CustomerRequest $order): array
    {
        $order->loadMissing('items');

        $hampers = max(1, (int) ($order->hamper_count ?? 1));

        $rows = $order->items
            ->reject(fn (CustomerRequestItem $item) => $item->section === CustomerRequestItem::SECTION_HAMPER)
            ->reject(fn (CustomerRequestItem $item) => in_array($item->status, [
                CustomerRequestItem::STATUS_CANCELLED,
                CustomerRequestItem::STATUS_NOT_AVAILABLE,
            ], true))
            ->map(fn (CustomerRequestItem $item) => new TicketRow(
                label: $item->label(),
                productCode: blank($item->product_code) ? null : (string) $item->product_code,
                quantity: (float) $item->quantity,
                unit: match ($item->unit) {
                    CustomerRequestItem::UNIT_EUR => TicketRow::UNIT_EUR,
                    CustomerRequestItem::UNIT_KG => TicketRow::UNIT_KG,
                    default => TicketRow::UNIT_COUNT,
                },
                times: $hampers,
                // A typed line carries the price staff gave it; a product's comes from the till.
                price: blank($item->product_code) && $item->unit_price !== null ? (float) $item->unit_price : null,
            ))
            ->values()
            ->all();

        return $this->builder->build($rows);
    }

    /**
     * What would go to the till for this basket now, at current till prices.
     * Same shape as preview(). A barcode nothing was found for goes on as a
     * €0 line that names it.
     */
    public function previewBasket(TillBasket $basket): array
    {
        $basket->loadMissing('lines');

        return $this->builder->build($basket->lines->map(fn (TillBasketLine $line) => new TicketRow(
            label: $line->name,
            productCode: $line->product_code,
            quantity: (float) $line->quantity,
            unit: $line->by_weight ? TicketRow::UNIT_KG : TicketRow::UNIT_COUNT,
            placeholder: $line->isUnknown() ? self::unknownName($line) : null,
        ))->all());
    }

    /** What the till shows for a scanned barcode that matched nothing. */
    public static function unknownName(TillBasketLine $line): string
    {
        return Str::limit('NOT FOUND '.($line->unknown_barcode ?: $line->name), 120, '');
    }

    /**
     * Send the order to the pinned list as a new ticket.
     *
     * A customer's order has one ticket on the till at a time; a sample hamper
     * can be sent again each time one is sold.
     */
    public function push(CustomerRequest $order, User $user): TillPin
    {
        $this->guardEnabled();

        if (! $order->isHamper()) {
            throw new DomainException('Only hamper orders and sample hampers can be sent to the till.');
        }

        if (! $order->isHamperSample() && $this->livePin($order) !== null) {
            throw new DomainException('This order is already on the till. Update or remove that ticket first.');
        }

        $preview = $this->preview($order);

        if ($preview['ticket'] === []) {
            throw new DomainException('There is nothing on this order that can be sent to the till.');
        }

        return $this->send(['customer_request_id' => $order->id], $this->ticketName($order), $preview, $user);
    }

    /**
     * Send a basket to the pinned list as a new ticket. A basket has one ticket
     * on the till at a time.
     */
    public function pushBasket(TillBasket $basket, User $user): TillPin
    {
        $this->guardEnabled();

        if ($basket->abandoned_at !== null) {
            throw new DomainException('This basket has been abandoned.');
        }

        if (TillPin::query()->live()->where('till_basket_id', $basket->id)->exists()) {
            throw new DomainException('This basket is already on the till. Update or remove that ticket first.');
        }

        if (TillPin::query()->where('till_basket_id', $basket->id)->whereNotNull('sold_at')->exists()) {
            throw new DomainException('This basket has already been sold at the till.');
        }

        $preview = $this->previewBasket($basket);

        if ($preview['ticket'] === []) {
            throw new DomainException('There is nothing in this basket that can be sent to the till.');
        }

        return $this->send(['till_basket_id' => $basket->id], $this->basketTicketName($basket, $user), $preview, $user);
    }

    /**
     * @param  array<string, int>  $owner  the pin's order or basket
     * @param  array<string, mixed>  $preview
     */
    private function send(array $owner, string $name, array $preview, User $user): TillPin
    {
        $uuid = (string) Str::uuid();

        // The record first, so there is never a row on the till that is not ours on paper.
        $pin = TillPin::create($owner + [
            'uuid' => $uuid,
            'name' => $name,
            'lines' => ['sent' => $preview['lines'], 'skipped' => $preview['skipped']],
            'total' => $preview['total'],
            'content_hash' => $preview['hash'],
            'pushed_by' => $user->id,
            'pushed_at' => now(),
        ]);

        try {
            SharedTicket::create([
                'ID' => $uuid,
                'NAME' => $name,
                'CONTENT' => $this->content($pin, $preview['ticket']),
                'PICKUPID' => 0,
            ]);
        } catch (Throwable $e) {
            $pin->delete();

            throw $e;
        }

        return $pin;
    }

    /**
     * Replace a ticket that is still on the pinned list with the order as it is
     * now. False when a till has taken it in the meantime.
     */
    public function refresh(TillPin $pin, User $user): bool
    {
        $this->guardEnabled();

        if (! $pin->isLive()) {
            throw new DomainException('That ticket is no longer on the till.');
        }

        if ($pin->till_basket_id !== null) {
            $preview = $this->previewBasket($pin->basket()->with('lines')->firstOrFail());
            $name = $pin->name;             // it carries the time it was first sent
        } else {
            $order = $pin->request()->with('items')->firstOrFail();
            $preview = $this->preview($order);
            $name = $this->ticketName($order);
        }

        if ($preview['ticket'] === []) {
            throw new DomainException('There is nothing left that can be sent to the till.');
        }

        // One statement, keyed on our own id: if a till opened the ticket a
        // moment ago the row is gone and nothing is written.
        $updated = SharedTicket::query()->whereKey($pin->uuid)->update([
            'NAME' => $name,
            'CONTENT' => $this->content($pin, $preview['ticket']),
        ]);

        if ($updated === 0) {
            return false;
        }

        $pin->update([
            'name' => $name,
            'lines' => ['sent' => $preview['lines'], 'skipped' => $preview['skipped']],
            'total' => $preview['total'],
            'content_hash' => $preview['hash'],
            'pushed_by' => $user->id,
        ]);

        return true;
    }

    /**
     * Take the ticket off the pinned list and stop following it. True when it
     * was still pinned and has been deleted; false when it had already left the
     * list (a till has it open, or deleted it), in which case only the record
     * is closed.
     */
    public function remove(TillPin $pin, User $user): bool
    {
        $this->guardEnabled();

        if (! $pin->isLive()) {
            throw new DomainException('That ticket is no longer on the till.');
        }

        $deleted = SharedTicket::query()->whereKey($pin->uuid)->delete() > 0;

        if (! $deleted && $this->sync(collect([$pin])) > 0) {
            throw new DomainException('That ticket has just been sold at the till.');
        }

        $pin->update(['removed_at' => now(), 'removed_by' => $user->id]);

        return $deleted;
    }

    /**
     * Send an order's ticket again after it has left the pinned list without
     * being sold: uniCenta loses a pinned ticket that is opened while no user
     * is picked. The lost ticket's record is closed and a new ticket goes on
     * the list under a new id, so it can never collide with the old one if a
     * till does still hold it and pins it again.
     */
    public function resend(TillPin $pin, User $user): TillPin
    {
        $this->guardEnabled();

        if (! $pin->isLive()) {
            throw new DomainException('That ticket is no longer on the till.');
        }

        $order = $pin->customer_request_id === null ? null : $pin->request()->with('items')->first();

        if ($order === null) {
            throw new DomainException('Only a hamper order or sample hamper can be sent again from here.');
        }

        if (SharedTicket::query()->whereKey($pin->uuid)->exists()) {
            throw new DomainException('That ticket is still on the till\'s pinned list, so it was not sent again.');
        }

        if ($this->sync(collect([$pin])) > 0) {
            throw new DomainException('That ticket has just been sold at the till.');
        }

        // Worked out before the old record is closed: nothing to send, nothing changed.
        $preview = $this->preview($order);

        if ($preview['ticket'] === []) {
            throw new DomainException('There is nothing on this order that can be sent to the till.');
        }

        $pin->update(['removed_at' => now(), 'removed_by' => $user->id]);

        try {
            return $this->send(['customer_request_id' => $order->id], $this->ticketName($order), $preview, $user);
        } catch (Throwable $e) {
            $pin->update(['removed_at' => null, 'removed_by' => null]);

            throw $e;
        }
    }

    /**
     * Hash of a pinned ticket's bytes: what a screen showed, so a later action
     * can tell whether the till has changed the ticket since.
     */
    public static function contentHash(?string $content): string
    {
        return hash('sha256', (string) $content);
    }

    /**
     * Take a ticket that a till pinned off the pinned list and keep it here,
     * byte for byte, so restore() can put it back as it was.
     *
     * `$seenHash` is the hash of the ticket the person was looking at. The row
     * is deleted only if it still holds those bytes, so a ticket a till has
     * opened and pinned again in the meantime is left alone. Tickets this app
     * sent are not kept this way: they have their own Remove, and their basket
     * or order can send them again.
     *
     * @param  array{total: ?float, lines: ?int, pinned_at: ?\DateTimeInterface}  $summary  what the ticket was read as, for lists
     */
    public function store(string $ticketId, string $seenHash, User $user, array $summary = []): TillStoredTicket
    {
        $this->guardEnabled();

        $row = SharedTicket::query()->toBase()->where('ID', $ticketId)->first(['ID', 'NAME', 'CONTENT', 'APPUSER', 'PICKUPID']);

        if ($row === null) {
            throw new DomainException('That ticket is no longer on the till. A till has opened it or removed it.');
        }

        if (TillPin::query()->live()->where('uuid', $ticketId)->exists()) {
            throw new DomainException('That ticket was sent from here. Remove it from its basket or order instead.');
        }

        $content = $row->CONTENT === null ? null : (string) $row->CONTENT;

        if (! hash_equals(self::contentHash($content), $seenHash)) {
            throw new DomainException('That ticket has changed at the till since this page was loaded. Look at it again first.');
        }

        // Kept before it is deleted: if the delete then fails the copy is
        // dropped, and a ticket is never off the till without a copy here.
        $stored = TillStoredTicket::create([
            'ticket_id' => (string) $row->ID,
            'name' => (string) $row->NAME,
            'app_user' => $row->APPUSER,
            'pickup_id' => (int) $row->PICKUPID,
            'content' => $content === null ? null : base64_encode($content),
            'content_hash' => self::contentHash($content),
            'total' => $summary['total'] ?? null,
            'line_count' => $summary['lines'] ?? null,
            'pinned_at' => $summary['pinned_at'] ?? null,
            'stored_by' => $user->id,
            'stored_at' => now(),
        ]);

        try {
            // The content is part of the condition, so the bytes deleted are the bytes kept.
            $deleted = SharedTicket::query()
                ->where('ID', $ticketId)
                ->when($content === null, fn ($query) => $query->whereNull('CONTENT'), fn ($query) => $query->where('CONTENT', $content))
                ->delete();
        } catch (Throwable $e) {
            $stored->delete();

            throw $e;
        }

        if ($deleted === 0) {
            $stored->delete();

            throw new DomainException('A till has just opened or changed that ticket, so it was left where it is.');
        }

        return $stored;
    }

    /**
     * Put a kept ticket back on the till's pinned list exactly as it was taken
     * off: same id, name, pickup number and bytes.
     */
    public function restore(TillStoredTicket $stored, User $user): void
    {
        $this->guardEnabled();

        if ($stored->restored_at !== null) {
            throw new DomainException('That ticket has already been put back on the till.');
        }

        $content = $stored->bytes();

        if ($content === false || ($content !== null && ! hash_equals($stored->content_hash, self::contentHash($content)))) {
            throw new DomainException('The kept copy of that ticket is damaged, so it was not put back.');
        }

        if (SharedTicket::query()->whereKey($stored->ticket_id)->exists()) {
            throw new DomainException('A ticket with the same id is already on the till, so this one was not put back.');
        }

        SharedTicket::query()->insert([
            'ID' => $stored->ticket_id,
            'NAME' => $stored->name,
            'CONTENT' => $content,
            'APPUSER' => $stored->app_user,
            'PICKUPID' => $stored->pickup_id,
        ]);

        $stored->update(['restored_at' => now(), 'restored_by' => $user->id]);
    }

    /**
     * Everything the Till card on an order's page shows: what would be sent
     * now, the tickets sent so far and where each stands. Checks for a sale
     * first. Touches the till only when sending is switched on or the order
     * already has tickets.
     *
     * @return array{
     *     enabled: bool,
     *     error: ?string,
     *     preview: ?array<string, mixed>,
     *     pins: Collection<int, TillPin>,
     *     states: array<int, string>,
     *     live: ?TillPin,
     *     stale: bool,
     * }
     */
    public function card(CustomerRequest $order): array
    {
        $card = [
            'enabled' => $this->enabled(),
            'error' => null,
            'preview' => null,
            'pins' => $order->tillPins()->with('pusher')->get(),
            'states' => [],
            'live' => null,
            'stale' => false,
        ];

        try {
            if ($card['pins']->contains(fn (TillPin $pin) => $pin->isLive()) && $this->sync($card['pins']) > 0) {
                $order->refresh();
            }

            $card['states'] = $this->states($card['pins']);
            $card['live'] = $card['pins']->first(fn (TillPin $pin) => $pin->isLive());

            if ($card['enabled']) {
                $card['preview'] = $this->preview($order);
                $card['stale'] = $card['live'] !== null && $this->isStale($card['live'], $card['preview']);
            }
        } catch (Throwable $e) {
            report($e);
            $card['error'] = 'The till could not be reached, so nothing can be sent to it just now.';
        }

        return $card;
    }

    /**
     * For a list of orders: where each one's latest ticket stands, for those
     * that have one on the till or sold.
     *
     * @param  iterable<CustomerRequest>  $orders
     * @return array<int, string> order id => TillPin::STATE_PINNED | STATE_OPEN | STATE_SOLD
     */
    public function orderStates(iterable $orders): array
    {
        $ids = collect($orders)->pluck('id')->all();

        if ($ids === []) {
            return [];
        }

        $pins = TillPin::query()
            ->whereIn('customer_request_id', $ids)
            ->whereNull('removed_at')
            ->orderBy('id')
            ->get()
            ->keyBy('customer_request_id');     // the latest per order wins

        if ($pins->isEmpty()) {
            return [];
        }

        try {
            $states = $this->states($pins);
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        return $pins->mapWithKeys(fn (TillPin $pin, $orderId) => [(int) $orderId => $states[$pin->id]])->all();
    }

    /** The order's ticket that is still somewhere on the till, if any. */
    public function livePin(CustomerRequest $order): ?TillPin
    {
        return TillPin::query()->live()->where('customer_request_id', $order->id)->latest('id')->first();
    }

    /**
     * Where each pin stands.
     *
     * @param  iterable<TillPin>  $pins
     * @return array<int, string> pin id => TillPin::STATE_*
     */
    public function states(iterable $pins): array
    {
        $pins = collect($pins);
        $live = $pins->filter(fn (TillPin $pin) => $pin->isLive());
        $pinned = $live->isEmpty()
            ? []
            : SharedTicket::query()->whereIn('ID', $live->pluck('uuid')->all())->pluck('ID')->flip()->all();

        return $pins->mapWithKeys(fn (TillPin $pin) => [$pin->id => match (true) {
            $pin->sold_at !== null => TillPin::STATE_SOLD,
            $pin->removed_at !== null => TillPin::STATE_REMOVED,
            isset($pinned[$pin->uuid]) => TillPin::STATE_PINNED,
            default => TillPin::STATE_OPEN,
        }])->all();
    }

    /** Has the order changed (or have till prices) since this ticket was sent? */
    public function isStale(TillPin $pin, array $preview): bool
    {
        return $pin->isLive() && $pin->content_hash !== $preview['hash'];
    }

    /**
     * Look for the sale of every ticket that has left the pinned list, record
     * it and mark the order paid. Reads the till only.
     *
     * @param  Collection<int, TillPin>|null  $pins  default: every live pin
     * @return int how many were found sold
     */
    public function sync(?Collection $pins = null): int
    {
        $pins = ($pins ?? TillPin::query()->live()->get())->filter(fn (TillPin $pin) => $pin->isLive())->values();

        if ($pins->isEmpty()) {
            return 0;
        }

        $stillPinned = SharedTicket::query()->whereIn('ID', $pins->pluck('uuid')->all())->pluck('ID')->flip();
        $gone = $pins
            ->reject(fn (TillPin $pin) => $stillPinned->has($pin->uuid))
            ->filter(fn (TillPin $pin) => $pin->pushed_at->gte(now()->subDays(self::SYNC_DAYS)))
            ->keyBy('uuid');

        if ($gone->isEmpty()) {
            return 0;
        }

        // The uuid makes a false match impossible; the date only keeps the
        // search to recent receipts (TICKETLINES.ATTRIBUTES has no index). A
        // day's margin covers any difference between the till's clock and ours.
        $since = $gone->min('pushed_at')->copy()->subDay();

        $rows = TicketLine::query()
            ->join('RECEIPTS', 'RECEIPTS.ID', '=', 'TICKETLINES.TICKET')
            ->join('TICKETS', 'TICKETS.ID', '=', 'TICKETLINES.TICKET')
            ->where('RECEIPTS.DATENEW', '>=', $since)
            ->where('TICKETS.TICKETTYPE', 0)                      // a sale, not its refund
            ->where('TICKETLINES.ATTRIBUTES', 'like', '%'.self::PROP_PIN.'%')
            ->orderBy('RECEIPTS.DATENEW')
            ->toBase()
            ->get([
                'TICKETLINES.TICKET as ticket',
                'TICKETLINES.ATTRIBUTES as attributes',
                'RECEIPTS.DATENEW as sold_at',
                'TICKETS.TICKETID as ticket_number',
            ]);

        $found = 0;

        foreach ($rows as $row) {
            $uuid = PosProductAttributes::parse((string) $row->attributes)[self::PROP_PIN] ?? null;
            $pin = $uuid === null ? null : $gone->get($uuid);

            if ($pin === null || $pin->sold_at !== null) {
                continue;
            }

            $this->markSold($pin, (string) $row->ticket, (int) $row->ticket_number, (string) $row->sold_at);
            $found++;
        }

        return $found;
    }

    private function markSold(TillPin $pin, string $receipt, int $number, string $soldAt): void
    {
        $payments = Payment::query()->where('RECEIPT', $receipt)->get(['PAYMENT', 'TOTAL']);
        $tenders = $payments->pluck('PAYMENT')->map(fn ($tender) => (string) $tender)->unique()->sort()->values();

        $pin->update([
            'sold_at' => $soldAt,
            'receipt_id' => $receipt,
            'ticket_number' => $number,
            'payment' => $tenders->isEmpty() ? null : Str::limit($tenders->implode(','), 60, ''),
            'sold_total' => $payments->isEmpty() ? null : round((float) $payments->sum(fn (Payment $payment) => (float) $payment->TOTAL), 2),
        ]);

        // One plain tender settles the order; anything else (split, voucher, on
        // account) is left for staff to record.
        $order = $pin->request;
        $status = $tenders->count() === 1 ? (self::TENDERS[$tenders->first()] ?? null) : null;

        if ($order !== null && $status !== null && ! $order->isHamperSample() && ! $order->isPaid()) {
            $order->forceFill(['payment_status' => $status])->save();
        }

        // Paid for at the till is handed over: a customer's hamper order is
        // finished, whatever it was paid with, so nobody has to press Collected.
        // Logged against whoever sent the ticket. A sample hamper stays, to be
        // sent again.
        $by = $pin->pusher ?? $order?->creator;

        if ($order !== null && $order->isHamperOrder() && $order->isOpen() && $by !== null) {
            $this->orders->setStage($order, 'collected', $by);
        }
    }

    /**
     * @param  list<TillTicketLine>  $ticket
     */
    private function content(TillPin $pin, array $ticket): string
    {
        $stamp = [self::PROP_PIN => $pin->uuid] + ($pin->till_basket_id !== null
            ? [self::PROP_BASKET => (string) $pin->till_basket_id]
            : [self::PROP_ORDER => (string) $pin->customer_request_id]);

        $lines = array_map(fn (TillTicketLine $line) => new TillTicketLine(
            $line->productId,
            $line->multiply,
            $line->price,
            $line->tax,
            $line->properties + $stamp,
        ), $ticket);

        return $this->encoder->encode($pin->uuid, (int) now()->getTimestampMs(), $lines);
    }

    /**
     * "Scan 14 - Mary (Katelyn 10:42)": the number first, because the till
     * lists pinned tickets in no useful order and staff look for it by eye.
     */
    private function basketTicketName(TillBasket $basket, User $user): string
    {
        $who = Str::limit((string) Str::of((string) $user->name)->before(' '), 20, '');

        return $basket->number()
            .(filled($basket->label) ? ' - '.Str::limit((string) $basket->label, 80, '') : '')
            .' ('.trim($who.' '.now()->format('H:i')).')';
    }

    private function ticketName(CustomerRequest $order): string
    {
        if ($order->isHamperSample()) {
            return Str::limit('Sample: '.$order->customer_name, 120, '');
        }

        $when = $order->wanted_on === null
            ? ''
            : ' ('.$order->wanted_on->format('D j M').(filled($order->collection_slot) ? ' '.$order->collection_slot : '').')';

        return Str::limit('Hamper: '.$order->customer_name, 120, '').Str::limit($when, 60, '');
    }

    private function guardEnabled(): void
    {
        if (! $this->enabled()) {
            throw new DomainException('Sending to the till is switched off on this system.');
        }
    }
}
