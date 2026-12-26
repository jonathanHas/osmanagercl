<?php

namespace Tests\Feature;

use App\Models\OrderItem;
use App\Models\OrderSession;
use App\Models\SalesDailySummary;
use App\Models\User;
use App\Repositories\SalesRepository;
use App\Services\SalesRangeService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The "Date range" control beside the Christmas sales toggle on the order
 * review and comparison pages: weekly units per product over any dates picked.
 */
class OrderRangeSalesTest extends TestCase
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

    private function sale(string $productId, string $date, float $units, string $category = '001'): void
    {
        SalesDailySummary::create([
            'product_id' => $productId,
            'product_code' => 'C'.$productId,
            'product_name' => 'Product '.$productId,
            'category_id' => $category,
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

    public function test_the_range_is_the_whole_weeks_it_overlaps(): void
    {
        // Wed 3 June to Tue 16 June 2026: the weeks of 1, 8 and 15 June.
        $weeks = app(SalesRangeService::class)->weeksBetween(Carbon::parse('2026-06-03'), Carbon::parse('2026-06-16'));

        $this->assertSame(['2026-06-01', '2026-06-08', '2026-06-15'], array_map(fn ($w) => $w['start']->toDateString(), $weeks));
        $this->assertSame('2026-06-21', end($weeks)['end']->toDateString());
    }

    public function test_it_buckets_each_products_units_by_week(): void
    {
        $order = $this->orderWith(['P1', 'P2', 'P3']);

        $this->sale('P1', '2026-06-01', 2);    // Monday of the first week, before the picked start
        $this->sale('P1', '2026-06-04', 1.5);
        $this->sale('P1', '2026-06-21', 4);    // Sunday of the last week, after the picked end
        $this->sale('P2', '2026-06-10', 7);
        $this->sale('P1', '2026-05-31', 50);   // the day before the first week
        $this->sale('P1', '2026-06-22', 50);   // the day after the last week
        $this->sale('P9', '2026-06-10', 9);    // not on the order

        $this->actingAs($this->user)
            ->getJson(route('orders.range-sales', [$order, 'from' => '2026-06-03', 'to' => '2026-06-16']))
            ->assertOk()
            ->assertExactJson([
                'period' => [
                    'from' => '2026-06-03',
                    'to' => '2026-06-16',
                    'label' => '3 Jun – 16 Jun 2026',
                    'weeks' => [
                        ['start' => '2026-06-01', 'label' => '01 Jun'],
                        ['start' => '2026-06-08', 'label' => '08 Jun'],
                        ['start' => '2026-06-15', 'label' => '15 Jun'],
                    ],
                ],
                'products' => [
                    'P1' => [3.5, 0, 4],
                    'P2' => [0, 7, 0],
                ],
                'internal' => ['coffee' => [], 'kitchen' => []],
            ]);
    }

    public function test_it_adds_what_went_to_the_coffee_and_kitchen_departments(): void
    {
        $order = $this->orderWith(['P1', 'P2']);
        $this->internalSales([
            ['P1', 'Coffee', '2026-06-02', 10],
            ['P1', 'Coffee', '2026-06-05', 5],
            ['P1', 'Coffee', '2026-06-09', 3],
            ['P2', 'Kitchen', '2026-06-12', 1],
            ['P1', 'Coffee', '2026-07-01', 99],
        ]);

        $this->actingAs($this->user)
            ->getJson(route('orders.range-sales', [$order, 'from' => '2026-06-01', 'to' => '2026-06-14']))
            ->assertOk()
            ->assertJsonPath('products', [])
            ->assertJsonPath('internal.coffee.P1', [15, 3])
            ->assertJsonPath('internal.kitchen.P2', [0, 1])
            ->assertJsonMissingPath('internal.coffee.P2');
    }

    public function test_a_range_across_new_year_names_both_years(): void
    {
        $order = $this->orderWith(['P1']);

        $this->actingAs($this->user)
            ->getJson(route('orders.range-sales', [$order, 'from' => '2025-12-29', 'to' => '2026-01-04']))
            ->assertOk()
            ->assertJsonPath('period.label', '29 Dec 2025 – 4 Jan 2026')
            ->assertJsonCount(1, 'period.weeks');
    }

    public function test_the_dates_must_be_in_order_and_no_more_than_26_weeks(): void
    {
        $order = $this->orderWith(['P1']);
        $this->actingAs($this->user);

        $this->getJson(route('orders.range-sales', $order))->assertJsonValidationErrors(['from', 'to']);
        $this->getJson(route('orders.range-sales', [$order, 'from' => '2026-06-10', 'to' => '2026-06-01']))
            ->assertJsonValidationErrors(['to']);
        $this->getJson(route('orders.range-sales', [$order, 'from' => '2026-01-05', 'to' => '2026-07-06']))
            ->assertJsonValidationErrors(['to' => 'Pick a range of 26 weeks or less.']);
        // Exactly 26 weeks: Monday 5 January to Sunday 5 July 2026.
        $this->getJson(route('orders.range-sales', [$order, 'from' => '2026-01-05', 'to' => '2026-07-05']))
            ->assertOk()
            ->assertJsonCount(26, 'period.weeks');
    }

    public function test_guests_cannot_read_range_sales(): void
    {
        $order = $this->orderWith(['P1']);

        $this->getJson(route('orders.range-sales', [$order, 'from' => '2026-06-01', 'to' => '2026-06-07']))->assertUnauthorized();
        $this->getJson(route('fruit-veg.orders.range-sales', ['from' => '2026-06-01', 'to' => '2026-06-07']))->assertUnauthorized();
    }

    public function test_the_fruit_and_veg_order_review_gets_every_fruit_and_veg_product(): void
    {
        $this->sale('F1', '2026-06-02', 3, 'SUB1');
        $this->sale('F1', '2026-06-03', 2.5, 'SUB1');
        $this->sale('V1', '2026-06-09', 8, 'SUB2');
        $this->sale('P1', '2026-06-09', 40);   // category 001: not fruit or veg

        $this->actingAs($this->user)
            ->getJson(route('fruit-veg.orders.range-sales', ['from' => '2026-06-01', 'to' => '2026-06-14']))
            ->assertOk()
            ->assertJsonPath('products', ['F1' => [5.5, 0], 'V1' => [0, 8]])
            ->assertJsonMissingPath('internal');
    }
}
