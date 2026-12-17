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
                <x-christmas-sales-toggle :urls="[route('fruit-veg.orders.christmas-sales')]" class="rounded-lg font-medium" />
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

            // Client-side sorting
            const sortSelect = document.getElementById('order-sort');
            if (sortSelect) {
                sortSelect.addEventListener('change', function() {
                    const sortBy = this.value;

                    // Sort each category table
                    document.querySelectorAll('table tbody:not(#christmas-extras-body)').forEach(tbody => {
                        const rows = Array.from(tbody.querySelectorAll('tr'));

                        rows.sort((a, b) => {
                            if (sortBy === 'name') {
                                const nameA = a.querySelector('td:nth-child(2) a')?.textContent?.trim() || '';
                                const nameB = b.querySelector('td:nth-child(2) a')?.textContent?.trim() || '';
                                return nameA.localeCompare(nameB);
                            } else if (sortBy === 'dynamis') {
                                // Longest since a Dynamis invoice first; never-on-an-invoice rows last.
                                const days = r => {
                                    const v = parseInt(r.dataset.dynamisLastDays);
                                    return Number.isNaN(v) ? -1 : v;
                                };
                                return days(b) - days(a);
                            } else {
                                // Sort by sales (descending)
                                const salesA = parseInt(a.querySelector('td:nth-child(3) .text-2xl')?.textContent?.replace(/,/g, '') || '0');
                                const salesB = parseInt(b.querySelector('td:nth-child(3) .text-2xl')?.textContent?.replace(/,/g, '') || '0');
                                return salesB - salesA;
                            }
                        });

                        // Re-append rows in sorted order
                        rows.forEach(row => tbody.appendChild(row));
                    });
                });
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
                                        if (String(context.dataset.label || '').startsWith('Christmas ')) {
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
                const { on, data } = e.detail;
                // Eight more weeks on every graph: give the graph column the room (the
                // charts follow their box), and hand it back when switched off.
                document.querySelectorAll('th.fv-chart-col').forEach(th => { th.style.width = on && data ? '45%' : '320px'; });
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
        });
    </script>
    @endpush

    {{-- This page loads Chart.js itself (above). --}}
    <x-sales-chart-modal :load-chart="false" />
</x-admin-layout>
