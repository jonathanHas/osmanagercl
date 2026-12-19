<?php

namespace Tests\Feature;

use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\User;
use App\Services\ProductSearch\ProductSearchVocabulary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\CreatesProductSearchPosTables;
use Tests\TestCase;

/**
 * `with_incoming=1` on the product search: quantities on delivery dockets that
 * Receiving has not completed, inside the incoming window.
 */
class ProductSearchIncomingTest extends TestCase
{
    use CreatesProductSearchPosTables;
    use RefreshDatabase;

    /** @var array<string, string> */
    protected array $ids;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-19 10:00:00');

        $this->createProductSearchPosTables();
        $this->ids = $this->seedProductSearchFixture();
        Cache::forget(ProductSearchVocabulary::CACHE_KEY);
    }

    protected function tearDown(): void
    {
        $this->dropProductSearchPosTables();
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return array<string, mixed>|null */
    private function incoming(array $params = ['with_incoming' => 1]): ?array
    {
        $response = $this->actingAs(User::factory()->withRole('admin')->create())
            ->getJson(route('api.products.search', ['q' => '8721325594341'] + $params))
            ->assertOk();

        $this->assertSame($this->ids['P1'], $response->json('data.0.id'));

        return $response->json('data.0.incoming');
    }

    private function docket(string $date, string $status = 'draft', array $line = []): Delivery
    {
        static $n = 0;

        $delivery = Delivery::create([
            'delivery_number' => 'DEL-IN-'.(++$n),
            'supplier_id' => 5,
            'delivery_date' => $date,
            'status' => $status,
        ]);

        DeliveryItem::create($line + [
            'delivery_id' => $delivery->id,
            'supplier_code' => '5004482',
            'description' => 'Line',
            'units_per_case' => 6,
            'unit_cost' => 1.00,
            'ordered_quantity' => 12,
            'invoice_delivered_quantity' => 12,
            'unit_ordered_quantity' => 12,
            'total_cost' => 12,
            'status' => 'pending',
            'product_id' => $this->ids['P1'],
        ]);

        return $delivery;
    }

    public function test_incoming_is_null_unless_asked_for(): void
    {
        $this->docket('2026-12-18');

        $this->assertNull($this->incoming([]));
    }

    public function test_recent_unreceived_dockets_are_summed(): void
    {
        $first = $this->docket('2026-12-15');
        $this->docket('2026-12-18', 'receiving', ['invoice_delivered_quantity' => 6]);

        $incoming = $this->incoming();

        $this->assertEquals(18, $incoming['units']);
        $this->assertCount(2, $incoming['dockets']);
        $this->assertSame($first->id, $incoming['dockets'][0]['id']);
        $this->assertSame('2026-12-15', $incoming['dockets'][0]['delivery_date']);
        $this->assertEquals(12, $incoming['dockets'][0]['units']);
        $this->assertEquals(6, $incoming['dockets'][1]['units']);
    }

    public function test_received_cancelled_and_old_dockets_do_not_count(): void
    {
        $this->docket('2026-12-18', 'completed');
        $this->docket('2026-12-18', 'cancelled');
        $this->docket('2026-12-08'); // 11 days old: outside the 10-day window

        $this->assertNull($this->incoming());

        $this->docket('2026-12-09'); // exactly 10 days old

        $this->assertEquals(12, $this->incoming()['units']);
    }

    public function test_window_comes_from_config(): void
    {
        $this->docket('2026-12-08');
        config(['deliveries.incoming_window_days' => 30]);

        $this->assertEquals(12, $this->incoming()['units']);
    }

    public function test_a_line_the_supplier_did_not_deliver_counts_nothing(): void
    {
        $this->docket('2026-12-18', 'draft', ['invoice_delivered_quantity' => 0]);

        $this->assertNull($this->incoming());
    }

    public function test_units_already_received_are_taken_off(): void
    {
        $this->docket('2026-12-18', 'receiving', ['unit_received_quantity' => 5]);

        $this->assertEquals(7, $this->incoming()['units']);
    }

    public function test_weighed_lines_use_their_weight(): void
    {
        $this->docket('2026-12-18', 'draft', [
            'invoice_delivered_quantity' => 1,
            'is_weight_based' => true,
            'total_weight' => 4.5,
        ]);

        $this->assertEquals(4.5, $this->incoming()['units']);
    }

    public function test_arrival_day_is_returned_and_sets_the_window(): void
    {
        // Docket dated 20 days ago, lorry due the day after tomorrow: still incoming.
        $late = $this->docket('2026-11-29');
        $late->update(['expected_date' => '2026-12-21']);

        $incoming = $this->incoming();

        $this->assertEquals(12, $incoming['units']);
        $this->assertSame('2026-12-21', $incoming['dockets'][0]['expected_date']);

        // Recent docket date, but it was due 11 days ago: dropped.
        $late->update(['delivery_date' => '2026-12-18', 'expected_date' => '2026-12-08']);

        $this->assertNull($this->incoming());
    }

    public function test_arrival_day_can_be_set_and_cleared_on_a_docket(): void
    {
        $docket = $this->docket('2026-12-18');
        $user = User::factory()->withRole('admin')->create();

        $this->actingAs($user)->post(route('deliveries.expected-date', $docket), ['expected_date' => '2026-12-21'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('2026-12-21', $docket->fresh()->expected_date->toDateString());

        $this->actingAs($user)->post(route('deliveries.expected-date', $docket), ['expected_date' => ''])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($docket->fresh()->expected_date);

        $this->actingAs($user)->post(route('deliveries.expected-date', $docket), ['expected_date' => 'monday-ish'])
            ->assertSessionHasErrors('expected_date');
    }
}
