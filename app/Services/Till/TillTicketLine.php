<?php

namespace App\Services\Till;

/**
 * One line of a till ticket (com.openbravo.pos.ticket.TicketLineInfo).
 *
 * `price` is the net price of one unit, as PRODUCTS.PRICESELL holds it;
 * `multiply` is the quantity (a count, or a weight in kg). `properties` are
 * the line's attributes: the till saves them with the sale in
 * TICKETLINES.ATTRIBUTES.
 */
final class TillTicketLine
{
    /**
     * @param  array<string, string>  $properties
     */
    public function __construct(
        public readonly ?string $productId,
        public readonly float $multiply,
        public readonly float $price,
        public readonly TillTax $tax,
        public readonly array $properties = [],
    ) {}

    /** What the line comes to, VAT included. */
    public function gross(): float
    {
        return $this->multiply * $this->price * (1 + $this->tax->rate);
    }
}
