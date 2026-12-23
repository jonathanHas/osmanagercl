<?php

namespace Tests\Feature\Shop;

use App\Models\CoffeeStockMovement;
use App\Models\CoffeeStockProduct;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StockAdjustment;
use App\Models\User;
use App\Services\CoffeeStock\CoffeeStockService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Shop > Coffee stock: taking stock for the coffee bar lowers the till stock
 * and is recorded, an entry can be undone the same day, a count can be
 * corrected, managers choose the list, and the entries are what order graphs
 * get as coffee use.
 */
class ShopCoffeeStockTest extends TestCase
{
    use RefreshDatabase;

    private const MILK = '5000000000017';

    private const OAT = '5000000000024';

    protected function setUp(): void
    {
        parent::setUp();

        // A Wednesday.
        $this->travelTo('2026-12-16 10:42:00');

        Config::set('database.connections.pos', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        DB::purge('pos');

        $pos = DB::connection('pos')->getSchemaBuilder();

        $pos->create('PRODUCTS', function (Blueprint $table) {
            $table->string('ID')->primary();
            $table->string('NAME')->nullable();
            $table->string('CODE')->unique();
            $table->string('CATEGORY')->nullable();
            $table->decimal('PRICESELL', 10, 4)->default(0);
            $table->string('TAXCAT')->nullable();
        });
        $pos->create('STOCKCURRENT', function (Blueprint $table) {
            $table->string('PRODUCT');
            $table->decimal('UNITS', 10, 3)->default(0);
            $table->string('LOCATION')->nullable();
            $table->string('ATTRIBUTESETINSTANCE_ID')->nullable();
        });

        DB::connection('pos')->table('PRODUCTS')->insert([
            ['ID' => 'milk', 'NAME' => 'Mossfield Milk 2 L', 'CODE' => self::MILK],
            ['ID' => 'oat', 'NAME' => 'Oat drink barista 1 L', 'CODE' => self::OAT],
        ]);
        DB::connection('pos')->table('STOCKCURRENT')->insert([
            ['PRODUCT' => 'milk', 'UNITS' => 14, 'LOCATION' => '0', 'ATTRIBUTESETINSTANCE_ID' => null],
        ]);
    }

    /** @param  array<int, string>  $permissions */
    private function staff(array $permissions = ['coffee_stock.use'], string $name = 'Katelyn Byrne', string $role = 'employee'): User
    {
        $role = Role::firstOrCreate(['name' => $role], ['display_name' => ucfirst($role)]);

        foreach ($permissions as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission], ['display_name' => $permission, 'module' => 'Coffee Stock']));
        }

        return User::factory()->create(['role_id' => $role->id, 'name' => $name]);
    }

    private function listed(string ...$ids): void
    {
        foreach ($ids as $id) {
            CoffeeStockProduct::create(['product_id' => $id]);
        }
    }

    private function stock(string $id): ?float
    {
        $units = DB::connection('pos')->table('STOCKCURRENT')->where('PRODUCT', $id)->value('UNITS');

        return $units === null ? null : (float) $units;
    }

    public function test_the_screen_and_its_endpoints_need_the_permission(): void
    {
        $this->get(route('shop.coffee-stock.index'))->assertRedirect(route('login'));

        $this->actingAs($this->staff([]));
        $this->get(route('shop.coffee-stock.index'))->assertForbidden();
        $this->postJson(route('shop.coffee-stock.take'), ['product_id' => 'milk'])->assertForbidden();

        $this->actingAs($this->staff());
        $this->get(route('shop.coffee-stock.index'))
            ->assertOk()
            ->assertSee('Taken today')
            ->assertSee('data-take-url="'.route('shop.coffee-stock.take').'"', false)
            ->assertDontSee('Add a product to this list');
        $this->get(route('shop.home'))->assertSee('Coffee stock');
    }

    public function test_a_barista_takes_stock_and_goes_back_to_the_kds(): void
    {
        $this->actingAs($this->staff(['coffee_stock.use', 'kds.access'], 'Aoife Daly', 'barista'));
        $this->listed('milk');

        $this->get(route('shop.coffee-stock.index'))
            ->assertOk()
            ->assertSee('href="'.route('kds.index').'"', false)
            ->assertDontSee('Add a product to this list');

        $this->postJson(route('shop.coffee-stock.take'), ['product_id' => 'milk'])->assertOk();
        $this->assertSame(13.0, $this->stock('milk'));

        $this->postJson(route('shop.coffee-stock.products.add'), ['code' => self::OAT])->assertForbidden();

        $this->get(route('kds.index'))
            ->assertOk()
            ->assertSee('href="'.route('shop.coffee-stock.index').'"', false);

        $this->withSession(['auth_via' => 'pin'])
            ->get(route('shop.coffee-stock.index'))
            ->assertSee('href="'.route('shop.home').'"', false)
            ->assertDontSee('href="'.route('kds.index').'"', false);
    }

    public function test_taking_stock_lowers_the_till_stock_and_is_listed(): void
    {
        $this->listed('milk', 'oat');
        $this->actingAs($user = $this->staff());

        $this->postJson(route('shop.coffee-stock.take'), ['product_id' => 'milk', 'quantity' => 2])
            ->assertOk()
            ->assertJsonPath('products.0.name', 'Mossfield Milk 2 L')
            ->assertJsonPath('products.0.stock', 12)
            ->assertJsonPath('products.0.today', 2)
            ->assertJsonPath('products.0.week', 2)
            ->assertJsonPath('log.0.name', 'Mossfield Milk 2 L')
            ->assertJsonPath('log.0.time', '10:42')
            ->assertJsonPath('log.0.who', 'Katelyn')
            ->assertJsonPath('total_today', 2);

        $this->assertSame(12.0, $this->stock('milk'));
        $this->assertDatabaseHas('coffee_stock_movements', [
            'product_id' => 'milk', 'product_code' => self::MILK, 'quantity' => 2, 'user_id' => $user->id, 'undone_at' => null,
        ]);
    }

    public function test_quick_taps_by_one_person_add_up_into_one_entry(): void
    {
        $this->listed('milk', 'oat');
        $this->actingAs($katelyn = $this->staff());

        foreach (range(1, 6) as $tap) {
            $this->postJson(route('shop.coffee-stock.take'), ['product_id' => 'milk'])->assertOk();
            $this->travel(3)->seconds();
        }

        // Six taps a few seconds apart: one line of 6, timed at the first tap.
        $this->getJson(route('shop.coffee-stock.state'))
            ->assertJsonCount(1, 'log')
            ->assertJsonPath('log.0.quantity', 6)
            ->assertJsonPath('log.0.time', '10:42')
            ->assertJsonPath('total_today', 6);
        $this->assertSame(8.0, $this->stock('milk'));

        // Another product, another person, or a pause each start a new line.
        $this->postJson(route('shop.coffee-stock.take'), ['product_id' => 'oat'])->assertOk();
        $this->actingAs($this->staff(name: 'Mary Walsh'));
        $this->postJson(route('shop.coffee-stock.take'), ['product_id' => 'milk'])->assertOk();
        $this->actingAs($katelyn);
        $this->travel(CoffeeStockService::MERGE_SECONDS + 1)->seconds();
        $this->postJson(route('shop.coffee-stock.take'), ['product_id' => 'milk'])->assertOk()->assertJsonCount(4, 'log');

        // Undo takes the whole line back.
        $six = CoffeeStockMovement::where('quantity', 6)->firstOrFail();
        $this->postJson(route('shop.coffee-stock.undo', $six))->assertOk()->assertJsonCount(3, 'log');
        $this->assertSame(12.0, $this->stock('milk'));
    }

    public function test_a_scan_takes_one_and_a_product_with_no_stock_row_goes_below_zero(): void
    {
        $this->listed('milk', 'oat');
        $this->actingAs($this->staff());

        $this->postJson(route('shop.coffee-stock.take'), ['code' => self::OAT])->assertOk();

        // No row before: it is created, and the screen flags the negative figure.
        $this->assertSame(-1.0, $this->stock('oat'));
    }

    public function test_a_product_that_is_not_on_the_list_is_refused(): void
    {
        $this->listed('milk');
        $this->actingAs($this->staff());

        $this->postJson(route('shop.coffee-stock.take'), ['code' => self::OAT])
            ->assertStatus(422)
            ->assertJsonPath('message', 'That product is not on the coffee stock list.');
        $this->postJson(route('shop.coffee-stock.take'), ['code' => '999'])->assertStatus(422);
        $this->postJson(route('shop.coffee-stock.take'), ['product_id' => 'milk', 'quantity' => 0])->assertStatus(422);

        $this->assertNull($this->stock('oat'));
        $this->assertSame(0, CoffeeStockMovement::count());
    }

    public function test_undo_puts_the_stock_back_once_and_only_today(): void
    {
        $this->listed('milk');
        $this->actingAs($this->staff());

        $movement = app(CoffeeStockService::class)->take('milk', 3, null);
        $this->assertSame(11.0, $this->stock('milk'));

        $this->postJson(route('shop.coffee-stock.undo', $movement))
            ->assertOk()
            ->assertJsonPath('products.0.stock', 14)
            ->assertJsonPath('products.0.today', 0)
            ->assertJsonCount(0, 'log');
        $this->assertNotNull($movement->fresh()->undone_at);

        // A second tap changes nothing.
        $this->postJson(route('shop.coffee-stock.undo', $movement))->assertStatus(422);
        $this->assertSame(14.0, $this->stock('milk'));

        $old = app(CoffeeStockService::class)->take('milk', 1, null);
        $this->travelTo('2026-12-17 09:00:00');
        $this->postJson(route('shop.coffee-stock.undo', $old))->assertStatus(422);
        $this->assertSame(13.0, $this->stock('milk'));
    }

    public function test_fixing_the_count_sets_the_stock_and_records_who_counted(): void
    {
        $this->listed('milk');
        $this->actingAs($user = $this->staff());

        $this->getJson(route('shop.coffee-stock.state'))->assertJsonPath('products.0.counted', 'Never counted');

        $this->postJson(route('shop.coffee-stock.count'), ['product_id' => 'milk', 'count' => 9])
            ->assertOk()
            ->assertJsonPath('products.0.stock', 9)
            ->assertJsonPath('products.0.counted', 'Counted today');

        $this->assertSame(9.0, $this->stock('milk'));
        $adjustment = StockAdjustment::firstOrFail();
        $this->assertSame('coffee-stock', $adjustment->source);
        $this->assertSame($user->id, $adjustment->user_id);
        $this->assertEquals(-5, $adjustment->adjustment);

        $this->travelTo('2026-12-19 09:00:00');
        $this->getJson(route('shop.coffee-stock.state'))->assertJsonPath('products.0.counted', 'Counted 3 days ago');

        $this->postJson(route('shop.coffee-stock.count'), ['product_id' => 'oat', 'count' => 4])->assertStatus(422);
    }

    public function test_only_managers_choose_the_list(): void
    {
        $this->actingAs($this->staff());
        $this->postJson(route('shop.coffee-stock.products.add'), ['code' => self::MILK])->assertForbidden();

        $this->actingAs($this->staff(['coffee_stock.use', 'coffee_stock.manage'], 'Jon', 'manager'));
        $this->get(route('shop.coffee-stock.index'))->assertSee('Add a product to this list');

        $this->postJson(route('shop.coffee-stock.products.add'), ['code' => self::MILK])
            ->assertOk()
            ->assertJsonPath('products.0.id', 'milk')
            ->assertJsonPath('products.0.stock', 14);
        // Adding it twice keeps one row.
        $this->postJson(route('shop.coffee-stock.products.add'), ['code' => self::MILK])->assertOk()->assertJsonCount(1, 'products');
        $this->postJson(route('shop.coffee-stock.products.add'), ['code' => '999'])->assertStatus(422);

        app(CoffeeStockService::class)->take('milk', 1, null);

        $this->deleteJson(route('shop.coffee-stock.products.remove', 'milk'))->assertOk()->assertJsonCount(0, 'products');
        // What was taken stays on record for the graphs.
        $this->assertSame(1, CoffeeStockMovement::count());
    }

    public function test_seven_day_figure_leaves_out_older_and_undone_entries(): void
    {
        $this->listed('milk');
        $service = app(CoffeeStockService::class);

        $this->travelTo('2026-12-09 12:00:00');
        $service->take('milk', 5, null);
        $this->travelTo('2026-12-10 12:00:00');
        $service->take('milk', 4, null);
        $this->travelTo('2026-12-16 08:00:00');
        $service->take('milk', 1, null);
        // Past the merge window, so this is an entry of its own.
        $this->travel(5)->minutes();
        $service->undo($service->take('milk', 7, null), null);

        $row = $service->state()['products'][0];
        $this->assertEquals(1, $row['today']);
        $this->assertEquals(5, $row['week']);
    }

    public function test_entries_are_summed_per_day_for_the_order_graphs(): void
    {
        $this->listed('milk', 'oat');
        $service = app(CoffeeStockService::class);

        $this->travelTo('2026-12-14 09:00:00');
        $service->take('milk', 2, null);
        $service->take('milk', 1, null);
        $service->take('oat', 1, null);
        $this->travelTo('2026-12-15 09:00:00');
        $service->take('milk', 4, null);
        // Past the merge window, so this is an entry of its own.
        $this->travel(5)->minutes();
        $service->undo($service->take('milk', 9, null), null);

        $days = $service->dailyUnits(['milk'], Carbon::parse('2026-12-14')->startOfDay(), Carbon::parse('2026-12-20')->endOfDay())
            ->sortBy('day')->values();

        $this->assertCount(2, $days);
        $this->assertSame(['milk', '2026-12-14', 3.0], [$days[0]->product_id, $days[0]->day, $days[0]->units]);
        $this->assertSame(['milk', '2026-12-15', 4.0], [$days[1]->product_id, $days[1]->day, $days[1]->units]);
        $this->assertCount(0, $service->dailyUnits([], Carbon::now()->subWeek(), Carbon::now()));
    }
}
