<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

/**
 * Baristas are the people who take the milk, so they note it themselves.
 * `coffee_stock.use` only: choosing the list stays with managers.
 */
return new class extends Migration
{
    public function up(): void
    {
        $permission = Permission::where('name', 'coffee_stock.use')->first();
        $barista = Role::where('name', 'barista')->first();

        if ($permission && $barista) {
            $barista->permissions()->syncWithoutDetaching([$permission->id]);
        }
    }

    public function down(): void
    {
        $permission = Permission::where('name', 'coffee_stock.use')->first();
        $barista = Role::where('name', 'barista')->first();

        if ($permission && $barista) {
            $barista->permissions()->detach($permission->id);
        }
    }
};
