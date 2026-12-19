{{-- Opt-in Christmas sales: the last two Christmases' weekly units plotted before the recent --}}
{{-- weeks on every product chart (a gap and a colour per year), plus a totals line under --}}
{{-- each product. Off by default; the choice is remembered per browser. --}}
{{-- Data: the orders.christmas-sales endpoints in $urls (one per order on the page). --}}
{{-- Charts: canvas.sales-sparkline[data-product] and any other canvas[data-product-id] (the --}}
{{-- review table's window.productCharts, the F&V order review's charts). --}}
{{-- Pages that need more (F&V lists Christmas sellers missing from the page) listen for the --}}
{{-- document event "christmas-sales:change", detail { on, data }. --}}
{{-- Text: every element carrying data-christmas-product="<product id>". --}}
@props(['urls'])

<button type="button"
        data-christmas-toggle
        data-urls="{{ json_encode(array_values((array) $urls)) }}"
        aria-pressed="false"
        title="Plot the last two Christmases' weekly sales before the recent weeks on every chart"
        {{ $attributes->merge(['class' => 'inline-flex items-center gap-2 rounded px-4 py-2 text-sm font-bold border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 aria-pressed:border-emerald-600 aria-pressed:bg-emerald-50 aria-pressed:text-emerald-800']) }}>
    <span aria-hidden="true">🎄</span>
    <span data-christmas-label>Christmas sales</span>
</button>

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
    // Department lines keep the colours the review chart already gives them.
    const DEPARTMENTS = [
        { key: 'coffee', name: 'to coffee', icon: '☕', line: 'rgb(168, 85, 247)', dash: [] },
        { key: 'kitchen', name: 'to kitchen', icon: '🍳', line: 'rgb(249, 115, 22)', dash: [4, 2] },
    ];
    let data = null;
    let loading = null;

    const units = (n) => Number.isInteger(n) ? String(n) : n.toFixed(2).replace(/0+$/, '').replace(/\.$/, '');
    const sum = (arr) => (arr || []).reduce((t, v) => t + (v || 0), 0);

    // Merge the per-order payloads: same years and window, disjoint-or-equal products.
    const load = () => loading ??= Promise.all(urls.map((u) => fetch(u, { headers: { Accept: 'application/json' } }).then((r) => {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
    }))).then((payloads) => {
        data = {
            years: payloads[0]?.years ?? [],
            window: payloads[0]?.window ?? '',
            products: Object.assign({}, ...payloads.map((p) => p.products)),
            details: Object.assign({}, ...payloads.map((p) => p.details || {})),
            // What went to the Coffee and Kitchen departments; "products" is till sales only.
            internal: Object.fromEntries(DEPARTMENTS.map((d) => [d.key, Object.assign({}, ...payloads.map((p) => p.internal?.[d.key] || {}))])),
        };
        return data;
    });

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
    const isChristmas = (dataset) => String(dataset.label || '').startsWith('Christmas ');
    const base = (chart) => chart.$christmasBase ??= { yMax: chart.options.scales?.y?.max };

    // Undo extend() on the chart as it is now, not as it was when switched on: the review
    // page moves its stock points while the toggle is on, and those must survive.
    const restore = (chart) => {
        const shift = chart.$christmasShift || 0;
        if (shift > 0) {
            chart.data.labels = chart.data.labels.slice(shift);
            chart.data.datasets.forEach((ds) => (chart.$christmasShifted?.get(ds) || []).forEach((k) => { ds[k] = ds[k].slice(shift); }));
        }
        chart.data.datasets = chart.data.datasets.filter((ds) => !isChristmas(ds));
        chart.$christmasShift = 0;
        chart.$christmasShifted = null;
        chart.$christmasWeekStarts = null;
        if (chart.options.scales?.y) chart.options.scales.y.max = base(chart).yMax;
    };

    // Prepend, in time order: older Christmas's weeks, gap, latest Christmas's weeks, gap,
    // then the chart's own recent weeks. Each year is its own series so the gap and colour
    // separate them; the existing series shift right by the same number of columns.
    const extend = ({ chart, productId, sparkline }) => {
        restore(chart);
        const sales = data.products[productId] || {};
        const labels = [];
        // Monday of each prepended column (null for a gap), for pages that open a week on a press.
        const weekStarts = [];
        const extra = [];
        let peak = 0;

        data.years.forEach((year, i) => {
            const values = sales[year.year] || year.weeks.map(() => 0);
            const offset = labels.length;
            labels.push(...year.weeks.map((w) => w.label + ' ' + year.year), '');
            weekStarts.push(...year.weeks.map((w) => w.start), null);
            peak = Math.max(peak, ...values);
            const colour = COLOURS[i % COLOURS.length];
            extra.push({
                label: 'Christmas ' + year.year,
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
                const deptValues = data.internal[dept.key][productId]?.[year.year];
                if (sparkline || !deptValues || sum(deptValues) <= 0) return;
                peak = Math.max(peak, ...deptValues);
                extra.push({
                    label: 'Christmas ' + year.year + ' · ' + dept.name,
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
    // lift the pinned max when a Christmas week was higher than the recent peak.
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

    // The sparkline is sized for 8-10 weeks; give the eight extra columns room. The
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
    const render = () => {
        slots().forEach((slot) => {
            const productId = slot.dataset.christmasProduct;
            const sales = data.products[productId] || {};
            // "2025: 28 + ☕ 195": till sales, then what each department took.
            const internal = (y) => DEPARTMENTS
                .map((d) => ({ d, total: sum(data.internal[d.key][productId]?.[y.year]) }))
                .filter((x) => x.total > 0);
            const any = data.years.some((y) => sum(sales[y.year]) > 0 || internal(y).length > 0);
            slot.textContent = '';
            const tag = document.createElement('span');
            tag.className = 'font-medium';
            tag.textContent = '🎄 ';
            slot.appendChild(tag);
            slot.appendChild(document.createTextNode(any
                ? data.years.map((y) => y.year + ': ' + units(sum(sales[y.year])) + internal(y).map((x) => ' + ' + x.d.icon + ' ' + units(x.total)).join('')).join(' · ')
                : 'no sales ' + data.years.map((y) => y.year).join('/')));
            slot.title = 'Units sold over the ' + (data.years[0]?.weeks.length ?? 3) + ' weeks around ' + data.window + ' in each year. Till sales first; ☕ went to coffee, 🍳 to the kitchen.';
            slot.classList.toggle('text-emerald-700', any);
            slot.classList.toggle('text-gray-400', !any);
            slot.hidden = false;
        });
        widenSparklines(true);
        charts().forEach(extend);
        label.textContent = 'Christmas sales (' + data.years.map((y) => y.year).join(', ') + ')';
        document.dispatchEvent(new CustomEvent('christmas-sales:change', { detail: { on: true, data } }));
    };

    const hide = () => {
        slots().forEach((slot) => { slot.hidden = true; });
        widenSparklines(false);
        charts().forEach(({ chart }) => {
            if (!chart.$christmasShift) return;
            restore(chart);
            // Quantities may have changed while the toggle was on; refit rather than
            // trusting the max saved when it was switched on.
            if (typeof window.rescaleProductChart === 'function' && !chart.canvas.classList.contains('sales-sparkline')) {
                window.rescaleProductChart(chart);
            }
            chart.update('none');
        });
        label.textContent = 'Christmas sales';
        document.dispatchEvent(new CustomEvent('christmas-sales:change', { detail: { on: false, data } }));
    };

    const setOn = async (on) => {
        button.setAttribute('aria-pressed', on ? 'true' : 'false');
        try { localStorage.setItem(STORAGE_KEY, on ? '1' : '0'); } catch (e) { /* private mode */ }
        if (!on) return hide();
        label.textContent = 'Loading…';
        try {
            await load();
            render();
        } catch (e) {
            loading = null;
            label.textContent = 'Christmas sales (failed to load)';
        }
    };

    button.addEventListener('click', () => setOn(button.getAttribute('aria-pressed') !== 'true'));

    let remembered = false;
    try { remembered = localStorage.getItem(STORAGE_KEY) === '1'; } catch (e) { /* private mode */ }
    if (remembered) setOn(true);
});
</script>
@endpush
@endonce
