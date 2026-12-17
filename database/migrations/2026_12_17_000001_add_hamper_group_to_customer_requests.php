<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One customer's hampers that differ from each other: each is its own hamper
 * order (contents, photo, collection, payment, till ticket), and
 * `hamper_group_id` ties them together. It holds the id of the first hamper of
 * the set, on every member including that first one; null on an order that
 * stands alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('hamper_group_id')->nullable()->after('hamper_photo_path')->index();
        });
    }

    public function down(): void
    {
        Schema::table('customer_requests', function (Blueprint $table) {
            $table->dropIndex(['hamper_group_id']);
            $table->dropColumn('hamper_group_id');
        });
    }
};
