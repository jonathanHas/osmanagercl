<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\TillBasket;
use App\Models\TillBasketLine;
use App\Models\TillPin;
use App\Services\Shop\ProductImageUrls;
use App\Services\Till\PinnedTicketList;
use App\Services\Till\TillBasketService;
use App\Services\Till\TillCatalogue;
use App\Services\Till\TillPinService;
use App\Services\Till\TillScreen;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/**
 * The Till section: build a basket (scanned on a phone, or rung up on the
 * till-style screen) and send it to the till's pinned tickets; and the list of
 * everything pinned there. Thin: baskets are TillBasketService's, the till's
 * pinned list is TillPinService's, what the screen shows is TillScreen's.
 *
 * Every basket endpoint answers with the basket as the screen draws it. A
 * refusal (a rule, or the till out of reach) is a 422 with `message`.
 */
class TillController extends Controller
{
    public function __construct(
        private TillBasketService $baskets,
        private TillPinService $pins,
        private TillScreen $screen,
        private TillCatalogue $catalogue,
    ) {}

    public function index(Request $request): View
    {
        $error = null;
        $categories = [];
        $today = [];
        $basket = null;

        try {
            $categories = $this->catalogue->categories();
            $today = $this->screen->today($request->user());

            $open = $request->filled('basket')
                ? TillBasket::query()->current()->find($request->integer('basket'))
                : null;
            $basket = $open === null ? null : $this->screen->basket($open);
        } catch (Throwable $e) {
            report($e);
            $error = 'The till could not be reached. Try again in a moment.';
        }

        return view('shop.till', [
            'enabled' => $this->pins->enabled(),
            'error' => $error,
            'categories' => $categories,
            'today' => $today,
            'basket' => $basket,
            'canSeePinned' => $request->user()->hasPermission('till.pins.view'),
        ]);
    }

    /** The product buttons of one category, with a picture where there is one. */
    public function products(Request $request, ProductImageUrls $images): JsonResponse
    {
        $data = $request->validate(['category' => ['required', 'string', 'max:255']]);

        return $this->answer(function () use ($data, $images) {
            $products = $this->catalogue->products($data['category']);
            $urls = $images->byCode(array_column($products, 'code'));

            return ['products' => array_map(
                fn (array $product) => $product + ['image_url' => $urls[$product['code']] ?? null],
                $products,
            )];
        });
    }

    public function show(TillBasket $basket): JsonResponse
    {
        return $this->answer(fn () => ['basket' => $this->screen->basket($basket)]);
    }

    /**
     * A scanned or typed barcode, or a product picked by name. A counted
     * product goes straight in; anything else comes back as a question for the
     * screen: a weight, a case, or a barcode nothing was found for.
     */
    public function scan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'basket' => ['nullable', 'integer'],
            'code' => ['required', 'string', 'max:80'],
            'label' => ['nullable', 'string', 'max:80'],
            'quantity' => ['nullable', 'numeric', 'gt:0', 'max:'.TillBasketService::MAX_QUANTITY],
        ]);

        return $this->answer(function () use ($data, $request) {
            $found = $this->baskets->lookup($data['code']);

            $product = $found['product'] === null ? null : [
                'code' => (string) $found['product']->CODE,
                'name' => (string) $found['product']->NAME,
                'by_weight' => $found['by_weight'],
                'price' => $this->catalogue->price($found['product']),
            ];

            if ($found['status'] === TillBasketService::UNKNOWN) {
                return ['result' => 'unknown', 'code' => $found['code']];
            }

            if ($found['status'] === TillBasketService::OUTER) {
                return ['result' => 'case', 'code' => $found['code'], 'product' => $product, 'case_units' => $found['case_units']];
            }

            // A weight is never guessed: without one the screen asks for it.
            if ($found['by_weight'] && ! isset($data['quantity'])) {
                return ['result' => 'weigh', 'product' => $product];
            }

            $basket = $this->basketFor($request, $data['basket'] ?? null, $data['label'] ?? null);
            $line = $this->baskets->add($basket, $product['code'], (float) ($data['quantity'] ?? 1), $request->user());

            return ['result' => 'added', 'line' => $line->id, 'basket' => $this->screen->basket($basket)];
        });
    }

    /** Keep a barcode nothing was found for; it goes on the ticket as a €0 line. */
    public function unknown(Request $request): JsonResponse
    {
        $data = $request->validate([
            'basket' => ['nullable', 'integer'],
            'barcode' => ['required', 'string', 'max:60'],
            'label' => ['nullable', 'string', 'max:80'],
        ]);

        return $this->answer(function () use ($data, $request) {
            $basket = $this->basketFor($request, $data['basket'] ?? null, $data['label'] ?? null);
            $line = $this->baskets->addUnknown($basket, $data['barcode'], $request->user());

            return ['result' => 'added', 'line' => $line->id, 'basket' => $this->screen->basket($basket)];
        });
    }

    public function updateLine(Request $request, TillBasket $basket, TillBasketLine $line): JsonResponse
    {
        $data = $request->validate(['quantity' => ['required', 'numeric', 'min:0', 'max:'.TillBasketService::MAX_QUANTITY]]);

        return $this->answer(function () use ($data, $basket, $line) {
            $this->baskets->setQuantity($line, (float) $data['quantity']);

            return ['basket' => $this->screen->basket($basket)];
        });
    }

    public function removeLine(TillBasket $basket, TillBasketLine $line): JsonResponse
    {
        return $this->answer(function () use ($basket, $line) {
            $this->baskets->remove($line);

            return ['basket' => $this->screen->basket($basket)];
        });
    }

    public function rename(Request $request, TillBasket $basket): JsonResponse
    {
        $data = $request->validate(['label' => ['nullable', 'string', 'max:80']]);

        return $this->answer(function () use ($data, $basket) {
            $this->baskets->rename($basket, $data['label'] ?? null);

            return ['basket' => $this->screen->basket($basket)];
        });
    }

    public function send(Request $request, TillBasket $basket): JsonResponse
    {
        return $this->answer(function () use ($request, $basket) {
            $this->pins->pushBasket($basket, $request->user());

            return $this->sent($request, $basket);
        });
    }

    /** Rewrite the ticket on the till with the basket as it is now. */
    public function update(Request $request, TillBasket $basket): JsonResponse
    {
        return $this->answer(function () use ($request, $basket) {
            $pin = $this->livePin($basket);

            if (! $this->pins->refresh($pin, $request->user())) {
                throw new DomainException('A till has just opened this ticket, so it was not changed. Tell them what to add.');
            }

            return $this->sent($request, $basket);
        });
    }

    /** Take the basket's ticket off the pinned list; the basket itself stays. */
    public function takeBack(Request $request, TillBasket $basket): JsonResponse
    {
        return $this->answer(function () use ($request, $basket) {
            $this->pins->remove($this->livePin($basket), $request->user());

            return $this->sent($request, $basket);
        });
    }

    public function abandon(Request $request, TillBasket $basket): JsonResponse
    {
        return $this->answer(function () use ($request, $basket) {
            $this->baskets->abandon($basket);

            return ['today' => $this->screen->today($request->user())];
        });
    }

    /** Everything on the till's pinned list, ours and the till's own. Read only. */
    public function pinned(Request $request, PinnedTicketList $list): View
    {
        $from = in_array($request->query('from'), ['osm', 'till'], true) ? $request->query('from') : 'all';
        $tickets = [];
        $error = null;

        try {
            $tickets = $list->all();
        } catch (Throwable $e) {
            report($e);
            $error = 'The till could not be reached. Try again in a moment.';
        }

        $ours = array_values(array_filter($tickets, fn (array $ticket) => $ticket['pin'] !== null));
        $tills = array_values(array_filter($tickets, fn (array $ticket) => $ticket['pin'] === null));

        return view('shop.till-pinned', [
            'error' => $error,
            'from' => $from,
            'tickets' => match ($from) {
                'osm' => $ours,
                'till' => $tills,
                default => $tickets,
            },
            'counts' => ['all' => count($tickets), 'osm' => count($ours), 'till' => count($tills)],
            'waiting' => array_sum(array_map(fn (array $ticket) => (float) ($ticket['total'] ?? 0), $tickets)),
            'canUseTill' => $request->user()->hasPermission('till.use'),
            'now' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function sent(Request $request, TillBasket $basket): array
    {
        return ['basket' => $this->screen->basket($basket), 'today' => $this->screen->today($request->user())];
    }

    private function livePin(TillBasket $basket): TillPin
    {
        return TillPin::query()->live()->where('till_basket_id', $basket->id)->latest('id')->first()
            ?? throw new DomainException('This basket is not on the till.');
    }

    /** The basket being worked on, or a new one for the first thing added. */
    private function basketFor(Request $request, ?int $id, ?string $label): TillBasket
    {
        if ($id !== null) {
            return TillBasket::query()->current()->find($id)
                ?? throw new DomainException('That basket is no longer open. Start a new one.');
        }

        return $this->baskets->open($request->user(), $label);
    }

    private function answer(callable $work): JsonResponse
    {
        try {
            return response()->json($work());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'The till could not be reached. Try again in a moment.'], 422);
        }
    }
}
