<?php

namespace App\Services;

use App\Models\FruitVegGroup;
use App\Models\FruitVegGroupProduct;
use Illuminate\Support\Facades\DB;

/**
 * Hand-made groups of fruit and veg products ("Apples"), totalled on the F&V order
 * review. The one writer of fruit_veg_groups and fruit_veg_group_products.
 *
 * A product is in at most one group, and a group with no products is deleted.
 */
class FruitVegGroupService
{
    /**
     * The group each of these products is in.
     *
     * @param  array<int, string>  $productIds
     * @return array<string, array{id: int, name: string}> keyed by product id; ungrouped products are absent
     */
    public function forProducts(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return FruitVegGroupProduct::with('group')
            ->whereIn('product_id', $productIds)
            ->get()
            ->filter(fn (FruitVegGroupProduct $row) => $row->group !== null)
            ->mapWithKeys(fn (FruitVegGroupProduct $row) => [
                (string) $row->product_id => ['id' => $row->group->id, 'name' => $row->group->name],
            ])
            ->all();
    }

    /**
     * Every grouped product and its group.
     *
     * @return array<string, array{id: int, name: string}>
     */
    public function all(): array
    {
        return $this->forProducts(FruitVegGroupProduct::pluck('product_id')->all());
    }

    /**
     * Put products in the group with this name, creating it if needed. A product
     * already in another group moves.
     *
     * @param  array<int, string>  $productIds
     */
    public function assign(string $name, array $productIds): FruitVegGroup
    {
        $name = trim($name);

        return DB::transaction(function () use ($name, $productIds) {
            $group = FruitVegGroup::firstOrCreate(['name' => $name]);

            foreach (array_unique($productIds) as $productId) {
                FruitVegGroupProduct::updateOrCreate(
                    ['product_id' => (string) $productId],
                    ['fruit_veg_group_id' => $group->id]
                );
            }

            $this->deleteEmptyGroups();

            return $group;
        });
    }

    /**
     * Take products out of whatever group they are in.
     *
     * @param  array<int, string>  $productIds
     */
    public function remove(array $productIds): void
    {
        DB::transaction(function () use ($productIds) {
            FruitVegGroupProduct::whereIn('product_id', $productIds)->delete();
            $this->deleteEmptyGroups();
        });
    }

    public function rename(FruitVegGroup $group, string $name): FruitVegGroup
    {
        $group->update(['name' => trim($name)]);

        return $group;
    }

    /**
     * Delete a group; its products go back to being on their own.
     */
    public function delete(FruitVegGroup $group): void
    {
        DB::transaction(function () use ($group) {
            $group->products()->delete();
            $group->delete();
        });
    }

    private function deleteEmptyGroups(): void
    {
        FruitVegGroup::doesntHave('products')->delete();
    }
}
