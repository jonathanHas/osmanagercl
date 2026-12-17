<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tickets taken off the till's pinned list and kept here, so they can be put
 * back exactly as they were. The row is the till's own, byte for byte.
 */
return new class extends Migration
{
    private const PERMISSION = 'till.pins.store';

    private const ROLES = ['admin', 'manager', 'employee'];

    public function up(): void
    {
        Schema::create('till_stored_tickets', function (Blueprint $table) {
            $table->id();
            // The till's own SHAREDTICKETS row: ID, NAME, APPUSER, PICKUPID and CONTENT.
            $table->string('ticket_id');
            $table->string('name');
            $table->string('app_user')->nullable();
            $table->integer('pickup_id')->default(0);
            // Base64 of the Java-serialised ticket, so no column type can cut or alter it.
            $table->longText('content')->nullable();
            $table->string('content_hash', 64);
            // What the ticket held when it was taken off, for lists; null when it could not be read.
            $table->decimal('total', 10, 2)->nullable();
            $table->unsignedInteger('line_count')->nullable();
            $table->dateTime('pinned_at')->nullable();
            $table->foreignId('stored_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('stored_at');
            $table->foreignId('restored_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('restored_at')->nullable();
            $table->timestamps();

            $table->index(['restored_at', 'stored_at']);
            $table->index('ticket_id');
        });

        $permission = Permission::firstOrCreate(
            ['name' => self::PERMISSION],
            [
                'display_name' => 'Take pinned tickets off the till and put them back',
                'description' => 'Can take a ticket pinned at a till off the pinned list, keeping it in OS Manager, and put a kept ticket back on the till',
                'module' => 'Till',
            ]
        );

        foreach (Role::whereIn('name', self::ROLES)->get() as $role) {
            $role->permissions()->syncWithoutDetaching([$permission->id]);
        }
    }

    public function down(): void
    {
        if ($permission = Permission::where('name', self::PERMISSION)->first()) {
            foreach (Role::all() as $role) {
                $role->permissions()->detach($permission->id);
            }

            $permission->delete();
        }

        Schema::dropIfExists('till_stored_tickets');
    }
};
