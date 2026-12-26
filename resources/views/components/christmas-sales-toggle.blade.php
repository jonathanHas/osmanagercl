{{-- Opt-in Christmas sales: the last two Christmases' weekly units plotted before the recent --}}
{{-- weeks on every product chart (a gap and a colour per year), plus a totals line under --}}
{{-- each product. Off by default; the choice is remembered per browser. --}}
{{-- Data: the orders.christmas-sales endpoints in $urls (one per order on the page). --}}
{{-- Charts: canvas.sales-sparkline[data-product] and any other canvas[data-product-id] (the --}}
{{-- review table's window.productCharts, the F&V order review's charts). --}}
{{-- Pages that need more (F&V lists Christmas sellers missing from the page) listen for the --}}
{{-- document event "christmas-sales:change", detail { on, data }. --}}
{{-- Text: every element carrying data-christmas-product="<product id>". --}}
{{-- $rangeUrls (optional, the range-sales endpoints) adds a "Date range" button: any dates the --}}
{{-- buyer picks, plotted the same way in teal, alongside Christmas or alone. Not remembered. --}}
{{-- Every series added to a chart carries $extraPeriod (and $icon); tooltips test that flag. --}}
@props(['urls', 'rangeUrls' => []])

@php
    $buttonClass = 'inline-flex items-center gap-2 rounded px-4 py-2 text-sm font-bold border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 aria-pressed:border-emerald-600 aria-pressed:bg-emerald-50 aria-pressed:text-emerald-800';
    $rangeButtonClass = 'inline-flex items-center gap-2 rounded px-4 py-2 text-sm font-bold border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 aria-pressed:border-teal-600 aria-pressed:bg-teal-50 aria-pressed:text-teal-800';
    $rangeUrls = array_values((array) $rangeUrls);
@endphp

<button type="button"
        data-christmas-toggle
        data-urls="{{ json_encode(array_values((array) $urls)) }}"
        aria-pressed="false"
        title="Plot the last two Christmases' weekly sales before the recent weeks on every chart"
        {{ $attributes->merge(['class' => $buttonClass]) }}>
    <span aria-hidden="true">🎄</span>
    <span data-christmas-label>Christmas sales</span>
</button>

@if($rangeUrls !== [])
    {{-- Any dates the buyer picks, plotted the same way. Not remembered: it lasts for the page view. --}}
    <div class="relative" data-range-box>
        <button type="button"
                data-range-toggle
                data-urls="{{ json_encode($rangeUrls) }}"
                aria-pressed="false"
                aria-expanded="false"
                title="Plot the weekly sales of any dates you pick before the recent weeks on every chart"
                {{ $attributes->merge(['class' => $rangeButtonClass]) }}>
            <span aria-hidden="true">📅</span>
            <span data-range-label>Date range</span>
        </button>
        <form data-range-panel hidden
              class="absolute right-0 top-full z-30 mt-2 w-64 rounded-lg border border-gray-200 bg-white p-3 text-left text-sm font-normal text-gray-700 shadow-lg">
            <label class="block text-xs font-medium text-gray-600">From
                <input type="date" data-range-from required class="mt-1 block w-full rounded border-gray-300 text-sm">
            </label>
            <label class="mt-2 block text-xs font-medium text-gray-600">To
                <input type="date" data-range-to required class="mt-1 block w-full rounded border-gray-300 text-sm">
            </label>
            <p class="mt-2 text-xs text-gray-500">Shown as whole weeks (Monday to Sunday), up to {{ \App\Services\SalesRangeService::MAX_WEEKS }} weeks.</p>
            <p class="mt-2 text-xs text-red-600" data-range-error hidden></p>
            <div class="mt-3 flex justify-between gap-2">
                <button type="button" data-range-clear class="rounded border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">Clear</button>
                <button type="submit" data-range-show class="rounded bg-teal-600 px-3 py-1.5 text-sm font-bold text-white hover:bg-teal-700">Show</button>
            </div>
        </form>
    </div>
@endif

@once
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const button = document.querySelector('[data-christmas-toggle]');
    if (!button) return;

    const STORAGE_KEY = 'orders.christmasSales';
    const urls = JSON.parse(button.dataset.urls || '[]');
    const label = button.querySelector('[data-christmas-label]');
    const slots = () => document.querySelectorAll('[data-christmas-product]');
    // Oldest Christmas first, as plotted: amber for the older year, red for the latest.
    const COLOURS = [
        { line: 'rgb(217, 119, 6)', fill: 'rgba(217, 119, 6, 0.15)' },
        { line: 'rgb(220, 38, 38)', fill: 'rgba(220, 38, 38, 0.15)' },
    ];
    const RANGE_COLOUR = { line: 'rgb(13, 148, 136)', fill: 'rgba(13, 148, 136, 0.15)' };
    // Department lines keep the colours the review chart already gives them.
    const DEPARTMENTS = [
        { key: 'coffee', name: 'to coffee', icon: '☕', line: 'rgb(168, 85, 247)', dash: [] },
        { key: 'kitchen', name: 'to kitchen', icon: '🍳', line: 'rgb(249, 115, 22)', dash: [4, 2] },
    ];
    // Christmas payload once loaded, and whether it is switched on.
    let data = null;
    let loading = null;
    let christmasOn = false;
    // The picked date range's payload while one is showing.
    let range = null;

    const units = (n) => Number.isInteger(n) ? String(n) : n.toFixed(2).replace(/0+$/, '').replace(/\.$/, '');
    const sum = (arr) => (arr || []).reduce((t, v) => t + (v || 0), 0);
    const getJson = (u) => fetch(u, { headers: { Accept: 'application/json' } }).then(async (r) => {
        if (!r.ok) {
            const body = await r.json().catch(() => ({}));
            throw new Error(Object.values(body.errors || {})[0]?.[0] || 'HTTP ' + r.status);
        }
        return r.json();
    });
    const mergeInternal = (payloads) => Object.fromEntries(DEPARTMENTS.map((d) => [d.key, Object.assign({}, ...payloads.map((p) => p.internal?.[d.key] || {}))]));

    // Merge the per-order payloads: same years and window, disjoint-or-equal products.
    const load = () => loading ??= Promise.all(urls.map(getJson)).then((payloads) => {
        data = {
            years: payloads[0]?.years ?? [],
            window: payloads[0]?.window ?? '',
            products: Object.assign({}, ...payloads.map((p) => p.products)),
            details: Object.assign({}, ...payloads.map((p) => p.details || {})),
            // What went to the Coffee and Kitchen departments; "products" is till sales only.
            internal: mergeInternal(payloads),
        };
        return data;
    });

    // ---- periods ------------------------------------------------------------
    // What is plotted in front of the recent weeks: each Christmas and the picked range are
    // one period (a block of weeks in its own colour), in time order.
    const periods = () => {
        const list = [];
        if (christmasOn && data) {
            data.years.forEach((year, i) => list.push({
                kind: 'christmas',
                name: 'Christmas ' + year.year,
                short: String(year.year),
                icon: '🎄',
                colour: COLOURS[i % COLOURS.length],
                weeks: year.weeks.map((w) => ({ start: w.start, label: w.label + ' ' + year.year })),
                values: (productId) => data.products[productId]?.[year.year],
                internal: (key, productId) => data.internal[key][productId]?.[year.year],
            }));
        }
        if (range) {
            list.push({
                kind: 'range',
                name: range.period.label,
                short: range.period.label,
                icon: '📅',
                colour: RANGE_COLOUR,
                weeks: range.period.weeks.map((w) => ({ start: w.start, label: w.label + ' ' + w.start.slice(0, 4) })),
                values: (productId) => range.products[productId],
                internal: (key, productId) => range.internal[key][productId],
            });
        }
        return list.sort((a, b) => a.weeks[0].start.localeCompare(b.weeks[0].start));
    };

    // ---- charts -------------------------------------------------------------
    // Every product chart on the page: the comparison sparklines (canvas.sales-sparkline[data-product])
    // and the full-size charts (canvas[data-product-id]: the review table keeps its own in
    // window.productCharts by item id, the F&V order review is found through Chart.js).
    const charts = () => {
        const found = [];
        document.querySelectorAll('canvas.sales-sparkline[data-product]').forEach((canvas) => {
            const chart = window.Chart?.getChart(canvas);
            if (chart) found.push({ chart, productId: canvas.dataset.product, sparkline: true });
        });
        document.querySelectorAll('canvas[data-product-id]:not(.sales-sparkline)').forEach((canvas) => {
            const chart = (canvas.dataset.itemId && window.productCharts?.[canvas.dataset.itemId]) || window.Chart?.getChart(canvas);
            if (chart && canvas.dataset.productId) found.push({ chart, productId: canvas.dataset.productId, sparkline: false });
        });
        return found;
    };

    // Per-point style arrays (point colours, radii) are index-aligned with the labels, so
    // they shift with the data and are trimmed back with it.
    // A dash pattern is an array too, and as long as the labels on a two-week chart.
    const perIndexKeys = (dataset, length) => Object.keys(dataset).filter((k) => k !== 'borderDash' && Array.isArray(dataset[k]) && dataset[k].length === length);
    // Series this script added; the pages' tooltip callbacks read the same flag.
    const isExtra = (dataset) => dataset.$extraPeriod === true;
    const base = (chart) => chart.$christmasBase ??= { yMax: chart.options.scales?.y?.max };

    // Undo extend() on the chart as it is now, not as it was when switched on: the review
    // page moves its stock points while the toggle is on, and those must survive.
    const restore = (chart) => {
        const shift = chart.$christmasShift || 0;
        if (shift > 0) {
            chart.data.labels = chart.data.labels.slice(shift);
            chart.data.datasets.forEach((ds) => (chart.$christmasShifted?.get(ds) || []).forEach((k) => { ds[k] = ds[k].slice(shift); }));
        }
        chart.data.datasets = chart.data.datasets.filter((ds) => !isExtra(ds));
        chart.$christmasShift = 0;
        chart.$christmasShifted = null;
        chart.$christmasWeekStarts = null;
        if (chart.options.scales?.y) chart.options.scales.y.max = base(chart).yMax;
    };

    // Prepend, in time order: each period's weeks then a gap, then the chart's own recent
    // weeks. Each period is its own series so the gap and colour separate them; the existing
    // series shift right by the same number of columns.
    const extend = ({ chart, productId, sparkline }, list) => {
        restore(chart);
        const labels = [];
        // Monday of each prepended column (null for a gap), for pages that open a week on a press.
        const weekStarts = [];
        const extra = [];
        let peak = 0;

        list.forEach((period) => {
            const values = period.values(productId) || period.weeks.map(() => 0);
            const offset = labels.length;
            labels.push(...period.weeks.map((w) => w.label), '');
            weekStarts.push(...period.weeks.map((w) => w.start), null);
            peak = Math.max(peak, ...values);
            const colour = period.colour;
            extra.push({
                label: period.name,
                $extraPeriod: true,
                $icon: period.icon,
                data: new Array(offset).fill(null).concat(values),
                borderColor: colour.line,
                backgroundColor: colour.fill,
                pointBackgroundColor: colour.line,
                pointBorderColor: colour.line,
                borderWidth: sparkline ? 1.5 : 2,
                pointRadius: sparkline ? 0 : 3,
                pointHoverRadius: sparkline ? 3 : 5,
                cubicInterpolationMode: 'monotone',
                fill: sparkline ? true : { target: 'origin', above: colour.fill, below: 'transparent' },
                spanGaps: false,
                clip: false,
                order: 1,
            });
            // The recent weeks split out what went to coffee and the kitchen; do the same here.
            DEPARTMENTS.forEach((dept) => {
                const deptValues = period.internal(dept.key, productId);
                if (sparkline || !deptValues || sum(deptValues) <= 0) return;
                peak = Math.max(peak, ...deptValues);
                extra.push({
                    label: period.name + ' · ' + dept.name,
                    $extraPeriod: true,
                    $icon: period.icon,
                    data: new Array(offset).fill(null).concat(deptValues),
                    borderColor: dept.line,
                    backgroundColor: 'transparent',
                    pointBackgroundColor: dept.line,
                    pointBorderColor: dept.line,
                    borderWidth: 2,
                    borderDash: dept.dash,
                    pointRadius: 3,
                    pointHoverRadius: 5,
                    cubicInterpolationMode: 'monotone',
                    fill: false,
                    spanGaps: false,
                    clip: false,
                    order: 1,
                });
            });
        });

        const shift = labels.length;
        const baseLength = chart.data.labels.length;
        chart.$christmasShifted = new Map();
        chart.data.datasets.forEach((ds) => {
            const keys = perIndexKeys(ds, baseLength);
            chart.$christmasShifted.set(ds, keys);
            keys.forEach((k) => {
                // Data gets nulls (nothing drawn there); style arrays repeat their first value.
                ds[k] = new Array(shift).fill(k === 'data' ? null : ds[k][0]).concat(ds[k]);
            });
        });
        chart.$christmasShift = shift;
        chart.$christmasWeekStarts = weekStarts;
        chart.data.datasets.push(...extra);
        chart.data.labels = labels.concat(chart.data.labels);
        fitScale(chart, peak);
        chart.update('none');
    };

    // The review chart pins its y axis (the sparkline auto-scales). Where the page offers its
    // own rescale (review table), use it so quantity changes and this toggle agree; otherwise
    // lift the pinned max when an added week was higher than the recent peak.
    const fitScale = (chart, peak) => {
        if (typeof window.rescaleProductChart === 'function' && !chart.canvas.classList.contains('sales-sparkline')) {
            window.rescaleProductChart(chart);
            return;
        }
        const b = base(chart);
        if (chart.options.scales?.y && typeof b.yMax === 'number' && peak * 1.15 > b.yMax) {
            chart.options.scales.y.max = peak * 1.15;
        }
    };

    // The sparkline is sized for 8-10 weeks; give the extra columns room. The
    // sparkline component says which widths to switch between.
    const widenSparklines = (on) => {
        document.querySelectorAll('canvas.sales-sparkline[data-product]').forEach((canvas) => {
            const box = canvas.parentElement;
            const narrow = box.dataset.sparklineWidth;
            const wide = box.dataset.sparklineWideWidth;
            if (!narrow || !wide) return;
            box.classList.toggle(narrow, !on);
            box.classList.toggle(wide, on);
        });
    };

    // ---- text line ------------------------------------------------------------
    // One part per source under each product: "🎄 2024: 8 · 2025: 6 + ☕ 195" for Christmas,
    // "📅 1 Jun – 28 Jun 2026: 12" for the picked range. Till sales, then what each department took.
    const textPart = (slot, productId, icon, group, colourClass, title) => {
        const internal = (p) => DEPARTMENTS
            .map((d) => ({ d, total: sum(p.internal(d.key, productId)) }))
            .filter((x) => x.total > 0);
        const any = group.some((p) => sum(p.values(productId)) > 0 || internal(p).length > 0);
        const part = document.createElement('span');
        // A line each where the slot is a block under the product; side by side where it is inline.
        part.className = (slot.tagName === 'DIV' ? 'block ' : 'mr-3 ') + (any ? colourClass : 'text-gray-400');
        part.title = title;
        const tag = document.createElement('span');
        tag.className = 'font-medium';
        tag.textContent = icon + ' ';
        part.appendChild(tag);
        part.appendChild(document.createTextNode(any
            ? group.map((p) => p.short + ': ' + units(sum(p.values(productId))) + internal(p).map((x) => ' + ' + x.d.icon + ' ' + units(x.total)).join('')).join(' · ')
            : 'no sales ' + group.map((p) => p.short).join('/')));
        return part;
    };

    // Redraw everything from what is switched on now.
    const apply = () => {
        const list = periods();
        const on = list.length > 0;
        const christmas = list.filter((p) => p.kind === 'christmas');
        const picked = list.filter((p) => p.kind === 'range');

        slots().forEach((slot) => {
            const productId = slot.dataset.christmasProduct;
            slot.textContent = '';
            slot.removeAttribute('title');
            if (christmas.length) {
                slot.appendChild(textPart(slot, productId, '🎄', christmas, 'text-emerald-700',
                    'Units sold over the ' + christmas[0].weeks.length + ' weeks around ' + data.window + ' in each year. Till sales first; ☕ went to coffee, 🍳 to the kitchen.'));
            }
            if (picked.length) {
                slot.appendChild(textPart(slot, productId, '📅', picked, 'text-teal-700',
                    'Units sold over the ' + picked[0].weeks.length + ' whole weeks covering ' + picked[0].name + '. Till sales first; ☕ went to coffee, 🍳 to the kitchen.'));
            }
            slot.hidden = !on;
        });
        widenSparklines(on);
        charts().forEach((entry) => {
            if (on) return extend(entry, list);
            const chart = entry.chart;
            if (!chart.$christmasShift) return;
            restore(chart);
            // Quantities may have changed while the toggle was on; refit rather than
            // trusting the max saved when it was switched on.
            if (typeof window.rescaleProductChart === 'function' && !chart.canvas.classList.contains('sales-sparkline')) {
                window.rescaleProductChart(chart);
            }
            chart.update('none');
        });
        // "on" and "data" are Christmas only (the F&V page lists Christmas sellers from them);
        // "wide" says whether anything at all is plotted in front of the recent weeks.
        document.dispatchEvent(new CustomEvent('christmas-sales:change', { detail: { on: christmasOn && !!data, data, wide: on } }));
    };

    // ---- Christmas toggle -------------------------------------------------------
    const setOn = async (on) => {
        button.setAttribute('aria-pressed', on ? 'true' : 'false');
        try { localStorage.setItem(STORAGE_KEY, on ? '1' : '0'); } catch (e) { /* private mode */ }
        christmasOn = on;
        if (!on) {
            label.textContent = 'Christmas sales';
            return apply();
        }
        label.textContent = 'Loading…';
        try {
            await load();
            if (!christmasOn) return;
            label.textContent = 'Christmas sales (' + data.years.map((y) => y.year).join(', ') + ')';
            apply();
        } catch (e) {
            loading = null;
            label.textContent = 'Christmas sales (failed to load)';
        }
    };

    button.addEventListener('click', () => setOn(button.getAttribute('aria-pressed') !== 'true'));

    // ---- date range -------------------------------------------------------------
    const rangeButton = document.querySelector('[data-range-toggle]');
    if (rangeButton) {
        const rangeUrls = JSON.parse(rangeButton.dataset.urls || '[]');
        const box = rangeButton.closest('[data-range-box]');
        const panel = box.querySelector('[data-range-panel]');
        const rangeLabel = rangeButton.querySelector('[data-range-label]');
        const from = panel.querySelector('[data-range-from]');
        const to = panel.querySelector('[data-range-to]');
        const error = panel.querySelector('[data-range-error]');
        const show = panel.querySelector('[data-range-show]');
        // Only the latest request counts if the dates are changed while one is in flight.
        let request = 0;

        const open = (on) => {
            panel.hidden = !on;
            rangeButton.setAttribute('aria-expanded', on ? 'true' : 'false');
            if (on) from.focus();
        };
        const fail = (message) => {
            error.textContent = message;
            error.hidden = !message;
        };

        rangeButton.addEventListener('click', () => open(panel.hidden));
        document.addEventListener('click', (e) => { if (!panel.hidden && !box.contains(e.target)) open(false); });
        document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !panel.hidden) open(false); });
        from.addEventListener('change', () => { to.min = from.value; });

        panel.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (from.value > to.value) return fail('The To date is before the From date.');
            fail('');
            const mine = ++request;
            show.disabled = true;
            show.textContent = 'Loading…';
            try {
                const query = '?from=' + encodeURIComponent(from.value) + '&to=' + encodeURIComponent(to.value);
                const payloads = await Promise.all(rangeUrls.map((u) => getJson(u + query)));
                if (mine !== request) return;
                range = {
                    period: payloads[0].period,
                    products: Object.assign({}, ...payloads.map((p) => p.products)),
                    internal: mergeInternal(payloads),
                };
                rangeLabel.textContent = range.period.label;
                rangeButton.setAttribute('aria-pressed', 'true');
                open(false);
                apply();
            } catch (err) {
                if (mine === request) fail(/^HTTP /.test(err.message) ? 'Could not load those dates. Try again.' : err.message);
            } finally {
                if (mine === request) {
                    show.disabled = false;
                    show.textContent = 'Show';
                }
            }
        });

        panel.querySelector('[data-range-clear]').addEventListener('click', () => {
            request++;
            range = null;
            from.value = '';
            to.value = '';
            to.min = '';
            fail('');
            rangeLabel.textContent = 'Date range';
            rangeButton.setAttribute('aria-pressed', 'false');
            open(false);
            apply();
        });
    }

    let remembered = false;
    try { remembered = localStorage.getItem(STORAGE_KEY) === '1'; } catch (e) { /* private mode */ }
    if (remembered) setOn(true);
});
</script>
@endpush
@endonce
