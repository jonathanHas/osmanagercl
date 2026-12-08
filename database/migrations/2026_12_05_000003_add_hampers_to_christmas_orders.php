<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hamper orders: a Christmas order for one or more hampers of the same kind.
 *
 * `hamper_count` marks the order as a hamper order (null on a fruit, veg and
 * cheese order) and says how many to make; `hamper_budget` is what each should
 * come to; `hamper_photo_path` is a picture of the finished hamper, kept as a
 * reference for next year. A line's `unit_price` is the till price (VAT
 * included, per kg or each) when the order was taken, so the contents can be
 * priced against the budget.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_requests', function (Blueprint $table) {
            $table->unsignedSmallInteger('hamper_count')->nullable()->after('payment_status');
            $table->decimal('hamper_budget', 8, 2)->nullable()->after('hamper_count');
            $table->string('hamper_photo_path', 255)->nullable()->after('hamper_budget');
        });

        Schema::table('customer_request_items', function (Blueprint $table) {
            $table->decimal('unit_price', 10, 2)->nullable()->after('unit');
        });
    }

    public function down(): void
    {
        Schema::table('customer_request_items', function (Blueprint $table) {
            $table->dropColumn('unit_price');
        });

        Schema::table('customer_requests', function (Blueprint $table) {
            $table->dropColumn(['hamper_count', 'hamper_budget', 'hamper_photo_path']);
        });
    }
};
