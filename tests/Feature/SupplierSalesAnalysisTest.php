<?php

namespace Tests\Feature;

use App\Models\SalesDailySummary;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\AliasesMysqlConnection;
use Tests\Concerns\CreatesProductSearchPosTables;
use Tests\TestCase;

/**
 * Supplier Sales (/management/supplier-sales): one supplier's products ranked
 * by sales, with the steady strong sellers picked out.
 */
class SupplierSalesAnalysisTest extends TestCase
{
    use AliasesMysqlConnection;
    use CreatesProductSearchPosTables;
    use RefreshDatabase;

    /** A Sunday: the end of the period every test asks for. */
    private const WEEK_END = '2026-10-11';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->aliasMysqlConnectionToTestDatabase();
        $this->createProductSearchPosTables();

        $pos = DB::connection('pos');
        $pos->table('suppliers')->insert([
            ['SupplierID' => '5', 'Supplier' => 'Udea'],
            ['SupplierID' => '44', 'Supplier' => 'Udea Veg'],
            ['SupplierID' => '37', 'Supplier' => 'Independent'],
        ]);
        $pos->table('CATEGORIES')->insert([['ID' => 'cat-a', 'NAME' => 'Dry goods']]);
        $pos->table('supplier_link')->insert([
            ['Barcode' => '1001', 'SupplierCode' => 'U1', 'SupplierID' => '5'],
            ['Barcode' => '1002', 'SupplierCode' => 'U2', 'SupplierID' => '5'],
            ['Barcode' => '1003', 'SupplierCode' => 'U3', 'SupplierID' => '5'],
            ['Barcode' => '1004', 'SupplierCode' => 'U4', 'SupplierID' => '5'],
            ['Barcode' => '1005', 'SupplierCode' => 'V1', 'SupplierID' => '44'],
            ['Barcode' => '2001', 'SupplierCode' => 'I1', 'SupplierID' => '37'],
        ]);
        $pos->table('PRODUCTS')->insert([
            ['ID' => 'STEADY', 'CODE' => '1001', 'NAME' => 'Steady oats', 'IMAGE' => null],
            ['ID' => 'ERRATIC', 'CODE' => '1002', 'NAME' => 'Erratic crisps', 'IMAGE' => 'not-really-a-jpeg'],
        ]);
        $pos->table('stocking')->insert([['Barcode' => '1001'], ['Barcode' => '1002']]);
        $pos->table('STOCKCURRENT')->insert([['LOCATION' => '0', 'PRODUCT' => 'STEADY', 'UNITS' => 7]]);

        // 13 weeks ending Sunday 11 Oct 2026.
        $this->weekly('STEADY', '1001', 'Steady oats', array_fill(0, 13, 10));
        $this->weekly('ERRATIC', '1002', 'Erratic crisps', [60, 0, 0, 0, 0, 0, 70, 0, 0, 0, 0, 0, 65]);
        $this->weekly('SLOW', '1003', 'Slow tea', array_fill(0, 13, 1));
        $this->weekly('SLOWER', '1004', 'Slower jam', array_fill(0, 13, 1));
        $this->weekly('VEG', '1005', 'Veg box', array_fill(0, 13, 2));
        $this->weekly('OTHER', '2001', 'Other supplier honey', array_fill(0, 13, 50));

        // Outside the period: must not be counted.
        $this->sale('SLOW', '1003', 'Slow tea', '2026-07-01', 500);
        $this->sale('SLOW', '1003', 'Slow tea', '2026-10-12', 500);

        $this->admin = User::factory()->withRole('admin')->create();
    }

    protected function tearDown(): void
    {
        $this->dropProductSearchPosTables();

        parent::tearDown();
    }

    /**
     * One sale on the Wednesday of each of the 13 weeks.
     *
     * @param  array<int, int>  $unitsPerWeek
     */
    private function weekly(string $id, string $code, string $name, array $unitsPerWeek): void
    {
        $firstWednesday = Carbon::parse(self::WEEK_END)->subWeeks(13)->addDays(3);

        foreach ($unitsPerWeek as $week => $units) {
            if ($units > 0) {
                $this->sale($id, $code, $name, $firstWednesday->copy()->addWeeks($week)->toDateString(), $units);
            }
        }
    }

    private function sale(string $id, string $code, string $name, string $date, float $units): void
    {
        SalesDailySummary::create([
            'product_id' => $id,
            'product_code' => $code,
            'product_name' => $name,
            'category_id' => 'cat-a',
            'sale_date' => $date,
            'total_units' => $units,
            'total_revenue' => $units * 2,
            'transaction_count' => 1,
            'avg_price' => 2,
        ]);
    }

    private function page(array $query = [])
    {
        return $this->actingAs($this->admin)
            ->get(route('management.supplier-sales.index', $query + ['weeks' => 13, 'end' => self::WEEK_END]))
            ->assertOk();
    }

    public function test_default_view_lists_only_the_steady_strong_udea_sellers(): void
    {
        $products = $this->page()->viewData('products');

        $this->assertSame(['STEADY'], $products->pluck('product_id')->all());

        $row = $products->first();
        $this->assertEquals(130, $row['total_units']);
        $this->assertEquals(260, $row['revenue']);
        $this->assertSame(13, $row['weeks_sold']);
        $this->assertSame('U1', $row['supplier_code']);
        $this->assertEquals(7, $row['stock']);
        $this->assertTrue($row['is_stocked']);
        $this->assertCount(13, $row['weeks']);
        $this->assertSame('2026-07-13', $row['weeks'][0]['week_start']);
        $this->assertEquals(10, $row['weeks'][12]['units']);
    }

    public function test_all_view_covers_every_udea_account_and_no_other_supplier(): void
    {
        $response = $this->page(['show' => 'all']);
        $products = $response->viewData('products');

        // Sorted by units: the erratic seller sells most but is not steady.
        $this->assertSame(['ERRATIC', 'STEADY', 'VEG', 'SLOW', 'SLOWER'], $products->pluck('product_id')->all());
        $this->assertFalse($products->firstWhere('product_id', 'ERRATIC')['steady']);
        $this->assertTrue($products->firstWhere('product_id', 'ERRATIC')['occasional']);

        // Pictures: the till photo when there is one, else the supplier's picture, else none.
        $this->assertSame(route('products.image', 'ERRATIC'), $products->firstWhere('product_id', 'ERRATIC')['image_url']);
        $this->assertStringContainsString('1001.jpg', $products->firstWhere('product_id', 'STEADY')['image_url']);
        $this->assertNull($products->firstWhere('product_id', 'SLOW')['image_url']);

        // Sales outside the 13 weeks are left out.
        $this->assertEquals(13, $products->firstWhere('product_id', 'SLOW')['total_units']);

        $summary = $response->viewData('summary');
        $this->assertSame(5, $summary['products']);
        $this->assertSame(1, $summary['steady']);

        $response->assertSee('Steady oats')->assertDontSee('Other supplier honey');
    }

    public function test_a_single_supplier_can_be_chosen(): void
    {
        $products = $this->page(['supplier' => '37', 'show' => 'all'])->viewData('products');

        $this->assertSame(['OTHER'], $products->pluck('product_id')->all());
    }

    public function test_filters_narrow_the_list(): void
    {
        $this->assertSame(
            ['ERRATIC'],
            $this->page(['show' => 'occasional'])->viewData('products')->pluck('product_id')->all()
        );
        $this->assertSame(
            ['SLOWER'],
            $this->page(['show' => 'all', 'q' => 'jam'])->viewData('products')->pluck('product_id')->all()
        );
        $this->assertSame(
            ['ERRATIC', 'STEADY'],
            $this->page(['show' => 'all', 'stocked' => 1])->viewData('products')->pluck('product_id')->all()
        );
        $this->assertSame(
            ['ERRATIC', 'SLOW', 'SLOWER', 'STEADY', 'VEG'],
            $this->page(['show' => 'all', 'sort' => 'name'])->viewData('products')->pluck('product_id')->all()
        );
    }

    public function test_only_managers_and_admins_can_open_it(): void
    {
        $this->actingAs(User::factory()->withRole('manager')->create())
            ->get(route('management.supplier-sales.index'))
            ->assertOk();

        $this->actingAs(User::factory()->withRole('employee')->create())
            ->get(route('management.supplier-sales.index'))
            ->assertForbidden();
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('management.supplier-sales.index'))->assertRedirect(route('login'));
    }
}
