<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How the customer would like to hear that their item is in: email, WhatsApp
 * or text. Null means they were not asked (every request taken before this).
 * Email needs an address, which the request did not hold until now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_requests', function (Blueprint $table) {
            $table->string('customer_email', 160)->nullable()->after('customer_phone');
            $table->string('contact_method', 16)->nullable()->after('customer_email');
        });
    }

    public function down(): void
    {
        Schema::table('customer_requests', function (Blueprint $table) {
            $table->dropColumn(['customer_email', 'contact_method']);
        });
    }
};
