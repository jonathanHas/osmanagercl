<?php

namespace App\Services\Till;

/**
 * One thing asked for on a till ticket, before it is priced: a hamper order's
 * line or a basket's line, as TillTicketBuilder takes them.
 */
final class TicketRow
{
    public const UNIT_COUNT = 'count';

    public const UNIT_KG = 'kg';

    /** `quantity` is an amount of money: it becomes a weight at the till's price. */
    public const UNIT_EUR = 'eur';

    /**
     * @param  string  $label  what the row is called where it came from, for the "left off" list
     * @param  ?string  $productCode  PRODUCTS.CODE; null for a line that names no till product
     * @param  int  $times  the quantity is per hamper: how many hampers
     * @param  ?float  $price  with no product: what one comes to, typed by staff; the row goes on as the till's own typed-in line
     * @param  ?string  $placeholder  with no product: put a €0 line of this name on the ticket instead of leaving the row off
     */
    public function __construct(
        public readonly string $label,
        public readonly ?string $productCode,
        public readonly float $quantity,
        public readonly string $unit = self::UNIT_COUNT,
        public readonly int $times = 1,
        public readonly ?string $placeholder = null,
        public readonly ?float $price = null,
    ) {}
}
