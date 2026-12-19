<?php

namespace Tests\Feature\Shop;

use App\Models\CustomerRequest;
use App\Models\CustomerRequestItem;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TillPin;
use App\Models\User;
use App\Services\ChristmasOrderService;
use App\Services\CustomerRequestService;
use App\Services\Till\TillPinService;
use App\Services\Till\TillTicketBuilder;
use App\Support\PosProductAttributes;
use DomainException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Hamper orders and sample hampers as tickets on the till's pinned list
 * (POS SHAREDTICKETS): what goes on the ticket, that only our own rows are
 * ever changed, finding the sale afterwards, and that sample hampers stay out
 * of everything else. The bytes of the ticket itself are SharedTicketEncoderTest's.
 */
class TillPinTest extends TestCase
{
    use RefreshDatabase;

    private const CHEESE = '5000000000048';

    private const DRINK = '5000000000055';

    private const BEER = '5000000000062';

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('till.pins_enabled', true);
        Config::set('database.connections.pos', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        DB::purge('pos');

        $pos = DB::connection('pos')->getSchemaBuilder();

        $pos->create('PRODUCTS', function (Blueprint $table) {
            $table->string('ID')->primary();
            $table->string('REFERENCE')->nullable();
            $table->string('CODE')->unique();
            $table->string('NAME')->nullable();
            $table->string('DISPLAY')->nullable();
            $table->double('PRICEBUY')->default(0);
            $table->double('PRICESELL')->default(0);
            $table->string('CATEGORY')->nullable();
            $table->string('TAXCAT')->nullable();
            $table->string('ATTRIBUTESET_ID')->nullable();
            $table->binary('IMAGE')->nullable();
            $table->boolean('ISCOM')->default(false);
            $table->boolean('ISSCALE')->default(false);
            $table->boolean('ISKITCHEN')->default(false);
            $table->boolean('ISSERVICE')->default(false);
            $table->text('ATTRIBUTES')->nullable();
            $table->integer('ISVPRICE')->default(0);
            $table->integer('ISVERPATRIB')->default(0);
            $table->string('TEXTTIP')->nullable();
            $table->integer('WARRANTY')->default(0);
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
            $table->string('CUSTCATEGORY')->nullable();
            $table->string('PARENTID')->nullable();
            $table->double('RATE')->default(0);
            $table->boolean('RATECASCADE')->default(false);
            $table->integer('RATEORDER')->nullable();
        });
        $pos->create('SHAREDTICKETS', function (Blueprint $table) {
            $table->string('ID')->primary();
            $table->string('NAME');
            $table->binary('CONTENT')->nullable();
            $table->string('APPUSER')->nullable();
            $table->integer('PICKUPID')->default(0);
        });
        $pos->create('RECEIPTS', function (Blueprint $table) {
            $table->string('ID')->primary();
            $table->string('MONEY')->nullable();
            $table->dateTime('DATENEW');
        });
        $pos->create('TICKETS', function (Blueprint $table) {
            $table->string('ID')->primary();
            $table->integer('TICKETTYPE')->default(0);
            $table->integer('TICKETID');
            $table->string('PERSON')->nullable();
        });
        $pos->create('TICKETLINES', function (Blueprint $table) {
            $table->string('TICKET');
            $table->integer('LINE');
            $table->string('PRODUCT')->nullable();
            $table->double('UNITS')->default(1);
            $table->double('PRICE')->default(0);
            $table->string('TAXID')->nullable();
            $table->text('ATTRIBUTES')->nullable();
        });
        $pos->create('PAYMENTS', function (Blueprint $table) {
            $table->string('ID')->primary();
            $table->string('RECEIPT');
            $table->string('PAYMENT');
            $table->double('TOTAL')->default(0);
        });

        DB::connection('pos')->table('TAXCATEGORIES')->insert([
            ['ID' => '000', 'NAME' => 'Zero'],
            ['ID' => '002', 'NAME' => 'Standard'],
        ]);
        DB::connection('pos')->table('TAXES')->insert([
            ['ID' => '000', 'NAME' => 'Tax Zero', 'CATEGORY' => '000', 'RATE' => 0, 'CUSTCATEGORY' => null],
            ['ID' => '002', 'NAME' => 'Tax Standard', 'CATEGORY' => '002', 'RATE' => 0.23, 'CUSTCATEGORY' => null],
            // A rate for one customer group must never be the one picked.
            ['ID' => '002-trade', 'NAME' => 'Trade', 'CATEGORY' => '002', 'RATE' => 0, 'CUSTCATEGORY' => 'trade'],
        ]);

        // Cheese at €20 a kg with no VAT; an oat drink at €2.00 net, €2.46 with VAT;
        // a beer at €3.00 with VAT that carries a 15c bottle deposit.
        DB::connection('pos')->table('PRODUCTS')->insert([
            ['ID' => 'p-farm', 'NAME' => 'Mossfield Farmhouse', 'CODE' => self::CHEESE, 'CATEGORY' => '032', 'TAXCAT' => '000', 'PRICESELL' => 20, 'TEXTTIP' => 'Mossfield', 'ATTRIBUTES' => null],
            ['ID' => 'p-oats', 'NAME' => 'Oat drink', 'CODE' => self::DRINK, 'CATEGORY' => '001', 'TAXCAT' => '002', 'PRICESELL' => 2, 'TEXTTIP' => null, 'ATTRIBUTES' => null],
            ['ID' => 'p-beer', 'NAME' => 'Stout', 'CODE' => self::BEER, 'CATEGORY' => '010', 'TAXCAT' => '002', 'PRICESELL' => 3 / 1.23, 'TEXTTIP' => null,
                'ATTRIBUTES' => PosProductAttributes::withDeposit(null, 'dep-15', 'Bottle deposit', '0.15')],
        ]);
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

    private static function cheese(float $quantity = 0.25, string $unit = 'kg'): array
    {
        return ['product_code' => self::CHEESE, 'product_name' => 'Mossfield Farmhouse', 'quantity' => $quantity, 'unit' => $unit, 'section' => 'cheese'];
    }

    private static function drink(float $quantity = 2): array
    {
        return ['product_code' => self::DRINK, 'product_name' => 'Oat drink', 'quantity' => $quantity, 'unit' => 'unit', 'section' => 'other'];
    }

    /** Three €60 hampers, each with 250 g of cheese and two oat drinks. */
    private function hamperOrder(?array $lines = null, array $header = []): CustomerRequest
    {
        return app(ChristmasOrderService::class)->create(
            $header + ['customer_name' => 'Hetty Hamper', 'wanted_on' => '2026-12-22', 'hamper_count' => 3, 'hamper_budget' => 60],
            $lines ?? [self::cheese(), self::drink()],
            $this->staff()
        );
    }

    private function sample(?array $lines = null): CustomerRequest
    {
        return app(ChristmasOrderService::class)->createSample(
            ['customer_name' => 'Cheese lover', 'hamper_budget' => 30],
            $lines ?? [self::cheese(), self::drink()],
            $this->staff()
        );
    }

    private function till(): TillPinService
    {
        return app(TillPinService::class);
    }

    private function pinned(string $uuid): ?object
    {
        return DB::connection('pos')->table('SHAREDTICKETS')->where('ID', $uuid)->first();
    }

    /** What the till does when a pinned ticket is opened: the row goes. */
    private function openAtTill(TillPin $pin): void
    {
        DB::connection('pos')->table('SHAREDTICKETS')->where('ID', $pin->uuid)->delete();
    }

    /** A paid ticket on the till whose lines carry the pin's reference, as uniCenta saves them. */
    private function sellAtTill(TillPin $pin, array $payments = ['magcard' => 29.76], int $type = 0, string $receipt = 'r-1', int $number = 4711): void
    {
        $pos = DB::connection('pos');
        $pos->table('RECEIPTS')->insert(['ID' => $receipt, 'DATENEW' => now()->addMinutes(10)->toDateTimeString()]);
        $pos->table('TICKETS')->insert(['ID' => $receipt, 'TICKETTYPE' => $type, 'TICKETID' => $number]);
        $pos->table('TICKETLINES')->insert([
            // Somebody added a carrier bag at the till: no reference on that line.
            ['TICKET' => $receipt, 'LINE' => 0, 'PRODUCT' => 'p-bag', 'ATTRIBUTES' => PosProductAttributes::serialize(['product.name' => 'Bag'], 'uniCenta oPOS')],
            ['TICKET' => $receipt, 'LINE' => 1, 'PRODUCT' => 'p-farm', 'ATTRIBUTES' => PosProductAttributes::serialize([
                'product.name' => 'Mossfield Farmhouse',
                TillPinService::PROP_PIN => $pin->uuid,
                TillPinService::PROP_ORDER => (string) $pin->customer_request_id,
            ], 'uniCenta oPOS')],
        ]);
        foreach ($payments as $tender => $total) {
            $pos->table('PAYMENTS')->insert(['ID' => $receipt.'-'.$tender, 'RECEIPT' => $receipt, 'PAYMENT' => $tender, 'TOTAL' => $total]);
        }
    }

    public function test_a_hamper_order_goes_to_the_pinned_list_at_till_prices(): void
    {
        $order = $this->hamperOrder([
            self::cheese(),
            self::drink(),
            ['description' => 'Wicker basket', 'quantity' => 1, 'unit' => 'unit', 'section' => 'other'],
        ]);

        $this->actingAs($this->staff())
            ->get(route('customer-requests.christmas.show', $order))
            ->assertOk()
            ->assertSee('Send to till')
            ->assertSee('Ticket total for 3 hampers')
            ->assertSee('€29.76')
            ->assertSee('Wicker basket');

        $this->actingAs($this->staff())
            ->post(route('customer-requests.christmas.till.push', $order))
            ->assertSessionHas('success');

        $pin = TillPin::sole();

        // Contents are per hamper: three hampers, so 750 g and six drinks.
        $this->assertSame([
            ['Mossfield Farmhouse', 0.75, 15.0],
            ['Oat drink', 6.0, 14.76],
        ], array_map(fn ($line) => [$line['name'], (float) $line['quantity'], (float) $line['value']], $pin->lines['sent']));
        $this->assertSame('29.76', $pin->total);
        $this->assertSame('Wicker basket', $pin->lines['skipped'][0]['name']);

        $row = $this->pinned($pin->uuid);
        $this->assertSame('Hamper: Hetty Hamper (Tue 22 Dec)', $row->NAME);
        $this->assertSame(0, (int) $row->PICKUPID);
        $this->assertStringStartsWith("\xAC\xED\x00\x05", $row->CONTENT);
        // Every line is stamped with the pin, which is how the sale is found.
        $this->assertSame(2, substr_count($row->CONTENT, TillPinService::PROP_PIN));
        $this->assertSame(1 + 2 + 2, substr_count($row->CONTENT, $pin->uuid));   // the ticket's id, the same on each line, and each line's stamp
        $this->assertStringContainsString('p-farm', $row->CONTENT);
        $this->assertStringNotContainsString('Wicker basket', $row->CONTENT);

        $this->actingAs($this->staff())
            ->get(route('customer-requests.christmas.show', $order))
            ->assertOk()
            ->assertSee('On the till')
            ->assertSee('Remove from till')
            ->assertDontSee('Send to till');

        $this->actingAs($this->staff())
            ->get(route('customer-requests.christmas.index'))
            ->assertOk()
            ->assertSee('On the till');
    }

    public function test_the_standard_rate_is_picked_and_the_full_till_price_is_used(): void
    {
        DB::connection('pos')->table('PRODUCTS')->where('ID', 'p-oats')->update(['PRICESELL' => 4.065040650406504]);

        $preview = $this->till()->preview($this->hamperOrder([self::drink(3)], ['hamper_count' => 1]));

        $line = $preview['ticket'][0];
        $this->assertSame('002', $line->tax->id);
        $this->assertSame(0.23, $line->tax->rate);
        $this->assertEqualsWithDelta(4.065040650406504, $line->price, 1e-9);
        $this->assertSame(15.0, $preview['total']);   // 3 × €5.00, not 3 × a rounded net price
        $this->assertSame('Oat drink', $line->properties['product.name']);
        $this->assertSame('002', $line->properties['product.taxcategoryid']);
        $this->assertSame('001', $line->properties['product.categoryid']);
        $this->assertSame('false', $line->properties['product.service']);
        $this->assertArrayNotHasKey('product.texttip', $line->properties);
    }

    public function test_a_euro_amount_becomes_a_weight_and_unknown_products_are_left_off(): void
    {
        $order = $this->hamperOrder([
            self::cheese(5, 'eur'),
            ['product_code' => '999', 'product_name' => 'Gone', 'quantity' => 1, 'unit' => 'unit', 'section' => 'other'],
        ], ['hamper_count' => 1]);

        $preview = $this->till()->preview($order);

        $this->assertCount(1, $preview['ticket']);
        $this->assertSame(0.25, $preview['ticket'][0]->multiply);   // €5 of a €20/kg cheese
        $this->assertSame(5.0, $preview['total']);
        $this->assertSame('Not found on the till.', $preview['skipped'][0]['reason']);
    }

    public function test_a_typed_line_with_a_price_goes_on_as_the_tills_own_typed_line(): void
    {
        DB::connection('pos')->table('PRODUCTS')->insert(
            ['ID' => TillTicketBuilder::FREE_LINE_PRODUCT, 'NAME' => '***', 'CODE' => 'xxx999', 'CATEGORY' => '000', 'TAXCAT' => '002', 'PRICESELL' => 0, 'ISSERVICE' => true],
        );

        $typed = fn (string $name, array $with) => $with + ['description' => $name, 'unit' => 'unit', 'section' => 'other'];

        $order = $this->hamperOrder([
            self::cheese(),
            $typed('Wicker basket', ['quantity' => 2, 'unit_price' => 4.5]),
            $typed('Local honey', ['quantity' => 7.5, 'unit' => 'eur']),
            $typed('Ribbon', ['quantity' => 1]),
        ]);

        $preview = $this->till()->preview($order);

        $this->assertCount(3, $preview['ticket']);

        // Two baskets in each of three hampers, at the price typed, as the till's own typed line.
        $basket = $preview['ticket'][1];
        $this->assertSame(TillTicketBuilder::FREE_LINE_PRODUCT, $basket->productId);
        $this->assertSame(6.0, $basket->multiply);
        $this->assertSame(4.5, $basket->price);
        $this->assertSame('000', $basket->tax->id);
        $this->assertSame([
            'product.name' => 'Wicker basket',
            'product.com' => 'false',
            'product.kitchen' => 'false',
            'product.service' => 'false',
            'product.vprice' => 'false',
            'product.verpatrib' => 'false',
            'product.warranty' => 'false',
            'product.taxcategoryid' => '000',
        ], $basket->properties);

        // By value: one line of that amount for each hamper.
        $honey = $preview['ticket'][2];
        $this->assertSame(3.0, $honey->multiply);
        $this->assertSame(7.5, $honey->price);

        // 3 × (€5 cheese + €9 baskets + €7.50 honey)
        $this->assertSame(64.5, $preview['total']);
        $this->assertSame([['row' => 3, 'name' => 'Ribbon', 'reason' => 'Typed line with no price: add it at the till.']], $preview['skipped']);

        // It reaches the till, and a new name alone is a change to send.
        $pin = $this->till()->push($order, $this->staff());
        $this->assertNotNull($this->pinned($pin->uuid));

        $order->items->firstWhere('description', 'Wicker basket')->update(['description' => 'Willow basket']);
        $this->assertNotSame($preview['hash'], $this->till()->preview($order->fresh())['hash']);
    }

    public function test_a_typed_line_is_left_off_when_the_till_has_no_typed_line_product(): void
    {
        $order = $this->hamperOrder([
            ['description' => 'Wicker basket', 'quantity' => 1, 'unit' => 'unit', 'unit_price' => 4.5, 'section' => 'other'],
        ]);

        $preview = $this->till()->preview($order);

        $this->assertSame([], $preview['ticket']);
        $this->assertSame('The till cannot take a typed line: add it at the till.', $preview['skipped'][0]['reason']);
    }

    public function test_a_bottle_deposit_line_is_added_as_the_till_script_would(): void
    {
        $order = $this->hamperOrder([
            ['product_code' => self::BEER, 'product_name' => 'Stout', 'quantity' => 2, 'unit' => 'unit', 'section' => 'other'],
        ], ['hamper_count' => 2]);

        $preview = $this->till()->preview($order);

        $this->assertCount(2, $preview['ticket']);
        [$beer, $deposit] = $preview['ticket'];
        $this->assertSame('dep-15', $beer->properties['deposit.id']);
        $this->assertSame('dep-15', $deposit->productId);
        $this->assertSame(4.0, $deposit->multiply);
        $this->assertSame(0.15, $deposit->price);
        $this->assertSame('000', $deposit->tax->id);
        $this->assertSame([
            'product.name' => 'Bottle deposit',
            'product.taxcategoryid' => '000',
            'deposit.for' => 'p-beer',
            'product.service' => 'true',
        ], $deposit->properties);
        $this->assertSame(12.6, $preview['total']);   // 4 × €3.00 + 4 × €0.15
        $this->assertTrue($preview['lines'][1]['deposit']);
    }

    public function test_nothing_is_written_while_sending_is_switched_off(): void
    {
        Config::set('till.pins_enabled', false);
        $order = $this->hamperOrder();

        $this->actingAs($this->staff())
            ->get(route('customer-requests.christmas.show', $order))
            ->assertOk()
            ->assertDontSee('Send to till');

        $this->actingAs($this->staff())
            ->post(route('customer-requests.christmas.till.push', $order))
            ->assertSessionHas('error');

        $this->assertSame(0, TillPin::count());
        $this->assertSame(0, DB::connection('pos')->table('SHAREDTICKETS')->count());
    }

    public function test_only_hampers_go_to_the_till_and_an_order_has_one_ticket_at_a_time(): void
    {
        $user = $this->staff();
        $plain = app(ChristmasOrderService::class)->create(
            ['customer_name' => 'Olive', 'wanted_on' => '2026-12-23'],
            [self::cheese()],
            $user
        );

        $this->actingAs($user)->post(route('customer-requests.christmas.till.push', $plain))->assertNotFound();

        $order = $this->hamperOrder();
        $this->till()->push($order, $user);

        $this->actingAs($user)
            ->post(route('customer-requests.christmas.till.push', $order))
            ->assertSessionHas('error');
        $this->assertSame(1, TillPin::count());

        // A note-only hamper order has nothing to send.
        $empty = $this->hamperOrder([]);
        $this->expectException(DomainException::class);
        $this->till()->push($empty, $user);
    }

    public function test_update_and_remove_only_ever_touch_our_own_ticket(): void
    {
        $user = $this->staff();
        $order = $this->hamperOrder();
        $pin = $this->till()->push($order, $user);

        // A ticket somebody pinned at the till.
        DB::connection('pos')->table('SHAREDTICKETS')->insert(['ID' => 'till-made', 'NAME' => '(10:15 123)', 'CONTENT' => 'theirs', 'PICKUPID' => 7]);

        // The order changes: one more drink in each hamper.
        app(ChristmasOrderService::class)->update($order, ['customer_name' => 'Hetty Hamper', 'wanted_on' => '2026-12-22', 'hamper_count' => 3], [self::cheese(), self::drink(3)], $user);
        $order->refresh()->load('items');

        $this->assertTrue($this->till()->isStale($pin, $this->till()->preview($order)));

        $this->actingAs($user)
            ->get(route('customer-requests.christmas.show', $order))
            ->assertSee('Update on till');

        $before = $this->pinned($pin->uuid)->CONTENT;
        $this->actingAs($user)
            ->put(route('customer-requests.christmas.till.refresh', $pin))
            ->assertSessionHas('success');

        $pin->refresh();
        $this->assertSame('37.14', $pin->total);   // 0.75 kg cheese + 9 drinks
        $this->assertNotSame(bin2hex($before), bin2hex($this->pinned($pin->uuid)->CONTENT));
        $this->assertFalse($this->till()->isStale($pin, $this->till()->preview($order)));

        $this->actingAs($user)
            ->delete(route('customer-requests.christmas.till.remove', $pin))
            ->assertSessionHas('success');

        $this->assertNull($this->pinned($pin->uuid));
        $this->assertNotNull($pin->refresh()->removed_at);
        $this->assertSame([$pin->id => TillPin::STATE_REMOVED], $this->till()->states([$pin]));

        $theirs = $this->pinned('till-made');
        $this->assertSame('theirs', $theirs->CONTENT);
        $this->assertSame('(10:15 123)', $theirs->NAME);

        // With the ticket gone the order can be sent again.
        $this->assertNotSame($pin->id, $this->till()->push($order, $user)->id);
    }

    public function test_a_ticket_a_till_has_open_is_not_rewritten(): void
    {
        $user = $this->staff();
        $order = $this->hamperOrder();
        $pin = $this->till()->push($order, $user);

        $this->openAtTill($pin);

        $this->assertSame([$pin->id => TillPin::STATE_OPEN], $this->till()->states([$pin]));
        $this->assertFalse($this->till()->refresh($pin, $user));
        $this->assertNull($this->pinned($pin->uuid));

        $this->actingAs($user)
            ->get(route('customer-requests.christmas.show', $order))
            ->assertSee('Open at a till')
            ->assertSee('Stop following');

        // Stopping there deletes nothing on the till and closes the record.
        $this->assertFalse($this->till()->remove($pin, $user));
        $this->assertNotNull($pin->refresh()->removed_at);
    }

    public function test_a_ticket_lost_at_the_till_is_sent_again_under_a_new_id(): void
    {
        $user = $this->staff();
        $order = $this->hamperOrder();
        $pin = $this->till()->push($order, $user);

        // Still pinned: nothing is lost, so nothing is sent.
        $this->actingAs($user)
            ->get(route('customer-requests.christmas.show', $order))
            ->assertDontSee('Send to till again');
        $this->actingAs($user)
            ->post(route('customer-requests.christmas.till.resend', $pin))
            ->assertSessionHas('error');
        $this->assertNull($pin->refresh()->removed_at);
        $this->assertSame(1, TillPin::query()->count());

        $this->openAtTill($pin);

        $this->actingAs($user)
            ->get(route('customer-requests.christmas.show', $order))
            ->assertSee('Send to till again');

        // Switched off: refused, and the lost ticket is still followed.
        Config::set('till.pins_enabled', false);
        $this->actingAs($user)
            ->post(route('customer-requests.christmas.till.resend', $pin))
            ->assertSessionHas('error');
        $this->assertNull($pin->refresh()->removed_at);
        Config::set('till.pins_enabled', true);

        $this->actingAs($user)
            ->post(route('customer-requests.christmas.till.resend', $pin))
            ->assertSessionHas('success');

        $this->assertNotNull($pin->refresh()->removed_at);
        $this->assertSame($user->id, $pin->removed_by);
        $this->assertNull($this->pinned($pin->uuid));

        $new = $this->till()->livePin($order);
        $this->assertNotNull($new);
        $this->assertNotSame($pin->uuid, $new->uuid);
        $this->assertSame($pin->total, $new->total);
        $this->assertNotNull($this->pinned($new->uuid));
        $this->assertStringContainsString($new->uuid, $this->pinned($new->uuid)->CONTENT);
        $this->assertStringNotContainsString($pin->uuid, $this->pinned($new->uuid)->CONTENT);
        $this->assertSame([$new->id => TillPin::STATE_PINNED], $this->till()->states([$new]));
    }

    public function test_a_ticket_that_turns_out_sold_is_not_sent_again(): void
    {
        $user = $this->staff();
        $order = $this->hamperOrder();
        $pin = $this->till()->push($order, $user);

        $this->openAtTill($pin);
        $this->sellAtTill($pin);

        try {
            $this->till()->resend($pin, $user);
            $this->fail('A sold ticket was sent again.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('sold', $e->getMessage());
        }

        $this->assertNotNull($pin->refresh()->sold_at);
        $this->assertNull($pin->removed_at);
        $this->assertSame(1, TillPin::query()->count());
        $this->assertSame(0, DB::connection('pos')->table('SHAREDTICKETS')->count());
        $this->assertSame(CustomerRequest::PAYMENT_CARD, $order->refresh()->payment_status);
    }

    public function test_the_sale_is_found_and_the_order_marked_paid(): void
    {
        $user = $this->staff();
        $order = $this->hamperOrder();
        $pin = $this->till()->push($order, $user);

        // Still pinned: nothing to look for.
        $this->assertSame(0, $this->till()->sync());

        $this->openAtTill($pin);
        $this->assertSame(0, $this->till()->sync());
        $this->assertFalse($order->refresh()->isPaid());

        // A refund of some other pinned sale carries the same lines; it is not a sale.
        $this->sellAtTill($pin, ['cashrefund' => -29.76], type: 1, receipt: 'r-refund', number: 9);
        $this->assertSame(0, $this->till()->sync());

        $this->sellAtTill($pin);
        $this->artisan('till:sync-pins')->expectsOutput('1 pinned ticket found sold.')->assertSuccessful();

        $pin->refresh();
        $this->assertNotNull($pin->sold_at);
        $this->assertSame('r-1', $pin->receipt_id);
        $this->assertSame(4711, $pin->ticket_number);
        $this->assertSame('magcard', $pin->payment);
        $this->assertSame('29.76', $pin->sold_total);
        $this->assertSame(CustomerRequest::PAYMENT_CARD, $order->refresh()->payment_status);
        $this->assertSame([$pin->id => TillPin::STATE_SOLD], $this->till()->states([$pin]));

        // Sold is handed over: the order is collected and closed without anyone pressing it.
        $this->assertSame('collected', $order->load('items')->packingState());
        $this->assertFalse($order->isOpen());

        // Found once only.
        $this->assertSame(0, $this->till()->sync());

        $this->actingAs($user)
            ->get(route('customer-requests.christmas.show', $order))
            ->assertOk()
            ->assertSee('Paid card')
            ->assertSee('receipt 4711')
            ->assertSee('Send to till');   // and it can be sent again
    }

    public function test_a_ticket_that_left_the_list_long_ago_is_no_longer_looked_for(): void
    {
        $user = $this->staff();
        $pin = $this->till()->push($this->hamperOrder(), $user);
        $this->openAtTill($pin);
        $this->sellAtTill($pin);

        $pin->update(['pushed_at' => now()->subDays(TillPinService::SYNC_DAYS + 1)]);
        $this->assertSame(0, $this->till()->sync());

        $pin->update(['pushed_at' => now()->subDays(TillPinService::SYNC_DAYS - 1)]);
        $this->assertSame(1, $this->till()->sync());
    }

    public function test_opening_the_order_page_finds_the_sale_and_split_payments_are_left_to_staff(): void
    {
        $user = $this->staff();
        $order = $this->hamperOrder();
        $pin = $this->till()->push($order, $user);

        $this->openAtTill($pin);
        $this->sellAtTill($pin, ['cash' => 10, 'paperin' => 19.76]);

        $this->actingAs($user)
            ->get(route('customer-requests.christmas.show', $order))
            ->assertOk()
            ->assertSee('Sold')
            ->assertSee('cash + paperin');

        $this->assertSame('cash,paperin', $pin->refresh()->payment);
        $this->assertFalse($order->refresh()->isPaid());
        // Collected all the same; only the payment is left for staff.
        $this->assertFalse($order->isOpen());
    }

    public function test_a_cash_sale_marks_the_order_paid_cash_and_never_changes_one_already_paid(): void
    {
        $user = $this->staff();

        $cash = $this->hamperOrder();
        $first = $this->till()->push($cash, $user);
        $this->openAtTill($first);
        $this->sellAtTill($first, ['cash' => 29.76]);

        $prepaid = $this->hamperOrder(null, ['payment_status' => CustomerRequest::PAYMENT_CARD]);
        $second = $this->till()->push($prepaid, $user);
        $this->openAtTill($second);
        $this->sellAtTill($second, ['cash' => 29.76], receipt: 'r-2', number: 4712);

        $this->assertSame(2, $this->till()->sync());
        $this->assertSame(CustomerRequest::PAYMENT_CASH, $cash->refresh()->payment_status);
        $this->assertSame(CustomerRequest::PAYMENT_CARD, $prepaid->refresh()->payment_status);
    }

    public function test_a_sample_hamper_is_made_and_sent_each_time_one_sells(): void
    {
        $user = $this->staff();

        $this->actingAs($user)->get(route('customer-requests.christmas.samples.create'))
            ->assertOk()
            ->assertSee('Sample hamper')
            ->assertDontSee('Collection day');

        // No customer, no collection day, no count.
        $this->actingAs($user)
            ->post(route('customer-requests.christmas.samples.store'), [
                'customer_name' => 'Cheese lover',
                'hamper_budget' => '30',
                'notes' => 'Red ribbon',
                'hamper_count' => '9',
                'items' => [['quantity' => '0,5'] + self::cheese(), self::drink()],
            ])
            ->assertSessionHasNoErrors();

        $sample = CustomerRequest::hamperSamples()->with('items')->sole();
        $this->assertTrue($sample->isHamperSample());
        $this->assertTrue($sample->isHamper());
        $this->assertFalse($sample->isHamperOrder());
        $this->assertSame(1, $sample->hamper_count);
        $this->assertNull($sample->wanted_on);
        $this->assertSame(14.92, $sample->hamperContentsValue());   // 0.5 kg × €20 + 2 × €2.46

        $this->actingAs($user)->get(route('customer-requests.christmas.samples.index'))
            ->assertOk()->assertSee('Cheese lover')->assertSee('€14.92');

        $this->actingAs($user)->get(route('customer-requests.christmas.samples.show', $sample))
            ->assertOk()->assertSee('Send one to the till')->assertSee('Red ribbon');

        // One sells, then another: each is its own ticket.
        $this->actingAs($user)->post(route('customer-requests.christmas.till.push', $sample))->assertSessionHas('success');
        $this->actingAs($user)->post(route('customer-requests.christmas.till.push', $sample))->assertSessionHas('success');

        $this->assertSame(2, TillPin::count());
        $this->assertSame(2, DB::connection('pos')->table('SHAREDTICKETS')->where('NAME', 'Sample: Cheese lover')->count());

        $pin = TillPin::orderBy('id')->first();
        $this->assertSame('14.92', $pin->total);
        $this->openAtTill($pin);
        $this->sellAtTill($pin, ['cash' => 14.92]);
        $this->assertSame(1, $this->till()->sync());
        $this->assertSame(CustomerRequest::PAYMENT_UNPAID, $sample->refresh()->payment_status ?? CustomerRequest::PAYMENT_UNPAID);

        $this->actingAs($user)->get(route('customer-requests.christmas.samples.index'))
            ->assertSee('1 sold')->assertSee('On the till');

        // It cannot be retired with a ticket still out.
        $this->actingAs($user)->post(route('customer-requests.christmas.samples.retire', $sample))->assertSessionHas('error');
        $this->till()->remove(TillPin::orderByDesc('id')->first(), $user);
        $this->actingAs($user)->post(route('customer-requests.christmas.samples.retire', $sample))
            ->assertRedirect(route('customer-requests.christmas.samples.index'));

        $this->assertFalse($sample->refresh()->isOpen());
        $this->assertTrue(app(ChristmasOrderService::class)->sampleHampers()->isEmpty());
        $this->actingAs($user)->get(route('customer-requests.christmas.samples.index'))->assertSee('No sample hampers yet');
    }

    public function test_a_sample_hamper_is_edited_on_its_own_screens(): void
    {
        $user = $this->staff();
        $sample = $this->sample();

        $this->actingAs($user)->get(route('customer-requests.christmas.samples.edit', $sample))
            ->assertOk()->assertSee('Save sample');

        $this->actingAs($user)
            ->put(route('customer-requests.christmas.samples.update', $sample), [
                'customer_name' => 'Cheese and oats',
                'items' => [self::drink(4)],
            ])
            ->assertRedirect(route('customer-requests.christmas.samples.show', $sample));

        $sample->refresh()->load('items');
        $this->assertSame('Cheese and oats', $sample->customer_name);
        $this->assertSame(1, $sample->hamper_count);
        $this->assertSame(9.84, $sample->hamperContentsValue());

        // The Christmas order and everyday request screens are not for samples.
        $this->actingAs($user)->get(route('customer-requests.christmas.show', $sample))->assertNotFound();
        $this->actingAs($user)->get(route('customer-requests.christmas.edit', $sample))->assertNotFound();
        $this->actingAs($user)->get(route('customer-requests.show', $sample))
            ->assertRedirect(route('customer-requests.christmas.samples.show', $sample));

        // And an order is not a sample.
        $order = $this->hamperOrder();
        $this->actingAs($user)->get(route('customer-requests.christmas.samples.show', $order))->assertNotFound();
    }

    public function test_sample_hampers_stay_out_of_orders_totals_the_board_and_receiving(): void
    {
        $user = $this->staff();
        $this->sample();

        $christmas = app(ChristmasOrderService::class);
        $this->assertSame(0, $christmas->openCount());
        $this->assertTrue($christmas->ordersByDay()->isEmpty());
        $this->assertSame([], $christmas->collectionDays());
        $this->assertTrue($christmas->hamperGallery()->isEmpty());
        $this->assertStringNotContainsString('Mossfield Farmhouse', json_encode($christmas->totals()));

        $requests = app(CustomerRequestService::class);
        $board = $requests->board(true);
        $this->assertTrue($board['due']->isEmpty() && $board['open']->isEmpty() && $board['closed']->isEmpty());
        $this->assertSame(0, CustomerRequestItem::query()->awaitingArrival()->count());
        $this->assertSame(0, CustomerRequest::general()->count());
        $this->assertSame(0, CustomerRequest::christmas()->count());

        $this->actingAs($user)->get(route('customer-requests.christmas.index'))
            ->assertOk()
            ->assertDontSee('Cheese lover')
            ->assertSee('Sample hampers');
    }

    public function test_the_till_screens_need_the_requests_permission(): void
    {
        $order = $this->hamperOrder();
        $outsider = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'viewer'], ['display_name' => 'Viewer'])->id]);

        $this->actingAs($outsider)->post(route('customer-requests.christmas.till.push', $order))->assertForbidden();
        $this->actingAs($outsider)->get(route('customer-requests.christmas.samples.index'))->assertForbidden();
        $this->assertSame(0, TillPin::count());
    }
}
