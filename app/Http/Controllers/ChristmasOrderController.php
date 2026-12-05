<?php

namespace App\Http\Controllers;

use App\Http\Requests\ChristmasOrderRequest;
use App\Models\ChristmasOrderFavourite;
use App\Models\CustomerRequest;
use App\Models\CustomerRequestItem;
use App\Services\ChristmasOrderService;
use App\Services\CustomerRequestService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Christmas orders: taking an order, the orders by collection day, the totals
 * per product and the packing sheet. Thin: the work is in ChristmasOrderService
 * and, for everything an order shares with an everyday request, in
 * CustomerRequestService.
 */
class ChristmasOrderController extends Controller
{
    public function __construct(
        private ChristmasOrderService $service,
        private CustomerRequestService $requests,
    ) {}

    public function index(Request $request): View
    {
        $collected = $request->query('show') === 'collected';

        return view('shop.christmas.index', [
            'days' => $this->service->ordersByDay($collected),
            'collected' => $collected,
            'openCount' => $this->service->openCount(),
            'canEditFavourites' => $this->canEditFavourites($request),
        ]);
    }

    public function create(): View
    {
        return view('shop.christmas.form', [
            'order' => null,
            'catalogue' => $this->service->catalogue(),
            'seedLines' => $this->seedLines(null),
        ]);
    }

    public function store(ChristmasOrderRequest $request): RedirectResponse
    {
        $order = $this->service->create($request->orderPayload(), $request->itemsPayload(), $request->user());

        return redirect()
            ->route('customer-requests.christmas.show', $order)
            ->with('success', "Christmas order for {$order->customer_name} saved.");
    }

    public function show(CustomerRequest $order): View
    {
        $this->christmasOnly($order);

        $order->load(['items', 'creator']);

        return view('shop.christmas.show', [
            'order' => $order,
            'images' => $this->service->imageUrls($order->items->pluck('product_code')->all()),
            'sections' => $order->items->groupBy(fn (CustomerRequestItem $item) => array_key_exists((string) $item->section, CustomerRequestItem::SECTION_LABELS)
                ? $item->section
                : CustomerRequestItem::SECTION_OTHER),
        ]);
    }

    public function edit(CustomerRequest $order): View
    {
        $this->christmasOnly($order);

        $order->load('items');

        return view('shop.christmas.form', [
            'order' => $order,
            'catalogue' => $this->service->catalogue(),
            'seedLines' => $this->seedLines($order),
        ]);
    }

    public function update(ChristmasOrderRequest $request, CustomerRequest $order): RedirectResponse
    {
        $this->christmasOnly($order);

        try {
            $this->service->update($order, $request->orderPayload(), $request->itemsPayload(), $request->user());
        } catch (DomainException $e) {
            return back()->withInput()->withErrors(['items' => $e->getMessage()]);
        }

        return redirect()
            ->route('customer-requests.christmas.show', $order)
            ->with('success', "Christmas order for {$order->customer_name} updated.");
    }

    /**
     * Move the whole order: back to new, packed or collected.
     */
    public function stage(Request $request, CustomerRequest $order): RedirectResponse
    {
        $this->christmasOnly($order);

        $stage = $request->validate([
            'stage' => ['required', Rule::in(array_keys(ChristmasOrderService::STAGES))],
        ])['stage'];

        try {
            $this->service->setStage($order, $stage, $request->user());
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        $said = ['new' => 'put back to not packed', 'packed' => 'marked as packed', 'collected' => 'marked as collected'][$stage];

        return back()->with('success', "Order for {$order->customer_name} {$said}.");
    }

    public function cancel(Request $request, CustomerRequest $order): RedirectResponse
    {
        $this->christmasOnly($order);

        $this->requests->cancel($order, $request->user());

        return redirect()
            ->route('customer-requests.christmas.index')
            ->with('success', "Order for {$order->customer_name} cancelled.");
    }

    /**
     * What is on order per product, across orders, for one collection day or all.
     */
    public function totals(Request $request): View
    {
        $days = $this->service->collectionDays();
        $day = (string) $request->query('day', '');

        if (! in_array($day, array_column($days, 'date'), true)) {
            $day = '';
        }

        return view('shop.christmas.totals', [
            'totals' => $this->service->totals($day === '' ? null : $day),
            'days' => $days,
            'day' => $day,
        ]);
    }

    /**
     * Link a typed line (and, when asked, every line typed the same way) to a
     * till product.
     */
    public function match(Request $request, CustomerRequestItem $item): RedirectResponse
    {
        abort_unless($item->request?->isChristmas(), 404);

        $data = $request->validate([
            'product_code' => ['required', 'string', 'max:64'],
            'same_text' => ['nullable', 'boolean'],
        ]);

        try {
            $count = $this->service->matchLine($item, $data['product_code'], (bool) ($data['same_text'] ?? false), $request->user());
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        $item->refresh();

        return back()->with('success', sprintf(
            '%s matched to %s on %d %s.',
            $item->description,
            $item->product_name,
            $count,
            $count === 1 ? 'line' : 'lines'
        ));
    }

    public function favourites(): View
    {
        return view('shop.christmas.favourites', [
            'favourites' => $this->seedFavourites(),
        ]);
    }

    public function saveFavourites(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'favourites' => ['nullable', 'array', 'max:200'],
            'favourites.*.section' => ['required', Rule::in(ChristmasOrderService::FORM_SECTIONS)],
            'favourites.*.name' => ['required', 'string', 'max:255'],
            'favourites.*.product_code' => ['nullable', 'string', 'max:64'],
            'favourites.*.default_unit' => ['required', Rule::in(CustomerRequestItem::CHRISTMAS_UNITS)],
        ], [
            'favourites.*.name.required' => 'Favourite :position needs a name.',
        ]);

        $this->service->saveFavourites($data['favourites'] ?? []);

        return redirect()
            ->route('customer-requests.christmas.favourites')
            ->with('success', 'Favourites saved.');
    }

    /** Favourites are a manager's list; the route also carries role:manager,admin. */
    private function canEditFavourites(Request $request): bool
    {
        return $request->user()?->hasAnyRole(['manager', 'admin']) ?? false;
    }

    /** These screens are for Christmas orders only; an everyday request has its own. */
    private function christmasOnly(CustomerRequest $order): void
    {
        abort_unless($order->isChristmas(), 404);
    }

    /**
     * Lines to seed the form with: a bounced submission's old input wins, then
     * the order's own lines.
     *
     * @return list<array<string, mixed>>
     */
    private function seedLines(?CustomerRequest $order): array
    {
        $old = old('items');

        if (is_array($old)) {
            $urls = $this->service->imageUrls(array_column($old, 'product_code'));

            return array_values(array_map(fn ($line) => [
                'image_url' => $urls[$line['product_code'] ?? ''] ?? null,
                'id' => $line['id'] ?? null,
                'product_code' => $line['product_code'] ?? null,
                'product_name' => $line['product_name'] ?? null,
                'description' => $line['description'] ?? '',
                'quantity' => $line['quantity'] ?? '',
                'unit' => $line['unit'] ?? CustomerRequestItem::UNIT_UNIT,
                'section' => $line['section'] ?? null,
                'notes' => $line['notes'] ?? '',
            ], $old));
        }

        if ($order === null) {
            return [];
        }

        $urls = $this->service->imageUrls($order->items->pluck('product_code')->all());

        return $order->items->map(fn (CustomerRequestItem $line) => [
            'image_url' => $urls[$line->product_code ?? ''] ?? null,
            'id' => $line->id,
            'product_code' => $line->product_code,
            'product_name' => $line->product_name,
            'description' => $line->description,
            'quantity' => CustomerRequestItem::formatQuantity($line->quantity),
            'unit' => $line->unit,
            'section' => $line->section,
            'notes' => $line->notes ?? '',
        ])->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function seedFavourites(): array
    {
        $old = old('favourites');

        if (is_array($old)) {
            return array_values(array_map(fn ($row) => [
                'section' => $row['section'] ?? CustomerRequestItem::SECTION_VEG,
                'name' => $row['name'] ?? '',
                'product_code' => $row['product_code'] ?? '',
                'default_unit' => $row['default_unit'] ?? CustomerRequestItem::UNIT_UNIT,
            ], $old));
        }

        return ChristmasOrderFavourite::query()->orderBy('position')->orderBy('id')->get()
            ->map(fn (ChristmasOrderFavourite $favourite) => [
                'section' => $favourite->section,
                'name' => $favourite->name,
                'product_code' => $favourite->product_code ?? '',
                'default_unit' => $favourite->default_unit,
            ])
            ->values()
            ->all();
    }
}
