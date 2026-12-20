<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Coffee stock: the products the coffee bar takes off the shop's shelves, and
 * each time some were taken. A movement lowers the till stock when it is made
 * and is the record order graphs read as coffee use.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'coffee_stock.use' => [
            'display_name' => 'Note stock taken for the coffee bar',
            'description' => 'Can record products taken from the shop for the coffee bar, undo a record made today, and correct the count of a product on the coffee list',
            // Not baristas: they are kept to the KDS (RolePermissionGrantsTest).
            'roles' => ['admin', 'manager', 'employee'],
        ],
        'coffee_stock.manage' => [
            'display_name' => 'Choose the coffee stock products',
            'description' => 'Can add products to the coffee stock list and take them off it',
            'roles' => ['admin', 'manager'],
        ],
    ];

    public function up(): void
    {
        Schema::create('coffee_stock_products', function (Blueprint $table) {
            $table->id();
            $table->string('product_id')->unique();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('coffee_stock_movements', function (Blueprint $table) {
            $table->id();
            $table->string('product_id');
            $table->string('product_code')->nullable();
            $table->string('product_name');
            $table->decimal('quantity', 10, 3);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('taken_at');
            $table->dateTime('undone_at')->nullable();
            $table->foreignId('undone_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['product_id', 'taken_at']);
            $table->index('taken_at');
        });

        foreach (self::PERMISSIONS as $name => $definition) {
            $permission = Permission::firstOrCreate(
                ['name' => $name],
                [
                    'display_name' => $definition['display_name'],
                    'description' => $definition['description'],
                    'module' => 'Coffee Stock',
                ]
            );

            foreach (Role::whereIn('name', $definition['roles'])->get() as $role) {
                $role->permissions()->syncWithoutDetaching([$permission->id]);
            }
        }
    }

    public function down(): void
    {
        foreach (Permission::whereIn('name', array_keys(self::PERMISSIONS))->get() as $permission) {
            foreach (Role::all() as $role) {
                $role->permissions()->detach($permission->id);
            }

            $permission->delete();
        }

        Schema::dropIfExists('coffee_stock_movements');
        Schema::dropIfExists('coffee_stock_products');
    }
};
