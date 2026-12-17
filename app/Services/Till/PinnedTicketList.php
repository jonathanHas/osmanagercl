<?php

namespace App\Services\Till;

use App\Models\POS\SharedTicket;
use App\Models\TillPin;
use Carbon\CarbonImmutable;

/**
 * Everything on the till's pinned list: the tickets this app sent and the
 * ones pinned at a till, with what each holds where it can be read.
 *
 * Read only. SHAREDTICKETS has no date column: a ticket's age is the date
 * inside its content, so a ticket that cannot be read has no age either and
 * is listed by name alone.
 */
class PinnedTicketList
{
    public function __construct(private SharedTicketDecoder $decoder) {}

    /**
     * Newest first; tickets that cannot be read come last.
     *
     * @return list<array{
     *     id: string,
     *     name: string,
     *     pickup: int,
     *     readable: bool,
     *     pinned_at: ?CarbonImmutable,
     *     customer: ?string,
     *     lines: list<array{name: string, quantity: float, price: float, value: float, has_product: bool}>,
     *     total: ?float,
     *     pin: ?TillPin,
     * }>
     */
    public function all(): array
    {
        $rows = SharedTicket::query()->toBase()->get(['ID', 'NAME', 'CONTENT', 'PICKUPID']);

        if ($rows->isEmpty()) {
            return [];
        }

        $pins = TillPin::query()
            ->with(['request', 'basket', 'pusher'])
            ->whereIn('uuid', $rows->pluck('ID')->all())
            ->get()
            ->keyBy('uuid');

        $tickets = [];

        foreach ($rows as $row) {
            $decoded = null;

            try {
                $decoded = $row->CONTENT === null ? null : $this->decoder->decode((string) $row->CONTENT);
            } catch (TicketDecodeException) {
                // Listed by name; nothing else is known about it.
            }

            $tickets[] = [
                'id' => (string) $row->ID,
                'name' => (string) $row->NAME,
                'pickup' => (int) $row->PICKUPID,
                'readable' => $decoded !== null,
                'pinned_at' => $decoded?->date,
                'customer' => $decoded?->customer,
                'lines' => $decoded === null ? [] : array_map(fn (DecodedTicketLine $line) => [
                    'name' => $line->name,
                    'quantity' => $line->multiply,
                    'price' => round($line->unitGross(), 2),
                    'value' => round($line->gross(), 2),
                    'has_product' => $line->productId !== null,
                ], $decoded->lines),
                'total' => $decoded?->total(),
                // The row's id is ours when we sent it; a till keeps the id when it pins it again.
                'pin' => $pins->get((string) $row->ID),
            ];
        }

        usort($tickets, fn (array $a, array $b) => [$b['readable'], $b['pinned_at']?->getTimestamp() ?? 0, $a['name']]
            <=> [$a['readable'], $a['pinned_at']?->getTimestamp() ?? 0, $b['name']]);

        return $tickets;
    }
}
