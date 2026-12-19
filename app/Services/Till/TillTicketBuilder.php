<?php

namespace App\Services\Till;

use App\Models\Product;
use App\Models\Tax;
use App\Support\PosProductAttributes;
use Illuminate\Support\Str;

/**
 * Turns what was asked for (TicketRow: a till product and a quantity) into the
 * lines of a till ticket at the till's prices of the moment, the way the till
 * itself would have built them: the unrounded net price, the walk-in tax rate,
 * the properties uniCenta puts on a line, and a bottle deposit line where the
 * product carries one.
 *
 * Reads the till; writes nothing. TillPinService sends the result.
 */
class TillTicketBuilder
{
    /** The till's zero-rate tax category, which bottle deposit lines use. */
    private const DEPOSIT_TAX_CATEGORY = '000';

    private ?bool $freeLineProduct = null;

    /**
     * The product the till puts on a line that is typed in as an amount and
     * then named (JPanelTicket.getInputProduct() in 3.91.3). It is a row of
     * PRODUCTS, so the sale's line can point at it.
     */
    public const FREE_LINE_PRODUCT = 'xxx999_999xxx_x9x9x9';

    /** Typed-in lines at the till are all sold at the zero rate. */
    private const FREE_LINE_TAX_CATEGORY = '000';

    /**
     * `lines` is for the screen (and is what gets remembered on the pin); `row`
     * on each is the position of the TicketRow it came from.
     * `skipped` are rows that cannot be sent, `ticket` the till lines
     * themselves, without the pin's own reference.
     *
     * @param  iterable<TicketRow>  $rows
     * @return array{
     *     lines: list<array{row: int, name: string, quantity: float, by_weight: bool, price: float, value: float, deposit: bool}>,
     *     skipped: list<array{row: int, name: string, reason: string}>,
     *     total: float,
     *     hash: string,
     *     ticket: list<TillTicketLine>,
     * }
     */
    public function build(iterable $rows): array
    {
        $rows = is_array($rows) ? array_values($rows) : iterator_to_array($rows, false);

        $products = $this->products(array_values(array_unique(array_filter(
            array_map(fn (TicketRow $row) => $row->productCode, $rows),
            fn ($code) => filled($code),
        ))));
        $taxes = $this->taxes();

        $lines = [];
        $skipped = [];
        $ticket = [];

        foreach ($rows as $index => $row) {
            $name = $row->label;

            if (blank($row->productCode)) {
                if ($row->placeholder === null) {
                    // By value the amount is the line; otherwise so many at the price typed.
                    $byValue = $row->unit === TicketRow::UNIT_EUR;
                    $price = $byValue ? round($row->quantity, 2) : round((float) $row->price, 2);
                    $units = round(($byValue ? 1 : $row->quantity) * max(1, $row->times), 3);

                    if ($price <= 0 || $units <= 0) {
                        $skipped[] = ['row' => $index, 'name' => $name, 'reason' => 'Typed line with no price: add it at the till.'];

                        continue;
                    }

                    $typed = $this->typedLine($name, $units, $price, $taxes);

                    if ($typed === null) {
                        $skipped[] = ['row' => $index, 'name' => $name, 'reason' => 'The till cannot take a typed line: add it at the till.'];

                        continue;
                    }

                    $ticket[] = $typed;
                    $lines[] = [
                        'row' => $index,
                        'name' => $name,
                        'quantity' => $units,
                        'by_weight' => false,
                        'price' => $price,
                        'value' => round($typed->gross(), 2),
                        'deposit' => false,
                        'typed' => true,
                    ];

                    continue;
                }

                $placeholder = $this->placeholderLine($row->placeholder, $taxes);

                if ($placeholder === null) {
                    $skipped[] = ['row' => $index, 'name' => $name, 'reason' => 'Not found on the till.'];

                    continue;
                }

                $ticket[] = $placeholder;
                $lines[] = [
                    'row' => $index,
                    'row' => $index,
                    'name' => $row->placeholder,
                    'quantity' => 1.0,
                    'by_weight' => false,
                    'price' => 0.0,
                    'value' => 0.0,
                    'deposit' => false,
                    'placeholder' => true,
                ];

                continue;
            }

            $product = $products[(string) $row->productCode] ?? null;

            if ($product === null) {
                $skipped[] = ['row' => $index, 'name' => $name, 'reason' => 'Not found on the till.'];

                continue;
            }

            $tax = $taxes[(string) $product->TAXCAT] ?? null;

            if ($tax === null) {
                $skipped[] = ['row' => $index, 'name' => $name, 'reason' => 'The till has no tax rate for this product.'];

                continue;
            }

            // The full stored price: a rounded one drifts by a cent over a few lines.
            $price = (float) $product->getRawOriginal('PRICESELL');
            $gross = $price * (1 + $tax->rate);
            $quantity = $row->quantity;

            if ($row->unit === TicketRow::UNIT_EUR) {
                if ($gross <= 0) {
                    $skipped[] = ['row' => $index, 'name' => $name, 'reason' => 'No till price, so a euro amount cannot be turned into a quantity.'];

                    continue;
                }
                $quantity = $quantity / $gross;
            }

            $multiply = round($quantity * max(1, $row->times), 3);

            if ($multiply <= 0) {
                $skipped[] = ['row' => $index, 'name' => $name, 'reason' => 'The quantity comes to nothing.'];

                continue;
            }

            $properties = $this->lineProperties($product);
            $line = new TillTicketLine((string) $product->ID, $multiply, $price, $tax, $properties);

            $ticket[] = $line;
            $lines[] = [
                'row' => $index,
                'name' => (string) $product->NAME,
                'quantity' => $multiply,
                'by_weight' => in_array($row->unit, [TicketRow::UNIT_KG, TicketRow::UNIT_EUR], true),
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
                    'row' => $index,
                    'row' => $index,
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
     * A line with no product, at nothing: the till shows it by name, takes no
     * stock for it, and whoever takes the payment deletes it and rings up the
     * real item.
     *
     * @param  array<string, TillTax>  $taxes
     */
    private function placeholderLine(string $name, array $taxes): ?TillTicketLine
    {
        $tax = $taxes[self::DEPOSIT_TAX_CATEGORY] ?? (array_values($taxes)[0] ?? null);

        if ($tax === null) {
            return null;
        }

        return new TillTicketLine(null, 1.0, 0.0, $tax, [
            'product.name' => $name,
            'product.taxcategoryid' => $tax->categoryId,
            'product.service' => 'true',
        ]);
    }

    /**
     * A line as the till makes one when an amount is typed in and named: its
     * stand-in product, the zero rate, and the name as a property. Null when
     * this till has no such product or no zero rate.
     *
     * @param  array<string, TillTax>  $taxes
     */
    private function typedLine(string $name, float $units, float $price, array $taxes): ?TillTicketLine
    {
        $tax = $taxes[self::FREE_LINE_TAX_CATEGORY] ?? null;

        if ($tax === null || ! $this->hasFreeLineProduct()) {
            return null;
        }

        return new TillTicketLine(self::FREE_LINE_PRODUCT, $units, $price / (1 + $tax->rate), $tax, [
            'product.name' => Str::limit($name, 120, ''),
            'product.com' => 'false',
            'product.kitchen' => 'false',
            'product.service' => 'false',
            'product.vprice' => 'false',
            'product.verpatrib' => 'false',
            'product.warranty' => 'false',
            'product.taxcategoryid' => $tax->categoryId,
        ]);
    }

    private function hasFreeLineProduct(): bool
    {
        return $this->freeLineProduct ??= Product::query()->whereKey(self::FREE_LINE_PRODUCT)->exists();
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
    public function taxes(): array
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

    /**
     * @param  list<TillTicketLine>  $ticket
     */
    public static function hash(array $ticket): string
    {
        return sha1(json_encode(array_map(fn (TillTicketLine $line) => array_merge([
            $line->productId,
            round($line->multiply, 3),
            round($line->price, 6),
            $line->tax->id,
            round($line->tax->rate, 6),
            // A typed line is its name: renaming it changes the ticket.
        ], $line->productId === self::FREE_LINE_PRODUCT ? [$line->properties['product.name'] ?? ''] : []), $ticket)));
    }
}
