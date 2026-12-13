<x-admin-layout>
    <x-slot name="header">
        <div class="flex items-center justify-between w-full">
            <div>
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                    Sales Review
                </h2>
                <p class="text-sm text-gray-500 mt-1">
                    Last updated: {{ $lastUpdated->format('H:i:s') }}
                </p>
            </div>
            <div class="flex items-center space-x-2">
                {{-- Date Navigation --}}
                <a href="{{ route('management.sales-review.index', [
                    'start_date' => $startDate->copy()->subDays($periodDays)->format('Y-m-d'),
                    'end_date' => $endDate->copy()->subDays($periodDays)->format('Y-m-d')
                ]) }}"
                   class="p-2 text-gray-400 hover:text-gray-600 hover:bg-gray-100 rounded-lg transition-colors"
                   title="Previous Period">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/>
                    </svg>
                </a>

                {{-- Quick Presets --}}
                <div class="flex items-center space-x-1 bg-gray-100 rounded-lg p-1">
                    <a href="{{ route('management.sales-review.index', [
                        'start_date' => now()->subDays(6)->format('Y-m-d'),
                        'end_date' => now()->format('Y-m-d')
                    ]) }}"
                       class="px-3 py-1 text-xs font-medium rounded {{ $periodDays == 7 && $endDate->isToday() ? 'bg-white shadow text-gray-900' : 'text-gray-600 hover:text-gray-900' }}">
                        7 Days
                    </a>
                    <a href="{{ route('management.sales-review.index', [
                        'start_date' => now()->startOfWeek()->format('Y-m-d'),
                        'end_date' => now()->format('Y-m-d')
                    ]) }}"
                       class="px-3 py-1 text-xs font-medium rounded {{ $startDate->isSameDay(now()->startOfWeek()) && $endDate->isToday() ? 'bg-white shadow text-gray-900' : 'text-gray-600 hover:text-gray-900' }}">
                        This Week
                    </a>
                    <a href="{{ route('management.sales-review.index', [
                        'start_date' => now()->startOfMonth()->format('Y-m-d'),
                        'end_date' => now()->format('Y-m-d')
                    ]) }}"
                       class="px-3 py-1 text-xs font-medium rounded {{ $startDate->isSameDay(now()->startOfMonth()) && $endDate->isToday() ? 'bg-white shadow text-gray-900' : 'text-gray-600 hover:text-gray-900' }}">
                        This Month
                    </a>
                    <a href="{{ route('management.sales-review.index', [
                        'start_date' => now()->subDays(29)->format('Y-m-d'),
                        'end_date' => now()->format('Y-m-d')
                    ]) }}"
                       class="px-3 py-1 text-xs font-medium rounded {{ $periodDays == 30 && $endDate->isToday() ? 'bg-white shadow text-gray-900' : 'text-gray-600 hover:text-gray-900' }}">
                        30 Days
                    </a>
                </div>

                <a href="{{ route('management.sales-review.index', [
                    'start_date' => $startDate->copy()->addDays($periodDays)->format('Y-m-d'),
                    'end_date' => $endDate->copy()->addDays($periodDays)->format('Y-m-d')
                ]) }}"
                   class="p-2 text-gray-400 hover:text-gray-600 hover:bg-gray-100 rounded-lg transition-colors {{ $endDate->isFuture() ? 'opacity-50 pointer-events-none' : '' }}"
                   title="Next Period">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/>
                    </svg>
                </a>
            </div>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            {{-- Date Range Display --}}
            <div class="mb-6 text-center">
                <span class="text-lg font-medium text-gray-700">
                    {{ $startDate->format('M j, Y') }} - {{ $endDate->format('M j, Y') }}
                </span>
                <span class="text-sm text-gray-500 ml-2">({{ $periodDays }} days)</span>
            </div>

            {{-- KPI Cards --}}
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-4 mb-6">
                {{-- Total Revenue --}}
                <div class="bg-white rounded-lg shadow p-6">
                    <div class="flex items-center justify-between">
                        <h3 class="text-sm font-medium text-gray-500">Total Revenue (ex-VAT)</h3>
                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium {{ $yoyChanges['revenue'] >= 0 ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800' }}">
                            {{ $yoyChanges['revenue'] >= 0 ? '+' : '' }}{{ number_format($yoyChanges['revenue'], 1) }}%
                        </span>
                    </div>
                    <p class="mt-2 text-3xl font-semibold text-gray-900">
                        &euro;{{ number_format($stats['total_revenue'], 2) }}
                    </p>
                    <p class="mt-1 text-sm text-gray-500">
                        vs &euro;{{ number_format($lastYearStats['total_revenue'], 2) }} last year
                    </p>
                    <p class="mt-1 text-xs text-gray-400">
                        Net of VAT, excludes Kitchen/Coffee transfers
                    </p>
                </div>

                {{-- Internal Transfers --}}
                <div class="bg-white rounded-lg shadow p-6">
                    <div class="flex items-center justify-between">
                        <h3 class="text-sm font-medium text-gray-500">Internal Transfers</h3>
                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium {{ $yoyChanges['transfers'] >= 0 ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800' }}">
                            {{ $yoyChanges['transfers'] >= 0 ? '+' : '' }}{{ number_format($yoyChanges['transfers'], 1) }}%
                        </span>
                    </div>
                    <p class="mt-2 text-3xl font-semibold text-gray-900">
                        &euro;{{ number_format($transfers['net'], 2) }}
                    </p>
                    <p class="mt-1 text-sm text-gray-500">
                        @forelse($transfers['by_department'] as $department => $net)
                            {{ $department }} &euro;{{ number_format($net, 2) }}@if(!$loop->last) &middot; @endif
                        @empty
                            No transfers in period
                        @endforelse
                    </p>
                    <p class="mt-1 text-xs text-gray-400">
                        Stock to Kitchen/Coffee &mdash; not customer sales
                    </p>
                </div>

                {{-- Total Units --}}
                <div class="bg-white rounded-lg shadow p-6">
                    <div class="flex items-center justify-between">
                        <h3 class="text-sm font-medium text-gray-500">Total Units</h3>
                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium {{ $yoyChanges['units'] >= 0 ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800' }}">
                            {{ $yoyChanges['units'] >= 0 ? '+' : '' }}{{ number_format($yoyChanges['units'], 1) }}%
                        </span>
                    </div>
                    <p class="mt-2 text-3xl font-semibold text-gray-900">
                        {{ number_format($stats['total_units']) }}
                    </p>
                    <p class="mt-1 text-sm text-gray-500">
                        vs {{ number_format($lastYearStats['total_units']) }} last year
                    </p>
                </div>

                {{-- Transactions --}}
                <div class="bg-white rounded-lg shadow p-6">
                    <div class="flex items-center justify-between">
                        <h3 class="text-sm font-medium text-gray-500">Transactions</h3>
                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium {{ $yoyChanges['transactions'] >= 0 ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800' }}">
                            {{ $yoyChanges['transactions'] >= 0 ? '+' : '' }}{{ number_format($yoyChanges['transactions'], 1) }}%
                        </span>
                    </div>
                    <p class="mt-2 text-3xl font-semibold text-gray-900">
                        {{ number_format($stats['total_transactions']) }}
                    </p>
                    <p class="mt-1 text-sm text-gray-500">
                        vs {{ number_format($lastYearStats['total_transactions']) }} last year
                    </p>
                </div>

                {{-- Avg Transaction --}}
                <div class="bg-white rounded-lg shadow p-6">
                    <div class="flex items-center justify-between">
                        <h3 class="text-sm font-medium text-gray-500">Avg Transaction</h3>
                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium {{ $yoyChanges['avg_transaction'] >= 0 ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800' }}">
                            {{ $yoyChanges['avg_transaction'] >= 0 ? '+' : '' }}{{ number_format($yoyChanges['avg_transaction'], 1) }}%
                        </span>
                    </div>
                    @php
                        $avgTransaction = $stats['total_transactions'] > 0 ? $stats['total_revenue'] / $stats['total_transactions'] : 0;
                        $lastYearAvg = $lastYearStats['total_transactions'] > 0 ? $lastYearStats['total_revenue'] / $lastYearStats['total_transactions'] : 0;
                    @endphp
                    <p class="mt-2 text-3xl font-semibold text-gray-900">
                        &euro;{{ number_format($avgTransaction, 2) }}
                    </p>
                    <p class="mt-1 text-sm text-gray-500">
                        vs &euro;{{ number_format($lastYearAvg, 2) }} last year
                    </p>
                </div>
            </div>

            {{-- Sales Trend Chart --}}
            <div class="bg-white rounded-lg shadow p-6 mb-6">
                <h3 class="text-lg font-medium text-gray-900 mb-4">Daily Sales Trend</h3>
                <div class="flex items-end justify-between h-48 gap-1">
                    @php
                        // Merge current and last year data for comparison
                        $currentData = $salesTrend->keyBy(function($item) {
                            return \Carbon\Carbon::parse($item->sale_date)->format('Y-m-d');
                        });
                        $lastYearData = $lastYearTrend->keyBy(function($item) {
                            return \Carbon\Carbon::parse($item->sale_date)->format('Y-m-d');
                        });

                        $maxRevenue = max(
                            $salesTrend->max('daily_revenue') ?? 1,
                            $lastYearTrend->max('daily_revenue') ?? 1
                        );
                        $maxRevenue = $maxRevenue > 0 ? $maxRevenue : 1;
                    @endphp

                    @for($i = 0; $i < $periodDays; $i++)
                        @php
                            $currentDate = $startDate->copy()->addDays($i);
                            $dateKey = $currentDate->format('Y-m-d');
                            $lastYearDate = $currentDate->copy()->subYear()->format('Y-m-d');

                            $currentRevenue = $currentData->get($dateKey)?->daily_revenue ?? 0;
                            $lastYearRevenue = $lastYearData->get($lastYearDate)?->daily_revenue ?? 0;
                        @endphp
                        <div class="flex-1 flex flex-col items-center group relative">
                            <div class="w-full flex items-end justify-center gap-0.5 h-40">
                                {{-- Last Year Bar (gray) --}}
                                <div class="w-1/3 bg-gray-200 rounded-t transition-all"
                                     style="height: {{ $lastYearRevenue > 0 ? max(4, ($lastYearRevenue / $maxRevenue) * 160) : 4 }}px"
                                     title="Last Year: {{ number_format($lastYearRevenue, 2) }}">
                                </div>
                                {{-- Current Year Bar (blue) --}}
                                <div class="w-1/3 bg-blue-500 rounded-t transition-all"
                                     style="height: {{ $currentRevenue > 0 ? max(4, ($currentRevenue / $maxRevenue) * 160) : 4 }}px"
                                     title="Current: {{ number_format($currentRevenue, 2) }}">
                                </div>
                            </div>
                            <span class="text-xs text-gray-500 mt-1">{{ $currentDate->format('j') }}</span>

                            {{-- Tooltip --}}
                            <div class="absolute bottom-full mb-2 hidden group-hover:block z-10">
                                <div class="bg-gray-900 text-white text-xs rounded py-1 px-2 whitespace-nowrap">
                                    <div>{{ $currentDate->format('M j, Y') }}</div>
                                    <div class="text-blue-300">Current: {{ number_format($currentRevenue, 2) }}</div>
                                    <div class="text-gray-400">Last Year: {{ number_format($lastYearRevenue, 2) }}</div>
                                </div>
                            </div>
                        </div>
                    @endfor
                </div>
                <div class="flex items-center justify-center mt-4 space-x-6 text-sm">
                    <div class="flex items-center">
                        <div class="w-3 h-3 bg-blue-500 rounded mr-2"></div>
                        <span class="text-gray-600">Current Period</span>
                    </div>
                    <div class="flex items-center">
                        <div class="w-3 h-3 bg-gray-200 rounded mr-2"></div>
                        <span class="text-gray-600">Same Period Last Year</span>
                    </div>
                </div>
                {{-- Summary Stats --}}
                <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mt-4 pt-4 border-t border-gray-100">
                    <div class="text-center">
                        <p class="text-sm text-gray-500">Period Total</p>
                        <p class="text-lg font-semibold text-gray-900">&euro;{{ number_format($stats['total_revenue'], 2) }}</p>
                    </div>
                    <div class="text-center">
                        <p class="text-sm text-gray-500">Daily Average</p>
                        <p class="text-lg font-semibold text-gray-900">&euro;{{ number_format($stats['total_revenue'] / max(1, $periodDays), 2) }}</p>
                    </div>
                    <div class="text-center">
                        <p class="text-sm text-gray-500">Last Year Total</p>
                        <p class="text-lg font-semibold text-gray-500">&euro;{{ number_format($lastYearStats['total_revenue'], 2) }}</p>
                    </div>
                    <div class="text-center">
                        <p class="text-sm text-gray-500">Last Year Avg</p>
                        <p class="text-lg font-semibold text-gray-500">&euro;{{ number_format($lastYearStats['total_revenue'] / max(1, $periodDays), 2) }}</p>
                    </div>
                </div>
            </div>

            {{-- Sales by hour: pick days on the calendar, read till takings per hour --}}
            <div class="mb-6" x-data="salesByHour()" x-init="init()">
                <div class="mb-3">
                    <h3 class="text-lg font-medium text-gray-900">Sales by hour</h3>
                    <p class="text-sm text-gray-500">
                        Till takings including VAT: cash, card and on-account sales, less refunds.
                        Kitchen/Coffee transfers, account payments and voucher redemptions are left out.
                    </p>
                </div>

                <div class="flex flex-wrap items-start gap-4">
                    {{-- Calendar --}}
                    <div class="bg-white rounded-lg shadow p-5 w-full sm:w-auto">
                        <div class="flex items-center justify-between mb-2">
                            <button type="button" @click="shiftMonth(-1)" aria-label="Previous month"
                                    class="w-10 h-10 flex items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                            </button>
                            <div class="text-sm font-semibold text-gray-900" x-text="monthLabel"></div>
                            <button type="button" @click="shiftMonth(1)" :disabled="!canGoForward" aria-label="Next month"
                                    class="w-10 h-10 flex items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 disabled:opacity-30 disabled:hover:bg-transparent">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                            </button>
                        </div>
                        <div class="grid grid-cols-7 gap-0.5 text-center text-xs text-gray-500 mb-1">
                            <template x-for="name in ['Mo','Tu','We','Th','Fr','Sa','Su']" :key="name"><div class="w-10" x-text="name"></div></template>
                        </div>
                        <div class="grid grid-cols-7 gap-0.5">
                            <template x-for="cell in cells" :key="cell.key">
                                <button type="button" @click="toggle(cell.date)" :disabled="cell.disabled"
                                        :aria-pressed="cell.date ? isSelected(cell.date).toString() : null"
                                        :aria-label="cell.date"
                                        class="w-10 h-10 rounded-lg text-sm"
                                        :class="{
                                            'invisible': !cell.date,
                                            'bg-blue-700 text-white font-semibold': cell.date && isSelected(cell.date),
                                            'text-gray-900 hover:bg-gray-100': cell.date && !cell.disabled && !isSelected(cell.date),
                                            'text-gray-300': cell.disabled,
                                            'ring-1 ring-inset ring-blue-400': cell.date === today && !isSelected(cell.date)
                                        }"
                                        x-text="cell.day"></button>
                            </template>
                        </div>
                        <div class="mt-3 flex items-center justify-between gap-3">
                            <p class="text-xs text-gray-500">Click days to add or remove them.</p>
                            <button type="button" @click="clear()" x-show="selected.length > 0"
                                    class="text-xs font-medium text-blue-700 hover:text-blue-900 underline">Clear</button>
                        </div>
                        <div class="mt-3 flex flex-wrap gap-1" style="max-width: 18rem">
                            <template x-for="preset in presets" :key="preset.label">
                                <button type="button" @click="select(preset.dates)"
                                        class="px-3 py-1.5 text-xs font-medium rounded bg-gray-100 text-gray-700 hover:bg-gray-200"
                                        x-text="preset.label"></button>
                            </template>
                        </div>
                    </div>

                    {{-- Figures --}}
                    <div class="flex-1 min-w-0 space-y-4" style="flex-basis: 32rem">
                        <div class="bg-white rounded-lg shadow p-5 flex flex-wrap gap-x-10 gap-y-3">
                            <div>
                                <p class="text-sm text-gray-500">Till takings</p>
                                <p class="text-2xl font-semibold text-gray-900" x-text="money(data.total)"></p>
                                <p class="text-xs text-gray-500" x-text="selectionLabel"></p>
                            </div>
                            <div>
                                <p class="text-sm text-gray-500">Average per day</p>
                                <p class="text-2xl font-semibold text-gray-900" x-text="data.average ? money(data.average.total) : '–'"></p>
                                <p class="text-xs text-gray-500" x-text="data.transactions + ' transactions'"></p>
                            </div>
                            <div>
                                <p class="text-sm text-gray-500">Busiest hour</p>
                                <p class="text-2xl font-semibold text-gray-900" x-text="hourRange(data.busiest)"></p>
                                <p class="text-xs text-gray-500" x-text="hourNote(data.busiest)"></p>
                            </div>
                            <div>
                                <p class="text-sm text-gray-500">Quietest hour</p>
                                <p class="text-2xl font-semibold text-gray-900" x-text="hourRange(data.quietest)"></p>
                                <p class="text-xs text-gray-500" x-text="hourNote(data.quietest)"></p>
                            </div>
                        </div>

                        <div class="bg-white rounded-lg shadow p-5 relative">
                            <div x-show="error" x-cloak class="text-sm text-red-700" x-text="error"></div>
                            <div x-show="!error && data.hours.length === 0" x-cloak class="py-8 text-center text-gray-500">
                                <span x-text="loading ? 'Loading…' : (selected.length === 0 ? 'Pick one or more days on the calendar' : 'No till sales on the selected days')"></span>
                            </div>
                            <div x-show="!error && data.hours.length > 0" x-cloak class="overflow-x-auto" :class="loading ? 'opacity-50' : ''">
                                <table class="w-full text-sm" style="min-width: 44rem; border-collapse: separate; border-spacing: 3px">
                                    <thead>
                                        <tr class="text-xs text-gray-500">
                                            <th scope="col" class="text-left font-normal w-24">Day</th>
                                            <template x-for="hour in data.hours" :key="hour">
                                                <th scope="col" class="font-normal text-center" x-text="clock(hour)"></th>
                                            </template>
                                            <th scope="col" class="font-normal text-right w-20">Day total</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="day in data.days" :key="day.date">
                                            <tr>
                                                <th scope="row" class="text-left font-medium text-gray-900 whitespace-nowrap pr-2" x-text="day.label"></th>
                                                <template x-for="(amount, i) in day.amounts" :key="i">
                                                    <td class="h-11 rounded text-center tabular-nums" :style="heat(amount)"
                                                        :title="day.label + ', ' + clock(data.hours[i]) + ': ' + money(amount, 2)"
                                                        x-text="Math.round(amount)"></td>
                                                </template>
                                                <td class="text-right font-semibold text-gray-900 tabular-nums whitespace-nowrap pl-2" x-text="money(day.total)"></td>
                                            </tr>
                                        </template>
                                    </tbody>
                                    <tfoot x-show="data.days.length > 1 && data.average">
                                        <tr><td :colspan="data.hours.length + 2" class="h-2"></td></tr>
                                        <tr>
                                            <th scope="row" class="text-left font-bold text-gray-900 pr-2">Average</th>
                                            <template x-for="(amount, i) in (data.average ? data.average.amounts : [])" :key="i">
                                                <td class="h-11 rounded text-center tabular-nums" :style="heat(amount)"
                                                    :title="'Average, ' + clock(data.hours[i]) + ': ' + money(amount, 2)"
                                                    x-text="Math.round(amount)"></td>
                                            </template>
                                            <td class="text-right font-semibold text-gray-900 tabular-nums whitespace-nowrap pl-2" x-text="data.average ? money(data.average.total) : ''"></td>
                                        </tr>
                                    </tfoot>
                                </table>
                                <div class="flex items-center gap-2 mt-3 text-xs text-gray-500">
                                    <span>&euro;0</span>
                                    <span class="inline-block h-2.5 w-40 rounded-full" style="background: linear-gradient(90deg, #eff6ff, #1e40af)"></span>
                                    <span x-text="money(data.max) + ' in one hour'"></span>
                                    <span x-show="data.trading_days < data.days.length" class="ml-auto">Average is over the days that traded</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Top Sellers Tables --}}
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {{-- Top 10 by Volume --}}
                <div class="bg-white rounded-lg shadow">
                    <div class="px-6 py-4 border-b border-gray-200">
                        <h3 class="text-lg font-medium text-gray-900">Top 10 by Volume</h3>
                    </div>
                    <div class="divide-y divide-gray-100">
                        @forelse($topByVolume as $index => $product)
                            <div class="px-6 py-3 flex items-center justify-between hover:bg-gray-50">
                                <div class="flex items-center">
                                    <span class="w-6 h-6 flex items-center justify-center rounded-full bg-gray-100 text-xs font-medium text-gray-600 mr-3">
                                        {{ $index + 1 }}
                                    </span>
                                    <div>
                                        <p class="text-sm font-medium text-gray-900">{{ $product->product_name }}</p>
                                        <p class="text-xs text-gray-500">{{ $product->product_code }}</p>
                                    </div>
                                </div>
                                <div class="text-right">
                                    <p class="text-sm font-semibold text-gray-900">{{ number_format($product->total_units) }} units</p>
                                    <p class="text-xs text-gray-500">&euro;{{ number_format($product->total_revenue, 2) }}</p>
                                </div>
                            </div>
                        @empty
                            <div class="px-6 py-8 text-center text-gray-500">
                                No sales data available for this period
                            </div>
                        @endforelse
                    </div>
                </div>

                {{-- Top 10 by Revenue --}}
                <div class="bg-white rounded-lg shadow">
                    <div class="px-6 py-4 border-b border-gray-200">
                        <h3 class="text-lg font-medium text-gray-900">Top 10 by Revenue</h3>
                    </div>
                    <div class="divide-y divide-gray-100">
                        @forelse($topByRevenue as $index => $product)
                            <div class="px-6 py-3 flex items-center justify-between hover:bg-gray-50">
                                <div class="flex items-center">
                                    <span class="w-6 h-6 flex items-center justify-center rounded-full bg-gray-100 text-xs font-medium text-gray-600 mr-3">
                                        {{ $index + 1 }}
                                    </span>
                                    <div>
                                        <p class="text-sm font-medium text-gray-900">{{ $product->product_name }}</p>
                                        <p class="text-xs text-gray-500">{{ $product->product_code }}</p>
                                    </div>
                                </div>
                                <div class="text-right">
                                    <p class="text-sm font-semibold text-gray-900">&euro;{{ number_format($product->total_revenue, 2) }}</p>
                                    <p class="text-xs text-gray-500">{{ number_format($product->total_units) }} units</p>
                                </div>
                            </div>
                        @empty
                            <div class="px-6 py-8 text-center text-gray-500">
                                No sales data available for this period
                            </div>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>
    </div>

    @push('scripts')
    <script>
        function salesByHour() {
            const pad = (n) => String(n).padStart(2, '0');
            const iso = (d) => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
            const parse = (s) => { const [y, m, d] = s.split('-').map(Number); return new Date(y, m - 1, d); };
            const addDays = (s, n) => { const d = parse(s); d.setDate(d.getDate() + n); return iso(d); };
            const span = (from, to) => { const out = []; for (let d = from; d <= to; d = addDays(d, 1)) out.push(d); return out; };

            return {
                url: @js(route('management.sales-review.hourly')),
                today: @js(now()->toDateString()),
                selected: [@js($endDate->isFuture() ? now()->toDateString() : $endDate->toDateString())],
                maxDays: @js(\App\Services\HourlySalesService::MAX_DAYS),
                year: 0,
                month: 0,
                loading: false,
                error: '',
                request: 0,
                timer: null,
                data: { hours: [], days: [], average: null, total: 0, transactions: 0, trading_days: 0, max: 0, busiest: null, quietest: null },

                init() {
                    const shown = parse(this.selected[0]);
                    this.year = shown.getFullYear();
                    this.month = shown.getMonth();
                    this.load();
                },

                get monthLabel() {
                    return new Date(this.year, this.month, 1).toLocaleDateString('en-IE', { month: 'long', year: 'numeric' });
                },
                get canGoForward() {
                    return iso(new Date(this.year, this.month + 1, 1)) <= this.today;
                },
                get cells() {
                    const first = new Date(this.year, this.month, 1);
                    const blanks = (first.getDay() + 6) % 7; // Monday first
                    const count = new Date(this.year, this.month + 1, 0).getDate();
                    const cells = [];
                    for (let i = 0; i < blanks; i++) cells.push({ key: 'blank' + i, date: null, day: '', disabled: true });
                    for (let day = 1; day <= count; day++) {
                        const date = iso(new Date(this.year, this.month, day));
                        cells.push({ key: date, date, day, disabled: date > this.today });
                    }
                    return cells;
                },
                get presets() {
                    const t = this.today;
                    const monday = addDays(t, -((parse(t).getDay() + 6) % 7));
                    const weekday = parse(t).toLocaleDateString('en-IE', { weekday: 'long' });
                    return [
                        { label: 'Today', dates: [t] },
                        { label: 'Yesterday', dates: [addDays(t, -1)] },
                        { label: 'This week', dates: span(monday, t) },
                        { label: 'Last week', dates: span(addDays(monday, -7), addDays(monday, -1)) },
                        { label: 'Last 4 ' + weekday + 's', dates: [0, 7, 14, 21].map((n) => addDays(t, -n)) },
                    ];
                },
                get selectionLabel() {
                    if (this.selected.length === 0) return 'No days selected';
                    return this.selected.length === 1
                        ? parse(this.selected[0]).toLocaleDateString('en-IE', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })
                        : this.selected.length + ' days selected';
                },

                isSelected(date) { return this.selected.includes(date); },
                shiftMonth(n) {
                    const d = new Date(this.year, this.month + n, 1);
                    this.year = d.getFullYear();
                    this.month = d.getMonth();
                },
                toggle(date) {
                    if (!date || date > this.today) return;
                    if (this.isSelected(date)) {
                        this.selected = this.selected.filter((d) => d !== date);
                    } else {
                        if (this.selected.length >= this.maxDays) return;
                        this.selected = [...this.selected, date].sort();
                    }
                    this.queue();
                },
                select(dates) {
                    this.selected = [...dates].sort();
                    const shown = parse(this.selected[this.selected.length - 1]);
                    this.year = shown.getFullYear();
                    this.month = shown.getMonth();
                    this.queue();
                },
                queue() {
                    clearTimeout(this.timer);
                    this.timer = setTimeout(() => this.load(), 250);
                },
                clear() {
                    this.selected = [];
                    this.queue();
                },
                async load() {
                    const mine = ++this.request;
                    if (this.selected.length === 0) {
                        this.data = { hours: [], days: [], average: null, total: 0, transactions: 0, trading_days: 0, max: 0, busiest: null, quietest: null };
                        this.loading = false;
                        this.error = '';
                        return;
                    }
                    this.loading = true;
                    this.error = '';
                    try {
                        const query = this.selected.map((d) => 'dates[]=' + d).join('&');
                        const response = await fetch(this.url + '?' + query, { headers: { Accept: 'application/json' } });
                        if (!response.ok) throw new Error('HTTP ' + response.status);
                        const data = await response.json();
                        if (mine === this.request) this.data = data;
                    } catch (e) {
                        if (mine === this.request) this.error = 'Could not load the hourly figures. Try again.';
                    } finally {
                        if (mine === this.request) this.loading = false;
                    }
                },

                money(value, decimals = 0) {
                    return '€' + Number(value || 0).toLocaleString('en-IE', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
                },
                clock(hour) { return pad(hour) + ':00'; },
                hourRange(slot) { return slot ? this.clock(slot.hour) + ' to ' + this.clock(slot.hour + 1) : '–'; },
                hourNote(slot) {
                    if (!slot) return '';
                    return this.money(slot.amount) + (this.data.trading_days > 1 ? ' on average' : '');
                },
                // One blue, light to dark: darker means more taken. Refund-heavy hours stay at the light end.
                heat(amount) {
                    const t = this.data.max > 0 ? Math.min(1, Math.max(0, amount / this.data.max)) : 0;
                    const from = [239, 246, 255], to = [30, 64, 175];
                    const rgb = from.map((c, i) => Math.round(c + (to[i] - c) * t));
                    return 'background-color: rgb(' + rgb.join(',') + '); color: ' + (t > 0.45 ? '#ffffff' : '#111827');
                },
            };
        }
    </script>
    @endpush
</x-admin-layout>
