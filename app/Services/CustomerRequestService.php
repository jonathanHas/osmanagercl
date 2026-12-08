<?php

namespace App\Services;

use App\Models\CustomerRequest;
use App\Models\CustomerRequestItem;
use App\Models\Product;
use App\Models\SupplierLink;
use App\Models\User;
use App\Services\ProductSearch\ProductSearchService;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Business logic for customer requests (pre-orders and sourcing asks).
 *
 * Every status write goes through changeItemStatus() so the request header's
 * closed_at never drifts from its lines and every move is logged with a user.
 */
class CustomerRequestService
{
    /**
     * How far back "recent" reaches for a request: the Done view, its counts, the
     * public photo route's gate and the thumbnail prune's keep-set all use this,
     * and they must agree — a picture kept for a line the board no longer shows is
     * waste, and one dropped for a line it does show is a placeholder.
     */
    public const RECENT_DAYS = 30;

    public function __construct(
        private ProductSearchService $productSearch,
        private ProductThumbnailService $thumbnails,
    ) {}

    /**
     * Create a request with its lines. Lines that reference a POS product get
     * the current product name snapshotted so the request stays readable if
     * the product is later renamed or removed.
     *
     * @param  array<string, mixed>  $data  customer_name, customer_phone, customer_email, contact_method, wanted_on, notes
     * @param  array<int, array<string, mixed>>  $items  product_code?, product_name?, description, quantity, notes?, hold_for_collection?
     */
    public function create(array $data, array $items, User $user): CustomerRequest
    {
        return DB::transaction(function () use ($data, $items, $user) {
            $request = CustomerRequest::create(array_merge($this->headerFields($data), [
                // Set once, when the request is taken; an edit never changes it.
                'type' => in_array($data['type'] ?? null, CustomerRequest::TYPES, true) ? $data['type'] : CustomerRequest::TYPE_GENERAL,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]));

            $items = $this->snapshotProductNames($items);
            $items = $this->snapshotCaseUnits($items);

            foreach (array_values($items) as $position => $item) {
                $this->createItem($request, $item, $position, $user);
            }

            $request->refreshClosedState($user);

            return $request->load('items');
        });
    }

    /**
     * Update the header and sync the lines.
     *
     * Lines with an id are updated in place (status untouched), lines without an
     * id are added as pending, and existing lines missing from the payload are
     * deleted. Adding a line to a closed request reopens it.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $items
     */
    public function update(CustomerRequest $request, array $data, array $items, User $user): CustomerRequest
    {
        return DB::transaction(function () use ($request, $data, $items, $user) {
            $request->fill($this->headerFields($data));
            $request->updated_by = $user->id;
            $request->save();

            $items = $this->snapshotProductNames($items);
            $items = $this->snapshotCaseUnits($items, $request->items()->get()->keyBy('id'));
            $keptIds = [];

            foreach (array_values($items) as $position => $item) {
                $id = isset($item['id']) && $item['id'] !== '' ? (int) $item['id'] : null;

                if ($id !== null) {
                    /** @var CustomerRequestItem|null $existing */
                    $existing = $request->items()->whereKey($id)->first();
                    if ($existing === null) {
                        throw new DomainException('One of the lines does not belong to this request.');
                    }

                    $existing->fill($this->lineFields($item, $position))->save();
                    $keptIds[] = $existing->id;
                } else {
                    $keptIds[] = $this->createItem($request, $item, $position, $user)->id;
                }
            }

            $request->items()->whereNotIn('id', $keptIds)->delete();

            $request->unsetRelation('items');
            $request->refreshClosedState($user);

            return $request->load('items');
        });
    }

    /**
     * Move a line to a new status, recording who did it and when.
     *
     * @throws DomainException when the move is not allowed from the current status
     */
    public function changeItemStatus(CustomerRequestItem $item, string $to, User $user, ?string $note = null): CustomerRequestItem
    {
        if (! in_array($to, CustomerRequestItem::STATUSES, true)) {
            throw new DomainException("Unknown status '{$to}'.");
        }

        if ($to === $item->status) {
            return $item;
        }

        if (! $item->canTransitionTo($to)) {
            throw new DomainException(sprintf(
                'Cannot move "%s" from %s to %s.',
                $item->label(),
                $item->statusLabel(),
                CustomerRequestItem::labelFor($to)
            ));
        }

        return DB::transaction(function () use ($item, $to, $user, $note) {
            $from = $item->status;

            $item->forceFill([
                'status' => $to,
                'status_changed_at' => now(),
                'status_changed_by' => $user->id,
            ])->save();

            $item->statusLogs()->create([
                'from_status' => $from,
                'to_status' => $to,
                'user_id' => $user->id,
                'note' => $note,
            ]);

            $request = $item->request;
            $request->forceFill(['updated_by' => $user->id])->save();
            $request->refreshClosedState($user);

            return $item->fresh(['request']);
        });
    }

    /**
     * Cancel every line that is still open, which closes the request.
     */
    public function cancel(CustomerRequest $request, User $user, ?string $note = null): CustomerRequest
    {
        return DB::transaction(function () use ($request, $user, $note) {
            foreach ($request->items()->open()->get() as $item) {
                if ($item->canTransitionTo(CustomerRequestItem::STATUS_CANCELLED)) {
                    $this->changeItemStatus($item, CustomerRequestItem::STATUS_CANCELLED, $user, $note);
                }
            }

            $request->unsetRelation('items');
            $request->refreshClosedState($user);

            return $request->fresh(['items']);
        });
    }

    /**
     * Data for the board: open requests split into "due today / overdue" and
     * "everything else", plus recently closed ones when asked for.
     *
     * @return array{due: Collection<int, CustomerRequest>, open: Collection<int, CustomerRequest>, closed: Collection<int, CustomerRequest>}
     */
    public function board(bool $includeClosed = false): array
    {
        $open = CustomerRequest::open()
            ->general()
            ->with(['items.statusChanger', 'creator'])
            ->orderByRaw('wanted_on IS NULL')
            ->orderBy('wanted_on')
            ->orderBy('created_at')
            ->get();

        [$due, $rest] = $open->partition(fn (CustomerRequest $r) => $r->isDue());

        $closed = collect();
        if ($includeClosed) {
            $closed = CustomerRequest::closed()
                ->general()
                ->where('closed_at', '>=', now()->subDays(self::RECENT_DAYS))
                ->with(['items.statusChanger', 'creator', 'closer'])
                ->orderByDesc('closed_at')
                ->get();
        }

        return [
            'due' => $due->values(),
            'open' => $rest->values(),
            'closed' => $closed,
        ];
    }

    /**
     * How staff can order the board: by due date (the default, with what has
     * arrived first), or by when the request was taken, oldest or newest first.
     */
    public const SORTS = ['due', 'taken', 'newest'];

    /** The staff board's tabs, in the order they are shown. */
    public const STAFF_VIEWS = ['all', 'open', 'ordered', 'aside', 'done'];

    /**
     * The staff board's rows, one per line, for one of its views.
     *
     * - `all`      everything still outstanding: open, ordered and put aside
     * - `open`     lines nothing has been done about yet (pending)
     * - `ordered`  lines ordered from the supplier, waiting to come in
     * - `aside`    lines put aside, waiting to be collected
     * - `board`    the same lines as `all`: what the public guest board shows
     * - `done`     lines finished in the last 30 days, newest first
     *
     * `due` holds rows whose request is due today or overdue, `open` the rest;
     * the `done` view puts everything in `done`. `counts` drives the segmented
     * filter and is computed whichever view is asked for.
     *
     * With a `taken` or `newest` sort the due / coming-up split would break the
     * order up, so every row comes back in `open` (or `done`) as one list.
     *
     * @return array{due: list<array{item: CustomerRequestItem, request: CustomerRequest}>, open: list<...>, done: list<...>, counts: array{all: int, open: int, ordered: int, aside: int}}
     */
    public function boardRows(string $view = 'open', string $sort = 'due'): array
    {
        return $this->viewRows($view, $sort) + ['counts' => $this->boardCounts()];
    }

    /**
     * Every row of the staff views other than `$view`, keyed by view, for the
     * board's search: it filters the tab on screen as you type and fetches these
     * once so a line that has moved to another tab is still found.
     *
     * @return array<string, list<array{item: CustomerRequestItem, request: CustomerRequest, image_url: string|null}>>
     */
    public function otherViewRows(string $view, string $sort = 'due'): array
    {
        $others = [];

        // `all` already holds the three working tabs, so only Done is missing
        // from it; and it is never an "other" tab, or rows would show twice.
        $missing = $view === 'all' ? ['done'] : array_diff(self::STAFF_VIEWS, ['all', $view]);

        foreach ($missing as $other) {
            $rows = $this->viewRows($other, $sort);
            $others[$other] = [...$rows['due'], ...$rows['open'], ...$rows['done']];
        }

        return $others;
    }

    /**
     * @return array{due: list<array<string, mixed>>, open: list<array<string, mixed>>, done: list<array<string, mixed>>}
     */
    private function viewRows(string $view, string $sort = 'due'): array
    {
        $byTaken = in_array($sort, ['taken', 'newest'], true);

        $statuses = match ($view) {
            'ordered' => [CustomerRequestItem::STATUS_ORDERED],
            'aside' => [CustomerRequestItem::STATUS_PUT_ASIDE],
            'all', 'board' => CustomerRequestItem::OPEN_STATUSES,
            default => [CustomerRequestItem::STATUS_PENDING],
        };

        $due = [];
        $open = [];
        $done = [];

        if ($view === 'done') {
            $done = $this->rowsFrom(
                CustomerRequestItem::query()
                    ->whereIn('status', CustomerRequestItem::DONE_STATUSES)
                    ->onGeneralRequests()
                    ->where('status_changed_at', '>=', now()->subDays(self::RECENT_DAYS))
                    ->with(['request.creator', 'statusChanger'])
                    ->orderByDesc('status_changed_at')
                    ->get()
                    // Most recently finished first, unless asked for by date taken.
                    ->when($byTaken, fn ($items) => self::sortByTaken($items, $sort))
            );
        } else {
            $rows = $this->rowsFrom(
                CustomerRequestItem::query()
                    ->whereIn('status', $statuses)
                    ->whereHas('request', fn ($q) => $q->open()->general())
                    ->with(['request.creator', 'statusChanger'])
                    ->get()
                    // One composite key per line. (An array of closures given to
                    // sortBy() is treated as comparators of two items, so the
                    // per-item keys that stood here never sorted anything.)
                    ->sortBy(fn (CustomerRequestItem $item) => self::boardSortKey($item))
                    ->values()
                    ->when($byTaken, fn ($items) => self::sortByTaken($items, $sort))
            );

            foreach ($rows as $row) {
                if (! $byTaken && $row['request']->isDue()) {
                    $due[] = $row;
                } else {
                    $open[] = $row;
                }
            }
        }

        return ['due' => $due, 'open' => $open, 'done' => $done];
    }

    /**
     * By when the request was taken: oldest first (who has waited longest) or
     * newest first. Lines of one request stay together, in their own order.
     */
    private static function sortByTaken(Collection $items, string $sort): Collection
    {
        $key = fn (CustomerRequestItem $item) => sprintf(
            '%s|%010d',
            $item->request?->created_at?->toDateTimeString() ?? '',
            $item->customer_request_id
        );

        $sorted = $sort === 'newest'
            ? $items->sortBy([[fn ($a, $b) => strcmp($key($b), $key($a))], [fn ($a, $b) => $a->position <=> $b->position]])
            : $items->sortBy([[fn ($a, $b) => strcmp($key($a), $key($b))], [fn ($a, $b) => $a->position <=> $b->position]]);

        return $sorted->values();
    }

    /**
     * Board order within a group: what has arrived first (it can be dealt with
     * now), then by due date with undated requests last, then oldest request
     * first, then line position.
     */
    private static function boardSortKey(CustomerRequestItem $item): string
    {
        $request = $item->request;

        return sprintf(
            '%d|%d|%s|%s|%06d',
            $item->hasArrived() ? 0 : 1,
            $request->wanted_on === null ? 1 : 0,
            $request->wanted_on?->toDateString() ?? '',
            $request->created_at?->toDateTimeString() ?? '',
            $item->position
        );
    }

    /**
     * Rows for the board, each with the product's picture URL.
     *
     * The picture is resolved by the same service the product search uses, so the
     * board shows what the staff member saw when they picked the product. One
     * batched lookup for the whole board; a sourcing line has no code and gets null.
     *
     * @return list<array{item: CustomerRequestItem, request: CustomerRequest, image_url: string|null}>
     */
    private function rowsFrom($items): array
    {
        $rows = $items
            ->map(fn (CustomerRequestItem $item) => ['item' => $item, 'request' => $item->request])
            ->filter(fn (array $row) => $row['request'] !== null)
            ->values();

        $urls = $this->imageUrlsForRequestLines($rows->pluck('item.product_code')->all());

        return $rows
            ->map(fn (array $row) => $row + [
                'image_url' => $row['item']->product_code ? ($urls[$row['item']->product_code] ?? null) : null,
            ])
            ->all();
    }

    /**
     * Picture URLs for request lines, with till photos pointing at the board's own
     * public thumbnail route rather than `products.image`.
     *
     * The board is public; `products.image` needs a login. Supplier pictures are
     * untouched — they already load for anyone.
     *
     * @param  array<int, string|null>  $codes
     * @return array<string, string|null>
     */
    public function imageUrlsForRequestLines(array $codes): array
    {
        $versions = $this->thumbnails->versions($codes);

        return $this->productSearch->imageUrlsByCode(
            $codes,
            fn (Product $product) => route('customer-requests.photo', array_filter([
                'code' => $product->CODE,
                'v' => $versions[$product->CODE] ?? null,
            ]))
        );
    }

    /**
     * Labels for the segmented filter. Done carries no count by design.
     *
     * @return array{all: int, open: int, ordered: int, aside: int}
     */
    private function boardCounts(): array
    {
        $onOpenRequests = fn () => CustomerRequestItem::query()
            ->whereHas('request', fn ($q) => $q->open()->general());

        return [
            'all' => $onOpenRequests()
                ->whereIn('status', CustomerRequestItem::OPEN_STATUSES)
                ->count(),
            'open' => $onOpenRequests()
                ->where('status', CustomerRequestItem::STATUS_PENDING)
                ->count(),
            'ordered' => $onOpenRequests()
                ->where('status', CustomerRequestItem::STATUS_ORDERED)
                ->count(),
            'aside' => $onOpenRequests()
                ->where('status', CustomerRequestItem::STATUS_PUT_ASIDE)
                ->count(),
        ];
    }

    /**
     * Counts for the dashboard banner.
     *
     * @return array{due: int, put_aside: int, arrived: int}
     */
    public function dashboardCounts(): array
    {
        return [
            // Christmas orders have their own screens and are not counted here.
            'due' => CustomerRequest::dueTodayOrOverdue()->general()->count(),
            'put_aside' => CustomerRequestItem::where('status', CustomerRequestItem::STATUS_PUT_ASIDE)->onGeneralRequests()->count(),
            // Scanned in Receiving but not yet put aside or marked done.
            'arrived' => CustomerRequestItem::awaitingArrival()->whereNotNull('arrived_at')->count(),
        ];
    }

    /**
     * Receiving scanned this barcode: stamp every open line waiting for it.
     *
     * Called by the scan endpoints with the session's running total for the
     * barcode, so the board can say "Arrived Tue 5 Nov · 6 scanned" without ever
     * reading the (session-indexed) POS scan table. A total of zero is a
     * correction back to nothing: the stamp this session made is removed.
     *
     * @return int lines stamped (or cleared)
     */
    public function recordArrival(string $barcode, float $scannedTotal, ?string $sessionId): int
    {
        $barcode = trim($barcode);
        if ($barcode === '') {
            return 0;
        }

        if ($scannedTotal <= 0) {
            return CustomerRequestItem::awaitingArrival()
                ->forBarcodes([$barcode])
                ->whereNotNull('arrived_at')
                ->when($sessionId !== null, fn ($q) => $q->where('arrived_session_id', $sessionId))
                ->update(['arrived_at' => null, 'arrived_quantity' => null, 'arrived_session_id' => null]);
        }

        return CustomerRequestItem::awaitingArrival()
            ->forBarcodes([$barcode])
            ->update([
                'arrived_at' => now(),
                'arrived_quantity' => round($scannedTotal, 3),
                'arrived_session_id' => $sessionId,
            ]);
    }

    /**
     * Stamp open lines from scans that happened before arrivals were recorded.
     *
     * One pass over the POS scan rows for the open lines' barcodes since the
     * earliest line was taken; a line takes the latest scan of its product made
     * after it reached its current status. Lines already stamped are left alone,
     * so the command behind this is safe to re-run.
     */
    public function backfillArrivals(): int
    {
        $lines = CustomerRequestItem::awaitingArrival()
            ->whereNull('arrived_at')
            ->whereNotNull('product_code')
            ->whereHas('request', fn ($q) => $q->open())
            ->get();

        if ($lines->isEmpty()) {
            return 0;
        }

        $since = $lines->min(fn (CustomerRequestItem $l) => $l->status_changed_at ?? $l->created_at);

        $scans = DB::connection('pos')->table('deliveriesScanItems')
            ->select('barcode', 'delID', 'quantity', 'dateScan')
            ->whereIn('barcode', $lines->pluck('product_code')->unique()->values()->all())
            ->where('dateScan', '>=', $since)
            ->orderBy('dateScan')
            ->get()
            ->groupBy('barcode');

        $stamped = 0;

        foreach ($lines as $line) {
            $lineSince = $line->status_changed_at ?? $line->created_at;
            $latest = ($scans->get((string) $line->product_code) ?? collect())
                ->filter(fn ($row) => $row->dateScan >= $lineSince)
                ->last();

            if ($latest === null) {
                continue;
            }

            $line->forceFill([
                'arrived_at' => $latest->dateScan,
                'arrived_quantity' => round((float) $latest->quantity, 3),
                'arrived_session_id' => $latest->delID,
            ])->save();
            $stamped++;
        }

        return $stamped;
    }

    /**
     * Open lines (pending / ordered) for the given barcodes, grouped by barcode.
     * Used by the delivery screens to flag "put this aside for X".
     *
     * @param  array<int, string|null>  $barcodes
     * @return Collection<string, Collection<int, CustomerRequestItem>>
     */
    public function awaitingArrivalByBarcode(array $barcodes): Collection
    {
        $barcodes = array_values(array_unique(array_filter(array_map(
            fn ($b) => $b === null ? null : (string) $b,
            $barcodes
        ), fn ($b) => $b !== null && $b !== '')));

        if ($barcodes === []) {
            return collect();
        }

        return CustomerRequestItem::awaitingArrival()
            ->forBarcodes($barcodes)
            ->with('request')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (CustomerRequestItem $item) => (string) $item->product_code);
    }

    /**
     * Plain array version of awaitingArrivalByBarcode() for JSON responses.
     *
     * @return array<int, array<string, mixed>>
     */
    public function awaitingArrivalPayload(string $barcode): array
    {
        return $this->awaitingArrivalByBarcode([$barcode])
            ->get($barcode, collect())
            ->map(fn (CustomerRequestItem $item) => [
                'id' => $item->id,
                'request_id' => $item->customer_request_id,
                'customer_name' => $item->request?->customer_name,
                'customer_phone' => $item->request?->customer_phone,
                'quantity' => (float) $item->quantity,
                'unit' => $item->unit,
                'case_units' => $item->case_units,
                'quantity_label' => $item->quantityLabel(),
                'hold_for_collection' => $item->isHeldForCollection(),
                'arrived_at' => $item->arrived_at?->toDateTimeString(),
                'arrived_quantity' => $item->arrived_quantity !== null ? (float) $item->arrived_quantity : null,
                'wanted_on' => $item->request?->wanted_on?->toDateString(),
                'taken_on' => $item->request?->created_at?->toDateString(),
                'status' => $item->status,
                'status_label' => $item->statusLabel(),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function headerFields(array $data): array
    {
        $fields = [
            'customer_name' => trim((string) ($data['customer_name'] ?? '')),
            'customer_phone' => self::nullIfBlank($data['customer_phone'] ?? null),
            'customer_email' => self::nullIfBlank($data['customer_email'] ?? null),
            'contact_method' => self::nullIfBlank($data['contact_method'] ?? null),
            'wanted_on' => self::nullIfBlank($data['wanted_on'] ?? null),
            'notes' => self::nullIfBlank($data['notes'] ?? null),
        ];

        // Christmas order fields: only touched when the form posts them, so the
        // everyday request form never blanks them.
        foreach (['collection_slot', 'payment_status', 'hamper_count', 'hamper_budget'] as $key) {
            if (array_key_exists($key, $data)) {
                $fields[$key] = self::nullIfBlank($data[$key]);
            }
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function lineFields(array $item, int $position): array
    {
        $code = self::nullIfBlank($item['product_code'] ?? null);
        $name = self::nullIfBlank($item['product_name'] ?? null);
        $description = trim((string) ($item['description'] ?? ''));

        // Fall back to the snapshotted name, then the barcode, so a stocked line
        // posted with only its code still has something to show.
        if ($description === '') {
            $description = $name ?? $code ?? '';
        }

        $fields = [
            'product_code' => $code,
            'product_name' => $code !== null ? $name : null,
            'description' => $description,
            'quantity' => (float) ($item['quantity'] ?? 1),
            // A sourcing line has no supplier case, so it is always by the unit.
            'unit' => self::lineUnit($item),
            // Only ever set by snapshotCaseUnits(), never from the client.
            'case_units' => self::isCaseLine($item) ? ($item['case_units'] ?? null) : null,
            'notes' => self::nullIfBlank($item['notes'] ?? null),
            'position' => $position,
        ];

        // Veg, fruit or cheese on a Christmas order; everyday lines never post it.
        if (array_key_exists('section', $item)) {
            $fields['section'] = self::nullIfBlank($item['section']);
        }

        // The till price taken with a hamper order's line; set by the service.
        if (array_key_exists('unit_price', $item)) {
            $fields['unit_price'] = $item['unit_price'];
        }

        // Put aside for the customer, or just got in and marked done. Left out
        // of the payload, a new line takes the default (held) and an edited line
        // keeps what it was taken with.
        if (self::nullIfBlank($item['hold_for_collection'] ?? null) !== null) {
            $fields['hold_for_collection'] = filter_var($item['hold_for_collection'], FILTER_VALIDATE_BOOL);
        }

        return $fields;
    }

    private function createItem(CustomerRequest $request, array $item, int $position, User $user): CustomerRequestItem
    {
        $line = $request->items()->create(array_merge($this->lineFields($item, $position), [
            'status' => CustomerRequestItem::STATUS_PENDING,
            'status_changed_at' => now(),
            'status_changed_by' => $user->id,
        ]));

        $line->statusLogs()->create([
            'from_status' => null,
            'to_status' => CustomerRequestItem::STATUS_PENDING,
            'user_id' => $user->id,
        ]);

        return $line;
    }

    /**
     * Fill product_name from the POS for any line that has a product_code but no
     * name (one query for all lines).
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function snapshotProductNames(array $items): array
    {
        $codes = collect($items)
            ->filter(fn ($i) => self::nullIfBlank($i['product_code'] ?? null) !== null && self::nullIfBlank($i['product_name'] ?? null) === null)
            ->map(fn ($i) => (string) $i['product_code'])
            ->unique()
            ->values();

        if ($codes->isEmpty()) {
            return $items;
        }

        $names = Product::whereIn('CODE', $codes->all())->pluck('NAME', 'CODE');

        foreach ($items as $k => $item) {
            $code = self::nullIfBlank($item['product_code'] ?? null);
            if ($code !== null && self::nullIfBlank($item['product_name'] ?? null) === null && $names->has($code)) {
                $items[$k]['product_name'] = $names->get($code);
                if (self::nullIfBlank($item['description'] ?? null) === null) {
                    $items[$k]['description'] = $names->get($code);
                }
            }
        }

        return $items;
    }

    /**
     * Set each line's case_units: the supplier case size for a line taken by the
     * case, null otherwise. Whatever the client sent is overwritten.
     *
     * On update, a line already stored by the case with a known size for the same
     * product keeps that size: the request shows the case size that was agreed,
     * even if the supplier's case size changes later.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  Collection<int, CustomerRequestItem>|null  $existing  the request's current lines, keyed by id
     * @return array<int, array<string, mixed>>
     */
    private function snapshotCaseUnits(array $items, ?Collection $existing = null): array
    {
        $lookup = [];

        foreach ($items as $k => $item) {
            $items[$k]['case_units'] = null;

            if (! self::isCaseLine($item)) {
                continue;
            }

            $code = self::nullIfBlank($item['product_code']);
            $id = isset($item['id']) && $item['id'] !== '' ? (int) $item['id'] : null;
            $stored = $id !== null ? $existing?->get($id) : null;

            if ($stored !== null && $stored->isByTheCase() && $stored->case_units !== null && $stored->product_code === $code) {
                $items[$k]['case_units'] = $stored->case_units;

                continue;
            }

            $lookup[$k] = $code;
        }

        if ($lookup !== []) {
            $sizes = $this->caseUnitsByCode(array_values($lookup));
            foreach ($lookup as $k => $code) {
                $items[$k]['case_units'] = $sizes[$code] ?? null;
            }
        }

        return $items;
    }

    /**
     * Supplier case sizes by barcode, from the POS supplier link. A size of 1 or
     * less (or none) is null: the product is sold singly and the sheet does not
     * offer Case. The product search API applies the same rule.
     *
     * @param  array<int, string|null>  $codes
     * @return array<string, int|null>
     */
    public function caseUnitsByCode(array $codes): array
    {
        $codes = array_values(array_unique(array_filter(
            array_map(fn ($c) => self::nullIfBlank($c), $codes),
            fn ($c) => $c !== null
        )));

        if ($codes === []) {
            return [];
        }

        $sizes = SupplierLink::whereIn('Barcode', $codes)->pluck('CaseUnits', 'Barcode');

        $result = [];
        foreach ($codes as $code) {
            $size = (int) $sizes->get($code);
            $result[$code] = $size > 1 ? $size : null;
        }

        return $result;
    }

    /**
     * Whether a posted line is taken by the case: asked for, and linked to a product.
     *
     * @param  array<string, mixed>  $item
     */
    private static function isCaseLine(array $item): bool
    {
        return ($item['unit'] ?? CustomerRequestItem::UNIT_UNIT) === CustomerRequestItem::UNIT_CASE
            && self::nullIfBlank($item['product_code'] ?? null) !== null;
    }

    /**
     * The unit a posted line is stored with: a Christmas order unit (kg, bag,
     * bunch, euro worth) as posted, Case for a linked product taken by the case,
     * and the single unit otherwise. The form requests decide which units a
     * screen may post.
     *
     * @param  array<string, mixed>  $item
     */
    private static function lineUnit(array $item): string
    {
        $unit = $item['unit'] ?? CustomerRequestItem::UNIT_UNIT;

        if (in_array($unit, CustomerRequestItem::CHRISTMAS_UNITS, true) && $unit !== CustomerRequestItem::UNIT_UNIT) {
            return $unit;
        }

        return self::isCaseLine($item) ? CustomerRequestItem::UNIT_CASE : CustomerRequestItem::UNIT_UNIT;
    }

    private static function nullIfBlank(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
