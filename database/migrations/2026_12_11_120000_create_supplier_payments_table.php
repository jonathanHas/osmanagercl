<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A supplier payment is one payment to one supplier, covering one or more
     * invoices. Until now a payment only existed as four columns repeated on
     * each invoice it paid, so there was nowhere to keep a note about the
     * payment itself and no reliable way to say which invoices went together.
     */
    public function up(): void
    {
        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->string('supplier_name', 255);
            $table->date('payment_date');
            $table->string('payment_method', 50)->nullable();
            $table->string('payment_reference', 100)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign('supplier_id')->references('id')->on('accounting_suppliers');
            $table->index(['payment_date', 'supplier_id']);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('supplier_payment_id')->nullable()->after('payment_reference')
                ->constrained('supplier_payments')->nullOnDelete();
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_payment_id');
        });

        Schema::dropIfExists('supplier_payments');
    }

    /**
     * Build payments for the invoices already marked paid. Invoices of one
     * supplier that share a payment date, method and reference were paid
     * together as far as the old columns can tell, so they become one payment.
     *
     * Paid invoices with no payment date (old OSAccounts imports) are left
     * alone: there is nothing to say when or with what they were paid.
     */
    private function backfill(): void
    {
        $groups = [];

        DB::table('invoices')
            ->where('payment_status', 'paid')
            ->whereNotNull('payment_date')
            ->orderBy('id')
            ->select('id', 'supplier_id', 'supplier_name', 'payment_date', 'payment_method', 'payment_reference', 'notes', 'updated_by')
            ->chunk(1000, function ($invoices) use (&$groups) {
                foreach ($invoices as $invoice) {
                    $date = substr((string) $invoice->payment_date, 0, 10);
                    $supplierKey = $invoice->supplier_id !== null ? 'id:'.$invoice->supplier_id : 'name:'.$invoice->supplier_name;
                    $key = implode('|', [$supplierKey, $date, (string) $invoice->payment_method, (string) $invoice->payment_reference]);

                    $groups[$key] ??= [
                        'supplier_id' => $invoice->supplier_id,
                        'supplier_name' => $invoice->supplier_name,
                        'payment_date' => $date,
                        'payment_method' => $invoice->payment_method ?: null,
                        'payment_reference' => $invoice->payment_reference ?: null,
                        'created_by' => $invoice->updated_by,
                        'notes' => [],
                        'invoice_ids' => [],
                    ];

                    $groups[$key]['invoice_ids'][] = $invoice->id;

                    // The note typed when marking invoices paid was appended to each
                    // invoice's own notes as "[dd/mm/yyyy hh:mm] text". Those lines
                    // are the only record of a payment note, so lift them out.
                    if ($invoice->notes && preg_match_all('/^\[\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}\]\s*(.+)$/mu', $invoice->notes, $matches)) {
                        foreach ($matches[1] as $note) {
                            $groups[$key]['notes'][trim($note)] = true;
                        }
                    }
                }
            });

        $now = now();

        foreach ($groups as $group) {
            $paymentId = DB::table('supplier_payments')->insertGetId([
                'supplier_id' => $group['supplier_id'],
                'supplier_name' => $group['supplier_name'],
                'payment_date' => $group['payment_date'],
                'payment_method' => $group['payment_method'],
                'payment_reference' => $group['payment_reference'],
                'notes' => $group['notes'] ? implode("\n", array_keys($group['notes'])) : null,
                'created_by' => $group['created_by'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach (array_chunk($group['invoice_ids'], 500) as $ids) {
                DB::table('invoices')->whereIn('id', $ids)->update(['supplier_payment_id' => $paymentId]);
            }
        }
    }
};
