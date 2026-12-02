{{-- Opt-in Christmas sales: the last two Christmases' weekly units plotted before the recent --}}
{{-- weeks on every product chart (a gap and a colour per year), plus a totals line under --}}
{{-- each product. Off by default; the choice is remembered per browser. --}}
{{-- Data: the orders.christmas-sales endpoints in $urls (one per order on the page). --}}
{{-- Charts: canvas.sales-sparkline[data-product] and the review table's window.productCharts. --}}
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
    let data = null;
    let loading = null;

    const units = (n) => Number.isInteger(n) ? String(n) : n.toFixed(2).replace(/0+$/, '').replace(/\.$/, '');
    const sum = (arr) => (arr || []).reduce((t, v) => t + (v || 0), 0);

    // Merge the per-order payloads: same years and window, disjoint-or-equal products.
    const load = () => loading ??= Promise.all(urls.map((u) => fetch(u, { headers: { Accept: 'application/json' } }).then((r) => {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
    }))).then((payloads) => {
        data = { years: payloads[0]?.years ?? [], window: payloads[0]?.window ?? '', products: Object.assign({}, ...payloads.map((p) => p.products)) };
        return data;
    });

    // ---- charts -------------------------------------------------------------
    // Every product chart on the page: the comparison sparklines (canvas.sales-sparkline[data-product])
    // and the review table charts (window.productCharts, canvas[data-product-id]).
    const charts = () => {
        const found = [];
        document.querySelectorAll('canvas.sales-sparkline[data-product]').forEach((canvas) => {
            const chart = window.Chart?.getChart(canvas);
            if (chart) found.push({ chart, productId: canvas.dataset.product, sparkline: true });
        });
        document.querySelectorAll('canvas[data-product-id][data-item-id]').forEach((canvas) => {
            const chart = window.productCharts?.[canvas.dataset.itemId] || window.Chart?.getChart(canvas);
            if (chart && canvas.dataset.productId) found.push({ chart, productId: canvas.dataset.productId, sparkline: false });
        });
        return found;
    };

    // Remember what the chart looked like before we touched it, so "off" restores it exactly.
    // Per-point style arrays (point colours, radii) are index-aligned with the labels, so
    // they are saved and shifted along with the data.
    const perIndexKeys = (dataset, length) => Object.keys(dataset).filter((k) => Array.isArray(dataset[k]) && dataset[k].length === length);
    const base = (chart) => chart.$christmasBase ??= {
        labels: [...chart.data.labels],
        datasetCount: chart.data.datasets.length,
        yMax: chart.options.scales?.y?.max,
        arrays: chart.data.datasets.map((ds) => Object.fromEntries(perIndexKeys(ds, chart.data.labels.length).map((k) => [k, [...ds[k]]]))),
    };

    const restore = (chart) => {
        const b = base(chart);
        chart.data.labels = [...b.labels];
        chart.data.datasets.length = b.datasetCount;
        b.arrays.forEach((arrays, i) => Object.entries(arrays).forEach(([k, v]) => { chart.data.datasets[i][k] = [...v]; }));
        if (chart.options.scales?.y) chart.options.scales.y.max = b.yMax;
    };

    // Prepend, in time order: older Christmas's weeks, gap, latest Christmas's weeks, gap,
    // then the chart's own recent weeks. Each year is its own series so the gap and colour
    // separate them; the existing series shift right by the same number of columns.
    const extend = ({ chart, productId, sparkline }) => {
        restore(chart);
        const b = base(chart);
        const sales = data.products[productId] || {};
        const labels = [];
        const extra = [];
        let peak = 0;

        data.years.forEach((year, i) => {
            const values = sales[year.year] || year.weeks.map(() => 0);
            const offset = labels.length;
            labels.push(...year.weeks.map((w) => w.label + ' ' + year.year), '');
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
        });

        const shift = labels.length;
        chart.data.datasets.forEach((ds, i) => {
            Object.entries(b.arrays[i]).forEach(([k, v]) => {
                // Data gets nulls (nothing drawn there); style arrays repeat their first value.
                ds[k] = new Array(shift).fill(k === 'data' ? null : v[0]).concat(v);
            });
        });
        chart.data.datasets.push(...extra);
        chart.data.labels = labels.concat(b.labels);
        // The review chart pins its y max to the recent peak; lift it when Christmas was higher.
        if (chart.options.scales?.y && typeof b.yMax === 'number' && peak * 1.15 > b.yMax) {
            chart.options.scales.y.max = peak * 1.15;
        }
        chart.update('none');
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
            const sales = data.products[slot.dataset.christmasProduct] || {};
            const any = data.years.some((y) => sum(sales[y.year]) > 0);
            slot.textContent = '';
            const tag = document.createElement('span');
            tag.className = 'font-medium';
            tag.textContent = '🎄 ';
            slot.appendChild(tag);
            slot.appendChild(document.createTextNode(any
                ? data.years.map((y) => y.year + ': ' + units(sum(sales[y.year]))).join(' · ')
                : 'no sales ' + data.years.map((y) => y.year).join('/')));
            slot.title = 'Units sold over the ' + (data.years[0]?.weeks.length ?? 3) + ' weeks around ' + data.window + ' in each year';
            slot.classList.toggle('text-emerald-700', any);
            slot.classList.toggle('text-gray-400', !any);
            slot.hidden = false;
        });
        widenSparklines(true);
        charts().forEach(extend);
        label.textContent = 'Christmas sales (' + data.years.map((y) => y.year).join(', ') + ')';
    };

    const hide = () => {
        slots().forEach((slot) => { slot.hidden = true; });
        widenSparklines(false);
        charts().forEach(({ chart }) => {
            if (!chart.$christmasBase) return;
            restore(chart);
            chart.update('none');
        });
        label.textContent = 'Christmas sales';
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
