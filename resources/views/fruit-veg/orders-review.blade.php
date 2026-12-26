<x-admin-layout>
    <x-slot name="header">
        <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-2">
            <div>
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                    F&V Order Review
                </h2>
                <p class="text-sm text-gray-600 mt-1">
                    Sales Period: {{ $salesPeriod['start']->format('M j, Y') }} – {{ $salesPeriod['end']->format('M j, Y') }}
                    ({{ $salesPeriod['days'] }} days)
                    • Coverage: {{ $coverageDays }} days
                </p>
            </div>
            <div class="flex flex-wrap gap-2 justify-end">
                <x-christmas-sales-toggle :urls="[route('fruit-veg.orders.christmas-sales')]" :range-urls="[route('fruit-veg.orders.range-sales')]" class="rounded-lg font-medium" />
                <a href="{{ route('fruit-veg.orders') }}" class="inline-flex items-center gap-2 px-4 py-2 border border-gray-300 text-gray-700 hover:bg-gray-50 rounded-lg font-medium text-sm transition">
                    ← New Order
                </a>
            </div>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="max-w-none mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            <!-- Summary Cards -->
            <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
                <div class="bg-white shadow-sm rounded-lg p-4">
                    <div class="text-sm font-medium text-gray-500">Total Products</div>
                    <div class="mt-1 text-2xl font-semibold text-gray-900">{{ $statistics['total_products'] }}</div>
                </div>
                <div class="bg-red-50 shadow-sm rounded-lg p-4">
                    <div class="text-sm font-medium text-red-600">Fruits</div>
                    <div class="mt-1 text-2xl font-semibold text-red-700">{{ $fruitProducts->count() }}</div>
                </div>
                <div class="bg-green-50 shadow-sm rounded-lg p-4">
                    <div class="text-sm font-medium text-green-600">Vegetables</div>
                    <div class="mt-1 text-2xl font-semibold text-green-700">{{ $vegetableProducts->count() }}</div>
                </div>
                <div class="bg-blue-50 shadow-sm rounded-lg p-4">
                    <div class="text-sm font-medium text-blue-600">Barcoded</div>
                    <div class="mt-1 text-2xl font-semibold text-blue-700">{{ $barcodedProducts->count() }}</div>
                </div>
            </div>

            <!-- Sort Bar -->
            <div class="bg-white rounded-lg shadow mb-6 p-4 flex items-center justify-between">
                <div class="flex space-x-2">
                    <span class="text-sm text-gray-500">
                        Showing products with sales in the selected period
                    </span>
                </div>
                <div class="flex items-center space-x-3">
                    {{-- Hand-made product groups ("Apples"): pick rows, name the group, get a total row --}}
                    <button type="button" id="fv-groups-edit" aria-pressed="false"
                            class="inline-flex items-center gap-1 px-3 py-2 border border-indigo-300 text-indigo-700 hover:bg-indigo-50 rounded-md text-sm font-medium"
                            title="Pick products and total them together, e.g. all the apples">
                        Edit groups
                    </button>
                    <div class="flex items-center space-x-2 text-sm text-gray-600">
                        <label for="order-sort" class="font-medium text-gray-500">Sort</label>
                        <select id="order-sort" class="border-gray-300 rounded-md text-sm focus:ring-green-500 focus:border-green-500">
                            <option value="sales">Sales ↓</option>
                            <option value="name">Name A-Z</option>
                            <option value="dynamis">Longest since Dynamis order</option>
                        </select>
                    </div>
                </div>
            </div>

            <!-- Fruits Section -->
            @if($fruitProducts->count() > 0)
            <div class="mb-6">
                <h3 class="text-lg font-semibold text-gray-900 px-2 py-2 bg-red-50 rounded-t-lg border-b-2 border-red-400 flex items-center gap-2">
                    <span class="text-2xl">🍎</span> Fruits ({{ $fruitProducts->count() }})
                </h3>
                <div class="bg-white rounded-b-lg shadow overflow-hidden">
                    @include('fruit-veg.partials.order-table', ['products' => $fruitProducts, 'categoryColor' => 'red'])
                </div>
            </div>
            @endif

            <!-- Vegetables Section -->
            @if($vegetableProducts->count() > 0)
            <div class="mb-6">
                <h3 class="text-lg font-semibold text-gray-900 px-2 py-2 bg-green-50 rounded-t-lg border-b-2 border-green-400 flex items-center gap-2">
                    <span class="text-2xl">🥬</span> Vegetables ({{ $vegetableProducts->count() }})
                </h3>
                <div class="bg-white rounded-b-lg shadow overflow-hidden">
                    @include('fruit-veg.partials.order-table', ['products' => $vegetableProducts, 'categoryColor' => 'green'])
                </div>
            </div>
            @endif

            <!-- Barcoded Section -->
            @if($barcodedProducts->count() > 0)
            <div class="mb-6">
                <h3 class="text-lg font-semibold text-gray-900 px-2 py-2 bg-blue-50 rounded-t-lg border-b-2 border-blue-400 flex items-center gap-2">
                    <span class="text-2xl">📦</span> Veg Barcoded ({{ $barcodedProducts->count() }})
                </h3>
                <div class="bg-white rounded-b-lg shadow overflow-hidden">
                    @include('fruit-veg.partials.order-table', ['products' => $barcodedProducts, 'categoryColor' => 'blue'])
                </div>
            </div>
            @endif

            {{-- Christmas sales toggle on: what sold over the Christmas weeks but is not listed above --}}
            <div id="christmas-extras" class="mb-6" hidden>
                <h3 class="text-lg font-semibold text-gray-900 px-2 py-2 bg-emerald-50 rounded-t-lg border-b-2 border-emerald-500 flex items-center gap-2">
                    <span class="text-2xl">🎄</span> <span id="christmas-extras-title">Sold at Christmas, not in this sales period</span>
                </h3>
                <div class="bg-white rounded-b-lg shadow overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50" id="christmas-extras-head"></thead>
                        <tbody class="divide-y divide-gray-200" id="christmas-extras-body"></tbody>
                    </table>
                </div>
            </div>

            {{-- "Edit groups" on: what to do with the ticked products --}}
            <div id="fv-groups-bar" hidden
                 class="fixed bottom-4 left-1/2 -translate-x-1/2 z-40 w-[min(94vw,56rem)] bg-white border border-indigo-300 shadow-xl rounded-lg px-4 py-3">
                <div class="flex flex-wrap items-center gap-3">
                    <span id="fv-groups-count" class="text-sm font-semibold text-gray-700 whitespace-nowrap">Tick the products to group</span>
                    <input type="text" id="fv-groups-name" list="fv-groups-names" maxlength="100" placeholder="Group name, e.g. Apples" autocomplete="off"
                           aria-label="Group name"
                           class="flex-1 min-w-[10rem] border-gray-300 rounded-md text-sm focus:ring-indigo-500 focus:border-indigo-500">
                    <datalist id="fv-groups-names">
                        @foreach(($groupNames ?? []) as $groupName)
                            <option value="{{ $groupName }}"></option>
                        @endforeach
                    </datalist>
                    <button type="button" id="fv-groups-save" disabled
                            class="px-3 py-2 bg-indigo-600 hover:bg-indigo-700 disabled:opacity-40 text-white rounded-md text-sm font-medium">Group</button>
                    <button type="button" id="fv-groups-remove" disabled
                            class="px-3 py-2 border border-gray-300 text-gray-700 hover:bg-gray-50 disabled:opacity-40 rounded-md text-sm font-medium">Remove from group</button>
                    <button type="button" id="fv-groups-done"
                            class="px-3 py-2 text-gray-600 hover:text-gray-900 text-sm font-medium">Done</button>
                </div>
                <p id="fv-groups-message" class="mt-2 text-sm text-red-600" role="alert" hidden></p>
            </div>

            @if($fruitProducts->count() === 0 && $vegetableProducts->count() === 0 && $barcodedProducts->count() === 0)
            <div class="bg-yellow-50 border-l-4 border-yellow-400 p-4">
                <div class="flex">
                    <div class="flex-shrink-0">
                        <svg class="h-5 w-5 text-yellow-400" fill="currentColor" viewBox="0 0 20 20">
                            <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
                        </svg>
                    </div>
                    <div class="ml-3">
                        <p class="text-sm text-yellow-700">
                            No F&V products with sales found in the selected period.
                            Try extending your date range.
                        </p>
                    </div>
                </div>
            </div>
            @endif
        </div>
    </div>

    @php
        // Monday of each week on the graphs, in the order the controller builds the labels.
        // Same for every product, so it is written once; a pressed point is looked up here.
        $chartWeekStarts = [];
        $chartWeek = $salesPeriod['start']->copy()->startOfWeek();
        while ($chartWeek <= $salesPeriod['end']) {
            $chartWeekStarts[] = $chartWeek->format('Y-m-d');
            $chartWeek->addWeek();
        }
    @endphp

    @push('scripts')
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const chartWeekStarts = @json($chartWeekStarts);
            // The first and last weeks on the graphs stop at the chosen sales period; the week
            // view shows the whole Monday-to-Sunday week, so say when the two can differ.
            const periodStart = @json($salesPeriod['start']->format('Y-m-d'));
            const periodEnd = @json($salesPeriod['end']->format('Y-m-d'));
            const periodLabel = @json($salesPeriod['start']->format('j M').' to '.$salesPeriod['end']->format('j M'));

            // Sorting is done by layoutGroups() further down, which also keeps each
            // hand-made group together and draws its total row.
            const sortSelect = document.getElementById('order-sort');
            if (sortSelect) {
                sortSelect.addEventListener('change', () => layoutGroups());
            }

            // Initialize mini charts - matching order system style
            document.querySelectorAll('canvas[id^="chart_"]').forEach(canvas => {
                const weekLabels = JSON.parse(canvas.dataset.weekLabels || '[]');
                const weekUnits = JSON.parse(canvas.dataset.weekUnits || '[]');
                const avgWeekly = parseFloat(canvas.dataset.avgWeekly) || 0;
                const peakWeekly = parseFloat(canvas.dataset.peakWeekly) || 0;
                // Dynamis invoices per week, aligned with weekLabels: null, or {units, text}.
                // units is the amount in the units the till sells (kg or pieces), null when unknown.
                const dynamisWeeks = JSON.parse(canvas.dataset.dynamisWeeks || '[]');
                const hasDynamis = dynamisWeeks.some(Boolean);

                // Create average line data (same value for each week)
                const averageLineData = weekLabels.map(() => avgWeekly);

                // Calculate chart max (ordered amounts share the sales scale)
                const salesMax = weekUnits.length ? Math.max(...weekUnits) : 0;
                const dynamisMax = Math.max(0, ...dynamisWeeks.filter(w => w && w.units !== null).map(w => w.units));
                const chartMax = Math.max(salesMax, avgWeekly, peakWeekly, dynamisMax, 1) * 1.15;
                // A docket whose amount in till units is unknown gets a short marker bar
                const markerValue = chartMax * 0.12;

                // Set point colors - grey for 0 sales, blue otherwise
                const primaryColor = 'rgb(59, 130, 246)';
                const greyColor = 'rgb(203, 213, 225)';
                const pointBackgroundColors = weekUnits.map(v => v === 0 ? greyColor : primaryColor);

                const datasets = [];
                if (hasDynamis) {
                    // Amber bars behind the sales line: what came from Dynamis that week
                    datasets.push({
                        type: 'bar',
                        label: 'Dynamis',
                        data: weekLabels.map((_, i) => dynamisWeeks[i] ? (dynamisWeeks[i].units ?? markerValue) : null),
                        backgroundColor: weekLabels.map((_, i) => dynamisWeeks[i] && dynamisWeeks[i].units === null ? 'rgba(245, 158, 11, 0.18)' : 'rgba(245, 158, 11, 0.35)'),
                        borderColor: 'rgb(217, 119, 6)',
                        borderWidth: 1,
                        maxBarThickness: 18,
                        barPercentage: 0.5,
                        order: 3
                    });
                }

                const chart = new Chart(canvas, {
                    type: 'line',
                    data: {
                        labels: weekLabels,
                        datasets: datasets.concat([
                            {
                                label: 'Average weekly',
                                data: averageLineData,
                                borderColor: 'rgba(100, 116, 139, 0.7)',
                                borderWidth: 1.5,
                                borderDash: [6, 4],
                                pointRadius: 0,
                                pointHoverRadius: 0,
                                fill: false,
                                tension: 0,
                                order: 1
                            },
                            {
                                label: 'Sales',
                                data: weekUnits,
                                backgroundColor: 'rgba(59, 130, 246, 0.2)',
                                borderColor: primaryColor,
                                borderWidth: 2,
                                pointBackgroundColor: pointBackgroundColors,
                                pointBorderColor: 'white',
                                pointBorderWidth: 1,
                                pointRadius: 4,
                                pointHoverRadius: 6,
                                fill: true,
                                tension: 0.3,
                                order: 2
                            }
                        ])
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        layout: { padding: 0 },
                        interaction: {
                            mode: 'index',
                            intersect: false
                        },
                        plugins: {
                            legend: { display: false },
                            tooltip: {
                                enabled: true,
                                backgroundColor: 'rgba(0, 0, 0, 0.8)',
                                padding: 10,
                                cornerRadius: 4,
                                titleFont: { size: 12, weight: 'bold' },
                                bodyFont: { size: 12 },
                                displayColors: false,
                                callbacks: {
                                    label: function(context) {
                                        // The Christmas sales toggle puts its weeks in front of the recent ones.
                                        const shift = context.chart.$christmasShift || 0;
                                        if (context.dataset.$extraPeriod) {
                                            if (context.parsed.y === null) return null;
                                            return parseFloat(context.parsed.y.toFixed(2)) + ' units sold';
                                        }
                                        if (context.dataIndex < shift || context.parsed.y === null) return null;
                                        if (context.dataset.label === 'Dynamis') {
                                            const w = dynamisWeeks[context.dataIndex - shift];
                                            return w ? 'Ordered from Dynamis: ' + w.text + (w.units === null ? ' (till units unknown)' : '') : null;
                                        }
                                        if (context.dataset.label === 'Average weekly') {
                                            return `Avg weekly: ${avgWeekly.toFixed(1)} units`;
                                        }
                                        if (context.dataset.label === 'Sales') {
                                            const value = parseFloat(context.parsed.y.toFixed(2));
                                            if (value === 0) {
                                                return '0 units sold';
                                            }
                                            return value + ' units sold';
                                        }
                                        return null;
                                    }
                                }
                            }
                        },
                        scales: {
                            x: {
                                display: true,
                                // Half a slot of room at each end, so a bar is never clipped
                                // and a one-week chart sits in the middle (a line chart leaves this off)
                                offset: true,
                                grid: { display: false },
                                ticks: {
                                    font: { size: 9 },
                                    color: 'rgb(107, 114, 128)'
                                }
                            },
                            y: {
                                display: false,
                                beginAtZero: true,
                                max: chartMax
                            }
                        }
                    }
                });

                // Press a week: its sales day by day and hour by hour, fetched on the press.
                canvas.addEventListener('click', function(e) {
                    const productId = canvas.dataset.productId;
                    if (!productId || typeof window.showSalesChartModal !== 'function') return;

                    const hit = chart.getElementsAtEventForMode(e, 'index', { intersect: false }, false);
                    // With the Christmas sales toggle on, its weeks come first on the chart.
                    const shift = chart.$christmasShift || 0;
                    const index = hit.length ? hit[0].index : null;
                    const christmasWeek = index !== null && index < shift;
                    const weekStart = index === null ? null
                        : christmasWeek ? (chart.$christmasWeekStarts || [])[index] || null
                        : chartWeekStarts[index - shift];
                    const options = {};
                    if (weekStart && christmasWeek) {
                        options.weekStart = weekStart;
                    } else if (weekStart) {
                        options.weekStart = weekStart;
                        const lastDay = new Date(weekStart + 'T00:00:00');
                        lastDay.setDate(lastDay.getDate() + 6);
                        const weekEnd = lastDay.getFullYear() + '-' + String(lastDay.getMonth() + 1).padStart(2, '0') + '-' + String(lastDay.getDate()).padStart(2, '0');
                        if (weekStart < periodStart || weekEnd > periodEnd) {
                            options.note = 'The order graph counts only ' + periodLabel + ', so its point for this week can be lower than the full week shown here.';
                        }
                    }
                    window.showSalesChartModal(productId, canvas.dataset.productName || 'Product', Math.max(chartWeekStarts.length, 8), options);
                });
            });

            // Christmas sales toggle: list fruit and veg that sold over the Christmas weeks but
            // has no row above (nothing sold in the chosen period), best seller last year first.
            const sectionNames = { SUB1: 'Fruit', SUB2: 'Vegetables', SUB3: 'Veg barcoded' };
            const editUrl = @json(route('fruit-veg.product.edit', '__CODE__'));
            const fmt = n => parseFloat((n || 0).toFixed(2)).toString();
            const cell = (tag, text, cls) => {
                const el = document.createElement(tag);
                el.textContent = text;
                el.className = cls;
                return el;
            };
            document.addEventListener('christmas-sales:change', function(e) {
                const box = document.getElementById('christmas-extras');
                const { on, data, wide } = e.detail;
                // Eight more weeks on every graph: give the graph column the room (the
                // charts follow their box), and hand it back when switched off.
                document.querySelectorAll('th.fv-chart-col').forEach(th => { th.style.width = wide ? '45%' : '320px'; });
                if (!on || !data) { box.hidden = true; return; }

                const onPage = new Set(Array.from(document.querySelectorAll('canvas[id^="chart_"]')).map(c => c.dataset.productId));
                const total = (id, year) => (data.products[id][year] || []).reduce((t, v) => t + (v || 0), 0);
                const latest = data.years[data.years.length - 1].year;
                const extras = Object.keys(data.products)
                    .filter(id => !onPage.has(id) && data.details[id])
                    .sort((a, b) => total(b, latest) - total(a, latest) || data.details[a].name.localeCompare(data.details[b].name));

                const head = document.getElementById('christmas-extras-head');
                const body = document.getElementById('christmas-extras-body');
                head.textContent = '';
                body.textContent = '';
                if (!extras.length) { box.hidden = true; return; }

                const th = 'px-4 py-2 text-xs font-medium text-gray-500 uppercase ';
                const headRow = document.createElement('tr');
                headRow.appendChild(cell('th', 'Product', th + 'text-left'));
                headRow.appendChild(cell('th', 'Section', th + 'text-left'));
                data.years.forEach(year => {
                    year.weeks.forEach(w => headRow.appendChild(cell('th', 'w/c ' + w.label + ' ' + year.year, th + 'text-right')));
                    headRow.appendChild(cell('th', year.year + ' total', th + 'text-right bg-emerald-50'));
                });
                head.appendChild(headRow);

                extras.forEach(id => {
                    const d = data.details[id];
                    const row = document.createElement('tr');
                    const name = document.createElement('td');
                    name.className = 'px-4 py-2';
                    const link = document.createElement('a');
                    link.href = editUrl.replace('__CODE__', encodeURIComponent(d.code));
                    link.target = '_blank';
                    link.rel = 'noopener';
                    link.className = 'font-medium text-indigo-600 hover:text-indigo-800';
                    // Names in the till can carry HTML entities and tags; show plain text.
                    const plain = document.createElement('textarea');
                    plain.innerHTML = d.name.replace(/<[^>]*>/g, '');
                    link.textContent = plain.value;
                    name.appendChild(link);
                    name.appendChild(cell('span', ' ' + d.code, 'text-xs text-gray-400'));
                    row.appendChild(name);
                    row.appendChild(cell('td', sectionNames[d.category] || d.category, 'px-4 py-2 text-gray-600'));
                    data.years.forEach(year => {
                        const weeks = data.products[id][year.year] || year.weeks.map(() => 0);
                        weeks.forEach(v => row.appendChild(cell('td', v ? fmt(v) : '–', 'px-4 py-2 text-right tabular-nums ' + (v ? 'text-gray-900' : 'text-gray-300'))));
                        row.appendChild(cell('td', fmt(total(id, year.year)), 'px-4 py-2 text-right tabular-nums font-semibold bg-emerald-50'));
                    });
                    body.appendChild(row);
                });

                document.getElementById('christmas-extras-title').textContent =
                    'Sold at Christmas, not in this sales period (' + extras.length + ')';
                box.hidden = false;
            });

            // ---- Hand-made product groups ("Apples") --------------------------------------
            // Each product row carries its group (data-group-id / data-group-name), the unit the
            // till sells it in and its figures. layoutGroups() sorts the rows, gathers each
            // group's rows together and adds a total row under them. It is built here, not on
            // the server, so saving a group redraws without losing the quantities typed in.
            const groupUrls = {
                store: @json(route('fruit-veg.orders.groups.store')),
                remove: @json(route('fruit-veg.orders.groups.remove')),
                item: @json(route('fruit-veg.orders.groups.update', '__ID__')),
            };
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
            const productRows = Array.from(document.querySelectorAll('tr.fv-product-row'));
            // The section each row belongs to; a group that spans two sections is shown in
            // the one holding most of it, and a row leaving a group goes back home.
            const homeBody = new Map(productRows.map(row => [row, row.parentElement]));
            const groupCharts = [];
            const unitShades = ['rgba(79, 70, 229, 0.75)', 'rgba(165, 180, 252, 0.95)', 'rgba(49, 46, 129, 0.55)', 'rgba(199, 210, 254, 0.95)'];
            let editingGroups = false;

            const rowKey = row => {
                const days = parseInt(row.dataset.dynamisLastDays);
                return {
                    name: row.querySelector('td:nth-child(2) a')?.textContent?.trim() || '',
                    sales: parseFloat(row.dataset.totalUnits) || 0,
                    days: Number.isNaN(days) ? -1 : days,
                };
            };
            const comparers = {
                name: (a, b) => a.name.localeCompare(b.name),
                // Longest since a Dynamis invoice first; never-on-an-invoice last.
                dynamis: (a, b) => b.days - a.days,
                sales: (a, b) => b.sales - a.sales,
            };
            // {kg: 84, each: 12} -> "84 kg + 12 each", biggest first
            const perUnitText = (sums, suffix = '') => Object.entries(sums)
                .sort((a, b) => b[1] - a[1])
                .map(([unit, value]) => fmt(value) + ' ' + unit + suffix)
                .join(' + ');
            const sumByUnit = (rows, valueOf) => rows.reduce((sums, row) => {
                const unit = row.dataset.unit || 'each';
                sums[unit] = (sums[unit] || 0) + valueOf(row);
                return sums;
            }, {});
            const orderedByUnit = rows => sumByUnit(rows, row => parseFloat(row.querySelector('.qty-input')?.value) || 0);

            function buildGroupRow(group) {
                const rows = group.rows;
                const tr = document.createElement('tr');
                tr.className = 'fv-group-total bg-indigo-50 border-l-4 border-indigo-500';
                tr.style.borderBottom = '3px solid rgb(129, 140, 248)';
                tr.dataset.groupId = group.id;

                tr.appendChild(cell('td', 'Σ', 'px-4 py-3 text-2xl font-bold text-indigo-400 text-center'));

                const nameCell = document.createElement('td');
                nameCell.className = 'px-4 py-3';
                nameCell.appendChild(cell('div', group.name + ' total', 'font-semibold text-indigo-900'));
                nameCell.appendChild(cell('div', rows.length + (rows.length === 1 ? ' product' : ' products') + ' above', 'text-sm text-indigo-700'));
                const tools = document.createElement('div');
                // Shown with a class, not the hidden attribute: Tailwind's display classes win over it
                tools.className = 'fv-group-tools mt-2 gap-3 text-sm ' + (editingGroups ? 'flex' : 'hidden');
                const rename = cell('button', 'Rename', 'text-indigo-700 hover:underline font-medium');
                rename.type = 'button';
                rename.addEventListener('click', () => {
                    const name = (window.prompt('New name for this group', group.name) || '').trim();
                    if (name && name !== group.name) {
                        saveGroups(groupUrls.item.replace('__ID__', group.id), 'PATCH', { name });
                    }
                });
                const ungroup = cell('button', 'Ungroup', 'text-red-700 hover:underline font-medium');
                ungroup.type = 'button';
                ungroup.addEventListener('click', () => {
                    if (window.confirm('Stop grouping "' + group.name + '"? Its products stay on the order.')) {
                        saveGroups(groupUrls.item.replace('__ID__', group.id), 'DELETE');
                    }
                });
                tools.appendChild(rename);
                tools.appendChild(ungroup);
                nameCell.appendChild(tools);
                tr.appendChild(nameCell);

                const totals = sumByUnit(rows, row => parseFloat(row.dataset.totalUnits) || 0);
                const averages = sumByUnit(rows, row => parseFloat(row.dataset.avgWeekly) || 0);
                const salesCell = document.createElement('td');
                salesCell.className = 'px-4 py-3 text-center';
                salesCell.appendChild(cell('div', perUnitText(totals), 'fv-group-sold text-xl font-bold text-indigo-700'));
                salesCell.appendChild(cell('div', 'total sold', 'text-xs text-gray-500 mb-1'));
                salesCell.appendChild(cell('div', 'avg ' + perUnitText(averages, '/wk'), 'mt-2 text-xs text-gray-600'));
                tr.appendChild(salesCell);

                // Weekly sales of the whole group, one stacked bar per week, a shade per unit
                const chartCell = document.createElement('td');
                chartCell.className = 'px-4 py-3';
                const chartBox = document.createElement('div');
                chartBox.className = 'mx-auto';
                chartBox.style.cssText = 'height: 110px; max-width: 680px;';
                const canvas = document.createElement('canvas');
                canvas.id = 'groupchart_' + group.id;
                canvas.className = 'w-full h-full';
                chartBox.appendChild(canvas);
                chartCell.appendChild(chartBox);
                tr.appendChild(chartCell);

                const orderCell = document.createElement('td');
                orderCell.className = 'px-4 py-3 text-center';
                orderCell.appendChild(cell('div', 'Ordering', 'text-[11px] font-semibold text-gray-500 uppercase tracking-wide'));
                orderCell.appendChild(cell('div', perUnitText(orderedByUnit(rows)), 'fv-group-ordering mt-1 text-xl font-bold text-purple-700'));
                orderCell.appendChild(cell('div', 'across the group', 'text-xs text-gray-500'));
                tr.appendChild(orderCell);

                return { tr, canvas };
            }

            function drawGroupChart(canvas, rows) {
                const charts = rows.map(row => row.querySelector('canvas[id^="chart_"]')).filter(Boolean);
                if (!charts.length || typeof Chart === 'undefined') return;
                const labels = JSON.parse(charts[0].dataset.weekLabels || '[]');
                const weekly = {};
                rows.forEach(row => {
                    const source = row.querySelector('canvas[id^="chart_"]');
                    const units = JSON.parse(source?.dataset.weekUnits || '[]');
                    const unit = row.dataset.unit || 'each';
                    weekly[unit] = weekly[unit] || labels.map(() => 0);
                    units.forEach((value, i) => { weekly[unit][i] = (weekly[unit][i] || 0) + (value || 0); });
                });
                groupCharts.push(new Chart(canvas, {
                    type: 'bar',
                    data: {
                        labels,
                        datasets: Object.keys(weekly).map((unit, i) => ({
                            label: unit,
                            data: weekly[unit],
                            backgroundColor: unitShades[i % unitShades.length],
                            maxBarThickness: 34,
                        })),
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        animation: false,
                        interaction: { mode: 'index', intersect: false },
                        plugins: {
                            legend: { display: false },
                            tooltip: {
                                displayColors: Object.keys(weekly).length > 1,
                                callbacks: { label: context => fmt(context.parsed.y) + ' ' + context.dataset.label + ' sold' },
                            },
                        },
                        scales: {
                            x: { stacked: true, grid: { display: false }, ticks: { font: { size: 9 }, color: 'rgb(107, 114, 128)' } },
                            y: { stacked: true, display: false, beginAtZero: true },
                        },
                    },
                }));
            }

            function layoutGroups() {
                const compare = comparers[sortSelect?.value] || comparers.sales;

                groupCharts.splice(0).forEach(chart => chart.destroy());
                document.querySelectorAll('tr.fv-group-total').forEach(tr => tr.remove());

                const groups = new Map();
                productRows.forEach(row => {
                    const id = row.dataset.groupId;
                    row.style.borderLeftColor = id ? 'rgb(129, 140, 248)' : '';
                    if (!id) return;
                    if (!groups.has(id)) groups.set(id, { id, name: row.dataset.groupName || 'Group', rows: [] });
                    groups.get(id).rows.push(row);
                });

                // One block per ungrouped row, one per group, placed in a section
                const blocks = new Map();
                const addBlock = (body, block) => blocks.set(body, (blocks.get(body) || []).concat([block]));
                productRows.filter(row => !row.dataset.groupId).forEach(row => addBlock(homeBody.get(row), { ...rowKey(row), rows: [row] }));
                groups.forEach(group => {
                    const counts = new Map();
                    group.rows.forEach(row => counts.set(homeBody.get(row), (counts.get(homeBody.get(row)) || 0) + 1));
                    const body = Array.from(counts.entries()).sort((a, b) => b[1] - a[1])[0][0];
                    const keys = group.rows.map(rowKey);
                    group.rows.sort((a, b) => compare(rowKey(a), rowKey(b)));
                    addBlock(body, {
                        name: group.name,
                        sales: keys.reduce((sum, key) => sum + key.sales, 0),
                        days: Math.max(...keys.map(key => key.days)),
                        rows: group.rows,
                        group,
                    });
                });

                const pending = [];
                blocks.forEach((list, body) => {
                    list.sort(compare).forEach(block => {
                        block.rows.forEach(row => body.appendChild(row));
                        if (block.group) {
                            const built = buildGroupRow(block.group);
                            body.appendChild(built.tr);
                            pending.push([built.canvas, block.group.rows]);
                        }
                    });
                });
                // Drawn once the rows are in the page, so each chart can measure its box
                pending.forEach(([canvas, rows]) => drawGroupChart(canvas, rows));
            }

            function refreshOrdering() {
                document.querySelectorAll('tr.fv-group-total').forEach(tr => {
                    const rows = productRows.filter(row => row.dataset.groupId === tr.dataset.groupId);
                    tr.querySelector('.fv-group-ordering').textContent = perUnitText(orderedByUnit(rows));
                });
            }
            document.addEventListener('input', e => { if (e.target.classList?.contains('qty-input')) refreshOrdering(); });
            // The − and + buttons set the input themselves (order-table partial); this runs after them.
            document.addEventListener('click', e => { if (e.target.closest?.('.qty-decrease, .qty-increase')) refreshOrdering(); });

            // -- Editing --
            const groupsBar = document.getElementById('fv-groups-bar');
            const groupsEdit = document.getElementById('fv-groups-edit');
            const groupsName = document.getElementById('fv-groups-name');
            const groupsSave = document.getElementById('fv-groups-save');
            const groupsRemove = document.getElementById('fv-groups-remove');
            const groupsMessage = document.getElementById('fv-groups-message');
            const picked = () => productRows.filter(row => row.querySelector('.fv-group-pick')?.checked);

            function refreshGroupsBar() {
                const rows = picked();
                document.getElementById('fv-groups-count').textContent = rows.length
                    ? rows.length + ' selected'
                    : 'Tick the products to group';
                groupsSave.disabled = !rows.length || !groupsName.value.trim();
                groupsRemove.disabled = !rows.some(row => row.dataset.groupId);
            }

            function setEditingGroups(on) {
                editingGroups = on;
                groupsEdit.setAttribute('aria-pressed', on ? 'true' : 'false');
                groupsEdit.textContent = on ? 'Done editing groups' : 'Edit groups';
                groupsEdit.classList.toggle('bg-indigo-600', on);
                groupsEdit.classList.toggle('text-white', on);
                groupsEdit.classList.toggle('text-indigo-700', !on);
                groupsEdit.classList.toggle('hover:bg-indigo-50', !on);
                groupsBar.hidden = !on;
                groupsMessage.hidden = true;
                productRows.forEach(row => {
                    const box = row.querySelector('.fv-group-pick');
                    if (!box) return;
                    box.classList.toggle('hidden', !on);
                    if (!on) box.checked = false;
                });
                document.querySelectorAll('.fv-group-tools').forEach(tools => {
                    tools.classList.toggle('hidden', !on);
                    tools.classList.toggle('flex', on);
                });
                refreshGroupsBar();
            }

            // Every save answers with the whole product => group map; redraw from it.
            async function saveGroups(url, method, body) {
                groupsMessage.hidden = true;
                try {
                    const response = await fetch(url, {
                        method,
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                        body: body ? JSON.stringify(body) : undefined,
                    });
                    const json = await response.json().catch(() => ({}));
                    if (!response.ok) {
                        const first = json.errors ? Object.values(json.errors)[0]?.[0] : null;
                        throw new Error(first || json.message || 'Could not save the group.');
                    }
                    const map = json.groups || {};
                    productRows.forEach(row => {
                        const group = map[row.dataset.productId];
                        row.dataset.groupId = group ? group.id : '';
                        row.dataset.groupName = group ? group.name : '';
                        const box = row.querySelector('.fv-group-pick');
                        if (box) box.checked = false;
                    });
                    const names = Array.from(new Set(Object.values(map).map(group => group.name))).sort();
                    const list = document.getElementById('fv-groups-names');
                    list.textContent = '';
                    names.forEach(name => { const option = document.createElement('option'); option.value = name; list.appendChild(option); });
                    groupsName.value = '';
                    layoutGroups();
                    refreshGroupsBar();
                } catch (error) {
                    groupsMessage.textContent = error.message;
                    groupsMessage.hidden = false;
                }
            }

            if (groupsEdit) {
                groupsEdit.addEventListener('click', () => setEditingGroups(!editingGroups));
                document.getElementById('fv-groups-done').addEventListener('click', () => setEditingGroups(false));
                document.addEventListener('change', e => { if (e.target.classList?.contains('fv-group-pick')) refreshGroupsBar(); });
                groupsName.addEventListener('input', refreshGroupsBar);
                groupsName.addEventListener('keydown', e => { if (e.key === 'Enter' && !groupsSave.disabled) groupsSave.click(); });
                groupsSave.addEventListener('click', () => saveGroups(groupUrls.store, 'POST', {
                    name: groupsName.value.trim(),
                    product_ids: picked().map(row => row.dataset.productId),
                }));
                groupsRemove.addEventListener('click', () => saveGroups(groupUrls.remove, 'POST', {
                    product_ids: picked().filter(row => row.dataset.groupId).map(row => row.dataset.productId),
                }));
            }

            layoutGroups();
        });
    </script>
    @endpush

    {{-- This page loads Chart.js itself (above). --}}
    <x-sales-chart-modal :load-chart="false" />
</x-admin-layout>
