<?php

namespace App\Services\Till;

use Carbon\CarbonImmutable;

/**
 * A pinned ticket as read back from SHAREDTICKETS.CONTENT by
 * SharedTicketDecoder.
 */
final class DecodedTicket
{
    /**
     * @param  ?string  $customer  the customer account's name, when a till put one on the ticket
     * @param  array<string, string>  $properties
     * @param  list<DecodedTicketLine>  $lines
     */
    public function __construct(
        public readonly string $id,
        public readonly int $type,
        public readonly int $number,
        public readonly ?CarbonImmutable $date,
        public readonly ?string $customer,
        public readonly array $properties,
        public readonly array $lines,
    ) {}

    /** What the till shows as the total, VAT included. */
    public function total(): float
    {
        return round(array_sum(array_map(fn (DecodedTicketLine $line) => $line->gross(), $this->lines)), 2);
    }

    /** The `osm.pin` its lines carry, when this app sent it. */
    public function pinUuid(): ?string
    {
        foreach ($this->lines as $line) {
            if (isset($line->properties[TillPinService::PROP_PIN])) {
                return $line->properties[TillPinService::PROP_PIN];
            }
        }

        return null;
    }
}
