<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The F&V order review row shows when a product was last on a Dynamis invoice
 * (docs/features/dynamis-pricing.md, "On the F&V order review").
 */
class FruitVegOrderTableViewTest extends TestCase
{
    use RefreshDatabase;

    private function item(?array $dynamis, string $id = 'p1', string $code = '2001'): array
    {
        $product = new Product(['ID' => $id, 'NAME' => 'Broccoli', 'CODE' => $code]);
        $product->setRelation('vegDetails', null);

        return [
            'product' => $product,
            'sales_data' => [
                'total_units' => 12,
                'avg_weekly' => 6.0,
                'peak_weekly' => 8.0,
                'suggested_qty' => 6,
                'week_labels' => ['Nov 9', 'Nov 16'],
                'week_units' => [8.0, 4.0],
            ],
            'dynamis' => $dynamis,
        ];
    }

    private function history(bool $hasPricing = true): array
    {
        return [
            'last' => [
                'date' => Carbon::parse('2026-11-09'),
                'days_ago' => 25,
                'weeks_ago' => 3,
                'ago' => '3 weeks ago',
                'invoice_number' => $hasPricing ? 'FC10006631' : null,
                'delivery_id' => 173,
                'delivery_number' => 'DEL-20261109-120000',
                'has_pricing' => $hasPricing,
                'units' => 10.0,
                'text' => '2 boxes · 10 kg',
                'unit_cost' => 1.42,
            ],
            'weeks' => [['units' => 10.0, 'text' => '2 boxes · 10 kg'], null],
        ];
    }

    private function render(array $items): string
    {
        return view('fruit-veg.partials.order-table', [
            'products' => collect($items),
            'categoryColor' => 'green',
        ])->render();
    }

    public function test_manager_sees_the_caption_with_a_link_to_the_pricing_page(): void
    {
        $this->actingAs(User::factory()->withRole('manager')->create());

        $html = $this->render([$this->item($this->history())]);

        $this->assertStringContainsString('data-dynamis-last-days="25"', $html);
        $this->assertStringContainsString('data-dynamis-weeks="'.e(json_encode([['units' => 10.0, 'text' => '2 boxes · 10 kg'], null])).'"', $html);
        $this->assertStringContainsString('Dynamis 9 Nov (3 weeks ago) · 2 boxes · 10 kg', $html);
        $this->assertStringContainsString(route('deliveries.dynamis-pricing.show', 173), $html);
        $this->assertStringContainsString('FC10006631', $html);
    }

    public function test_an_xlsx_docket_links_to_the_docket_page(): void
    {
        $this->actingAs(User::factory()->withRole('admin')->create());

        $html = $this->render([$this->item($this->history(false))]);

        $this->assertStringContainsString(route('deliveries.show', 173), $html);
        $this->assertStringNotContainsString(route('deliveries.dynamis-pricing.show', 173), $html);
    }

    public function test_orders_only_staff_see_the_caption_as_text(): void
    {
        $this->actingAs(User::factory()->withRole('employee')->create());

        $html = $this->render([$this->item($this->history())]);

        $this->assertStringContainsString('Dynamis 9 Nov (3 weeks ago) · 2 boxes · 10 kg', $html);
        $this->assertStringNotContainsString(route('deliveries.dynamis-pricing.show', 173), $html);
        $this->assertStringNotContainsString(route('deliveries.show', 173), $html);
    }

    public function test_a_product_never_on_a_dynamis_invoice_shows_nothing(): void
    {
        $this->actingAs(User::factory()->withRole('manager')->create());

        $html = $this->render([$this->item(null)]);

        $this->assertStringContainsString('data-dynamis-last-days=""', $html);
        $this->assertStringContainsString('data-dynamis-weeks="[]"', $html);
        $this->assertStringNotContainsString('class="dynamis-last', $html);
        $this->assertStringNotContainsString('Dynamis ', $html);
    }

    public function test_a_row_carries_its_group_and_unit_for_the_group_total(): void
    {
        $this->actingAs(User::factory()->withRole('manager')->create());

        $grouped = $this->item(null) + ['group' => ['id' => 7, 'name' => 'Brassicas'], 'unit' => 'kg'];
        $html = $this->render([$grouped]);

        $this->assertStringContainsString('data-product-id="p1"', $html);
        $this->assertStringContainsString('data-group-id="7"', $html);
        $this->assertStringContainsString('data-group-name="Brassicas"', $html);
        $this->assertStringContainsString('data-unit="kg"', $html);
        $this->assertStringContainsString('data-total-units="12"', $html);

        $html = $this->render([$this->item(null)]);

        $this->assertStringContainsString('data-group-id=""', $html);
        $this->assertStringContainsString('data-unit="each"', $html);
    }
}
