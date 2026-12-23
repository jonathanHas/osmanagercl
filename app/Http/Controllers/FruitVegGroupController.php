<?php

namespace App\Http\Controllers;

use App\Models\FruitVegGroup;
use App\Services\FruitVegGroupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Editing the hand-made product groups on the F&V order review. Every action
 * answers with the full product => group map, which the page redraws from.
 */
class FruitVegGroupController extends Controller
{
    public function __construct(private FruitVegGroupService $groups) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'product_ids' => 'required|array|min:1',
            'product_ids.*' => 'required|string|exists:App\Models\Product,ID',
        ]);

        $this->groups->assign($validated['name'], $validated['product_ids']);

        return $this->map();
    }

    public function remove(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_ids' => 'required|array|min:1',
            'product_ids.*' => 'required|string',
        ]);

        $this->groups->remove($validated['product_ids']);

        return $this->map();
    }

    public function update(Request $request, FruitVegGroup $group): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique(FruitVegGroup::class, 'name')->ignore($group->id)],
        ], [
            'name.unique' => 'There is already a group with that name.',
        ]);

        $this->groups->rename($group, $validated['name']);

        return $this->map();
    }

    public function destroy(FruitVegGroup $group): JsonResponse
    {
        $this->groups->delete($group);

        return $this->map();
    }

    private function map(): JsonResponse
    {
        return response()->json(['groups' => (object) $this->groups->all()]);
    }
}
