{{-- Compares two order sessions, focused on what is absent from each. --}}
{{-- Rows cover only products actually ordered (final_quantity > 0) in that session. --}}
{{-- Expects: $orderA, $orderB (OrderSession), $onlyInA, $onlyInB, $changed, $unchanged --}}
{{-- (Collections of array{a, product, name, supplierCode, stock, ...}), $suppliersDiffer (bool), --}}
{{-- $diffAB, $diffBA (array{products, units, value} - each order's shortfall against the other) --}}
{{-- Every row carries a checkbox: ticked lines from either order become a new draft via the --}}
{{-- sticky bar at the foot (storeSelection). Hidden when the suppliers differ. --}}
{{-- A changed row where A orders more also offers "the difference" (A - B, case-rounded) as a pick. --}}
@php
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');

    $qtyLabel = function ($item) use ($num) {
        $qty = $num($item->final_quantity);

        return $item->isOrderedByCases()
            ? $num($item->final_cases).' cases ('.$qty.' units)'
            : $qty.' units';
    };

    // Each session snapshots its sales history over whatever window was configured when
    // it was generated, so the two panels' sparklines can span different periods.
    $weeksA = count($onlyInA->first()['weeklySales'] ?? []);
    $weeksB = count($onlyInB->first()['weeklySales'] ?? []);
    $windowsDiffer = $weeksA > 0 && $weeksB > 0 && $weeksA !== $weeksB;

    $canPick = ! $suppliersDiffer;

    // What the picked-lines bar needs per order_item id: product (so a product
    // ticked in one order unticks it in the other), order, units and value.
    $pickLine = fn ($item) => [
        'p' => $item->product_id,
        'o' => $item->order_session_id,
        'u' => (float) $item->final_quantity,
        'v' => (float) $item->total_cost,
    ];
    $pickLines = collect()
        ->merge($onlyInA->map(fn ($row) => $row['a']))
        ->merge($onlyInB->map(fn ($row) => $row['a']))
        ->merge($changed->map(fn ($row) => $row['a']))
        ->merge($changed->map(fn ($row) => $row['b']))
        ->merge($unchanged->map(fn ($row) => $row['a']))
        ->mapWithKeys(fn ($item) => [(string) $item->id => $pickLine($item)]);

    // "The difference" on a changed row is a pick of its own, keyed d<Order A line id>:
    // what A orders over B, as the difference card would round it. Same product key,
    // so it unticks A's and B's own quantity for that product and vice versa.
    $differenceRows = $changed->filter(fn ($row) => $row['difference'] !== null);
    $differenceIds = $differenceRows->map(fn ($row) => 'd'.$row['a']->id)->values();
    // union(), not merge(): merge() would renumber the numeric order_item ids.
    $pickLines = $pickLines->union($differenceRows->mapWithKeys(fn ($row) => ['d'.$row['a']->id => [
        'p' => $row['a']->product_id,
        'o' => null,
        'd' => true,
        'u' => (float) $row['difference']['final_quantity'],
        'v' => (float) $row['difference']['total_cost'],
    ]]));

    $differenceLabel = function ($row) use ($num) {
        $qty = $num($row['difference']['final_quantity']);

        return $row['a']->isOrderedByCases()
            ? $num($row['difference']['final_cases']).' cases ('.$qty.' units)'
            : $qty.' units';
    };

    $checkboxClass = 'h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500';
@endphp

<x-admin-layout>
    <x-slot name="header">
        <div class="flex items-center justify-between gap-4">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                {{ __('Compare Orders') }}
            </h2>
            <div class="flex items-center gap-2">
                <x-christmas-sales-toggle :urls="[route('orders.christmas-sales', $orderA), route('orders.christmas-sales', $orderB)]" :range-urls="[route('orders.range-sales', $orderA), route('orders.range-sales', $orderB)]" />
                <a href="{{ route('orders.index') }}"
                   class="inline-flex items-center rounded bg-gray-200 px-4 py-2 text-sm font-bold text-gray-700 hover:bg-gray-300">
                    Back to Orders
                </a>
            </div>
        </div>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6"
             x-data="compareSelection(@js($pickLines), { a: {{ $orderA->id }}, b: {{ $orderB->id }} })">

            @if(session('error'))
                <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    {{ session('error') }}
                </div>
            @endif

            @if($suppliersDiffer)
                <div class="rounded-lg border border-amber-200 bg-amber-50 p-4">
                    <div class="flex">
                        <svg class="h-5 w-5 flex-shrink-0 text-amber-500" fill="currentColor" viewBox="0 0 20 20">
                            <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
                        </svg>
                        <div class="ml-3 text-sm text-amber-800">
                            <span class="font-medium">These orders are from different suppliers.</span>
                            Their product ranges barely overlap, so almost everything will appear as
                            &ldquo;only in&rdquo; one order. Comparing orders from the same supplier is usually more useful.
                        </div>
                    </div>
                </div>
            @endif

            @if($windowsDiffer)
                <div class="rounded-lg border border-amber-200 bg-amber-50 p-4">
                    <div class="flex">
                        <svg class="h-5 w-5 flex-shrink-0 text-amber-500" fill="currentColor" viewBox="0 0 20 20">
                            <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
                        </svg>
                        <div class="ml-3 text-sm text-amber-800">
                            <span class="font-medium">The sales sparklines cover different periods.</span>
                            Order A snapshotted {{ $weeksA }} weeks of history, Order B {{ $weeksB }}.
                            Compare the shapes within a panel, not across the two.
                        </div>
                    </div>
                </div>
            @endif

            {{-- Order summary --}}
            <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                <div class="grid grid-cols-1 gap-px bg-gray-200 md:grid-cols-2">
                    @foreach([['label' => 'Order A', 'order' => $orderA], ['label' => 'Order B', 'order' => $orderB]] as $side)
                        @php $o = $side['order']; @endphp
                        <div class="bg-white p-6">
                            <div class="flex items-baseline justify-between">
                                <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-500">{{ $side['label'] }}</h3>
                                <a href="{{ route('orders.show', $o) }}" class="text-xs text-indigo-600 hover:underline">
                                    Open order &rarr;
                                </a>
                            </div>
                            <div class="mt-1 text-lg font-semibold text-gray-900">Order #{{ $o->id }}</div>
                            <div class="mt-3 space-y-1.5 text-sm">
                                <div class="flex justify-between">
                                    <span class="text-gray-600">Supplier</span>
                                    <span class="font-medium text-gray-900">{{ $o->supplier->Supplier ?? 'Unknown Supplier' }}</span>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-gray-600">Delivery date</span>
                                    <span class="text-gray-700">{{ $o->order_date ? $o->order_date->format('M j, Y') : 'Not set' }}</span>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-gray-600">Created</span>
                                    <span class="text-gray-700">{{ $o->created_at->format('M j, Y') }}</span>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-gray-600">Products ordered</span>
                                    <span class="text-gray-700">
                                        {{ $o->items->filter(fn ($i) => (float) $i->final_quantity > 0)->count() }}
                                    </span>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-gray-600">Total value</span>
                                    <span class="font-medium text-gray-900">&euro;{{ number_format($o->total_value, 2) }}</span>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>

            {{-- Turn the gap into a real order, rather than re-keying it by hand --}}
            <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                <div class="border-b border-gray-200 bg-gray-50 px-6 py-3">
                    <h3 class="text-sm font-semibold text-gray-900">Order the difference</h3>
                    <p class="text-xs text-gray-600">
                        Creates a draft holding, for each product, the quantity one order has over the other.
                        Costs, case sizes and sales history are copied from the source order; quantities round up to whole cases.
                    </p>
                </div>

                @if($suppliersDiffer)
                    <p class="px-6 py-8 text-center text-sm text-gray-500">
                        These orders are for different suppliers. An order belongs to a single supplier,
                        so their difference cannot be ordered as one.
                    </p>
                @else
                    <div class="grid grid-cols-1 gap-px bg-gray-200 md:grid-cols-2">
                        @foreach([
                            ['diff' => $diffAB, 'from' => $orderA, 'to' => $orderB, 'label' => 'Order A &minus; Order B'],
                            ['diff' => $diffBA, 'from' => $orderB, 'to' => $orderA, 'label' => 'Order B &minus; Order A'],
                        ] as $dir)
                            <div class="bg-white p-6">
                                <div class="flex items-baseline justify-between">
                                    <h4 class="text-sm font-semibold text-gray-900">{!! $dir['label'] !!}</h4>
                                    <span class="inline-flex rounded-full bg-gray-100 px-2 py-1 text-xs font-semibold text-gray-800">
                                        {{ $dir['diff']['products'] }} {{ \Illuminate\Support\Str::plural('product', $dir['diff']['products']) }}
                                    </span>
                                </div>

                                @if($dir['diff']['products'] === 0)
                                    <p class="mt-4 text-sm text-gray-500">
                                        Order #{{ $dir['to']->id }} already covers every quantity in order #{{ $dir['from']->id }}.
                                    </p>
                                @else
                                    <p class="mt-1 text-xs text-gray-600">
                                        What order #{{ $dir['from']->id }} orders over and above order #{{ $dir['to']->id }}
                                        &mdash; {{ $num($dir['diff']['units']) }} units, &euro;{{ number_format($dir['diff']['value'], 2) }}.
                                    </p>

                                    <form method="POST" action="{{ route('orders.compare.difference') }}" class="mt-4 space-y-3">
                                        @csrf
                                        <input type="hidden" name="from" value="{{ $dir['from']->id }}">
                                        <input type="hidden" name="to" value="{{ $dir['to']->id }}">

                                        @php $dateId = 'order_date_'.$dir['from']->id.'_'.$dir['to']->id; @endphp
                                        <div>
                                            <label for="{{ $dateId }}" class="block text-xs font-medium text-gray-700">Delivery date</label>
                                            <input type="date"
                                                   id="{{ $dateId }}"
                                                   name="order_date"
                                                   value="{{ optional($dir['from']->order_date)->format('Y-m-d') }}"
                                                   required
                                                   class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                                            <p class="mt-1 text-xs text-gray-500">Set it now &mdash; the delivery date cannot be changed once the order exists.</p>
                                        </div>

                                        <button type="submit"
                                                class="inline-flex w-full items-center justify-center rounded bg-indigo-600 px-4 py-2 text-sm font-bold text-white hover:bg-indigo-700">
                                            Create draft order
                                        </button>
                                    </form>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            {{-- The headline: ordered in one, not the other. Stacked, not side by side, --}}
            {{-- so each row has room for a readable sales chart. --}}
            <div class="grid grid-cols-1 gap-6">
                @foreach([
                    ['title' => 'Only in Order A', 'subtitle' => 'Not ordered in Order B', 'rows' => $onlyInA, 'order' => $orderA, 'tone' => 'red'],
                    ['title' => 'Only in Order B', 'subtitle' => 'Not ordered in Order A', 'rows' => $onlyInB, 'order' => $orderB, 'tone' => 'green'],
                ] as $panel)
                    @php
                        $tone = $panel['tone'];
                        $headClass = $tone === 'red' ? 'bg-red-50 border-red-200' : 'bg-green-50 border-green-200';
                        $countClass = $tone === 'red' ? 'bg-red-100 text-red-800' : 'bg-green-100 text-green-800';
                        // The snapshot window is frozen per session, so each panel labels its
                        // own. $windowsDiffer warns when the two are not like-for-like.
                        $panelWeeks = count($panel['rows']->first()['weeklySales'] ?? []);
                    @endphp
                    <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                        <div class="border-b {{ $headClass }} px-6 py-3">
                            <div class="flex items-center justify-between">
                                <div>
                                    <h3 class="text-sm font-semibold text-gray-900">{{ $panel['title'] }}</h3>
                                    <p class="text-xs text-gray-600">
                                        {{ $panel['subtitle'] }} &mdash; Order #{{ $panel['order']->id }}
                                    </p>
                                </div>
                                <span class="inline-flex rounded-full px-2 py-1 text-xs font-semibold {{ $countClass }}">
                                    {{ $panel['rows']->count() }}
                                </span>
                            </div>
                        </div>

                        @if($panel['rows']->isEmpty())
                            <p class="px-6 py-8 text-center text-sm text-gray-500">
                                Nothing here &mdash; everything ordered here is ordered in the other too.
                            </p>
                        @else
                            <div class="overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200">
                                    <thead class="bg-gray-50">
                                        <tr>
                                            @if($canPick)
                                                @php $panelIds = $panel['rows']->map(fn ($row) => (string) $row['a']->id)->values(); @endphp
                                                <th class="w-10 px-4 py-2">
                                                    <input type="checkbox"
                                                           class="{{ $checkboxClass }}"
                                                           title="Pick every line in this panel"
                                                           :checked="allPicked(@js($panelIds))"
                                                           @change="$event.target.checked ? pickMany(@js($panelIds)) : unpickMany(@js($panelIds))">
                                                </th>
                                            @endif
                                            <th class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Product</th>
                                            <th class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wider text-gray-500">
                                                Sales @if($panelWeeks)<span class="normal-case">({{ $panelWeeks }}wk)</span>@endif
                                            </th>
                                            <th class="px-4 py-2 text-right text-xs font-medium uppercase tracking-wider text-gray-500">Stock</th>
                                            <th class="px-4 py-2 text-right text-xs font-medium uppercase tracking-wider text-gray-500">Ordered</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-200">
                                        @foreach($panel['rows'] as $row)
                                            <tr class="hover:bg-gray-50" :class="picked('{{ $row['a']->id }}') && 'bg-indigo-50'">
                                                @if($canPick)
                                                    <td class="px-4 py-2">
                                                        <input type="checkbox"
                                                               class="{{ $checkboxClass }}"
                                                               :checked="picked('{{ $row['a']->id }}')"
                                                               @change="toggle('{{ $row['a']->id }}')">
                                                    </td>
                                                @endif
                                                <td class="px-4 py-2">
                                                    <div class="text-sm font-medium text-gray-900">{{ $row['name'] }}</div>
                                                    <div class="text-xs text-gray-500">{{ $row['supplierCode'] }}</div>
                                                    <div class="mt-0.5 text-xs" data-christmas-product="{{ $row['a']->product_id }}" hidden></div>
                                                </td>
                                                <td class="px-4 py-2">
                                                    <x-sales-sparkline :weeks="$row['weeklySales']" :avg="$row['avgWeeklySales']" :stock="$row['stock']" :product="$row['a']->product_id" size="lg" />
                                                </td>
                                                <td class="whitespace-nowrap px-4 py-2 text-right">
                                                    <x-order-compare-stock :stock="$row['stock']" />
                                                </td>
                                                {{-- Wraps ("1 cases" / "(6 units)") so the row still fits when the Christmas toggle widens the sparkline. --}}
                                                <td class="px-4 py-2 text-right text-sm text-gray-700">
                                                    {{ $qtyLabel($row['a']) }}
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>

            {{-- In both, quantity changed --}}
            <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                <div class="border-b border-gray-200 bg-gray-50 px-6 py-3">
                    <div class="flex items-center justify-between">
                        <div>
                            <h3 class="text-sm font-semibold text-gray-900">In both, quantity changed</h3>
                            <p class="text-xs text-gray-600">
                                Change from Order A to Order B
                                @if($canPick) &mdash; tick the quantity you want, from A or from B, or just the difference where A orders more @endif
                            </p>
                        </div>
                        <span class="inline-flex rounded-full bg-gray-200 px-2 py-1 text-xs font-semibold text-gray-800">
                            {{ $changed->count() }}
                        </span>
                    </div>
                </div>

                @if($changed->isEmpty())
                    <p class="px-6 py-8 text-center text-sm text-gray-500">
                        Every product common to both orders was ordered in the same quantity.
                    </p>
                @else
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Product</th>
                                    <th class="px-6 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500">Stock</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Order A</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Order B</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">
                                        Change
                                        @if($canPick && $differenceIds->isNotEmpty())
                                            <label class="mt-1 flex cursor-pointer items-center gap-2 normal-case tracking-normal text-gray-600">
                                                <input type="checkbox"
                                                       class="{{ $checkboxClass }}"
                                                       title="Pick every difference where Order A orders more"
                                                       :checked="allPicked(@js($differenceIds))"
                                                       @change="$event.target.checked ? pickMany(@js($differenceIds)) : unpickMany(@js($differenceIds))">
                                                <span>Order all {{ $differenceIds->count() }} where A is more</span>
                                            </label>
                                        @endif
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 bg-white">
                                @foreach($changed as $row)
                                    @php
                                        $delta = $row['delta'];
                                        $deltaText = $num(abs($delta));
                                    @endphp
                                    <tr class="hover:bg-gray-50">
                                        <td class="px-6 py-3">
                                            <div class="text-sm font-medium text-gray-900">{{ $row['name'] }}</div>
                                            <div class="text-xs text-gray-500">{{ $row['supplierCode'] }}</div>
                                            <div class="mt-0.5 text-xs" data-christmas-product="{{ $row['a']->product_id }}" hidden></div>
                                        </td>
                                        <td class="whitespace-nowrap px-6 py-3 text-right">
                                            <x-order-compare-stock :stock="$row['stock']" />
                                        </td>
                                        @foreach(['a', 'b'] as $side)
                                            <td class="whitespace-nowrap px-6 py-3 text-sm text-gray-700"
                                                :class="picked('{{ $row[$side]->id }}') && 'bg-indigo-50'">
                                                @if($canPick)
                                                    <label class="inline-flex cursor-pointer items-center gap-2">
                                                        <input type="checkbox"
                                                               class="{{ $checkboxClass }}"
                                                               :checked="picked('{{ $row[$side]->id }}')"
                                                               @change="toggle('{{ $row[$side]->id }}')">
                                                        <span>{{ $qtyLabel($row[$side]) }}</span>
                                                    </label>
                                                @else
                                                    {{ $qtyLabel($row[$side]) }}
                                                @endif
                                            </td>
                                        @endforeach
                                        <td class="whitespace-nowrap px-6 py-3"
                                            @if($row['difference']) :class="picked('d{{ $row['a']->id }}') && 'bg-indigo-50'" @endif>
                                            <span class="text-sm font-semibold {{ $delta > 0 ? 'text-green-600' : 'text-orange-600' }}">
                                                {{ $delta > 0 ? '↑' : '↓' }} {{ $deltaText }} units
                                            </span>
                                            @if($canPick && $row['difference'])
                                                <label class="mt-1 flex cursor-pointer items-center gap-2 text-sm text-gray-700">
                                                    <input type="checkbox"
                                                           class="{{ $checkboxClass }}"
                                                           :checked="picked('d{{ $row['a']->id }}')"
                                                           @change="toggle('d{{ $row['a']->id }}')">
                                                    <span>Order the difference: {{ $differenceLabel($row) }}</span>
                                                </label>
                                            @endif
                                            @if($row['caseUnitsDiffer'])
                                                <div class="text-xs text-amber-700">
                                                    Case size changed ({{ (int) $row['a']->case_units }} &rarr; {{ (int) $row['b']->case_units }} units/case)
                                                </div>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            {{-- Identical in both: collapsed, it is the noise against the "what changed" question --}}
            @if($unchanged->isNotEmpty())
                <div class="overflow-hidden rounded-lg bg-white shadow-sm" x-data="{ open: false }">
                    <button type="button"
                            @click="open = !open"
                            class="flex w-full items-center justify-between px-6 py-3 text-left hover:bg-gray-50">
                        <div>
                            <h3 class="text-sm font-semibold text-gray-900">
                                Identical in both orders
                            </h3>
                            <p class="text-xs text-gray-600">
                                {{ $unchanged->count() }} {{ \Illuminate\Support\Str::plural('product', $unchanged->count()) }}
                                ordered at the same quantity
                            </p>
                        </div>
                        <svg class="h-5 w-5 flex-shrink-0 text-gray-400 transition-transform"
                             :class="open && 'rotate-180'"
                             fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                        </svg>
                    </button>

                    <div x-show="open" x-cloak class="border-t border-gray-200">
                        <ul class="divide-y divide-gray-200">
                            @foreach($unchanged as $row)
                                <li class="flex items-center justify-between px-6 py-2" :class="picked('{{ $row['a']->id }}') && 'bg-indigo-50'">
                                    <div class="flex min-w-0 items-center gap-3 pr-4">
                                        @if($canPick)
                                            <input type="checkbox"
                                                   class="{{ $checkboxClass }}"
                                                   :checked="picked('{{ $row['a']->id }}')"
                                                   @change="toggle('{{ $row['a']->id }}')">
                                        @endif
                                        <span class="text-sm text-gray-900">{{ $row['name'] }}</span>
                                        <span class="ml-2 text-xs text-gray-500">{{ $row['supplierCode'] }}</span>
                                        <span class="ml-2 text-xs" data-christmas-product="{{ $row['a']->product_id }}" hidden></span>
                                    </div>
                                    <div class="flex items-center gap-4 whitespace-nowrap">
                                        <span class="text-xs text-gray-500">
                                            stock <x-order-compare-stock :stock="$row['stock']" />
                                        </span>
                                        <span class="text-sm text-gray-500">{{ $qtyLabel($row['a']) }}</span>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            @endif

            @if($canPick)
                {{-- Picked lines become one draft order. Sticky so the button follows the tables. --}}
                <form method="POST"
                      action="{{ route('orders.compare.selection') }}"
                      x-show="selected.length > 0"
                      x-cloak
                      class="sticky bottom-0 z-10 flex flex-wrap items-center justify-between gap-3 rounded-t-lg border border-gray-200 bg-white px-6 py-3 shadow-lg">
                    @csrf
                    <input type="hidden" name="a" value="{{ $orderA->id }}">
                    <input type="hidden" name="b" value="{{ $orderB->id }}">
                    <template x-for="id in selected" :key="id">
                        <input type="hidden"
                               :name="isDifference(id) ? 'differences[]' : 'items[]'"
                               :value="isDifference(id) ? id.slice(1) : id">
                    </template>

                    <div class="text-sm text-gray-700">
                        <span class="font-semibold text-gray-900" x-text="selected.length"></span>
                        <span x-text="selected.length === 1 ? 'line picked' : 'lines picked'"></span>
                        <span class="text-gray-500">
                            &mdash; <span x-text="units(totals.units)"></span> units,
                            &euro;<span x-text="totals.value.toFixed(2)"></span>
                        </span>
                        <span class="block text-xs text-gray-500">
                            <span x-text="totals.fromA"></span> from order #{{ $orderA->id }},
                            <span x-text="totals.fromB"></span> from order #{{ $orderB->id }}<template x-if="totals.differences > 0"><span>,
                            <span x-text="totals.differences"></span> as the difference (A &minus; B)</span></template>.
                            Each line keeps the quantity of the order it was picked from; a difference is rounded up to whole cases.
                        </span>
                    </div>

                    <div class="flex flex-wrap items-center gap-3">
                        <label class="flex items-center gap-2 text-xs font-medium text-gray-700">
                            Delivery date
                            <input type="date"
                                   name="order_date"
                                   value="{{ old('order_date', optional($orderA->order_date)->format('Y-m-d')) }}"
                                   required
                                   class="rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                        </label>
                        <button type="button"
                                @click="selected = []"
                                class="text-sm text-gray-500 underline hover:text-gray-700">
                            Clear
                        </button>
                        <button type="submit"
                                class="inline-flex items-center rounded bg-indigo-600 px-4 py-2 text-sm font-bold text-white hover:bg-indigo-700">
                            Create draft order from picked lines
                        </button>
                    </div>
                </form>
            @endif

        </div>
    </div>

    @push('scripts')
    <script>
        document.addEventListener('alpine:init', () => {
            // lines: { orderItemId: { p: productId, o: orderSessionId, u: units, v: value } }
            // plus { 'd' + Order A's orderItemId: { p, o: null, d: true, u, v } } for "the difference".
            Alpine.data('compareSelection', (lines, orders) => ({
                selected: [],

                picked(id) {
                    return this.selected.includes(String(id));
                },

                isDifference(id) {
                    return lines[id]?.d === true;
                },

                // One product at most once: ticking its quantity in one order, or
                // the difference, unticks whatever else was ticked for it.
                toggle(id) {
                    id = String(id);
                    if (this.picked(id)) {
                        this.selected = this.selected.filter((s) => s !== id);
                        return;
                    }
                    const product = lines[id]?.p;
                    this.selected = [...this.selected.filter((s) => lines[s]?.p !== product), id];
                },

                pickMany(ids) {
                    ids.map(String).filter((id) => !this.picked(id)).forEach((id) => this.toggle(id));
                },

                unpickMany(ids) {
                    const drop = new Set(ids.map(String));
                    this.selected = this.selected.filter((s) => !drop.has(s));
                },

                allPicked(ids) {
                    return ids.length > 0 && ids.every((id) => this.picked(id));
                },

                get totals() {
                    return this.selected.reduce((t, id) => {
                        const line = lines[id] || { u: 0, v: 0, o: null };
                        t.units += line.u;
                        t.value += line.v;
                        if (line.o === orders.a) t.fromA++;
                        if (line.o === orders.b) t.fromB++;
                        if (line.d) t.differences++;
                        return t;
                    }, { units: 0, value: 0, fromA: 0, fromB: 0, differences: 0 });
                },

                units(n) {
                    return Number.isInteger(n) ? String(n) : n.toFixed(3).replace(/0+$/, '').replace(/\.$/, '');
                },
            }));
        });
    </script>
    @endpush
</x-admin-layout>
