<?php

namespace App\Services\Till;

/**
 * A row of the till's TAXES table, as uniCenta carries it on a ticket line
 * (com.openbravo.pos.ticket.TaxInfo).
 */
final class TillTax
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $categoryId,
        public readonly float $rate,
        public readonly ?string $customerCategoryId = null,
        public readonly ?string $parentId = null,
        public readonly bool $cascade = false,
        public readonly ?int $order = null,
    ) {}
}
