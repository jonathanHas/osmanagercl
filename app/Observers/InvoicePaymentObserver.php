<?php

namespace App\Observers;

use App\Models\Invoice;
use App\Services\SupplierPaymentService;

/**
 * Keeps each invoice attached to a supplier payment that agrees with its
 * payment columns, whichever part of the app changed them.
 */
class InvoicePaymentObserver
{
    private const WATCHED = [
        'payment_status',
        'payment_date',
        'payment_method',
        'payment_reference',
        'supplier_id',
        'supplier_payment_id',
    ];

    public function __construct(private SupplierPaymentService $payments) {}

    public function saved(Invoice $invoice): void
    {
        if ($invoice->wasRecentlyCreated || $invoice->wasChanged(self::WATCHED)) {
            // An invoice handed straight to a different payment leaves its old one behind.
            $previousId = $invoice->wasChanged('supplier_payment_id') ? $invoice->getOriginal('supplier_payment_id') : null;

            $this->payments->syncInvoice($invoice);
            $this->payments->prune($previousId);
        }
    }

    public function deleted(Invoice $invoice): void
    {
        $this->payments->prune($invoice->supplier_payment_id);
    }
}
