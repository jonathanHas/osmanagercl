<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer asking us for one or more items — a pre-order of something we
 * stock, or something new to source. Each line (CustomerRequestItem) carries
 * its own status; the request is "open" while any line is still open.
 */
class CustomerRequest extends Model
{
    use HasFactory;

    public const CONTACT_EMAIL = 'email';

    public const CONTACT_WHATSAPP = 'whatsapp';

    public const CONTACT_TEXT = 'text';

    /** How the customer would like to hear from us; null when they were not asked. */
    public const CONTACT_METHODS = [
        self::CONTACT_WHATSAPP,
        self::CONTACT_TEXT,
        self::CONTACT_EMAIL,
    ];

    public const CONTACT_LABELS = [
        self::CONTACT_WHATSAPP => 'WhatsApp',
        self::CONTACT_TEXT => 'Text',
        self::CONTACT_EMAIL => 'Email',
    ];

    /**
     * Country code put in front of a national number (087 ... becomes 35387 ...)
     * for the WhatsApp link, which only takes international numbers.
     */
    public const DEFAULT_DIAL_CODE = '353';

    /** An everyday pre-order or sourcing ask: what the requests board shows. */
    public const TYPE_GENERAL = 'general';

    /**
     * A Christmas order (fruit, veg, cheese; hampers later). Kept off the
     * everyday board, the dashboard counts and Receiving's put-aside flags; it
     * has its own screens under customer-requests/christmas.
     */
    public const TYPE_CHRISTMAS = 'christmas';

    /**
     * A sample hamper made up from shop stock to sell off the shelf: a name,
     * contents and a photo, no customer. It is neither `general` nor
     * `christmas`, so every list, total and count that filters on those leaves
     * it out; it has its own screens under customer-requests/christmas/samples.
     */
    public const TYPE_HAMPER_SAMPLE = 'hamper_sample';

    public const TYPES = [
        self::TYPE_GENERAL,
        self::TYPE_CHRISTMAS,
        self::TYPE_HAMPER_SAMPLE,
    ];

    public const PAYMENT_UNPAID = 'unpaid';

    public const PAYMENT_CASH = 'cash';

    public const PAYMENT_CARD = 'card';

    public const PAYMENT_LABELS = [
        self::PAYMENT_UNPAID => 'Not paid',
        self::PAYMENT_CASH => 'Paid cash',
        self::PAYMENT_CARD => 'Paid card',
    ];

    /** The usual collection slots; the column also takes a typed time. */
    public const COLLECTION_SLOTS = ['AM', 'PM'];

    protected $attributes = [
        'type' => self::TYPE_GENERAL,
    ];

    protected $fillable = [
        'type',
        'customer_name',
        'customer_phone',
        'customer_email',
        'contact_method',
        'wanted_on',
        'collection_slot',
        'payment_status',
        'hamper_count',
        'hamper_budget',
        'hamper_photo_path',
        'notes',
        'closed_at',
        'created_by',
        'updated_by',
        'closed_by',
    ];

    protected function casts(): array
    {
        return [
            'wanted_on' => 'date',
            'hamper_count' => 'integer',
            'hamper_budget' => 'decimal:2',
            'hamper_group_id' => 'integer',
            'closed_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(CustomerRequestItem::class)->orderBy('position')->orderBy('id');
    }

    /** Tickets sent to the till's pinned list for this order, newest first. */
    public function tillPins(): HasMany
    {
        return $this->hasMany(TillPin::class)->orderByDesc('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function contactLabel(): ?string
    {
        return self::CONTACT_LABELS[$this->contact_method] ?? null;
    }

    /**
     * A link that starts the conversation the customer asked for: WhatsApp chat,
     * text message or email. Null when there is no preference, or the number or
     * address it needs is missing.
     */
    public function contactHref(): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $this->customer_phone);

        return match (true) {
            $this->contact_method === self::CONTACT_EMAIL && filled($this->customer_email) => 'mailto:'.$this->customer_email,
            $this->contact_method === self::CONTACT_TEXT && $digits !== '' => 'sms:'.(str_starts_with(trim((string) $this->customer_phone), '+') ? '+' : '').$digits,
            $this->contact_method === self::CONTACT_WHATSAPP && $digits !== '' => 'https://wa.me/'.self::internationalDigits((string) $this->customer_phone),
            default => null,
        };
    }

    /**
     * Digits only, with the country code: "+353 87 123 4567", "00353 87 ..." and
     * "087 123 4567" all become 353871234567.
     */
    public static function internationalDigits(string $phone): string
    {
        $international = str_starts_with(trim($phone), '+');
        $digits = preg_replace('/\D+/', '', $phone);

        return match (true) {
            $international => $digits,
            str_starts_with($digits, '00') => substr($digits, 2),
            str_starts_with($digits, '0') => self::DEFAULT_DIAL_CODE.substr($digits, 1),
            default => $digits,
        };
    }

    public function isChristmas(): bool
    {
        return $this->type === self::TYPE_CHRISTMAS;
    }

    /** A Christmas order for hampers, as opposed to fruit, veg and cheese. */
    public function isHamperOrder(): bool
    {
        return $this->isChristmas() && $this->hamper_count !== null;
    }

    public function isHamperSample(): bool
    {
        return $this->type === self::TYPE_HAMPER_SAMPLE;
    }

    /** A customer's hamper order or a sample hamper: contents priced from the till, and a photo. */
    public function isHamper(): bool
    {
        return $this->isHamperOrder() || $this->isHamperSample();
    }

    /**
     * The same customer's other hampers: hamper orders tied to this one because
     * they were copied or split from it. Empty for an order that stands alone.
     */
    public function scopeHamperSetOf(Builder $query, self $order): Builder
    {
        // An order in no set has no other hampers; without this a null group
        // would match every order that stands alone.
        if ($order->hamper_group_id === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->where($query->qualifyColumn('type'), self::TYPE_CHRISTMAS)
            ->where($query->qualifyColumn('hamper_group_id'), $order->hamper_group_id)
            ->whereKeyNot($order->getKey());
    }

    /** "3 hampers · €60 each", or just the count when no budget was given. */
    public function hamperLabel(): string
    {
        $label = $this->hamper_count.' '.($this->hamper_count === 1 ? 'hamper' : 'hampers');

        if ($this->hamper_budget !== null) {
            $label .= ' · €'.CustomerRequestItem::formatQuantity($this->hamper_budget).($this->hamper_count === 1 ? '' : ' each');
        }

        return $label;
    }

    /**
     * What one hamper's contents come to at the prices taken with the order;
     * null when no line has a price.
     */
    public function hamperContentsValue(): ?float
    {
        $values = $this->items
            ->reject(fn (CustomerRequestItem $item) => $item->section === CustomerRequestItem::SECTION_HAMPER)
            ->map(fn (CustomerRequestItem $item) => $item->lineValue())
            ->filter(fn (?float $value) => $value !== null);

        return $values->isEmpty() ? null : round($values->sum(), 2);
    }

    public function isPaid(): bool
    {
        return in_array($this->payment_status, [self::PAYMENT_CASH, self::PAYMENT_CARD], true);
    }

    public function paymentLabel(): string
    {
        return self::PAYMENT_LABELS[$this->payment_status] ?? self::PAYMENT_LABELS[self::PAYMENT_UNPAID];
    }

    /**
     * Where a Christmas order stands, from its lines: `cancelled` (nothing left
     * on it), `collected`, `packed` (everything still wanted is put aside),
     * `part` (some of it is) or `new`.
     */
    public function packingState(): string
    {
        $live = $this->items->reject(fn (CustomerRequestItem $item) => in_array($item->status, [
            CustomerRequestItem::STATUS_CANCELLED,
            CustomerRequestItem::STATUS_NOT_AVAILABLE,
        ], true));

        $packed = $live->where('status', CustomerRequestItem::STATUS_PUT_ASIDE)->count();
        $waiting = $live->whereIn('status', CustomerRequestItem::AWAITING_ARRIVAL)->count();

        return match (true) {
            $live->isEmpty() => 'cancelled',
            $waiting === 0 && $packed === 0 => 'collected',
            $waiting === 0 => 'packed',
            $packed > 0 => 'part',
            default => 'new',
        };
    }

    /** Everyday requests: everything that is not a Christmas order. */
    public function scopeGeneral(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('type'), self::TYPE_GENERAL);
    }

    public function scopeChristmas(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('type'), self::TYPE_CHRISTMAS);
    }

    public function scopeHamperSamples(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('type'), self::TYPE_HAMPER_SAMPLE);
    }

    /**
     * Requests with at least one line still pending / ordered / put aside.
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('closed_at');
    }

    public function scopeClosed(Builder $query): Builder
    {
        return $query->whereNotNull('closed_at');
    }

    /**
     * Open requests whose wanted-by date is today or has passed.
     */
    public function scopeDueTodayOrOverdue(Builder $query): Builder
    {
        return $query->open()->whereDate('wanted_on', '<=', today());
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }

    public function isDueToday(): bool
    {
        return $this->isOpen() && $this->wanted_on !== null && $this->wanted_on->isSameDay(today());
    }

    public function isOverdue(): bool
    {
        return $this->isOpen() && $this->wanted_on !== null && $this->wanted_on->lt(today());
    }

    public function isDue(): bool
    {
        return $this->isDueToday() || $this->isOverdue();
    }

    /**
     * Lines that still need something to happen (pending / ordered / put aside).
     */
    public function openItems()
    {
        return $this->items->filter(fn (CustomerRequestItem $item) => $item->isOpen());
    }

    /**
     * Recompute closed_at / closed_by from the lines' statuses.
     *
     * Called after every line status change or edit so the header never drifts
     * from its lines: a request closes when no line is open and reopens when a
     * line is added or moved back to an open status.
     */
    public function refreshClosedState(?User $user = null): void
    {
        $hasOpenLine = $this->items()->whereIn('status', CustomerRequestItem::OPEN_STATUSES)->exists();

        if ($hasOpenLine && $this->closed_at !== null) {
            $this->forceFill(['closed_at' => null, 'closed_by' => null])->save();
        } elseif (! $hasOpenLine && $this->closed_at === null) {
            $this->forceFill(['closed_at' => now(), 'closed_by' => $user?->id])->save();
        }
    }
}
