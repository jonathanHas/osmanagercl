@php
    use App\Services\SupplierSalesAnalysisService as Analysis;

    // 12.0 -> "12", 12.5 -> "12.5", 1200 -> "1,200"
    $fmt = static function ($n, $d = 1) {
        $text = number_format((float) $n, $d, '.', ',');

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    };
    $supplierName = $supplier === \App\Http\Controllers\Management\SupplierSalesController::UDEA
        ? 'Udea (all)'
        : ($suppliers[$supplier] ?? $supplier);
    $showLabels = [
        'steady' => 'Steady strong sellers',
        'all' => 'All products sold',
        'rising' => 'Rising',
        'falling' => 'Falling',
        'occasional' => 'Occasional',
    ];
@endphp

<x-admin-layout>
    <x-slot name="header">
        <div class="w-full">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Supplier Sales</h2>
            <p class="text-sm text-gray-500 mt-1">
                {{ $supplierName }} &middot; {{ $weeks }} weeks,
                {{ $weekStart->format('j M Y') }} to {{ $weekEnd->format('j M Y') }}
            </p>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="max-w-none mx-auto px-4 sm:px-6 lg:px-8 space-y-6">

            {{-- Filters --}}
            <form method="GET" action="{{ route('management.supplier-sales.index') }}"
                  class="bg-white shadow-sm rounded-lg p-4 grid grid-cols-2 md:grid-cols-4 xl:grid-cols-8 gap-3 items-end">
                <label class="block col-span-2">
                    <span class="text-xs font-medium text-gray-500 uppercase">Supplier</span>
                    <select name="supplier" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                        <option value="udea" @selected($supplier === 'udea')>Udea (all)</option>
                        @foreach($suppliers as $id => $name)
                            <option value="{{ $id }}" @selected((string) $supplier === (string) $id)>{{ $name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block">
                    <span class="text-xs font-medium text-gray-500 uppercase">Period</span>
                    <select name="weeks" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                        @foreach($periods as $period)
                            <option value="{{ $period }}" @selected($weeks === $period)>{{ $period }} weeks</option>
                        @endforeach
                    </select>
                </label>
                <label class="block">
                    <span class="text-xs font-medium text-gray-500 uppercase">Week ending</span>
                    <input type="date" name="end" value="{{ $weekEnd->format('Y-m-d') }}"
                           class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                </label>
                <label class="block">
                    <span class="text-xs font-medium text-gray-500 uppercase">Show</span>
                    <select name="show" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                        @foreach($showLabels as $value => $label)
                            <option value="{{ $value }}" @selected($show === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block">
                    <span class="text-xs font-medium text-gray-500 uppercase">Category</span>
                    <select name="category" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                        <option value="">All categories</option>
                        @foreach($categories as $id => $name)
                            <option value="{{ $id }}" @selected($category === (string) $id)>{{ $name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block">
                    <span class="text-xs font-medium text-gray-500 uppercase">Sort by</span>
                    <select name="sort" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                        <option value="units" @selected($sort === 'units')>Units sold</option>
                        <option value="revenue" @selected($sort === 'revenue')>Revenue</option>
                        <option value="avg" @selected($sort === 'avg')>Average per week</option>
                        <option value="steadiness" @selected($sort === 'steadiness')>Steadiness</option>
                        <option value="weeks_sold" @selected($sort === 'weeks_sold')>Weeks sold</option>
                        <option value="name" @selected($sort === 'name')>Name</option>
                    </select>
                </label>
                <label class="block">
                    <span class="text-xs font-medium text-gray-500 uppercase">Search</span>
                    <input type="search" name="q" value="{{ $search }}" placeholder="Name or code"
                           class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                </label>
                <div class="col-span-2 md:col-span-4 xl:col-span-8 flex items-center justify-end gap-4">
                    <label class="inline-flex items-center gap-2 text-sm text-gray-700 whitespace-nowrap">
                        <input type="checkbox" name="stocked" value="1" @checked($stockedOnly)
                               class="rounded border-gray-300 text-indigo-600">
                        Stocked only
                    </label>
                    <button type="submit"
                            class="px-4 py-2 rounded-lg text-sm font-medium bg-indigo-600 text-white hover:bg-indigo-700">
                        Apply
                    </button>
                </div>
            </form>

            {{-- Summary --}}
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <div class="bg-white shadow-sm rounded-lg p-4">
                    <div class="text-xs font-medium text-gray-500 uppercase">Products sold</div>
                    <div class="mt-1 text-2xl font-semibold text-gray-900">{{ number_format($summary['products']) }}</div>
                </div>
                <div class="bg-white shadow-sm rounded-lg p-4">
                    <div class="text-xs font-medium text-gray-500 uppercase">Steady strong sellers</div>
                    <div class="mt-1 text-2xl font-semibold text-green-700">{{ number_format($summary['steady']) }}</div>
                </div>
                <div class="bg-white shadow-sm rounded-lg p-4">
                    <div class="text-xs font-medium text-gray-500 uppercase">Units sold</div>
                    <div class="mt-1 text-2xl font-semibold text-gray-900">{{ number_format($summary['units']) }}</div>
                </div>
                <div class="bg-white shadow-sm rounded-lg p-4">
                    <div class="text-xs font-medium text-gray-500 uppercase">Revenue</div>
                    <div class="mt-1 text-2xl font-semibold text-gray-900">&euro;{{ number_format($summary['revenue'], 2) }}</div>
                </div>
            </div>

            {{-- How it is worked out --}}
            <details class="bg-white shadow-sm rounded-lg p-4 text-sm text-gray-600">
                <summary class="cursor-pointer font-medium text-gray-800">How this is worked out</summary>
                <ul class="mt-3 space-y-1 list-disc pl-5">
                    <li>Weeks run Monday to Sunday. Each product is measured from its first sale in the period, so a new product is not marked down for the weeks before it arrived.</li>
                    <li><strong>Weeks sold</strong>: weeks with at least one sale, out of the weeks since that first sale.</li>
                    <li><strong>Steadiness</strong>: how even the weekly sales are. 100% is the same number every week; 0% is very uneven.</li>
                    <li><strong>Trend</strong>: the later half of those weeks against the earlier half; more than {{ Analysis::TREND_THRESHOLD * 100 }}% either way counts as rising or falling.</li>
                    <li><strong>Steady strong seller</strong>: average weekly units in the top {{ 100 - Analysis::STRONG_PERCENTILE * 100 }}% of this supplier's sold products, sold in at least {{ Analysis::STEADY_MIN_WEEKS_SOLD * 100 }}% of its weeks, steadiness of at least {{ Analysis::STEADY_MIN_STEADINESS * 100 }}%, and at least {{ Analysis::MIN_HISTORY_WEEKS }} weeks of history.</li>
                    <li><strong>Occasional</strong>: sold in fewer than {{ Analysis::OCCASIONAL_MAX_WEEKS_SOLD * 100 }}% of its weeks.</li>
                    <li>A week with no sale because the product was out of stock counts against it; the sales data cannot tell the difference.</li>
                    <li>Sales to the Kitchen and Coffee accounts are not included. Figures refresh every 10 minutes.</li>
                </ul>
            </details>

            {{-- Products --}}
            <div class="bg-white shadow-sm rounded-lg overflow-hidden">
                <div class="px-4 py-3 border-b border-gray-200 flex items-center justify-between">
                    <div class="text-sm text-gray-700">
                        <span class="font-medium">{{ $showLabels[$show] }}</span>:
                        {{ number_format($products->total()) }} {{ Str::plural('product', $products->total()) }}
                    </div>
                    <div class="text-xs text-gray-500">Click a graph for a larger view</div>
                </div>

                @if($products->isEmpty())
                    <div class="p-8 text-center text-sm text-gray-500">
                        No products match. Try "All products sold" or a longer period.
                    </div>
                @else
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Product</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Weekly sales</th>
                                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">Units</th>
                                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">Revenue</th>
                                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">Weeks sold</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Steadiness</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Trend</th>
                                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">Stock</th>
                                </tr>
                            </thead>
                            <tbody class="bg-white divide-y divide-gray-200">
                                @foreach($products as $row)
                                    @php
                                        $steadyPct = (int) round($row['steadiness'] * 100);
                                        // The stock point shares the sales scale. Negative stock (loose F&V) or a
                                        // stockpile many times the weekly peak would flatten the sales line, so
                                        // the point is only drawn when it fits; the Stock column always has the figure.
                                        $plotStock = $row['stock'] !== null && $row['stock'] >= 0 && $row['stock'] <= $row['peak'] * 3
                                            ? $row['stock']
                                            : null;
                                    @endphp
                                    <tr class="border-l-4 {{ $row['steady'] ? 'border-green-500' : 'border-transparent' }} hover:bg-gray-50">
                                        <td class="px-4 py-3 align-top">
                                          <div class="flex items-start gap-3">
                                            {{-- Picture, with a larger preview on hover. The preview is fixed-positioned
                                                 and teleported, because the table's scroll box would clip it. --}}
                                            <span class="relative block w-14 h-14 flex-shrink-0"
                                                  x-data="{ failed: {{ $row['image_url'] ? 'false' : 'true' }}, open: false, x: 0, y: 0 }">
                                                @if($row['image_url'])
                                                    <img src="{{ $row['image_url'] }}" alt="{{ $row['name'] }}" loading="lazy"
                                                         x-show="!failed" x-on:error="failed = true"
                                                         x-on:mouseenter="const r = $el.getBoundingClientRect(); x = r.right + 12; y = Math.max(8, Math.min(r.top, window.innerHeight - 300)); open = true"
                                                         x-on:mouseleave="open = false"
                                                         class="w-14 h-14 object-contain rounded border border-gray-200 bg-white">
                                                    <template x-teleport="body">
                                                        <div x-show="open && !failed" x-cloak class="fixed z-[99999] pointer-events-none"
                                                             :style="'left: ' + x + 'px; top: ' + y + 'px;'">
                                                            <img src="{{ $row['image_url'] }}" alt=""
                                                                 class="w-64 h-auto max-h-72 object-contain rounded-lg border-2 border-white shadow-2xl bg-white">
                                                        </div>
                                                    </template>
                                                @endif
                                                <span x-show="failed" @if($row['image_url']) x-cloak @endif
                                                      class="absolute inset-0 flex items-center justify-center rounded border border-gray-200 bg-gray-100">
                                                    <svg class="w-6 h-6 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                                                </span>
                                            </span>
                                            <div class="min-w-0">
                                            <a href="{{ route('products.show', $row['product_id']) }}"
                                               class="text-sm font-medium text-gray-900 hover:text-indigo-600">{{ $row['name'] }}</a>
                                            <div class="text-xs text-gray-500 mt-0.5">
                                                {{ $row['code'] }}
                                                @if($row['supplier_code']) &middot; {{ $row['supplier_code'] }} @endif
                                                @if(isset($categories[$row['category_id']])) &middot; {{ $categories[$row['category_id']] }} @endif
                                            </div>
                                            <div class="mt-1 flex flex-wrap gap-1">
                                                @if($row['steady'])
                                                    <span class="inline-flex px-2 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800">Steady strong seller</span>
                                                @elseif($row['strong'])
                                                    <span class="inline-flex px-2 py-0.5 rounded-full text-xs font-medium bg-indigo-100 text-indigo-800">Strong</span>
                                                @endif
                                                @if($row['occasional'])
                                                    <span class="inline-flex px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-700">Occasional</span>
                                                @endif
                                                @unless($row['is_stocked'])
                                                    <span class="inline-flex px-2 py-0.5 rounded-full text-xs font-medium bg-yellow-100 text-yellow-800">Not stocked</span>
                                                @endunless
                                            </div>
                                            </div>
                                          </div>
                                        </td>
                                        <td class="px-4 py-3 align-top">
                                            <button type="button" class="block text-left cursor-pointer" title="Open larger graph"
                                                    data-chart-product="{{ $row['product_id'] }}"
                                                    data-chart-name="{{ $row['name'] }}">
                                                <x-sales-sparkline :weeks="$row['weeks']" :avg="$row['avg_per_week']"
                                                                   :product="$row['product_id']" size="lg" :stock="$plotStock" />
                                            </button>
                                        </td>
                                        <td class="px-4 py-3 align-top text-right text-sm text-gray-900">
                                            <div class="font-medium">{{ $fmt($row['total_units'], 1) }}</div>
                                            <div class="text-xs text-gray-500">peak {{ $fmt($row['peak'], 1) }}/wk</div>
                                        </td>
                                        <td class="px-4 py-3 align-top text-right text-sm text-gray-900">&euro;{{ number_format($row['revenue'], 2) }}</td>
                                        <td class="px-4 py-3 align-top text-right text-sm text-gray-900">
                                            {{ $row['weeks_sold'] }}/{{ $row['history_weeks'] }}
                                            @if($row['history_weeks'] < $weeks)
                                                <div class="text-xs text-gray-500">first sold {{ $row['history_weeks'] }} wk ago</div>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 align-top">
                                            <div class="flex items-center gap-2">
                                                <div class="w-20 h-2 rounded-full bg-gray-200 overflow-hidden">
                                                    <div class="h-full {{ $row['steadiness'] >= Analysis::STEADY_MIN_STEADINESS ? 'bg-green-500' : ($row['steadiness'] >= Analysis::STEADY_MIN_STEADINESS / 2 ? 'bg-yellow-500' : 'bg-red-500') }}"
                                                         style="width: {{ $steadyPct }}%"></div>
                                                </div>
                                                <span class="text-sm text-gray-700">{{ $steadyPct }}%</span>
                                            </div>
                                        </td>
                                        <td class="px-4 py-3 align-top text-sm whitespace-nowrap">
                                            @if($row['trend'] === 'up')
                                                <span class="text-green-700">&#9650; Rising</span>
                                            @elseif($row['trend'] === 'down')
                                                <span class="text-red-700">&#9660; Falling</span>
                                            @else
                                                <span class="text-gray-500">Level</span>
                                            @endif
                                            @if($row['trend_change'] !== null)
                                                <div class="text-xs text-gray-500">{{ $row['trend_change'] > 0 ? '+' : '' }}{{ (int) round($row['trend_change'] * 100) }}%</div>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 align-top text-right text-sm text-gray-900">
                                            {{ $row['stock'] === null ? '—' : $fmt($row['stock'], 1) }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @if($products->hasPages())
                        <div class="px-4 py-3 border-t border-gray-200">{{ $products->links() }}</div>
                    @endif
                @endif
            </div>
        </div>
    </div>

    <x-sales-chart-modal />

    @push('scripts')
    <script>
        document.addEventListener('click', function (event) {
            const trigger = event.target.closest('[data-chart-product]');
            if (!trigger || typeof window.showSalesChartModal !== 'function') return;
            window.showSalesChartModal(trigger.dataset.chartProduct, trigger.dataset.chartName, {{ $weeks }});
        });
    </script>
    @endpush
</x-admin-layout>
