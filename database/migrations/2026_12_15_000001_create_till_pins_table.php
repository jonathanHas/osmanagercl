<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tickets this app has put on the till's pinned list (POS SHAREDTICKETS), one
 * row per push. `uuid` is the SHAREDTICKETS.ID and is also carried by every
 * line of the ticket (`osm.pin`), which is how the sale is found afterwards.
 * Only rows listed here are ever updated or deleted on the till.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('till_pins', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('customer_request_id')->constrained('customer_requests')->cascadeOnDelete();
            $table->string('name');
            $table->json('lines');
            $table->decimal('total', 10, 2)->default(0);
            $table->string('content_hash', 40);
            $table->foreignId('pushed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('pushed_at');
            $table->timestamp('removed_at')->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sold_at')->nullable();
            $table->string('receipt_id')->nullable();
            $table->unsignedInteger('ticket_number')->nullable();
            $table->string('payment', 60)->nullable();
            $table->decimal('sold_total', 10, 2)->nullable();
            $table->timestamps();

            $table->index(['sold_at', 'removed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('till_pins');
    }
};
