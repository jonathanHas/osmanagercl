<?php

namespace App\Http\Controllers;

use App\Http\Requests\SalesRangeRequest;
use App\Models\Delivery;
use App\Models\OrderItem;
use App\Models\OrderSession;
use App\Models\Product;
use App\Models\SalesDailySummary;
use App\Models\StockCurrent;
use App\Models\Supplier;
use App\Models\SupplierLink;
use App\Repositories\ProductRepository;
use App\Repositories\SalesRepository;
use App\Services\ChristmasSalesService;
use App\Services\OrderService;
use App\Services\SalesDataSyncService;
use App\Services\SalesRangeService;
use App\Services\SupplierService;
use App\Support\SpecialOrderCategories;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderController extends Controller
{
    protected OrderService $orderService;

    protected SalesDataSyncService $salesDataSyncService;

    protected SupplierService $supplierService;

    protected ProductRepository $productRepository;

    protected SalesRepository $salesRepository;

    public function __construct(OrderService $orderService, SalesDataSyncService $salesDataSyncService, SupplierService $supplierService, ProductRepository $productRepository, SalesRepository $salesRepository)
    {
        $this->orderService = $orderService;
        $this->salesDataSyncService = $salesDataSyncService;
        $this->supplierService = $supplierService;
        $this->productRepository = $productRepository;
        $this->salesRepository = $salesRepository;
    }

    /**
     * Display a listing of order sessions.
     */
    public function index(Request $request): View
    {
        $selectedSupplierId = $request->input('supplier_id');

        $query = OrderSession::with(['supplier', 'user'])
            ->orderBy('created_at', 'desc');

        if ($selectedSupplierId !== null && $selectedSupplierId !== '') {
            $query->where('supplier_id', $selectedSupplierId);
        }

        $orders = $query->paginate(20)->withQueryString();

        $supplierIdsWithOrders = OrderSession::query()
            ->select('supplier_id')
            ->distinct()
            ->pluck('supplier_id');

        $availableSuppliers = Supplier::whereIn('SupplierID', $supplierIdsWithOrders)
            ->orderBy('Supplier')
            ->get();

        return view('orders.index', compact('orders', 'availableSuppliers', 'selectedSupplierId'));
    }

    /**
     * Show the form for creating a new order.
     */
    public function create(): View
    {
        $suppliers = Supplier::orderBy('Supplier')->get();

        $specialCategoryGroups = SpecialOrderCategories::mapSuppliers($suppliers);

        // Late deliveries ticked "Include in Orders": the next order for their supplier
        // counts them as incoming stock and then unticks them.
        $incomingDeliveries = Delivery::includedInOrderStock()
            ->active()
            ->orderBy('delivery_date')
            ->get(['id', 'delivery_number', 'supplier_id', 'delivery_date'])
            ->groupBy(fn (Delivery $delivery) => (string) $delivery->supplier_id);

        return view('orders.create', compact('suppliers', 'specialCategoryGroups', 'incomingDeliveries'));
    }

    /**
     * Generate a new order session with suggestions.
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'supplier_id' => 'required|exists:App\Models\Supplier,SupplierID',
            'order_date' => 'required|date|after_or_equal:today',
            'coverage_end_date' => 'required|date',
            'sales_history_weeks' => 'nullable|integer|min:1|max:26',
            'category_overrides' => 'nullable|array',
            'category_overrides.*.coverage_end_date' => 'nullable|date|after_or_equal:order_date',
            'christmas_comparison_enabled' => 'nullable|boolean',
            'christmas_start_date' => 'nullable|required_if:christmas_comparison_enabled,true|date',
            'christmas_end_date' => 'nullable|required_if:christmas_comparison_enabled,true|date|after_or_equal:christmas_start_date',
            'comparison_years' => 'nullable|array',
            'comparison_years.*' => 'integer|min:2020|max:'.date('Y'),
        ]);

        // Extend timeout for large order generation (300-500 products with Christmas data)
        // This is a temporary fix while we implement bulk pre-fetching optimization
        set_time_limit(300);

        $orderDate = Carbon::parse($request->order_date);
        $coverageEndDate = Carbon::parse($request->coverage_end_date);

        if ($coverageEndDate->lessThan($orderDate)) {
            return back()
                ->withErrors(['coverage_end_date' => 'Coverage end must be on or after the delivery date.'])
                ->withInput();
        }

        $specialGroups = SpecialOrderCategories::forSupplier((string) $request->supplier_id);
        $rawOverrides = $request->input('category_overrides', []);
        $categoryOverrides = $this->normaliseCategoryOverrides($rawOverrides, $specialGroups, $orderDate);

        $coverageDays = $orderDate->diffInDays($coverageEndDate) + 1;
        $salesHistoryWeeks = (int) $request->input('sales_history_weeks', 8);

        // Handle Christmas comparison parameters
        $christmasEnabled = $request->boolean('christmas_comparison_enabled', false);
        $christmasConfig = null;

        if ($christmasEnabled && $request->filled(['christmas_start_date', 'christmas_end_date', 'comparison_years'])) {
            $christmasConfig = [
                'comparison_years' => array_map('intval', $request->input('comparison_years', [])),
                'date_range' => [
                    'start' => $request->input('christmas_start_date'),
                    'end' => $request->input('christmas_end_date'),
                ],
                'calculation_mode' => 'max', // Always use max mode as per plan
            ];
        }

        try {
            $importLog = $this->salesDataSyncService->ensureDailySummariesAreFresh($salesHistoryWeeks);

            if ($importLog !== null) {
                session()->flash('info', sprintf(
                    'Sales data imported for %s through %s.',
                    optional($importLog->start_date)->format('M j, Y'),
                    optional($importLog->end_date)->format('M j, Y')
                ));
            }
        } catch (\Throwable $exception) {
            Log::warning('Automatic sales import failed prior to order generation', [
                'error' => $exception->getMessage(),
            ]);

            session()->flash('warning', 'We could not refresh sales data automatically; using the most recent import instead.');
        }

        $orderSession = $this->orderService->generateOrderSuggestions(
            $request->supplier_id,
            $orderDate,
            [
                'coverage_days' => $coverageDays,
                'coverage_ends_on' => $coverageEndDate,
                'sales_history_weeks' => $salesHistoryWeeks,
                'category_overrides' => $categoryOverrides,
                'category_groups' => $specialGroups,
                'christmas_comparison_enabled' => $christmasEnabled,
                'christmas_window_config' => $christmasConfig,
            ]
        );

        return redirect()->route('orders.show', $orderSession)
            ->with('success', 'Order suggestions generated successfully.');
    }

    /**
     * Generate a new order session with SSE progress feedback.
     */
    public function storeWithProgress(Request $request): StreamedResponse
    {
        $request->validate([
            'supplier_id' => 'required|exists:App\Models\Supplier,SupplierID',
            'order_date' => 'required|date|after_or_equal:today',
            'coverage_end_date' => 'required|date',
            'sales_history_weeks' => 'nullable|integer|min:1|max:26',
            'category_overrides' => 'nullable|array',
            'category_overrides.*.coverage_end_date' => 'nullable|date|after_or_equal:order_date',
            'christmas_comparison_enabled' => 'nullable|boolean',
            'christmas_start_date' => 'nullable|required_if:christmas_comparison_enabled,true|date',
            'christmas_end_date' => 'nullable|required_if:christmas_comparison_enabled,true|date|after_or_equal:christmas_start_date',
            'comparison_years' => 'nullable|array',
            'comparison_years.*' => 'integer|min:2020|max:'.date('Y'),
        ]);

        return new StreamedResponse(function () use ($request) {
            try {
                set_time_limit(300);

                $orderDate = Carbon::parse($request->order_date);
                $coverageEndDate = Carbon::parse($request->coverage_end_date);

                if ($coverageEndDate->lessThan($orderDate)) {
                    $this->sendStreamEvent('error', message: 'Coverage end must be on or after the delivery date.');

                    return;
                }

                $specialGroups = SpecialOrderCategories::forSupplier((string) $request->supplier_id);
                $rawOverrides = $request->input('category_overrides', []);
                $categoryOverrides = $this->normaliseCategoryOverrides($rawOverrides, $specialGroups, $orderDate);

                $coverageDays = $orderDate->diffInDays($coverageEndDate) + 1;
                $salesHistoryWeeks = (int) $request->input('sales_history_weeks', 8);

                $christmasEnabled = $request->boolean('christmas_comparison_enabled', false);
                $christmasConfig = null;

                if ($christmasEnabled && $request->filled(['christmas_start_date', 'christmas_end_date', 'comparison_years'])) {
                    $christmasConfig = [
                        'comparison_years' => array_map('intval', $request->input('comparison_years', [])),
                        'date_range' => [
                            'start' => $request->input('christmas_start_date'),
                            'end' => $request->input('christmas_end_date'),
                        ],
                        'calculation_mode' => 'max',
                    ];
                }

                $progressCallback = function (string $step, string $message, int $progress) {
                    $this->sendStreamEvent('progress', $step, $message, $progress);
                };

                $this->sendStreamEvent('progress', 'importing_sales', 'Checking sales data freshness...', 5);

                try {
                    $importLog = $this->salesDataSyncService->ensureDailySummariesAreFresh($salesHistoryWeeks, $progressCallback);

                    if ($importLog !== null) {
                        session()->flash('info', sprintf(
                            'Sales data imported for %s through %s.',
                            optional($importLog->start_date)->format('M j, Y'),
                            optional($importLog->end_date)->format('M j, Y')
                        ));
                    }
                } catch (\Throwable $exception) {
                    Log::warning('Automatic sales import failed prior to order generation', [
                        'error' => $exception->getMessage(),
                    ]);
                    session()->flash('warning', 'We could not refresh sales data automatically; using the most recent import instead.');
                }

                $orderSession = $this->orderService->generateOrderSuggestions(
                    $request->supplier_id,
                    $orderDate,
                    [
                        'coverage_days' => $coverageDays,
                        'coverage_ends_on' => $coverageEndDate,
                        'sales_history_weeks' => $salesHistoryWeeks,
                        'category_overrides' => $categoryOverrides,
                        'category_groups' => $specialGroups,
                        'christmas_comparison_enabled' => $christmasEnabled,
                        'christmas_window_config' => $christmasConfig,
                    ],
                    $progressCallback
                );

                $this->sendStreamEvent('complete', redirect_url: route('orders.show', $orderSession), message: 'Order generated successfully!');
            } catch (\Throwable $exception) {
                Log::error('Order generation failed during streaming', [
                    'error' => $exception->getMessage(),
                    'trace' => $exception->getTraceAsString(),
                ]);
                $this->sendStreamEvent('error', message: 'Order generation failed: '.$exception->getMessage());
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Send an SSE event.
     */
    private function sendStreamEvent(string $type, ?string $step = null, ?string $message = null, ?int $progress = null, ?string $redirect_url = null): void
    {
        $data = ['type' => $type];

        if ($step !== null) {
            $data['step'] = $step;
        }
        if ($message !== null) {
            $data['message'] = $message;
        }
        if ($progress !== null) {
            $data['progress'] = $progress;
        }
        if ($redirect_url !== null) {
            $data['redirect_url'] = $redirect_url;
        }

        echo 'data: '.json_encode($data)."\n\n";

        if (ob_get_level()) {
            ob_flush();
        }
        flush();
    }

    /**
     * Display the order review interface.
     */
    public function show(OrderSession $order): View|RedirectResponse
    {
        // If Christmas mode is enabled, redirect to Christmas review page
        if ($order->christmas_comparison_enabled) {
            return redirect()->route('orders.christmas-review', $order);
        }

        $context = $this->prepareOrderSessionContext($order);

        return view('orders.show', [
            'order' => $order,
            'statistics' => $context['statistics'],
            'categoryGroups' => $context['categoryGroups'],
            'supplierService' => $this->supplierService,
        ]);
    }

    /**
     * Compare two order sessions, highlighting products absent from each.
     *
     * Intended for trimming an oversized order: generate a smaller order, then
     * drop the products the smaller order does without.
     */
    public function compare(Request $request): View
    {
        $validated = $request->validate([
            'a' => ['required', 'different:b', 'exists:App\Models\OrderSession,id'],
            'b' => ['required', 'exists:App\Models\OrderSession,id'],
        ]);

        $orderA = OrderSession::with(['supplier', 'user', 'items.product.supplierLinks'])->findOrFail($validated['a']);
        $orderB = OrderSession::with(['supplier', 'user', 'items.product.supplierLinks'])->findOrFail($validated['b']);

        // A session carries a row for every candidate product, most at quantity
        // zero: session #1 holds 1,504 rows but only 353 actual orders. Presence
        // must mean "actually ordered", or the zero rows bury the comparison.
        $itemsA = $this->orderService->orderedItemsByProduct($orderA);
        $itemsB = $this->orderService->orderedItemsByProduct($orderB);

        $rowsFor = fn ($items, $session) => $items
            ->map(fn (OrderItem $item) => $this->compareRow($item, $session))
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        $onlyInA = $rowsFor($itemsA->diffKeys($itemsB), $orderA);
        $onlyInB = $rowsFor($itemsB->diffKeys($itemsA), $orderB);

        // What each order holds over the other, as the difference builder would
        // create it. Routing the preview through the same code as the write keeps
        // the count on the button honest about case rounding.
        $diffAB = $this->orderService->differenceItemsFor($itemsA, $itemsB);
        $diffBA = $this->orderService->differenceItemsFor($itemsB, $itemsA);

        $inBoth = $itemsA->intersectByKeys($itemsB)
            ->map(function (OrderItem $a) use ($itemsB, $orderA, $diffAB) {
                $b = $itemsB[$a->product_id];

                return $this->compareRow($a, $orderA) + [
                    'b' => $b,
                    // final_quantity (units) is the source of truth: case_units is
                    // snapshotted per session and can drift between the two orders.
                    'delta' => (float) $b->final_quantity - (float) $a->final_quantity,
                    'caseUnitsDiffer' => (int) $a->case_units !== (int) $b->case_units,
                    // What A orders over B, case-rounded; null where B orders as
                    // much or more. Pickable on its own from the changed table.
                    'difference' => $diffAB->get($a->product_id),
                ];
            })
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        // Products ordered at an identical quantity are noise against the "what
        // changed / what can be dropped" question, so collapse them out of the way.
        [$changed, $unchanged] = $inBoth->partition(fn ($row) => abs($row['delta']) >= 0.001);

        $summarise = fn ($diff) => [
            'products' => $diff->count(),
            'units' => (float) $diff->sum('final_quantity'),
            'value' => (float) $diff->sum('total_cost'),
        ];

        return view('orders.compare', [
            'orderA' => $orderA,
            'orderB' => $orderB,
            'onlyInA' => $onlyInA,
            'onlyInB' => $onlyInB,
            'changed' => $changed->values(),
            'unchanged' => $unchanged->values(),
            'suppliersDiffer' => $orderA->supplier_id !== $orderB->supplier_id,
            'diffAB' => $summarise($diffAB),
            'diffBA' => $summarise($diffBA),
        ]);
    }

    /**
     * Create a draft order from the shortfall of one compared order against the other.
     *
     * The counterpart to compare(): having seen what the trimmed order does
     * without, order it separately instead of re-keying it by hand.
     */
    public function storeDifference(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'from' => ['required', 'different:to', 'exists:App\Models\OrderSession,id'],
            'to' => ['required', 'exists:App\Models\OrderSession,id'],
            'order_date' => ['required', 'date'],
        ]);

        // Only ordered rows matter, and nothing here needs the POS product data
        // compare() loads for display. Both matter: a session runs to 1,500+ rows,
        // each carrying a multi-KB context_data blob.
        $load = fn (string $id) => OrderSession::with([
            'items' => fn ($query) => $query->where('final_quantity', '>', 0),
        ])->findOrFail($id);

        $from = $load($validated['from']);
        $to = $load($validated['to']);

        // An order session belongs to exactly one supplier, so a cross-supplier
        // difference has no valid supplier to be created under.
        if ($from->supplier_id !== $to->supplier_id) {
            return back()->with('error', 'These orders are for different suppliers. An order belongs to a single supplier, so their difference cannot be ordered as one.');
        }

        $orderSession = $this->orderService->createOrderFromDifference(
            $from,
            $to,
            Carbon::parse($validated['order_date'])
        );

        if ($orderSession === null) {
            return back()->with('error', "Order #{$to->id} already covers every quantity in order #{$from->id} - there is no difference to order.");
        }

        return redirect()->route('orders.show', $orderSession)
            ->with('success', "Draft order #{$orderSession->id} created from the difference between orders #{$from->id} and #{$to->id}.");
    }

    /**
     * Create a draft order from lines picked off the comparison page.
     *
     * Where storeDifference() orders the gap, this orders exactly what the buyer
     * ticked: lines from either order, each at the quantity that order had.
     */
    public function storeSelection(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'a' => ['required', 'different:b', 'exists:App\Models\OrderSession,id'],
            'b' => ['required', 'exists:App\Models\OrderSession,id'],
            'order_date' => ['required', 'date'],
            // items: lines copied at their ordered quantity. differences: lines
            // ordered at what they hold over the other order's line.
            'items' => ['required_without:differences', 'array'],
            'items.*' => ['required', 'integer', 'distinct'],
            'differences' => ['array'],
            'differences.*' => ['required', 'integer', 'distinct'],
        ]);

        $orderA = OrderSession::findOrFail($validated['a']);
        $orderB = OrderSession::findOrFail($validated['b']);

        // An order session belongs to exactly one supplier, so lines from two
        // suppliers' orders cannot become one order.
        if ($orderA->supplier_id !== $orderB->supplier_id) {
            return back()->with('error', 'These orders are for different suppliers. An order belongs to a single supplier, so lines from both cannot be ordered as one.');
        }

        // Only lines of these two orders, and only ordered ones: a session also
        // holds a zero-quantity row for every candidate product.
        $itemIds = $validated['items'] ?? [];
        $differenceIds = $validated['differences'] ?? [];

        $orderedLines = fn () => OrderItem::whereIn('order_session_id', [$orderA->id, $orderB->id])
            ->where('final_quantity', '>', 0);

        $items = $orderedLines()->whereIn('id', $itemIds)->get();
        $differenceSources = $orderedLines()->whereIn('id', $differenceIds)->get();

        if ($items->count() !== count($itemIds) || $differenceSources->count() !== count($differenceIds)) {
            return back()->with('error', 'Some of the picked lines do not belong to these two orders. Nothing was created.');
        }

        $pickedTwice = $items->concat($differenceSources)->groupBy('product_id')->filter(fn ($lines) => $lines->count() > 1);

        if ($pickedTwice->isNotEmpty()) {
            return back()->with('error', 'A product was picked more than once. Pick its quantity from one order, or the difference, but only one of them.');
        }

        // A difference line is what the picked line holds over the other
        // order's line for the same product, rounded as the difference card does.
        $counterparts = $orderedLines()
            ->whereIn('product_id', $differenceSources->pluck('product_id'))
            ->get()
            ->keyBy(fn (OrderItem $item) => $item->order_session_id.'|'.$item->product_id);

        $differenceSpecs = $differenceSources->map(function (OrderItem $source) use ($counterparts, $orderA, $orderB) {
            $otherId = $source->order_session_id === $orderA->id ? $orderB->id : $orderA->id;

            return $this->orderService->differenceSpec($source, $counterparts->get($otherId.'|'.$source->product_id));
        });

        if ($differenceSpecs->contains(null)) {
            return back()->with('error', 'A difference was picked for a product the other order already covers. Nothing was created.');
        }

        $lineCount = $items->count() + $differenceSpecs->count();
        $units = (float) $items->sum(fn (OrderItem $item) => (float) $item->final_quantity)
            + (float) $differenceSpecs->sum('final_quantity');

        $fromA = $items->where('order_session_id', $orderA->id)->count();
        $fromB = $items->count() - $fromA;

        $notes = sprintf(
            'Picked from orders #%d and #%d: %d products (%d from #%d, %d from #%d, %d as the difference between the two), %s units. '
            .'Regenerating this order would replace the picked lines with fresh suggestions.',
            $orderA->id,
            $orderB->id,
            $lineCount,
            $fromA,
            $orderA->id,
            $fromB,
            $orderB->id,
            $differenceSpecs->count(),
            $this->orderService->formatUnits($units),
        );

        $orderSession = $this->orderService->createOrderFromSelectedItems(
            $items,
            $orderA,
            Carbon::parse($validated['order_date']),
            $notes,
            $differenceSpecs->values(),
        );

        return redirect()->route('orders.show', $orderSession)
            ->with('success', "Draft order #{$orderSession->id} created from {$lineCount} lines picked from orders #{$orderA->id} and #{$orderB->id}.");
    }

    /**
     * Weekly units each product of this order sold over the last two Christmases.
     *
     * Fetched on demand by the "Christmas sales" toggle on the review and
     * comparison pages; the comparison page calls it once per order.
     */
    public function christmasSales(OrderSession $order, ChristmasSalesService $christmasSales): JsonResponse
    {
        $productIds = $order->items()->pluck('product_id')->unique()->values()->all();

        return response()->json($christmasSales->weeklyFor($productIds));
    }

    /**
     * Weekly units each product of this order sold over a date range the buyer picks.
     *
     * Fetched by the "Date range" control beside the Christmas sales toggle.
     */
    public function rangeSales(SalesRangeRequest $request, OrderSession $order, SalesRangeService $rangeSales): JsonResponse
    {
        $productIds = $order->items()->pluck('product_id')->unique()->values()->all();

        return response()->json($rangeSales->weeklyFor($productIds, $request->from(), $request->to()));
    }

    /**
     * Flatten an order item into the fields the comparison view displays.
     */
    private function compareRow(OrderItem $item, OrderSession $session): array
    {
        $product = $item->product;

        // Same resolution the CSV export uses: the link for this order's supplier,
        // falling back to the product's own barcode.
        $supplierLink = $product?->supplierLinks
            ->where('SupplierID', $session->supplier_id)
            ->first();

        return [
            'a' => $item,
            'product' => $product,
            'name' => $product->NAME ?? 'Unknown Product',
            'supplierCode' => $supplierLink?->SupplierCode ?: ($product->CODE ?? 'N/A'),
            'stock' => $item->context_data['current_stock'] ?? null,
            // Sales snapshot frozen when the order was generated, the same source the
            // review page charts. Its window is whatever sales_history_weeks was set to
            // at generation, which can differ from the session's current value.
            'weeklySales' => $item->context_data['weekly_sales'] ?? [],
            'avgWeeklySales' => (float) ($item->context_data['avg_weekly_sales'] ?? 0),
        ];
    }

    /**
     * Display the order review interface using the A2 layout experiment.
     */
    public function showLayoutA2(OrderSession $order): View|RedirectResponse
    {
        // If Christmas mode is enabled, redirect to Christmas review page
        if ($order->christmas_comparison_enabled) {
            return redirect()->route('orders.christmas-review', $order);
        }

        $context = $this->prepareOrderSessionContext($order);

        return view('orders.show-layout-a2', [
            'order' => $order,
            'statistics' => $context['statistics'],
            'categoryGroups' => $context['categoryGroups'],
            'supplierService' => $this->supplierService,
        ]);
    }

    /**
     * Display the order review interface using the dense A2 layout.
     */
    public function showLayoutA2Dense(OrderSession $order): View
    {
        $context = $this->prepareOrderSessionContext($order);

        return view('orders.show-layout-a2-dense', [
            'order' => $order,
            'statistics' => $context['statistics'],
            'categoryGroups' => $context['categoryGroups'],
            'supplierService' => $this->supplierService,
        ]);
    }

    /**
     * Display the Christmas comparison review page.
     */
    public function showChristmasReview(OrderSession $order): View|RedirectResponse
    {
        // If Christmas mode is not enabled, redirect to normal review
        if (! $order->christmas_comparison_enabled) {
            return redirect()->route('orders.show', $order);
        }

        $context = $this->prepareOrderSessionContext($order);

        return view('orders.show-christmas', [
            'order' => $order,
            'statistics' => $context['statistics'],
            'categoryGroups' => $context['categoryGroups'],
            'supplierService' => $this->supplierService,
        ]);
    }

    /**
     * Display the order review interface in grid view layout.
     */
    public function gridView(OrderSession $order): View
    {
        // Eager load all necessary relationships
        $order->load([
            'items' => function ($query) {
                $query->with(['product.supplier']);
            },
            'supplier',
            'user',
        ]);

        $statistics = $this->orderService->getOrderStatistics($order);
        $categoryGroups = SpecialOrderCategories::forSupplier((string) $order->supplier_id);

        return view('orders.grid-view', compact('order', 'statistics', 'categoryGroups') + ['supplierService' => $this->supplierService]);
    }

    /**
     * Update category-specific coverage overrides and rebuild an order session.
     */
    public function updateCategoryCoverage(Request $request, OrderSession $order): RedirectResponse
    {
        if (! $order->isEditable()) {
            return back()->with('error', 'Only draft orders can be recalculated.');
        }

        $order->loadMissing('supplier');

        $categoryGroups = SpecialOrderCategories::forSupplier((string) $order->supplier_id);

        if (empty($categoryGroups)) {
            return back()->with('error', 'This supplier does not support category-specific coverage.');
        }

        $existingOverrides = $order->coverage_overrides ?? [];
        $orderDate = $order->order_date instanceof Carbon
            ? $order->order_date->copy()
            : Carbon::parse($order->order_date ?? now());
        $orderDateRule = $orderDate->format('Y-m-d');

        $singleGroupKey = $request->input('category_key');

        if ($singleGroupKey !== null) {
            if (! array_key_exists($singleGroupKey, $categoryGroups)) {
                return back()->with('error', 'Unknown category override selection.');
            }

            $request->validate([
                'coverage_end_date' => 'nullable|date|after_or_equal:'.$orderDateRule,
            ]);

            $clearOverride = $request->boolean('clear');
            $newOverrides = $existingOverrides;
            $updatedPayload = $clearOverride
                ? null
                : $this->buildOverrideEntry(
                    $request->input('coverage_end_date'),
                    $categoryGroups[$singleGroupKey],
                    $orderDate
                );

            if ($updatedPayload === null) {
                unset($newOverrides[$singleGroupKey]);
            } else {
                $newOverrides[$singleGroupKey] = $updatedPayload;
            }

            $existingValue = $existingOverrides[$singleGroupKey] ?? null;
            $newValue = $newOverrides[$singleGroupKey] ?? null;

            if ($existingValue === $newValue) {
                $label = $categoryGroups[$singleGroupKey]['label'] ?? $singleGroupKey;

                return back()->with('info', 'No changes detected for '.$label.'.');
            }

            $this->orderService->regenerateOrderSession($order, [
                'coverage_days' => $order->coverage_days,
                'coverage_ends_on' => $order->coverage_ends_on,
                'sales_history_weeks' => $order->sales_history_weeks,
                'category_overrides' => $newOverrides,
                'category_groups' => $categoryGroups,
                'order_date' => $orderDate,
                'rebuild_groups' => [$singleGroupKey],
            ]);

            $label = $categoryGroups[$singleGroupKey]['label'] ?? ucfirst($singleGroupKey);

            return redirect()
                ->route('orders.show', $order->fresh())
                ->with('success', 'Updated coverage for '.$label.'.');
        }

        $request->validate([
            'category_overrides' => 'required|array',
            'category_overrides.*.coverage_end_date' => 'nullable|date|after_or_equal:'.$orderDateRule,
        ]);

        $rawOverrides = $request->input('category_overrides', []);
        $normalisedOverrides = $this->normaliseCategoryOverrides(
            $rawOverrides,
            $categoryGroups,
            $orderDate
        );

        $mergedOverrides = $existingOverrides;
        foreach ($normalisedOverrides as $key => $payload) {
            $mergedOverrides[$key] = $payload;
        }

        $changedGroups = [];
        foreach ($categoryGroups as $key => $group) {
            $before = $existingOverrides[$key] ?? null;
            $after = $mergedOverrides[$key] ?? null;
            if ($before !== $after) {
                $changedGroups[] = $key;
            }
        }

        if (empty($changedGroups)) {
            return back()->with('info', 'No category coverage updates detected.');
        }

        $this->orderService->regenerateOrderSession($order, [
            'coverage_days' => $order->coverage_days,
            'coverage_ends_on' => $order->coverage_ends_on,
            'sales_history_weeks' => $order->sales_history_weeks,
            'category_overrides' => $mergedOverrides,
            'category_groups' => $categoryGroups,
            'order_date' => $orderDate,
            'rebuild_groups' => $changedGroups,
        ]);

        return redirect()
            ->route('orders.show', $order->fresh())
            ->with('success', 'Category coverage updated and order regenerated.');
    }

    /**
     * Update order session details.
     */
    public function update(Request $request, OrderSession $order): RedirectResponse
    {
        $request->validate([
            'notes' => 'nullable|string|max:1000',
        ]);

        $order->update($request->only('notes'));

        return back()->with('success', 'Order updated successfully.');
    }

    /**
     * Delete an order session.
     */
    public function destroy(OrderSession $order): RedirectResponse
    {
        if (! $order->isEditable()) {
            return back()->with('error', 'Cannot delete a completed order.');
        }

        $order->delete();

        return redirect()->route('orders.index')
            ->with('success', 'Order deleted successfully.');
    }

    /**
     * Load shared relationships and derived data for order detail views.
     *
     * @return array{statistics: array<string, mixed>, categoryGroups: array<string, mixed>}
     */
    protected function prepareOrderSessionContext(OrderSession $order): array
    {
        $order->load([
            'items.product.supplierLinks.supplier',
            'items.product.stocking',
            'items.product.orderSettings',
            'supplier',
            'user',
        ]);

        $statistics = $this->orderService->getOrderStatistics($order);
        $categoryGroups = SpecialOrderCategories::forSupplier((string) $order->supplier_id);

        return [
            'statistics' => $statistics,
            'categoryGroups' => $categoryGroups,
        ];
    }

    /**
     * Normalise category override payload against known groups.
     *
     * @param  array<string, array<string, string|null>>  $rawOverrides
     * @param  array<string, array<string, mixed>>  $categoryGroups
     * @return array<string, array<string, string|int>>
     */
    protected function normaliseCategoryOverrides(array $rawOverrides, array $categoryGroups, Carbon $orderDate): array
    {
        $normalised = [];

        foreach ($rawOverrides as $key => $payload) {
            if (! array_key_exists($key, $categoryGroups)) {
                continue;
            }

            $entry = $this->buildOverrideEntry(
                $payload['coverage_end_date'] ?? null,
                $categoryGroups[$key],
                $orderDate
            );

            if ($entry !== null) {
                $normalised[$key] = $entry;
            }
        }

        return $normalised;
    }

    /**
     * Build a normalised override entry for a category group.
     */
    protected function buildOverrideEntry(?string $requestedDate, array $groupDefinition, Carbon $orderDate): ?array
    {
        if ($requestedDate === null || $requestedDate === '') {
            return null;
        }

        try {
            $overrideEnd = Carbon::parse($requestedDate)->startOfDay();
        } catch (\Throwable $e) {
            return null;
        }

        if ($overrideEnd->lessThan($orderDate)) {
            return null;
        }

        $coverageDays = $orderDate->diffInDays($overrideEnd) + 1;

        $entry = [
            'coverage_ends_on' => $overrideEnd->toDateString(),
            'coverage_days' => $coverageDays,
        ];

        if (! empty($groupDefinition['label'])) {
            $entry['label'] = $groupDefinition['label'];
        }

        return $entry;
    }

    /**
     * Update individual order item quantity (AJAX).
     */
    public function updateQuantity(Request $request, OrderItem $orderItem): JsonResponse
    {
        $request->validate([
            'quantity' => 'required|numeric|min:0',
            'reason' => 'nullable|string|max:200',
        ]);

        if (! $orderItem->orderSession->isEditable()) {
            return response()->json(['error' => 'Order is not editable'], 403);
        }

        $updatedItem = $this->orderService->updateOrderItemQuantity(
            $orderItem,
            $request->quantity,
            $request->reason
        );

        return response()->json([
            'success' => true,
            'item' => [
                'id' => $updatedItem->id,
                'final_quantity' => $updatedItem->final_quantity,
                'total_cost' => $updatedItem->total_cost,
                'was_adjusted' => $updatedItem->wasAdjusted(),
                'adjustment_percentage' => round($updatedItem->getAdjustmentPercentage(), 1),
            ],
            'order_totals' => [
                'total_items' => $updatedItem->orderSession->total_items,
                'total_value' => $updatedItem->orderSession->total_value,
            ],
        ]);
    }

    /**
     * Search the supplier's full catalogue for products to add to the order (AJAX).
     *
     * Returns lightweight product details plus whether each product is already on
     * this order, so the review page can surface "unordered" products without
     * rendering the entire catalogue.
     */
    public function searchProducts(Request $request, OrderSession $order): JsonResponse
    {
        $query = trim((string) $request->input('q', ''));

        if (mb_strlen($query) < 2) {
            return response()->json(['results' => []]);
        }

        $supplierId = (string) $order->supplier_id;

        // Fast supplier-scoped search (two-phase supplier_link lookup under the hood).
        $products = $this->productRepository->searchProducts(
            search: $query,
            supplierId: $supplierId,
            perPage: 15,
            withSuppliers: true,
        )->getCollection();

        if ($products->isEmpty()) {
            return response()->json(['results' => []]);
        }

        $productIds = $products->pluck('ID')->all();
        $codes = $products->pluck('CODE')->all();

        // Which of these are already on the order (O(1) lookup, no N+1).
        $existingItems = $order->items()
            ->whereIn('product_id', $productIds)
            ->get(['id', 'product_id', 'final_quantity', 'final_cases', 'case_units'])
            ->keyBy('product_id');

        // Supplier-specific link (correct cost/code even for multi-supplier products).
        $supplierLinks = SupplierLink::where('SupplierID', $supplierId)
            ->whereIn('Barcode', $codes)
            ->get()
            ->keyBy('Barcode');

        // Bulk sales + stock so the cards can show recent demand without per-row queries.
        $salesStats = $this->salesRepository->getBulkProductSalesStatistics($productIds);
        $stockLevels = StockCurrent::whereIn('PRODUCT', $productIds)
            ->get(['PRODUCT', 'UNITS'])
            ->keyBy('PRODUCT');

        $editable = $order->isEditable();

        $results = $products->map(function (Product $product) use ($existingItems, $supplierLinks, $salesStats, $stockLevels, $editable) {
            $link = $supplierLinks->get($product->CODE);
            $caseUnits = (int) ($link?->CaseUnits ?? 1);
            $existing = $existingItems->get($product->ID);
            $stats = $salesStats->get($product->ID);

            return [
                'product_id' => $product->ID,
                'name' => $product->NAME,
                'code' => $product->CODE,
                'supplier_code' => $link?->SupplierCode,
                'unit_cost' => (float) ($link?->Cost ?? $product->PRICEBUY ?? 0),
                'case_units' => $caseUnits,
                'is_case_product' => $caseUnits > 1,
                'current_stock' => (float) ($stockLevels->get($product->ID)->UNITS ?? 0),
                'last_month_sales' => (float) ($stats['last_month_sales'] ?? 0),
                'avg_monthly_sales' => (float) ($stats['avg_monthly_sales'] ?? 0),
                'order_item_id' => $existing?->id,
                'current_quantity' => $existing ? (float) $existing->final_quantity : null,
                'current_cases' => $existing ? (float) $existing->final_cases : null,
                'editable' => $editable,
            ];
        })->values();

        return response()->json(['results' => $results]);
    }

    /**
     * Stocked supplier products left out of generation because they have not
     * sold in the last six months and are not on this order (AJAX).
     *
     * Same result shape as searchProducts(), plus `last_sold`, so the review
     * page can list them and add any of them through addProduct().
     */
    public function dormantProducts(OrderSession $order): JsonResponse
    {
        $products = $this->orderService->dormantSupplierProducts($order);

        if ($products->isEmpty()) {
            return response()->json(['results' => [], 'months' => OrderService::RECENT_SALES_MONTHS]);
        }

        $productIds = $products->pluck('ID')->all();

        $supplierLinks = SupplierLink::where('SupplierID', (string) $order->supplier_id)
            ->whereIn('Barcode', $products->pluck('CODE')->all())
            ->get()
            ->keyBy('Barcode');

        $stockLevels = StockCurrent::whereIn('PRODUCT', $productIds)
            ->get(['PRODUCT', 'UNITS'])
            ->keyBy('PRODUCT');

        // Last sale of each product, however long ago (none = never sold).
        $lastSold = SalesDailySummary::whereIn('product_id', $productIds)
            ->selectRaw('product_id, MAX(sale_date) as last_sold')
            ->groupBy('product_id')
            ->pluck('last_sold', 'product_id');

        $editable = $order->isEditable();

        $results = $products->map(function (Product $product) use ($supplierLinks, $stockLevels, $lastSold, $editable) {
            $link = $supplierLinks->get($product->CODE);
            $caseUnits = (int) ($link?->CaseUnits ?? 1);
            $last = $lastSold->get($product->ID);

            return [
                'product_id' => $product->ID,
                'name' => $product->NAME,
                'code' => $product->CODE,
                'supplier_code' => $link?->SupplierCode,
                'unit_cost' => (float) ($link?->Cost ?? $product->PRICEBUY ?? 0),
                'case_units' => $caseUnits,
                'is_case_product' => $caseUnits > 1,
                'current_stock' => (float) ($stockLevels->get($product->ID)->UNITS ?? 0),
                'last_sold' => $last ? Carbon::parse($last)->format('Y-m-d') : null,
                'order_item_id' => null,
                'current_quantity' => null,
                'current_cases' => null,
                'editable' => $editable,
            ];
        })->values();

        return response()->json(['results' => $results, 'months' => OrderService::RECENT_SALES_MONTHS]);
    }

    /**
     * Add a supplier catalogue product to the order (AJAX).
     *
     * Materialises an OrderItem on demand (marked as added via search) so it can
     * then be adjusted through the normal quantity endpoints.
     */
    public function addProduct(Request $request, OrderSession $order): JsonResponse
    {
        $request->validate([
            'product_id' => 'required',
            'quantity' => 'nullable|numeric|min:0',
            'is_cases' => 'nullable|boolean',
        ]);

        if (! $order->isEditable()) {
            return response()->json(['error' => 'Order is not editable'], 403);
        }

        try {
            $item = $this->orderService->addProductToOrder(
                $order,
                (string) $request->input('product_id'),
                $request->filled('quantity') ? (float) $request->input('quantity') : null,
                $request->boolean('is_cases'),
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $order->refresh();

        return response()->json([
            'success' => true,
            'item' => [
                'id' => $item->id,
                'final_quantity' => $item->final_quantity,
                'final_cases' => $item->final_cases,
                'case_units' => $item->case_units,
                'total_cost' => $item->total_cost,
            ],
            'order_totals' => [
                'total_items' => $order->total_items,
                'total_value' => $order->total_value,
            ],
        ]);
    }

    /**
     * Export order to CSV.
     */
    public function export(OrderSession $order): Response
    {
        $csv = $this->orderService->exportToCsv($order);

        $filename = sprintf(
            'order_%s_%s.csv',
            $order->supplier->Supplier ?? 'supplier',
            $order->order_date ? $order->order_date->format('Y-m-d') : 'no-date'
        );

        return response($csv)
            ->header('Content-Type', 'text/csv')
            ->header('Content-Disposition', "attachment; filename=\"{$filename}\"");
    }

    /**
     * Complete/submit an order.
     */
    public function complete(OrderSession $order): RedirectResponse
    {
        if (! $order->isEditable()) {
            return back()->with('error', 'Order is already completed.');
        }

        $this->orderService->completeOrderSession($order);

        return redirect()->route('orders.show', $order)
            ->with('success', 'Order completed successfully.');
    }

    /**
     * Duplicate an existing order.
     */
    public function duplicate(OrderSession $order): RedirectResponse
    {
        $newOrderDate = Carbon::now()->addDays(7); // Default next week
        $coverageDays = $order->coverage_days ?? 7;
        $salesHistoryWeeks = $order->sales_history_weeks ?? 8;
        $coverageEndDate = $newOrderDate->copy()->addDays(max(1, $coverageDays) - 1);

        $newOrderSession = $this->orderService->generateOrderSuggestions(
            $order->supplier_id,
            $newOrderDate,
            [
                'coverage_days' => $coverageDays,
                'coverage_ends_on' => $coverageEndDate,
                'sales_history_weeks' => $salesHistoryWeeks,
            ]
        );

        return redirect()->route('orders.show', $newOrderSession)
            ->with('success', 'Order duplicated with updated suggestions.');
    }

    /**
     * Get order statistics (AJAX).
     */
    public function statistics(OrderSession $order): JsonResponse
    {
        $statistics = $this->orderService->getOrderStatistics($order);

        return response()->json($statistics);
    }

    /**
     * Bulk update multiple items (AJAX).
     */
    public function bulkUpdate(Request $request, OrderSession $order): JsonResponse
    {
        $request->validate([
            'items' => 'required|array',
            'items.*.id' => 'required|exists:order_items,id',
            'items.*.quantity' => 'required|numeric|min:0',
            'action_reason' => 'nullable|string|max:200',
        ]);

        if (! $order->isEditable()) {
            return response()->json(['error' => 'Order is not editable'], 403);
        }

        $updatedItems = [];

        foreach ($request->items as $itemData) {
            $orderItem = OrderItem::find($itemData['id']);

            if ($orderItem && $orderItem->order_session_id === $order->id) {
                $updatedItem = $this->orderService->updateOrderItemQuantity(
                    $orderItem,
                    $itemData['quantity'],
                    $request->action_reason
                );

                $updatedItems[] = [
                    'id' => $updatedItem->id,
                    'final_quantity' => $updatedItem->final_quantity,
                    'total_cost' => $updatedItem->total_cost,
                ];
            }
        }

        $order->refresh();

        return response()->json([
            'success' => true,
            'updated_items' => $updatedItems,
            'order_totals' => [
                'total_items' => $order->total_items,
                'total_value' => $order->total_value,
            ],
        ]);
    }

    /**
     * Auto-approve safe items (AJAX).
     */
    public function autoApproveSafeItems(OrderSession $order): JsonResponse
    {
        if (! $order->isEditable()) {
            return response()->json(['error' => 'Order is not editable'], 403);
        }

        $safeItems = $order->items()->safe()->get();
        $approvedCount = 0;

        foreach ($safeItems as $item) {
            if (! $item->auto_approved) {
                $item->update(['auto_approved' => true]);
                $approvedCount++;
            }
        }

        return response()->json([
            'success' => true,
            'approved_count' => $approvedCount,
            'message' => "Auto-approved {$approvedCount} safe items",
        ]);
    }

    /**
     * Update product priority setting (AJAX).
     */
    public function updateProductPriority(Request $request): JsonResponse
    {
        $request->validate([
            'product_id' => 'required|string',
            'priority' => 'required|in:safe,standard,review',
        ]);

        $setting = $this->orderService->updateProductPriority(
            $request->product_id,
            $request->priority
        );

        return response()->json([
            'success' => true,
            'message' => "Product priority updated to {$request->priority}",
            'setting' => $setting,
        ]);
    }

    /**
     * Update individual order item case quantity (AJAX).
     */
    public function updateCaseQuantity(Request $request, OrderItem $orderItem): JsonResponse
    {
        $request->validate([
            'cases' => 'required|numeric|min:0',
            'reason' => 'nullable|string|max:200',
        ]);

        if (! $orderItem->orderSession->isEditable()) {
            return response()->json(['error' => 'Order is not editable'], 403);
        }

        $updatedItem = $this->orderService->updateOrderItemCases(
            $orderItem,
            $request->cases,
            $request->reason
        );

        return response()->json([
            'success' => true,
            'item' => [
                'id' => $updatedItem->id,
                'final_cases' => $updatedItem->final_cases,
                'final_quantity' => $updatedItem->final_quantity,
                'total_cost' => $updatedItem->total_cost,
                'was_adjusted' => $updatedItem->wasAdjusted(),
                'adjustment_percentage' => round($updatedItem->getAdjustmentPercentage(), 1),
            ],
            'order_totals' => [
                'total_items' => $updatedItem->orderSession->total_items,
                'total_value' => $updatedItem->orderSession->total_value,
            ],
        ]);
    }

    /**
     * Update individual order item cost (AJAX).
     */
    public function updateItemCost(Request $request, OrderItem $orderItem): JsonResponse
    {
        $request->validate([
            'cost' => 'required|numeric|min:0',
        ]);

        if (! $orderItem->orderSession->isEditable()) {
            return response()->json(['error' => 'Order is not editable'], 403);
        }

        $updatedItem = $this->orderService->updateOrderItemCost(
            $orderItem,
            $request->cost
        );

        return response()->json([
            'success' => true,
            'item' => [
                'id' => $updatedItem->id,
                'unit_cost' => $updatedItem->unit_cost,
                'total_cost' => $updatedItem->total_cost,
            ],
            'order_totals' => [
                'total_items' => $updatedItem->orderSession->total_items,
                'total_value' => $updatedItem->orderSession->total_value,
            ],
        ]);
    }

    /**
     * Update review priority for an individual order item (AJAX).
     */
    public function updateItemPriority(Request $request, OrderItem $orderItem): JsonResponse
    {
        $request->validate([
            'priority' => 'required|in:safe,standard,review',
            'apply_to_product' => 'sometimes|boolean',
        ]);

        $priority = $request->input('priority');
        $applyToProduct = $request->boolean('apply_to_product', true);

        $orderItem->review_priority = $priority;
        $orderItem->auto_approved = $priority === 'safe';
        $orderItem->save();

        $setting = null;

        if ($applyToProduct && $orderItem->product_id) {
            $setting = $this->orderService->updateProductPriority(
                $orderItem->product_id,
                $priority
            );
        }

        return response()->json([
            'success' => true,
            'message' => sprintf(
                'Marked %s as %s',
                $orderItem->product?->NAME ?? 'product',
                ucfirst($priority)
            ),
            'item' => [
                'id' => $orderItem->id,
                'review_priority' => $orderItem->review_priority,
                'auto_approved' => (bool) $orderItem->auto_approved,
            ],
            'setting' => $setting,
        ]);
    }

    /**
     * Mockup with real Vico data for UI testing.
     */
    public function mockupVicoLive(): View
    {
        $supplierId = '84'; // Vico supplier ID
        $orderDate = now()->addDays(3);

        // Generate temporary order session
        $orderSession = $this->orderService->generateOrderSuggestions($supplierId, $orderDate, [
            'coverage_days' => 14,
            'coverage_ends_on' => $orderDate->copy()->addDays(13),
            'sales_history_weeks' => 8,
        ]);

        return view('orders.mockup-vico-live', compact('orderSession'));
    }
}
