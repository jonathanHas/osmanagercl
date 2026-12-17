<?php

namespace App\Services\Till;

use App\Models\POS\SharedTicket;
use App\Models\TillPin;
use App\Models\TillStoredTicket;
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
     *     hash: string,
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
            $content = $row->CONTENT === null ? null : (string) $row->CONTENT;

            $tickets[] = $this->describe((string) $row->ID, (string) $row->NAME, (int) $row->PICKUPID, $content) + [
                // The row's id is ours when we sent it; a till keeps the id when it pins it again.
                'pin' => $pins->get((string) $row->ID),
            ];
        }

        usort($tickets, fn (array $a, array $b) => [$b['readable'], $b['pinned_at']?->getTimestamp() ?? 0, $a['name']]
            <=> [$a['readable'], $a['pinned_at']?->getTimestamp() ?? 0, $b['name']]);

        return $tickets;
    }

    /**
     * The tickets taken off the till and kept here, most recently taken first,
     * read from the kept bytes in the same shape as all(), each with its record
     * under `stored`.
     *
     * @return list<array<string, mixed>>
     */
    public function kept(): array
    {
        return TillStoredTicket::query()
            ->kept()
            ->with('storer')
            ->latest('stored_at')
            ->latest('id')
            ->get()
            ->map(fn (TillStoredTicket $stored) => $this->describe(
                $stored->ticket_id,
                $stored->name,
                $stored->pickup_id,
                $stored->bytes() ?: null,
            ) + ['stored' => $stored])
            ->all();
    }

    /**
     * One ticket as a screen shows it. `hash` identifies these exact bytes, so
     * an action taken from the screen can refuse if the till has changed them.
     *
     * @return array{id: string, name: string, pickup: int, hash: string, readable: bool, pinned_at: ?CarbonImmutable, customer: ?string, lines: list<array{name: string, quantity: float, price: float, value: float, has_product: bool}>, total: ?float}
     */
    private function describe(string $id, string $name, int $pickup, ?string $content): array
    {
        $decoded = null;

        try {
            $decoded = $content === null ? null : $this->decoder->decode($content);
        } catch (TicketDecodeException) {
            // Listed by name; nothing else is known about it.
        }

        return [
            'id' => $id,
            'name' => $name,
            'pickup' => $pickup,
            'hash' => TillPinService::contentHash($content),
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
        ];
    }
}
