<?php

namespace App\Http\Controllers;

use App\Models\LabelLog;
use App\Models\LabelTemplate;
use App\Models\Product;
use App\Models\ProductTranslation;
use App\Models\VegPrintQueue;
use App\Services\LabelQueueService;
use App\Services\LabelService;
use App\Services\SupplierService;
use App\Services\TillVisibilityService;
use App\Services\ZebraLabelListService;
use App\Services\ZebraPrintService;
use App\Services\ZplGeneratorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LabelAreaController extends Controller
{
    protected LabelService $labelService;

    protected ZplGeneratorService $zplGenerator;

    protected TillVisibilityService $tillVisibilityService;

    protected ZebraPrintService $zebraPrint;

    protected LabelQueueService $labelQueue;

    protected ZebraLabelListService $zebraList;

    public function __construct(LabelService $labelService, ZplGeneratorService $zplGenerator, TillVisibilityService $tillVisibilityService, ZebraPrintService $zebraPrint, LabelQueueService $labelQueue, ZebraLabelListService $zebraList)
    {
        $this->labelService = $labelService;
        $this->zplGenerator = $zplGenerator;
        $this->tillVisibilityService = $tillVisibilityService;
        $this->zebraPrint = $zebraPrint;
        $this->labelQueue = $labelQueue;
        $this->zebraList = $zebraList;
    }

    /**
     * The label area's front door: there is no hub page, so open the tab with
     * work waiting. Shelf labels first; Fruit & veg signs when only those are
     * queued and the user may print them.
     */
    public function hub(Request $request): RedirectResponse
    {
        if ($this->labelQueue->countsByEventType()['total'] === 0
            && $request->user()->hasPermission('fruit_veg.operate')
            && VegPrintQueue::count() > 0) {
            return redirect()->route('fruit-veg.labels');
        }

        return redirect()->route('labels.shelf-labels');
    }

    /**
     * Zebra labels page — products on till with saved labels.
     */
    public function zebra(Request $request): View
    {
        $search = $request->input('search');
        $view = $request->input('view', 'zebra');

        // Default empty values
        $zebraLabels = [];
        $otherLabels = [];
        $standAloneLabels = [];
        $translationsByCategory = [];

        $supplierService = null;
        if ($view === 'translations') {
            $supplierService = app(SupplierService::class);
            [$translationsByCategory, $translationProducts] = $this->loadTranslationsByCategory($search);
        } else {
            $groups = $this->zebraList->grouped($search);
            $zebraLabels = $groups['onTill'];
            $otherLabels = $groups['other'];
            $standAloneLabels = $groups['standalone'];
        }

        $translationProducts = $translationProducts ?? collect();

        return view('labels.zebra', compact('zebraLabels', 'otherLabels', 'standAloneLabels', 'search', 'view', 'translationsByCategory', 'supplierService', 'translationProducts'));
    }

    /**
     * Saved Zebra labels and translated labels as one JSON list, for the Shop
     * mode Zebra tab.
     *
     * Same groups and mismatches the office page shows (ZebraLabelListService),
     * in the order on the till, other, standalone, translated. Each item carries
     * its own print and country URLs; the ZPL never leaves the server.
     */
    public function zebraList(): \Illuminate\Http\JsonResponse
    {
        $groups = $this->zebraList->grouped();

        $zebra = fn (array $label, string $group) => $this->zebraList->shopItem($label, $group);

        $labels = array_merge(
            array_map(fn ($l) => $zebra($l, 'till'), $groups['onTill']),
            array_map(fn ($l) => $zebra($l, 'other'), $groups['other']),
            array_map(fn ($l) => $zebra($l, 'standalone'), $groups['standalone']),
            array_map(fn ($t) => [
                'kind' => 'translated',
                'group' => 'translated',
                'id' => $t['id'],
                'name' => $t['name'],
                'label' => null,
                'product_code' => $t['product_code'],
                'width_mm' => $t['width_mm'],
                'height_mm' => $t['height_mm'],
                'default_copies' => 1,
                'mismatches' => null,
                'country' => null,
                'auto_print' => $t['auto_print'],
                'print_url' => route('labels.translate.print', $t['id']),
                'country_url' => null,
            ], $this->zebraList->translated()),
        );

        return response()->json(['labels' => $labels]);
    }

    /**
     * Load translated labels grouped by product category.
     */
    private function loadTranslationsByCategory(?string $search): array
    {
        $query = ProductTranslation::with('user')->latest();

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('product_code', 'like', "%{$search}%")
                    ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(label_data, '$.product_name')) LIKE ?", ["%{$search}%"]);
            });
        }

        $translations = $query->get();

        // Batch-load products to avoid N+1
        $productCodes = $translations->pluck('product_code')->filter()->unique()->values()->toArray();
        $products = Product::with(['category', 'supplierLink'])
            ->whereIn('CODE', $productCodes)
            ->get()
            ->keyBy('CODE');

        $grouped = [];
        foreach ($translations as $t) {
            $product = $products->get($t->product_code);
            $category = $product?->category_name ?? 'Uncategorized';

            $grouped[$category][] = [
                'id' => $t->id,
                'product_name' => $t->label_data['product_name'] ?? 'Unknown',
                'db_product_name' => $product?->NAME,
                'product_code' => $t->product_code,
                'label_size' => $t->label_size,
                'created_at' => $t->created_at->format('M j, Y'),
                'user_name' => $t->user?->name ?? '',
                'auto_print' => $t->auto_print,
            ];
        }

        ksort($grouped);

        return [$grouped, $products];
    }

    /**
     * Shelf labels dashboard (products needing labels, A4 print queue).
     */
    public function shelfLabels(Request $request): View
    {
        // Get filter parameters from request
        $filters = $request->input('filters', []); // Array of event types to show

        // Get recent label print requests (last 7 days)
        // Increased limit to 200 to allow more restoration options
        $recentLabelPrints = $this->labelQueue->recentPrints(now()->subDays(7));

        // Group recent prints by time windows (5-minute intervals)
        $groupedLabelPrints = $this->labelQueue->groupPrintsByWindow($recentLabelPrints);

        // Get products that need labels (with optional filtering)
        $productsNeedingLabels = $this->getProductsNeedingLabels($filters);

        // Get counts by event type for filter display
        $labelCounts = $this->getLabelCountsByEventType();

        // Get available label templates
        $labelTemplates = LabelTemplate::active()->orderBy('name')->get();
        $defaultTemplate = LabelTemplate::getDefault();

        // No longer using session-based print queue

        return view('labels.index', compact(
            'recentLabelPrints',
            'groupedLabelPrints',
            'productsNeedingLabels',
            'labelCounts',
            'filters',
            'labelTemplates',
            'defaultTemplate'
        ));
    }

    /**
     * Display multiple labels on A4 page for printing.
     */
    public function printA4(Request $request)
    {
        $productIds = $request->input('products', []);
        $templateId = $request->input('template_id');

        if (empty($productIds)) {
            return back()->withErrors(['error' => 'No products selected for printing.']);
        }

        $products = Product::whereIn('ID', $productIds)->get();

        if ($products->isEmpty()) {
            return back()->withErrors(['error' => 'No valid products found.']);
        }

        // Get the selected template or use default
        $template = null;
        if ($templateId) {
            $template = LabelTemplate::active()->find($templateId);
        }
        $template = $template ?? LabelTemplate::getDefault();

        if (! $template) {
            return back()->withErrors(['error' => 'No valid label template found.']);
        }

        // Log the label print events
        foreach ($products as $product) {
            LabelLog::logLabelPrint($product->CODE);
        }

        // Calculate how many A4 sheets we need
        $labelsPerSheet = $template->labels_per_a4;
        $totalProducts = $products->count();
        $totalSheets = ceil($totalProducts / $labelsPerSheet);

        // Split products into sheets
        $sheets = [];
        for ($sheet = 0; $sheet < $totalSheets; $sheet++) {
            $startIndex = $sheet * $labelsPerSheet;
            $sheetProducts = $products->slice($startIndex, $labelsPerSheet)->values();
            $sheets[] = [
                'number' => $sheet + 1,
                'products' => $sheetProducts,
                'labels_count' => $sheetProducts->count(),
            ];
        }

        return view('labels.a4-print', compact('products', 'template', 'sheets', 'totalSheets'));
    }

    /**
     * Preview multiple labels on A4 pages.
     */
    public function previewA4(Request $request)
    {
        $productIds = $request->input('products', []);
        $templateId = $request->input('template_id');

        if (empty($productIds)) {
            return back()->withErrors(['error' => 'No products selected for preview.']);
        }

        $products = Product::whereIn('ID', $productIds)->get();

        if ($products->isEmpty()) {
            return back()->withErrors(['error' => 'No valid products found.']);
        }

        // Get the selected template or use default
        $template = null;
        if ($templateId) {
            $template = LabelTemplate::active()->find($templateId);
        }
        $template = $template ?? LabelTemplate::getDefault();

        if (! $template) {
            return back()->withErrors(['error' => 'No valid label template found.']);
        }

        // Calculate how many A4 sheets we need
        $labelsPerSheet = $template->labels_per_a4;
        $totalProducts = $products->count();
        $totalSheets = ceil($totalProducts / $labelsPerSheet);

        // Split products into sheets
        $sheets = [];
        for ($sheet = 0; $sheet < $totalSheets; $sheet++) {
            $startIndex = $sheet * $labelsPerSheet;
            $sheetProducts = $products->slice($startIndex, $labelsPerSheet)->values();
            $sheets[] = [
                'number' => $sheet + 1,
                'products' => $sheetProducts,
                'labels_count' => $sheetProducts->count(),
            ];
        }

        return view('labels.a4-preview', compact('products', 'template', 'sheets', 'totalSheets'));
    }

    /**
     * The shelf-label queue as JSON, for the Shop mode screen.
     *
     * Same derivation the office page renders in Blade; only the shape differs.
     */
    public function queue(): \Illuminate\Http\JsonResponse
    {
        $rows = $this->labelQueue->needingLabels()->map(fn ($product) => [
            'id' => $product->ID,
            'code' => $product->CODE,
            'name' => $product->NAME,
            'price' => $product->formatted_price_with_vat,
            'event' => $product->label_event_type,
            'since' => optional($product->label_event_date)->toIso8601String(),
            'reason' => match ($product->label_event_type) {
                LabelLog::EVENT_NEW_PRODUCT => 'New product',
                LabelLog::EVENT_PRICE_UPDATE => 'Price changed',
                LabelLog::EVENT_BARCODE_CHANGE => 'Barcode changed',
                default => 'Re-queued',
            },
        ])->values();

        return response()->json([
            'rows' => $rows,
            'counts' => $this->labelQueue->countsByEventType(),
            'labels_per_sheet' => LabelTemplate::getDefault()?->labels_per_a4 ?? 24,
        ]);
    }

    /**
     * Today's shelf-label prints as JSON, for the Shop mode "Printed today" list.
     *
     * Yesterday's when nothing has printed yet today, so the first person in can
     * still put back a label from last night's sheet. Same five-minute windows as
     * the office history; within a window, one item per barcode with its copies.
     */
    public function printedToday(): \Illuminate\Http\JsonResponse
    {
        $day = 'today';
        $prints = $this->labelQueue->recentPrints(today());

        if ($prints->isEmpty()) {
            // Nothing today, so everything from yesterday's midnight on is yesterday's.
            $yesterday = $this->labelQueue->recentPrints(today()->subDay());

            if ($yesterday->isNotEmpty()) {
                $prints = $yesterday;
                $day = 'yesterday';
            }
        }

        $batches = collect($this->labelQueue->groupPrintsByWindow($prints))
            ->map(function (array $group, string $key) {
                $items = collect($group['products'])
                    ->groupBy('barcode')
                    ->map(function ($rows, $barcode) {
                        $product = $rows->first()->product;
                        $price = $product?->formatted_price_with_vat;
                        $copies = $rows->count();

                        return [
                            'key' => (string) $barcode,
                            'id' => $product?->ID,
                            'code' => (string) $barcode,
                            'name' => $product?->NAME ?? 'Product not found',
                            'price' => $price,
                            'copies' => $copies,
                            'meta' => implode(' · ', array_filter([$price, $copies > 1 ? '×'.$copies : null])),
                        ];
                    })
                    ->values();

                return [
                    'key' => $key,
                    'time' => $group['timestamp']->format('H:i'),
                    'at' => $group['timestamp']->toIso8601String(),
                    'count' => $group['count'],
                    'items' => $items,
                ];
            })
            ->values();

        return response()->json([
            'day' => $day,
            'batches' => $batches,
        ]);
    }

    /**
     * Take one product off the queue.
     *
     * Recorded as a dismissal, not a print, so the office "Recent Label Prints"
     * history shows only labels that were actually produced.
     */
    public function dismiss(Request $request): \Illuminate\Http\JsonResponse
    {
        $validated = $request->validate([
            'barcode' => 'required|string|max:255',
        ]);

        $product = Product::where('CODE', $validated['barcode'])->first();

        if (! $product) {
            return response()->json(['success' => false, 'message' => 'Product not found'], 404);
        }

        LabelLog::logLabelDismiss($product->CODE, auth()->id());

        return response()->json(['success' => true, 'code' => $product->CODE]);
    }

    /**
     * Empty the queue without printing anything.
     *
     * The Shop screen's "Clear queue". Unlike the office "Clear All", which logs
     * prints so that "Restore" can undo it, this writes dismissals: nothing was
     * printed, so the print history should not say otherwise.
     */
    public function dismissAll(): \Illuminate\Http\JsonResponse
    {
        $products = $this->labelQueue->needingLabels();

        foreach ($products as $product) {
            LabelLog::logLabelDismiss($product->CODE, auth()->id());
        }

        $count = $products->count();

        return response()->json([
            'success' => true,
            'message' => "Cleared {$count} products from labels queue",
            'cleared_count' => $count,
        ]);
    }

    /**
     * Get products that likely need labels printed.
     *
     * Derivation lives in LabelQueueService so Shop mode reads the same queue.
     */
    private function getProductsNeedingLabels(array $filters = [])
    {
        return $this->labelQueue->needingLabels($filters);
    }

    /**
     * Get counts of products needing labels by event type.
     */
    private function getLabelCountsByEventType(): array
    {
        return $this->labelQueue->countsByEventType();
    }

    /**
     * Generate preview image for a single label.
     */
    public function previewLabel(string $productId, Request $request)
    {
        $product = Product::findOrFail($productId);
        $templateId = $request->input('template_id');

        // Get the selected template or use default
        $template = null;
        if ($templateId) {
            $template = LabelTemplate::active()->find($templateId);
        }
        $template = $template ?? LabelTemplate::getDefault();

        // Return the label HTML with the specified template
        $labelHtml = $this->labelService->generateLabelHtml($product, $template);

        return response($labelHtml)
            ->header('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Add a product back to the "Products Needing Labels" section.
     */
    public function requeueProduct(Request $request)
    {
        $productId = $request->input('product_id');

        if (! $productId) {
            return response()->json(['error' => 'Product ID required'], 400);
        }

        // Find the product
        $product = Product::find($productId);
        if (! $product) {
            return response()->json(['error' => 'Product not found'], 404);
        }

        // Create a requeue event
        LabelLog::logRequeueLabel($product->CODE);

        return response()->json([
            'success' => true,
            'message' => 'Added back to Products Needing Labels',
        ]);
    }

    /**
     * Clear products from the "Products Needing Labels" section.
     * This moves products to "Recent Label Prints" by logging label_print events.
     * Respects the current filter selection.
     */
    public function clearAllLabels(Request $request)
    {
        try {
            // Get filter parameters from request (same as index method)
            $filters = $request->input('filters', []);

            // Get products that currently need labels with the applied filters
            $productsNeedingLabels = $this->getProductsNeedingLabels($filters);
            $clearedCount = $productsNeedingLabels->count();

            if ($clearedCount === 0) {
                return response()->json([
                    'success' => true,
                    'message' => 'No products needed labels to clear',
                    'cleared_count' => 0,
                ]);
            }

            // Log a label_print event for each product to move it to Recent Label Prints
            foreach ($productsNeedingLabels as $product) {
                LabelLog::logLabelPrint($product->CODE);
            }

            // Build a descriptive message based on filters
            $filterDescription = '';
            if (! empty($filters)) {
                $filterNames = array_map(function ($filter) {
                    return ucwords(str_replace('_', ' ', $filter));
                }, $filters);
                $filterDescription = ' ('.implode(', ', $filterNames).')';
            }

            return response()->json([
                'success' => true,
                'message' => "Cleared {$clearedCount} products{$filterDescription} from labels queue",
                'cleared_count' => $clearedCount,
                'filters_applied' => $filters,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to clear labels: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Restore a batch of products from a specific time group back to "Products Needing Labels".
     */
    public function restoreBatch(Request $request)
    {
        $request->validate([
            'timestamp' => 'required|string',
            'product_ids' => 'required|array|min:1',
            'product_ids.*' => 'required|string',
        ]);

        try {
            $timestamp = $request->input('timestamp');
            $productIds = $request->input('product_ids');
            $restoredCount = 0;

            // Find products and requeue them
            foreach ($productIds as $productId) {
                $product = Product::find($productId);
                if ($product) {
                    LabelLog::logRequeueLabel($product->CODE);
                    $restoredCount++;
                }
            }

            return response()->json([
                'success' => true,
                'message' => "Restored {$restoredCount} products from {$timestamp} session",
                'restored_count' => $restoredCount,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to restore batch: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Lookup a product by barcode for the scanner.
     */
    public function lookupBarcode(Request $request)
    {
        $request->validate([
            'barcode' => 'required|string|max:255',
        ]);

        $barcode = $request->input('barcode');

        // Find the product by barcode
        $product = Product::where('CODE', $barcode)->first();

        if ($product) {
            // Eager load relationships for product info
            $product->load(['category', 'tax', 'stockCurrent', 'supplierLink.supplier']);

            return response()->json([
                'success' => true,
                'product' => [
                    'id' => $product->ID,
                    'code' => $product->CODE,
                    'name' => $product->NAME,
                    'price_net' => number_format($product->PRICESELL, 2),
                    'price_buy' => number_format($product->PRICEBUY, 2),
                    'formatted_price' => $product->getFormattedPriceWithVatAttribute(),
                    'vat_rate' => $product->getFormattedVatRateAttribute(),
                    'category' => $product->category_name,
                    'stock' => $product->getCurrentStock(),
                    'supplier' => $product->supplierLink?->supplier?->Supplier ?? null,
                    'reference' => $product->REFERENCE,
                    'case_units' => $product->supplierLink?->CaseUnits ?? null,
                ],
            ]);
        } else {
            return response()->json([
                'success' => false,
                'message' => 'Product not found with barcode: '.$barcode,
            ]);
        }
    }

    /**
     * Process a barcode scan and add the product to the labels queue.
     */
    public function processBarcodeScan(Request $request)
    {
        $request->validate([
            'barcode' => 'required|string|max:255',
        ]);

        $barcode = $request->input('barcode');

        // Find the product by barcode
        $product = Product::where('CODE', $barcode)->first();

        if (! $product) {
            return response()->json([
                'success' => false,
                'message' => 'Product not found with barcode: '.$barcode,
            ]);
        }

        try {
            // Create a requeue event to add the product to "Products Needing Labels"
            LabelLog::logRequeueLabel($product->CODE);

            return response()->json([
                'success' => true,
                'message' => 'Product added to labels queue successfully',
                'product' => [
                    'code' => $product->CODE,
                    'name' => $product->NAME,
                    'formatted_price' => $product->getFormattedPriceWithVatAttribute(),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to add product to labels queue: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * List the jobs currently queued on the Zebra's CUPS host.
     *
     * The spool lives on services.zebra.host, not on this machine, so clearing the
     * local queue has never had any effect on stuck label jobs.
     */
    public function printerQueue()
    {
        $queue = $this->zebraPrint->queue();

        return response()->json([
            'success' => $queue['success'],
            'host' => $this->zebraPrint->host(),
            'printer' => $this->zebraPrint->printerName(),
            'jobs' => $queue['jobs'],
            'count' => count($queue['jobs']),
            'output' => $queue['output'],
        ]);
    }

    /**
     * Cancel one queued job, or every job for this printer when `all` is set.
     */
    public function cancelPrinterJob(Request $request)
    {
        $request->validate([
            'job_id' => 'required_without:all|nullable|string|max:64',
            'all' => 'sometimes|boolean',
        ]);

        $result = $request->boolean('all')
            ? $this->zebraPrint->cancelAll()
            : $this->zebraPrint->cancel($request->input('job_id'));

        return response()->json([
            'success' => $result['success'],
            'message' => $result['success']
                ? ($request->boolean('all') ? 'All queued jobs cancelled.' : 'Job cancelled.')
                : 'Cancel failed.',
            'output' => $result['output'],
        ], $result['success'] ? 200 : 500);
    }

    /**
     * Print ZPL code to the Zebra printer.
     */
    public function printZpl(Request $request)
    {
        $request->validate([
            'zpl' => 'required|string',
        ]);

        $result = $this->zebraPrint->sendRaw($request->input('zpl'));

        return response()->json([
            'success' => $result->success,
            'message' => $result->success
                ? 'Print job sent'
                : ($result->timedOut ? "Couldn't confirm the print job — the printer may not have responded." : 'Print failed'),
            'output' => $result->output,
        ], $result->success ? 200 : 500);
    }

    /**
     * Regenerate ZPL from saved JSON data with a different label size or font scale.
     */
    public function regenerateZpl(Request $request)
    {
        $request->validate([
            'label_data' => 'required|array',
            'label_size' => 'required|in:'.$this->zplGenerator->getValidSizeKeys(),
            'font_scale' => 'nullable|numeric|min:0.5|max:2.0',
            'image_path' => 'nullable|string',
        ]);

        $data = $request->input('label_data');
        $labelSize = $request->input('label_size');
        $fontScale = (float) $request->input('font_scale', 1.0);
        [$zpl, $effectiveScale] = $this->zplGenerator->generateZplWithScale($data, $labelSize, $fontScale);

        return response()->json([
            'success' => true,
            'zpl' => $zpl,
            'font_scale' => $effectiveScale,
        ]);
    }
}
