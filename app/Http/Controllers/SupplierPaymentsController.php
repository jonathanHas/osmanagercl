<?php

namespace App\Http\Controllers;

use App\Models\AccountingSupplier;
use App\Services\SupplierPaymentService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SupplierPaymentsController extends Controller
{
    public function __construct(private SupplierPaymentService $payments) {}

    public function index(Request $request)
    {
        $filters = $this->filters($request);

        $payments = $this->payments->list($filters['from'], $filters['to'], $filters['supplier_id'], $filters['sort']);

        return view('suppliers.payments', [
            'payments' => $payments,
            'suppliers' => $this->payments->suppliersWithPayments(),
            'supplier' => $filters['supplier'],
            'supplierId' => $filters['supplier_id'],
            'startDate' => $filters['from']->toDateString(),
            'endDate' => $filters['to']->toDateString(),
            'sort' => $filters['sort'],
            'totalPaid' => $payments->sum->total,
            'invoiceCount' => $payments->sum(fn ($payment) => $payment->invoices->count()),
            'methodTotals' => $payments->groupBy->method_label->map(fn ($group) => $group->sum->total)->sortDesc(),
        ]);
    }

    /**
     * One row per invoice, with its payment's details repeated on each row, so
     * a supplier can tick payments off against their own ledger.
     */
    public function exportCsv(Request $request)
    {
        $filters = $this->filters($request);

        $payments = $this->payments->list($filters['from'], $filters['to'], $filters['supplier_id'], $filters['sort']);

        $filename = 'supplier-payments-'
            .($filters['supplier'] ? Str::slug($filters['supplier']->name).'-' : '')
            .$filters['from']->toDateString().'-to-'.$filters['to']->toDateString().'.csv';

        return response()->streamDownload(function () use ($payments) {
            $file = fopen('php://output', 'w');

            // Byte order mark, so Excel reads the euro sign and accents correctly.
            fwrite($file, "\xEF\xBB\xBF");

            fputcsv($file, [
                'Payment Date', 'Supplier', 'Payment Method', 'Payment Reference', 'Payment Total',
                'Invoice Number', 'Supplier Invoice Ref', 'Invoice Date', 'Invoice Amount', 'Payment Notes',
            ]);

            foreach ($payments as $payment) {
                foreach ($payment->invoices as $invoice) {
                    fputcsv($file, [
                        $payment->payment_date->format('d/m/Y'),
                        $payment->supplier_name,
                        $payment->payment_method ? $payment->method_label : '',
                        $payment->payment_reference ?? '',
                        number_format($payment->total, 2, '.', ''),
                        $invoice->invoice_number,
                        $invoice->supplier_invoice_reference ?? '',
                        $invoice->invoice_date?->format('d/m/Y') ?? '',
                        number_format((float) $invoice->total_amount, 2, '.', ''),
                        $payment->notes ?? '',
                    ]);
                }
            }

            fclose($file);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @return array{from: Carbon, to: Carbon, supplier_id: ?int, supplier: ?AccountingSupplier, sort: string}
     */
    private function filters(Request $request): array
    {
        $validated = $request->validate([
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'supplier_id' => 'nullable|integer',
            'sort' => 'nullable|in:date_desc,date_asc,supplier_asc,supplier_desc',
        ]);

        // Default: last month and this month so far.
        $from = isset($validated['start_date']) ? Carbon::parse($validated['start_date']) : now()->subMonthNoOverflow()->startOfMonth();
        $to = isset($validated['end_date']) ? Carbon::parse($validated['end_date']) : now();

        $supplier = isset($validated['supplier_id']) ? AccountingSupplier::find($validated['supplier_id']) : null;

        return [
            'from' => $from->startOfDay(),
            'to' => $to->endOfDay(),
            'supplier_id' => $supplier?->id,
            'supplier' => $supplier,
            'sort' => $validated['sort'] ?? 'date_desc',
        ];
    }
}
