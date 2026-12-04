<?php

namespace Tests\Feature;

use App\Models\SalesDailySummary;
use App\Models\User;
use App\Repositories\SalesRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesDepositPosTables;
use Tests\TestCase;

/**
 * The week view of the sales popup (pressed from a point on an order graph): one product's
 * till sales for one Monday-to-Sunday week, by day and by hour, on the same basis as
 * sales_daily_summary (Kitchen / Coffee transfers left out, refunds taken off).
 */
class ProductWeekSalesTest extends TestCase
{
    use CreatesDepositPosTables;
    use RefreshDatabase;

    private int $ticket = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createDepositPosTables();

        $pos = DB::connection('pos')->getSchemaBuilder();
        $pos->create('CUSTOMERS', function (Blueprint $table) {
            $table->string('ID')->primary();
            $table->string('NAME');
        });

        DB::connection('pos')->table('CUSTOMERS')->insert([
            ['ID' => 'cust-kitchen', 'NAME' => 'Kitchen'],
            ['ID' => 'cust-coffee', 'NAME' => 'Coffee'],
            ['ID' => 'cust-mary', 'NAME' => 'Mary'],
        ]);

        // Week of Monday 5 Oct 2026.
        $this->sell('P1', '2026-10-05 09:15:00', 2);
        $this->sell('P1', '2026-10-05 09:50:00', 1);
        $this->sell('P1', '2026-10-05 14:05:00', 1.5);
        $this->sell('P1', '2026-10-10 19:30:00', 4, 'cust-mary');   // account customer still counts, outside 09-18
        $this->sell('P1', '2026-10-07 11:00:00', 3);
        $this->sell('P1', '2026-10-07 11:20:00', -1);               // refund
        $this->sell('P1', '2026-10-06 10:00:00', 6, 'cust-kitchen'); // internal transfer
        $this->sell('P1', '2026-10-06 10:30:00', 5, 'cust-coffee');  // internal transfer
        $this->sell('P1', '2026-10-04 12:00:00', 9);                 // Sunday before
        $this->sell('P1', '2026-10-12 12:00:00', 9);                 // Monday after
        $this->sell('P2', '2026-10-05 09:30:00', 7);                 // another product
    }

    private function sell(string $productId, string $at, float $units, ?string $customer = null): void
    {
        $id = 'T'.(++$this->ticket);
        $pos = DB::connection('pos');
        $pos->table('RECEIPTS')->insert(['ID' => $id, 'DATENEW' => $at]);
        $pos->table('TICKETS')->insert(['ID' => $id, 'TICKETID' => $this->ticket, 'CUSTOMER' => $customer]);
        $pos->table('TICKETLINES')->insert([
            'TICKET' => $id, 'LINE' => 0, 'PRODUCT' => $productId, 'UNITS' => $units, 'PRICE' => 2, 'TAXID' => '000',
        ]);
    }

    public function test_days_and_hours_come_from_till_lines_without_internal_transfers(): void
    {
        // Any day in the week finds the same Monday-to-Sunday week.
        $week = app(SalesRepository::class)->getProductWeekBreakdown('P1', '2026-10-08');

        $days = array_column($week['days'], 'units', 'date');
        $this->assertSame([
            '2026-10-05' => 4.5,
            '2026-10-06' => 0.0,
            '2026-10-07' => 2.0,
            '2026-10-08' => 0.0,
            '2026-10-09' => 0.0,
            '2026-10-10' => 4.0,
            '2026-10-11' => 0.0,
        ], $days);
        $this->assertSame('Mon 05', $week['days'][0]['label']);
        $this->assertSame('Sunday', $week['days'][6]['dayName']);

        // 09:00-18:00 by default, widened to the 19:30 sale.
        $hours = $week['hours'];
        $this->assertSame(9, $hours['from']);
        $this->assertSame(19, $hours['to']);
        $this->assertSame(4.0, $hours['max']);
        $this->assertCount(7, $hours['rows']);

        $monday = $hours['rows'][0]['units'];
        $this->assertCount(11, $monday);
        $this->assertSame(3.0, $monday[0]);   // 09:00
        $this->assertSame(1.5, $monday[5]);   // 14:00
        $this->assertSame(2.0, $hours['rows'][2]['units'][2]);  // Wednesday 11:00, refund taken off
        $this->assertSame(4.0, $hours['rows'][5]['units'][10]); // Saturday 19:00

        // The hours of a day add up to the day.
        foreach ($hours['rows'] as $i => $row) {
            $this->assertEqualsWithDelta($week['days'][$i]['units'], array_sum($row['units']), 0.001);
        }
    }

    public function test_day_totals_agree_with_the_daily_summary_the_order_graphs_use(): void
    {
        // What SalesImportService would have stored for the same week.
        foreach (['2026-10-05' => 4.5, '2026-10-07' => 2, '2026-10-10' => 4] as $date => $units) {
            SalesDailySummary::create([
                'product_id' => 'P1', 'product_code' => 'C1', 'product_name' => 'Product 1', 'category_id' => '001',
                'sale_date' => $date, 'total_units' => $units, 'total_revenue' => $units * 2,
                'transaction_count' => 1, 'avg_price' => 2,
            ]);
        }

        $week = app(SalesRepository::class)->getProductWeekBreakdown('P1', '2026-10-05');

        $this->assertEqualsWithDelta(
            (float) SalesDailySummary::where('product_id', 'P1')->sum('total_units'),
            array_sum(array_column($week['days'], 'units')),
            0.001
        );
    }

    public function test_a_week_with_no_sales_is_seven_empty_days(): void
    {
        $week = app(SalesRepository::class)->getProductWeekBreakdown('P1', '2026-09-07');

        $this->assertCount(7, $week['days']);
        $this->assertSame(0.0, array_sum(array_column($week['days'], 'units')));
        $this->assertSame(9, $week['hours']['from']);
        $this->assertSame(18, $week['hours']['to']);
        $this->assertSame(0.0, $week['hours']['max']);
    }

    public function test_the_daily_sales_endpoint_returns_the_week_with_hours_and_unit(): void
    {
        $pos = DB::connection('pos')->getSchemaBuilder();
        foreach (['STOCKCURRENT' => 'PRODUCT', 'stocking' => 'Barcode'] as $table => $key) {
            if (! $pos->hasTable($table)) {
                $pos->create($table, function (Blueprint $t) use ($key) {
                    $t->string($key)->nullable();
                    $t->string('LOCATION')->nullable();
                    $t->decimal('UNITS', 10, 3)->nullable();
                });
            }
        }
        // Fruit & veg say kg / each in vegDetails; ISSCALE is not set on them.
        $pos->create('vegDetails', function (Blueprint $t) {
            $t->string('ID')->primary();
            $t->string('product');
            $t->integer('unitId')->nullable();
        });
        $pos->create('units', function (Blueprint $t) {
            $t->integer('ID')->primary();
            $t->string('units');
        });
        DB::connection('pos')->table('PRODUCTS')->insert([
            'ID' => 'P1', 'NAME' => 'Loose carrots', 'CODE' => '1001', 'REFERENCE' => '1001',
            'CATEGORY' => 'SUB2', 'TAXCAT' => '000',
        ]);
        DB::connection('pos')->table('vegDetails')->insert(['ID' => 'vd1', 'product' => '1001', 'unitId' => 1]);
        DB::connection('pos')->table('units')->insert(['ID' => 1, 'units' => 'kg']);

        $this->actingAs(User::factory()->withRole('admin')->create())
            ->getJson('/products/P1/daily-sales?week_start=2026-10-05')
            ->assertOk()
            ->assertJsonPath('weekStart', '2026-10-05')
            ->assertJsonPath('unit', 'kg')
            ->assertJsonPath('dailySales.0.units', 4.5)
            ->assertJsonPath('stats.total', 10.5)
            ->assertJsonPath('stats.peakDay', 'Monday')
            ->assertJsonPath('hours.from', 9)
            ->assertJsonPath('hours.to', 19)
            ->assertJsonCount(7, 'hours.rows');
    }

    public function test_the_daily_sales_endpoint_needs_a_login(): void
    {
        $this->getJson('/products/P1/daily-sales?week_start=2026-10-05')->assertUnauthorized();
    }
}
