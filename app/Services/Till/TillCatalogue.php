<?php

namespace App\Services\Till;

use App\Models\Category;
use App\Models\PosUnit;
use App\Models\Product;
use App\Models\VegDetails;
use Illuminate\Support\Collection;

/**
 * The till's own button screen, by the till's own rules (uniCenta 3.91.3,
 * DataLogicSales): the root buttons are the categories with no parent and
 * CATSHOWNAME on, by name; under a category come all its children, by name;
 * a product has a button when it has a PRODUCTS_CAT row, in CATORDER then
 * name. One difference: a category with no till product in it or beneath it
 * is left out, where the till shows an empty button.
 *
 * Read only, and never reads an IMAGE blob: pictures are the caller's, by URL.
 */
class TillCatalogue
{
    private const KG = 'kg';

    public function __construct(private TillTicketBuilder $builder) {}

    /**
     * The whole category tree the till can reach, roots first. 96 categories
     * at most, so it is read in one go and a screen walks it without asking
     * again.
     *
     * @return list<array{id: string, name: string, has_image: bool, products: int, children: list<array>}>
     */
    public function categories(): array
    {
        $own = Product::query()
            ->join('PRODUCTS_CAT', 'PRODUCTS_CAT.PRODUCT', '=', 'PRODUCTS.ID')
            ->whereNotNull('PRODUCTS.CATEGORY')
            ->groupBy('PRODUCTS.CATEGORY')
            ->selectRaw('PRODUCTS.CATEGORY as category, COUNT(*) as products')
            ->toBase()
            ->pluck('products', 'category');

        $categories = Category::query()
            ->selectRaw('ID, NAME, PARENTID, CATSHOWNAME, CASE WHEN IMAGE IS NULL THEN 0 ELSE 1 END as has_image')
            ->orderBy('NAME')
            ->toBase()
            ->get();

        $children = $categories->groupBy(fn ($category) => (string) ($category->PARENTID ?? ''));

        $branch = function (object $category, int $depth) use (&$branch, $children, $own): ?array {
            $below = $depth >= 8 ? [] : array_values(array_filter(array_map(
                fn (object $child) => $branch($child, $depth + 1),
                ($children[(string) $category->ID] ?? collect())->all(),
            )));
            $products = (int) ($own[$category->ID] ?? 0);

            if ($products === 0 && $below === []) {
                return null;
            }

            return [
                'id' => (string) $category->ID,
                'name' => trim((string) $category->NAME),
                'has_image' => (bool) $category->has_image,
                'products' => $products,
                'children' => $below,
            ];
        };

        return array_values(array_filter(array_map(
            fn (object $root) => (int) $root->CATSHOWNAME !== 0 ? $branch($root, 0) : null,
            ($children[''] ?? collect())->all(),
        )));
    }

    /**
     * The product buttons of one category, in the till's order.
     *
     * @return list<array{code: string, name: string, price: float, by_weight: bool}>
     */
    public function products(string $categoryId): array
    {
        $products = Product::query()
            ->join('PRODUCTS_CAT', 'PRODUCTS_CAT.PRODUCT', '=', 'PRODUCTS.ID')
            ->where('PRODUCTS.CATEGORY', $categoryId)
            ->orderBy('PRODUCTS_CAT.CATORDER')
            ->orderBy('PRODUCTS.NAME')
            ->get(['PRODUCTS.ID', 'PRODUCTS.CODE', 'PRODUCTS.NAME', 'PRODUCTS.DISPLAY', 'PRODUCTS.PRICESELL', 'PRODUCTS.TAXCAT', 'PRODUCTS.CATEGORY']);

        $taxes = $this->builder->taxes();
        $weighed = $this->weighedCodes($products);

        return $products->map(fn (Product $product) => [
            'code' => (string) $product->CODE,
            'name' => (string) $product->NAME,
            'price' => $this->gross($product, $taxes),
            'by_weight' => isset($weighed[(string) $product->CODE]),
        ])->values()->all();
    }

    /** The price on the product's button: its till price with VAT. */
    public function price(Product $product): float
    {
        return $this->gross($product, $this->builder->taxes());
    }

    /** @param  array<string, TillTax>  $taxes */
    private function gross(Product $product, array $taxes): float
    {
        return round((float) $product->getRawOriginal('PRICESELL') * (1 + ($taxes[(string) $product->TAXCAT]->rate ?? 0.0)), 2);
    }

    /** Is this product asked for as a weight? See config/till.php. */
    public function isWeighed(Product $product): bool
    {
        return isset($this->weighedCodes(collect([$product]))[(string) $product->CODE]);
    }

    /**
     * @param  Collection<int, Product>  $products  with CODE and CATEGORY
     * @return array<string, true> by product code
     */
    private function weighedCodes(Collection $products): array
    {
        $categories = array_flip(config('till.weighed_categories', []));
        $out = [];

        foreach ($products as $product) {
            if (isset($categories[(string) $product->CATEGORY])) {
                $out[(string) $product->CODE] = true;
            }
        }

        $codes = $products->pluck('CODE')->map(fn ($code) => (string) $code)->all();

        if ($codes === []) {
            return $out;
        }

        $kg = PosUnit::query()->where('units', self::KG)->value('ID');

        if ($kg === null) {
            return $out;
        }

        foreach (VegDetails::query()->whereIn('product', $codes)->where('unitId', $kg)->pluck('product') as $code) {
            $out[(string) $code] = true;
        }

        return $out;
    }
}
