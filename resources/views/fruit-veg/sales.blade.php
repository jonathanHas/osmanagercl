<x-admin-layout>
    <x-slot name="header">
        <div class="w-full">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Fruit &amp; Vegetables Sales</h2>
            <p class="text-sm text-gray-500 mt-1">Till sales up to the last ticket, net of VAT. Kitchen and Coffee transfers are left out.</p>
        </div>
    </x-slot>

    <div class="py-6" x-data="fvSales(@js([
            'start' => $startDate->format('Y-m-d'),
            'end' => $endDate->format('Y-m-d'),
            'dataUrl' => route('fruit-veg.sales.data'),
            'productUrl' => url('/fruit-veg/sales/product'),
        ]))">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">

            {{-- Period --}}
            <div class="bg-white rounded-lg shadow p-4 space-y-3">
                <div class="flex flex-wrap items-center gap-2">
                    <template x-for="option in presets" :key="option.key">
                        <button type="button" @click="setPreset(option.key)"
                                class="px-3 py-1.5 text-sm font-medium rounded-md border transition-colors"
                                :class="preset === option.key
                                    ? 'bg-indigo-600 border-indigo-600 text-white'
                                    : 'bg-white border-gray-300 text-gray-700 hover:bg-gray-50'"
                                x-text="option.label"></button>
                    </template>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <button type="button" @click="shift(-1)" title="Earlier period"
                                class="p-2 rounded-md border border-gray-300 text-gray-600 hover:bg-gray-50">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                        </button>
                        <input type="date" x-model="startDate" :max="endDate" @change="datesTyped()"
                               class="text-sm rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                        <span class="text-gray-400">to</span>
                        <input type="date" x-model="endDate" :min="startDate" :max="today()" @change="datesTyped()"
                               class="text-sm rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                        <button type="button" @click="shift(1)" title="Later period" :disabled="endDate >= today()"
                                class="p-2 rounded-md border border-gray-300 text-gray-600 hover:bg-gray-50 disabled:opacity-40 disabled:cursor-not-allowed">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                        </button>
                        <span class="text-sm text-gray-500" x-text="periodLabel()"></span>
                    </div>

                    <div class="flex items-center gap-3">
                        <div class="flex items-center gap-2 text-sm" x-show="includesToday" x-cloak>
                            <span class="relative flex h-2.5 w-2.5">
                                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-green-400 opacity-75"></span>
                                <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-green-500"></span>
                            </span>
                            <span class="text-gray-700">
                                Live, updated <span class="font-medium" x-text="updatedAt || '…'"></span><span class="text-gray-500" x-show="todayFigures.last_sale_at">, last sale <span x-text="todayFigures.last_sale_at"></span></span>
                            </span>
                        </div>
                        <div class="text-sm text-gray-500" x-show="!includesToday" x-cloak>
                            Ends <span x-text="longDate(endDate)"></span>.
                            <button type="button" class="text-indigo-600 hover:text-indigo-800 font-medium" @click="setPreset('today')">Show today</button>
                        </div>
                        <button type="button" @click="load()" :disabled="loading"
                                class="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-md border border-gray-300 text-gray-700 hover:bg-gray-50 disabled:opacity-50">
                            <svg class="w-4 h-4" :class="{ 'animate-spin': loading || refreshing }" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                            Refresh
                        </button>
                    </div>
                </div>

                <p class="text-sm text-red-600" x-show="error" x-text="error" x-cloak></p>
            </div>

            {{-- Today so far --}}
            <div class="bg-white rounded-lg shadow p-5 border-l-4 border-green-500">
                <div class="flex flex-wrap items-end justify-between gap-x-10 gap-y-4">
                    <div>
                        <p class="text-xs font-medium text-gray-500 uppercase">Today so far <span class="normal-case" x-show="todayFigures.as_of">(to <span x-text="todayFigures.as_of"></span>)</span></p>
                        <p class="text-3xl font-semibold text-gray-900" x-text="money(todayFigures.revenue)">€0.00</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium text-gray-500 uppercase">Units</p>
                        <p class="text-xl font-semibold text-gray-900" x-text="number(todayFigures.units)">0</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium text-gray-500 uppercase">Products</p>
                        <p class="text-xl font-semibold text-gray-900" x-text="todayFigures.products || 0">0</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium text-gray-500 uppercase">Till lines</p>
                        <p class="text-xl font-semibold text-gray-900" x-text="todayFigures.lines || 0">0</p>
                    </div>
                    <div class="grow lg:text-right" x-show="todayFigures.last_week" x-cloak>
                        <p class="text-sm font-medium" :class="comparison().css" x-text="comparison().text"></p>
                        <p class="text-sm text-gray-500" x-text="comparison().detail"></p>
                    </div>
                </div>
            </div>

            {{-- Period figures --}}
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <div class="bg-white rounded-lg shadow p-5">
                    <p class="text-gray-500 text-sm font-medium">Revenue</p>
                    <p class="text-2xl font-semibold text-gray-900" x-text="money(stats.total_revenue)">€0.00</p>
                    <p class="text-xs text-gray-500 mt-1" x-text="perDay()"></p>
                </div>
                <div class="bg-white rounded-lg shadow p-5">
                    <p class="text-gray-500 text-sm font-medium">Units sold</p>
                    <p class="text-2xl font-semibold text-gray-900" x-text="number(stats.total_units)">0</p>
                    <p class="text-xs text-gray-500 mt-1">kg and each together</p>
                </div>
                <div class="bg-white rounded-lg shadow p-5">
                    <p class="text-gray-500 text-sm font-medium">Products sold</p>
                    <p class="text-2xl font-semibold text-gray-900" x-text="stats.unique_products">0</p>
                </div>
                <div class="bg-white rounded-lg shadow p-5">
                    <p class="text-gray-500 text-sm font-medium">Till lines</p>
                    <p class="text-2xl font-semibold text-gray-900" x-text="number(stats.total_transactions)">0</p>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <template x-for="group in categories()" :key="group.name">
                    <div class="bg-white rounded-lg shadow px-5 py-3 flex items-center justify-between">
                        <span class="inline-flex px-2 py-1 text-xs font-semibold rounded-full" :class="group.css" x-text="group.name"></span>
                        <span class="text-sm text-gray-700"><span class="font-semibold" x-text="money(group.revenue)"></span> <span class="text-gray-500" x-text="group.share"></span></span>
                    </div>
                </template>
            </div>

            {{-- Chart --}}
            <div class="bg-white rounded-lg shadow p-6">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                    <h3 class="text-lg font-medium text-gray-900">Sales by day</h3>
                    <p class="text-sm text-gray-500" x-show="includesToday" x-cloak>The lighter bar is today so far.</p>
                </div>
                <div class="relative" style="height: 300px;">
                    <canvas x-ref="chart"></canvas>
                    <div x-show="loading" x-cloak class="absolute inset-0 bg-white bg-opacity-75 flex items-center justify-center">
                        <span class="text-sm text-gray-600">Loading…</span>
                    </div>
                </div>
            </div>

            {{-- Products --}}
            <div class="bg-white rounded-lg shadow overflow-hidden">
                <div class="px-6 py-4 border-b border-gray-200 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                    <h3 class="text-lg font-medium text-gray-900">
                        Products <span class="text-sm font-normal text-gray-500" x-text="'(' + filtered.length + ')'"></span>
                    </h3>
                    <div class="flex gap-2">
                        <input type="search" x-model="search" @input.debounce.200ms="applyFilter()" placeholder="Search products…"
                               class="block rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm">
                        <button type="button" @click="exportCsv()" :disabled="filtered.length === 0"
                                class="bg-green-600 text-white px-4 py-2 text-sm rounded-md hover:bg-green-700 disabled:opacity-50">
                            Export CSV
                        </button>
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr class="text-xs font-medium text-gray-500 uppercase tracking-wider">
                                <th scope="col" class="px-3 py-3 text-left">Image</th>
                                <template x-for="column in columns()" :key="column.field">
                                    <th scope="col" class="px-6 py-3" :class="column.right ? 'text-right' : 'text-left'">
                                        <button type="button" @click="sortBy(column.field)" class="inline-flex items-center gap-1 uppercase tracking-wider"
                                                :class="sortField === column.field ? 'text-indigo-600' : ''">
                                            <span x-text="column.label"></span>
                                            <span x-show="sortField === column.field" x-text="sortDirection === 'asc' ? '▲' : '▼'"></span>
                                        </button>
                                    </th>
                                </template>
                                <th scope="col" class="px-6 py-3 text-center">Actions</th>
                            </tr>
                        </thead>

                        <tbody x-show="loading" class="bg-white">
                            <tr><td :colspan="columns().length + 2" class="px-6 py-12 text-center text-gray-600">Loading sales…</td></tr>
                        </tbody>

                        <tbody x-show="!loading && filtered.length === 0" x-cloak class="bg-white">
                            <tr>
                                <td :colspan="columns().length + 2" class="px-6 py-12 text-center">
                                    <p class="text-sm font-medium text-gray-900">No sales</p>
                                    <p class="mt-1 text-sm text-gray-500" x-text="search ? 'Nothing matches the search.' : 'No fruit or veg has sold in this period.'"></p>
                                </td>
                            </tr>
                        </tbody>

                        <template x-for="sale in pageRows" :key="sale.product_id">
                            <tbody x-show="!loading" class="bg-white border-t border-gray-200">
                                <tr class="hover:bg-gray-50 cursor-pointer" @click="toggle(sale)">
                                    <td class="px-3 py-3 whitespace-nowrap">
                                        <div class="w-10 h-10 rounded-lg overflow-hidden bg-gray-100">
                                            <img :src="'/fruit-veg/product-image/' + sale.product_code" :alt="sale.product_name" loading="lazy"
                                                 class="w-full h-full object-cover" @@error="$el.style.display = 'none'">
                                        </div>
                                    </td>
                                    <td class="px-6 py-3 whitespace-nowrap">
                                        <div class="flex items-center gap-2">
                                            <svg class="w-4 h-4 text-gray-400 transition-transform" :class="{ 'rotate-180': isOpen(sale) }" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                                            <div>
                                                <div class="text-sm font-medium text-gray-900" x-text="sale.product_name"></div>
                                                <div class="text-sm text-gray-500" x-text="sale.product_code"></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-6 py-3 whitespace-nowrap">
                                        <span class="inline-flex px-2 py-1 text-xs font-semibold rounded-full" :class="categoryCss(sale.category_name)" x-text="sale.category_name"></span>
                                    </td>
                                    <td class="px-6 py-3 whitespace-nowrap text-sm text-right" x-show="showToday"
                                        :class="sale.today_units ? 'text-green-700 font-medium' : 'text-gray-300'"
                                        x-text="sale.today_units ? number(sale.today_units) : '–'"></td>
                                    <td class="px-6 py-3 whitespace-nowrap text-sm text-gray-900 text-right" x-text="number(sale.total_units)"></td>
                                    <td class="px-6 py-3 whitespace-nowrap text-sm text-gray-900 text-right" x-text="money(sale.total_revenue)"></td>
                                    <td class="px-6 py-3 whitespace-nowrap text-sm text-gray-900 text-right" x-text="money(sale.avg_price)"></td>
                                    <td class="px-6 py-3 whitespace-nowrap text-sm text-center">
                                        <a :href="'/fruit-veg/product/' + sale.product_code" @click.stop class="text-indigo-600 hover:text-indigo-900">View details</a>
                                    </td>
                                </tr>

                                <tr x-show="isOpen(sale)">
                                    <td :colspan="columns().length + 2" class="px-6 py-4 bg-gray-50">
                                        <p x-show="detail[sale.product_id] && detail[sale.product_id].loading" class="py-6 text-center text-sm text-gray-600">Loading daily sales…</p>
                                        <p x-show="detail[sale.product_id] && detail[sale.product_id].error" class="py-6 text-center text-sm text-red-600" x-text="detail[sale.product_id] && detail[sale.product_id].error"></p>

                                        <template x-if="detail[sale.product_id] && detail[sale.product_id].data">
                                            <div class="bg-white rounded-lg border border-gray-200 overflow-hidden">
                                                <div class="px-6 py-4 bg-gray-50 border-b border-gray-200 grid grid-cols-2 md:grid-cols-4 gap-4">
                                                    <div>
                                                        <p class="text-xs text-gray-500 uppercase">Units</p>
                                                        <p class="text-lg font-semibold text-gray-900" x-text="number(detail[sale.product_id].data.summary.total_units)"></p>
                                                    </div>
                                                    <div>
                                                        <p class="text-xs text-gray-500 uppercase">Revenue</p>
                                                        <p class="text-lg font-semibold text-gray-900" x-text="money(detail[sale.product_id].data.summary.total_revenue)"></p>
                                                    </div>
                                                    <div>
                                                        <p class="text-xs text-gray-500 uppercase">Days with sales</p>
                                                        <p class="text-lg font-semibold text-gray-900" x-text="detail[sale.product_id].data.summary.days_with_sales"></p>
                                                    </div>
                                                    <div>
                                                        <p class="text-xs text-gray-500 uppercase">Average on a selling day</p>
                                                        <p class="text-lg font-semibold text-gray-900" x-text="number(detail[sale.product_id].data.summary.avg_daily_units)"></p>
                                                    </div>
                                                </div>

                                                <div class="px-6 py-4 border-b border-gray-200">
                                                    <div class="relative" style="height: 200px;">
                                                        <canvas :id="'productChart_' + sale.product_id"></canvas>
                                                    </div>
                                                </div>

                                                <div class="overflow-x-auto max-h-80 overflow-y-auto">
                                                    <table class="min-w-full divide-y divide-gray-200">
                                                        <thead class="bg-gray-50">
                                                            <tr class="text-xs font-medium text-gray-500 uppercase tracking-wider">
                                                                <th class="px-6 py-2 text-left">Date</th>
                                                                <th class="px-6 py-2 text-right">Units</th>
                                                                <th class="px-6 py-2 text-right">Revenue</th>
                                                                <th class="px-6 py-2 text-left">Share of best day</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody class="bg-white divide-y divide-gray-100">
                                                            <template x-for="day in sellingDays(sale.product_id)" :key="day.sale_date">
                                                                <tr>
                                                                    <td class="px-6 py-2 whitespace-nowrap text-sm text-gray-900">
                                                                        <span x-text="dayLabel(day.sale_date)"></span>
                                                                        <span x-show="day.partial" class="ml-2 inline-flex px-2 py-0.5 text-xs font-medium rounded-full bg-green-100 text-green-800">so far</span>
                                                                    </td>
                                                                    <td class="px-6 py-2 whitespace-nowrap text-sm text-gray-900 text-right font-medium" x-text="number(day.daily_units)"></td>
                                                                    <td class="px-6 py-2 whitespace-nowrap text-sm text-gray-900 text-right" x-text="money(day.daily_revenue)"></td>
                                                                    <td class="px-6 py-2 whitespace-nowrap">
                                                                        <div class="bg-gray-200 rounded-full h-2 max-w-xs">
                                                                            <div class="bg-indigo-500 h-2 rounded-full" :style="'width: ' + day.share + '%'"></div>
                                                                        </div>
                                                                    </td>
                                                                </tr>
                                                            </template>
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        </template>
                                    </td>
                                </tr>
                            </tbody>
                        </template>
                    </table>
                </div>

                <div x-show="totalPages > 1" x-cloak class="bg-gray-50 px-6 py-3 flex items-center justify-between border-t border-gray-200">
                    <p class="text-sm text-gray-700">
                        <span x-text="(page - 1) * perPage + 1"></span> to <span x-text="Math.min(page * perPage, filtered.length)"></span> of <span x-text="filtered.length"></span>
                    </p>
                    <div class="flex gap-2">
                        <button type="button" @click="page--" :disabled="page === 1"
                                class="px-3 py-1.5 border border-gray-300 text-sm font-medium rounded-md text-gray-700 bg-white hover:bg-gray-50 disabled:opacity-50">Previous</button>
                        <span class="px-2 py-1.5 text-sm text-gray-600" x-text="page + ' / ' + totalPages"></span>
                        <button type="button" @click="page++" :disabled="page === totalPages"
                                class="px-3 py-1.5 border border-gray-300 text-sm font-medium rounded-md text-gray-700 bg-white hover:bg-gray-50 disabled:opacity-50">Next</button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <script>
        function fvSales(config) {
            // Chart.js instances are kept out of Alpine's reactive data: proxying them breaks updates.
            let mainChart = null;
            const productCharts = {};
            let requestNumber = 0;

            const REFRESH_MS = 60000;
            const BLUE = 'rgb(59, 130, 246)';
            const BLUE_LIGHT = 'rgba(59, 130, 246, 0.35)';
            const GREEN = 'rgb(16, 185, 129)';

            const pad = (n) => String(n).padStart(2, '0');
            const iso = (date) => `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
            const parse = (text) => { const [y, m, d] = text.split('-').map(Number); return new Date(y, m - 1, d); };
            const addDays = (date, days) => { const copy = new Date(date); copy.setDate(copy.getDate() + days); return copy; };
            const daysBetween = (start, end) => Math.round((parse(end) - parse(start)) / 86400000) + 1;

            return {
                startDate: config.start,
                endDate: config.end,
                preset: 'last30',
                presets: [
                    { key: 'today', label: 'Today' },
                    { key: 'yesterday', label: 'Yesterday' },
                    { key: 'last7', label: 'Last 7 days' },
                    { key: 'last30', label: 'Last 30 days' },
                    { key: 'thisWeek', label: 'This week' },
                    { key: 'thisMonth', label: 'This month' },
                    { key: 'lastMonth', label: 'Last month' },
                ],

                loading: true,
                refreshing: false,
                error: '',
                updatedAt: '',
                includesToday: false,

                sales: [],
                filtered: [],
                daily: [],
                stats: { total_units: 0, total_revenue: 0, unique_products: 0, total_transactions: 0, category_breakdown: {} },
                todayFigures: {},

                search: '',
                sortField: 'total_revenue',
                sortDirection: 'desc',
                page: 1,
                perPage: 25,

                open: [],
                detail: {},

                init() {
                    if (this.startDate !== this.rangeFor('last30').start || this.endDate !== this.today()) {
                        this.preset = '';
                    }

                    this.load();

                    setInterval(() => this.tick(), REFRESH_MS);
                    document.addEventListener('visibilitychange', () => {
                        if (!document.hidden) this.tick();
                    });
                },

                today() {
                    return iso(new Date());
                },

                rangeFor(key) {
                    const now = new Date();
                    const sinceMonday = (now.getDay() + 6) % 7;
                    const ranges = {
                        today: [now, now],
                        yesterday: [addDays(now, -1), addDays(now, -1)],
                        last7: [addDays(now, -6), now],
                        last30: [addDays(now, -29), now],
                        thisWeek: [addDays(now, -sinceMonday), now],
                        thisMonth: [new Date(now.getFullYear(), now.getMonth(), 1), now],
                        lastMonth: [new Date(now.getFullYear(), now.getMonth() - 1, 1), new Date(now.getFullYear(), now.getMonth(), 0)],
                    };
                    const [start, end] = ranges[key];

                    return { start: iso(start), end: iso(end) };
                },

                setPreset(key) {
                    const range = this.rangeFor(key);
                    this.preset = key;
                    this.startDate = range.start;
                    this.endDate = range.end;
                    this.load();
                },

                datesTyped() {
                    if (!this.startDate || !this.endDate) return;
                    if (this.endDate > this.today()) this.endDate = this.today();
                    if (this.startDate > this.endDate) this.startDate = this.endDate;
                    this.preset = '';
                    this.load();
                },

                // Step back or forward by the length of the period, never past today.
                shift(direction) {
                    const length = daysBetween(this.startDate, this.endDate);
                    let end = iso(addDays(parse(this.endDate), direction * length));
                    if (end > this.today()) end = this.today();
                    this.endDate = end;
                    this.startDate = iso(addDays(parse(end), -(length - 1)));
                    this.preset = '';
                    this.load();
                },

                // Every minute while the period includes today and the page is on screen.
                tick() {
                    if (document.hidden || this.loading || this.refreshing) return;

                    if (this.preset) {
                        // A preset follows the calendar, so a page left open overnight moves on to the new day.
                        const range = this.rangeFor(this.preset);
                        if (range.start !== this.startDate || range.end !== this.endDate) {
                            this.startDate = range.start;
                            this.endDate = range.end;
                            this.load();

                            return;
                        }
                    }

                    if (this.endDate >= this.today()) {
                        this.load(true);
                    }
                },

                async load(quiet = false) {
                    const request = ++requestNumber;
                    this.refreshing = quiet;
                    this.loading = !quiet;

                    try {
                        const params = new URLSearchParams({ start_date: this.startDate, end_date: this.endDate });
                        const response = await fetch(`${config.dataUrl}?${params}`, {
                            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                        });
                        if (!response.ok) throw new Error(`The server answered ${response.status}.`);

                        const data = await response.json();
                        if (request !== requestNumber) return; // a newer request has been made since

                        this.sales = data.sales || [];
                        this.stats = data.stats || this.stats;
                        this.daily = data.daily_sales || [];
                        this.todayFigures = data.today || {};
                        this.includesToday = !!(data.live && data.live.includes_today);
                        this.updatedAt = data.live ? data.live.as_of : '';
                        this.error = '';

                        this.applyFilter(quiet);
                        this.$nextTick(() => this.drawChart());
                        this.reloadDetails(quiet);
                    } catch (error) {
                        if (request !== requestNumber) return;
                        this.error = quiet
                            ? `The figures could not be refreshed (${error.message}) and may be out of date.`
                            : `The sales figures could not be loaded. ${error.message}`;
                    } finally {
                        if (request === requestNumber) {
                            this.loading = false;
                            this.refreshing = false;
                        }
                    }
                },

                // ---- products table ----

                get showToday() {
                    return this.includesToday && this.startDate !== this.endDate;
                },

                columns() {
                    const columns = [
                        { field: 'product_name', label: 'Product' },
                        { field: 'category_name', label: 'Category' },
                    ];
                    if (this.showToday) columns.push({ field: 'today_units', label: 'Today', right: true });
                    columns.push(
                        { field: 'total_units', label: 'Units', right: true },
                        { field: 'total_revenue', label: 'Revenue', right: true },
                        { field: 'avg_price', label: 'Avg price', right: true },
                    );

                    return columns;
                },

                applyFilter(keepPage = false) {
                    const search = this.search.trim().toLowerCase();
                    const rows = this.sales.filter((sale) => !search
                        || sale.product_name.toLowerCase().includes(search)
                        || sale.product_code.toLowerCase().includes(search));

                    const field = this.sortField;
                    const direction = this.sortDirection === 'asc' ? 1 : -1;
                    rows.sort((a, b) => {
                        const left = typeof a[field] === 'string' ? a[field].toLowerCase() : a[field];
                        const right = typeof b[field] === 'string' ? b[field].toLowerCase() : b[field];

                        return left > right ? direction : left < right ? -direction : 0;
                    });

                    this.filtered = rows;
                    this.page = keepPage ? Math.min(this.page, Math.max(1, this.totalPages)) : 1;
                },

                sortBy(field) {
                    if (this.sortField === field) {
                        this.sortDirection = this.sortDirection === 'asc' ? 'desc' : 'asc';
                    } else {
                        this.sortField = field;
                        this.sortDirection = ['product_name', 'category_name'].includes(field) ? 'asc' : 'desc';
                    }
                    this.applyFilter();
                },

                get totalPages() {
                    return Math.ceil(this.filtered.length / this.perPage);
                },

                get pageRows() {
                    return this.filtered.slice((this.page - 1) * this.perPage, this.page * this.perPage);
                },

                exportCsv() {
                    const quote = (value) => `"${String(value).replace(/"/g, '""')}"`;
                    const header = ['Code', 'Product', 'Category', 'Units', 'Revenue', 'Average price'];
                    if (this.showToday) header.push('Units today');

                    const lines = this.filtered.map((sale) => {
                        const line = [quote(sale.product_code), quote(sale.product_name), quote(sale.category_name),
                            sale.total_units, sale.total_revenue.toFixed(2), sale.avg_price.toFixed(2)];
                        if (this.showToday) line.push(sale.today_units);

                        return line.join(',');
                    });

                    const blob = new Blob(['\ufeff' + [header.join(','), ...lines].join('\r\n')], { type: 'text/csv;charset=utf-8' });
                    const link = document.createElement('a');
                    link.href = URL.createObjectURL(blob);
                    link.download = `fruit-veg-sales-${this.startDate}-to-${this.endDate}.csv`;
                    link.click();
                    URL.revokeObjectURL(link.href);
                },

                // ---- one product's days ----

                isOpen(sale) {
                    return this.open.includes(sale.product_id);
                },

                toggle(sale) {
                    const at = this.open.indexOf(sale.product_id);
                    if (at > -1) {
                        this.open.splice(at, 1);
                        this.dropProductChart(sale.product_id);

                        return;
                    }

                    this.open.push(sale.product_id);
                    if (this.detail[sale.product_id] && this.detail[sale.product_id].data) {
                        this.$nextTick(() => this.drawProductChart(sale.product_id));
                    } else {
                        this.loadDetail(sale);
                    }
                },

                async loadDetail(sale, quiet = false) {
                    const id = sale.product_id;
                    const period = `${this.startDate}:${this.endDate}`;
                    if (!quiet || !this.detail[id]) {
                        this.detail[id] = { loading: true, error: '', data: null, period };
                    }

                    try {
                        const params = new URLSearchParams({ start_date: this.startDate, end_date: this.endDate });
                        const response = await fetch(`${config.productUrl}/${encodeURIComponent(sale.product_code)}/daily?${params}`, {
                            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                        });
                        const data = await response.json();
                        if (!response.ok || !data.success) throw new Error(data.error || 'Failed to load daily sales');
                        if (period !== `${this.startDate}:${this.endDate}`) return; // the period changed meanwhile

                        this.detail[id] = { loading: false, error: '', data, period };
                        this.$nextTick(() => this.drawProductChart(id));
                    } catch (error) {
                        if (!quiet) this.detail[id] = { loading: false, error: error.message, data: null, period };
                    }
                },

                // After the main figures change: refresh the open rows, forget the closed ones.
                reloadDetails(quiet) {
                    for (const id of Object.keys(this.detail)) {
                        if (!this.open.includes(id)) delete this.detail[id];
                    }

                    this.open = this.open.filter((id) => {
                        const sale = this.sales.find((row) => row.product_id === id);
                        if (!sale) {
                            this.dropProductChart(id);
                            delete this.detail[id];

                            return false;
                        }
                        this.loadDetail(sale, quiet);

                        return true;
                    });
                },

                sellingDays(id) {
                    const days = this.detail[id].data.daily_sales.filter((day) => day.daily_units !== 0);
                    const best = Math.max(0, ...days.map((day) => day.daily_units));

                    return days.map((day) => ({ ...day, share: best > 0 ? Math.max(0, Math.round(day.daily_units / best * 100)) : 0 })).reverse();
                },

                // ---- charts ----

                chartConfig(days, compact) {
                    const size = compact ? 10 : 12;

                    return {
                        data: {
                            labels: days.map((day) => this.shortLabel(day.sale_date)),
                            datasets: [{
                                type: 'bar',
                                label: 'Revenue (€)',
                                data: days.map((day) => day.daily_revenue),
                                backgroundColor: days.map((day) => day.partial ? BLUE_LIGHT : BLUE),
                                borderColor: BLUE,
                                borderWidth: days.map((day) => day.partial ? 1 : 0),
                                yAxisID: 'y',
                                order: 2,
                            }, {
                                type: 'line',
                                label: 'Units',
                                data: days.map((day) => day.daily_units),
                                borderColor: GREEN,
                                backgroundColor: GREEN,
                                pointRadius: days.length > 60 ? 0 : 3,
                                tension: 0.1,
                                yAxisID: 'y1',
                                order: 1,
                                segment: {
                                    borderDash: (segment) => days[segment.p1DataIndex] && days[segment.p1DataIndex].partial ? [5, 4] : undefined,
                                },
                            }],
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            animation: false,
                            interaction: { mode: 'index', intersect: false },
                            plugins: {
                                legend: { position: 'top', labels: { boxWidth: 12, font: { size } } },
                                tooltip: {
                                    callbacks: {
                                        title: (items) => {
                                            const day = days[items[0].dataIndex];

                                            return this.dayLabel(day.sale_date) + (day.partial ? ' (so far)' : '');
                                        },
                                        label: (item) => item.dataset.yAxisID === 'y'
                                            ? `Revenue: ${this.money(item.parsed.y)}`
                                            : `Units: ${this.number(item.parsed.y)}`,
                                    },
                                },
                            },
                            scales: {
                                x: { ticks: { font: { size } } },
                                y: {
                                    position: 'left',
                                    beginAtZero: true,
                                    title: { display: !compact, text: 'Revenue (€)' },
                                    ticks: { font: { size }, callback: (value) => '€' + value.toLocaleString() },
                                },
                                y1: {
                                    position: 'right',
                                    beginAtZero: true,
                                    title: { display: !compact, text: 'Units' },
                                    ticks: { font: { size } },
                                    grid: { drawOnChartArea: false },
                                },
                            },
                        },
                    };
                },

                drawChart() {
                    if (typeof Chart === 'undefined') {
                        setTimeout(() => this.drawChart(), 100);

                        return;
                    }

                    const chartConfig = this.chartConfig(this.daily, false);
                    if (mainChart) {
                        mainChart.data = chartConfig.data;
                        mainChart.options = chartConfig.options;
                        mainChart.update();
                    } else {
                        mainChart = new Chart(this.$refs.chart, chartConfig);
                    }
                },

                drawProductChart(id) {
                    const canvas = document.getElementById('productChart_' + id);
                    const entry = this.detail[id];
                    if (!canvas || !entry || !entry.data || typeof Chart === 'undefined') return;

                    const chartConfig = this.chartConfig(entry.data.daily_sales, true);
                    if (productCharts[id] && productCharts[id].canvas === canvas) {
                        productCharts[id].data = chartConfig.data;
                        productCharts[id].options = chartConfig.options;
                        productCharts[id].update();

                        return;
                    }

                    this.dropProductChart(id);
                    productCharts[id] = new Chart(canvas, chartConfig);
                },

                dropProductChart(id) {
                    if (productCharts[id]) {
                        productCharts[id].destroy();
                        delete productCharts[id];
                    }
                },

                // ---- wording ----

                comparison() {
                    const before = this.todayFigures.last_week;
                    if (!before) return { text: '', detail: '', css: '' };

                    const detail = `${before.label}: ${this.money(before.revenue)} by this time, ${this.money(before.day_revenue)} for the day`;
                    if (!before.revenue) {
                        return { text: `Nothing had sold by this time on ${before.label}`, detail, css: 'text-gray-600' };
                    }

                    const change = (this.todayFigures.revenue - before.revenue) / before.revenue * 100;
                    const rounded = Math.round(Math.abs(change));
                    if (rounded === 0) {
                        return { text: 'Level with the same time last week', detail, css: 'text-gray-600' };
                    }

                    return change > 0
                        ? { text: `▲ ${rounded}% up on the same time last week`, detail, css: 'text-green-700' }
                        : { text: `▼ ${rounded}% down on the same time last week`, detail, css: 'text-red-600' };
                },

                categories() {
                    const css = { 'Fruits': 'bg-green-100 text-green-800', 'Vegetables': 'bg-orange-100 text-orange-800', 'Veg Barcoded': 'bg-purple-100 text-purple-800' };
                    const total = this.stats.total_revenue || 0;

                    return Object.entries(this.stats.category_breakdown || {}).map(([name, figures]) => ({
                        name,
                        revenue: figures.revenue,
                        share: total > 0 ? `${Math.round(figures.revenue / total * 100)}%` : '',
                        css: css[name] || 'bg-gray-100 text-gray-800',
                    }));
                },

                categoryCss(name) {
                    return { 'Fruits': 'bg-green-100 text-green-800', 'Vegetables': 'bg-orange-100 text-orange-800', 'Veg Barcoded': 'bg-purple-100 text-purple-800' }[name]
                        || 'bg-gray-100 text-gray-800';
                },

                periodLabel() {
                    if (!this.startDate || !this.endDate) return '';
                    const days = daysBetween(this.startDate, this.endDate);

                    return days === 1 ? this.dayLabel(this.startDate) : `${days} days`;
                },

                perDay() {
                    const trading = this.daily.filter((day) => day.daily_revenue !== 0 && !day.partial);
                    if (trading.length < 2) return '';
                    const total = trading.reduce((sum, day) => sum + day.daily_revenue, 0);

                    return `${this.money(total / trading.length)} a full trading day`;
                },

                shortLabel(date) {
                    return parse(date).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });
                },

                dayLabel(date) {
                    return parse(date).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' });
                },

                longDate(date) {
                    return date ? parse(date).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' }) : '';
                },

                number(value) {
                    return new Intl.NumberFormat('en-GB', { maximumFractionDigits: 2 }).format(value || 0);
                },

                money(value) {
                    return new Intl.NumberFormat('en-GB', { style: 'currency', currency: 'EUR' }).format(value || 0);
                },
            };
        }
    </script>
</x-admin-layout>
