<?php

namespace App\Services\Till;

use App\Models\CustomerRequest;
use App\Models\CustomerRequestItem;
use App\Models\POS\Payment;
use App\Models\POS\SharedTicket;
use App\Models\POS\TicketLine;
use App\Models\Product;
use App\Models\Tax;
use App\Models\TillPin;
use App\Models\User;
use App\Support\PosProductAttributes;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Puts a hamper order (or a sample hamper) on the till's pinned list as a
 * ready-made ticket, and follows it: still pinned, open at a till, sold.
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

    /** The till's zero-rate tax category, which bottle deposit lines use. */
    private const DEPOSIT_TAX_CATEGORY = '000';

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

    public function __construct(private SharedTicketEncoder $encoder) {}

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

        $items = $order->items
            ->reject(fn (CustomerRequestItem $item) => $item->section === CustomerRequestItem::SECTION_HAMPER)
            ->reject(fn (CustomerRequestItem $item) => in_array($item->status, [
                CustomerRequestItem::STATUS_CANCELLED,
                CustomerRequestItem::STATUS_NOT_AVAILABLE,
            ], true))
            ->values();

        $products = $this->products($items->pluck('product_code')->filter()->map(fn ($code) => (string) $code)->unique()->all());
        $taxes = $this->taxes();
        $hampers = max(1, (int) ($order->hamper_count ?? 1));

        $lines = [];
        $skipped = [];
        $ticket = [];

        foreach ($items as $item) {
            $name = $item->label();

            if (blank($item->product_code)) {
                $skipped[] = ['name' => $name, 'reason' => 'Typed line with no till product: add it at the till.'];

                continue;
            }

            $product = $products[(string) $item->product_code] ?? null;

            if ($product === null) {
                $skipped[] = ['name' => $name, 'reason' => 'Not found on the till.'];

                continue;
            }

            $tax = $taxes[(string) $product->TAXCAT] ?? null;

            if ($tax === null) {
                $skipped[] = ['name' => $name, 'reason' => 'The till has no tax rate for this product.'];

                continue;
            }

            // The full stored price: a rounded one drifts by a cent over a few lines.
            $price = (float) $product->getRawOriginal('PRICESELL');
            $gross = $price * (1 + $tax->rate);
            $quantity = (float) $item->quantity;

            if ($item->unit === CustomerRequestItem::UNIT_EUR) {
                if ($gross <= 0) {
                    $skipped[] = ['name' => $name, 'reason' => 'No till price, so a euro amount cannot be turned into a quantity.'];

                    continue;
                }
                $quantity = $quantity / $gross;
            }

            $multiply = round($quantity * $hampers, 3);

            if ($multiply <= 0) {
                $skipped[] = ['name' => $name, 'reason' => 'The quantity comes to nothing.'];

                continue;
            }

            $properties = $this->lineProperties($product);
            $line = new TillTicketLine((string) $product->ID, $multiply, $price, $tax, $properties);

            $ticket[] = $line;
            $lines[] = [
                'name' => (string) $product->NAME,
                'quantity' => $multiply,
                'by_weight' => in_array($item->unit, [CustomerRequestItem::UNIT_KG, CustomerRequestItem::UNIT_EUR], true),
                'price' => round($gross, 2),
                'value' => round($line->gross(), 2),
                'deposit' => false,
            ];

            // The till adds a bottle deposit line from a script as a product is
            // scanned; a pinned ticket never passes through it, so add it here
            // the way script.Deposit.AddLine does.
            $deposit = $this->depositLine($product, $properties, $multiply, $taxes);

            if ($deposit !== null) {
                $ticket[] = $deposit;
                $lines[] = [
                    'name' => $deposit->properties['product.name'],
                    'quantity' => $multiply,
                    'by_weight' => false,
                    'price' => round($deposit->price, 2),
                    'value' => round($deposit->gross(), 2),
                    'deposit' => true,
                ];
            }
        }

        return [
            'lines' => $lines,
            'skipped' => $skipped,
            'total' => round(array_sum(array_map(fn (TillTicketLine $line) => $line->gross(), $ticket)), 2),
            'hash' => self::hash($ticket),
            'ticket' => $ticket,
        ];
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

        $uuid = (string) Str::uuid();
        $name = $this->ticketName($order);

        // The record first, so there is never a row on the till that is not ours on paper.
        $pin = TillPin::create([
            'uuid' => $uuid,
            'customer_request_id' => $order->id,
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
                'CONTENT' => $this->content($pin, $order, $preview['ticket']),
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

        $order = $pin->request()->with('items')->firstOrFail();
        $preview = $this->preview($order);

        if ($preview['ticket'] === []) {
            throw new DomainException('There is nothing on this order that can be sent to the till.');
        }

        $name = $this->ticketName($order);

        // One statement, keyed on our own id: if a till opened the ticket a
        // moment ago the row is gone and nothing is written.
        $updated = SharedTicket::query()->whereKey($pin->uuid)->update([
            'NAME' => $name,
            'CONTENT' => $this->content($pin, $order, $preview['ticket']),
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
    }

    /**
     * @param  list<TillTicketLine>  $ticket
     */
    private function content(TillPin $pin, CustomerRequest $order, array $ticket): string
    {
        $stamp = [self::PROP_PIN => $pin->uuid, self::PROP_ORDER => (string) $order->id];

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
     * The properties the till itself puts on a line: the product's own
     * attributes, then its name, flags and categories (TicketLineInfo's
     * constructor in 3.91.3).
     *
     * @return array<string, string>
     */
    private function lineProperties(Product $product): array
    {
        $flag = fn (string $column) => ((int) $product->getRawOriginal($column)) !== 0 ? 'true' : 'false';

        $properties = PosProductAttributes::parse($product->getRawOriginal('ATTRIBUTES'));

        $properties['product.name'] = (string) $product->NAME;
        $properties['product.com'] = $flag('ISCOM');
        $properties['product.kitchen'] = $flag('ISKITCHEN');
        $properties['product.service'] = $flag('ISSERVICE');
        $properties['product.vprice'] = $flag('ISVPRICE');
        $properties['product.verpatrib'] = $flag('ISVERPATRIB');
        if ($product->TEXTTIP !== null) {
            $properties['product.texttip'] = (string) $product->TEXTTIP;
        }
        $properties['product.warranty'] = $flag('WARRANTY');
        if (filled($product->ATTRIBUTESET_ID)) {
            $properties['product.attsetid'] = (string) $product->ATTRIBUTESET_ID;
        }
        $properties['product.taxcategoryid'] = (string) $product->TAXCAT;
        if (filled($product->CATEGORY)) {
            $properties['product.categoryid'] = (string) $product->CATEGORY;
        }

        return $properties;
    }

    /**
     * @param  array<string, string>  $properties  the product line's
     * @param  array<string, TillTax>  $taxes
     */
    private function depositLine(Product $product, array $properties, float $multiply, array $taxes): ?TillTicketLine
    {
        $id = $properties['deposit.id'] ?? '';
        $price = $properties['deposit.price'] ?? '';
        $tax = $taxes[self::DEPOSIT_TAX_CATEGORY] ?? null;

        if ($id === '' || ! is_numeric($price) || $tax === null || $properties['product.com'] === 'true') {
            return null;
        }

        return new TillTicketLine($id, $multiply, (float) $price, $tax, [
            'product.name' => $properties['deposit.name'] ?? 'Bottle deposit',
            'product.taxcategoryid' => self::DEPOSIT_TAX_CATEGORY,
            'deposit.for' => (string) $product->ID,
            'product.service' => 'true',
        ]);
    }

    /**
     * @param  list<string>  $codes
     * @return array<string, Product> keyed by barcode
     */
    private function products(array $codes): array
    {
        if ($codes === []) {
            return [];
        }

        // Named columns only: PRODUCTS.* would read every IMAGE blob.
        return Product::query()
            ->select([
                'ID', 'CODE', 'NAME', 'PRICESELL', 'TAXCAT', 'CATEGORY', 'ATTRIBUTES', 'ATTRIBUTESET_ID',
                'ISCOM', 'ISKITCHEN', 'ISSERVICE', 'ISVPRICE', 'ISVERPATRIB', 'TEXTTIP', 'WARRANTY',
            ])
            ->whereIn('CODE', $codes)
            ->get()
            ->keyBy(fn (Product $product) => (string) $product->CODE)
            ->all();
    }

    /**
     * The rate the till charges a walk-in customer per tax category: the tax
     * of that category with no customer category, as TaxesLogic picks it.
     *
     * @return array<string, TillTax>
     */
    private function taxes(): array
    {
        $taxes = [];

        foreach (Tax::query()->orderBy('RATEORDER')->orderBy('ID')->get() as $tax) {
            $category = (string) $tax->getRawOriginal('CATEGORY');

            if (filled($tax->getRawOriginal('CUSTCATEGORY')) || isset($taxes[$category])) {
                continue;
            }

            $order = $tax->getRawOriginal('RATEORDER');
            $parent = $tax->getRawOriginal('PARENTID');

            $taxes[$category] = new TillTax(
                id: (string) $tax->getRawOriginal('ID'),
                name: (string) $tax->getRawOriginal('NAME'),
                categoryId: $category,
                rate: (float) $tax->getRawOriginal('RATE'),
                customerCategoryId: null,
                parentId: filled($parent) ? (string) $parent : null,
                cascade: (bool) $tax->getRawOriginal('RATECASCADE'),
                order: $order === null ? null : (int) $order,
            );
        }

        return $taxes;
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

    /**
     * @param  list<TillTicketLine>  $ticket
     */
    private static function hash(array $ticket): string
    {
        return sha1(json_encode(array_map(fn (TillTicketLine $line) => [
            $line->productId,
            round($line->multiply, 3),
            round($line->price, 6),
            $line->tax->id,
            round($line->tax->rate, 6),
        ], $ticket)));
    }

    private function guardEnabled(): void
    {
        if (! $this->enabled()) {
            throw new DomainException('Sending to the till is switched off on this system.');
        }
    }
}
