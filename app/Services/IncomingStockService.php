<?php

namespace App\Services;

use App\Models\Delivery;
use App\Models\DeliveryItem;

/**
 * Stock that is on its way: quantities on delivery dockets (/deliveries) that
 * Receiving has not completed yet.
 *
 * A docket counts while it is `draft` or `receiving` and its arrival day
 * (`expected_date`, typed at upload; else the docket date) is inside the
 * window (`deliveries.incoming_window_days`). The window is what drops dockets
 * nobody completes through Receiving: those stay `draft` for ever. Read-only; see docs/deliveries/README.md.
 */
class IncomingStockService
{
    /**
     * Incoming quantities for the given products, keyed by product id.
     * Products with nothing incoming are left out.
     *
     * @param  array<int, string>  $productIds
     * @return array<string, array{units: float, dockets: array<int, array{id: int, delivery_number: ?string, delivery_date: ?string, expected_date: ?string, supplier: ?string, units: float}>}>
     */
    public function forProducts(array $productIds): array
    {
        $productIds = array_values(array_unique(array_filter($productIds)));

        if ($productIds === []) {
            return [];
        }

        $deliveries = Delivery::active()
            ->whereRaw('DATE(COALESCE(expected_date, delivery_date)) >= ?', [now()->subDays($this->windowDays())->toDateString()])
            ->orderByRaw('COALESCE(expected_date, delivery_date)')
            ->orderBy('id')
            ->with([
                'supplier',
                'items' => fn ($query) => $query->whereIn('product_id', $productIds),
            ])
            ->whereHas('items', fn ($query) => $query->whereIn('product_id', $productIds))
            ->get();

        $incoming = [];

        foreach ($deliveries as $delivery) {
            $perProduct = [];
            foreach ($delivery->items as $item) {
                $units = $this->outstandingUnits($item);
                if ($units > 0) {
                    $perProduct[$item->product_id] = ($perProduct[$item->product_id] ?? 0) + $units;
                }
            }

            foreach ($perProduct as $productId => $units) {
                $incoming[$productId] ??= ['units' => 0.0, 'dockets' => []];
                $incoming[$productId]['units'] += $units;
                $incoming[$productId]['dockets'][] = [
                    'id' => $delivery->id,
                    'delivery_number' => $delivery->delivery_number,
                    'delivery_date' => $delivery->delivery_date?->toDateString(),
                    'expected_date' => $delivery->expected_date?->toDateString(),
                    'supplier' => $delivery->supplier?->Supplier,
                    'units' => round($units, 3),
                ];
            }
        }

        foreach ($incoming as &$entry) {
            $entry['units'] = round($entry['units'], 3);
        }

        return $incoming;
    }

    public function windowDays(): int
    {
        return max(1, (int) config('deliveries.incoming_window_days', 10));
    }

    /**
     * What the supplier says it sent on this line, less anything Receiving has
     * already written back. The same quantity ReceivingService sends to
     * Receiving: delivered, not ordered, so a line the supplier was out of
     * counts as nothing. Weighed lines are in their weight unit.
     */
    private function outstandingUnits(DeliveryItem $item): float
    {
        $sent = $item->is_weight_based && (float) $item->total_weight > 0
            ? (float) $item->total_weight
            : (float) ($item->invoice_delivered_quantity ?? $item->ordered_quantity ?? 0);

        return max(0.0, $sent - (float) $item->total_received_units);
    }
}
