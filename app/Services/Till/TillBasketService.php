<?php

namespace App\Services\Till;

use App\Models\Product;
use App\Models\SupplierLink;
use App\Models\TillBasket;
use App\Models\TillBasketLine;
use App\Models\TillPin;
use App\Models\User;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Builds a basket in the Till section: opening one, finding what a scanned
 * barcode is, adding, changing and removing lines. Sending it to the till is
 * TillPinService's; this class never touches the till's pinned list.
 *
 * A basket can be changed until it is sold or abandoned. One that is already
 * on the till is not rewritten there by a change: the screen offers Update on
 * till (TillPinService::refresh) when what was sent no longer matches.
 */
class TillBasketService
{
    public const FOUND = 'product';

    /** The barcode is a supplier's case barcode; `product` is what is inside. */
    public const OUTER = 'outer';

    public const UNKNOWN = 'unknown';

    /** Largest quantity or weight a line takes: a barcode typed into the field is far larger. */
    public const MAX_QUANTITY = 9999;

    public function __construct(private TillCatalogue $catalogue) {}

    public function open(User $user, ?string $label = null): TillBasket
    {
        $day = now()->toDateString();

        // The day's next number; two phones opening at once race for it, so try again.
        for ($attempt = 0; ; $attempt++) {
            try {
                return TillBasket::create([
                    'day' => $day,
                    'day_number' => (int) TillBasket::query()->whereDate('day', $day)->max('day_number') + 1,
                    'label' => self::cleanLabel($label),
                    'created_by' => $user->id,
                ]);
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 5) {
                    throw $e;
                }
            }
        }
    }

    public function rename(TillBasket $basket, ?string $label): TillBasket
    {
        $basket->update(['label' => self::cleanLabel($label)]);

        return $basket;
    }

    /**
     * What a scanned or typed barcode is. The till looks a code up in
     * PRODUCTS.CODE and nowhere else, whether or not the product has a button;
     * a supplier's case barcode is recognised here so the screen can say so.
     *
     * @return array{status: string, code: string, product: ?Product, by_weight: bool, case_units: ?int}
     */
    public function lookup(string $code): array
    {
        $code = trim($code);
        $product = $code === '' ? null : $this->product($code);
        $status = self::FOUND;
        $caseUnits = null;

        if ($product === null && $code !== '') {
            $link = SupplierLink::query()->where('OuterCode', $code)->first(['Barcode', 'CaseUnits']);
            $product = $link === null ? null : $this->product((string) $link->Barcode);
            $status = self::OUTER;
            $caseUnits = $link === null ? null : max(1, (int) $link->CaseUnits);
        }

        if ($product === null) {
            return ['status' => self::UNKNOWN, 'code' => $code, 'product' => null, 'by_weight' => false, 'case_units' => null];
        }

        return [
            'status' => $status,
            'code' => $code,
            'product' => $product,
            'by_weight' => $this->catalogue->isWeighed($product),
            'case_units' => $caseUnits,
        ];
    }

    /**
     * Add a till product. A counted product already in the basket has its
     * line added to; each weighing is a line of its own, as at the till.
     */
    public function add(TillBasket $basket, string $productCode, float $quantity, User $user): TillBasketLine
    {
        $this->guardOpen($basket);
        $quantity = self::quantity($quantity);

        $product = $this->product($productCode)
            ?? throw new DomainException('That product is not on the till.');
        $byWeight = $this->catalogue->isWeighed($product);

        if (! $byWeight) {
            $line = $basket->lines()->where('product_code', $product->CODE)->where('by_weight', false)->first();

            if ($line !== null) {
                $line->update(['quantity' => self::quantity($line->quantity + $quantity)]);

                return $line;
            }
        }

        return $basket->lines()->create([
            'product_code' => (string) $product->CODE,
            'name' => (string) $product->NAME,
            'quantity' => $quantity,
            'by_weight' => $byWeight,
            'added_by' => $user->id,
        ]);
    }

    /**
     * Keep a barcode that matched nothing. It goes to the till as a €0 line
     * naming the barcode, so the item is not forgotten in the customer's bag.
     */
    public function addUnknown(TillBasket $basket, string $barcode, User $user): TillBasketLine
    {
        $this->guardOpen($basket);
        $barcode = Str::limit(trim($barcode), 60, '');

        if ($barcode === '') {
            throw new DomainException('There is no barcode to keep.');
        }

        return $basket->lines()->firstOrCreate(
            ['product_code' => null, 'unknown_barcode' => $barcode],
            ['name' => 'Not found: '.$barcode, 'quantity' => 1, 'by_weight' => false, 'added_by' => $user->id],
        );
    }

    /** Set a line's count or weight. Nothing, or less, takes the line out. */
    public function setQuantity(TillBasketLine $line, float $quantity): ?TillBasketLine
    {
        $this->guardOpen($line->basket);

        if ($quantity <= 0) {
            $line->delete();

            return null;
        }

        $line->update(['quantity' => $line->isUnknown() ? 1 : self::quantity($quantity)]);

        return $line;
    }

    public function remove(TillBasketLine $line): void
    {
        $this->guardOpen($line->basket);
        $line->delete();
    }

    /** Give a basket up. Refused while its ticket is still somewhere on the till. */
    public function abandon(TillBasket $basket): void
    {
        if (TillPin::query()->live()->where('till_basket_id', $basket->id)->exists()) {
            throw new DomainException('This basket is on the till. Remove that ticket first.');
        }

        if ($basket->abandoned_at === null) {
            $basket->update(['abandoned_at' => now()]);
        }
    }

    private function guardOpen(TillBasket $basket): void
    {
        if ($basket->abandoned_at !== null) {
            throw new DomainException('This basket has been abandoned.');
        }

        if (TillPin::query()->where('till_basket_id', $basket->id)->whereNotNull('sold_at')->exists()) {
            throw new DomainException('This basket has been sold at the till.');
        }
    }

    private function product(string $code): ?Product
    {
        // Named columns only: PRODUCTS.* would read the IMAGE blob.
        return Product::query()
            ->where('CODE', $code)
            ->first(['ID', 'CODE', 'NAME', 'CATEGORY', 'PRICESELL', 'TAXCAT']);
    }

    private static function quantity(float $quantity): float
    {
        $quantity = round($quantity, 3);

        if (! is_finite($quantity) || $quantity <= 0 || $quantity > self::MAX_QUANTITY) {
            throw new DomainException('That is not a quantity.');
        }

        return $quantity;
    }

    private static function cleanLabel(?string $label): ?string
    {
        $label = trim((string) preg_replace('/\s+/', ' ', (string) $label));

        return $label === '' ? null : Str::limit($label, 80, '');
    }
}
