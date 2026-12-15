<?php

namespace App\Http\Controllers;

use App\Http\Requests\ChristmasOrderRequest;
use App\Models\CustomerRequest;
use App\Models\CustomerRequestItem;
use App\Services\ChristmasOrderService;
use App\Services\CustomerRequestService;
use App\Services\Till\TillPinService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Sample hampers: hampers made up from shop stock to sell as they stand. Each
 * is a customer request of type `hamper_sample` (a name, contents priced from
 * the till, a photo) that can be sent to the till's pinned tickets every time
 * one is sold, so the contents never have to be scanned.
 *
 * Shares the hamper order form, its request class and the photo routes.
 */
class SampleHamperController extends Controller
{
    public function __construct(
        private ChristmasOrderService $service,
        private CustomerRequestService $requests,
        private TillPinService $till,
    ) {}

    public function index(): View
    {
        $samples = $this->service->sampleHampers();

        return view('shop.christmas.samples.index', [
            'samples' => $samples,
            'tillStates' => $this->till->orderStates($samples),
        ]);
    }

    public function create(): View
    {
        return view('shop.christmas.form', [
            'order' => null,
            'hamper' => true,
            'sample' => true,
            'catalogue' => $this->catalogue(),
            'seedLines' => $this->seedLines(null),
        ]);
    }

    public function store(ChristmasOrderRequest $request): RedirectResponse
    {
        $sample = $this->service->createSample($request->orderPayload(), $request->itemsPayload(), $request->user());

        return redirect()
            ->route('customer-requests.christmas.samples.show', $sample)
            ->with('success', "Sample hamper \"{$sample->customer_name}\" saved.");
    }

    public function show(CustomerRequest $order): View
    {
        $this->samplesOnly($order);

        $order->load(['items', 'creator']);

        return view('shop.christmas.samples.show', [
            'order' => $order,
            'till' => $this->till->card($order),
            'images' => $this->service->imageUrls($order->items->pluck('product_code')->all()),
            'contents' => $order->items->reject(fn (CustomerRequestItem $item) => $item->section === CustomerRequestItem::SECTION_HAMPER)->values(),
        ]);
    }

    public function edit(CustomerRequest $order): View
    {
        $this->samplesOnly($order);

        $order->load('items');

        return view('shop.christmas.form', [
            'order' => $order,
            'hamper' => true,
            'sample' => true,
            'catalogue' => $this->catalogue(),
            'seedLines' => $this->seedLines($order),
        ]);
    }

    public function update(ChristmasOrderRequest $request, CustomerRequest $order): RedirectResponse
    {
        $this->samplesOnly($order);

        try {
            $this->service->update($order, $request->orderPayload(), $request->itemsPayload(), $request->user());
        } catch (DomainException $e) {
            return back()->withInput()->withErrors(['items' => $e->getMessage()]);
        }

        return redirect()
            ->route('customer-requests.christmas.samples.show', $order)
            ->with('success', "Sample hamper \"{$order->customer_name}\" updated.");
    }

    /** Take a sample off the list once it is no longer made up. Its tickets and photo are kept. */
    public function retire(Request $request, CustomerRequest $order): RedirectResponse
    {
        $this->samplesOnly($order);

        if ($this->till->livePin($order) !== null) {
            return back()->with('error', 'This sample still has a ticket on the till. Remove that first.');
        }

        $this->requests->cancel($order, $request->user());

        return redirect()
            ->route('customer-requests.christmas.samples.index')
            ->with('success', "Sample hamper \"{$order->customer_name}\" retired.");
    }

    private function samplesOnly(CustomerRequest $order): void
    {
        abort_unless($order->isHamperSample(), 404);
    }

    /**
     * Cheese with prices, as on the hamper order form; the rest comes from the search.
     *
     * @return list<array<string, mixed>>
     */
    private function catalogue(): array
    {
        return $this->service->catalogue([CustomerRequestItem::SECTION_CHEESE], true);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function seedLines(?CustomerRequest $order): array
    {
        return $this->service->formLines($order);
    }
}
