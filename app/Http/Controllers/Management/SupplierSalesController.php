<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\StockCurrent;
use App\Models\Stocking;
use App\Models\Supplier;
use App\Services\ProductSearch\ProductSearchService;
use App\Services\SupplierSalesAnalysisService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

/**
 * Supplier Sales: one supplier's products ranked by sales, with a weekly graph
 * and consistency measures per product. See docs/features/supplier-sales-analysis.md.
 */
class SupplierSalesController extends Controller
{
    /** The supplier option that covers every Udea account at once. */
    public const UDEA = 'udea';

    private const PER_PAGE = 50;

    private const SHOW = ['steady', 'all', 'rising', 'falling', 'occasional'];

    private const SORTS = ['units', 'revenue', 'avg', 'steadiness', 'weeks_sold', 'name'];

    public function __construct(
        private SupplierSalesAnalysisService $analysis,
        private ProductSearchService $productSearch
    ) {}

    public function index(Request $request)
    {
        $filters = $request->validate([
            'supplier' => ['nullable', 'string', 'max:50'],
            'weeks' => ['nullable', Rule::in(SupplierSalesAnalysisService::PERIODS)],
            'end' => ['nullable', 'date'],
            'show' => ['nullable', Rule::in(self::SHOW)],
            'category' => ['nullable', 'string', 'max:50'],
            'q' => ['nullable', 'string', 'max:100'],
            'stocked' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(self::SORTS)],
        ]);

        $supplier = $filters['supplier'] ?? self::UDEA;
        $weeks = (int) ($filters['weeks'] ?? 26);
        $show = $filters['show'] ?? 'steady';
        $sort = $filters['sort'] ?? 'units';
        $category = $filters['category'] ?? null;
        $search = trim($filters['q'] ?? '');
        $stockedOnly = (bool) ($filters['stocked'] ?? false);

        $weekEnd = isset($filters['end'])
            ? $this->analysis->weekEndOnOrBefore(Carbon::parse($filters['end']))
            : $this->analysis->defaultWeekEnd();

        $supplierIds = $supplier === self::UDEA
            ? config('suppliers.external_links.udea.supplier_ids', [5, 44, 85])
            : [$supplier];

        $all = $this->analysis->analyse($supplierIds, $weekEnd, $weeks);

        $summary = [
            'products' => $all->count(),
            'steady' => $all->where('steady', true)->count(),
            'units' => $all->sum('total_units'),
            'revenue' => $all->sum('revenue'),
        ];

        $categories = Category::whereIn('ID', $all->pluck('category_id')->unique()->values())
            ->orderBy('NAME')
            ->pluck('NAME', 'ID');

        $rows = match ($show) {
            'steady' => $all->where('steady', true),
            'rising' => $all->where('trend', 'up'),
            'falling' => $all->where('trend', 'down'),
            'occasional' => $all->where('occasional', true),
            default => $all,
        };

        if ($category) {
            $rows = $rows->where('category_id', $category);
        }

        if ($search !== '') {
            $needle = mb_strtolower($search);
            $rows = $rows->filter(fn ($row) => str_contains(mb_strtolower($row['name']), $needle)
                || str_contains((string) $row['code'], $needle)
                || str_contains(mb_strtolower((string) $row['supplier_code']), $needle));
        }

        if ($stockedOnly) {
            $stocked = Stocking::pluck('Barcode')->flip();
            $rows = $rows->filter(fn ($row) => $stocked->has($row['code']));
        }

        $rows = match ($sort) {
            'revenue' => $rows->sortByDesc('revenue'),
            'avg' => $rows->sortByDesc('avg_per_week'),
            'steadiness' => $rows->sortByDesc('steadiness'),
            'weeks_sold' => $rows->sortByDesc(fn ($row) => [$row['weeks_sold_share'], $row['total_units']]),
            'name' => $rows->sortBy(fn ($row) => mb_strtolower($row['name'])),
            default => $rows->sortByDesc('total_units'),
        };

        $page = LengthAwarePaginator::resolveCurrentPage();
        $pageRows = $rows->forPage($page, self::PER_PAGE)->values();

        // Pictures, stock and stocked flags only for the rows on screen. Pictures are
        // resolved as the product search does: till photo first, supplier's picture second.
        $images = $this->productSearch->imageUrlsByCode($pageRows->pluck('code')->all());

        $stock = StockCurrent::whereIn('PRODUCT', $pageRows->pluck('product_id'))
            ->get(['PRODUCT', 'UNITS'])
            ->groupBy('PRODUCT')
            ->map(fn ($lines) => (float) $lines->sum('UNITS'));
        $stockedCodes = Stocking::whereIn('Barcode', $pageRows->pluck('code'))->pluck('Barcode')->flip();

        $buckets = $this->analysis->weekBuckets($weekEnd, $weeks);
        $pageRows = $pageRows->map(function ($row) use ($buckets, $stock, $stockedCodes, $images) {
            $row['weeks'] = array_map(
                fn ($bucket, $units) => $bucket + ['units' => $units],
                $buckets,
                $row['units']
            );
            $row['image_url'] = $images[$row['code']] ?? null;
            $row['stock'] = $stock->get($row['product_id']);
            $row['is_stocked'] = $stockedCodes->has($row['code']);

            return $row;
        });

        $products = new LengthAwarePaginator($pageRows, $rows->count(), self::PER_PAGE, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);

        return view('management.supplier-sales.index', [
            'products' => $products,
            'summary' => $summary,
            'suppliers' => Supplier::orderBy('Supplier')->pluck('Supplier', 'SupplierID'),
            'categories' => $categories,
            'supplier' => $supplier,
            'weeks' => $weeks,
            'weekEnd' => $weekEnd,
            'weekStart' => Carbon::parse($buckets[0]['week_start']),
            'show' => $show,
            'sort' => $sort,
            'category' => $category,
            'search' => $search,
            'stockedOnly' => $stockedOnly,
            'periods' => SupplierSalesAnalysisService::PERIODS,
        ]);
    }
}
