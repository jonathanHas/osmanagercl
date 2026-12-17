<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

/**
 * The Till section: building a basket and sending it to the till's pinned
 * tickets, and seeing everything on the pinned list. Shop-floor staff do both.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        [
            'name' => 'till.use',
            'display_name' => 'Build a basket and send it to the till',
            'description' => 'Can scan or ring up a basket in OS Manager, send it to the till\'s pinned tickets, and update or remove the tickets they sent',
        ],
        [
            'name' => 'till.pins.view',
            'display_name' => 'See the till\'s pinned tickets',
            'description' => 'Can list every ticket on the till\'s pinned list, with its contents and total',
        ],
    ];

    private const ROLES = ['admin', 'manager', 'employee'];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $definition) {
            $permission = Permission::firstOrCreate(
                ['name' => $definition['name']],
                [
                    'display_name' => $definition['display_name'],
                    'description' => $definition['description'],
                    'module' => 'Till',
                ]
            );

            foreach (Role::whereIn('name', self::ROLES)->get() as $role) {
                $role->permissions()->syncWithoutDetaching([$permission->id]);
            }
        }
    }

    public function down(): void
    {
        foreach (Permission::whereIn('name', array_column(self::PERMISSIONS, 'name'))->get() as $permission) {
            foreach (Role::all() as $role) {
                $role->permissions()->detach($permission->id);
            }

            $permission->delete();
        }
    }
};
