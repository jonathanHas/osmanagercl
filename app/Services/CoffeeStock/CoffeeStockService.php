<?php

namespace App\Services\CoffeeStock;

use App\Models\CoffeeStockMovement;
use App\Models\CoffeeStockProduct;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Models\StockCheck;
use App\Models\StockCurrent;
use App\Models\User;
use App\Services\Shop\ProductImageUrls;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Collection;

/**
 * Coffee stock: products the coffee bar takes off the shop's shelves.
 *
 * The one writer of `coffee_stock_movements`. Taking stock lowers the till's
 * STOCKCURRENT at once and records a movement; undoing puts the stock back and
 * marks the movement undone. The movements are what order graphs show as coffee
 * use (SalesRepository adds them to the Coffee department figures), so nothing
 * here goes through a till ticket.
 */
class CoffeeStockService
{
    public function __construct(private ProductImageUrls $images) {}

    /**
     * Taps on the same product by the same person this soon after their last one
     * add to that entry instead of making a new line (six taps for six bottles).
     */
    public const MERGE_SECONDS = 30;

    /** The source written to stock_adjustments when a count is corrected here. */
    public const ADJUSTMENT_SOURCE = 'coffee-stock';

    /**
     * Everything the screen shows: each listed product with its till stock, what
     * was taken today and in the last seven days and when it was last counted,
     * and today's movements, newest first.
     *
     * @return array{products: array<int, array<string, mixed>>, log: array<int, array<string, mixed>>, total_today: float}
     */
    public function state(): array
    {
        $listed = CoffeeStockProduct::orderBy('id')->get();
        $ids = $listed->pluck('product_id')->all();

        $products = Product::with('stockCurrent')->whereIn('ID', $ids)->get()->keyBy('ID');

        $today = Carbon::today();
        $weekStart = $today->copy()->subDays(6);

        $recent = CoffeeStockMovement::standing()
            ->whereIn('product_id', $ids)
            ->where('taken_at', '>=', $weekStart)
            ->get();

        $counted = $this->lastCounted($ids);
        $images = $this->imageUrls($products->pluck('CODE')->all());

        $rows = [];
        foreach ($listed as $entry) {
            $product = $products->get($entry->product_id);
            if (! $product) {
                // Deleted at the till since it was listed: nothing to take or count.
                continue;
            }

            $own = $recent->where('product_id', $entry->product_id);
            $rows[] = [
                'id' => (string) $product->ID,
                'code' => (string) $product->CODE,
                'name' => (string) $product->NAME,
                'stock' => round((float) $product->getCurrentStock(), 3),
                'today' => round((float) $own->filter(fn ($m) => $m->taken_at->gte($today))->sum('quantity'), 3),
                'week' => round((float) $own->sum('quantity'), 3),
                'image_url' => $images[(string) $product->CODE] ?? null,
                'counted' => $this->countedLabel($counted[$entry->product_id] ?? null, $today),
            ];
        }

        usort($rows, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        $log = CoffeeStockMovement::standing()
            ->with('user')
            ->where('taken_at', '>=', $today)
            ->orderByDesc('taken_at')
            ->orderByDesc('id')
            ->get();

        return [
            'products' => $rows,
            'log' => $log->map(fn (CoffeeStockMovement $m) => [
                'id' => $m->id,
                'name' => $m->product_name,
                'quantity' => $m->quantity,
                'time' => $m->taken_at->format('H:i'),
                'who' => $m->user ? strtok((string) $m->user->name, ' ') : 'Unknown',
            ])->all(),
            'total_today' => round((float) $log->sum('quantity'), 3),
        ];
    }

    /**
     * Take stock for the coffee bar: lowers the till stock and records it.
     * The product must be on the coffee list. A take within MERGE_SECONDS of the
     * same person's last one for that product is added to that entry.
     */
    public function take(string $productId, float $quantity, ?User $user): CoffeeStockMovement
    {
        if ($quantity <= 0) {
            throw new DomainException('The amount must be more than zero.');
        }

        $product = $this->listedProduct($productId);

        $this->changeStock($product->ID, -$quantity);

        // Measured from the last tap (updated_at), so a run of taps stays one entry.
        $recent = CoffeeStockMovement::standing()
            ->where('product_id', $product->ID)
            ->where('user_id', $user?->id)
            ->where('taken_at', '>=', Carbon::today())
            ->where('updated_at', '>=', Carbon::now()->subSeconds(self::MERGE_SECONDS))
            ->latest('id')
            ->first();

        if ($recent) {
            $recent->increment('quantity', $quantity);

            return $recent->refresh();
        }

        return CoffeeStockMovement::create([
            'product_id' => $product->ID,
            'product_code' => $product->CODE,
            'product_name' => $product->NAME,
            'quantity' => $quantity,
            'user_id' => $user?->id,
            'taken_at' => Carbon::now(),
        ]);
    }

    /** The listed product a scanned or typed code belongs to. */
    public function takeByCode(string $code, float $quantity, ?User $user): CoffeeStockMovement
    {
        $product = Product::where('CODE', trim($code))->first();

        if (! $product) {
            throw new DomainException("No product for {$code}.");
        }

        return $this->take((string) $product->ID, $quantity, $user);
    }

    /**
     * Undo a movement made today: the stock goes back and the movement is kept,
     * marked undone. An older one is corrected with a count instead, because the
     * shelf has moved on since.
     */
    public function undo(CoffeeStockMovement $movement, ?User $user): void
    {
        if ($movement->undone_at !== null) {
            throw new DomainException('That was already undone.');
        }

        if ($movement->taken_at->lt(Carbon::today())) {
            throw new DomainException('Only today\'s entries can be undone. Fix the count instead.');
        }

        // Claim it first, so two taps cannot both put the stock back.
        $claimed = CoffeeStockMovement::whereKey($movement->id)
            ->whereNull('undone_at')
            ->update(['undone_at' => Carbon::now(), 'undone_by' => $user?->id]);

        if ($claimed === 0) {
            throw new DomainException('That was already undone.');
        }

        $this->changeStock($movement->product_id, $movement->quantity);
    }

    /**
     * Set a listed product's till stock to what was counted on the shelf, with an
     * audit row in stock_adjustments. Returns the stock before the change.
     */
    public function setCount(string $productId, float $count, ?User $user): float
    {
        $product = $this->listedProduct($productId);
        $old = (float) $product->getCurrentStock();

        StockCurrent::updateOrCreate(
            ['PRODUCT' => $product->ID],
            ['UNITS' => $count, 'LOCATION' => '0', 'ATTRIBUTESETINSTANCE_ID' => null]
        );

        // Logged even when the figure is unchanged: it records that it was counted.
        StockAdjustment::create([
            'barcode' => $product->CODE,
            'product_id' => $product->ID,
            'old_stock' => $old,
            'new_stock' => $count,
            'adjustment' => $count - $old,
            'user_id' => $user?->id,
            'source' => self::ADJUSTMENT_SOURCE,
        ]);

        return $old;
    }

    /** Put a till product on the coffee list, by its code. */
    public function addProduct(string $code, ?User $user): CoffeeStockProduct
    {
        $product = Product::where('CODE', trim($code))->first();

        if (! $product) {
            throw new DomainException("No product for {$code}.");
        }

        return CoffeeStockProduct::firstOrCreate(
            ['product_id' => $product->ID],
            ['added_by' => $user?->id]
        );
    }

    /** Take a product off the list. Its movements stay, so past graphs do not change. */
    public function removeProduct(string $productId): void
    {
        CoffeeStockProduct::where('product_id', $productId)->delete();
    }

    /**
     * Units taken per product per day, for the order graphs.
     *
     * @param  array<int, string>  $productIds
     * @return Collection<int, object{product_id: string, day: string, units: float}>
     */
    public function dailyUnits(array $productIds, Carbon $start, Carbon $end): Collection
    {
        if (empty($productIds)) {
            return collect();
        }

        // Summed in PHP, not SQL: the date functions differ between MySQL and the
        // SQLite the tests run on, and a listed product has a handful of rows a day.
        return CoffeeStockMovement::standing()
            ->whereIn('product_id', $productIds)
            ->whereBetween('taken_at', [$start, $end])
            ->get(['product_id', 'quantity', 'taken_at'])
            ->groupBy(fn (CoffeeStockMovement $m) => $m->product_id.'|'.$m->taken_at->format('Y-m-d'))
            ->map(function (Collection $group, string $key) {
                [$productId, $day] = explode('|', $key);

                return (object) ['product_id' => $productId, 'day' => $day, 'units' => round((float) $group->sum('quantity'), 3)];
            })
            ->values();
    }

    /**
     * Picture urls by product code. A picture is decoration: if they cannot be
     * worked out, the screen still loads, with placeholders.
     *
     * @param  array<int, string>  $codes
     * @return array<string, string|null>
     */
    private function imageUrls(array $codes): array
    {
        try {
            return $this->images->byCode($codes);
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    private function listedProduct(string $productId): Product
    {
        if (! CoffeeStockProduct::where('product_id', $productId)->exists()) {
            throw new DomainException('That product is not on the coffee stock list.');
        }

        $product = Product::with('stockCurrent')->where('ID', $productId)->first();

        if (! $product) {
            throw new DomainException('That product is no longer on the till.');
        }

        return $product;
    }

    /**
     * Move the till stock by a signed amount in one statement, so a sale rung up
     * at the same moment is not overwritten. A product with no stock row gets one.
     */
    private function changeStock(string $productId, float $by): void
    {
        $affected = StockCurrent::where('PRODUCT', $productId)->increment('UNITS', $by);

        if ($affected === 0) {
            // Every POS stock row is at location '0'; LOCATION is part of the key.
            StockCurrent::create([
                'PRODUCT' => $productId,
                'UNITS' => $by,
                'LOCATION' => '0',
                'ATTRIBUTESETINSTANCE_ID' => null,
            ]);
        }
    }

    /**
     * When each product's stock was last set or confirmed by a person: the latest
     * of a stock adjustment (stock scan, here) and a stock review check.
     *
     * @param  array<int, string>  $productIds
     * @return array<string, Carbon>
     */
    private function lastCounted(array $productIds): array
    {
        $latest = [];

        foreach ([StockAdjustment::class, StockCheck::class] as $model) {
            $rows = $model::whereIn('product_id', $productIds)
                ->selectRaw('product_id, MAX(created_at) as counted_at')
                ->groupBy('product_id')
                ->get();

            foreach ($rows as $row) {
                $at = Carbon::parse($row->counted_at);
                if (! isset($latest[$row->product_id]) || $at->gt($latest[$row->product_id])) {
                    $latest[$row->product_id] = $at;
                }
            }
        }

        return $latest;
    }

    private function countedLabel(?Carbon $at, Carbon $today): string
    {
        if (! $at) {
            return 'Never counted';
        }

        $days = (int) $at->copy()->startOfDay()->diffInDays($today);

        return match (true) {
            $days <= 0 => 'Counted today',
            $days === 1 => 'Counted yesterday',
            $days < 14 => "Counted {$days} days ago",
            default => 'Counted '.intdiv($days, 7).' weeks ago',
        };
    }
}
