<?php

namespace Tests\Feature\Shop;

use App\Models\ChristmasOrderFavourite;
use App\Models\CustomerRequest;
use App\Models\CustomerRequestItem;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ChristmasOrderService;
use App\Services\CustomerRequestService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Christmas orders: customer requests of type `christmas` with their own
 * screens. Covers taking an order, the pick list, totals per product and unit,
 * matching typed lines, packing and collecting, and that none of it leaks onto
 * the everyday requests board, the dashboard counts or Receiving's flags.
 */
class ChristmasOrdersTest extends TestCase
{
    use RefreshDatabase;

    private const SPROUTS = '2000000000015';

    private const CARROTS = '2000000000022';

    private const BRIE = '5000000000031';

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('database.connections.pos', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        DB::purge('pos');

        $pos = DB::connection('pos')->getSchemaBuilder();

        $pos->create('PRODUCTS', function (Blueprint $table) {
            $table->string('ID')->primary();
            $table->string('NAME')->nullable();
            $table->string('CODE')->unique();
            $table->string('CATEGORY')->nullable();
            $table->boolean('ISSCALE')->default(false);
            // The rest of what the picture lookup selects.
            $table->string('REFERENCE')->nullable();
            $table->string('DISPLAY')->nullable();
            $table->string('TAXCAT')->nullable();
            $table->decimal('PRICESELL', 10, 4)->default(0);
            $table->decimal('PRICEBUY', 10, 4)->default(0);
            $table->boolean('ISSERVICE')->default(false);
            $table->binary('IMAGE')->nullable();
        });
        $pos->create('supplier_link', function (Blueprint $table) {
            $table->string('Barcode');
            $table->string('SupplierCode')->nullable();
            $table->string('SupplierID')->nullable();
        });
        $pos->create('PRODUCTS_CAT', function (Blueprint $table) {
            $table->string('PRODUCT')->primary();
            $table->integer('CATORDER')->nullable();
        });
        $pos->create('vegDetails', function (Blueprint $table) {
            $table->string('ID')->primary();
            $table->string('product');
            $table->integer('unitId')->nullable();
        });
        $pos->create('units', function (Blueprint $table) {
            $table->integer('ID')->primary();
            $table->string('units');
        });

        $pos->create('TAXCATEGORIES', function (Blueprint $table) {
            $table->string('ID')->primary();
            $table->string('NAME')->nullable();
        });
        $pos->create('TAXES', function (Blueprint $table) {
            $table->string('ID')->primary();
            $table->string('NAME')->nullable();
            $table->string('CATEGORY');
            $table->decimal('RATE', 8, 4)->default(0);
            $table->integer('RATEORDER')->nullable();
        });
        DB::connection('pos')->table('TAXCATEGORIES')->insert(['ID' => 't23', 'NAME' => 'Standard']);
        DB::connection('pos')->table('TAXES')->insert(['ID' => 'x23', 'NAME' => '23%', 'CATEGORY' => 't23', 'RATE' => 0.23, 'RATEORDER' => 1]);

        DB::connection('pos')->table('PRODUCTS')->insert([
            ['ID' => 'p-sprouts', 'NAME' => 'Brussels Sprouts', 'CODE' => self::SPROUTS, 'CATEGORY' => 'SUB2', 'ISSCALE' => true],
            ['ID' => 'p-carrots', 'NAME' => 'Carrots', 'CODE' => self::CARROTS, 'CATEGORY' => 'SUB2', 'ISSCALE' => true],
            ['ID' => 'p-lemon', 'NAME' => 'Lemons', 'CODE' => '2000000000039', 'CATEGORY' => 'SUB1', 'ISSCALE' => false],
            ['ID' => 'p-brie', 'NAME' => 'Brie small', 'CODE' => self::BRIE, 'CATEGORY' => '032', 'ISSCALE' => false],
            ['ID' => 'p-farm', 'NAME' => 'Mossfield Farmhouse', 'CODE' => '5000000000048', 'CATEGORY' => '032', 'ISSCALE' => true],
            // On the till in another category, and a veg product that is not on the till.
            ['ID' => 'p-oats', 'NAME' => 'Oat drink', 'CODE' => '5000000000055', 'CATEGORY' => '001', 'ISSCALE' => false],
            ['ID' => 'p-hidden', 'NAME' => 'Hidden turnip', 'CODE' => '2000000000062', 'CATEGORY' => 'SUB2', 'ISSCALE' => true],
        ]);
        // Hamper prices: cheese at €20 a kg with no VAT, the oat drink €2.00 net at 23%.
        DB::connection('pos')->table('PRODUCTS')->where('ID', 'p-farm')->update(['PRICESELL' => 20]);
        DB::connection('pos')->table('PRODUCTS')->where('ID', 'p-oats')->update(['PRICESELL' => 2, 'TAXCAT' => 't23']);
        DB::connection('pos')->table('PRODUCTS_CAT')->insert(array_map(
            fn (string $id) => ['PRODUCT' => $id],
            ['p-sprouts', 'p-carrots', 'p-lemon', 'p-brie', 'p-farm', 'p-oats']
        ));
        DB::connection('pos')->table('units')->insert([
            ['ID' => 1, 'units' => 'kg'],
            ['ID' => 2, 'units' => 'each'],
        ]);
        DB::connection('pos')->table('vegDetails')->insert([
            ['ID' => 'v1', 'product' => self::SPROUTS, 'unitId' => 1],
            ['ID' => 'v2', 'product' => '2000000000039', 'unitId' => 2],
        ]);
    }

    /** A hamper form post: three €60 hampers with 250 g of cheese and two oat drinks in each. */
    private function hamperPayload(array $override = []): array
    {
        return $override + [
            'hamper' => '1',
            'customer_name' => 'Hetty Hamper',
            'wanted_on' => '2026-12-22',
            'hamper_count' => '3',
            'hamper_budget' => '60',
            'notes' => 'Mainly cheese, no nuts',
            'items' => [
                ['product_code' => '5000000000048', 'product_name' => 'Mossfield Farmhouse', 'quantity' => '0,25', 'unit' => 'kg', 'section' => 'cheese'],
                ['product_code' => '5000000000055', 'product_name' => 'Oat drink', 'quantity' => '2', 'unit' => 'unit', 'section' => 'other'],
            ],
        ];
    }

    public function test_a_hamper_order_prices_its_contents_from_the_till(): void
    {
        $this->actingAs($this->staff())
            ->get(route('customer-requests.christmas.hampers.create'))
            ->assertOk()
            ->assertSee('What the customer wants');

        $this->actingAs($this->staff())
            ->post(route('customer-requests.christmas.store'), $this->hamperPayload())
            ->assertSessionHasNoErrors();

        $order = CustomerRequest::christmas()->with('items')->sole();

        $this->assertTrue($order->isHamperOrder());
        $this->assertSame('3 hampers · €60 each', $order->hamperLabel());

        // The form sends no prices: they are read from the till, VAT included.
        $cheese = $order->items->firstWhere('section', 'cheese');
        $drink = $order->items->firstWhere('section', 'other');
        $this->assertSame('20.00', $cheese->unit_price);
        $this->assertSame('2.46', $drink->unit_price);
        $this->assertSame(9.92, $order->hamperContentsValue());

        // The hampers themselves are one line the service keeps.
        $hamper = $order->items->firstWhere('section', CustomerRequestItem::SECTION_HAMPER);
        $this->assertSame('3.00', $hamper->quantity);
        $this->assertSame('Hamper €60', $hamper->description);

        $this->actingAs($this->staff())
            ->get(route('customer-requests.christmas.show', $order))
            ->assertOk()
            ->assertSee('Mainly cheese, no nuts')
            ->assertSee('€9.92')
            ->assertSee('Left to fill');
    }

    public function test_a_typed_hamper_line_keeps_the_price_staff_gave_it(): void
    {
        $staff = $this->staff();

        $this->actingAs($staff)
            ->post(route('customer-requests.christmas.store'), $this->hamperPayload(['hamper_count' => '1', 'items' => [
                // A price posted with a product is ignored: the till's is used.
                ['product_code' => '5000000000055', 'product_name' => 'Oat drink', 'quantity' => '1', 'unit' => 'unit', 'unit_price' => '0.01', 'section' => 'other'],
                ['description' => 'Wicker basket', 'quantity' => '2', 'unit' => 'unit', 'unit_price' => '4,50', 'section' => 'other'],
                ['description' => 'Ribbon', 'quantity' => '1', 'unit' => 'unit', 'unit_price' => '', 'section' => 'other'],
            ]]))
            ->assertSessionHasNoErrors();

        $order = CustomerRequest::christmas()->with('items')->sole();

        $this->assertSame('2.46', $order->items->firstWhere('product_code', '5000000000055')->unit_price);
        $this->assertSame('4.50', $order->items->firstWhere('description', 'Wicker basket')->unit_price);
        $this->assertNull($order->items->firstWhere('description', 'Ribbon')->unit_price);
        $this->assertSame(11.46, $order->hamperContentsValue());

        // A copy of the hamper keeps it.
        $copy = app(ChristmasOrderService::class)->copyHamper($order, $staff);
        $this->assertSame('4.50', $copy->items->firstWhere('description', 'Wicker basket')->unit_price);

        $this->actingAs($staff)
            ->post(route('customer-requests.christmas.store'), $this->hamperPayload(['items' => [
                ['description' => 'Wicker basket', 'quantity' => '1', 'unit' => 'unit', 'unit_price' => 'lots', 'section' => 'other'],
            ]]))
            ->assertSessionHasErrors('items.0.unit_price');

        // An ordinary Christmas order never keeps a price.
        $this->actingAs($staff)
            ->post(route('customer-requests.christmas.store'), [
                'customer_name' => 'Olive Order', 'wanted_on' => '2026-12-23',
                'items' => [['description' => 'Chestnuts', 'quantity' => '1', 'unit' => 'bag', 'unit_price' => '3', 'section' => 'other']],
            ])
            ->assertSessionHasNoErrors();
        $this->assertNull(CustomerRequestItem::query()->where('description', 'Chestnuts')->sole()->unit_price);
    }

    public function test_a_hamper_can_be_ordered_on_a_note_alone_and_edited_without_losing_its_line(): void
    {
        $this->actingAs($this->staff())
            ->post(route('customer-requests.christmas.store'), $this->hamperPayload(['items' => [], 'hamper_count' => '1']))
            ->assertSessionHasNoErrors();

        $order = CustomerRequest::christmas()->with('items')->sole();
        $hamperLine = $order->items->sole();
        $this->assertSame(CustomerRequestItem::SECTION_HAMPER, $hamperLine->section);

        // How many is required, and the form may not post the hamper line itself.
        $this->actingAs($this->staff())
            ->post(route('customer-requests.christmas.store'), $this->hamperPayload(['hamper_count' => '']))
            ->assertSessionHasErrors('hamper_count');
        $this->actingAs($this->staff())
            ->post(route('customer-requests.christmas.store'), $this->hamperPayload(['items' => [
                ['description' => 'Hamper', 'quantity' => '1', 'unit' => 'unit', 'section' => 'hamper'],
            ]]))
            ->assertSessionHasErrors('items.0.section');

        // The edit form does not list the hamper line; saving keeps it and updates the count.
        $this->actingAs($this->staff())
            ->get(route('customer-requests.christmas.edit', $order))
            ->assertOk()
            ->assertSee('In each hamper');

        $this->actingAs($this->staff())
            ->put(route('customer-requests.christmas.update', $order), $this->hamperPayload(['hamper_count' => '2', 'hamper_budget' => '45,50']))
            ->assertSessionHasNoErrors();

        $order->refresh()->load('items');
        $this->assertSame(2, $order->hamper_count);
        $this->assertSame('45.50', $order->hamper_budget);
        $this->assertCount(3, $order->items);
        $this->assertSame($hamperLine->id, $order->items->firstWhere('section', CustomerRequestItem::SECTION_HAMPER)->id);
        $this->assertSame('2.00', $order->items->firstWhere('section', CustomerRequestItem::SECTION_HAMPER)->quantity);
    }

    public function test_another_hamper_is_added_as_a_copy_and_tied_to_the_first(): void
    {
        $staff = $this->staff();
        $this->actingAs($staff)->post(route('customer-requests.christmas.store'), $this->hamperPayload(['payment_status' => 'card']));
        $first = CustomerRequest::christmas()->sole();
        $alone = $this->order([self::sprouts(1, 'kg')]);

        $this->actingAs($staff)->get(route('customer-requests.christmas.show', $first))
            ->assertOk()
            ->assertSee('More hampers for this customer')
            ->assertSee('Split off one');

        $response = $this->actingAs($staff)->post(route('customer-requests.christmas.hampers.copy', $first));
        $copy = CustomerRequest::christmas()->whereKeyNot([$first->id, $alone->id])->sole();
        $response->assertRedirect(route('customer-requests.christmas.edit', $copy));

        $first->refresh();
        $this->assertSame($first->id, $first->hamper_group_id);
        $this->assertSame($first->id, $copy->hamper_group_id);
        $this->assertNull($alone->fresh()->hamper_group_id);

        // Same customer, day and budget; one hamper, not paid, no photo.
        $this->assertSame('Hetty Hamper', $copy->customer_name);
        $this->assertSame('2026-12-22', $copy->wanted_on->toDateString());
        $this->assertSame(1, $copy->hamper_count);
        $this->assertEqualsWithDelta(60.0, (float) $copy->hamper_budget, 0.001);
        $this->assertFalse($copy->isPaid());
        $this->assertSame('card', $first->payment_status);

        // Same contents, as lines of its own, with the hamper line for one.
        $this->assertSame(
            $first->items->pluck('product_code')->all(),
            $copy->items->pluck('product_code')->all()
        );
        $this->assertEmpty(array_intersect($first->items->modelKeys(), $copy->items->modelKeys()));
        $this->assertEqualsWithDelta(1.0, (float) $copy->items->firstWhere('section', 'hamper')->quantity, 0.001);
        $this->assertEqualsWithDelta(3.0, (float) $first->items()->where('section', 'hamper')->value('quantity'), 0.001);

        // The copy is changed on its own; the first is left as it was.
        $this->actingAs($staff)->put(route('customer-requests.christmas.update', $copy), $this->hamperPayload([
            'hamper_count' => '1',
            'items' => [['product_code' => '5000000000055', 'product_name' => 'Oat drink', 'quantity' => '4', 'unit' => 'unit', 'section' => 'other']],
        ]))->assertSessionHasNoErrors();

        $this->assertSame(2, $copy->items()->count());
        $this->assertSame(3, $first->items()->count());
        $this->assertSame($first->id, $copy->fresh()->hamper_group_id);

        // Each page lists the other; an order that stands alone lists none.
        $service = app(\App\Services\ChristmasOrderService::class);
        $this->assertSame([$copy->id], $service->hamperSet($first)->modelKeys());
        $this->assertSame([$first->id], $service->hamperSet($copy)->modelKeys());
        $this->assertTrue($service->hamperSet($alone)->isEmpty());
        $this->assertSame(0, CustomerRequest::hamperSetOf($alone)->count());

        $this->actingAs($staff)->get(route('customer-requests.christmas.show', $copy))
            ->assertOk()
            ->assertSee("This customer's other hampers")
            ->assertSee('3 hampers')
            ->assertDontSee('Split off one');

        $this->actingAs($staff)->get(route('customer-requests.christmas.index'))
            ->assertOk()
            ->assertSee('of 4 for this customer');

        // A third joins the same set, whichever one it is copied from.
        $this->actingAs($staff)->post(route('customer-requests.christmas.hampers.copy', $copy));
        $this->assertSame(3, CustomerRequest::christmas()->where('hamper_group_id', $first->id)->count());
    }

    public function test_the_hamper_form_saves_and_opens_another_hamper_for_the_customer(): void
    {
        $staff = $this->staff();

        $this->actingAs($staff)->get(route('customer-requests.christmas.hampers.create'))
            ->assertOk()
            ->assertSee('Save and add another hamper')
            ->assertSee('How many like this');

        // The fruit and veg form has no such button.
        $this->actingAs($staff)->get(route('customer-requests.christmas.create'))
            ->assertOk()
            ->assertDontSee('Save and add another hamper');

        $response = $this->actingAs($staff)->post(
            route('customer-requests.christmas.store'),
            $this->hamperPayload(['hamper_count' => '2', 'then' => 'another'])
        );

        [$first, $second] = CustomerRequest::christmas()->orderBy('id')->get()->all();
        $response->assertRedirect(route('customer-requests.christmas.edit', $second));

        $this->assertSame(2, $first->hamper_count);
        $this->assertSame(1, $second->hamper_count);
        $this->assertSame($first->id, $second->hamper_group_id);
        $this->assertSame(3, $second->items()->count());

        // Saving the second the same way makes a third in the same set.
        $this->actingAs($staff)->put(
            route('customer-requests.christmas.update', $second),
            $this->hamperPayload(['hamper_count' => '1', 'items' => [], 'then' => 'another'])
        )->assertSessionHasNoErrors();

        $this->assertSame(3, CustomerRequest::christmas()->where('hamper_group_id', $first->id)->count());

        // An ordinary save makes nothing more, and a fruit and veg order ignores the button's value.
        $this->actingAs($staff)->put(route('customer-requests.christmas.update', $second), $this->hamperPayload(['hamper_count' => '1']));
        $this->actingAs($staff)->post(route('customer-requests.christmas.store'), $this->payload([self::sprouts(1, 'kg')], ['then' => 'another']));
        $this->assertSame(4, CustomerRequest::christmas()->count());
    }

    public function test_one_hamper_is_split_off_an_order_for_several(): void
    {
        $staff = $this->staff();
        $this->actingAs($staff)->post(route('customer-requests.christmas.store'), $this->hamperPayload());
        $order = CustomerRequest::christmas()->sole();
        $this->actingAs($staff)->patch(route('customer-requests.christmas.stage', $order), ['stage' => 'packed']);

        $response = $this->actingAs($staff)->post(route('customer-requests.christmas.hampers.split', $order));
        $one = CustomerRequest::christmas()->whereKeyNot($order->id)->sole();
        $response->assertRedirect(route('customer-requests.christmas.show', $one));

        $order->refresh();
        $this->assertSame(2, $order->hamper_count);
        $this->assertEqualsWithDelta(2.0, (float) $order->items()->where('section', 'hamper')->value('quantity'), 0.001);
        $this->assertSame('packed', $order->load('items')->packingState());

        $this->assertSame(1, $one->hamper_count);
        $this->assertSame($order->id, $one->hamper_group_id);
        $this->assertSame('packed', $one->load('items')->packingState());

        // Collected on its own; the others are still waiting.
        $this->actingAs($staff)->patch(route('customer-requests.christmas.stage', $one), ['stage' => 'collected']);
        $this->assertFalse($one->fresh()->isOpen());
        $this->assertTrue($order->fresh()->isOpen());

        // The totals still count three hampers' worth between them... less the one collected.
        $cheese = collect(app(\App\Services\ChristmasOrderService::class)->totals()['matched'])->firstWhere('code', '5000000000048');
        $this->assertSame('0.5 kg', $cheese['total']);

        // A single hamper cannot be split, and neither can a fruit and veg order.
        $this->actingAs($staff)->post(route('customer-requests.christmas.hampers.split', $one))->assertSessionHas('error');
        $plain = $this->order([self::sprouts(1, 'kg')]);
        $this->actingAs($staff)->post(route('customer-requests.christmas.hampers.split', $plain))->assertSessionHas('error');
        $this->actingAs($staff)->post(route('customer-requests.christmas.hampers.copy', $plain))->assertSessionHas('error');
        $this->assertSame(3, CustomerRequest::christmas()->count());
    }

    public function test_totals_count_a_hampers_contents_once_per_hamper_and_leave_the_hamper_out(): void
    {
        $this->actingAs($this->staff())->post(route('customer-requests.christmas.store'), $this->hamperPayload());
        $this->order([['product_code' => '5000000000048', 'product_name' => 'Mossfield Farmhouse', 'quantity' => 0.5, 'unit' => 'kg', 'section' => 'cheese']]);

        $totals = app(ChristmasOrderService::class)->totals();
        $names = array_column(array_merge($totals['matched'], $totals['unmatched']), 'name');

        $this->assertNotContains('Hamper €60', $names);

        // 3 hampers × 0.25 kg, plus 0.5 kg on its own.
        $cheese = collect($totals['matched'])->firstWhere('code', '5000000000048');
        $this->assertSame('1.25 kg', $cheese['total']);
        $this->assertSame('6', collect($totals['matched'])->firstWhere('code', '5000000000055')['total']);
    }

    public function test_a_hamper_photo_is_shrunk_kept_with_the_order_and_shown_in_the_gallery(): void
    {
        Storage::fake('local');

        $this->actingAs($this->staff())->post(route('customer-requests.christmas.store'), $this->hamperPayload());
        $order = CustomerRequest::christmas()->sole();

        $this->actingAs($this->staff())
            ->post(route('customer-requests.christmas.photo.store', $order), ['photo' => UploadedFile::fake()->image('hamper.jpg', 3000, 2000)])
            ->assertSessionHas('success');

        $first = $order->refresh()->hamper_photo_path;
        Storage::disk('local')->assertExists($first);
        [$width, $height] = getimagesizefromstring(Storage::disk('local')->get($first));
        $this->assertSame([1600, 1067], [$width, $height]);

        $this->actingAs($this->staff())
            ->get(route('customer-requests.christmas.photo', $order))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');
        $this->actingAs($this->staff())
            ->get(route('customer-requests.christmas.hampers'))
            ->assertOk()
            ->assertSee('Hetty Hamper');

        // Not a picture: refused. A new photo replaces the old file.
        $this->actingAs($this->staff())
            ->post(route('customer-requests.christmas.photo.store', $order), ['photo_file' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('photo_file');
        $this->actingAs($this->staff())
            ->post(route('customer-requests.christmas.photo.store', $order), ['photo_file' => UploadedFile::fake()->image('again.png', 800, 600)]);

        $second = $order->refresh()->hamper_photo_path;
        $this->assertNotSame($first, $second);
        Storage::disk('local')->assertMissing($first);

        $this->actingAs($this->staff())->delete(route('customer-requests.christmas.photo.remove', $order));
        $this->assertNull($order->refresh()->hamper_photo_path);
        Storage::disk('local')->assertMissing($second);

        // A fruit and veg order has no photo.
        $plain = $this->order([self::sprouts(1, 'bag')]);
        $this->actingAs($this->staff())
            ->post(route('customer-requests.christmas.photo.store', $plain), ['photo' => UploadedFile::fake()->image('x.jpg')])
            ->assertNotFound();
    }

    private function staff(string $role = 'employee'): User
    {
        $role = Role::firstOrCreate(['name' => $role], ['display_name' => ucfirst($role)]);
        $permission = Permission::firstOrCreate(
            ['name' => 'customer-requests.manage'],
            ['display_name' => 'Manage Customer Requests', 'module' => 'Customer Requests']
        );
        $role->givePermissionTo($permission);

        return User::factory()->create(['role_id' => $role->id]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<string, mixed>  $header
     */
    private function payload(array $items, array $header = []): array
    {
        return $header + [
            'customer_name' => 'Olive Seymour',
            'customer_phone' => '087 641 2532',
            'wanted_on' => '2026-12-23',
            'collection_slot' => 'AM',
            'payment_status' => 'card',
            'items' => $items,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<string, mixed>  $header
     */
    private function order(array $lines, array $header = []): CustomerRequest
    {
        return app(ChristmasOrderService::class)->create(
            $header + ['customer_name' => 'Olive Seymour', 'wanted_on' => '2026-12-23', 'collection_slot' => 'AM'],
            $lines,
            $this->staff()
        );
    }

    private static function sprouts(float $quantity, string $unit): array
    {
        return ['product_code' => self::SPROUTS, 'product_name' => 'Brussels Sprouts', 'description' => 'Brussels Sprouts', 'quantity' => $quantity, 'unit' => $unit, 'section' => 'veg'];
    }

    public function test_an_order_is_saved_with_linked_and_typed_lines(): void
    {
        $response = $this->actingAs($this->staff())->post(route('customer-requests.christmas.store'), $this->payload([
            self::sprouts(2, 'bag'),
            ['product_code' => self::BRIE, 'product_name' => 'Brie small', 'description' => 'Brie small', 'quantity' => 3, 'unit' => 'unit', 'section' => 'cheese', 'notes' => '0.18 kg pieces'],
            ['description' => 'Purple sprouting broccoli', 'quantity' => '1,5', 'unit' => 'kg', 'section' => 'veg'],
        ]));

        $order = CustomerRequest::firstOrFail();

        $response->assertRedirect(route('customer-requests.christmas.show', $order));

        $this->assertSame(CustomerRequest::TYPE_CHRISTMAS, $order->type);
        $this->assertSame('AM', $order->collection_slot);
        $this->assertSame('card', $order->payment_status);
        $this->assertSame('2026-12-23', $order->wanted_on->toDateString());

        [$sprouts, $brie, $typed] = $order->items->all();

        $this->assertSame('bag', $sprouts->unit);
        $this->assertSame('veg', $sprouts->section);
        $this->assertSame('2 bags', $sprouts->quantityLabel());
        $this->assertSame('cheese', $brie->section);
        $this->assertSame('0.18 kg pieces', $brie->notes);
        $this->assertNull($typed->product_code);
        $this->assertSame('1.5 kg', $typed->quantityLabel());
        $this->assertSame(CustomerRequestItem::STATUS_PENDING, $typed->status);
    }

    public function test_an_order_needs_a_collection_day_a_line_and_a_known_unit(): void
    {
        $this->actingAs($this->staff())
            ->post(route('customer-requests.christmas.store'), $this->payload(
                [['description' => 'Sprouts', 'quantity' => 1, 'unit' => 'case']],
                ['wanted_on' => '']
            ))
            ->assertSessionHasErrors(['wanted_on', 'items.0.unit']);

        $this->actingAs($this->staff())
            ->post(route('customer-requests.christmas.store'), $this->payload([]))
            ->assertSessionHasErrors('items');

        $this->assertSame(0, CustomerRequest::count());
    }

    public function test_the_everyday_request_form_still_refuses_christmas_units(): void
    {
        $this->actingAs($this->staff())
            ->post(route('customer-requests.store'), [
                'customer_name' => 'Walk-in Wendy',
                'items' => [['description' => 'Sprouts', 'quantity' => 1, 'unit' => 'kg']],
            ])
            ->assertSessionHasErrors('items.0.unit');
    }

    public function test_the_form_lists_favourites_then_till_products_by_section(): void
    {
        ChristmasOrderFavourite::query()->delete();
        ChristmasOrderFavourite::create(['section' => 'veg', 'name' => 'Sprouts', 'product_code' => self::SPROUTS, 'default_unit' => 'bag', 'position' => 0]);
        ChristmasOrderFavourite::create(['section' => 'veg', 'name' => 'Parsnips', 'default_unit' => 'bag', 'position' => 1]);

        $catalogue = collect(app(ChristmasOrderService::class)->catalogue());

        // Favourites first; the linked one replaces its till product's own row.
        $this->assertSame(['Sprouts', 'Parsnips', 'Carrots'], $catalogue->where('section', 'veg')->pluck('name')->values()->all());
        $this->assertSame('bag', $catalogue->firstWhere('name', 'Sprouts')['unit']);
        $this->assertNull($catalogue->firstWhere('name', 'Parsnips')['code']);

        // Units: veg defaults to kg, a label unit of "each" is each, cheese is always kg
        // (the till's scale flag is off for every cheese, so it is ignored).
        $this->assertSame('kg', $catalogue->firstWhere('name', 'Carrots')['unit']);
        $this->assertSame('unit', $catalogue->firstWhere('name', 'Lemons')['unit']);
        $this->assertSame('kg', $catalogue->firstWhere('name', 'Brie small')['unit']);
        $this->assertSame('kg', $catalogue->firstWhere('name', 'Mossfield Farmhouse')['unit']);

        // Not on the till, or on it in another category: not listed.
        $this->assertNull($catalogue->firstWhere('name', 'Hidden turnip'));
        $this->assertNull($catalogue->firstWhere('name', 'Oat drink'));

        $this->actingAs($this->staff())
            ->get(route('customer-requests.christmas.create'))
            ->assertOk()
            ->assertSee('New Christmas order')
            ->assertSee('Mossfield Farmhouse');
    }

    public function test_products_with_a_till_photo_carry_a_thumbnail_url(): void
    {
        DB::connection('pos')->table('PRODUCTS')->where('CODE', self::SPROUTS)->update(['IMAGE' => 'not-really-a-jpeg']);

        $catalogue = collect(app(ChristmasOrderService::class)->catalogue());
        $url = $catalogue->firstWhere('code', self::SPROUTS)['image_url'];

        // The Shop's small thumbnail, never the stored photo.
        $this->assertStringStartsWith(route('shop.product-photo', ['code' => self::SPROUTS]), $url);
        $this->assertNull($catalogue->firstWhere('code', self::CARROTS)['image_url']);

        $order = $this->order([self::sprouts(2, 'bag'), ['description' => 'Parsley', 'quantity' => 1, 'unit' => 'bunch', 'section' => 'veg']]);
        $totals = app(ChristmasOrderService::class)->totals();

        $this->assertSame($url, $totals['matched'][0]['image_url']);
        $this->assertNull($totals['unmatched'][0]['image_url']);

        $this->actingAs($this->staff())
            ->get(route('customer-requests.christmas.show', $order))
            ->assertOk()
            ->assertSee($url, false);
    }

    public function test_totals_add_up_per_product_and_unit_across_orders(): void
    {
        $this->order([self::sprouts(2, 'bag'), ['description' => 'Sprouts', 'quantity' => 1, 'unit' => 'kg', 'section' => 'veg']]);
        $this->order([self::sprouts(4, 'bag'), self::sprouts(3, 'kg')], ['customer_name' => 'Brian Townsend', 'wanted_on' => '2026-12-24']);
        $this->order([['description' => 'sprouts.', 'quantity' => 2, 'unit' => 'kg', 'section' => 'veg']], ['customer_name' => 'Josie', 'wanted_on' => '2026-12-24']);

        $service = app(ChristmasOrderService::class);
        $totals = $service->totals();

        $this->assertCount(1, $totals['matched']);
        $this->assertSame('3 kg + 6 bags', $totals['matched'][0]['total']);
        $this->assertSame(['Olive Seymour', 'Brian Townsend', 'Brian Townsend'], array_column($totals['matched'][0]['lines'], 'customer'));

        // Typed lines group by their text, whatever the case or punctuation.
        $this->assertCount(1, $totals['unmatched']);
        $this->assertSame('3 kg', $totals['unmatched'][0]['total']);

        // One collection day only.
        $day = $service->totals('2026-12-24');
        $this->assertSame('3 kg + 4 bags', $day['matched'][0]['total']);
        $this->assertSame('2 kg', $day['unmatched'][0]['total']);

        $this->actingAs($this->staff())
            ->get(route('customer-requests.christmas.totals', ['day' => '2026-12-24']))
            ->assertOk()
            ->assertSee('3 kg + 4 bags')
            ->assertSee('To match')
            ->assertDontSee('Olive Seymour');
    }

    public function test_matching_a_typed_line_links_every_line_typed_the_same_way(): void
    {
        ChristmasOrderFavourite::query()->delete();
        $favourite = ChristmasOrderFavourite::create(['section' => 'veg', 'name' => 'Sprouts', 'default_unit' => 'bag', 'position' => 0]);

        $first = $this->order([['description' => 'Sprouts', 'quantity' => 1, 'unit' => 'kg', 'section' => 'veg']]);
        $second = $this->order([['description' => 'sprouts ', 'quantity' => 2, 'unit' => 'bag', 'section' => 'veg'], ['description' => 'Parsley', 'quantity' => 1, 'unit' => 'bunch', 'section' => 'veg']]);

        $this->actingAs($this->staff())
            ->patch(route('customer-requests.christmas.match', $first->items[0]), ['product_code' => self::SPROUTS, 'same_text' => '1'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(self::SPROUTS, $first->items[0]->fresh()->product_code);
        $this->assertSame('Brussels Sprouts', $second->items[0]->fresh()->product_name);
        // What was typed is kept beside the product it became.
        $this->assertSame('Sprouts', $first->items[0]->fresh()->description);
        $this->assertNull($second->items[1]->fresh()->product_code);
        $this->assertSame(self::SPROUTS, $favourite->fresh()->product_code);

        $totals = app(ChristmasOrderService::class)->totals();
        $this->assertSame('1 kg + 2 bags', $totals['matched'][0]['total']);
        $this->assertCount(1, $totals['unmatched']);
    }

    public function test_matching_to_a_product_that_does_not_exist_changes_nothing(): void
    {
        $order = $this->order([['description' => 'Sprouts', 'quantity' => 1, 'unit' => 'kg', 'section' => 'veg']]);

        $this->actingAs($this->staff())
            ->patch(route('customer-requests.christmas.match', $order->items[0]), ['product_code' => 'nope'])
            ->assertSessionHas('error');

        $this->assertNull($order->items[0]->fresh()->product_code);
    }

    public function test_an_order_is_packed_then_collected_and_can_be_put_back(): void
    {
        $order = $this->order([self::sprouts(2, 'bag'), ['description' => 'Parsley', 'quantity' => 1, 'unit' => 'bunch', 'section' => 'veg']]);
        $user = $this->staff();
        $stage = fn (string $to) => $this->actingAs($user)
            ->patch(route('customer-requests.christmas.stage', $order), ['stage' => $to])
            ->assertSessionHas('success');

        $this->assertSame('new', $order->packingState());

        // One line packed from the packing sheet, through the everyday status route.
        $this->actingAs($user)->patch(route('customer-requests.items.status', $order->items[0]), ['status' => 'put_aside']);
        $this->assertSame('part', $order->fresh('items')->packingState());

        $stage('packed');
        $this->assertSame('packed', $order->fresh('items')->packingState());
        $this->assertTrue($order->fresh()->isOpen());

        $stage('collected');
        $this->assertSame('collected', $order->fresh('items')->packingState());
        $this->assertFalse($order->fresh()->isOpen());

        // Undo, all the way back: the order reopens.
        $stage('new');
        $this->assertSame('new', $order->fresh('items')->packingState());
        $this->assertTrue($order->fresh()->isOpen());

        // Every step is in the status log: pending → put aside → collected for a line.
        $this->assertGreaterThanOrEqual(5, $order->items[1]->statusLogs()->count());
    }

    public function test_packed_quantities_show_in_the_totals(): void
    {
        $order = $this->order([self::sprouts(2, 'bag')]);
        $this->order([self::sprouts(1, 'bag')], ['customer_name' => 'Josie']);

        app(ChristmasOrderService::class)->setStage($order, 'packed', $this->staff());

        $row = app(ChristmasOrderService::class)->totals()['matched'][0];

        $this->assertSame('3 bags', $row['total']);
        $this->assertSame('2 bags', $row['packed']);
    }

    public function test_editing_an_order_keeps_line_statuses_and_drops_removed_lines(): void
    {
        $order = $this->order([self::sprouts(2, 'bag'), ['description' => 'Parsley', 'quantity' => 1, 'unit' => 'bunch', 'section' => 'veg']]);
        $user = $this->staff();
        app(ChristmasOrderService::class)->setStage($order, 'packed', $user);

        $this->actingAs($user)
            ->put(route('customer-requests.christmas.update', $order), $this->payload([
                ['id' => $order->items[0]->id] + self::sprouts(3, 'kg'),
                ['product_code' => self::CARROTS, 'product_name' => 'Carrots', 'description' => 'Carrots', 'quantity' => 1, 'unit' => 'bag', 'section' => 'veg'],
            ], ['collection_slot' => '', 'payment_status' => 'cash']))
            ->assertRedirect(route('customer-requests.christmas.show', $order));

        $order = $order->fresh('items');

        $this->assertSame(CustomerRequest::TYPE_CHRISTMAS, $order->type);
        $this->assertNull($order->collection_slot);
        $this->assertSame('cash', $order->payment_status);
        $this->assertSame(['Brussels Sprouts', 'Carrots'], $order->items->map->label()->all());
        $this->assertSame('3 kg', $order->items[0]->quantityLabel());
        $this->assertSame(CustomerRequestItem::STATUS_PUT_ASIDE, $order->items[0]->status);
        $this->assertSame(CustomerRequestItem::STATUS_PENDING, $order->items[1]->status);
        $this->assertSame('part', $order->packingState());
    }

    public function test_a_line_of_another_order_cannot_be_edited_into_this_one(): void
    {
        $order = $this->order([self::sprouts(2, 'bag')]);
        $other = $this->order([self::sprouts(1, 'bag')], ['customer_name' => 'Josie']);

        $this->actingAs($this->staff())
            ->put(route('customer-requests.christmas.update', $order), $this->payload([
                ['id' => $other->items[0]->id] + self::sprouts(9, 'bag'),
            ]))
            ->assertSessionHasErrors('items.0.id');
    }

    public function test_christmas_orders_stay_off_the_board_the_counts_and_receiving(): void
    {
        $order = $this->order([self::sprouts(2, 'bag')], ['wanted_on' => today()->toDateString()]);
        $service = app(CustomerRequestService::class);

        foreach (CustomerRequestService::STAFF_VIEWS as $view) {
            $rows = $service->boardRows($view);
            $this->assertSame([], [...$rows['due'], ...$rows['open'], ...$rows['done']], "Christmas line shown in the {$view} view");
        }

        $this->assertSame(['all' => 0, 'open' => 0, 'ordered' => 0, 'aside' => 0], $service->boardRows()['counts']);
        $this->assertSame(['due' => 0, 'put_aside' => 0, 'arrived' => 0], $service->dashboardCounts());
        $this->assertTrue($service->awaitingArrivalByBarcode([self::SPROUTS])->isEmpty());
        $this->assertSame(0, $service->recordArrival(self::SPROUTS, 6, 'session-1'));
        $this->assertNull($order->items[0]->fresh()->arrived_at);

        app(ChristmasOrderService::class)->setStage($order, 'packed', $this->staff());
        $this->assertSame(0, $service->dashboardCounts()['put_aside']);
        $this->assertSame([], $service->boardRows('aside')['open']);

        $this->assertSame([], $service->board(true)['due']->all());

        // The board says how to reach them instead.
        $this->actingAs($this->staff())
            ->get(route('customer-requests.index'))
            ->assertOk()
            ->assertSee('Christmas orders')
            ->assertDontSee('Olive Seymour');
    }

    public function test_the_everyday_screens_send_a_christmas_order_to_its_own(): void
    {
        $order = $this->order([self::sprouts(2, 'bag')]);
        $general = CustomerRequest::factory()->create();

        $this->actingAs($this->staff())->get(route('customer-requests.show', $order))
            ->assertRedirect(route('customer-requests.christmas.show', $order));
        $this->actingAs($this->staff())->get(route('customer-requests.edit', $order))
            ->assertRedirect(route('customer-requests.christmas.edit', $order));

        // And the Christmas screens do not open an everyday request.
        $this->actingAs($this->staff())->get(route('customer-requests.christmas.show', $general))->assertNotFound();
        $this->actingAs($this->staff())->get(route('customer-requests.christmas.edit', $general))->assertNotFound();
    }

    public function test_the_order_list_and_packing_sheet_render(): void
    {
        $order = $this->order(
            [self::sprouts(2, 'bag'), ['description' => 'Parsley', 'quantity' => 1, 'unit' => 'bunch', 'section' => 'veg', 'notes' => 'if we have it']],
            ['payment_status' => 'card', 'customer_phone' => '087 641 2532']
        );
        $user = $this->staff();

        $this->actingAs($user)->get(route('customer-requests.christmas.index'))
            ->assertOk()
            ->assertSee('Wednesday 23 December')
            ->assertSee('Olive Seymour')
            ->assertSee('Paid card')
            ->assertSee('To pack');

        $this->actingAs($user)->get(route('customer-requests.christmas.show', $order))
            ->assertOk()
            ->assertSee('2 bags')
            ->assertSee('if we have it')
            ->assertSee('087 641 2532');

        $this->actingAs($user)->get(route('customer-requests.christmas.edit', $order))
            ->assertOk()
            ->assertSee('Edit Christmas order');

        // Finished orders have their own tab.
        app(ChristmasOrderService::class)->setStage($order, 'collected', $user);

        $this->actingAs($user)->get(route('customer-requests.christmas.index'))->assertDontSee('Olive Seymour');
        $this->actingAs($user)->get(route('customer-requests.christmas.index', ['show' => 'collected']))->assertSee('Olive Seymour');
    }

    public function test_cancelling_an_order_closes_it(): void
    {
        $order = $this->order([self::sprouts(2, 'bag')]);

        $this->actingAs($this->staff())
            ->post(route('customer-requests.christmas.cancel', $order))
            ->assertRedirect(route('customer-requests.christmas.index'));

        $this->assertFalse($order->fresh()->isOpen());
        $this->assertSame('cancelled', $order->fresh('items')->packingState());
        $this->assertSame([], app(ChristmasOrderService::class)->totals()['matched']);
    }

    public function test_only_managers_and_admins_edit_the_favourites(): void
    {
        $this->actingAs($this->staff())->get(route('customer-requests.christmas.favourites'))->assertForbidden();
        $this->actingAs($this->staff())->put(route('customer-requests.christmas.favourites.save'), ['favourites' => []])->assertForbidden();

        $manager = $this->staff('manager');

        $this->actingAs($manager)->get(route('customer-requests.christmas.favourites'))->assertOk();

        $this->actingAs($manager)
            ->put(route('customer-requests.christmas.favourites.save'), ['favourites' => [
                ['section' => 'cheese', 'name' => 'Brie', 'product_code' => self::BRIE, 'default_unit' => 'unit'],
                ['section' => 'veg', 'name' => 'Parsnips', 'product_code' => '', 'default_unit' => 'bag'],
            ]])
            ->assertRedirect(route('customer-requests.christmas.favourites'));

        $this->assertSame(
            [['cheese', 'Brie', self::BRIE, 0], ['veg', 'Parsnips', null, 1]],
            ChristmasOrderFavourite::orderBy('position')->get()->map(fn ($f) => [$f->section, $f->name, $f->product_code, $f->position])->all()
        );
    }

    public function test_guests_cannot_reach_christmas_orders(): void
    {
        $this->get(route('customer-requests.christmas.index'))->assertRedirect(route('login'));
    }
}
