<?php

namespace Tests\Feature;

use App\Models\OrderItem;
use App\Models\OrderSession;
use App\Models\SalesDailySummary;
use App\Models\User;
use App\Repositories\SalesRepository;
use App\Services\ChristmasSalesService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The opt-in "Christmas sales" toggle on the order review and comparison pages:
 * weekly units per product over the last two Christmases, served per order.
 */
class OrderChristmasSalesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->withRole('admin')->create();
        $this->internalSales([]);
    }

    /**
     * What the till says went to the Coffee and Kitchen departments. Those tickets
     * live in the POS database, which the tests do not have.
     *
     * @param  array<int, array{0: string, 1: string, 2: string, 3: float}>  $rows  product, department, date, units
     */
    private function internalSales(array $rows): void
    {
        $this->partialMock(SalesRepository::class, function ($mock) use ($rows) {
            $mock->shouldReceive('getInternalCustomerDailySales')->andReturnUsing(
                fn (array $productIds, Carbon $start, Carbon $end) => collect($rows)
                    ->filter(fn ($row) => in_array($row[0], $productIds, true) && Carbon::parse($row[2])->betweenIncluded($start, $end))
                    ->map(fn ($row) => (object) ['product_id' => $row[0], 'customer_name' => $row[1], 'sale_date' => $row[2], 'total_units' => $row[3]])
                    ->values()
            );
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function sale(string $productId, string $date, float $units): void
    {
        SalesDailySummary::create([
            'product_id' => $productId,
            'product_code' => 'C'.$productId,
            'product_name' => 'Product '.$productId,
            'category_id' => '001',
            'sale_date' => $date,
            'total_units' => $units,
            'total_revenue' => $units * 2,
            'transaction_count' => 1,
            'avg_price' => 2,
        ]);
    }

    /**
     * @param  array<int, string>  $productIds
     */
    private function orderWith(array $productIds): OrderSession
    {
        $session = OrderSession::create([
            'user_id' => $this->user->id,
            'supplier_id' => '5',
            'order_date' => '2026-12-09',
            'coverage_days' => 7,
            'coverage_ends_on' => '2026-12-15',
            'sales_history_weeks' => 8,
            'status' => 'draft',
        ]);

        foreach ($productIds as $i => $productId) {
            OrderItem::create([
                'order_session_id' => $session->id,
                'product_id' => $productId,
                // Zero-quantity candidate rows are shown on the review page too,
                // so they get the Christmas line as well.
                'suggested_quantity' => $i,
                'final_quantity' => $i,
                'final_cases' => $i,
                'case_units' => 1,
                'unit_cost' => 2,
                'total_cost' => $i * 2,
                'review_priority' => 'standard',
            ]);
        }

        return $session;
    }

    public function test_the_last_two_christmases_are_the_ones_already_past(): void
    {
        $service = app(ChristmasSalesService::class);

        $this->assertSame([2025, 2024], $service->years(Carbon::parse('2026-12-02')));
        $this->assertSame([2025, 2024], $service->years(Carbon::parse('2026-12-26')));
        // Once the window has closed, this year's Christmas is "last Christmas".
        $this->assertSame([2026, 2025], $service->years(Carbon::parse('2026-12-27')));
        $this->assertSame([2026, 2025], $service->years(Carbon::parse('2027-03-01')));
    }

    public function test_the_window_is_the_whole_weeks_overlapping_10_to_26_december(): void
    {
        $weeks = app(ChristmasSalesService::class)->weeksFor(2025);

        // 10 Dec 2025 is a Wednesday, 26 Dec a Friday: Mondays 8, 15 and 22 Dec.
        $this->assertSame(['2025-12-08', '2025-12-15', '2025-12-22'], array_map(fn ($w) => $w['start']->toDateString(), $weeks));
        $this->assertSame('2025-12-28', $weeks[2]['end']->toDateString());
        $this->assertSame(['08 Dec', '15 Dec', '22 Dec'], array_column($weeks, 'label'));
    }

    public function test_it_buckets_each_products_units_by_week_per_year_oldest_year_first(): void
    {
        Carbon::setTestNow('2026-12-02');

        $this->sale('P1', '2025-12-08', 4);     // first day of the first week
        $this->sale('P1', '2025-12-14', 6.5);   // last day of the first week
        $this->sale('P1', '2025-12-28', 2);     // last day of the last week
        $this->sale('P1', '2025-12-29', 100);   // outside
        $this->sale('P1', '2024-12-20', 3);     // 2024 weeks start 9, 16, 23 Dec
        $this->sale('P2', '2024-12-23', 2);
        $this->sale('P3', '2023-12-15', 9);     // too long ago
        $this->sale('P9', '2025-12-15', 9);     // not on this order

        $order = $this->orderWith(['P1', 'P2', 'P3', 'P4']);

        $response = $this->actingAs($this->user)->getJson(route('orders.christmas-sales', $order));

        $response->assertOk()->assertExactJson([
            'years' => [
                ['year' => 2024, 'weeks' => [
                    ['start' => '2024-12-09', 'label' => '09 Dec'],
                    ['start' => '2024-12-16', 'label' => '16 Dec'],
                    ['start' => '2024-12-23', 'label' => '23 Dec'],
                ]],
                ['year' => 2025, 'weeks' => [
                    ['start' => '2025-12-08', 'label' => '08 Dec'],
                    ['start' => '2025-12-15', 'label' => '15 Dec'],
                    ['start' => '2025-12-22', 'label' => '22 Dec'],
                ]],
            ],
            'window' => '10–26 Dec',
            'products' => [
                'P1' => ['2025' => [10.5, 0, 2], '2024' => [0, 3, 0]],
                'P2' => ['2024' => [0, 0, 2]],
            ],
            'internal' => ['coffee' => [], 'kitchen' => []],
        ]);
    }

    public function test_it_adds_what_went_to_the_coffee_and_kitchen_departments(): void
    {
        Carbon::setTestNow('2026-12-02');

        $this->sale('P1', '2025-12-09', 4);
        $this->internalSales([
            ['P1', 'Coffee', '2025-12-08', 30],
            ['P1', 'Coffee', '2025-12-14', 12.5],   // same week, another day
            ['P1', 'Coffee', '2025-12-28', 8],      // last day of the last week
            ['P1', 'Coffee', '2025-12-29', 100],    // outside
            ['P1', 'Kitchen', '2024-12-17', 3],
            ['P2', 'Kitchen', '2025-12-22', 6],     // went to the kitchen only, never sold
            ['P9', 'Coffee', '2025-12-15', 9],      // not on this order
        ]);

        $order = $this->orderWith(['P1', 'P2']);

        $this->actingAs($this->user)->getJson(route('orders.christmas-sales', $order))
            ->assertOk()
            ->assertJsonPath('products', ['P1' => ['2025' => [4, 0, 0]]])
            ->assertExactJsonStructure(['years', 'window', 'products', 'internal' => ['coffee', 'kitchen']])
            ->assertJsonPath('internal', [
                'coffee' => ['P1' => ['2025' => [42.5, 0, 8]]],
                'kitchen' => ['P1' => ['2024' => [0, 3, 0]], 'P2' => ['2025' => [0, 0, 6]]],
            ]);
    }

    public function test_an_order_with_no_christmas_sales_returns_an_empty_product_map(): void
    {
        Carbon::setTestNow('2026-12-02');

        $order = $this->orderWith(['P1']);

        $this->actingAs($this->user)->getJson(route('orders.christmas-sales', $order))
            ->assertOk()
            ->assertJson(['years' => [['year' => 2024], ['year' => 2025]], 'products' => []]);
    }

    public function test_guests_cannot_read_christmas_sales(): void
    {
        $order = $this->orderWith(['P1']);

        $this->getJson(route('orders.christmas-sales', $order))->assertUnauthorized();
    }

    public function test_the_fruit_and_veg_order_review_gets_every_fruit_and_veg_product(): void
    {
        Carbon::setTestNow('2026-12-17');

        SalesDailySummary::create(['product_id' => 'F1', 'product_code' => '2300', 'product_name' => 'Clementines', 'category_id' => 'SUB1',
            'sale_date' => '2024-12-20', 'total_units' => 3, 'total_revenue' => 6, 'transaction_count' => 1, 'avg_price' => 2]);
        SalesDailySummary::create(['product_id' => 'F1', 'product_code' => '2300', 'product_name' => 'Clementines Leaf', 'category_id' => 'SUB1',
            'sale_date' => '2025-12-22', 'total_units' => 5.5, 'total_revenue' => 11, 'transaction_count' => 1, 'avg_price' => 2]);
        SalesDailySummary::create(['product_id' => 'V1', 'product_code' => '2400', 'product_name' => 'Sprouts', 'category_id' => 'SUB2',
            'sale_date' => '2025-12-23', 'total_units' => 8, 'total_revenue' => 16, 'transaction_count' => 1, 'avg_price' => 2]);
        $this->sale('P1', '2025-12-23', 40);   // category 001: not fruit or veg

        $response = $this->actingAs($this->user)->getJson(route('fruit-veg.orders.christmas-sales'));

        $response->assertOk()
            ->assertJsonPath('years.1.year', 2025)
            ->assertJsonPath('window', '10–26 Dec')
            ->assertExactJson(array_merge($response->json(), [
                'products' => [
                    'F1' => ['2024' => [0, 3, 0], '2025' => [0, 0, 5.5]],
                    'V1' => ['2025' => [0, 0, 8]],
                ],
                'details' => [
                    // The name as last sold over a Christmas.
                    'F1' => ['name' => 'Clementines Leaf', 'code' => '2300', 'category' => 'SUB1'],
                    'V1' => ['name' => 'Sprouts', 'code' => '2400', 'category' => 'SUB2'],
                ],
            ]));
    }

    public function test_the_fruit_and_veg_christmas_sales_need_the_orders_permission(): void
    {
        $this->getJson(route('fruit-veg.orders.christmas-sales'))->assertUnauthorized();
    }
}
