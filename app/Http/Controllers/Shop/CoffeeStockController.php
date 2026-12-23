<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\CoffeeStockMovement;
use App\Services\CoffeeStock\CoffeeStockService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Shop > Coffee stock: note what is taken off the shelves for the coffee bar,
 * and see the till stock of everything on that list. All the rules are in
 * CoffeeStockService; every write answers with the fresh state of the screen.
 */
class CoffeeStockController extends Controller
{
    public function __construct(private CoffeeStockService $coffeeStock) {}

    public function index(Request $request): View
    {
        $user = $request->user();

        return view('shop.coffee-stock', [
            'canManage' => $user->hasPermission('coffee_stock.manage'),
            // A barista comes here from the KDS, not from Shop Home. A PIN
            // session cannot reach the KDS (config shop.pin_session_routes).
            'backUrl' => $user->isBarista() && session('auth_via') !== 'pin'
                ? route('kds.index')
                : route('shop.home'),
        ]);
    }

    public function state(): JsonResponse
    {
        return response()->json($this->coffeeStock->state());
    }

    public function take(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id' => 'required_without:code|string|max:255',
            'code' => 'required_without:product_id|string|max:64',
            'quantity' => 'nullable|numeric|min:0.001|max:999',
        ]);

        $quantity = (float) ($data['quantity'] ?? 1);

        return $this->answer(fn () => isset($data['product_id'])
            ? $this->coffeeStock->take($data['product_id'], $quantity, $request->user())
            : $this->coffeeStock->takeByCode($data['code'], $quantity, $request->user()));
    }

    public function undo(Request $request, CoffeeStockMovement $movement): JsonResponse
    {
        return $this->answer(fn () => $this->coffeeStock->undo($movement, $request->user()));
    }

    public function count(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id' => 'required|string|max:255',
            'count' => 'required|numeric|min:0|max:9999.99',
        ]);

        return $this->answer(fn () => $this->coffeeStock->setCount($data['product_id'], (float) $data['count'], $request->user()));
    }

    public function addProduct(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => 'required|string|max:64']);

        return $this->answer(fn () => $this->coffeeStock->addProduct($data['code'], $request->user()));
    }

    public function removeProduct(string $productId): JsonResponse
    {
        return $this->answer(fn () => $this->coffeeStock->removeProduct($productId));
    }

    /** Run a change; answer with the screen's new state, or 422 and the reason. */
    private function answer(callable $change): JsonResponse
    {
        try {
            $change();
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()] + $this->coffeeStock->state(), 422);
        }

        return response()->json($this->coffeeStock->state());
    }
}
