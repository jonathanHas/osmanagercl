<x-admin-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center gap-4">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                Supplier Payments
            </h2>
            @if($payments->isNotEmpty())
                <a href="{{ route('suppliers.payments.export', ['start_date' => $startDate, 'end_date' => $endDate, 'supplier_id' => $supplierId, 'sort' => $sort]) }}"
                   class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded-lg text-sm font-medium">
                    <i class="fas fa-download mr-2"></i>Export CSV
                </a>
            @endif
        </div>
    </x-slot>

    <div class="py-6">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <!-- Filters -->
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg mb-6">
                <div class="p-6">
                    <form method="GET" action="{{ route('suppliers.payments') }}" class="flex flex-wrap items-end gap-4">
                        <div class="flex-1 min-w-[200px] max-w-xs">
                            <label for="supplier_id" class="block text-sm font-medium text-gray-700 mb-1">Supplier</label>
                            <select id="supplier_id" name="supplier_id"
                                    class="block w-full border-gray-300 rounded-md shadow-sm focus:ring-blue-500 focus:border-blue-500">
                                <option value="">All suppliers</option>
                                @foreach($suppliers as $option)
                                    <option value="{{ $option->id }}" @selected($supplierId === $option->id)>{{ $option->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="min-w-[140px]">
                            <label for="start_date" class="block text-sm font-medium text-gray-700 mb-1">Paid from</label>
                            <input type="date" id="start_date" name="start_date" value="{{ $startDate }}"
                                   class="block w-full border-gray-300 rounded-md shadow-sm focus:ring-blue-500 focus:border-blue-500">
                        </div>
                        <div class="min-w-[140px]">
                            <label for="end_date" class="block text-sm font-medium text-gray-700 mb-1">Paid to</label>
                            <input type="date" id="end_date" name="end_date" value="{{ $endDate }}"
                                   class="block w-full border-gray-300 rounded-md shadow-sm focus:ring-blue-500 focus:border-blue-500">
                        </div>
                        <div class="min-w-[160px]">
                            <label for="sort" class="block text-sm font-medium text-gray-700 mb-1">Sort by</label>
                            <select id="sort" name="sort"
                                    class="block w-full border-gray-300 rounded-md shadow-sm focus:ring-blue-500 focus:border-blue-500">
                                <option value="date_desc" @selected($sort === 'date_desc')>Date (newest)</option>
                                <option value="date_asc" @selected($sort === 'date_asc')>Date (oldest)</option>
                                <option value="supplier_asc" @selected($sort === 'supplier_asc')>Supplier (A-Z)</option>
                                <option value="supplier_desc" @selected($sort === 'supplier_desc')>Supplier (Z-A)</option>
                            </select>
                        </div>
                        <button type="submit"
                                class="bg-blue-600 hover:bg-blue-700 text-white px-6 py-2 rounded-md text-sm font-medium">
                            Show payments
                        </button>
                    </form>
                </div>
            </div>

            <!-- Summary -->
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg mb-6">
                <div class="p-6">
                    <h3 class="text-lg font-medium text-gray-900 mb-4">
                        {{ $supplier ? $supplier->name : 'All suppliers' }},
                        {{ Carbon\Carbon::parse($startDate)->format('j M Y') }} to {{ Carbon\Carbon::parse($endDate)->format('j M Y') }}
                    </h3>
                    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
                        <div class="bg-green-50 p-4 rounded-lg">
                            <div class="text-2xl font-bold text-green-700">&euro;{{ number_format($totalPaid, 2) }}</div>
                            <div class="text-sm text-gray-600">Total paid</div>
                        </div>
                        <div class="bg-blue-50 p-4 rounded-lg">
                            <div class="text-2xl font-bold text-blue-700">{{ number_format($payments->count()) }}</div>
                            <div class="text-sm text-gray-600">{{ Str::plural('Payment', $payments->count()) }}</div>
                        </div>
                        <div class="bg-gray-50 p-4 rounded-lg">
                            <div class="text-2xl font-bold text-gray-700">{{ number_format($invoiceCount) }}</div>
                            <div class="text-sm text-gray-600">{{ Str::plural('Invoice', $invoiceCount) }} paid</div>
                        </div>
                        <div class="bg-gray-50 p-4 rounded-lg text-sm text-gray-700">
                            @forelse($methodTotals as $method => $total)
                                <div class="flex justify-between">
                                    <span>{{ $method }}</span>
                                    <span class="font-medium">&euro;{{ number_format($total, 2) }}</span>
                                </div>
                            @empty
                                <span class="text-gray-500">No payments</span>
                            @endforelse
                        </div>
                    </div>
                </div>
            </div>

            <!-- Payments -->
            @forelse($payments as $payment)
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg mb-4">
                    <div class="px-6 py-4 bg-gray-50 border-b border-gray-200 flex flex-wrap items-center justify-between gap-x-6 gap-y-2">
                        <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1">
                            <span class="text-base font-semibold text-gray-900">{{ $payment->payment_date->format('D j M Y') }}</span>
                            <span class="text-base text-gray-900">{{ $payment->supplier_name }}</span>
                            <span class="text-sm text-gray-600">{{ $payment->method_label }}</span>
                            @if($payment->payment_reference)
                                <span class="text-sm text-gray-600">Ref: <span class="font-mono">{{ $payment->payment_reference }}</span></span>
                            @endif
                        </div>
                        <div class="text-right">
                            <span class="text-lg font-bold text-gray-900">&euro;{{ number_format($payment->total, 2) }}</span>
                            <span class="ml-2 text-sm text-gray-600">{{ $payment->invoices->count() }} {{ Str::plural('invoice', $payment->invoices->count()) }}</span>
                        </div>
                    </div>

                    @if($payment->notes)
                        <div class="px-6 py-3 bg-amber-50 border-b border-amber-200 text-sm text-amber-900">
                            <span class="font-semibold">Note:</span>
                            <span class="whitespace-pre-line">{{ $payment->notes }}</span>
                        </div>
                    @endif

                    <table class="min-w-full">
                        <thead>
                            <tr class="text-left text-xs font-medium text-gray-500 uppercase">
                                <th class="px-6 py-2">Invoice</th>
                                <th class="px-6 py-2">Supplier ref</th>
                                <th class="px-6 py-2">Invoice date</th>
                                <th class="px-6 py-2 text-right">Amount</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach($payment->invoices as $invoice)
                                <tr class="hover:bg-gray-50">
                                    <td class="px-6 py-2 text-sm">
                                        <a href="{{ route('invoices.show', $invoice) }}" class="text-blue-600 hover:text-blue-800 hover:underline">{{ $invoice->invoice_number }}</a>
                                    </td>
                                    <td class="px-6 py-2 text-sm text-gray-600">{{ $invoice->supplier_invoice_reference ?: '' }}</td>
                                    <td class="px-6 py-2 text-sm text-gray-600">{{ $invoice->invoice_date?->format('d/m/Y') }}</td>
                                    <td class="px-6 py-2 text-sm text-gray-900 text-right tabular-nums">&euro;{{ number_format($invoice->total_amount, 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @empty
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                    <div class="p-6 text-center text-gray-500">
                        No payments {{ $supplier ? 'to '.$supplier->name : '' }} in this date range.
                    </div>
                </div>
            @endforelse
        </div>
    </div>
</x-admin-layout>
