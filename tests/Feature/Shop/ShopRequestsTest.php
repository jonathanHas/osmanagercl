<?php

namespace Tests\Feature\Shop;

use App\Models\CustomerRequest;
use App\Models\CustomerRequestItem;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The customer-requests board as a Shop mode screen.
 *
 * The URL, route name, permissions and every write endpoint are unchanged from
 * the office board — CustomerRequestTest still covers those. What is new here is
 * the rendering: one card per line, a guest view with no phone numbers and a
 * meta refresh, and staff actions as plain PATCH forms.
 */
class ShopRequestsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        \Illuminate\Support\Facades\Storage::fake('local');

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
            $table->string('REFERENCE')->nullable();
            $table->string('CATEGORY')->nullable();
            $table->decimal('PRICESELL', 10, 4)->default(0);
            // The rest of ProductSearchService::SELECT_COLUMNS, which the picture
            // resolver selects (cycle 21) — it never selects IMAGE itself, only
            // LENGTH(IMAGE) through the has_image expression.
            $table->decimal('PRICEBUY', 10, 4)->default(0);
            $table->boolean('ISSERVICE')->default(false);
            $table->string('DISPLAY')->nullable();
            $table->string('TAXCAT')->nullable();
            $table->binary('IMAGE')->nullable();
        });
        $pos->create('supplier_link', function (Blueprint $table) {
            $table->string('Barcode');
            $table->string('SupplierCode')->nullable();
            $table->string('SupplierID')->nullable();
        });

        DB::connection('pos')->table('PRODUCTS')->insert([
            ['ID' => 'p1', 'NAME' => 'Oat drink 1 L', 'CODE' => '5000000000017', 'REFERENCE' => 'OAT1', 'CATEGORY' => 'c1', 'PRICESELL' => 2.10, 'TAXCAT' => '001', 'IMAGE' => self::photoBlob()],
            // A second product with no photo, for the 404 case.
            ['ID' => 'p2', 'NAME' => 'Rye bread', 'CODE' => '5000000000024', 'REFERENCE' => 'RYE1', 'CATEGORY' => 'c1', 'PRICESELL' => 3.00, 'TAXCAT' => '001', 'IMAGE' => null],
        ]);
    }

    private function employee(): User
    {
        $role = Role::firstOrCreate(['name' => 'employee'], ['display_name' => 'Employee']);
        $permission = Permission::firstOrCreate(
            ['name' => 'customer-requests.manage'],
            ['display_name' => 'Manage Customer Requests', 'module' => 'Customer Requests']
        );
        $role->givePermissionTo($permission);

        return User::factory()->create(['role_id' => $role->id]);
    }

    /**
     * A due request for "Walk-in Wendy" with one stocked line.
     */
    /**
     * A real (tiny) PNG, so ProductThumbnailService can actually decode it — the
     * public photo route 404s on a blob it cannot encode.
     */
    private static function photoBlob(): string
    {
        $im = imagecreatetruecolor(60, 40);
        imagefill($im, 0, 0, imagecolorallocate($im, 20, 120, 200));
        ob_start();
        imagepng($im);
        imagedestroy($im);

        return ob_get_clean();
    }

    /**
     * The picture the board resolver produces for the fixture's product: the
     * public thumbnail route, versioned by the photo's md5 (cycle 22), not
     * `products.image`, which a guest cannot load.
     */
    private function photoUrl(): string
    {
        return route('customer-requests.photo', [
            'code' => '5000000000017',
            'v' => substr(md5(self::photoBlob()), 0, 8),
        ]);
    }

    /** A free-text sourcing line: no product, so no picture and no placeholder. */
    private function seedSourcingLine(): CustomerRequestItem
    {
        $request = CustomerRequest::factory()->create([
            'customer_name' => 'Sourcing Sam',
            'wanted_on' => today(),
        ]);

        return CustomerRequestItem::factory()->for($request, 'request')->create([
            'product_code' => null,
            'product_name' => null,
            'description' => 'Something we do not stock',
            'quantity' => 1,
            'status' => CustomerRequestItem::STATUS_PENDING,
            'position' => 1,
        ]);
    }

    private function seedDueRequest(): CustomerRequestItem
    {
        $request = CustomerRequest::factory()->create([
            'customer_name' => 'Walk-in Wendy',
            'customer_phone' => '087 111',
            'wanted_on' => today(),
        ]);

        return CustomerRequestItem::factory()->for($request, 'request')->create([
            'product_code' => '5000000000017',
            'product_name' => 'Oat milk',
            'quantity' => 2,
            'status' => CustomerRequestItem::STATUS_PENDING,
            'position' => 1,
        ]);
    }

    public function test_guest_board_is_shop_styled_and_read_only(): void
    {
        $this->seedDueRequest();

        $response = $this->get('/customer-requests')->assertOk();

        $response->assertSee('data-shell="shop"', false);
        $response->assertSee('shop-page--wide', false);
        $response->assertSee('http-equiv="refresh" content="300"', false);
        $response->assertSee('Walk-in Wendy');
        $response->assertSee('Oat milk');
        $response->assertSee('Due today');

        // Cycle 21: the guest card shows the product's picture. A guest cannot
        // load `products.image` (auth + products.view), so the img's error handler
        // is what puts the placeholder there — assert it is wired.
        $response->assertSee('class="shop-thumb"', false);
        $response->assertSee('src="'.$this->photoUrl().'"', false);
        $response->assertSee('x-on:error="ok = false"', false);
        $response->assertSee('Staff sign in');

        // Nothing a customer should not see, and nothing they could act on.
        $response->assertDontSee('087 111');
        $response->assertDontSee('New request');
        $response->assertDontSee(route('customer-requests.items.status', 1), false);

        // Guests keep the cycle 12 cards: none of the staff v2 furniture.
        $response->assertSee('shop-request', false);
        // The guest card no longer takes staff-only arguments, so none of what
        // they gated can appear.
        $response->assertDontSee(route('customer-requests.edit', 1), false);
        $response->assertDontSee('shop-req__date', false);
        $response->assertDontSee('shop-steps', false);
        $response->assertDontSee('Search customer or item');
    }

    // --- cycle 22: the public thumbnail route ------------------------------

    private function photoRoute(string $code = '5000000000017', array $query = []): string
    {
        return route('customer-requests.photo', array_merge(['code' => $code], $query));
    }

    public function test_a_guest_can_load_a_request_line_photo(): void
    {
        $this->seedDueRequest();

        // No session at all: this is the case that used to show a placeholder.
        $response = $this->get($this->photoRoute())->assertOk();

        $response->assertHeader('Content-Type', 'image/jpeg');

        $info = getimagesizefromstring($response->getContent());
        $this->assertSame([112, 112], [$info[0], $info[1]]);
        $this->assertSame('image/jpeg', $info['mime']);
    }

    public function test_the_photo_route_caches_hard_only_with_a_matching_version(): void
    {
        $this->seedDueRequest();
        $version = substr(md5(self::photoBlob()), 0, 8);

        $good = $this->get($this->photoRoute('5000000000017', ['v' => $version]))->assertOk();
        $this->assertStringContainsString('max-age=604800', $good->headers->get('Cache-Control'));
        $this->assertStringContainsString('immutable', $good->headers->get('Cache-Control'));

        foreach (['deadbeef', strtoupper($version), ''] as $bad) {
            $response = $this->get($this->photoRoute('5000000000017', ['v' => $bad]))->assertOk();
            $this->assertStringContainsString('must-revalidate', $response->headers->get('Cache-Control'), "v={$bad}");
            $this->assertStringNotContainsString('604800', $response->headers->get('Cache-Control'), "v={$bad}");
        }

        // A revalidation keeps the long lifetime, as the F&V route does.
        $etag = $good->headers->get('ETag');
        $revalidated = $this->get($this->photoRoute('5000000000017', ['v' => $version]), ['If-None-Match' => $etag]);
        $revalidated->assertStatus(304);
        $this->assertStringContainsString('max-age=604800', $revalidated->headers->get('Cache-Control'));
    }

    public function test_the_photo_route_refuses_a_product_that_is_not_on_a_current_request(): void
    {
        // The product exists and has a photo, but nobody has asked for it.
        $this->get($this->photoRoute())->assertNotFound();

        // A line on a request closed long ago is not current either.
        $item = $this->seedDueRequest();
        $item->request->update(['closed_at' => now()->subDays(40)]);
        $this->get($this->photoRoute())->assertNotFound();

        // Recently closed is still on the staff board's Done view, so it is served.
        $item->request->update(['closed_at' => now()->subDays(5)]);
        $this->get($this->photoRoute())->assertOk();

        // And reopening it works too.
        $item->request->update(['closed_at' => null]);
        $this->get($this->photoRoute())->assertOk();
    }

    public function test_the_photo_route_refuses_a_product_with_no_photo(): void
    {
        $request = CustomerRequest::factory()->create(['customer_name' => 'No Photo Nora']);
        CustomerRequestItem::factory()->for($request, 'request')->create([
            'product_code' => '5000000000024',
            'product_name' => 'Rye bread',
            'position' => 1,
        ]);

        $this->get($this->photoRoute('5000000000024'))->assertNotFound();
    }

    public function test_the_photo_route_refuses_an_unknown_code(): void
    {
        $this->seedDueRequest();

        $this->get($this->photoRoute('9999999999999'))->assertNotFound();
    }

    public function test_the_photo_route_is_public_and_throttled_but_never_serves_the_full_photo(): void
    {
        $this->seedDueRequest();

        $route = app('router')->getRoutes()->getByName('customer-requests.photo');

        // Public by design; the 404 rule above is the whole authorisation.
        $this->assertNotContains('auth', $route->gatherMiddleware());
        $this->assertContains('throttle:120,1', $route->gatherMiddleware());

        // What comes back is a 112 px JPEG, never the stored blob.
        $body = $this->get($this->photoRoute())->assertOk()->getContent();
        $this->assertNotSame(self::photoBlob(), $body);
        $this->assertSame([112, 112], array_slice(getimagesizefromstring($body), 0, 2));
    }

    public function test_a_sourcing_line_has_no_picture_and_no_placeholder(): void
    {
        $employee = $this->employee();
        $this->seedSourcingLine();

        // Sourcing lines are free text with no product behind them, so the row
        // keeps the layout it had before cycle 21 — not even a placeholder circle.
        // `shop-photo` is the server component's wrapper; `shop-thumb` alone would
        // be the wrong assertion, because the New request sheet on the same page
        // renders the Alpine thumbnail regardless.
        $this->actingAs($employee)->get('/customer-requests')
            ->assertOk()
            ->assertSee('Something we do not stock')
            ->assertDontSee('shop-photo', false);

        // And the same board with a pre-order line does show one, so the assertion
        // above is not passing merely because nothing ever emits it.
        $this->seedDueRequest();

        $this->actingAs($employee)->get('/customer-requests')
            ->assertOk()
            ->assertSee('shop-photo', false);
    }

    /**
     * A failed product search must not look like "no products": the shared
     * typeahead records why it failed, and only the latest request writes.
     */
    public function test_the_typeahead_reports_a_failed_search(): void
    {
        $js = file_get_contents(resource_path('js/shop/product-typeahead.js'));

        $this->assertStringContainsString('searchError', $js);
        $this->assertStringContainsString("'signed-out'", $js);
        $this->assertStringContainsString('response.ok', $js);
        $this->assertStringContainsString('searchSeq', $js);

        $employee = $this->employee();

        // New request form (on the board) and the edit page both show it.
        $this->actingAs($employee)
            ->get('/customer-requests')
            ->assertOk()
            ->assertSee('x-text="searchMessage"', false)
            ->assertSee('x-show="! picked && searchError === \'failed\'"', false);

        $request = CustomerRequest::factory()->create(['customer_name' => 'Edit Edna']);

        $this->actingAs($employee)
            ->get(route('customer-requests.edit', $request))
            ->assertOk()
            ->assertSee('x-text="searchMessage"', false)
            ->assertSee('Try again');
    }

    /**
     * The "New request" bar is sticky, but a sticky element cannot leave its
     * parent: the sheet's wrapper must generate no box (display: contents) or
     * the bar sits at the end of a long list instead of on screen.
     */
    public function test_the_new_request_bar_is_laid_out_to_stick(): void
    {
        $this->actingAs($this->employee())
            ->get('/customer-requests')
            ->assertOk()
            ->assertSee('<div class="shop-contents" x-data="{ open: false }"', false);
    }

    /**
     * "No products match" shows only once the search for the text on screen has
     * answered with nothing, not during the debounce before it has run.
     */
    public function test_the_typeahead_knows_when_a_search_found_nothing(): void
    {
        $js = file_get_contents(resource_path('js/shop/product-typeahead.js'));

        $this->assertStringContainsString('answered', $js);
        $this->assertStringContainsString('get noMatches()', $js);

        $employee = $this->employee();

        $this->actingAs($employee)
            ->get('/customer-requests')
            ->assertOk()
            ->assertSee('x-show="! picked && noMatches" x-cloak>No products match', false);

        $request = CustomerRequest::factory()->create(['customer_name' => 'Edit Edna']);

        $this->actingAs($employee)
            ->get(route('customer-requests.edit', $request))
            ->assertOk()
            ->assertSee('x-show="noMatches" x-cloak>No products match', false);
    }

    public function test_staff_board_shows_actions_and_form(): void
    {
        $item = $this->seedDueRequest();

        $response = $this->actingAs($this->employee())
            ->get('/customer-requests')
            ->assertOk();

        // v2 furniture: request rows with the lifecycle strip.
        $response->assertSee('shop-req__date', false);
        $response->assertSee('shop-steps', false);
        $response->assertSee('#more', false);

        // Cycle 21: a pre-order row shows the product's picture.
        $response->assertSee('class="shop-thumb"', false);
        $response->assertSee('src="'.$this->photoUrl().'"', false);

        // A pending line offers "Mark ordered" and can be put aside or marked
        // unavailable from the menu; there is nothing yet to undo.
        $response->assertSee(route('customer-requests.items.status', $item), false);
        $response->assertSee('Mark ordered');
        $response->assertSee('Put aside now');
        $response->assertSee('Not available');
        $response->assertDontSee('Undo last step');

        $response->assertSee(route('customer-requests.cancel', $item->request), false);
        $response->assertSee(route('customer-requests.edit', $item->request), false);
        $response->assertSee('087 111');

        // Filter, search and the sheet.
        $response->assertSee('Open 1');
        $response->assertSee('Search all tabs: customer, item or phone');
        $response->assertSee('New request');
        $response->assertSee('data-search-url="'.e(route('api.products.search')).'"', false);
        $response->assertSee('id="new-request-form"', false);
        $response->assertSee('form="new-request-form"', false);

        $response->assertSee('class="shop-thumb"', false);
        $response->assertSee('x-on:error="imageFailed(p)"', false);

        // The handler names must match what the module actually exposes. Cycle 14
        // renamed pick() to pickResult() in the shared typeahead and left this
        // call site behind, so clicking a search result did nothing.
        $response->assertSee('@click="pickResult(p)"', false);
        $response->assertSee('@keydown.enter.prevent="pickFirst()"', false);
        $response->assertSee('@click="unpick()"', false);
        $response->assertDontSee('http-equiv="refresh"', false);

        // Search hides whole groups, not just rows, and says when nothing is left.
        $response->assertSee('x-show="groupMatches($el)"', false);
        $response->assertSee('Nothing matches your search in any tab.');

        // The extra actions expand inside the card rather than floating over the
        // rows around it, so no control is ever underneath another.
        $response->assertSee('x-data="{ more: false }"', false);
        $response->assertSee(':aria-expanded="more"', false);
        $response->assertSee('shop-menu--static shop-req__more', false);
        $response->assertSee('x-show="more"', false);
    }

    public function test_board_panel_links_to_details(): void
    {
        $item = $this->seedDueRequest();

        $this->actingAs($this->employee())
            ->get('/customer-requests')
            ->assertOk()
            ->assertSee(route('customer-requests.show', $item->request), false)
            ->assertSee('Details');
    }

    public function test_detail_page_is_shop_styled_and_lists_lines_and_history(): void
    {
        $employee = $this->employee();
        $request = CustomerRequest::factory()->create(['customer_name' => 'History Hetty', 'wanted_on' => today()]);
        $first = CustomerRequestItem::factory()->for($request, 'request')->create(['description' => 'First line', 'position' => 1]);
        CustomerRequestItem::factory()->for($request, 'request')->create(['description' => 'Second line', 'position' => 2]);

        // Move one line so there is a history entry with a note and a user.
        $this->actingAs($employee)
            ->patch(route('customer-requests.items.status', $first), [
                'status' => CustomerRequestItem::STATUS_ORDERED,
                'note' => 'Udea order #123',
            ])
            ->assertRedirect();

        $response = $this->actingAs($employee)
            ->get(route('customer-requests.show', $request))
            ->assertOk();

        $response->assertSee('data-shell="shop"', false);
        $response->assertSee('shop-page--narrow', false);
        $response->assertSee('History Hetty');
        $response->assertSee('First line');
        $response->assertSee('Second line');
        $response->assertSee('Ordered');
        $response->assertSee('Status history');
        $response->assertSee('Pending');
        $response->assertSee('Udea order #123');
        $response->assertSee($employee->name);
        $response->assertSee(route('customer-requests.edit', $request), false);
    }

    public function test_detail_page_shows_the_picture_for_a_pre_order_line(): void
    {
        $item = $this->seedDueRequest();

        $this->actingAs($this->employee())
            ->get(route('customer-requests.show', $item->request))
            ->assertOk()
            ->assertSee('class="shop-thumb"', false)
            ->assertSee('src="'.$this->photoUrl().'"', false);
    }

    public function test_edit_page_seeds_lines_and_posts_to_update(): void
    {
        $employee = $this->employee();
        $request = CustomerRequest::factory()->create(['customer_name' => 'Edit Edna']);
        $keep = CustomerRequestItem::factory()->for($request, 'request')->create(['description' => 'Keep me', 'position' => 1]);

        $response = $this->actingAs($employee)
            ->get(route('customer-requests.edit', $request))
            ->assertOk();

        $response->assertSee('x-data="shopRequestEdit(', false);
        $response->assertSee('data-search-url="'.e(route('api.products.search')).'"', false);

        // Cycle 21 closes the cycle 14 gap: a seeded line carries the product
        // object the Alpine thumbnail needs, so an edited request shows its
        // pictures without the user re-picking every product.
        $seeded = CustomerRequestItem::factory()->for($request, 'request')
            ->create(['product_code' => '5000000000017', 'product_name' => 'Oat milk', 'position' => 2]);

        // The seed goes through @js(), i.e. Illuminate\Support\Js::from(), which
        // hex-escapes quotes — so the assertion has to be written the same way
        // rather than in plain JSON.
        $expected = trim((string) \Illuminate\Support\Js::from([
            'product' => ['code' => '5000000000017', 'image_url' => $this->photoUrl()],
        ]));
        $expected = str_replace(["JSON.parse('", "')"], '', $expected);
        $expected = trim($expected, '{}');

        $this->actingAs($employee)->get(route('customer-requests.edit', $request))
            ->assertOk()
            ->assertSee($expected, false);

        $this->assertNotNull($seeded->id);
        $response->assertSee('name="_method" value="PUT"', false);
        $response->assertSee('Save changes');
        $response->assertSee('Line statuses are changed from the board');
        $response->assertSee('Keep me');
        // A stocked line seeded without an image still reads as a product; only
        // a free-text line gets the "to source" sprout.
        $response->assertSee('#package', false);
        $response->assertSee('#sprout', false);

        $this->actingAs($employee)
            ->put(route('customer-requests.update', $request), [
                'customer_name' => 'Edit Edna',
                'items' => [
                    ['id' => $keep->id, 'description' => 'Renamed line', 'quantity' => 3],
                    ['description' => 'Brand new line', 'quantity' => 1],
                ],
            ])
            ->assertRedirect(route('customer-requests.index'))
            ->assertSessionHas('status');

        $this->assertSame('Renamed line', $keep->fresh()->description);
        $this->assertSame(2, $request->fresh()->items()->count());
        // Editing details never moves a line's status.
        $this->assertSame(CustomerRequestItem::STATUS_PENDING, $keep->fresh()->status);
    }

    public function test_board_layout_is_gone(): void
    {
        $this->assertFileDoesNotExist(resource_path('views/layouts/board.blade.php'));
        // Second argument false: do not invoke the autoloader, so this asserts the
        // class is gone rather than that the classmap happens to be fresh.
        $this->assertFalse(class_exists(\App\View\Components\BoardLayout::class, false));
        $this->assertDirectoryDoesNotExist(resource_path('views/customer-requests'));
    }

    public function test_rows_are_grouped_and_counted(): void
    {
        $due = CustomerRequest::factory()->create(['customer_name' => 'Two Liner', 'wanted_on' => today()]);
        CustomerRequestItem::factory()->for($due, 'request')->create(['description' => 'Line one', 'position' => 1]);
        CustomerRequestItem::factory()->for($due, 'request')->create([
            'description' => 'Line two', 'position' => 2, 'status' => CustomerRequestItem::STATUS_ORDERED,
        ]);

        $later = CustomerRequest::factory()->create(['customer_name' => 'Later Larry', 'wanted_on' => null]);
        CustomerRequestItem::factory()->for($later, 'request')->create(['description' => 'Someday', 'position' => 1]);

        $aside = CustomerRequest::factory()->create(['customer_name' => 'Aside Amy', 'wanted_on' => today()]);
        CustomerRequestItem::factory()->for($aside, 'request')->create([
            'description' => 'Waiting', 'position' => 1, 'status' => CustomerRequestItem::STATUS_PUT_ASIDE,
        ]);

        $response = $this->actingAs($this->employee())->get('/customer-requests')->assertOk();

        // The ordered line has its own tab, so Open holds the two pending ones.
        $response->assertSee('Due today <small>1</small>', false);
        $response->assertSee('Coming up <small>1</small>', false);
        $response->assertSee('Open 2');
        $response->assertSee('Ordered 1');
        $response->assertSee('Put aside 1');
        $response->assertDontSee('Line two');
        $this->actingAs($this->employee())
            ->get(route('customer-requests.index', ['show' => 'ordered']))
            ->assertOk()
            ->assertSee('Line two')
            ->assertDontSee('Line one');

        // All shows everything still outstanding on one screen, in its stage colours.
        $all = $this->actingAs($this->employee())
            ->get(route('customer-requests.index', ['show' => 'all']))
            ->assertOk();
        $all->assertSee('All 4');
        $all->assertSee('Due today <small>3</small>', false);
        foreach (['Line one', 'Line two', 'Someday', 'Waiting'] as $line) {
            $all->assertSee($line);
        }
        foreach (['is-pending', 'is-ordered', 'is-aside'] as $stage) {
            $all->assertSee('class="shop-req '.$stage.'"', false);
        }

        // The put-aside line is not on the Open view; it has its own.
        $response->assertDontSee('Waiting');
        $this->actingAs($this->employee())
            ->get(route('customer-requests.index', ['show' => 'aside']))
            ->assertOk()
            ->assertSee('Waiting');
    }

    public function test_done_view_lists_finished_lines_from_the_last_30_days(): void
    {
        $request = CustomerRequest::factory()->create(['customer_name' => 'Done Dora', 'wanted_on' => today()]);

        CustomerRequestItem::factory()->for($request, 'request')->create([
            'description' => 'Collected just now', 'position' => 1,
            'status' => CustomerRequestItem::STATUS_COLLECTED, 'status_changed_at' => now()->subHours(2),
        ]);
        CustomerRequestItem::factory()->for($request, 'request')->create([
            'description' => 'Cancelled recently', 'position' => 2,
            'status' => CustomerRequestItem::STATUS_CANCELLED, 'status_changed_at' => now()->subDays(2),
        ]);
        CustomerRequestItem::factory()->for($request, 'request')->create([
            'description' => 'Unavailable ages ago', 'position' => 3,
            'status' => CustomerRequestItem::STATUS_NOT_AVAILABLE, 'status_changed_at' => now()->subDays(40),
        ]);

        $response = $this->actingAs($this->employee())
            ->get(route('customer-requests.index', ['show' => 'done']))
            ->assertOk();

        $response->assertSee('Done recently');
        $response->assertSee('Collected just now');
        $response->assertSee('Undo last step');
        $response->assertSee('Cancelled recently');
        $response->assertSee('Reopen');
        $response->assertDontSee('Unavailable ages ago');

        // ?closed=1 is kept as an alias so old links still work.
        $this->actingAs($this->employee())
            ->get(route('customer-requests.index', ['closed' => 1]))
            ->assertOk()
            ->assertSee('Done recently')
            ->assertSee('Collected just now');
    }

    public function test_put_aside_view_shows_collected_as_primary(): void
    {
        $request = CustomerRequest::factory()->create(['customer_name' => 'Aside Amy', 'wanted_on' => today()->addWeek()]);
        $item = CustomerRequestItem::factory()->for($request, 'request')->create([
            'description' => 'Waiting', 'position' => 1, 'status' => CustomerRequestItem::STATUS_PUT_ASIDE,
        ]);

        $response = $this->actingAs($this->employee())
            ->get(route('customer-requests.index', ['show' => 'aside']))
            ->assertOk();

        // Collected is always primary, even when the request is not due yet.
        $response->assertSee('shop-btn shop-btn--primary" type="submit">Collected', false);
        $response->assertSee('Undo last step');
        $response->assertSee(route('customer-requests.cancel', $request), false);
        $this->assertSame(
            [CustomerRequestItem::STATUS_COLLECTED, CustomerRequestItem::STATUS_ORDERED, CustomerRequestItem::STATUS_CANCELLED],
            $item->fresh()->nextStatuses()
        );
    }

    public function test_overdue_row_uses_the_late_block_and_keeps_the_sr_text(): void
    {
        $request = CustomerRequest::factory()->create([
            'customer_name' => 'Overdue Olly', 'wanted_on' => today()->subDay(),
        ]);
        CustomerRequestItem::factory()->for($request, 'request')->create(['description' => 'Late thing', 'position' => 1]);

        $response = $this->actingAs($this->employee())->get('/customer-requests')->assertOk();

        $response->assertSee('shop-req__date is-late', false);
        $response->assertSee('Late');
        // The old board's phrasing survives for screen readers.
        $response->assertSee('Overdue 1d');
    }

    public function test_store_from_the_shop_form_creates_a_single_line_request(): void
    {
        $employee = $this->employee();

        $this->actingAs($employee)
            ->post(route('customer-requests.store'), [
                'customer_name' => 'Form Fiona',
                'wanted_on' => today()->toDateString(),
                'items' => [
                    ['product_code' => '5000000000017', 'quantity' => 2],
                ],
            ])
            ->assertRedirect(route('customer-requests.index'))
            ->assertSessionHas('status');

        $this->actingAs($employee)
            ->get('/customer-requests')
            ->assertOk()
            ->assertSee('Form Fiona')
            // The service snapshots the POS name for a stocked line.
            ->assertSee('Oat drink 1 L');
    }

    public function test_failed_submission_reopens_the_form_with_old_input(): void
    {
        $employee = $this->employee();

        $this->actingAs($employee)
            ->from('/customer-requests')
            ->post(route('customer-requests.store'), [
                'customer_name' => '',
                'items' => [
                    ['description' => 'Kept line', 'quantity' => 1],
                ],
            ])
            ->assertRedirect('/customer-requests');

        // Old input is re-seeded the way the office board's test does it: a
        // separate test request does not carry the previous one's flash.
        $response = $this->actingAs($employee)
            ->withSession(['_old_input' => [
                'customer_name' => 'Kept Name',
                'items' => [['description' => 'Kept line', 'quantity' => 1]],
            ]])
            ->get('/customer-requests')
            ->assertOk();

        $response->assertSee('x-data="{ open: true }"', false);
        $response->assertSee('Kept Name', false);
        // The line comes back through the Alpine seed rather than a value
        // attribute, because the description input is x-model bound.
        $response->assertSee('Kept line', false);
    }

    public function test_a_just_get_it_in_row_is_finished_with_one_tap(): void
    {
        $request = CustomerRequest::factory()->create(['customer_name' => 'Shelf Sam', 'wanted_on' => today()->addWeek()]);
        $item = CustomerRequestItem::factory()->for($request, 'request')->justGetItIn()->create(['description' => 'Rye crackers']);

        $response = $this->actingAs($this->employee())->get('/customer-requests')->assertOk();

        // Done is the primary step; Ordered moves to the menu; nothing to put aside.
        $response->assertSee('shop-btn shop-btn--primary" type="submit">Done', false);
        $response->assertSee('Mark ordered');
        $response->assertDontSee('Put aside now');
        $response->assertDontSee('Done, nothing to put aside');
        $response->assertSee('Just get it in');

        // The two-step strip.
        $response->assertSee('shop-steps shop-steps--2', false);
        $response->assertDontSee('>Collected</li>', false);

        $this->actingAs($this->employee())
            ->from('/customer-requests')
            ->patch(route('customer-requests.items.status', $item), ['status' => CustomerRequestItem::STATUS_DONE])
            ->assertRedirect('/customer-requests')
            ->assertSessionHas('status');

        $this->assertSame(CustomerRequestItem::STATUS_DONE, $item->fresh()->status);
        $this->assertNotNull($request->fresh()->closed_at, 'a done line closes a one-line request');

        // It is finished, so it is on the Done view with an undo, not on Open.
        // (Drop the flash first: the toast repeats the line's name.)
        $this->flushSession();
        $this->actingAs($this->employee())->get('/customer-requests')->assertOk()->assertDontSee('Rye crackers');
        $this->actingAs($this->employee())
            ->get(route('customer-requests.index', ['show' => 'done']))
            ->assertOk()
            ->assertSee('Rye crackers')
            ->assertSee('Undo last step');
    }

    public function test_a_held_row_can_still_be_cleared_from_the_menu(): void
    {
        $item = $this->seedDueRequest();

        $response = $this->actingAs($this->employee())->get('/customer-requests')->assertOk();

        // The old lifecycle is untouched for a held line …
        $response->assertSee('Mark ordered');
        $response->assertSee('Put aside now');
        $response->assertSee('>Collected</li>', false);
        // No "just get it in" pill on the row (the sheet's choice still says it).
        $response->assertDontSee('shop-pill--muted">Just get it in', false);
        // … but a request that turns out to need no holding goes in one tap.
        $response->assertSee('Done, nothing to put aside');

        $this->actingAs($this->employee())
            ->patch(route('customer-requests.items.status', $item), ['status' => CustomerRequestItem::STATUS_DONE])
            ->assertSessionHas('status');

        $this->assertSame(CustomerRequestItem::STATUS_DONE, $item->fresh()->status);
    }

    public function test_rows_show_when_the_request_was_taken(): void
    {
        $taker = $this->employee();
        $request = CustomerRequest::factory()->create([
            'customer_name' => 'Patient Pat', 'wanted_on' => today()->addDays(3), 'created_by' => $taker->id,
        ]);
        $request->forceFill(['created_at' => now()->subDays(4)])->save();
        CustomerRequestItem::factory()->for($request, 'request')->create(['description' => 'Waiting a while']);

        // The guest board shows the date, without the name.
        $this->get('/customer-requests')
            ->assertOk()
            ->assertSee('Requested '.now()->subDays(4)->format('D j M'))
            ->assertDontSee($taker->name);

        $this->actingAs($this->employee())
            ->get('/customer-requests')
            ->assertOk()
            ->assertSee('Requested '.now()->subDays(4)->format('D j M').' &middot; logged by '.$taker->name, false);
    }

    public function test_the_new_request_sheet_offers_the_put_aside_choice(): void
    {
        $response = $this->actingAs($this->employee())->get('/customer-requests')->assertOk();

        $response->assertSee('name="items[0][hold_for_collection]" value="1" checked', false);
        $response->assertSee('name="items[0][hold_for_collection]" value="0"', false);
        $response->assertSee('hold it for them to collect');
        $response->assertSee('onto the shelf, mark done');
    }

    public function test_the_edit_page_seeds_the_put_aside_choice(): void
    {
        $request = CustomerRequest::factory()->create(['customer_name' => 'Edit Ed']);
        CustomerRequestItem::factory()->for($request, 'request')->justGetItIn()->create(['description' => 'Shelf line']);

        $response = $this->actingAs($this->employee())
            ->get(route('customer-requests.edit', $request))
            ->assertOk();

        // @js() hex-escapes quotes, so build the fragment the same way.
        $expected = trim((string) \Illuminate\Support\Js::from(['hold_for_collection' => false]));
        $expected = trim(str_replace(["JSON.parse('", "')"], '', $expected), '{}');
        $response->assertSee($expected, false);
        $response->assertSee(':name="`items[${idx}][hold_for_collection]`"', false);
        $response->assertSee('x-model="item.hold_for_collection"', false);
    }

    public function test_an_arrived_line_is_flagged_sorted_first_and_put_aside_in_one_tap(): void
    {
        $later = CustomerRequest::factory()->create(['customer_name' => 'Waiting Wendy', 'wanted_on' => today()->addDays(2)]);
        CustomerRequestItem::factory()->for($later, 'request')->create(['description' => 'Still coming']);

        $request = CustomerRequest::factory()->create(['customer_name' => 'Arrived Annie', 'wanted_on' => today()->addDays(5)]);
        $item = CustomerRequestItem::factory()->for($request, 'request')->create([
            'description' => 'Now in stock',
            'arrived_at' => now()->subHours(3),
            'arrived_quantity' => 6,
            'arrived_session_id' => 'sess-1',
        ]);

        $response = $this->actingAs($this->employee())->get('/customer-requests')->assertOk();

        $response->assertSee('Arrived '.now()->format('D j M').' · 6 scanned');
        // Put aside is the one-tap primary step (the other, un-arrived row keeps Mark ordered).
        $response->assertSee('shop-btn shop-btn--primary" type="submit">Put aside', false);
        $response->assertSee('Mark ordered');

        // Arrived before the earlier-dated line that has not.
        $html = $response->getContent();
        $this->assertLessThan(strpos($html, 'Still coming'), strpos($html, 'Now in stock'));

        // Guests see that it is in, too.
        $this->get('/customer-requests')->assertOk()->assertSee('Arrived '.now()->format('D j M'));

        $this->actingAs($this->employee())
            ->patch(route('customer-requests.items.status', $item), ['status' => CustomerRequestItem::STATUS_PUT_ASIDE])
            ->assertSessionHas('status');

        $this->assertSame(CustomerRequestItem::STATUS_PUT_ASIDE, $item->fresh()->status);
    }

    public function test_rows_are_ordered_by_due_date_with_undated_last(): void
    {
        $undated = CustomerRequest::factory()->create(['customer_name' => 'Undated Una', 'wanted_on' => null]);
        CustomerRequestItem::factory()->for($undated, 'request')->create(['description' => 'Row undated']);

        $next = CustomerRequest::factory()->create(['customer_name' => 'Next Week Ned', 'wanted_on' => today()->addDays(7)]);
        CustomerRequestItem::factory()->for($next, 'request')->create(['description' => 'Row next week']);

        $soon = CustomerRequest::factory()->create(['customer_name' => 'Soon Sue', 'wanted_on' => today()->addDays(2)]);
        CustomerRequestItem::factory()->for($soon, 'request')->create(['description' => 'Row soon']);

        $html = $this->actingAs($this->employee())->get('/customer-requests')->assertOk()->getContent();

        $this->assertLessThan(strpos($html, 'Row next week'), strpos($html, 'Row soon'));
        $this->assertLessThan(strpos($html, 'Row undated'), strpos($html, 'Row next week'));
    }

    public function test_search_fetches_the_rows_of_the_other_tabs(): void
    {
        $request = CustomerRequest::factory()->create(['customer_name' => 'Tabby Tess', 'customer_phone' => '087 555 0101']);
        foreach ([
            'Still pending' => CustomerRequestItem::STATUS_PENDING,
            'On order' => CustomerRequestItem::STATUS_ORDERED,
            'Held back' => CustomerRequestItem::STATUS_PUT_ASIDE,
            'Picked up' => CustomerRequestItem::STATUS_COLLECTED,
        ] as $description => $status) {
            CustomerRequestItem::factory()->for($request, 'request')->create([
                'description' => $description, 'status' => $status, 'status_changed_at' => now(),
            ]);
        }

        // The board points its search at the fragment for the tab on screen.
        $this->actingAs($this->employee())->get('/customer-requests')->assertOk()
            ->assertSee('data-others-url="'.e(route('customer-requests.index', ['others' => 1])).'"', false);

        $fragment = $this->actingAs($this->employee())
            ->get(route('customer-requests.index', ['others' => 1]))
            ->assertOk();

        // Everything except the Open tab's own row, as rows only: no page shell.
        $fragment->assertSee('In Ordered')->assertSee('On order');
        $fragment->assertSee('In Put aside')->assertSee('Held back');
        $fragment->assertSee('In Done')->assertSee('Picked up');
        $fragment->assertDontSee('Still pending');
        $fragment->assertDontSee('<html', false);
        // Rows are searchable by phone number as well as name and item.
        $fragment->assertSee('087 555 0101');

        $this->actingAs($this->employee())
            ->get(route('customer-requests.index', ['show' => 'aside', 'others' => 1]))
            ->assertOk()
            ->assertSee('Still pending')
            ->assertDontSee('Held back');

        // All already holds the three working tabs: only Done is fetched.
        $this->actingAs($this->employee())
            ->get(route('customer-requests.index', ['show' => 'all', 'others' => 1]))
            ->assertOk()
            ->assertSee('Picked up')
            ->assertDontSee('Still pending')
            ->assertDontSee('On order')
            ->assertDontSee('Held back');
    }

    public function test_the_board_can_be_sorted_by_when_the_request_was_taken(): void
    {
        // Taken oldest to newest: Oldie, Middle, Newbie. Due the other way round.
        foreach ([['Oldie Item', 10, '2030-03-01'], ['Middle Item', 5, '2030-02-01'], ['Newbie Item', 1, '2030-01-01']] as [$name, $daysAgo, $due]) {
            $request = CustomerRequest::factory()->create(['wanted_on' => $due, 'created_at' => now()->subDays($daysAgo)]);
            CustomerRequestItem::factory()->for($request, 'request')->create(['description' => $name]);
        }

        $staff = $this->employee();

        $this->actingAs($staff)->get('/customer-requests')->assertOk()
            ->assertSeeInOrder(['Newbie Item', 'Middle Item', 'Oldie Item']);

        $this->actingAs($staff)->get(route('customer-requests.index', ['sort' => 'taken']))->assertOk()
            ->assertSee('Oldest request first')
            ->assertDontSee('Coming up')
            ->assertSeeInOrder(['Oldie Item', 'Middle Item', 'Newbie Item']);

        // Remembered for the session: the tab links carry no sort of their own.
        $this->actingAs($staff)->get('/customer-requests')->assertOk()
            ->assertSeeInOrder(['Oldie Item', 'Middle Item', 'Newbie Item']);

        $this->actingAs($staff)->get(route('customer-requests.index', ['sort' => 'newest']))->assertOk()
            ->assertSeeInOrder(['Newbie Item', 'Middle Item', 'Oldie Item']);

        // Nonsense falls back to due date, and the phone dropdown lists every view.
        $this->actingAs($staff)->get(route('customer-requests.index', ['sort' => 'sideways']))->assertOk()
            ->assertSee('Coming up')
            ->assertSee('shop-reqs-bar__view', false)
            ->assertSee('Put aside (0)');
    }

    public function test_guests_cannot_fetch_the_search_fragment(): void
    {
        $this->get(route('customer-requests.index', ['others' => 1]))->assertForbidden();
    }

    public function test_a_request_records_how_the_customer_wants_to_be_contacted(): void
    {
        $this->actingAs($this->employee())
            ->post(route('customer-requests.store'), [
                'customer_name' => 'Wanda WhatsApp',
                'customer_phone' => '087 123 4567',
                'contact_method' => 'whatsapp',
                'items' => [['description' => 'Rye flour', 'quantity' => 1]],
            ])
            ->assertRedirect(route('customer-requests.index'));

        $request = CustomerRequest::where('customer_name', 'Wanda WhatsApp')->firstOrFail();
        $this->assertSame('whatsapp', $request->contact_method);

        $this->actingAs($this->employee())->get('/customer-requests')->assertOk()
            ->assertSee('Prefers WhatsApp')
            ->assertSee('href="https://wa.me/353871234567"', false);

        // The edit screen can change it, and email brings its address with it.
        $this->actingAs($this->employee())
            ->put(route('customer-requests.update', $request), [
                'customer_name' => 'Wanda WhatsApp',
                'customer_phone' => '',
                'customer_email' => 'wanda@example.com',
                'contact_method' => 'email',
                'items' => [['id' => $request->items->first()->id, 'description' => 'Rye flour', 'quantity' => 1]],
            ])
            ->assertSessionHasNoErrors();

        $request->refresh();
        $this->assertSame('email', $request->contact_method);
        $this->assertSame('mailto:wanda@example.com', $request->contactHref());

        $this->actingAs($this->employee())->get(route('customer-requests.show', $request))->assertOk()
            ->assertSee('Prefers Email')
            ->assertSee('wanda@example.com');
    }

    public function test_the_chosen_contact_method_needs_its_number_or_address(): void
    {
        $base = ['customer_name' => 'No Details', 'items' => [['description' => 'Thing', 'quantity' => 1]]];

        $this->actingAs($this->employee())
            ->post(route('customer-requests.store'), $base + ['contact_method' => 'text'])
            ->assertSessionHasErrors('customer_phone');

        $this->actingAs($this->employee())
            ->post(route('customer-requests.store'), $base + ['contact_method' => 'email', 'customer_phone' => '087 1'])
            ->assertSessionHasErrors('customer_email');

        $this->actingAs($this->employee())
            ->post(route('customer-requests.store'), $base + ['contact_method' => 'pigeon'])
            ->assertSessionHasErrors('contact_method');

        // Not asked is fine, and is what every older request has.
        $this->actingAs($this->employee())
            ->post(route('customer-requests.store'), $base + ['contact_method' => ''])
            ->assertSessionHasNoErrors();
        $this->assertNull(CustomerRequest::where('customer_name', 'No Details')->firstOrFail()->contact_method);
    }

    public function test_contact_links_use_international_numbers_for_whatsapp(): void
    {
        $this->assertSame('353871234567', CustomerRequest::internationalDigits('087 123 4567'));
        $this->assertSame('353871234567', CustomerRequest::internationalDigits('+353 (87) 123-4567'));
        $this->assertSame('447700900123', CustomerRequest::internationalDigits('0044 7700 900123'));

        $text = new CustomerRequest(['customer_phone' => '087 123 4567', 'contact_method' => 'text']);
        $this->assertSame('sms:0871234567', $text->contactHref());

        // No number, no link: the pill still says what they prefer.
        $this->assertNull((new CustomerRequest(['contact_method' => 'whatsapp']))->contactHref());
        $this->assertNull((new CustomerRequest(['customer_phone' => '087 1']))->contactHref());
    }
}
