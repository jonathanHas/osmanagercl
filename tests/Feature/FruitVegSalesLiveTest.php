<?php

namespace Tests\Feature;

use App\Models\SalesDailySummary;
use App\Models\SalesImportLog;
use App\Models\User;
use App\Services\FruitVegSalesService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesDepositPosTables;
use Tests\TestCase;

/**
 * The F&V sales page (/fruit-veg/sales): finished days from sales_daily_summary, today
 * (and any day the import has not settled) straight from the till, each day counted once.
 */
class FruitVegSalesLiveTest extends TestCase
{
    use CreatesDepositPosTables;
    use RefreshDatabase;

    private int $ticket = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // A Wednesday afternoon.
        Carbon::setTestNow('2026-10-14 15:00:00');

        $this->createDepositPosTables();
        DB::connection('pos')->getSchemaBuilder()->create('CUSTOMERS', function (Blueprint $table) {
            $table->string('ID')->primary();
            $table->string('NAME');
        });
        DB::connection('pos')->table('CUSTOMERS')->insert([
            ['ID' => 'cust-kitchen', 'NAME' => 'Kitchen'],
            ['ID' => 'cust-mary', 'NAME' => 'Mary'],
        ]);

        $this->posProduct('100', 'Apples', ['ID' => 'P1', 'CATEGORY' => 'SUB1']);
        $this->posProduct('200', 'Carrots', ['ID' => 'P2', 'CATEGORY' => 'SUB2']);
        $this->posProduct('900', 'Oat milk', ['ID' => 'P9', 'CATEGORY' => '001']);

        // Days up to yesterday were imported the morning after.
        $this->imported('2026-10-07', '2026-10-13', '2026-10-14 06:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function sell(string $productId, string $at, float $units, float $price = 2, ?string $customer = null): void
    {
        $id = 'T'.(++$this->ticket);
        $pos = DB::connection('pos');
        $pos->table('RECEIPTS')->insert(['ID' => $id, 'DATENEW' => $at]);
        $pos->table('TICKETS')->insert(['ID' => $id, 'TICKETID' => $this->ticket, 'CUSTOMER' => $customer]);
        $pos->table('TICKETLINES')->insert([
            'TICKET' => $id, 'LINE' => 0, 'PRODUCT' => $productId, 'UNITS' => $units, 'PRICE' => $price, 'TAXID' => '000',
        ]);
    }

    private function summary(string $id, string $code, string $name, string $category, string $date, float $units, float $price = 2): void
    {
        SalesDailySummary::create([
            'product_id' => $id, 'product_code' => $code, 'product_name' => $name, 'category_id' => $category,
            'sale_date' => $date, 'total_units' => $units, 'total_revenue' => $units * $price,
            'transaction_count' => 1, 'avg_price' => $price,
        ]);
    }

    private function imported(string $from, string $to, string $finishedAt): void
    {
        $log = SalesImportLog::create(['import_type' => 'daily', 'start_date' => $from, 'end_date' => $to, 'status' => 'completed']);
        $log->timestamps = false;
        $log->forceFill(['created_at' => $finishedAt, 'updated_at' => $finishedAt])->save();
    }

    private function report(string $from, string $to): array
    {
        return app(FruitVegSalesService::class)->report(Carbon::parse($from), Carbon::parse($to));
    }

    public function test_today_comes_from_the_till_and_finished_days_from_the_summary(): void
    {
        $this->summary('P1', '100', 'Apples', 'SUB1', '2026-10-12', 10);
        $this->summary('P2', '200', 'Carrots', 'SUB2', '2026-10-13', 4, 3);
        $this->summary('P9', '900', 'Oat milk', '001', '2026-10-13', 50);
        // Yesterday's till lines are already in the summary: they must not be added again.
        $this->sell('P2', '2026-10-13 11:00:00', 4, 3);

        $this->sell('P1', '2026-10-14 09:10:00', 3);
        $this->sell('P1', '2026-10-14 14:40:00', 1.5);
        $this->sell('P1', '2026-10-14 14:45:00', -0.5);                    // refund
        $this->sell('P2', '2026-10-14 10:00:00', 2, 3, 'cust-mary');       // account customer still counts
        $this->sell('P2', '2026-10-14 10:05:00', 20, 3, 'cust-kitchen');   // internal transfer
        $this->sell('P9', '2026-10-14 10:10:00', 6);                       // not fruit or veg

        $report = $this->report('2026-10-12', '2026-10-14');

        $days = array_column($report['daily_sales'], null, 'sale_date');
        $this->assertSame(['2026-10-12', '2026-10-13', '2026-10-14'], array_keys($days));
        $this->assertEqualsWithDelta(20.0, $days['2026-10-12']['daily_revenue'], 0.001);
        $this->assertEqualsWithDelta(12.0, $days['2026-10-13']['daily_revenue'], 0.001);
        $this->assertEqualsWithDelta(6.0, $days['2026-10-14']['daily_units'], 0.001);
        $this->assertEqualsWithDelta(14.0, $days['2026-10-14']['daily_revenue'], 0.001);
        $this->assertSame(2, $days['2026-10-14']['products_sold']);
        $this->assertTrue($days['2026-10-14']['partial']);
        $this->assertFalse($days['2026-10-13']['partial']);

        $products = array_column($report['sales'], null, 'product_id');
        $this->assertSame(['P1', 'P2'], array_keys($products)); // by revenue
        $this->assertEqualsWithDelta(14.0, $products['P1']['total_units'], 0.001);
        $this->assertEqualsWithDelta(4.0, $products['P1']['today_units'], 0.001);
        $this->assertEqualsWithDelta(6.0, $products['P2']['total_units'], 0.001);
        $this->assertEqualsWithDelta(2.0, $products['P2']['today_units'], 0.001);
        $this->assertSame('Vegetables', $products['P2']['category_name']);

        $this->assertEqualsWithDelta(46.0, $report['stats']['total_revenue'], 0.001);
        $this->assertSame(2, $report['stats']['unique_products']);
        $this->assertEqualsWithDelta(18.0, $report['stats']['category_breakdown']['Vegetables']['revenue'], 0.001);

        $this->assertTrue($report['live']['includes_today']);
        $this->assertSame('2026-10-14', $report['live']['live_from']);
        $this->assertSame('2026-10-14 14:45:00', $report['live']['last_sale_at']);
    }

    public function test_the_evening_import_of_today_is_not_counted_on_top_of_the_till(): void
    {
        // The 20:00 same-day import has written a partial row for today.
        Carbon::setTestNow('2026-10-14 20:30:00');
        $this->imported('2026-10-14', '2026-10-14', '2026-10-14 20:00:00');
        $this->summary('P1', '100', 'Apples', 'SUB1', '2026-10-14', 3);

        $this->sell('P1', '2026-10-14 09:10:00', 3);
        $this->sell('P1', '2026-10-14 20:10:00', 2);

        $report = $this->report('2026-10-14', '2026-10-14');

        $this->assertEqualsWithDelta(5.0, $report['stats']['total_units'], 0.001);
        $this->assertSame('2026-10-14', $report['live']['live_from']);
    }

    public function test_a_day_the_import_missed_is_read_from_the_till(): void
    {
        // Nothing settled the 13th: only the 7th to the 12th were imported.
        SalesImportLog::query()->delete();
        $this->imported('2026-10-07', '2026-10-12', '2026-10-13 06:00:00');
        $this->summary('P1', '100', 'Apples', 'SUB1', '2026-10-12', 10);
        $this->summary('P1', '100', 'Apples', 'SUB1', '2026-10-13', 1); // partial evening row

        $this->sell('P1', '2026-10-12 12:00:00', 10);
        $this->sell('P1', '2026-10-13 12:00:00', 1);
        $this->sell('P1', '2026-10-13 20:30:00', 7);

        $report = $this->report('2026-10-12', '2026-10-14');
        $days = array_column($report['daily_sales'], 'daily_units', 'sale_date');

        $this->assertSame('2026-10-13', $report['live']['live_from']);
        $this->assertEqualsWithDelta(10.0, $days['2026-10-12'], 0.001);
        $this->assertEqualsWithDelta(8.0, $days['2026-10-13'], 0.001);
    }

    public function test_today_so_far_is_set_beside_the_same_time_last_week(): void
    {
        $this->sell('P1', '2026-10-14 09:10:00', 3);
        $this->sell('P2', '2026-10-14 14:59:00', 1, 3);
        $this->sell('P1', '2026-10-07 10:00:00', 4);
        $this->sell('P1', '2026-10-07 17:00:00', 6); // later than now, last week

        $today = app(FruitVegSalesService::class)->todaySoFar();

        $this->assertEqualsWithDelta(9.0, $today['revenue'], 0.001);
        $this->assertSame(2, $today['products']);
        $this->assertSame('14:59', $today['last_sale_at']);
        $this->assertSame('Wed 7 Oct', $today['last_week']['label']);
        $this->assertEqualsWithDelta(8.0, $today['last_week']['revenue'], 0.001);
        $this->assertEqualsWithDelta(20.0, $today['last_week']['day_revenue'], 0.001);
    }

    public function test_the_page_and_its_endpoints_default_to_a_period_ending_today(): void
    {
        $this->summary('P1', '100', 'Apples', 'SUB1', '2026-10-13', 5);
        $this->sell('P1', '2026-10-14 09:10:00', 3);
        $admin = User::factory()->withRole('admin')->create();

        $this->actingAs($admin)->get(route('fruit-veg.sales'))->assertOk()->assertSee('Today so far');

        $data = $this->actingAs($admin)->getJson(route('fruit-veg.sales.data'))->assertOk()->json();
        $this->assertSame(['start' => '2026-09-15', 'end' => '2026-10-14', 'days' => 30], $data['date_range']);
        $this->assertEqualsWithDelta(8.0, $data['stats']['total_units'], 0.001);

        $daily = $this->actingAs($admin)
            ->getJson(route('fruit-veg.sales.product.daily', ['code' => '100', 'start_date' => '2026-10-13', 'end_date' => '2026-10-14']))
            ->assertOk()
            ->json();
        $this->assertSame([5, 3], array_map('intval', array_column($daily['daily_sales'], 'daily_units')));
        $this->assertTrue($daily['daily_sales'][1]['partial']);
        $this->assertSame(2, $daily['summary']['days_with_sales']);

        $this->actingAs($admin)->getJson(route('fruit-veg.sales.data', ['start_date' => 'yesterday']))->assertStatus(422);
    }
}
