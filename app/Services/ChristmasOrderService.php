<?php

namespace App\Services;

use App\Models\ChristmasOrderFavourite;
use App\Models\CustomerRequest;
use App\Models\CustomerRequestItem;
use App\Models\Product;
use App\Models\User;
use App\Models\VegDetails;
use App\Services\Shop\ProductImageUrls;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Christmas orders: fruit, veg and cheese a customer orders ahead and collects
 * on a set day.
 *
 * An order is a CustomerRequest of type `christmas`, so the header, the lines,
 * the status log and every status write are the everyday request's
 * (CustomerRequestService). What lives here is what only Christmas needs: the
 * pick list for the form, the orders by collection day, the totals per product
 * across orders, and matching a line typed by hand to its till product.
 *
 * Line statuses are used as: pending (to pack) → put_aside (packed) →
 * collected.
 */
class ChristmasOrderService
{
    /** POS category → the section of the form its till products are listed under. */
    public const CATEGORY_SECTIONS = [
        'SUB2' => CustomerRequestItem::SECTION_VEG,
        'SUB3' => CustomerRequestItem::SECTION_VEG,
        'SUB1' => CustomerRequestItem::SECTION_FRUIT,
        '032' => CustomerRequestItem::SECTION_CHEESE,
    ];

    /** The tabs of the order form. `other` exists only for lines found by the shop-wide search. */
    public const FORM_SECTIONS = [
        CustomerRequestItem::SECTION_VEG,
        CustomerRequestItem::SECTION_FRUIT,
        CustomerRequestItem::SECTION_CHEESE,
    ];

    /** Where hamper photos are kept on the local disk, and the longest side they are shrunk to. */
    public const PHOTO_FOLDER = 'christmas-hampers';

    private const PHOTO_MAX_SIDE = 1600;

    /** The stages an order is moved between as a whole. */
    public const STAGES = [
        'new' => CustomerRequestItem::STATUS_PENDING,
        'packed' => CustomerRequestItem::STATUS_PUT_ASIDE,
        'collected' => CustomerRequestItem::STATUS_COLLECTED,
    ];

    public function __construct(
        private CustomerRequestService $requests,
        private TillProductBrowser $till,
        private ProductImageUrls $images,
    ) {}

    /**
     * Picture URLs by product code: the till photo as a Shop thumbnail, else the
     * supplier's picture, else nothing.
     *
     * @param  array<int, string|null>  $codes
     * @return array<string, string|null>
     */
    public function imageUrls(array $codes): array
    {
        return $this->images->byCode($codes);
    }

    /**
     * The form's pick list: per section, the favourites and then every other
     * product of that section on the till screen, each with the unit it is most
     * likely ordered in.
     *
     * A favourite linked to a till product replaces that product's own row, so
     * nothing is listed twice.
     *
     * `$sections` narrows the list (the hamper form lists cheese only) and
     * `$withPrices` adds each till product's price, VAT included, per kg or each.
     *
     * @param  list<string>  $sections
     * @return list<array{section: string, code: string|null, name: string, unit: string, favourite: bool, image_url: string|null, price?: float|null}>
     */
    public function catalogue(array $sections = self::FORM_SECTIONS, bool $withPrices = false): array
    {
        $categories = array_keys(array_intersect(self::CATEGORY_SECTIONS, $sections));
        $products = $this->till->productsInCategories($categories, $withPrices);
        $prices = $withPrices
            ? $products->mapWithKeys(fn (Product $product) => [(string) $product->CODE => round($product->getGrossPrice(), 2)])
            : collect();
        $units = $this->defaultUnits($products);

        // A favourite nobody has linked yet still counts as its till product when
        // the names are the same ("Broccoli"), so it is not listed twice and its
        // lines are linked from the start.
        $byName = $products->keyBy(fn (Product $product) => self::CATEGORY_SECTIONS[$product->CATEGORY].'|'.self::normalise($product->NAME));

        $favourites = ChristmasOrderFavourite::query()->orderBy('position')->orderBy('id')->get()
            ->map(fn (ChristmasOrderFavourite $favourite) => [
                'section' => $favourite->section,
                'code' => $favourite->product_code
                    ?: $byName->get($favourite->section.'|'.self::normalise($favourite->name))?->CODE,
                'name' => $favourite->name,
                'unit' => $favourite->default_unit,
                'favourite' => true,
            ]);

        $favouriteCodes = $favourites->pluck('code')->filter()->map(fn ($code) => (string) $code)->flip();

        $rows = [];

        foreach ($sections as $section) {
            foreach ($favourites->where('section', $section) as $favourite) {
                $rows[] = ['code' => $favourite['code'] !== null ? (string) $favourite['code'] : null] + $favourite;
            }

            foreach ($products as $product) {
                if ((self::CATEGORY_SECTIONS[$product->CATEGORY] ?? null) !== $section || $favouriteCodes->has((string) $product->CODE)) {
                    continue;
                }

                $rows[] = [
                    'section' => $section,
                    'code' => (string) $product->CODE,
                    'name' => (string) $product->NAME,
                    'unit' => $units[$product->CODE] ?? CustomerRequestItem::UNIT_UNIT,
                    'favourite' => false,
                ];
            }
        }

        // One batched lookup for the whole list.
        $urls = $this->imageUrls(array_column($rows, 'code'));

        return array_map(
            fn (array $row) => $row
                + ['image_url' => $row['code'] !== null ? ($urls[$row['code']] ?? null) : null]
                + ($withPrices ? ['price' => $row['code'] !== null ? $prices->get($row['code']) : null] : []),
            $rows
        );
    }

    /**
     * The unit each till product is most likely ordered in: the fruit and veg
     * label unit (kg unless it says each), and kg for cheese.
     *
     * @param  Collection<int, Product>  $products
     * @return array<string, string>
     */
    private function defaultUnits(Collection $products): array
    {
        $labelUnits = VegDetails::query()
            ->with('vegUnit')
            ->whereIn('product', $products->pluck('CODE')->all())
            ->get()
            ->mapWithKeys(fn (VegDetails $details) => [(string) $details->product => strtolower((string) $details->unit_name)]);

        $units = [];

        foreach ($products as $product) {
            $code = (string) $product->CODE;
            $section = self::CATEGORY_SECTIONS[$product->CATEGORY] ?? null;

            // Every cheese on the till is sold by the kilo. The till's ISSCALE
            // flag says otherwise (it is off for all of them), so it is not used.
            if ($section === CustomerRequestItem::SECTION_CHEESE) {
                $units[$code] = CustomerRequestItem::UNIT_KG;

                continue;
            }

            $units[$code] = ($labelUnits[$code] ?? 'kg') === 'kg' ? CustomerRequestItem::UNIT_KG : CustomerRequestItem::UNIT_UNIT;
        }

        return $units;
    }

    /**
     * Lines to seed the form with: a bounced submission's old input wins, then
     * the order's own lines.
     *
     * @return list<array<string, mixed>>
     */
    public function formLines(?CustomerRequest $order): array
    {
        $old = old('items');

        if (is_array($old)) {
            $urls = $this->imageUrls(array_column($old, 'product_code'));

            return array_values(array_map(fn ($line) => [
                'image_url' => $urls[$line['product_code'] ?? ''] ?? null,
                // Only a typed line's price was posted; a product's is read again on save.
                'unit_price' => blank($line['product_code'] ?? null) && is_numeric($line['unit_price'] ?? null) ? (float) $line['unit_price'] : null,
                'id' => $line['id'] ?? null,
                'product_code' => $line['product_code'] ?? null,
                'product_name' => $line['product_name'] ?? null,
                'description' => $line['description'] ?? '',
                'quantity' => $line['quantity'] ?? '',
                'unit' => $line['unit'] ?? CustomerRequestItem::UNIT_UNIT,
                'section' => $line['section'] ?? null,
                'notes' => $line['notes'] ?? '',
            ], $old));
        }

        if ($order === null) {
            return [];
        }

        $urls = $this->imageUrls($order->items->pluck('product_code')->all());

        return $order->items
            // The line for the hampers themselves is the service's, not the form's.
            ->reject(fn (CustomerRequestItem $line) => $line->section === CustomerRequestItem::SECTION_HAMPER)
            ->map(fn (CustomerRequestItem $line) => [
                'image_url' => $urls[$line->product_code ?? ''] ?? null,
                'unit_price' => $line->unit_price !== null ? (float) $line->unit_price : null,
                'id' => $line->id,
                'product_code' => $line->product_code,
                'product_name' => $line->product_name,
                'description' => $line->description,
                'quantity' => CustomerRequestItem::formatQuantity($line->quantity),
                'unit' => $line->unit,
                'section' => $line->section,
                'notes' => $line->notes ?? '',
            ])->values()->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $items
     */
    public function create(array $data, array $items, User $user): CustomerRequest
    {
        return $this->requests->create(
            ['type' => CustomerRequest::TYPE_CHRISTMAS] + $data,
            $this->hamperLines($data, $items, null),
            $user
        );
    }

    /**
     * Another hamper for the same customer, starting as a copy of this one: same
     * customer, collection and budget, same contents (priced again from the
     * till), one hamper, not paid, no photo. The two are tied together as a set,
     * and each is then packed, photographed, collected and paid for on its own.
     *
     * @throws DomainException when the order is not a customer's hamper order
     */
    public function copyHamper(CustomerRequest $order, User $user): CustomerRequest
    {
        if (! $order->isHamperOrder()) {
            throw new DomainException('Only a hamper order can be copied.');
        }

        return DB::transaction(function () use ($order, $user) {
            $copy = $this->create([
                'customer_name' => $order->customer_name,
                'customer_phone' => $order->customer_phone,
                'customer_email' => $order->customer_email,
                'contact_method' => $order->contact_method,
                'wanted_on' => $order->wanted_on?->toDateString(),
                'collection_slot' => $order->collection_slot,
                'notes' => $order->notes,
                'payment_status' => CustomerRequest::PAYMENT_UNPAID,
                'hamper_count' => 1,
                'hamper_budget' => $order->hamper_budget,
            ], $this->copiedLines($order), $user);

            $this->tieTogether($order, $copy);

            return $copy;
        });
    }

    /**
     * Take one hamper out of an order for several of the same, as a hamper
     * order of its own: for the one that is collected or paid for apart from
     * the rest. The original keeps the others. The new one starts as packed as
     * the original was; payment is not carried over.
     *
     * @throws DomainException when there is only one hamper on the order
     */
    public function splitOffOne(CustomerRequest $order, User $user): CustomerRequest
    {
        if (! $order->isHamperOrder() || $order->hamper_count < 2) {
            throw new DomainException('There is only one hamper on this order.');
        }

        return DB::transaction(function () use ($order, $user) {
            $packed = $order->load('items')->packingState() === 'packed';

            $copy = $this->copyHamper($order, $user);

            $order->forceFill(['hamper_count' => $order->hamper_count - 1, 'updated_by' => $user->id])->save();
            $order->items()->where('section', CustomerRequestItem::SECTION_HAMPER)->update(['quantity' => $order->hamper_count]);

            return $packed ? $this->setStage($copy, 'packed', $user) : $copy;
        });
    }

    /**
     * The same customer's other hampers, in the order they were made.
     *
     * @return Collection<int, CustomerRequest>
     */
    public function hamperSet(CustomerRequest $order): Collection
    {
        if ($order->hamper_group_id === null) {
            return collect();
        }

        return CustomerRequest::hamperSetOf($order)->with('items')->orderBy('id')->get();
    }

    /**
     * How many hampers each set has, by set id, for the orders given: the
     * "one of 3" on the list.
     *
     * @param  Collection<int, CustomerRequest>  $orders
     * @return array<int, int>
     */
    public function hamperSetSizes(Collection $orders): array
    {
        $groups = $orders->pluck('hamper_group_id')->filter()->unique()->values();

        if ($groups->isEmpty()) {
            return [];
        }

        return CustomerRequest::christmas()
            ->whereIn('hamper_group_id', $groups->all())
            ->get(['id', 'hamper_group_id', 'hamper_count'])
            ->groupBy('hamper_group_id')
            ->map(fn (Collection $set) => (int) $set->sum('hamper_count'))
            ->all();
    }

    /** Put two hamper orders in one set, starting the set at the first if it has none. */
    private function tieTogether(CustomerRequest $order, CustomerRequest $copy): void
    {
        if ($order->hamper_group_id === null) {
            $order->forceFill(['hamper_group_id' => $order->id])->save();
        }

        $copy->forceFill(['hamper_group_id' => $order->hamper_group_id])->save();
    }

    /**
     * What goes into each hamper of an order, as form lines for a new order:
     * no ids, no statuses, and nothing that was cancelled or not available.
     *
     * @return list<array<string, mixed>>
     */
    private function copiedLines(CustomerRequest $order): array
    {
        return $order->items()->get()
            ->reject(fn (CustomerRequestItem $line) => $line->section === CustomerRequestItem::SECTION_HAMPER
                || in_array($line->status, [CustomerRequestItem::STATUS_CANCELLED, CustomerRequestItem::STATUS_NOT_AVAILABLE], true))
            ->map(fn (CustomerRequestItem $line) => [
                'product_code' => $line->product_code,
                'product_name' => $line->product_name,
                'description' => $line->description,
                'quantity' => (float) $line->quantity,
                'unit' => $line->unit,
                // Kept for a typed line; a product is priced from the till again.
                'unit_price' => $line->unit_price !== null ? (float) $line->unit_price : null,
                'section' => $line->section,
                'notes' => $line->notes,
            ])->values()->all();
    }

    /**
     * A sample hamper: one hamper made up from the shop to sell as it stands.
     * Its name is kept where an order keeps the customer's.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $items
     */
    public function createSample(array $data, array $items, User $user): CustomerRequest
    {
        $data = ['type' => CustomerRequest::TYPE_HAMPER_SAMPLE, 'hamper_count' => 1] + $data;

        return $this->requests->create($data, $this->hamperLines($data, $items, null), $user);
    }

    /**
     * Sample hampers still on the go, newest first, with what has been sent to the till.
     *
     * @return Collection<int, CustomerRequest>
     */
    public function sampleHampers(): Collection
    {
        return CustomerRequest::hamperSamples()->open()->with(['items', 'tillPins'])->orderByDesc('id')->get();
    }

    /**
     * A hamper order's lines as they are stored: what goes into each hamper,
     * priced from the till, followed by the line for the hampers themselves.
     * Any other order's lines come back untouched.
     *
     * The hamper line is the service's, never the form's: its quantity is the
     * number of hampers, and it is what Packed and Collected move when an order
     * has a note and no contents. On an edit it keeps its id, so its status and
     * log survive.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function hamperLines(array $data, array $items, ?CustomerRequest $order): array
    {
        $count = (int) ($data['hamper_count'] ?? 0);

        if ($count < 1) {
            return $items;
        }

        $prices = $this->tillPrices(array_column($items, 'product_code'));

        // A product's price is the till's, whatever was posted. A typed line
        // has no till price, so it keeps the one staff gave it.
        $items = array_map(fn (array $item) => [
            'unit_price' => filled($item['product_code'] ?? null)
                ? ($prices[(string) $item['product_code']] ?? null)
                : (is_numeric($item['unit_price'] ?? null) && (float) $item['unit_price'] > 0 ? round((float) $item['unit_price'], 2) : null),
        ] + $item, array_values($items));

        $budget = $data['hamper_budget'] ?? null;

        $items[] = [
            'id' => $order?->items()->where('section', CustomerRequestItem::SECTION_HAMPER)->value('id'),
            'description' => filled($budget) ? 'Hamper €'.CustomerRequestItem::formatQuantity($budget) : 'Hamper',
            'quantity' => $count,
            'unit' => CustomerRequestItem::UNIT_UNIT,
            'section' => CustomerRequestItem::SECTION_HAMPER,
            'unit_price' => filled($budget) ? round((float) $budget, 2) : null,
        ];

        return $items;
    }

    /**
     * Till prices by product code, VAT included, per kg or each.
     *
     * @param  array<int, string|null>  $codes
     * @return array<string, float>
     */
    private function tillPrices(array $codes): array
    {
        $codes = array_values(array_unique(array_filter(array_map('strval', array_filter($codes, 'filled')))));

        if ($codes === []) {
            return [];
        }

        return Product::query()
            ->select(['ID', 'CODE', 'PRICESELL', 'TAXCAT'])
            ->with('tax')
            ->whereIn('CODE', $codes)
            ->get()
            ->mapWithKeys(fn (Product $product) => [(string) $product->CODE => round($product->getGrossPrice(), 2)])
            ->all();
    }

    /**
     * Keep a photo of the finished hamper with the order, replacing any earlier
     * one. A phone photo runs to several megabytes, so it is shrunk to 1600 px
     * on its longest side and turned the right way up; a file that cannot be
     * read as a picture is refused.
     *
     * @throws DomainException when the upload is not a readable picture
     */
    public function storeHamperPhoto(CustomerRequest $order, UploadedFile $file): void
    {
        $jpeg = self::shrunkJpeg($file);

        if ($jpeg === null) {
            throw new DomainException('That file could not be read as a photo.');
        }

        $path = self::PHOTO_FOLDER.'/'.$order->id.'-'.Str::lower(Str::random(12)).'.jpg';
        $old = $order->hamper_photo_path;

        Storage::disk('local')->put($path, $jpeg);
        $order->forceFill(['hamper_photo_path' => $path])->save();

        if ($old !== null && $old !== $path) {
            Storage::disk('local')->delete($old);
        }
    }

    public function removeHamperPhoto(CustomerRequest $order): void
    {
        if ($order->hamper_photo_path !== null) {
            Storage::disk('local')->delete($order->hamper_photo_path);
            $order->forceFill(['hamper_photo_path' => null])->save();
        }
    }

    /**
     * The upload as a JPEG no larger than PHOTO_MAX_SIDE, upright. Null when GD
     * cannot decode it.
     */
    private static function shrunkJpeg(UploadedFile $file): ?string
    {
        $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));

        if ($image === false) {
            return null;
        }

        // A phone stores the picture sideways and says so in EXIF.
        $orientation = function_exists('exif_read_data')
            ? (@exif_read_data($file->getRealPath())['Orientation'] ?? 1)
            : 1;

        $angle = [3 => 180, 6 => -90, 8 => 90][$orientation] ?? 0;

        if ($angle !== 0) {
            $image = imagerotate($image, $angle, 0) ?: $image;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, self::PHOTO_MAX_SIDE / max($width, $height));

        if ($scale < 1) {
            $image = imagescale($image, (int) round($width * $scale), (int) round($height * $scale)) ?: $image;
        }

        ob_start();
        imagejpeg($image, null, 82);

        return ob_get_clean() ?: null;
    }

    /**
     * Hamper orders that have a photo, newest first: the reference for "same as
     * last year". Not limited to open orders or to this Christmas.
     *
     * @return Collection<int, CustomerRequest>
     */
    public function hamperGallery(): Collection
    {
        return CustomerRequest::christmas()
            ->whereNotNull('hamper_count')
            ->whereNotNull('hamper_photo_path')
            ->with('items')
            ->orderByDesc('wanted_on')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $items
     */
    public function update(CustomerRequest $order, array $data, array $items, User $user): CustomerRequest
    {
        // A hamper order stays one, and a fruit and veg order never becomes one.
        if ($order->isHamperSample()) {
            $data['hamper_count'] = 1;
        } elseif ($order->isHamperOrder()) {
            $data['hamper_count'] = max(1, (int) ($data['hamper_count'] ?? $order->hamper_count));
        } else {
            unset($data['hamper_count'], $data['hamper_budget']);
        }

        return $this->requests->update($order, $data, $this->hamperLines($data, $items, $order), $user);
    }

    /**
     * Orders grouped by collection day, each day's orders in slot order (AM, PM,
     * then typed times). Open orders by default; `$collected` gives the ones
     * finished in the last 30 days instead.
     *
     * @return Collection<string, Collection<int, CustomerRequest>> keyed by date (Y-m-d), '' for no date, last
     */
    public function ordersByDay(bool $collected = false): Collection
    {
        $orders = CustomerRequest::christmas()
            ->when(
                $collected,
                fn ($q) => $q->closed()->where('closed_at', '>=', now()->subDays(CustomerRequestService::RECENT_DAYS)),
                fn ($q) => $q->open()
            )
            ->with('items')
            ->get()
            ->sortBy(fn (CustomerRequest $order) => sprintf(
                '%s|%s|%s|%010d',
                $order->wanted_on?->toDateString() ?? '9999-99-99',
                self::slotSortKey($order->collection_slot),
                mb_strtolower($order->customer_name),
                $order->id
            ))
            ->values();

        return $orders->groupBy(fn (CustomerRequest $order) => $order->wanted_on?->toDateString() ?? '');
    }

    /** How many Christmas orders are still open: the count on the board's link. */
    public function openCount(): int
    {
        return CustomerRequest::christmas()->open()->count();
    }

    /**
     * The collection days that still have open orders, with how many each has.
     *
     * @return list<array{date: string, label: string, orders: int}>
     */
    public function collectionDays(): array
    {
        return CustomerRequest::christmas()
            ->open()
            ->whereNotNull('wanted_on')
            ->get(['id', 'wanted_on'])
            ->groupBy(fn (CustomerRequest $order) => $order->wanted_on->toDateString())
            ->sortKeys()
            ->map(fn (Collection $orders, string $date) => [
                'date' => $date,
                'label' => $orders->first()->wanted_on->format('D j M'),
                'orders' => $orders->count(),
            ])
            ->values()
            ->all();
    }

    /**
     * What is on order, added up per product across every open order.
     *
     * A linked line is grouped by its product; a typed line by its text, under
     * `unmatched`, until someone matches it to a product. Quantities are summed
     * per unit and never converted: "6 bags + 3 kg". `packed` is the part
     * already put aside.
     *
     * @param  string|null  $date  one collection day (Y-m-d), or null for every day
     * @return array{matched: list<array<string, mixed>>, unmatched: list<array<string, mixed>>}
     */
    public function totals(?string $date = null): array
    {
        $lines = CustomerRequestItem::query()
            ->whereIn('status', CustomerRequestItem::OPEN_STATUSES)
            // The hampers themselves are not something to put away.
            ->where(fn ($q) => $q->whereNull('section')->orWhere('section', '!=', CustomerRequestItem::SECTION_HAMPER))
            ->whereHas('request', fn ($q) => $q->christmas()->open()
                ->when($date !== null, fn ($q) => $q->whereDate('wanted_on', $date)))
            ->with('request')
            ->orderBy('id')
            ->get();

        $urls = $this->imageUrls($lines->pluck('product_code')->all());

        $groups = $lines
            ->groupBy(fn (CustomerRequestItem $line) => $line->isLinkedToProduct()
                ? 'p:'.$line->product_code
                : 't:'.self::normalise($line->description))
            ->map(fn (Collection $group) => $this->totalRow($group, $urls))
            ->sortBy(fn (array $row) => sprintf(
                '%d|%s',
                array_search($row['section'], array_keys(CustomerRequestItem::SECTION_LABELS), true),
                mb_strtolower($row['name'])
            ))
            ->values();

        [$matched, $unmatched] = $groups->partition(fn (array $row) => $row['code'] !== null);

        return [
            'matched' => $matched->values()->all(),
            'unmatched' => $unmatched->values()->all(),
        ];
    }

    /**
     * @param  Collection<int, CustomerRequestItem>  $group
     * @param  array<string, string|null>  $urls  picture URLs by product code
     * @return array<string, mixed>
     */
    private function totalRow(Collection $group, array $urls = []): array
    {
        /** @var CustomerRequestItem $first */
        $first = $group->first();

        $sum = fn (Collection $lines) => self::quantitiesLabel(
            // A hamper order's lines are per hamper, so they count once for each.
            $lines->groupBy('unit')->map(fn (Collection $unit) => $unit->sum(
                fn (CustomerRequestItem $l) => (float) $l->quantity * ($l->request->hamper_count ?: 1)
            ))->all()
        );

        $packed = $group->where('status', CustomerRequestItem::STATUS_PUT_ASIDE);

        return [
            'item_id' => $first->id,
            'code' => $first->isLinkedToProduct() ? $first->product_code : null,
            'name' => $first->label(),
            'image_url' => $first->isLinkedToProduct() ? ($urls[$first->product_code] ?? null) : null,
            'section' => array_key_exists((string) $first->section, CustomerRequestItem::SECTION_LABELS)
                ? $first->section
                : CustomerRequestItem::SECTION_OTHER,
            'total' => $sum($group),
            'packed' => $packed->isEmpty() ? null : $sum($packed),
            'lines' => $group
                ->sortBy(fn (CustomerRequestItem $l) => sprintf(
                    '%s|%s|%s',
                    $l->request->wanted_on?->toDateString() ?? '9999-99-99',
                    self::slotSortKey($l->request->collection_slot),
                    mb_strtolower($l->request->customer_name)
                ))
                ->map(fn (CustomerRequestItem $l) => [
                    'request_id' => $l->customer_request_id,
                    'customer' => $l->request->customer_name,
                    'quantity' => $l->quantityLabel().($l->request->hamper_count > 1 ? ' × '.$l->request->hamper_count.' hampers' : ''),
                    'notes' => $l->notes,
                    'when' => self::whenLabel($l->request),
                    'packed' => $l->status === CustomerRequestItem::STATUS_PUT_ASIDE,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Link a typed line to its till product. With `$sameText`, every other
     * typed line on an open Christmas order with the same text is linked too,
     * and so is an unlinked favourite of that name, so the next order taken
     * from it is linked from the start.
     *
     * @return int lines linked
     *
     * @throws DomainException when the product does not exist
     */
    public function matchLine(CustomerRequestItem $line, string $code, bool $sameText, User $user): int
    {
        $product = Product::query()->where('CODE', $code)->first(['ID', 'CODE', 'NAME']);

        if ($product === null) {
            throw new DomainException('That product is no longer on the till.');
        }

        $text = self::normalise($line->description);

        return DB::transaction(function () use ($line, $product, $sameText, $text, $user) {
            $lines = collect([$line]);

            if ($sameText) {
                $lines = $lines->merge(
                    CustomerRequestItem::query()
                        ->whereKeyNot($line->id)
                        ->whereNull('product_code')
                        ->whereIn('status', CustomerRequestItem::OPEN_STATUSES)
                        ->whereHas('request', fn ($q) => $q->christmas()->open())
                        ->get()
                        ->filter(fn (CustomerRequestItem $other) => self::normalise($other->description) === $text)
                );

                ChristmasOrderFavourite::query()
                    ->whereNull('product_code')
                    ->get()
                    ->filter(fn (ChristmasOrderFavourite $favourite) => self::normalise($favourite->name) === $text)
                    ->each(fn (ChristmasOrderFavourite $favourite) => $favourite->update(['product_code' => $product->CODE]));
            }

            foreach ($lines as $match) {
                // The typed text stays in `description`, so what the customer
                // asked for can still be read beside the product it became.
                $match->forceFill([
                    'product_code' => $product->CODE,
                    'product_name' => $product->NAME,
                ])->save();

                $match->request()->update(['updated_by' => $user->id]);
            }

            return $lines->count();
        });
    }

    /**
     * Move a whole order to a stage: back to `new`, `packed` or `collected`.
     *
     * Each line walks the everyday request's allowed moves to get there (a
     * pending line is put aside before it is collected), so every step is logged
     * and the order closes itself when the last line is collected. Lines that
     * were cancelled or marked not available are left as they are.
     */
    public function setStage(CustomerRequest $order, string $stage, User $user): CustomerRequest
    {
        $target = self::STAGES[$stage] ?? null;

        if ($target === null) {
            throw new DomainException("Unknown stage '{$stage}'.");
        }

        return DB::transaction(function () use ($order, $target, $user) {
            foreach ($order->items()->get() as $line) {
                foreach (self::pathTo($line->status, $target) as $step) {
                    $line = $this->requests->changeItemStatus($line, $step, $user);
                }
            }

            return $order->fresh(['items']);
        });
    }

    /**
     * The statuses to step through from one status to another, staying on the
     * packing road (pending, ordered, put aside, collected). Empty when already
     * there or when the line is off that road.
     *
     * @return list<string>
     */
    private static function pathTo(string $from, string $to): array
    {
        $road = [
            CustomerRequestItem::STATUS_PENDING,
            CustomerRequestItem::STATUS_ORDERED,
            CustomerRequestItem::STATUS_PUT_ASIDE,
            CustomerRequestItem::STATUS_COLLECTED,
        ];

        if ($from === $to || ! in_array($from, $road, true)) {
            return [];
        }

        $paths = [$from => []];
        $queue = [$from];

        while ($queue !== []) {
            $at = array_shift($queue);

            foreach (CustomerRequestItem::ALLOWED_TRANSITIONS[$at] ?? [] as $next) {
                if (! in_array($next, $road, true) || isset($paths[$next])) {
                    continue;
                }

                $paths[$next] = [...$paths[$at], $next];

                if ($next === $to) {
                    return $paths[$next];
                }

                $queue[] = $next;
            }
        }

        return [];
    }

    /**
     * Replace the favourites with the list a manager saved.
     *
     * @param  array<int, array<string, mixed>>  $favourites  section, name, product_code?, default_unit
     */
    public function saveFavourites(array $favourites): void
    {
        DB::transaction(function () use ($favourites) {
            ChristmasOrderFavourite::query()->delete();

            foreach (array_values($favourites) as $position => $favourite) {
                ChristmasOrderFavourite::create([
                    'section' => $favourite['section'],
                    'name' => trim((string) $favourite['name']),
                    'product_code' => filled($favourite['product_code'] ?? null) ? (string) $favourite['product_code'] : null,
                    'default_unit' => $favourite['default_unit'] ?? CustomerRequestItem::UNIT_UNIT,
                    'position' => $position,
                ]);
            }
        });
    }

    /**
     * "6 bags + 3 kg + 2": one figure per unit, in the form's unit order with
     * single items first.
     *
     * @param  array<string, float>  $byUnit
     */
    public static function quantitiesLabel(array $byUnit): string
    {
        $order = array_flip(CustomerRequestItem::CHRISTMAS_UNITS);

        uksort($byUnit, fn (string $a, string $b) => ($order[$a] ?? 99) <=> ($order[$b] ?? 99));

        $parts = [];

        foreach ($byUnit as $unit => $quantity) {
            $parts[] = $unit === CustomerRequestItem::UNIT_UNIT && count($byUnit) > 1
                ? CustomerRequestItem::formatQuantity($quantity).' each'
                : CustomerRequestItem::quantityWithUnit($quantity, $unit);
        }

        return implode(' + ', $parts);
    }

    /** "Tue 23 Dec · AM", or "No date" when the order has neither. */
    public static function whenLabel(CustomerRequest $order): string
    {
        $parts = array_filter([
            $order->wanted_on instanceof CarbonInterface ? $order->wanted_on->format('D j M') : null,
            $order->collection_slot,
        ]);

        return $parts === [] ? 'No date' : implode(' · ', $parts);
    }

    /**
     * The text typed lines are grouped by: lower case, punctuation and extra
     * spaces dropped, so "Brussel Sprouts " and "brussel sprouts." are one item.
     */
    public static function normalise(?string $text): string
    {
        $text = mb_strtolower(trim((string) $text));
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? $text;

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /** AM before PM before a typed time, and no slot last. */
    private static function slotSortKey(?string $slot): string
    {
        $slot = trim((string) $slot);

        return match (true) {
            $slot === '' => '9',
            strcasecmp($slot, 'AM') === 0 => '1',
            strcasecmp($slot, 'PM') === 0 => '3',
            default => '2'.mb_strtolower($slot),
        };
    }
}
