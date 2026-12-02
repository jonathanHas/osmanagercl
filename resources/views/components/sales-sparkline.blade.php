{{-- Weekly sales shape from an order item's generation-time snapshot. --}}
{{-- Tinted to support the trim decision: a declining or flat seller is safer to drop. --}}
{{-- Each sparkline is scaled to its own peak, so heights are NOT comparable between --}}
{{-- rows -- the avg caption carries the magnitude the shape alone cannot. --}}
{{-- With $stock, the current stock is plotted as a grey point after the last week (the --}}
{{-- review page's convention), so stock reads against weekly sales on one scale. --}}
@props(['weeks' => [], 'avg' => null, 'product' => null, 'size' => 'sm', 'stock' => null])

@php
    $units = array_map(static fn ($week) => round((float) ($week['units'] ?? 0), 2), $weeks);
    $labels = array_map(static fn ($week) => $week['label'] ?? '', $weeks);

    $hasSales = array_sum($units) > 0;
    $avgDisplay = $avg > 0
        ? rtrim(rtrim(number_format((float) $avg, 2, '.', ''), '0'), '.')
        : '0';
@endphp

@php
    // Widths the Christmas sales toggle switches between: it prepends two Christmases
    // (eight columns) to the chart, so the canvas grows while the toggle is on.
    [$height, $width, $wideWidth] = $size === 'lg' ? ['h-14', 'w-64', 'w-[26rem]'] : ['h-8', 'w-28', 'w-40'];
@endphp

@if(empty($units))
    <span class="text-sm text-gray-400" title="No sales snapshot recorded for this item">&mdash;</span>
@else
    <div class="flex flex-col gap-0.5">
        <div class="relative {{ $height }} {{ $width }}" data-sparkline-width="{{ $width }}" data-sparkline-wide-width="{{ $wideWidth }}">
            <canvas class="sales-sparkline h-full w-full"
                    @if($product !== null) data-product="{{ $product }}" @endif
                    @if($stock !== null) data-stock="{{ round((float) $stock, 2) }}" @endif
                    data-points="{{ json_encode($units) }}"
                    data-labels="{{ json_encode($labels) }}"
                    data-has-sales="{{ $hasSales ? 1 : 0 }}"></canvas>
        </div>
        <span class="text-[11px] {{ $hasSales ? 'text-gray-500' : 'text-gray-400' }}">
            {{ $avgDisplay }}/wk avg
        </span>
    </div>
@endif

@once
@push('scripts')
{{-- Note: sales-chart-modal pushes its own Chart.js tag and @once is per-call-site, --}}
{{-- so a page using both components would load the library twice. --}}
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    // The canvas is 112x32, so a tooltip drawn on it is cut off. One shared HTML
    // tooltip, fixed-positioned in the body, is placed over the hovered point instead.
    let tip = null;
    const tooltipEl = () => {
        if (tip) return tip;
        tip = document.createElement('div');
        tip.className = 'pointer-events-none fixed z-50 rounded bg-slate-900/90 px-2 py-1 text-[11px] leading-tight text-white shadow';
        tip.style.opacity = '0';
        document.body.appendChild(tip);
        return tip;
    };
    const externalTooltip = function (context) {
        const el = tooltipEl();
        const model = context.tooltip;
        if (model.opacity === 0) { el.style.opacity = '0'; return; }
        const title = (model.title || []).join(' ');
        const body = (model.body || []).map((b) => b.lines.join(' ')).join(' ');
        el.textContent = '';
        const t = document.createElement('div');
        t.className = 'font-semibold';
        t.textContent = title;
        el.appendChild(t);
        el.appendChild(document.createTextNode(body));
        const rect = context.chart.canvas.getBoundingClientRect();
        el.style.opacity = '1';
        const x = rect.left + model.caretX;
        const y = rect.top + model.caretY;
        const w = el.offsetWidth;
        el.style.left = Math.max(4, Math.min(window.innerWidth - w - 4, x - w / 2)) + 'px';
        el.style.top = (y - el.offsetHeight - 8 < 4 ? y + 12 : y - el.offsetHeight - 8) + 'px';
    };

    document.querySelectorAll('canvas.sales-sparkline').forEach(function (el) {
        const points = JSON.parse(el.dataset.points || '[]');
        const labels = JSON.parse(el.dataset.labels || '[]');
        const hasSales = el.dataset.hasSales === '1';
        const stock = el.dataset.stock !== undefined ? parseFloat(el.dataset.stock) : null;

        // Flat-zero rows still render, as a grey baseline: "no sales" is itself the answer.
        const color = hasSales ? 'rgb(79, 70, 229)' : 'rgb(156, 163, 175)';

        const datasets = [];
        if (stock !== null) {
            // One extra column after the last week holds the stock point; the sales
            // line gets null there so it stops at the last week.
            labels.push('Current stock');
            points.push(null);
            datasets.push({
                label: 'Current stock',
                data: labels.map((_, i) => i === labels.length - 1 ? stock : null),
                showLine: false,
                pointRadius: 3.5,
                pointHoverRadius: 5,
                pointBackgroundColor: 'rgb(100, 116, 139)',
                pointBorderColor: 'white',
                pointBorderWidth: 1,
                borderColor: 'transparent',
                clip: false,
                order: 0,
            });
        }

        new Chart(el, {
            type: 'line',
            data: {
                labels: labels,
                datasets: datasets.concat([{
                    label: 'Sales',
                    data: points,
                    borderColor: color,
                    backgroundColor: hasSales ? 'rgba(79, 70, 229, 0.12)' : 'rgba(156, 163, 175, 0.1)',
                    borderWidth: 1.5,
                    // Monotone interpolation never overshoots a data point, so the
                    // curve cannot climb out of the canvas between two peaks.
                    cubicInterpolationMode: 'monotone',
                    fill: true,
                    clip: false,
                    pointRadius: 0,
                    pointHoverRadius: 3,
                    pointHoverBackgroundColor: color,
                    spanGaps: false,
                    order: 1,
                }]),
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                // Chart.js draws the peak on the chart-area edge, so without
                // padding the top half of the stroke was cut off flat.
                // Room for the stroke at the peak and for the stock point's radius at the right edge.
                layout: { padding: { top: 4, bottom: 4, left: 1, right: 4 } },
                interaction: { intersect: false, mode: 'index' },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        enabled: false,
                        external: externalTooltip,
                        callbacks: {
                            label: function (context) {
                                if (context.parsed.y === null) return null;
                                if (context.dataset.label === 'Current stock') {
                                    return context.parsed.y.toFixed(1) + ' units in stock';
                                }
                                return context.parsed.y.toFixed(1) + ' units';
                            },
                        },
                    },
                },
                scales: {
                    x: { display: false },
                    y: { display: false, beginAtZero: true },
                },
            },
        });
    });
});
</script>
@endpush
@endonce
