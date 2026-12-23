<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hand-made groups of fruit and veg products (e.g. "Apples"), so the F&V order
 * review can show one total for the group under its products. A product is in
 * at most one group.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fruit_veg_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });

        Schema::create('fruit_veg_group_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fruit_veg_group_id')->constrained('fruit_veg_groups')->cascadeOnDelete();
            // POS PRODUCTS.ID
            $table->string('product_id', 36)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fruit_veg_group_products');
        Schema::dropIfExists('fruit_veg_groups');
    }
};
