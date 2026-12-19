<?php

namespace Tests\Feature\Shop;

use App\Models\Permission;
use App\Models\Role;
use App\Models\TillPin;
use App\Models\TillStoredTicket;
use App\Models\User;
use App\Services\Till\PinnedTicketList;
use App\Services\Till\SharedTicketDecoder;
use App\Services\Till\TillBasketService;
use App\Services\Till\TillCatalogue;
use App\Services\Till\TillPinService;
use App\Support\PosProductAttributes;
use DomainException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Till section behind its screens: building a basket, what a scanned
 * barcode is, sending the basket to the till's pinned list and following it,
 * reading everything on that list (ours and the till's own), and the button
 * screen by the till's rules. Hamper tickets are TillPinTest's.
 */
class TillBasketTest extends TestCase
{
    use RefreshDatabase;

    private const CHEESE = '5000000000048';

    private const DRINK = '5000000000055';

    private const BEER = '5000000000062';

    private const APPLES = '000000000102';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-17 10:42:00');

        Config::set('till.pins_enabled', true);
        Config::set('till.weighed_categories', ['032']);
        Config::set('database.connections.pos', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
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
        $pos->create('CATEGORIES', function (Blueprint $table) {
            $table->string('ID')->primary();
            $table->string('NAME');
            $table->string('PARENTID')->nullable();
            $table->binary('IMAGE')->nullable();
            $table->integer('CATSHOWNAME')->default(1);
        });
        $pos->create('PRODUCTS_CAT', function (Blueprint $table) {
            $table->string('PRODUCT')->primary();
            $table->integer('CATORDER')->nullable();
        });
        $pos->create('supplier_link', function (Blueprint $table) {
            $table->increments('ID');
            $table->string('Barcode');
            $table->string('OuterCode')->nullable();
            $table->integer('CaseUnits')->nullable();
        });
        $pos->create('vegDetails', function (Blueprint $table) {
            $table->string('ID')->nullable();
            $table->string('product')->primary();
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

        $db = DB::connection('pos');
        $db->table('TAXCATEGORIES')->insert([['ID' => '000', 'NAME' => 'Zero'], ['ID' => '002', 'NAME' => 'Standard']]);
        $db->table('TAXES')->insert([
            ['ID' => '000', 'NAME' => 'Tax Zero', 'CATEGORY' => '000', 'RATE' => 0],
            ['ID' => '002', 'NAME' => 'Tax Standard', 'CATEGORY' => '002', 'RATE' => 0.23],
        ]);
        $db->table('units')->insert([['ID' => 1, 'units' => 'kg'], ['ID' => 2, 'units' => 'each']]);

        // Cheese at €20 a kg (weighed by its category); apples at €3 a kg and
        // lemons each (by vegDetails); an oat drink at €2.46; a stout at €3.00
        // with a 15c deposit, which has no button on the till.
        $db->table('PRODUCTS')->insert([
            ['ID' => 'p-farm', 'NAME' => 'Mossfield Farmhouse', 'CODE' => self::CHEESE, 'CATEGORY' => '032', 'TAXCAT' => '000', 'PRICESELL' => 20, 'ATTRIBUTES' => null],
            ['ID' => 'p-apple', 'NAME' => 'Apples', 'CODE' => self::APPLES, 'CATEGORY' => 'SUB1', 'TAXCAT' => '000', 'PRICESELL' => 3, 'ATTRIBUTES' => null],
            ['ID' => 'p-lemon', 'NAME' => 'Lemons', 'CODE' => '000000000109', 'CATEGORY' => 'SUB1', 'TAXCAT' => '000', 'PRICESELL' => 0.5, 'ATTRIBUTES' => null],
            ['ID' => 'p-oats', 'NAME' => 'Oat drink', 'CODE' => self::DRINK, 'CATEGORY' => 'REFILL', 'TAXCAT' => '002', 'PRICESELL' => 2, 'ATTRIBUTES' => null],
            ['ID' => 'p-beer', 'NAME' => 'Stout', 'CODE' => self::BEER, 'CATEGORY' => '010', 'TAXCAT' => '002', 'PRICESELL' => 3 / 1.23,
                'ATTRIBUTES' => PosProductAttributes::withDeposit(null, 'dep-15', 'Bottle deposit', '0.15')],
            ['ID' => 'p-old', 'NAME' => 'Old line', 'CODE' => '5000000000079', 'CATEGORY' => '020', 'TAXCAT' => '002', 'PRICESELL' => 1, 'ATTRIBUTES' => null],
        ]);
        $db->table('vegDetails')->insert([
            ['product' => self::APPLES, 'unitId' => 1],
            ['product' => '000000000109', 'unitId' => 2],
        ]);
        $db->table('supplier_link')->insert(['Barcode' => self::DRINK, 'OuterCode' => '15000000000052', 'CaseUnits' => 6]);

        // The till's buttons: Cheese and Fruit are root buttons; Household is
        // a root whose child Refills holds the drink; Not Stocked is switched
        // off although one of its products has a button row; Drinks has no
        // button product at all.
        $db->table('CATEGORIES')->insert([
            ['ID' => '032', 'NAME' => 'Cheese', 'PARENTID' => null, 'CATSHOWNAME' => 1],
            ['ID' => 'SUB1', 'NAME' => 'Fruit', 'PARENTID' => null, 'CATSHOWNAME' => 1],
            ['ID' => '024', 'NAME' => 'Household', 'PARENTID' => null, 'CATSHOWNAME' => 1],
            ['ID' => 'REFILL', 'NAME' => 'Refills', 'PARENTID' => '024', 'CATSHOWNAME' => 0],
            ['ID' => '020', 'NAME' => 'Not Stocked', 'PARENTID' => null, 'CATSHOWNAME' => 0],
            ['ID' => '010', 'NAME' => 'Drinks', 'PARENTID' => null, 'CATSHOWNAME' => 1],
        ]);
        $db->table('PRODUCTS_CAT')->insert([
            ['PRODUCT' => 'p-farm', 'CATORDER' => null],
            ['PRODUCT' => 'p-lemon', 'CATORDER' => 1],
            ['PRODUCT' => 'p-apple', 'CATORDER' => 2],
            ['PRODUCT' => 'p-oats', 'CATORDER' => null],
            ['PRODUCT' => 'p-old', 'CATORDER' => null],
        ]);
    }

    private function staff(string $name = 'Katelyn Byrne'): User
    {
        $role = Role::firstOrCreate(['name' => 'employee'], ['display_name' => 'Employee']);

        return User::factory()->create(['role_id' => $role->id, 'name' => $name]);
    }

    private function baskets(): TillBasketService
    {
        return app(TillBasketService::class);
    }

    private function till(): TillPinService
    {
        return app(TillPinService::class);
    }

    private function pinned(string $uuid): ?object
    {
        return DB::connection('pos')->table('SHAREDTICKETS')->where('ID', $uuid)->first();
    }

    /** A paid ticket on the till whose lines carry the pin's reference, as uniCenta saves them. */
    private function sellAtTill(TillPin $pin, string $tender = 'magcard', float $total = 8.46): void
    {
        $pos = DB::connection('pos');
        $pos->table('SHAREDTICKETS')->where('ID', $pin->uuid)->delete();
        $pos->table('RECEIPTS')->insert(['ID' => 'r-1', 'DATENEW' => now()->addMinutes(4)->toDateTimeString()]);
        $pos->table('TICKETS')->insert(['ID' => 'r-1', 'TICKETTYPE' => 0, 'TICKETID' => 4711]);
        $pos->table('TICKETLINES')->insert(['TICKET' => 'r-1', 'LINE' => 0, 'PRODUCT' => 'p-oats', 'ATTRIBUTES' => PosProductAttributes::serialize([
            'product.name' => 'Oat drink',
            TillPinService::PROP_PIN => $pin->uuid,
            TillPinService::PROP_BASKET => (string) $pin->till_basket_id,
        ], 'uniCenta oPOS')]);
        $pos->table('PAYMENTS')->insert(['ID' => 'pay-1', 'RECEIPT' => 'r-1', 'PAYMENT' => $tender, 'TOTAL' => $total]);
    }

    public function test_baskets_are_numbered_through_the_day(): void
    {
        $user = $this->staff();

        $first = $this->baskets()->open($user);
        $second = $this->baskets()->open($user, '  Mary   Murphy ');

        $this->assertSame('Scan 1', $first->number());
        $this->assertNull($first->label);
        $this->assertSame('Scan 2', $second->number());
        $this->assertSame('Mary Murphy', $second->label);

        $this->travelTo('2026-12-18 09:00:00');

        $this->assertSame('Scan 1', $this->baskets()->open($user)->number());
    }

    public function test_a_barcode_is_a_product_a_case_or_unknown(): void
    {
        $drink = $this->baskets()->lookup(' '.self::DRINK.' ');
        $this->assertSame(TillBasketService::FOUND, $drink['status']);
        $this->assertSame('Oat drink', $drink['product']->NAME);
        $this->assertFalse($drink['by_weight']);

        // No button on the till, but the till finds it by its barcode, so we do.
        $this->assertSame(TillBasketService::FOUND, $this->baskets()->lookup(self::BEER)['status']);

        // Weighed: by its category, and by the fruit and veg unit.
        $this->assertTrue($this->baskets()->lookup(self::CHEESE)['by_weight']);
        $this->assertTrue($this->baskets()->lookup(self::APPLES)['by_weight']);
        $this->assertFalse($this->baskets()->lookup('000000000109')['by_weight']);

        $case = $this->baskets()->lookup('15000000000052');
        $this->assertSame(TillBasketService::OUTER, $case['status']);
        $this->assertSame('Oat drink', $case['product']->NAME);
        $this->assertSame(6, $case['case_units']);

        $unknown = $this->baskets()->lookup('4000000000001');
        $this->assertSame(TillBasketService::UNKNOWN, $unknown['status']);
        $this->assertNull($unknown['product']);
        $this->assertSame(TillBasketService::UNKNOWN, $this->baskets()->lookup('')['status']);
    }

    public function test_counted_products_add_up_and_each_weighing_is_its_own_line(): void
    {
        $user = $this->staff();
        $basket = $this->baskets()->open($user);

        $this->baskets()->add($basket, self::DRINK, 1, $user);
        $drink = $this->baskets()->add($basket, self::DRINK, 2, $user);
        $this->baskets()->add($basket, self::CHEESE, 0.25, $user);
        $wedge = $this->baskets()->add($basket, self::CHEESE, 0.4, $user);

        $this->assertSame(
            [['Oat drink', 3.0, false], ['Mossfield Farmhouse', 0.25, true], ['Mossfield Farmhouse', 0.4, true]],
            $basket->lines()->get()->map(fn ($line) => [$line->name, $line->quantity, $line->by_weight])->all()
        );

        $this->baskets()->setQuantity($drink, 1);
        $this->assertNull($this->baskets()->setQuantity($wedge, 0));
        $this->assertSame([1.0, 0.25], $basket->lines()->pluck('quantity')->map(fn ($q) => (float) $q)->all());

        // A barcode in the quantity field, or nonsense, is never a quantity.
        foreach ([5000000000055, -1, 0, NAN] as $bad) {
            try {
                $this->baskets()->add($basket, self::DRINK, $bad, $user);
                $this->fail('Accepted '.$bad);
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(DomainException::class);
        $this->baskets()->add($basket, '4000000000001', 1, $user);
    }

    public function test_a_basket_goes_to_the_pinned_list_as_the_till_would_have_rung_it_up(): void
    {
        $user = $this->staff();
        $basket = $this->baskets()->open($user, 'Mary');
        $this->baskets()->add($basket, self::DRINK, 2, $user);
        $this->baskets()->add($basket, self::CHEESE, 0.25, $user);
        $this->baskets()->add($basket, self::BEER, 2, $user);
        $this->baskets()->addUnknown($basket, '4000000000001', $user);
        $this->baskets()->addUnknown($basket, '4000000000001', $user);    // scanned twice: one line

        $preview = $this->till()->previewBasket($basket->fresh());

        $this->assertSame([], $preview['skipped']);
        $this->assertSame(16.22, $preview['total']);     // 4.92 + 5.00 + 6.00 + 0.30 + 0

        $pin = $this->till()->pushBasket($basket, $user);

        $this->assertSame($basket->id, $pin->till_basket_id);
        $this->assertNull($pin->customer_request_id);
        $this->assertSame('Scan 1 - Mary (Katelyn 10:42)', $pin->name);
        $this->assertSame('16.22', $pin->total);

        $row = $this->pinned($pin->uuid);
        $this->assertSame('Scan 1 - Mary (Katelyn 10:42)', $row->NAME);

        // Read back the way the till will read it.
        $ticket = app(SharedTicketDecoder::class)->decode($row->CONTENT);

        $this->assertSame($pin->uuid, $ticket->id);
        $this->assertSame(
            [['Oat drink', 'p-oats', 2.0], ['Mossfield Farmhouse', 'p-farm', 0.25], ['Stout', 'p-beer', 2.0], ['Bottle deposit', 'dep-15', 2.0], ['NOT FOUND 4000000000001', null, 1.0]],
            array_map(fn ($line) => [$line->name, $line->productId, $line->multiply], $ticket->lines)
        );
        $this->assertSame(16.22, $ticket->total());
        $this->assertSame(0.0, $ticket->lines[4]->price);
        $this->assertSame('true', $ticket->lines[4]->properties['product.service']);   // no stock movement for it

        foreach ($ticket->lines as $line) {
            $this->assertSame($pin->uuid, $line->properties[TillPinService::PROP_PIN]);
            $this->assertSame((string) $basket->id, $line->properties[TillPinService::PROP_BASKET]);
            $this->assertArrayNotHasKey(TillPinService::PROP_ORDER, $line->properties);
        }

        // One ticket on the till per basket.
        try {
            $this->till()->pushBasket($basket, $user);
            $this->fail('Sent twice');
        } catch (DomainException $e) {
            $this->assertStringContainsString('already on the till', $e->getMessage());
        }

        $this->assertSame(1, DB::connection('pos')->table('SHAREDTICKETS')->count());
    }

    public function test_a_basket_on_the_till_can_be_updated_and_taken_back(): void
    {
        $user = $this->staff();
        $basket = $this->baskets()->open($user);
        $this->baskets()->add($basket, self::DRINK, 1, $user);

        $pin = $this->till()->pushBasket($basket, $user);
        $this->assertFalse($this->till()->isStale($pin, $this->till()->previewBasket($basket->fresh())));

        $this->travel(3)->minutes();
        $this->baskets()->add($basket, self::DRINK, 1, $user);
        $this->assertTrue($this->till()->isStale($pin, $this->till()->previewBasket($basket->fresh())));

        $this->assertTrue($this->till()->refresh($pin, $user));

        $pin->refresh();
        $this->assertSame('4.92', $pin->total);
        $this->assertSame('Scan 1 (Katelyn 10:42)', $pin->name);     // the name it was sent under
        $this->assertSame(2.0, app(SharedTicketDecoder::class)->decode($this->pinned($pin->uuid)->CONTENT)->lines[0]->multiply);

        // Not given up while its ticket is on the till.
        try {
            $this->baskets()->abandon($basket);
            $this->fail('Abandoned while pinned');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $this->assertTrue($this->till()->remove($pin, $user));
        $this->assertNull($this->pinned($pin->uuid));

        // Taken back, it can be changed and sent again, or given up.
        $again = $this->till()->pushBasket($basket, $user);
        $this->assertNotSame($pin->uuid, $again->uuid);
        $this->till()->remove($again, $user);
        $this->baskets()->abandon($basket);

        $this->expectException(DomainException::class);
        $this->till()->pushBasket($basket->fresh(), $user);
    }

    public function test_the_sale_is_found_and_the_basket_is_closed(): void
    {
        $user = $this->staff();
        $basket = $this->baskets()->open($user);
        $this->baskets()->add($basket, self::DRINK, 2, $user);
        $pin = $this->till()->pushBasket($basket, $user);

        $this->sellAtTill($pin, 'cash', 4.92);

        $this->assertSame(1, $this->till()->sync());

        $pin->refresh();
        $this->assertSame(TillPin::STATE_SOLD, $this->till()->states([$pin])[$pin->id]);
        $this->assertSame('cash', $pin->payment);
        $this->assertSame(4711, $pin->ticket_number);
        $this->assertSame('4.92', $pin->sold_total);

        // Paid for, it leaves today's list on the Till screen.
        $this->assertSame([], app(\App\Services\Till\TillScreen::class)->today($user));

        // Sold: nothing more goes into it and it is not sent again.
        foreach ([
            fn () => $this->baskets()->add($basket, self::DRINK, 1, $user),
            fn () => $this->till()->pushBasket($basket, $user),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A sold basket was changed');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_nothing_is_sent_while_sending_is_switched_off_or_the_basket_is_empty(): void
    {
        $user = $this->staff();
        $empty = $this->baskets()->open($user);

        try {
            $this->till()->pushBasket($empty, $user);
            $this->fail('Sent an empty basket');
        } catch (DomainException $e) {
            $this->assertStringContainsString('nothing in this basket', $e->getMessage());
        }

        Config::set('till.pins_enabled', false);
        $this->baskets()->add($empty, self::DRINK, 1, $user);

        try {
            $this->till()->pushBasket($empty, $user);
            $this->fail('Sent while switched off');
        } catch (DomainException $e) {
            $this->assertStringContainsString('switched off', $e->getMessage());
        }

        $this->assertSame(0, TillPin::count());
        $this->assertSame(0, DB::connection('pos')->table('SHAREDTICKETS')->count());
    }

    public function test_the_pinned_list_shows_our_tickets_and_the_tills_own(): void
    {
        $user = $this->staff();
        $basket = $this->baskets()->open($user);
        $this->baskets()->add($basket, self::DRINK, 2, $user);
        $pin = $this->till()->pushBasket($basket, $user);

        $fixtures = dirname(__DIR__, 2).'/Fixtures/till-pins/';
        DB::connection('pos')->table('SHAREDTICKETS')->insert([
            ['ID' => 't-1', 'NAME' => 'Jessika - (07:53 120)', 'CONTENT' => file_get_contents($fixtures.'till-made-plain.bin'), 'PICKUPID' => 0],
            ['ID' => 't-2', 'NAME' => 'Jon - (09:17 911) - Orders', 'CONTENT' => file_get_contents($fixtures.'till-made-customer.bin'), 'PICKUPID' => 3],
            ['ID' => 't-3', 'NAME' => 'Unreadable', 'CONTENT' => 'not a ticket', 'PICKUPID' => 0],
        ]);

        // The list reads the till whether or not sending is switched on.
        Config::set('till.pins_enabled', false);

        $list = app(PinnedTicketList::class)->all();

        // Newest first, the unreadable one last.
        $this->assertSame([$pin->uuid, 't-2', 't-1', 't-3'], array_column($list, 'id'));

        [$ours, $account, $plain, $broken] = $list;

        $this->assertTrue($ours['pin']->is($pin));
        $this->assertTrue($ours['pin']->basket->is($basket));
        $this->assertSame(4.92, $ours['total']);
        $this->assertSame('2026-12-17 10:42', $ours['pinned_at']->format('Y-m-d H:i'));
        $this->assertSame([['name' => 'Oat drink', 'quantity' => 2.0, 'price' => 2.46, 'value' => 4.92, 'has_product' => true]], $ours['lines']);

        $this->assertNull($account['pin']);
        $this->assertSame('Orders', $account['customer']);
        $this->assertSame(3, $account['pickup']);
        $this->assertCount(14, $account['lines']);
        $this->assertSame(76.12, $account['total']);

        $this->assertNull($plain['pin']);
        $this->assertNull($plain['customer']);
        $this->assertSame(2022, $plain['pinned_at']->year);
        $this->assertSame(30.38, $plain['total']);

        $this->assertFalse($broken['readable']);
        $this->assertSame('Unreadable', $broken['name']);
        $this->assertNull($broken['pinned_at']);
        $this->assertNull($broken['total']);
        $this->assertSame([], $broken['lines']);

        // Reading changed nothing on the till.
        $this->assertSame(4, DB::connection('pos')->table('SHAREDTICKETS')->count());
    }

    public function test_the_buttons_follow_the_tills_own_rules(): void
    {
        $tree = app(TillCatalogue::class)->categories();

        // Roots that are switched on and lead to a button product, by name.
        // Not Stocked is off; Drinks has nothing with a button.
        $this->assertSame(['Cheese', 'Fruit', 'Household'], array_column($tree, 'name'));
        $this->assertSame(1, $tree[0]['products']);
        $this->assertSame([], $tree[0]['children']);

        // A child shows under its parent whatever its own switch says.
        $this->assertSame(0, $tree[2]['products']);
        $this->assertSame(['Refills'], array_column($tree[2]['children'], 'name'));
        $this->assertSame(1, $tree[2]['children'][0]['products']);

        // Products in the till's order (CATORDER, then name), with the price
        // the customer pays and whether a weight is asked for.
        $this->assertSame([
            ['code' => '000000000109', 'name' => 'Lemons', 'price' => 0.5, 'by_weight' => false],
            ['code' => self::APPLES, 'name' => 'Apples', 'price' => 3.0, 'by_weight' => true],
        ], app(TillCatalogue::class)->products('SUB1'));

        $this->assertSame(
            [['code' => self::DRINK, 'name' => 'Oat drink', 'price' => 2.46, 'by_weight' => false]],
            app(TillCatalogue::class)->products('REFILL')
        );

        // No button row, no button.
        $this->assertSame([], app(TillCatalogue::class)->products('010'));
    }

    // --- The screens ------------------------------------------------------

    /** Shop-floor staff as the seeder leaves them: may use the Till and see the pinned list. */
    private function tillStaff(array $permissions = ['till.use', 'till.pins.view']): User
    {
        $user = $this->staff();

        foreach ($permissions as $name) {
            $user->role->givePermissionTo(Permission::firstOrCreate(['name' => $name], ['display_name' => $name, 'module' => 'Till']));
        }

        return $user->fresh();
    }

    public function test_the_till_screens_need_their_permissions(): void
    {
        $this->get(route('shop.till.index'))->assertRedirect(route('login'));

        $this->actingAs($this->tillStaff([]));
        $this->get(route('shop.till.index'))->assertForbidden();
        $this->get(route('shop.till.pinned'))->assertForbidden();
        $this->postJson(route('shop.till.scan'), ['code' => self::DRINK])->assertForbidden();

        $this->actingAs($this->tillStaff());
        $this->get(route('shop.till.index'))->assertOk()->assertSee('Send to till')->assertSee('Everything pinned on the till');
        $this->get(route('shop.till.pinned'))->assertOk()->assertSee('Nothing pinned');
    }

    public function test_scanning_builds_a_basket_and_sends_it(): void
    {
        $this->actingAs($this->tillStaff());

        // The first thing scanned opens the basket, with the name typed for it.
        $added = $this->postJson(route('shop.till.scan'), ['code' => self::DRINK, 'label' => 'Mary'])
            ->assertOk()
            ->assertJsonPath('result', 'added')
            ->assertJsonPath('basket.number', 'Scan 1')
            ->assertJsonPath('basket.label', 'Mary')
            ->assertJsonPath('basket.state', 'building')
            ->assertJsonPath('basket.total', 2.46);
        $id = $added->json('basket.id');

        // A weighed product is a question until a weight comes with it.
        $this->postJson(route('shop.till.scan'), ['basket' => $id, 'code' => self::CHEESE])
            ->assertOk()
            ->assertJsonPath('result', 'weigh')
            ->assertJsonPath('product.name', 'Mossfield Farmhouse')
            ->assertJsonPath('product.price', 20);
        $this->postJson(route('shop.till.scan'), ['basket' => $id, 'code' => self::CHEESE, 'quantity' => 0.25])
            ->assertOk()
            ->assertJsonPath('result', 'added')
            ->assertJsonPath('basket.total', 7.46);

        // A case barcode and an unknown one are questions too; nothing is added.
        $this->postJson(route('shop.till.scan'), ['basket' => $id, 'code' => '15000000000052'])
            ->assertOk()->assertJsonPath('result', 'case')->assertJsonPath('case_units', 6);
        $this->postJson(route('shop.till.scan'), ['basket' => $id, 'code' => '4000000000001'])
            ->assertOk()->assertJsonPath('result', 'unknown')->assertJsonPath('code', '4000000000001');

        $kept = $this->postJson(route('shop.till.unknown'), ['basket' => $id, 'barcode' => '4000000000001'])
            ->assertOk()
            ->assertJsonPath('basket.count', 3)
            ->assertJsonPath('basket.total', 7.46);
        $lines = collect($kept->json('basket.lines'));
        $this->assertTrue($lines->firstWhere('barcode', '4000000000001')['unknown']);

        // Quantities: a stepper sets one, zero takes the line off.
        $drink = $lines->firstWhere('code', self::DRINK)['id'];
        $this->patchJson(route('shop.till.baskets.lines.update', [$id, $drink]), ['quantity' => 3])
            ->assertOk()->assertJsonPath('basket.total', 12.38);
        $this->deleteJson(route('shop.till.baskets.lines.remove', [$id, $lines->firstWhere('unknown', true)['id']]))
            ->assertOk()->assertJsonPath('basket.count', 2);

        $sent = $this->postJson(route('shop.till.baskets.send', $id))
            ->assertOk()
            ->assertJsonPath('basket.state', 'pinned')
            ->assertJsonPath('basket.stale', false)
            ->assertJsonPath('basket.sent.name', 'Scan 1 - Mary (Katelyn 10:42)')
            ->assertJsonPath('today.0.state', 'pinned');
        $this->assertSame(1, DB::connection('pos')->table('SHAREDTICKETS')->count());
        $this->assertEquals(12.38, $sent->json('basket.sent.total'));

        // Changed after sending: the screen says so, and Update rewrites the ticket.
        $this->patchJson(route('shop.till.baskets.lines.update', [$id, $drink]), ['quantity' => 1])
            ->assertOk()->assertJsonPath('basket.stale', true);
        $this->postJson(route('shop.till.baskets.update', $id))
            ->assertOk()->assertJsonPath('basket.stale', false)->assertJsonPath('basket.total', 7.46);

        // The page comes back to the basket from its address, and the pinned list shows it.
        $this->get(route('shop.till.index', ['basket' => $id]))->assertOk()->assertSee('Scan 1 - Mary (Katelyn 10:42)');
        $this->get(route('shop.till.pinned'))->assertOk()->assertSee('Scan 1 - Mary (Katelyn 10:42)')->assertSee('Scanned basket');

        $this->postJson(route('shop.till.baskets.take-back', $id))
            ->assertOk()->assertJsonPath('basket.state', 'building');
        $this->assertSame(0, DB::connection('pos')->table('SHAREDTICKETS')->count());

        $this->postJson(route('shop.till.baskets.abandon', $id))->assertOk()->assertJsonPath('today', []);
    }

    public function test_a_refusal_is_a_sentence_not_an_error_page(): void
    {
        $this->actingAs($user = $this->tillStaff());

        $basket = $this->baskets()->open($user);

        // Nothing on it yet.
        $this->postJson(route('shop.till.baskets.send', $basket))->assertStatus(422)->assertJsonStructure(['message']);
        $this->postJson(route('shop.till.baskets.take-back', $basket))->assertStatus(422)->assertJsonPath('message', 'This basket is not on the till.');

        // A line of another basket is not this basket's to change.
        $other = $this->baskets()->open($user);
        $line = $this->baskets()->add($other, self::DRINK, 1, $user);
        $this->patchJson(route('shop.till.baskets.lines.update', [$basket, $line]), ['quantity' => 2])->assertNotFound();
    }

    public function test_the_button_products_come_with_prices(): void
    {
        $this->actingAs($this->tillStaff());

        $this->getJson(route('shop.till.products', ['category' => 'SUB1']))
            ->assertOk()
            ->assertJsonPath('products.0.name', 'Lemons')
            ->assertJsonPath('products.0.price', 0.5)
            ->assertJsonPath('products.1.by_weight', true)
            ->assertJsonPath('products.1.image_url', null);
    }

    public function test_the_pinned_page_lists_till_made_tickets_and_filters_them(): void
    {
        $this->actingAs($this->tillStaff(['till.pins.view']));

        $fixtures = dirname(__DIR__, 2).'/Fixtures/till-pins/';
        DB::connection('pos')->table('SHAREDTICKETS')->insert([
            ['ID' => 't-1', 'NAME' => 'Jessika - (07:53 120)', 'CONTENT' => file_get_contents($fixtures.'till-made-plain.bin'), 'PICKUPID' => 0],
            ['ID' => 't-3', 'NAME' => 'Unreadable', 'CONTENT' => 'not a ticket', 'PICKUPID' => 0],
        ]);

        $this->get(route('shop.till.pinned'))
            ->assertOk()
            ->assertSee('Jessika - (07:53 120)')
            ->assertSee('30.38')
            ->assertSee('Pinned at a till')
            ->assertSee('could not be read')
            // Without till.pins.store nothing can be moved.
            ->assertDontSee('Take off the till');

        $this->get(route('shop.till.pinned', ['from' => 'osm']))->assertOk()->assertDontSee('Jessika')->assertSee('No tickets of this kind');

        // Without till.use the back button goes Home, not to the Till screen.
        $this->get(route('shop.till.pinned'))->assertSee(route('shop.home'));
    }

    public function test_a_till_made_ticket_is_kept_here_and_put_back_as_it_was(): void
    {
        $this->actingAs($user = $this->tillStaff(['till.pins.view', 'till.pins.store']));

        $bytes = file_get_contents(dirname(__DIR__, 2).'/Fixtures/till-pins/till-made-customer.bin');
        $row = ['ID' => 't-2', 'NAME' => 'Jon - (09:17 911) - Orders', 'CONTENT' => $bytes, 'APPUSER' => 'u-7', 'PICKUPID' => 3];
        DB::connection('pos')->table('SHAREDTICKETS')->insert($row);

        $hash = TillPinService::contentHash($bytes);
        $this->get(route('shop.till.pinned'))->assertOk()->assertSee('Take off the till and keep here')->assertSee($hash);

        $this->post(route('shop.till.pinned.keep', 't-2'), ['hash' => $hash])
            ->assertRedirect(route('shop.till.pinned', ['from' => 'kept']))
            ->assertSessionHas('success');

        $this->assertNull($this->pinned('t-2'));
        $stored = TillStoredTicket::sole();
        $this->assertSame($bytes, $stored->bytes());
        $this->assertSame($hash, $stored->content_hash);
        $this->assertSame(['t-2', 'Jon - (09:17 911) - Orders', 'u-7', 3], [$stored->ticket_id, $stored->name, $stored->app_user, $stored->pickup_id]);
        $this->assertSame(['76.12', 14, $user->id], [$stored->total, $stored->line_count, $stored->stored_by]);
        $this->assertSame('2026-12-17 10:42', $stored->stored_at->format('Y-m-d H:i'));

        // Listed under Kept here with its contents, read from the kept bytes.
        $this->get(route('shop.till.pinned', ['from' => 'kept']))
            ->assertOk()
            ->assertSee('Jon - (09:17 911) - Orders')
            ->assertSee('76.12')
            ->assertSee('Taken off the till Thu 17 Dec, 10:42 by Katelyn Byrne')
            ->assertSee('Put back on the till');
        $this->get(route('shop.till.pinned'))->assertDontSee('Jon - (09:17 911) - Orders');

        $this->travel(2)->hours();
        $this->post(route('shop.till.kept.put-back', $stored))
            ->assertRedirect(route('shop.till.pinned', ['from' => 'till']))
            ->assertSessionHas('success');

        // The till's row is back exactly as it was.
        $this->assertEquals($row, (array) $this->pinned('t-2'));
        $stored->refresh();
        $this->assertSame([$user->id, '12:42'], [$stored->restored_by, $stored->restored_at->format('H:i')]);
        $this->assertSame(0, TillStoredTicket::kept()->count());

        // Once only.
        $this->post(route('shop.till.kept.put-back', $stored))->assertSessionHas('error');
        $this->assertSame(1, DB::connection('pos')->table('SHAREDTICKETS')->count());
    }

    public function test_a_ticket_is_left_alone_when_it_is_not_the_one_that_was_looked_at(): void
    {
        $this->actingAs($user = $this->tillStaff(['till.use', 'till.pins.view', 'till.pins.store']));

        $fixtures = dirname(__DIR__, 2).'/Fixtures/till-pins/';
        $seen = file_get_contents($fixtures.'till-made-plain.bin');
        DB::connection('pos')->table('SHAREDTICKETS')->insert(['ID' => 't-1', 'NAME' => 'Jessika - (07:53 120)', 'CONTENT' => $seen, 'PICKUPID' => 0]);

        // A till opened it and pinned it again with something added.
        DB::connection('pos')->table('SHAREDTICKETS')->where('ID', 't-1')->update(['CONTENT' => file_get_contents($fixtures.'till-made-customer.bin')]);
        $this->post(route('shop.till.pinned.keep', 't-1'), ['hash' => TillPinService::contentHash($seen)])->assertSessionHas('error');

        // Gone from the till altogether.
        $this->post(route('shop.till.pinned.keep', 't-9'), ['hash' => TillPinService::contentHash($seen)])->assertSessionHas('error');

        // One of ours: it has its own Remove.
        $basket = $this->baskets()->open($user);
        $this->baskets()->add($basket, self::DRINK, 1, $user);
        $pin = $this->till()->pushBasket($basket, $user);
        $this->post(route('shop.till.pinned.keep', $pin->uuid), ['hash' => TillPinService::contentHash($this->pinned($pin->uuid)->CONTENT)])
            ->assertSessionHas('error');

        $this->assertSame(0, TillStoredTicket::count());
        $this->assertSame(2, DB::connection('pos')->table('SHAREDTICKETS')->count());

        // A ticket that cannot be read is still kept and put back byte for byte.
        DB::connection('pos')->table('SHAREDTICKETS')->insert(['ID' => 't-3', 'NAME' => 'Unreadable', 'CONTENT' => 'not a ticket', 'PICKUPID' => 0]);
        $this->post(route('shop.till.pinned.keep', 't-3'), ['hash' => TillPinService::contentHash('not a ticket')])->assertSessionHas('success');
        $stored = TillStoredTicket::sole();
        $this->assertNull($stored->total);

        // While something with its id is on the till it is not put back over it.
        DB::connection('pos')->table('SHAREDTICKETS')->insert(['ID' => 't-3', 'NAME' => 'Another', 'CONTENT' => 'x', 'PICKUPID' => 0]);
        $this->post(route('shop.till.kept.put-back', $stored))->assertSessionHas('error');
        $this->assertSame('Another', $this->pinned('t-3')->NAME);
        $this->assertNull($stored->fresh()->restored_at);
    }

    public function test_keeping_and_putting_back_need_the_permission_and_the_switch(): void
    {
        $this->actingAs($this->tillStaff(['till.pins.view']));

        DB::connection('pos')->table('SHAREDTICKETS')->insert(['ID' => 't-3', 'NAME' => 'Unreadable', 'CONTENT' => 'not a ticket', 'PICKUPID' => 0]);
        $hash = TillPinService::contentHash('not a ticket');

        $this->post(route('shop.till.pinned.keep', 't-3'), ['hash' => $hash])->assertForbidden();

        $this->actingAs($this->tillStaff(['till.pins.view', 'till.pins.store']));
        Config::set('till.pins_enabled', false);

        $this->get(route('shop.till.pinned'))->assertOk()->assertDontSee('Take off the till');
        $this->post(route('shop.till.pinned.keep', 't-3'), ['hash' => $hash])->assertSessionHas('error');
        $this->assertNotNull($this->pinned('t-3'));
        $this->assertSame(0, TillStoredTicket::count());
    }
}
