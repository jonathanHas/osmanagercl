<x-admin-layout>
    <x-slot name="header">
        <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-2">
            <div>
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                    Order Review – {{ $order->supplier->Supplier ?? 'Supplier' }}
                </h2>
                <p class="text-sm text-gray-600 mt-1">
                    Delivery: {{ optional($order->order_date)->format('l, F j, Y') ?? 'TBC' }}
                    • Created by {{ $order->user->name ?? 'System' }}
                    • Status: <span class="font-semibold">{{ ucfirst($order->status) }}</span>
                </p>
                @if($order->notes)
                    <p class="text-sm text-gray-500 mt-1">{{ $order->notes }}</p>
                @endif
            </div>
            <div class="flex flex-wrap gap-2 justify-end">
                <x-christmas-sales-toggle :urls="[route('orders.christmas-sales', $order)]" :range-urls="[route('orders.range-sales', $order)]" class="rounded-lg font-medium" />
                <a href="{{ route('orders.layout-a2', $order) }}" class="inline-flex items-center gap-2 px-4 py-2 border border-gray-300 text-gray-700 hover:bg-gray-50 rounded-lg font-medium text-sm transition">
                    Layout A2
                </a>
                <a href="{{ route('orders.layout-a2-dense', $order) }}" class="inline-flex items-center gap-2 px-4 py-2 border border-gray-300 text-gray-700 hover:bg-gray-50 rounded-lg font-medium text-sm transition">
                    Layout A2 Dense
                </a>
                <a href="{{ route('orders.grid-view', $order) }}" class="inline-flex items-center gap-2 px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg font-medium text-sm transition">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 5a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1H5a1 1 0 01-1-1V5zM14 5a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1h-4a1 1 0 01-1-1V5zM4 15a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1H5a1 1 0 01-1-1v-4zM14 15a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1h-4a1 1 0 01-1-1v-4z" />
                    </svg>
                    Grid View
                </a>
            </div>
        </div>
    </x-slot>

    @php
        $coverageDays = $order->coverage_days ?? null;
        $coverageWeeks = $coverageDays ? $coverageDays / 7 : null;
        $coverageEnds = optional($order->coverage_ends_on)?->format('l, F j, Y');
        $salesHistoryWeeks = $order->sales_history_weeks ?? 8;
        $reviewCount = $order->items->where('review_priority', 'review')->count();
        $standardCount = $order->items->where('review_priority', 'standard')->count();
        $safeCount = $order->items->where('review_priority', 'safe')->count();
        $displayItems = $order->items;
        $primaryActions = [];
        if ($order->isEditable()) {
            $primaryActions[] = '<form method="POST" action="'.route('orders.auto-approve-safe', $order).'" class="inline-block">'
                .csrf_field()
                .'<button type="submit" class="px-4 py-2 bg-green-600 hover:bg-green-700 text-white rounded-lg font-medium">Auto-Approve Safe</button>'
                .'</form>';
            $primaryActions[] = '<form method="POST" action="'.route('orders.complete', $order).'" class="inline-block">'
                .csrf_field()
                .'<button type="submit" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg font-medium">Complete Order</button>'
                .'</form>';
        }
        $primaryActions[] = '<a href="'.route('orders.export', $order).'" class="px-4 py-2 bg-gray-600 hover:bg-gray-700 text-white rounded-lg font-medium">Export CSV</a>';

        // Pallet space only applies to Udea, who are the only supplier publishing the data.
        $udeaSupplierIds = array_map('strval', config('suppliers.external_links.udea.supplier_ids', [5, 44, 85]));
        $isUdeaOrder = in_array((string) $order->supplier_id, $udeaSupplierIds, true);

        $palletCoverage = ['withData' => 0, 'total' => 0];
        if ($isUdeaOrder) {
            $orderCodes = $order->items->map(function ($item) {
                $ctx = $item->context_data ?? [];

                return $ctx['supplier_code'] ?? optional(optional($item->product)->supplierLink)->SupplierCode;
            })->filter()->map(fn ($c) => trim((string) $c))->unique();

            $palletCoverage = [
                'total' => $orderCodes->count(),
                'withData' => $orderCodes->isEmpty() ? 0 : \App\Models\UdeaProductCard::whereIn('supplier_code', $orderCodes->all())
                    ->whereNotNull('pallet_sve')
                    ->whereNotNull('pallet_unit_volume')
                    ->count(),
            ];
        }
    @endphp

    <div class="py-6">
        <div class="max-w-none mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @include('orders.partials.incoming-deliveries-note')

            @if(session('success'))
                <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
                    {{ session('success') }}
                </div>
            @endif

            @if(session('error'))
                <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    {{ session('error') }}
                </div>
            @endif

            @if($isUdeaOrder)
                <x-udea-pallet-summary :coverage="$palletCoverage" />
            @endif

            <!-- Summary Cards -->
            <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
                <div class="bg-white shadow-sm rounded-lg p-4">
                    <div class="text-sm font-medium text-gray-500">Total Items</div>
                    <div class="mt-1 text-2xl font-semibold text-gray-900">{{ $statistics['total_items'] }}</div>
                </div>
                <div class="bg-red-50 shadow-sm rounded-lg p-4">
                    <div class="text-sm font-medium text-red-600">Requires Review</div>
                    <div class="mt-1 text-2xl font-semibold text-red-700">{{ $reviewCount }}</div>
                </div>
                <div class="bg-yellow-50 shadow-sm rounded-lg p-4">
                    <div class="text-sm font-medium text-yellow-600">Standard</div>
                    <div class="mt-1 text-2xl font-semibold text-yellow-700">{{ $standardCount }}</div>
                </div>
                <div class="bg-green-50 shadow-sm rounded-lg p-4">
                    <div class="text-sm font-medium text-green-600">Safe Items</div>
                    <div class="mt-1 text-2xl font-semibold text-green-700">{{ $safeCount }}</div>
                </div>
                <div class="bg-blue-50 shadow-sm rounded-lg p-4 md:col-span-2">
                    <div class="text-sm font-medium text-blue-600">Coverage Window</div>
                    <div class="mt-1 text-base text-blue-900">
                        {{ $coverageEnds ? "Through {$coverageEnds}" : 'Not specified' }}
                        @if($coverageWeeks)
                            • {{ number_format($coverageWeeks, 1) }} weeks target
                        @endif
                    </div>
                    <div class="text-xs text-blue-700 mt-1">
                        Sales history window: {{ $salesHistoryWeeks }} weeks
                    </div>
                </div>
                <div class="bg-gray-50 shadow-sm rounded-lg p-4 md:col-span-2">
                    <div class="text-sm font-medium text-gray-600">Order Value</div>
                    <div class="mt-1 text-2xl font-semibold text-gray-900">€{{ number_format($order->total_value, 2) }}</div>
                    <div class="text-xs text-gray-500 mt-1">
                        Average per item: €{{ number_format($statistics['avg_item_value'], 2) }}
                    </div>
                </div>
            </div>

            @include('orders.partials.review-table', [
                'orderSession' => $order,
                'displayItems' => $displayItems,
                'backLink' => route('orders.index'),
                'primaryActions' => $primaryActions,
                'categoryGroups' => $categoryGroups,
                'isUdeaOrder' => $isUdeaOrder,
            ])
        </div>
    </div>
</x-admin-layout>
