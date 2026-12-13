<?php

namespace App\Services;

use App\Models\AccountingSupplier;
use App\Models\Invoice;
use App\Models\SupplierPayment;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one place supplier payments are written.
 *
 * Two ways in:
 *  - record(): someone marks invoices as paid. One payment per supplier, with
 *    the note they typed.
 *  - syncInvoice(): called by InvoicePaymentObserver whenever an invoice's
 *    payment columns change by any other route (bank reconciliation, the
 *    OSAccounts sync, mark as unpaid, an edit). Keeps the invoice attached to
 *    a payment that agrees with its own columns, and removes payments left
 *    with no invoices.
 */
class SupplierPaymentService
{
    /**
     * Mark invoices as paid. Invoices already paid are skipped.
     *
     * @param  iterable<Invoice>  $invoices
     * @param  array{payment_date: mixed, payment_method?: ?string, payment_reference?: ?string, notes?: ?string}  $details
     * @return Collection<int, SupplierPayment> the payments created, one per supplier
     */
    public function record(iterable $invoices, array $details, ?int $userId = null): Collection
    {
        $method = ($details['payment_method'] ?? null) ?: null;
        $reference = ($details['payment_reference'] ?? null) ?: null;
        $note = trim((string) ($details['notes'] ?? ''));

        $unpaid = collect($invoices)->filter(fn (Invoice $invoice) => $invoice->payment_status !== 'paid');

        return DB::transaction(function () use ($unpaid, $details, $method, $reference, $note, $userId) {
            return $unpaid
                ->groupBy(fn (Invoice $invoice) => $this->supplierKey($invoice))
                ->map(function (Collection $group) use ($details, $method, $reference, $note, $userId) {
                    $first = $group->first();

                    $payment = SupplierPayment::create([
                        'supplier_id' => $first->supplier_id,
                        'supplier_name' => $first->supplier_name,
                        'payment_date' => $details['payment_date'],
                        'payment_method' => $method,
                        'payment_reference' => $reference,
                        'notes' => $note !== '' ? $note : null,
                        'created_by' => $userId,
                    ]);

                    foreach ($group as $invoice) {
                        $invoice->forceFill([
                            'payment_status' => 'paid',
                            'payment_date' => $details['payment_date'],
                            'payment_method' => $method,
                            'payment_reference' => $reference,
                            'supplier_payment_id' => $payment->id,
                            // The outstanding report shows invoice notes, so the
                            // payment note is kept there too.
                            'notes' => $this->appendNote($invoice->notes, $note),
                            'updated_by' => $userId ?? $invoice->updated_by,
                        ])->save();
                    }

                    return $payment;
                })
                ->values();
        });
    }

    /**
     * Bring an invoice's payment link into line with its payment columns.
     */
    public function syncInvoice(Invoice $invoice): void
    {
        $isPaid = $invoice->payment_status === 'paid' && $invoice->payment_date !== null;
        $currentId = $invoice->supplier_payment_id;
        $current = $currentId ? SupplierPayment::find($currentId) : null;

        if ($isPaid && $current && $this->matches($current, $invoice)) {
            return;
        }

        $newId = $isPaid ? $this->findOrCreateFor($invoice, $current)->id : null;

        if ($newId !== $currentId) {
            $invoice->forceFill(['supplier_payment_id' => $newId])->saveQuietly();
        }

        $this->prune($currentId);
    }

    /**
     * Delete a payment that no longer covers any invoice.
     */
    public function prune(?int $paymentId): void
    {
        if ($paymentId && ! Invoice::where('supplier_payment_id', $paymentId)->exists()) {
            SupplierPayment::whereKey($paymentId)->delete();
        }
    }

    /**
     * Payments in a date range, newest first unless asked otherwise, each with
     * the invoices it covered.
     *
     * @return Collection<int, SupplierPayment>
     */
    public function list(CarbonInterface $from, CarbonInterface $to, ?int $supplierId = null, string $sort = 'date_desc'): Collection
    {
        $query = SupplierPayment::query()
            ->with(['invoices' => fn ($q) => $q->orderBy('invoice_date')->orderBy('invoice_number')])
            ->whereDate('payment_date', '>=', $from->toDateString())
            ->whereDate('payment_date', '<=', $to->toDateString())
            ->when($supplierId, fn ($q) => $q->where('supplier_id', $supplierId));

        match ($sort) {
            'date_asc' => $query->orderBy('payment_date')->orderBy('id'),
            'supplier_asc' => $query->orderBy('supplier_name')->orderByDesc('payment_date')->orderByDesc('id'),
            'supplier_desc' => $query->orderByDesc('supplier_name')->orderByDesc('payment_date')->orderByDesc('id'),
            default => $query->orderByDesc('payment_date')->orderByDesc('id'),
        };

        return $query->get();
    }

    /**
     * Suppliers that have at least one payment, for the filter.
     *
     * @return Collection<int, AccountingSupplier>
     */
    public function suppliersWithPayments(): Collection
    {
        return AccountingSupplier::query()
            ->whereIn('id', SupplierPayment::query()->whereNotNull('supplier_id')->select('supplier_id'))
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    private function findOrCreateFor(Invoice $invoice, ?SupplierPayment $previous): SupplierPayment
    {
        $existing = SupplierPayment::query()
            ->when(
                $invoice->supplier_id !== null,
                fn ($q) => $q->where('supplier_id', $invoice->supplier_id),
                fn ($q) => $q->whereNull('supplier_id')->where('supplier_name', $invoice->supplier_name)
            )
            ->whereDate('payment_date', $invoice->payment_date->toDateString())
            ->where(fn ($q) => $invoice->payment_method
                ? $q->where('payment_method', $invoice->payment_method)
                : $q->whereNull('payment_method'))
            ->where(fn ($q) => $invoice->payment_reference
                ? $q->where('payment_reference', $invoice->payment_reference)
                : $q->whereNull('payment_reference'))
            ->when($previous, fn ($q) => $q->whereKeyNot($previous->id))
            ->orderBy('id')
            ->first();

        // An invoice moved off a payment by an edit (say a corrected date)
        // takes that payment's note with it rather than losing it.
        return $existing ?? SupplierPayment::create([
            'supplier_id' => $invoice->supplier_id,
            'supplier_name' => $invoice->supplier_name,
            'payment_date' => $invoice->payment_date,
            'payment_method' => $invoice->payment_method ?: null,
            'payment_reference' => $invoice->payment_reference ?: null,
            'notes' => $previous?->notes,
            'created_by' => $previous?->created_by ?? $invoice->updated_by,
        ]);
    }

    private function matches(SupplierPayment $payment, Invoice $invoice): bool
    {
        $sameSupplier = $invoice->supplier_id !== null
            ? (int) $payment->supplier_id === (int) $invoice->supplier_id
            : $payment->supplier_id === null && $payment->supplier_name === $invoice->supplier_name;

        return $sameSupplier
            && $payment->payment_date->toDateString() === $invoice->payment_date->toDateString()
            && (string) $payment->payment_method === (string) $invoice->payment_method
            && (string) $payment->payment_reference === (string) $invoice->payment_reference;
    }

    private function supplierKey(Invoice $invoice): string
    {
        return $invoice->supplier_id !== null ? 'id:'.$invoice->supplier_id : 'name:'.$invoice->supplier_name;
    }

    private function appendNote(?string $existing, string $note): ?string
    {
        $existing = trim((string) $existing);

        if ($note === '') {
            return $existing !== '' ? $existing : null;
        }

        if ($existing === '') {
            return $note;
        }

        return $existing."\n[".now()->format('d/m/Y H:i').'] '.$note;
    }
}
