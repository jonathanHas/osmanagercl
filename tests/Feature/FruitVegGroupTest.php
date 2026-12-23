<?php

namespace Tests\Feature;

use App\Models\FruitVegGroup;
use App\Models\FruitVegGroupProduct;
use App\Models\User;
use App\Services\FruitVegGroupService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesDepositPosTables;
use Tests\TestCase;

/**
 * Hand-made product groups on the F&V order review ("Apples"): a product is in at
 * most one group, and a group with nothing in it is deleted.
 */
class FruitVegGroupTest extends TestCase
{
    use CreatesDepositPosTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->createDepositPosTables();
        $this->posProduct('100', 'Apples Gala', ['ID' => 'P1', 'CATEGORY' => 'SUB1']);
        $this->posProduct('101', 'Apples Elstar', ['ID' => 'P2', 'CATEGORY' => 'SUB1']);
        $this->posProduct('200', 'Pears Conference', ['ID' => 'P3', 'CATEGORY' => 'SUB1']);
    }

    private function service(): FruitVegGroupService
    {
        return app(FruitVegGroupService::class);
    }

    public function test_assign_creates_a_group_and_reuses_it_by_name(): void
    {
        $this->service()->assign('Apples', ['P1']);
        $this->service()->assign(' Apples ', ['P2']);

        $this->assertSame(1, FruitVegGroup::count());
        $groupId = FruitVegGroup::first()->id;
        $this->assertSame(
            ['P1' => ['id' => $groupId, 'name' => 'Apples'], 'P2' => ['id' => $groupId, 'name' => 'Apples']],
            $this->service()->forProducts(['P1', 'P2', 'P3'])
        );
    }

    public function test_a_product_moves_between_groups_and_the_emptied_group_goes(): void
    {
        $this->service()->assign('Apples', ['P1', 'P2']);
        $this->service()->assign('Pears', ['P3']);

        $this->service()->assign('Apples', ['P3']);

        $this->assertSame(['Apples'], FruitVegGroup::pluck('name')->all());
        $this->assertSame(3, FruitVegGroupProduct::count());
        $this->assertSame('Apples', $this->service()->forProducts(['P3'])['P3']['name']);
    }

    public function test_remove_takes_products_out_and_deletes_an_empty_group(): void
    {
        $this->service()->assign('Apples', ['P1', 'P2']);

        $this->service()->remove(['P1']);
        $this->assertSame(['P2'], array_keys($this->service()->all()));

        $this->service()->remove(['P2']);
        $this->assertSame(0, FruitVegGroup::count());
    }

    public function test_the_page_can_group_rename_and_ungroup(): void
    {
        $this->actingAs(User::factory()->withRole('manager')->create());

        $this->postJson(route('fruit-veg.orders.groups.store'), ['name' => 'Apples', 'product_ids' => ['P1', 'P2']])
            ->assertOk()
            ->assertJsonPath('groups.P1.name', 'Apples')
            ->assertJsonPath('groups.P2.name', 'Apples');

        $group = FruitVegGroup::firstOrFail();

        $this->patchJson(route('fruit-veg.orders.groups.update', $group), ['name' => 'Eating apples'])
            ->assertOk()
            ->assertJsonPath('groups.P1.name', 'Eating apples');

        $this->postJson(route('fruit-veg.orders.groups.remove'), ['product_ids' => ['P2']])
            ->assertOk()
            ->assertJsonMissingPath('groups.P2');

        $this->deleteJson(route('fruit-veg.orders.groups.destroy', $group))
            ->assertOk()
            ->assertExactJson(['groups' => []]);
        $this->assertSame(0, FruitVegGroup::count());
        $this->assertSame(0, FruitVegGroupProduct::count());
    }

    public function test_a_group_cannot_take_another_groups_name_or_an_unknown_product(): void
    {
        $this->actingAs(User::factory()->withRole('manager')->create());
        $this->service()->assign('Apples', ['P1']);
        $pears = $this->service()->assign('Pears', ['P3']);

        $this->patchJson(route('fruit-veg.orders.groups.update', $pears), ['name' => 'Apples'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->postJson(route('fruit-veg.orders.groups.store'), ['name' => 'Apples', 'product_ids' => ['nope']])
            ->assertStatus(422);
    }

    public function test_staff_without_orders_manage_cannot_edit_groups(): void
    {
        $this->actingAs(User::factory()->withRole('employee')->create());

        $this->postJson(route('fruit-veg.orders.groups.store'), ['name' => 'Apples', 'product_ids' => ['P1']])
            ->assertForbidden();
        $this->assertSame(0, FruitVegGroup::count());
    }
}
