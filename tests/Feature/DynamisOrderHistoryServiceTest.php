<?php

namespace Tests\Feature;

use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\DynamisPricingLine;
use App\Models\DynamisProductLink;
use App\Services\DynamisOrderHistoryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * When a till product was last on a Dynamis invoice, read from the imported
 * dockets, for the F&V order review (docs/features/dynamis-pricing.md).
 */
class DynamisOrderHistoryServiceTest extends TestCase
{
    use RefreshDatabase;

    private DynamisOrderHistoryService $service;

    private int $dockets = 0;

    /** Weeks of 9 Nov, 16 Nov, 23 Nov and 30 Nov 2026, as the order review keys them. */
    private const WEEKS = ['202646', '202647', '202648', '202649'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-04 10:00:00');
        $this->service = app(DynamisOrderHistoryService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function docket(string $date, ?string $invoice = 'FC1', string $status = 'draft', int $supplierId = 56): Delivery
    {
        return Delivery::create([
            'delivery_number' => 'DEL-TEST-'.(++$this->dockets),
            'supplier_id' => $supplierId,
            'delivery_date' => $date,
            'status' => $status,
            'import_data' => $invoice ? ['dynamis' => ['invoice_number' => $invoice, 'invoice_date' => $date]] : [],
        ]);
    }

    /**
     * One invoice line: a delivery item plus, unless $line is null, its pricing line.
     */
    private function line(Delivery $docket, ?string $productId, string $code, array $item = [], ?array $line = []): DeliveryItem
    {
        $deliveryItem = DeliveryItem::create(array_merge([
            'delivery_id' => $docket->id,
            'supplier_code' => $code,
            'description' => 'Produce '.$code,
            'unit_cost' => 1.5,
            'ordered_quantity' => 2,
            'total_cost' => 3.0,
            'product_id' => $productId,
        ], $item));

        if ($line !== null) {
            DynamisPricingLine::create(array_merge([
                'delivery_id' => $docket->id,
                'delivery_item_id' => $deliveryItem->id,
                'line_no' => 1,
                'dynamis_code' => $code,
                'description' => 'Produce '.$code,
                'unit' => 'KG',
                'packages' => 2,
                'quantity' => 10,
                'net_unit_price' => 1.5,
                'line_total' => 15,
            ], $line));
        }

        return $deliveryItem;
    }

    public function test_last_invoice_for_a_linked_product(): void
    {
        $docket = $this->docket('2026-11-09', 'FC10006631');
        $this->line($docket, 'p1', 'APP001');

        $history = $this->service->forProducts(['p1'], self::WEEKS);

        $last = $history['p1']['last'];
        $this->assertSame('2026-11-09', $last['date']->toDateString());
        $this->assertSame(25, $last['days_ago']);
        $this->assertSame(3, $last['weeks_ago']);
        $this->assertSame('3 weeks ago', $last['ago']);
        $this->assertSame('FC10006631', $last['invoice_number']);
        $this->assertSame($docket->id, $last['delivery_id']);
        $this->assertTrue($last['has_pricing']);
        $this->assertSame(10.0, $last['units']);
        $this->assertSame('2 boxes · 10 kg', $last['text']);
        $this->assertSame(1.5, $last['unit_cost']);

        $this->assertSame([['units' => 10.0, 'text' => '2 boxes · 10 kg'], null, null, null], $history['p1']['weeks']);
    }

    public function test_an_unlinked_line_counts_through_the_remembered_link_for_its_code(): void
    {
        DynamisProductLink::create(['dynamis_code' => 'APP001', 'pos_product_id' => 'p1', 'matched_by' => 'manual']);
        $this->line($this->docket('2026-11-16'), null, 'APP001');

        $history = $this->service->forProducts(['p1'], self::WEEKS);

        $this->assertSame('2026-11-16', $history['p1']['last']['date']->toDateString());
    }

    public function test_cancelled_dockets_other_suppliers_and_other_products_are_left_out(): void
    {
        $this->line($this->docket('2026-11-23', 'FC2', 'cancelled'), 'p1', 'APP001');
        $this->line($this->docket('2026-11-23', 'FC3', 'draft', 5), 'p1', 'APP001');
        $this->line($this->docket('2026-11-09'), 'p1', 'APP001');
        $this->line($this->docket('2026-11-30'), 'p2', 'PEA001');

        $history = $this->service->forProducts(['p1'], self::WEEKS);

        $this->assertSame(['p1'], array_keys($history));
        $this->assertSame('2026-11-09', $history['p1']['last']['date']->toDateString());
        $this->assertSame([], $this->service->forProducts([], self::WEEKS));
        $this->assertSame([], $this->service->forProducts(['p9'], self::WEEKS));
    }

    public function test_weeks_follow_the_chart_order_and_dockets_in_one_week_add_up(): void
    {
        $this->line($this->docket('2026-11-09'), 'p1', 'APP001');
        $this->line($this->docket('2026-11-23', 'FC2'), 'p1', 'APP001', [], ['packages' => 1, 'quantity' => 4]);
        $this->line($this->docket('2026-11-26', 'FC3'), 'p1', 'APP001', [], ['packages' => 1, 'quantity' => 6]);

        $history = $this->service->forProducts(['p1'], self::WEEKS);

        $this->assertSame([
            ['units' => 10.0, 'text' => '2 boxes · 10 kg'],
            null,
            ['units' => 10.0, 'text' => '1 box · 6 kg + 1 box · 4 kg'],
            null,
        ], $history['p1']['weeks']);
        $this->assertSame('2026-11-26', $history['p1']['last']['date']->toDateString());
        $this->assertSame('FC3', $history['p1']['last']['invoice_number']);
        $this->assertSame('last week', $history['p1']['last']['ago']);
    }

    public function test_amounts_in_the_units_the_till_sells(): void
    {
        $docket = $this->docket('2026-11-30');
        // A box priced per kg, with the kilos per box remembered on the link
        DynamisProductLink::create(['dynamis_code' => 'AVO001', 'pos_product_id' => 'avo', 'matched_by' => 'manual', 'pricing_mode' => 'per_kg', 'kg_per_box' => 4.5]);
        $this->line($docket, 'avo', 'AVO001', [], ['unit' => 'COL', 'packages' => 3, 'quantity' => 3]);
        // A box sold each, with the count on the line
        $this->line($docket, 'cuc', 'CUC001', [], ['unit' => 'COL', 'packages' => 2, 'quantity' => 2, 'pricing_mode' => 'each', 'units_per_box' => 12]);
        // Pieces
        $this->line($docket, 'bun', 'BUN001', [], ['unit' => 'PCE', 'packages' => 1, 'quantity' => 10]);
        // A box nobody has counted yet
        $this->line($docket, 'bac', 'BAC001', [], ['unit' => 'COL', 'packages' => 2, 'quantity' => 2]);
        // A skipped line: the count is not trusted
        $this->line($docket, 'skp', 'SKP001', [], ['unit' => 'COL', 'packages' => 2, 'quantity' => 2, 'pricing_mode' => 'skip', 'units_per_box' => 5]);
        // XLSX-imported dockets have no pricing line
        $this->line($docket, 'xkg', 'XKG001', ['ordered_quantity' => 1, 'is_weight_based' => true, 'total_weight' => 7.5], null);
        $this->line($docket, 'xpc', 'XPC001', ['ordered_quantity' => 6], null);

        $history = $this->service->forProducts(['avo', 'cuc', 'bun', 'bac', 'skp', 'xkg', 'xpc'], self::WEEKS);
        $last = fn (string $id) => [$history[$id]['last']['units'], $history[$id]['last']['text']];

        $this->assertSame([13.5, '3 boxes · 13.5 kg'], $last('avo'));
        $this->assertSame([24.0, '2 boxes · 24 pcs'], $last('cuc'));
        $this->assertSame([10.0, '10 pcs'], $last('bun'));
        $this->assertSame([null, '2 boxes'], $last('bac'));
        $this->assertSame([null, '2 boxes'], $last('skp'));
        $this->assertSame([7.5, '1 box · 7.5 kg'], $last('xkg'));
        $this->assertFalse($history['xkg']['last']['has_pricing']);
        $this->assertSame([6.0, '6 pcs'], $last('xpc'));
        $this->assertSame('4 days ago', $history['avo']['last']['ago']);
    }

    public function test_two_lines_for_one_product_on_one_invoice_are_added_up(): void
    {
        $docket = $this->docket('2026-11-09');
        $this->line($docket, 'bro', 'BRO002', [], ['packages' => 1, 'quantity' => 5]);
        $this->line($docket, 'bro', 'BRO005', [], ['packages' => 2, 'quantity' => 10]);

        $other = $this->docket('2026-11-16', 'FC2');
        $this->line($other, 'mix', 'MIX001', [], ['packages' => 1, 'quantity' => 5]);
        $this->line($other, 'mix', 'MIX002', [], ['unit' => 'COL', 'packages' => 1, 'quantity' => 1]);

        $history = $this->service->forProducts(['bro', 'mix'], self::WEEKS);

        $this->assertSame(15.0, $history['bro']['last']['units']);
        $this->assertSame('1 box · 5 kg + 2 boxes · 10 kg', $history['bro']['last']['text']);
        $this->assertNull($history['mix']['last']['units']);
        $this->assertSame('1 box · 5 kg + 1 box', $history['mix']['last']['text']);
        $this->assertNull($history['mix']['weeks'][1]['units']);
    }

    public function test_ago_wording(): void
    {
        $this->assertSame('today', DynamisOrderHistoryService::ago(0));
        $this->assertSame('yesterday', DynamisOrderHistoryService::ago(1));
        $this->assertSame('6 days ago', DynamisOrderHistoryService::ago(6));
        $this->assertSame('last week', DynamisOrderHistoryService::ago(13));
        $this->assertSame('2 weeks ago', DynamisOrderHistoryService::ago(14));
        $this->assertSame('9 weeks ago', DynamisOrderHistoryService::ago(65));
    }
}
