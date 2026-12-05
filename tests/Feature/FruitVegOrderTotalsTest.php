<?php

namespace Tests\Feature;

use App\Models\SalesDailySummary;
use App\Repositories\OptimizedSalesRepository;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The F&V order lists each product once, even when it was renamed inside the sales
 * period. sales_daily_summary stores the name as it was on each day.
 */
class FruitVegOrderTotalsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_product_renamed_inside_the_period_is_one_row(): void
    {
        $this->summary('P1', '2258', 'Tomatoes Heirloom', 'SUB2', '2026-11-24', 1.36);
        $this->summary('P1', '2258', 'Tomatoes M Heirloom', 'SUB2', '2026-11-27', 0.19);
        $this->summary('P2', '2300', 'Apples', 'SUB1', '2026-11-25', 4);
        $this->summary('P3', '9000', 'Not fruit or veg', '001', '2026-11-25', 7);
        $this->summary('P2', '2300', 'Apples', 'SUB1', '2026-10-01', 50); // before the period

        $rows = app(OptimizedSalesRepository::class)
            ->getFruitVegOrderTotals(Carbon::parse('2026-11-23'), Carbon::parse('2026-11-29'))
            ->keyBy('product_id');

        $this->assertCount(2, $rows);
        $this->assertEqualsWithDelta(1.55, (float) $rows['P1']->total_units, 0.001);
        $this->assertEqualsWithDelta(3.10, (float) $rows['P1']->total_revenue, 0.001);
        $this->assertEqualsWithDelta(4.0, (float) $rows['P2']->total_units, 0.001);
    }

    private function summary(string $id, string $code, string $name, string $category, string $date, float $units): void
    {
        SalesDailySummary::create([
            'product_id' => $id, 'product_code' => $code, 'product_name' => $name, 'category_id' => $category,
            'sale_date' => $date, 'total_units' => $units, 'total_revenue' => $units * 2,
            'transaction_count' => 1, 'avg_price' => 2,
        ]);
    }
}
