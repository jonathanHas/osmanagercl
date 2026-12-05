<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Christmas orders: a customer request of type `christmas`, with a collection
 * slot and a payment state, whose lines carry a section (veg, fruit, cheese)
 * and a wider set of units (kg, bag, bunch, euro worth). Every request taken
 * before this is `general`.
 *
 * `christmas_order_favourites` is the short list shown first on the order
 * form. It starts with what last year's orders asked for most; none of the
 * rows is linked to a till product yet, a manager does that once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_requests', function (Blueprint $table) {
            $table->string('type', 16)->default('general')->after('id')->index();
            $table->string('collection_slot', 40)->nullable()->after('wanted_on');
            $table->string('payment_status', 16)->nullable()->after('collection_slot');
        });

        Schema::table('customer_request_items', function (Blueprint $table) {
            $table->string('section', 16)->nullable()->after('customer_request_id');
        });

        Schema::create('christmas_order_favourites', function (Blueprint $table) {
            $table->id();
            $table->string('section', 16);
            $table->string('product_code', 64)->nullable();
            $table->string('name', 255);
            $table->string('default_unit', 8)->default('unit');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['section', 'position']);
        });

        $starter = [
            ['veg', 'Brussels sprouts', 'bag'],
            ['veg', 'Carrots', 'bag'],
            ['veg', 'Parsnips', 'bag'],
            ['veg', 'Potatoes', 'bag'],
            ['veg', 'Red cabbage', 'unit'],
            ['veg', 'Broccoli', 'unit'],
            ['veg', 'Cauliflower', 'unit'],
            ['veg', 'Leeks', 'unit'],
            ['veg', 'Sweet potato', 'unit'],
            ['veg', 'Garlic', 'unit'],
            ['veg', 'Thyme', 'bunch'],
            ['veg', 'Rosemary', 'bunch'],
            ['veg', 'Sage', 'bunch'],
            ['veg', 'Parsley', 'bunch'],
            ['fruit', 'Clementines', 'kg'],
            ['fruit', 'Oranges', 'unit'],
            ['fruit', 'Cooking apples', 'unit'],
            ['fruit', 'Blueberries', 'unit'],
            ['cheese', 'Mossfield Farmhouse', 'kg'],
            ['cheese', 'Mossfield Mediterranean', 'kg'],
            ['cheese', 'Mossfield Garlic', 'kg'],
            ['cheese', 'Mossfield Mature', 'kg'],
            ['cheese', 'Mossfield Cumin', 'kg'],
            ['cheese', 'Brie', 'kg'],
            ['cheese', 'Goats log', 'kg'],
        ];

        $now = now();

        DB::table('christmas_order_favourites')->insert(array_map(
            fn (array $row, int $position) => [
                'section' => $row[0],
                'name' => $row[1],
                'default_unit' => $row[2],
                'position' => $position,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            $starter,
            array_keys($starter)
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('christmas_order_favourites');

        Schema::table('customer_request_items', function (Blueprint $table) {
            $table->dropColumn('section');
        });

        Schema::table('customer_requests', function (Blueprint $table) {
            $table->dropIndex(['type']);
            $table->dropColumn(['type', 'collection_slot', 'payment_status']);
        });
    }
};
