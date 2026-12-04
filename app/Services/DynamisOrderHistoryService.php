<?php

namespace App\Services;

use App\Models\DeliveryItem;
use App\Models\DynamisPricingLine;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * What was bought from Dynamis, per till product, read from the imported invoice
 * dockets (every Dynamis invoice becomes a docket; its lines are linked to till
 * products by Dynamis code). Shown on the F&V order review so whoever is ordering
 * can see when a product was last on a Dynamis invoice and how much came.
 * See docs/features/dynamis-pricing.md.
 */
class DynamisOrderHistoryService
{
    /**
     * @param  array<int, string>  $productIds  POS product IDs on the order review
     * @param  array<int, string>  $weekKeys  ISO year-week keys (`oW`) in the order the charts use
     * @return array<string, array{last: array<string, mixed>, weeks: array<int, array{units: ?float, text: string}|null>}>
     */
    public function forProducts(array $productIds, array $weekKeys): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $productIds), fn ($id) => $id !== '')));
        if ($ids === []) {
            return [];
        }

        $wanted = array_flip($ids);
        $rows = $this->rows($ids);

        // product => docket => facts, dockets newest first (the query is sorted that way).
        $dockets = [];
        foreach ($rows as $row) {
            $pid = (string) ($row->product_id ?: $row->link_product_id);
            if (! isset($wanted[$pid])) {
                continue;
            }

            $docket = &$dockets[$pid][$row->delivery_id];
            if ($docket === null) {
                $import = is_string($row->import_data) ? json_decode($row->import_data, true) : (array) $row->import_data;
                $docket = [
                    'date' => Carbon::parse($row->delivery_date)->startOfDay(),
                    'delivery_id' => (int) $row->delivery_id,
                    'delivery_number' => $row->delivery_number,
                    'invoice_number' => $import['dynamis']['invoice_number'] ?? null,
                    'has_pricing' => false,
                    'units' => 0.0,
                    'texts' => [],
                    'unit_cost' => null,
                ];
            }

            [$units, $text] = $this->lineUnits($row);
            $docket['has_pricing'] = $docket['has_pricing'] || $row->line_id !== null;
            $docket['units'] = ($docket['units'] === null || $units === null) ? null : $docket['units'] + $units;
            $docket['texts'][] = $text;
            $docket['unit_cost'] ??= $row->unit_cost !== null ? (float) $row->unit_cost : null;
            unset($docket);
        }

        $today = now()->startOfDay();
        $result = [];
        foreach ($dockets as $pid => $byDocket) {
            $list = array_values($byDocket);
            $last = $list[0];
            $daysAgo = max(0, (int) round($last['date']->diffInDays($today, false)));

            $weeks = [];
            foreach ($list as $docket) {
                $key = $docket['date']->format('oW');
                $week = &$weeks[$key];
                if ($week === null) {
                    $week = ['units' => 0.0, 'texts' => []];
                }
                $week['units'] = ($week['units'] === null || $docket['units'] === null) ? null : $week['units'] + $docket['units'];
                $week['texts'][] = implode(' + ', $docket['texts']);
                unset($week);
            }

            $result[$pid] = [
                'last' => [
                    'date' => $last['date'],
                    'days_ago' => $daysAgo,
                    'weeks_ago' => intdiv($daysAgo, 7),
                    'ago' => self::ago($daysAgo),
                    'invoice_number' => $last['invoice_number'],
                    'delivery_id' => $last['delivery_id'],
                    'delivery_number' => $last['delivery_number'],
                    'has_pricing' => $last['has_pricing'],
                    'units' => $last['units'] === null ? null : round($last['units'], 3),
                    'text' => implode(' + ', $last['texts']),
                    'unit_cost' => $last['unit_cost'],
                ],
                'weeks' => array_map(function (string $key) use ($weeks) {
                    if (! isset($weeks[$key])) {
                        return null;
                    }

                    return [
                        'units' => $weeks[$key]['units'] === null ? null : round($weeks[$key]['units'], 3),
                        'text' => implode(' + ', $weeks[$key]['texts']),
                    ];
                }, array_values($weekKeys)),
            ];
        }

        return $result;
    }

    /** "today", "3 days ago", "last week", "4 weeks ago". */
    public static function ago(int $daysAgo): string
    {
        return match (true) {
            $daysAgo === 0 => 'today',
            $daysAgo === 1 => 'yesterday',
            $daysAgo < 7 => "{$daysAgo} days ago",
            $daysAgo < 14 => 'last week',
            default => intdiv($daysAgo, 7).' weeks ago',
        };
    }

    /**
     * Every Dynamis invoice line for these products, newest docket first. A line
     * counts for a product through its own product_id, or through the remembered
     * link for its Dynamis code (older lines were left unlinked when the code was
     * matched on a later invoice).
     */
    private function rows(array $ids): Collection
    {
        return DeliveryItem::query()
            ->join('deliveries', 'deliveries.id', '=', 'delivery_items.delivery_id')
            ->leftJoin('dynamis_pricing_lines as dpl', 'dpl.delivery_item_id', '=', 'delivery_items.id')
            ->leftJoin('dynamis_product_links as link', 'link.dynamis_code', '=', 'delivery_items.supplier_code')
            ->where('deliveries.supplier_id', DynamisPricingService::SUPPLIER_ID)
            ->where('deliveries.status', '!=', 'cancelled')
            ->where(function ($q) use ($ids) {
                $q->whereIn('delivery_items.product_id', $ids)
                    ->orWhereIn('link.pos_product_id', $ids);
            })
            ->orderByDesc('deliveries.delivery_date')
            ->orderByDesc('deliveries.id')
            ->orderBy('delivery_items.id')
            ->toBase()
            ->get([
                'delivery_items.product_id',
                'delivery_items.ordered_quantity',
                'delivery_items.is_weight_based',
                'delivery_items.total_weight',
                'delivery_items.unit_cost',
                'deliveries.id as delivery_id',
                'deliveries.delivery_date',
                'deliveries.delivery_number',
                'deliveries.import_data',
                'dpl.id as line_id',
                'dpl.unit',
                'dpl.packages',
                'dpl.quantity',
                'dpl.pricing_mode',
                'dpl.units_per_box',
                'dpl.kg_per_box',
                'link.pos_product_id as link_product_id',
                'link.pricing_mode as link_mode',
                'link.units_per_box as link_units_per_box',
                'link.kg_per_box as link_kg_per_box',
            ]);
    }

    /**
     * How much one line is in the units the till sells (kg for a per-kg product,
     * pieces for one sold each), or null when that is not known, plus a short text.
     *
     * @return array{0: ?float, 1: string}
     */
    private function lineUnits(object $row): array
    {
        if ($row->line_id === null) {
            // An XLSX-imported docket: no pricing line. KG lines keep boxes in
            // ordered_quantity and kilos in total_weight; the rest are pieces.
            $qty = (float) $row->ordered_quantity;
            if ($row->is_weight_based && $row->total_weight !== null) {
                $kg = (float) $row->total_weight;

                return [$kg, self::boxes($qty).' · '.self::num($kg).' kg'];
            }

            return [$qty, self::num($qty).' pcs'];
        }

        $packages = max(1, (int) $row->packages);
        $quantity = (float) $row->quantity;
        $mode = $row->pricing_mode ?? $row->link_mode;
        $mode = $mode === DynamisPricingLine::MODE_SKIP ? null : $mode;

        switch ($row->unit) {
            case 'KG':
                return [$quantity, self::boxes($packages).' · '.self::num($quantity).' kg'];
            case 'PCE':
                return [$quantity, self::num($quantity).' pcs'];
            default: // COL, a box
                $text = self::boxes($packages);
                if ($mode === DynamisPricingLine::MODE_PER_KG) {
                    $kgPerBox = $row->kg_per_box ?? $row->link_kg_per_box;
                    if ($kgPerBox !== null && (float) $kgPerBox > 0) {
                        $kg = $packages * (float) $kgPerBox;

                        return [$kg, $text.' · '.self::num($kg).' kg'];
                    }
                } elseif ($mode === DynamisPricingLine::MODE_EACH) {
                    $perBox = $row->units_per_box ?? $row->link_units_per_box;
                    if ($perBox !== null && (float) $perBox > 0) {
                        $pcs = $packages * (float) $perBox;

                        return [$pcs, $text.' · '.self::num($pcs).' pcs'];
                    }
                }

                return [null, $text];
        }
    }

    private static function boxes(float|int $n): string
    {
        return self::num((float) $n).((float) $n === 1.0 ? ' box' : ' boxes');
    }

    private static function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}
