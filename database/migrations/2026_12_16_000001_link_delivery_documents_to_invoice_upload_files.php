<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A docket's invoice PDF is handed to accounts as an invoice upload file
 * (DeliveryInvoiceHandoffService). The document remembers which one, and the
 * upload file remembers the accounts supplier the docket's till supplier maps to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_documents', function (Blueprint $table) {
            $table->foreignId('invoice_upload_file_id')->nullable()->after('parsing_metadata')
                ->constrained('invoice_upload_files')->nullOnDelete();
        });

        Schema::table('invoice_upload_files', function (Blueprint $table) {
            $table->foreignId('accounting_supplier_id')->nullable()->after('supplier_detected')
                ->constrained('accounting_suppliers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('delivery_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('invoice_upload_file_id');
        });

        Schema::table('invoice_upload_files', function (Blueprint $table) {
            $table->dropConstrainedForeignId('accounting_supplier_id');
        });
    }
};
