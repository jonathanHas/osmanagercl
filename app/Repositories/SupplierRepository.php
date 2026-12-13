<?php

namespace App\Repositories;

use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierLink;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

class SupplierRepository
{
    /**
     * Get products with their supplier information.
     */
    public function getProductsWithSuppliers(int $perPage = 25): LengthAwarePaginator
    {
        return Product::with(['supplierLink', 'supplier'])
            ->select(['ID', 'CODE', 'NAME', 'PRICESELL'])
            ->paginate($perPage);
    }

    /**
     * Get all products for a specific supplier.
     */
    public function getSupplierProducts(string $supplierId): Collection
    {
        return Product::whereHas('supplierLink', function ($query) use ($supplierId) {
            $query->where('SupplierID', $supplierId);
        })->with('supplierLink')->get();
    }

    /**
     * Update the cost for a product from a supplier.
     */
    public function updateSupplierCost(string $productCode, float $newCost): int
    {
        return SupplierLink::where('Barcode', $productCode)
            ->update(['Cost' => $newCost]);
    }

    /**
     * Get products with low margins (below threshold).
     */
    public function getLowMarginProducts(float $marginThreshold = 20.0): Collection
    {
        return Product::with(['supplierLink'])
            ->whereHas('supplierLink', function ($query) {
                $query->where('Cost', '>', 0);
            })
            ->get()
            ->filter(function ($product) use ($marginThreshold) {
                $cost = $product->supplierLink->Cost;
                $price = $product->PRICESELL;
                $margin = (($price - $cost) / $price) * 100;

                return $margin < $marginThreshold;
            });
    }

    /**
     * Find products without supplier links.
     */
    public function getProductsWithoutSuppliers(int $perPage = 25): LengthAwarePaginator
    {
        return Product::doesntHave('supplierLink')
            ->select(['ID', 'CODE', 'NAME', 'PRICESELL'])
            ->paginate($perPage);
    }

    /**
     * Create or update a supplier link for a product.
     */
    public function upsertSupplierLink(array $data): SupplierLink
    {
        return SupplierLink::updateOrCreate(
            ['Barcode' => $data['Barcode']],
            $data
        );
    }
}
