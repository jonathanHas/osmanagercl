<?php

namespace App\Services\Till;

/**
 * One line of a pinned ticket as read back from the till. `price` is net, per
 * unit; `multiply` is a count or a weight in kg.
 */
final class DecodedTicketLine
{
    /**
     * @param  array<string, string>  $properties
     */
    public function __construct(
        public readonly ?string $productId,
        public readonly string $name,
        public readonly float $multiply,
        public readonly float $price,
        public readonly ?string $taxId,
        public readonly float $taxRate,
        public readonly array $properties = [],
    ) {}

    /** What the line comes to, VAT included (TicketLineInfo.getValue()). */
    public function gross(): float
    {
        return $this->multiply * $this->price * (1 + $this->taxRate);
    }

    /** The price of one unit, VAT included. */
    public function unitGross(): float
    {
        return $this->price * (1 + $this->taxRate);
    }
}
