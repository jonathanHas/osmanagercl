<?php

namespace Tests\Feature;

use App\Models\OrderItem;
use App\Models\OrderSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Create draft order from picked lines" on the comparison page.
 *
 * Like OrderDifferenceCreationTest, the write path never touches the POS
 * connection and the response is a redirect, so no PRODUCTS scaffolding is
 * needed and the redirect is not followed.
 */
class OrderSelectionCreationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->withRole('admin')->create();
    }

    /**
     * @param  array<int, array{string, float, int}>  $items  [product_id, final_quantity, case_units]
     */
    private function orderSession(string $supplierId, array $items): OrderSession
    {
        $session = OrderSession::create([
            'user_id' => $this->user->id,
            'supplier_id' => $supplierId,
            'order_date' => '2026-09-15',
            'coverage_days' => 7,
            'coverage_ends_on' => '2026-09-21',
            'sales_history_weeks' => 8,
            'status' => 'draft',
        ]);

        foreach ($items as [$productId, $quantity, $caseUnits]) {
            OrderItem::create([
                'order_session_id' => $session->id,
                'product_id' => $productId,
                'suggested_quantity' => $quantity,
                'final_quantity' => $quantity,
                'final_cases' => $caseUnits > 1 ? $quantity / $caseUnits : $quantity,
                'case_units' => $caseUnits,
                'unit_cost' => 2.00,
                'total_cost' => $quantity * 2.00,
                'review_priority' => 'standard',
                'context_data' => ['current_stock' => 3, 'weekly_sales' => [['label' => 'W1', 'units' => 4]]],
            ]);
        }

        return $session->fresh();
    }

    private function line(OrderSession $session, string $productId): OrderItem
    {
        return $session->items()->where('product_id', $productId)->firstOrFail();
    }

    /**
     * @param  array<int, int>  $items
     * @param  array<string, mixed>  $overrides
     */
    private function postSelection(OrderSession $a, OrderSession $b, array $items, array $overrides = [])
    {
        return $this->actingAs($this->user)->post(route('orders.compare.selection'), array_merge([
            'a' => $a->id,
            'b' => $b->id,
            'items' => $items,
            'order_date' => '2026-09-22',
        ], $overrides));
    }

    public function test_it_creates_a_draft_from_lines_of_both_orders_at_their_own_quantities(): void
    {
        $a = $this->orderSession('5', [['P1', 12, 1], ['P2', 24, 12], ['P3', 5, 1]]);
        $b = $this->orderSession('5', [['P1', 8, 1], ['P4', 6, 6]]);

        $response = $this->postSelection($a, $b, [
            $this->line($a, 'P2')->id,   // only in A
            $this->line($b, 'P1')->id,   // in both, B's quantity chosen
            $this->line($b, 'P4')->id,   // only in B
        ]);

        $new = OrderSession::latest('id')->first();

        $response->assertRedirect(route('orders.show', $new));
        $response->assertSessionHas('success');

        $this->assertSame('draft', $new->status);
        $this->assertSame('5', $new->supplier_id);
        $this->assertSame($this->user->id, $new->user_id);
        $this->assertSame('2026-09-22', $new->order_date->toDateString());
        $this->assertSame('2026-09-28', $new->coverage_ends_on->toDateString());
        $this->assertFalse($new->christmas_comparison_enabled);
        $this->assertStringContainsString("2 from #{$b->id}", $new->notes);
        $this->assertStringContainsString("1 from #{$a->id}", $new->notes);

        $this->assertSame(3, $new->total_items);
        $this->assertEquals(76.00, (float) $new->total_value);   // (24 + 8 + 6) units at 2.00

        // Quantities are copied, not differenced or re-rounded.
        $this->assertDatabaseHas('order_items', ['order_session_id' => $new->id, 'product_id' => 'P2', 'final_quantity' => 24.000, 'final_cases' => 2.000, 'case_units' => 12]);
        $this->assertDatabaseHas('order_items', ['order_session_id' => $new->id, 'product_id' => 'P1', 'final_quantity' => 8.000]);
        $this->assertDatabaseHas('order_items', ['order_session_id' => $new->id, 'product_id' => 'P4', 'final_quantity' => 6.000, 'final_cases' => 1.000]);
        $this->assertDatabaseMissing('order_items', ['order_session_id' => $new->id, 'product_id' => 'P3']);

        $copied = $new->items()->where('product_id', 'P1')->first();
        $this->assertFalse((bool) $copied->auto_approved);
        $this->assertFalse((bool) $copied->added_via_search);
        $this->assertSame(3, $copied->context_data['current_stock']);
        $this->assertSame('order_selection', $copied->context_data['derived_from']['type']);
        $this->assertSame($b->id, $copied->context_data['derived_from']['order_session_id']);
    }

    public function test_a_line_can_be_picked_as_the_difference_between_the_two_orders(): void
    {
        // A is the larger order: P1 6 vs 4 (units), P2 60 vs 35 (12-packs), P3 only in A.
        $a = $this->orderSession('5', [['P1', 6, 1], ['P2', 60, 12], ['P3', 5, 1]]);
        $b = $this->orderSession('5', [['P1', 4, 1], ['P2', 35, 12]]);

        $response = $this->postSelection($a, $b, [$this->line($a, 'P3')->id], [
            'differences' => [$this->line($a, 'P1')->id, $this->line($a, 'P2')->id],
        ]);

        $new = OrderSession::latest('id')->first();

        $response->assertRedirect(route('orders.show', $new));
        $this->assertSame(3, $new->total_items);
        $this->assertStringContainsString('2 as the difference', $new->notes);

        $this->assertDatabaseHas('order_items', ['order_session_id' => $new->id, 'product_id' => 'P3', 'final_quantity' => 5.000]);
        $this->assertDatabaseHas('order_items', ['order_session_id' => $new->id, 'product_id' => 'P1', 'final_quantity' => 2.000]);
        // A 25-unit gap on a 12-pack rounds up to 3 cases, as the difference card does.
        $this->assertDatabaseHas('order_items', ['order_session_id' => $new->id, 'product_id' => 'P2', 'final_quantity' => 36.000, 'final_cases' => 3.000]);

        $difference = $new->items()->where('product_id', 'P1')->first();
        $this->assertSame('order_difference', $difference->context_data['derived_from']['type']);
        $this->assertEquals(2.0, $difference->context_data['derived_from']['raw_shortfall']);
    }

    public function test_differences_alone_make_an_order(): void
    {
        $a = $this->orderSession('5', [['P1', 6, 1]]);
        $b = $this->orderSession('5', [['P1', 4, 1]]);

        $this->postSelection($a, $b, [], ['differences' => [$this->line($a, 'P1')->id]])
            ->assertSessionHasNoErrors();

        $new = OrderSession::latest('id')->first();
        $this->assertDatabaseHas('order_items', ['order_session_id' => $new->id, 'product_id' => 'P1', 'final_quantity' => 2.000]);
    }

    public function test_a_difference_the_other_order_already_covers_is_refused(): void
    {
        $a = $this->orderSession('5', [['P1', 4, 1]]);
        $b = $this->orderSession('5', [['P1', 6, 1]]);

        $response = $this->postSelection($a, $b, [], ['differences' => [$this->line($a, 'P1')->id]]);

        $response->assertSessionHas('error');
        $this->assertSame(2, OrderSession::count());
    }

    public function test_a_product_picked_as_a_line_and_as_a_difference_is_refused(): void
    {
        $a = $this->orderSession('5', [['P1', 6, 1]]);
        $b = $this->orderSession('5', [['P1', 4, 1]]);

        $response = $this->postSelection($a, $b, [$this->line($b, 'P1')->id], [
            'differences' => [$this->line($a, 'P1')->id],
        ]);

        $response->assertSessionHas('error');
        $this->assertSame(2, OrderSession::count());
    }

    public function test_it_refuses_lines_that_belong_to_another_order(): void
    {
        $a = $this->orderSession('5', [['P1', 12, 1]]);
        $b = $this->orderSession('5', [['P2', 8, 1]]);
        $other = $this->orderSession('5', [['P3', 8, 1]]);

        $response = $this->postSelection($a, $b, [$this->line($a, 'P1')->id, $this->line($other, 'P3')->id]);

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $this->assertSame(3, OrderSession::count());
    }

    public function test_zero_quantity_candidate_rows_cannot_be_picked(): void
    {
        $a = $this->orderSession('5', [['P1', 12, 1], ['P2', 0, 1]]);
        $b = $this->orderSession('5', [['P3', 8, 1]]);

        $response = $this->postSelection($a, $b, [$this->line($a, 'P2')->id]);

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $this->assertSame(2, OrderSession::count());
    }

    public function test_a_product_picked_from_both_orders_is_refused(): void
    {
        $a = $this->orderSession('5', [['P1', 12, 1]]);
        $b = $this->orderSession('5', [['P1', 8, 1]]);

        $response = $this->postSelection($a, $b, [$this->line($a, 'P1')->id, $this->line($b, 'P1')->id]);

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $this->assertSame(2, OrderSession::count());
    }

    public function test_it_refuses_orders_from_different_suppliers(): void
    {
        $a = $this->orderSession('5', [['P1', 12, 1]]);
        $b = $this->orderSession('44', [['P2', 8, 1]]);

        $response = $this->postSelection($a, $b, [$this->line($a, 'P1')->id]);

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $this->assertSame(2, OrderSession::count());
    }

    public function test_at_least_one_line_must_be_picked(): void
    {
        $a = $this->orderSession('5', [['P1', 12, 1]]);
        $b = $this->orderSession('5', [['P2', 8, 1]]);

        $this->postSelection($a, $b, [])->assertSessionHasErrors('items');

        $this->assertSame(2, OrderSession::count());
    }

    public function test_guests_cannot_create_orders_from_picked_lines(): void
    {
        $a = $this->orderSession('5', [['P1', 12, 1]]);
        $b = $this->orderSession('5', [['P2', 8, 1]]);

        $response = $this->post(route('orders.compare.selection'), [
            'a' => $a->id,
            'b' => $b->id,
            'items' => [$this->line($a, 'P1')->id],
            'order_date' => '2026-09-22',
        ]);

        $response->assertRedirect(route('login'));
        $this->assertSame(2, OrderSession::count());
    }
}
