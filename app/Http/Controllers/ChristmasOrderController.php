<?php

namespace App\Http\Controllers;

use App\Http\Requests\ChristmasOrderRequest;
use App\Models\ChristmasOrderFavourite;
use App\Models\CustomerRequest;
use App\Models\CustomerRequestItem;
use App\Services\ChristmasOrderService;
use App\Services\CustomerRequestService;
use App\Services\Till\TillPinService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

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
        private TillPinService $till,
    ) {}

    public function index(Request $request): View
    {
        $collected = $request->query('show') === 'collected';

        $days = $this->service->ordersByDay($collected);

        return view('shop.christmas.index', [
            'days' => $days,
            'tillStates' => $this->till->orderStates($days->flatten(1)),
            'setSizes' => $this->service->hamperSetSizes($days->flatten(1)),
            'collected' => $collected,
            'openCount' => $this->service->openCount(),
            'canEditFavourites' => $this->canEditFavourites($request),
        ]);
    }

    public function create(): View
    {
        return view('shop.christmas.form', [
            'order' => null,
            'hamper' => false,
            'catalogue' => $this->service->catalogue(),
            'seedLines' => $this->seedLines(null),
        ]);
    }

    /**
     * The hamper form: the same customer block, how many and the budget each, a
     * note of what they want, and cheese and other products priced as they are added.
     */
    public function createHamper(): View
    {
        return view('shop.christmas.form', [
            'order' => null,
            'hamper' => true,
            'catalogue' => $this->hamperCatalogue(),
            'seedLines' => $this->seedLines(null),
        ]);
    }

    /** Hampers that were photographed, newest first: the reference for next year. */
    public function hamperGallery(): View
    {
        return view('shop.christmas.hampers', [
            'orders' => $this->service->hamperGallery(),
        ]);
    }

    /**
     * Keep a photo of the finished hamper with its order (replacing the last one).
     * The form has a camera input and a file input; whichever was used is taken.
     */
    public function storePhoto(Request $request, CustomerRequest $order): RedirectResponse
    {
        abort_unless($order->isHamper(), 404);

        $rule = ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:25600'];

        $request->validate(['photo' => $rule, 'photo_file' => $rule], [
            'photo.mimes' => 'The photo must be a JPEG, PNG or WebP picture.',
            'photo_file.mimes' => 'The photo must be a JPEG, PNG or WebP picture.',
        ]);

        $file = $request->file('photo') ?? $request->file('photo_file');

        if ($file === null) {
            return back()->with('error', 'No photo was sent.');
        }

        try {
            $this->service->storeHamperPhoto($order, $file);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Photo saved with the order.');
    }

    public function photo(CustomerRequest $order): Response
    {
        abort_unless($order->isHamper() && $order->hamper_photo_path !== null, 404);
        abort_unless(Storage::disk('local')->exists($order->hamper_photo_path), 404);

        // The path changes with every upload, so the browser may keep a copy.
        return response(Storage::disk('local')->get($order->hamper_photo_path), 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=604800',
        ]);
    }

    public function removePhoto(CustomerRequest $order): RedirectResponse
    {
        abort_unless($order->isHamper(), 404);

        $this->service->removeHamperPhoto($order);

        return back()->with('success', 'Photo removed.');
    }

    /**
     * Cheese only, with prices; everything else in a hamper is found by search.
     *
     * @return list<array<string, mixed>>
     */
    private function hamperCatalogue(): array
    {
        return $this->service->catalogue([CustomerRequestItem::SECTION_CHEESE], true);
    }

    public function store(ChristmasOrderRequest $request): RedirectResponse
    {
        $order = $this->service->create($request->orderPayload(), $request->itemsPayload(), $request->user());

        if ($another = $this->anotherHamper($request, $order)) {
            return $another;
        }

        return redirect()
            ->route('customer-requests.christmas.show', $order)
            ->with('success', "Christmas order for {$order->customer_name} saved.");
    }

    public function show(CustomerRequest $order): View
    {
        $this->christmasOnly($order);

        $order->load(['items', 'creator']);

        // Looks for the sale first, so "Paid" on the page is already up to date.
        $till = $order->isHamperOrder() ? $this->till->card($order) : null;

        return view('shop.christmas.show', [
            'order' => $order,
            'till' => $till,
            'set' => $set = $this->service->hamperSet($order),
            'setTill' => $this->till->orderStates($set),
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
            'hamper' => $order->isHamperOrder(),
            'catalogue' => $order->isHamperOrder() ? $this->hamperCatalogue() : $this->service->catalogue(),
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

        if ($another = $this->anotherHamper($request, $order)) {
            return $another;
        }

        return redirect()
            ->route('customer-requests.christmas.show', $order)
            ->with('success', "Christmas order for {$order->customer_name} updated.");
    }

    /**
     * Another hamper for the same customer, copied from this one and opened for
     * editing so what differs can be changed straight away.
     */
    public function copyHamper(Request $request, CustomerRequest $order): RedirectResponse
    {
        $this->christmasOnly($order);

        try {
            $copy = $this->service->copyHamper($order, $request->user());
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('customer-requests.christmas.edit', $copy)
            ->with('success', "Another hamper for {$copy->customer_name} added as a copy. Change what is different and save.");
    }

    /**
     * "Save and add another hamper" on the hamper form: the hamper just saved is
     * copied for the same customer and the copy opened for editing. Null when
     * the form was saved the ordinary way.
     */
    private function anotherHamper(Request $request, CustomerRequest $order): ?RedirectResponse
    {
        if ($request->input('then') !== 'another' || ! $order->isHamperOrder()) {
            return null;
        }

        $copy = $this->service->copyHamper($order, $request->user());

        return redirect()
            ->route('customer-requests.christmas.edit', $copy)
            ->with('success', "Saved. This is another hamper for {$copy->customer_name}, copied from the last: change what is different and save.");
    }

    /** One hamper out of several of the same, as a hamper of its own. */
    public function splitHamper(Request $request, CustomerRequest $order): RedirectResponse
    {
        $this->christmasOnly($order);

        try {
            $copy = $this->service->splitOffOne($order, $request->user());
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('customer-requests.christmas.show', $copy)
            ->with('success', 'This is the one split off. The others stay on the order it came from.');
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
     * @return list<array<string, mixed>>
     */
    private function seedLines(?CustomerRequest $order): array
    {
        return $this->service->formLines($order);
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
