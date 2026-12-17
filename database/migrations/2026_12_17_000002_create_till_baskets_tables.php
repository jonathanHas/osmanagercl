<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Till section: a basket built in OS Manager (scanned on a phone, or rung
 * up on the till-style screen) and sent to the till's pinned tickets.
 *
 * A ticket on the till (`till_pins`) used to belong to a hamper order or a
 * sample hamper only. It now belongs to one of those or to a basket, so
 * `customer_request_id` becomes optional and `till_basket_id` joins it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('till_baskets', function (Blueprint $table) {
            $table->id();
            // "Scan 14": counted per day, so staff and the customer have a short number to say.
            $table->date('day');
            $table->unsignedInteger('day_number');
            // Who it is for, when somebody typed it. Optional.
            $table->string('label', 80)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('abandoned_at')->nullable();
            $table->timestamps();

            $table->unique(['day', 'day_number']);
        });

        Schema::create('till_basket_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('till_basket_id')->constrained('till_baskets')->cascadeOnDelete();
            // The till product (PRODUCTS.CODE). Null on a barcode nothing was found for.
            $table->string('product_code')->nullable();
            // The name when it was added, for the screen; the ticket takes the till's own.
            $table->string('name');
            // A count, or a weight in kg when `by_weight`.
            $table->decimal('quantity', 10, 3);
            $table->boolean('by_weight')->default(false);
            // The barcode that was scanned and matched nothing.
            $table->string('unknown_barcode')->nullable();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('till_pins', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_request_id')->nullable()->change();
            $table->foreignId('till_basket_id')->nullable()->after('customer_request_id')
                ->constrained('till_baskets')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('till_pins', function (Blueprint $table) {
            $table->dropConstrainedForeignId('till_basket_id');
        });

        Schema::dropIfExists('till_basket_lines');
        Schema::dropIfExists('till_baskets');
    }
};
