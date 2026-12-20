<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Till close check: what an admin did about a till close that went wrong. A
 * `fix` row holds every till row it changed, so the fix can be undone; a
 * `checked` row keeps a problem that needs no fix off the list.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('till_close_fixes', function (Blueprint $table) {
            $table->id();
            $table->string('signature')->index();
            $table->string('kind', 20);
            $table->string('action', 20); // fix | checked
            $table->string('pos_host');
            $table->string('title');
            $table->string('detail')->nullable();
            $table->json('changes')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('undone_at')->nullable();
            $table->foreignId('undone_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('till_close_fixes');
    }
};
