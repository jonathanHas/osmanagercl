<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One line of a customer request: a stocked product (product_code = POS
 * PRODUCTS.CODE) or a free-text item to source, with its own status lifecycle.
 */
class CustomerRequestItem extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_ORDERED = 'ordered';

    public const STATUS_PUT_ASIDE = 'put_aside';

    public const STATUS_COLLECTED = 'collected';

    /** Finished without a collection: arrived and went on the shelf, or simply dealt with. */
    public const STATUS_DONE = 'done';

    public const STATUS_NOT_AVAILABLE = 'not_available';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ORDERED,
        self::STATUS_PUT_ASIDE,
        self::STATUS_COLLECTED,
        self::STATUS_DONE,
        self::STATUS_NOT_AVAILABLE,
        self::STATUS_CANCELLED,
    ];

    /** Statuses where the line still needs something to happen. */
    public const OPEN_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ORDERED,
        self::STATUS_PUT_ASIDE,
    ];

    /** Statuses where the item has not physically arrived yet — what the delivery screen flags. */
    public const AWAITING_ARRIVAL = [
        self::STATUS_PENDING,
        self::STATUS_ORDERED,
    ];

    public const LABELS = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_ORDERED => 'Ordered',
        self::STATUS_PUT_ASIDE => 'Put aside',
        self::STATUS_COLLECTED => 'Collected',
        self::STATUS_DONE => 'Done',
        self::STATUS_NOT_AVAILABLE => 'Not available',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    /**
     * Statuses that take a line off the working board: it is finished, one way
     * or another.
     */
    public const DONE_STATUSES = [
        self::STATUS_COLLECTED,
        self::STATUS_DONE,
        self::STATUS_NOT_AVAILABLE,
        self::STATUS_CANCELLED,
    ];

    /**
     * Which statuses a line may move to from each status. The "backwards"
     * moves exist to undo a mis-tap on the shop-floor tablet.
     *
     * `done` is the short road for a line that is not held for collection:
     * pending or ordered straight to finished. It is allowed from any line, so a
     * request taken as "put aside" can still be cleared in one tap when it turns
     * out nothing needed holding.
     */
    public const ALLOWED_TRANSITIONS = [
        self::STATUS_PENDING => [self::STATUS_ORDERED, self::STATUS_PUT_ASIDE, self::STATUS_DONE, self::STATUS_NOT_AVAILABLE, self::STATUS_CANCELLED],
        self::STATUS_ORDERED => [self::STATUS_PUT_ASIDE, self::STATUS_DONE, self::STATUS_NOT_AVAILABLE, self::STATUS_CANCELLED, self::STATUS_PENDING],
        self::STATUS_PUT_ASIDE => [self::STATUS_COLLECTED, self::STATUS_ORDERED, self::STATUS_CANCELLED],
        self::STATUS_COLLECTED => [self::STATUS_PUT_ASIDE],
        self::STATUS_DONE => [self::STATUS_ORDERED, self::STATUS_PENDING],
        self::STATUS_NOT_AVAILABLE => [self::STATUS_PENDING],
        self::STATUS_CANCELLED => [self::STATUS_PENDING],
    ];

    /** A line taken by the single item. */
    public const UNIT_UNIT = 'unit';

    /** A line taken by the supplier case; case_units holds the size agreed. */
    public const UNIT_CASE = 'case';

    public const UNITS = [
        self::UNIT_UNIT,
        self::UNIT_CASE,
    ];

    /** Christmas order units. `unit` reads as "each" there. */
    public const UNIT_KG = 'kg';

    public const UNIT_BAG = 'bag';

    public const UNIT_BUNCH = 'bunch';

    /** By value: "15 euro of Mediterranean". */
    public const UNIT_EUR = 'eur';

    /** What a Christmas order line can be taken in, in the order the form lists them. */
    public const CHRISTMAS_UNITS = [
        self::UNIT_UNIT,
        self::UNIT_KG,
        self::UNIT_BAG,
        self::UNIT_BUNCH,
        self::UNIT_EUR,
    ];

    public const CHRISTMAS_UNIT_LABELS = [
        self::UNIT_UNIT => 'each',
        self::UNIT_KG => 'kg',
        self::UNIT_BAG => 'bag',
        self::UNIT_BUNCH => 'bunch',
        self::UNIT_EUR => '€ worth',
    ];

    public const SECTION_VEG = 'veg';

    public const SECTION_FRUIT = 'fruit';

    public const SECTION_CHEESE = 'cheese';

    public const SECTION_OTHER = 'other';

    /**
     * The hamper itself on a hamper order: one line, kept by the service, whose
     * quantity is how many to make. It carries the packed / collected state; the
     * order's other lines are what goes into each hamper.
     */
    public const SECTION_HAMPER = 'hamper';

    /** The parts of a Christmas order, in the order they are packed and printed. */
    public const SECTION_LABELS = [
        self::SECTION_HAMPER => 'Hampers',
        self::SECTION_VEG => 'Veg',
        self::SECTION_FRUIT => 'Fruit',
        self::SECTION_CHEESE => 'Cheese',
        self::SECTION_OTHER => 'Other',
    ];

    protected $fillable = [
        'customer_request_id',
        'section',
        'product_code',
        'product_name',
        'description',
        'quantity',
        'unit',
        'unit_price',
        'case_units',
        'notes',
        'hold_for_collection',
        'arrived_at',
        'arrived_quantity',
        'arrived_session_id',
        'position',
        'status',
        'status_changed_at',
        'status_changed_by',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'case_units' => 'integer',
            'hold_for_collection' => 'boolean',
            'arrived_at' => 'datetime',
            'arrived_quantity' => 'decimal:3',
            'position' => 'integer',
            'status_changed_at' => 'datetime',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(CustomerRequest::class, 'customer_request_id');
    }

    /**
     * The POS product this line refers to (cross-connection, no FK).
     * Lazy use only — never eager-load in lists; product_name is the snapshot to show.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_code', 'CODE');
    }

    public function statusLogs(): HasMany
    {
        return $this->hasMany(CustomerRequestItemStatusLog::class)->orderBy('id');
    }

    public function statusChanger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'status_changed_by');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    /**
     * Lines Receiving should flag when their product is scanned. Christmas
     * order lines are left out: they are packed from the shop floor, not held
     * off a delivery.
     */
    public function scopeAwaitingArrival(Builder $query): Builder
    {
        return $query->whereIn('status', self::AWAITING_ARRIVAL)->onGeneralRequests();
    }

    /** Lines of everyday requests, not of Christmas orders. */
    public function scopeOnGeneralRequests(Builder $query): Builder
    {
        return $query->whereHas('request', fn (Builder $q) => $q->general());
    }

    /** Lines of Christmas orders. */
    public function scopeOnChristmasOrders(Builder $query): Builder
    {
        return $query->whereHas('request', fn (Builder $q) => $q->christmas());
    }

    public function scopeForBarcodes(Builder $query, array $barcodes): Builder
    {
        return $query->whereIn('product_code', array_values(array_unique(array_map('strval', $barcodes))));
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::ALLOWED_TRANSITIONS[$this->status] ?? [], true);
    }

    /**
     * Statuses the line can move to from where it is now.
     *
     * @return array<int, string>
     */
    public function nextStatuses(): array
    {
        return self::ALLOWED_TRANSITIONS[$this->status] ?? [];
    }

    public function statusLabel(): string
    {
        return self::LABELS[$this->status] ?? ucfirst(str_replace('_', ' ', $this->status));
    }

    public static function labelFor(string $status): string
    {
        return self::LABELS[$status] ?? ucfirst(str_replace('_', ' ', $status));
    }

    /**
     * What to call this line in the UI.
     */
    public function label(): string
    {
        return $this->product_name ?: $this->description;
    }

    public function isLinkedToProduct(): bool
    {
        return $this->product_code !== null && $this->product_code !== '';
    }

    public function isByTheCase(): bool
    {
        return $this->unit === self::UNIT_CASE;
    }

    /**
     * Is this line held for the customer to collect (Ordered → Put aside →
     * Collected), or just got in and marked done? Unset reads as held, which is
     * how every line taken before the choice existed behaves.
     */
    public function isHeldForCollection(): bool
    {
        return $this->hold_for_collection ?? true;
    }

    /**
     * The lifecycle strip for this line, in order. The last entry is the status
     * that finishes it.
     *
     * @return array<string, string> status => label
     */
    public function lifecycleSteps(): array
    {
        if ($this->isHeldForCollection() && $this->status !== self::STATUS_DONE) {
            return [
                self::STATUS_ORDERED => 'Ordered',
                self::STATUS_PUT_ASIDE => 'Put aside',
                self::STATUS_COLLECTED => 'Collected',
            ];
        }

        return [
            self::STATUS_ORDERED => 'Ordered',
            self::STATUS_DONE => 'Done',
        ];
    }

    /**
     * Has Receiving scanned this product since the line was taken, while the
     * line is still waiting for it? The stamp stays on the line as history once
     * it is put aside or done, but only an awaiting line reads as "arrived".
     */
    public function hasArrived(): bool
    {
        return $this->arrived_at !== null && in_array($this->status, self::AWAITING_ARRIVAL, true);
    }

    /** "Arrived Tue 5 Nov · 6 scanned" (the count only when known). */
    public function arrivalLabel(): string
    {
        $label = 'Arrived '.$this->arrived_at->format('D j M');

        if ($this->arrived_quantity !== null && (float) $this->arrived_quantity > 0) {
            $label .= ' · '.self::formatQuantity($this->arrived_quantity).' scanned';
        }

        return $label;
    }

    /** Short wording for the choice made when the request was taken. */
    public function handlingLabel(): string
    {
        return $this->isHeldForCollection() ? 'Put aside' : 'Just get it in';
    }

    /**
     * How much the customer asked for: "3" by the unit, "2 cases of 6" by the
     * case ("2 cases" when the case size is not known).
     */
    public function quantityLabel(): string
    {
        $number = self::formatQuantity($this->quantity);

        if (in_array($this->unit, [self::UNIT_KG, self::UNIT_BAG, self::UNIT_BUNCH, self::UNIT_EUR], true)) {
            return self::quantityWithUnit($this->quantity, $this->unit);
        }

        if (! $this->isByTheCase()) {
            return $number;
        }

        $label = $number.' '.((float) $this->quantity === 1.0 ? 'case' : 'cases');

        return $this->case_units ? $label.' of '.$this->case_units : $label;
    }

    /**
     * A Christmas order quantity in words: "2 bags", "1.5 kg", "€15 worth",
     * "3 bunches", and a bare "4" for single items.
     */
    public static function quantityWithUnit(mixed $quantity, ?string $unit): string
    {
        $number = self::formatQuantity($quantity);
        $one = (float) $quantity === 1.0;

        return match ($unit) {
            self::UNIT_KG => $number.' kg',
            self::UNIT_BAG => $number.' '.($one ? 'bag' : 'bags'),
            self::UNIT_BUNCH => $number.' '.($one ? 'bunch' : 'bunches'),
            self::UNIT_EUR => '€'.$number.' worth',
            default => $number,
        };
    }

    /**
     * What the line comes to at the price taken with the order: quantity times
     * the price per kg or each, or the amount itself for a line taken by value.
     * Null when no price is known.
     */
    public function lineValue(): ?float
    {
        if ($this->unit === self::UNIT_EUR) {
            return round((float) $this->quantity, 2);
        }

        return $this->unit_price === null ? null : round((float) $this->quantity * (float) $this->unit_price, 2);
    }

    public function sectionLabel(): string
    {
        return self::SECTION_LABELS[$this->section] ?? self::SECTION_LABELS[self::SECTION_OTHER];
    }

    /**
     * A quantity without trailing zeros: 2.00 → "2", 1.50 → "1.5".
     */
    public static function formatQuantity(mixed $quantity): string
    {
        return rtrim(rtrim(number_format((float) $quantity, 2, '.', ''), '0'), '.');
    }
}
