<x-admin-layout>
    @php
        $kinds = [
            'merged' => ['Two days in one close', 'bg-red-900/50 text-red-300', 'border-red-500'],
            'stale' => ['Sales on a finished close', 'bg-red-900/50 text-red-300', 'border-red-500'],
            'dates' => ['Dates out of order', 'bg-amber-900/50 text-amber-300', 'border-amber-500'],
            'noclose' => ['Close Cash not pressed', 'bg-amber-900/50 text-amber-300', 'border-amber-500'],
        ];
        $eur = fn ($v) => '€'.number_format((float) $v, 2);
    @endphp

    <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">

        <div>
            <h2 class="text-2xl font-bold text-gray-900 dark:text-gray-100">Till Close Check</h2>
            <p class="text-sm text-gray-600 dark:text-gray-400 mt-1 max-w-3xl">
                Each press of Close Cash should end one close and start the next. Now and then the till opens the
                new close but keeps putting sales on the old one, so two days end up together and the new close
                sits empty. This page finds those and puts the sales back where they belong.
            </p>
        </div>

        @if (session('success'))
            <div class="bg-green-100 dark:bg-green-900/30 border border-green-400 dark:border-green-600 text-green-700 dark:text-green-300 px-4 py-3 rounded">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="bg-red-100 dark:bg-red-900/30 border border-red-400 dark:border-red-600 text-red-700 dark:text-red-300 px-4 py-3 rounded">{{ session('error') }}</div>
        @endif
        @if ($error)
            <div class="bg-red-100 dark:bg-red-900/30 border border-red-400 dark:border-red-600 text-red-700 dark:text-red-300 px-4 py-3 rounded">{{ $error }}</div>
        @endif

        {{-- Tills at a glance --}}
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
            @foreach ($tills as $t)
                <div class="bg-gray-800 rounded-lg p-5">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xl font-semibold text-gray-100">{{ $t['till']->name }}</span>
                        @if ($t['problems'] > 0)
                            <span class="px-2.5 py-0.5 rounded-full text-xs font-medium bg-red-900/50 text-red-300">{{ $t['problems'] }} to look at</span>
                        @else
                            <span class="px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-900/50 text-green-300">All closes fine</span>
                        @endif
                    </div>
                    <div class="text-sm text-gray-300 mt-2">
                        @if ($t['open'])
                            Open close <span class="font-semibold">#{{ $t['open']->HOSTSEQUENCE }}</span> since {{ $t['open']->DATESTART?->format('D j M, H:i') }}
                        @else
                            No open close
                        @endif
                    </div>
                </div>
            @endforeach
        </div>

        {{-- Problems --}}
        <div class="space-y-3">
            <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">
                {{ $problems->isEmpty() ? 'Nothing needs a look' : 'Needs a look ('.$problems->count().')' }}
            </h3>

            @if ($problems->isEmpty() && ! $error)
                <div class="bg-gray-800 rounded-lg p-5 text-sm text-gray-400">
                    Every close in the last {{ $thresholds['years'] }} years on the active tills holds one day's sales.
                </div>
            @endif

            @foreach ($problems as $i => $p)
                <details class="bg-gray-800 rounded-lg border-l-4 {{ $kinds[$p['kind']][2] }}" @if ($i === 0) open @endif>
                    <summary class="cursor-pointer px-5 py-4 flex flex-wrap items-center gap-x-4 gap-y-2">
                        <div class="flex-1 min-w-0" style="flex-basis: 20rem">
                            <div class="font-semibold text-gray-100">{{ $p['title'] }}</div>
                            <div class="text-sm text-gray-400">{{ $p['sub'] }}</div>
                        </div>
                        <span class="px-2.5 py-0.5 rounded-full text-xs font-medium whitespace-nowrap {{ $kinds[$p['kind']][1] }}">{{ $kinds[$p['kind']][0] }}</span>
                    </summary>

                    <div class="border-t border-gray-700 px-5 py-4 space-y-5" x-data="{ confirm: false }">
                        <p class="text-sm text-gray-300 max-w-3xl">{{ $p['what'] }}</p>

                        @if ($p['days'])
                            <div class="flex flex-wrap gap-x-5 gap-y-1 text-xs text-gray-300">
                                @foreach ($p['closes'] as $c)
                                    <span><span class="inline-block w-2.5 h-2.5 rounded-sm mr-1.5" style="background: {{ $c['colour'] }}"></span>Close #{{ $c['seq'] }}</span>
                                @endforeach
                                <span><span class="inline-block mr-1.5 align-middle" style="border-left: 2px dashed #e5e7eb; height: 12px"></span>Close Cash pressed</span>
                            </div>

                            <div class="overflow-x-auto">
                                <div class="space-y-3" style="min-width: {{ max(420, count($p['days']) * 190) }}px">
                                    @foreach ($p['fixable'] ? ['now' => 'Now', 'after' => 'After'] : ['now' => 'Now'] as $which => $label)
                                        <div class="flex gap-3">
                                            <div class="w-12 flex-none pt-6 text-xs font-semibold uppercase tracking-wide text-gray-400">{{ $label }}</div>
                                            <div class="flex-1 grid gap-2" style="grid-template-columns: repeat({{ count($p['days']) }}, minmax(0, 1fr))">
                                                @foreach ($p['days'] as $day)
                                                    <div class="min-w-0">
                                                        <div class="text-xs font-semibold text-gray-200 mb-1">{{ $day['label'] }}</div>
                                                        <div class="relative rounded bg-gray-900" style="height: 38px">
                                                            <div class="absolute inset-y-0 border-l border-gray-700" style="left: 40%"></div>
                                                            <div class="absolute inset-y-0 border-l border-gray-700" style="left: 80%"></div>
                                                            @foreach ($day['segments'] as $s)
                                                                <div class="absolute rounded-sm"
                                                                     title="{{ substr($s['from'], 11, 5) }} to {{ substr($s['to'], 11, 5) }}"
                                                                     style="left: {{ $s['left'] }}%; width: {{ $s['width'] }}%; min-width: 6px; background: {{ $s[$which]['colour'] }};
                                                                            top: {{ $day['two'] ? ($s['lane'] ? 21 : 4) : 5 }}px; height: {{ $day['two'] ? 13 : 28 }}px;
                                                                            {{ $which === 'after' && $s['moved'] ? 'outline: 2px solid #f9fafb; outline-offset: 1px;' : '' }}"></div>
                                                            @endforeach
                                                            @foreach ($day['marks'] as $m)
                                                                <div class="absolute" title="Close Cash {{ $m['time'] }}" style="left: {{ $m['left'] }}%; top: -3px; bottom: -3px; border-left: 2px dashed #e5e7eb"></div>
                                                            @endforeach
                                                        </div>
                                                        <div class="flex justify-between text-gray-500 mt-0.5" style="font-size: 10px"><span>06</span><span>12</span><span>18</span><span>21</span></div>
                                                        @foreach ($day['segments'] as $s)
                                                            <div class="text-xs text-gray-400 leading-snug">
                                                                <span class="inline-block w-2 h-2 rounded-sm mr-1" style="background: {{ $s[$which]['colour'] }}"></span><span class="text-gray-200 font-medium">#{{ $s[$which]['seq'] }}</span>
                                                                · {{ $s['n'] }} {{ $s['n'] === 1 ? 'receipt' : 'receipts' }} · {{ $eur($s['takings']) }}@if ($which === 'after' && $s['moved']) · <span class="text-gray-100 underline">moved</span>@endif
                                                            </div>
                                                        @endforeach
                                                        @if ($day['marks'])
                                                            <div class="text-gray-500 mt-0.5" style="font-size: 11px">Close Cash {{ collect($day['marks'])->pluck('time')->join(', ') }}</div>
                                                        @endif
                                                    </div>
                                                @endforeach
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        @if ($p['fixable'])
                            <div class="grid grid-cols-1 xl:grid-cols-2 gap-5">
                                @if ($p['totals'])
                                    <div>
                                        <h4 class="text-sm font-semibold text-gray-100 mb-2">Each close, before and after</h4>
                                        <div class="overflow-x-auto">
                                            <table class="min-w-full text-sm">
                                                <thead>
                                                    <tr class="text-xs uppercase tracking-wide text-gray-400 border-b border-gray-700">
                                                        <th class="text-left py-1.5 pr-3">Close</th>
                                                        <th class="text-right py-1.5 px-3">Receipts</th>
                                                        <th class="text-right py-1.5 px-3">Takings</th>
                                                        <th class="text-right py-1.5 pl-3">Cash</th>
                                                    </tr>
                                                </thead>
                                                <tbody class="text-gray-200">
                                                    @foreach ($p['totals'] as $t)
                                                        <tr class="border-b border-gray-700/60">
                                                            <td class="py-1.5 pr-3 whitespace-nowrap"><span class="inline-block w-2.5 h-2.5 rounded-sm mr-1.5" style="background: {{ $t['colour'] }}"></span>#{{ $t['seq'] }}</td>
                                                            <td class="py-1.5 px-3 text-right whitespace-nowrap tabular-nums"><span class="text-gray-500 line-through mr-1">{{ $t['receipts'][0] }}</span>{{ $t['receipts'][1] }}</td>
                                                            <td class="py-1.5 px-3 text-right whitespace-nowrap tabular-nums"><span class="text-gray-500 line-through mr-1">{{ $eur($t['takings'][0]) }}</span>{{ $eur($t['takings'][1]) }}</td>
                                                            <td class="py-1.5 pl-3 text-right whitespace-nowrap tabular-nums"><span class="text-gray-500 line-through mr-1">{{ $eur($t['cash'][0]) }}</span>{{ $eur($t['cash'][1]) }}</td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                @endif
                                <div>
                                    <h4 class="text-sm font-semibold text-gray-100 mb-2">What the fix writes to the till</h4>
                                    <ul class="space-y-2">
                                        @foreach ($p['writes'] as $w)
                                            <li class="bg-gray-900 rounded px-3 py-2 text-sm text-gray-200">
                                                {{ $w['text'] }}
                                                <div class="font-mono text-xs text-gray-400 break-all mt-0.5">{{ $w['code'] }}</div>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            </div>
                        @endif

                        <div class="text-sm text-gray-400 max-w-3xl space-y-1">
                            @forelse ($p['counts'] as $c)
                                <p>
                                    Till count on close #{{ $c['seq'] }} ({{ $c['date'] }}){{ $c['counted'] ? ', variance '.$eur($c['variance']) : ', not counted yet' }}.
                                    @if ($p['moved'] > 0) Its till total and variance are worked out again when the fix is applied. @else It does not change. @endif
                                </p>
                            @empty
                                <p>No till count is saved against {{ count($p['closes']) > 1 ? 'these closes' : 'this close' }}.</p>
                            @endforelse
                            @if ($p['still_happening'])
                                <p class="text-amber-300">
                                    The last misplaced sale was at {{ \Carbon\Carbon::parse(collect($p['days'])->flatMap(fn ($d) => $d['segments'])->where('moved', true)->max('to'))->format('H:i') }},
                                    so the till may still be writing to the old close. Closing the till program and opening it again should stop that.
                                    Any more that appear after the fix will show here again.
                                </p>
                            @endif
                        </div>

                        <div x-show="!confirm" class="flex flex-wrap items-center gap-2">
                            @if ($p['fixable'])
                                <button type="button" x-on:click="confirm = true" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-md">Apply this fix…</button>
                            @endif
                            <form method="POST" action="{{ route('tools.till-close-check.checked') }}">
                                @csrf
                                <input type="hidden" name="signature" value="{{ $p['signature'] }}">
                                <button type="submit" class="px-4 py-2 bg-gray-700 hover:bg-gray-600 text-gray-100 text-sm font-medium rounded-md">{{ $p['fixable'] ? 'Leave as it is' : 'Mark as checked' }}</button>
                            </form>
                        </div>

                        @if ($p['fixable'])
                            <div x-show="confirm" x-cloak class="border border-red-600 bg-red-900/20 rounded-md px-4 py-3 space-y-3">
                                <p class="text-sm text-gray-200">
                                    <span class="font-semibold">Write these changes to the live till database?</span>
                                    Do it while the tills are quiet. Every row changed is recorded, so the fix can be undone from this page.
                                </p>
                                <div class="flex flex-wrap gap-2">
                                    <form method="POST" action="{{ route('tools.till-close-check.apply') }}">
                                        @csrf
                                        <input type="hidden" name="signature" value="{{ $p['signature'] }}">
                                        <button type="submit" class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white text-sm font-medium rounded-md">Yes, apply the fix</button>
                                    </form>
                                    <button type="button" x-on:click="confirm = false" class="px-4 py-2 bg-gray-700 hover:bg-gray-600 text-gray-100 text-sm font-medium rounded-md">Cancel</button>
                                </div>
                            </div>
                        @endif
                    </div>
                </details>
            @endforeach
        </div>

        {{-- Recent closes --}}
        <div class="space-y-3">
            <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">Recent closes</h3>
            <div class="grid grid-cols-1 gap-4">
                @foreach ($tills as $t)
                    <div class="bg-gray-800 rounded-lg p-5">
                        <h4 class="text-sm font-semibold text-gray-100 mb-2">{{ $t['till']->name }}</h4>
                        <div class="overflow-x-auto">
                            <table class="min-w-full text-sm">
                                <thead>
                                    <tr class="text-xs uppercase tracking-wide text-gray-400 border-b border-gray-700">
                                        <th class="text-left py-1.5 pr-3">Close</th>
                                        <th class="text-left py-1.5 px-3">Started</th>
                                        <th class="text-left py-1.5 px-3">Ended</th>
                                        <th class="text-right py-1.5 px-3">Receipts</th>
                                        <th class="text-right py-1.5 px-3">Takings</th>
                                        <th class="text-left py-1.5 pl-3">Check</th>
                                    </tr>
                                </thead>
                                <tbody class="text-gray-200">
                                    @foreach ($t['recent'] as $r)
                                        <tr class="border-b border-gray-700/60">
                                            <td class="py-1.5 pr-3 whitespace-nowrap">#{{ $r['seq'] }}</td>
                                            <td class="py-1.5 px-3 whitespace-nowrap">{{ $r['start']?->format('D j M H:i') }}</td>
                                            <td class="py-1.5 px-3 whitespace-nowrap">{!! $r['end'] ? e($r['end']->format('D j M H:i')) : '<span class="text-gray-500">still open</span>' !!}</td>
                                            <td class="py-1.5 px-3 text-right tabular-nums">{{ $r['receipts'] }}</td>
                                            <td class="py-1.5 px-3 text-right tabular-nums whitespace-nowrap">{{ $r['receipts'] ? $eur($r['takings']) : '' }}</td>
                                            <td class="py-1.5 pl-3 whitespace-nowrap">
                                                @if ($r['flagged'])
                                                    <span class="px-2 py-0.5 rounded-full text-xs font-medium bg-red-900/50 text-red-300">Look above</span>
                                                @elseif ($r['end'])
                                                    <span class="px-2 py-0.5 rounded-full text-xs font-medium bg-green-900/50 text-green-300">Fine</span>
                                                @else
                                                    <span class="px-2 py-0.5 rounded-full text-xs font-medium bg-gray-700 text-gray-300">Open</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        {{-- Diagnostics --}}
        @if ($diagnostics)
            <div class="space-y-3" x-data="{ copied: false }">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">What the till recorded, {{ \Carbon\Carbon::parse($diagnostics['from'])->format('j M') }} to {{ \Carbon\Carbon::parse($diagnostics['until'])->format('j M Y') }}</h3>
                        <p class="text-sm text-gray-600 dark:text-gray-400">Every close and every day's sales on every till name, whether or not anything is flagged.</p>
                    </div>
                    <form method="GET" action="{{ route('tools.till-close-check') }}" class="flex items-center gap-2">
                        <label for="until" class="text-sm text-gray-600 dark:text-gray-400">Ten days up to</label>
                        <input type="date" id="until" name="until" value="{{ $diagnostics['until'] }}" class="rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white text-sm">
                        <button type="submit" class="px-3 py-1.5 bg-gray-700 hover:bg-gray-800 text-white text-sm font-medium rounded-md">Show</button>
                    </form>
                </div>

                <div class="bg-gray-800 rounded-lg p-5 space-y-5">
                    <div>
                        <h4 class="text-sm font-semibold text-gray-100 mb-2">Sales by day, and the close each went on</h4>
                        @forelse ($diagnostics['days'] as $day => $lines)
                            @php
                                // Odd: one till name with real sales (not just a few after closing) on two closes in a day.
                                $odd = collect($lines)->where('n', '>=', $thresholds['stale'])->groupBy('host')->contains(fn ($g) => $g->count() > 1);
                            @endphp
                            <div class="flex flex-wrap gap-x-4 border-b border-gray-700/60 py-1.5 text-sm">
                                <div class="w-28 flex-none font-medium {{ $odd ? 'text-amber-300' : 'text-gray-100' }}">{{ \Carbon\Carbon::parse($day)->format('D j M') }}</div>
                                <div class="flex-1 min-w-0 space-y-0.5">
                                    @foreach ($lines as $l)
                                        <div class="text-gray-300">
                                            <span class="text-gray-100 font-medium">{{ $l['close'] }}</span>
                                            · {{ $l['n'] }} {{ $l['n'] === 1 ? 'receipt' : 'receipts' }} · {{ substr($l['first'], 0, 5) }} to {{ substr($l['last'], 0, 5) }}
                                            · {{ $eur($l['takings']) }} · cash {{ $eur($l['cash']) }}
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @empty
                            <p class="text-sm text-gray-400">No sales in these days.</p>
                        @endforelse
                        <p class="text-xs text-gray-500 mt-2">A day in amber has {{ $thresholds['stale'] }} or more sales on two closes of the same till. A few sales after closing time on the next close is normal.</p>
                    </div>

                    <div>
                        <h4 class="text-sm font-semibold text-gray-100 mb-2">Closes that started, ended or took a sale in these days</h4>
                        <div class="overflow-x-auto">
                            <table class="min-w-full text-sm">
                                <thead>
                                    <tr class="text-xs uppercase tracking-wide text-gray-400 border-b border-gray-700">
                                        <th class="text-left py-1.5 pr-3">Close</th>
                                        <th class="text-left py-1.5 px-3">Started</th>
                                        <th class="text-left py-1.5 px-3">Ended</th>
                                        <th class="text-right py-1.5 px-3">Receipts</th>
                                        <th class="text-left py-1.5 px-3">First sale</th>
                                        <th class="text-left py-1.5 px-3">Last sale</th>
                                        <th class="text-left py-1.5 pl-3">Id</th>
                                    </tr>
                                </thead>
                                <tbody class="text-gray-200">
                                    @foreach ($diagnostics['closes'] as $c)
                                        <tr class="border-b border-gray-700/60">
                                            <td class="py-1.5 pr-3 whitespace-nowrap">{{ $c['host'] }} #{{ $c['seq'] }}@if ($c['newest']) <span class="text-xs text-gray-400">newest</span>@endif</td>
                                            <td class="py-1.5 px-3 whitespace-nowrap">{{ $c['start'] ? \Carbon\Carbon::parse($c['start'])->format('D j M H:i:s') : '' }}</td>
                                            <td class="py-1.5 px-3 whitespace-nowrap">{!! $c['end'] ? e(\Carbon\Carbon::parse($c['end'])->format('D j M H:i:s')) : '<span class="text-amber-300">open</span>' !!}</td>
                                            <td class="py-1.5 px-3 text-right tabular-nums">{{ $c['receipts'] }}</td>
                                            <td class="py-1.5 px-3 whitespace-nowrap">{{ $c['first'] ? \Carbon\Carbon::parse($c['first'])->format('D j M H:i') : '' }}</td>
                                            <td class="py-1.5 px-3 whitespace-nowrap">{{ $c['last'] ? \Carbon\Carbon::parse($c['last'])->format('D j M H:i') : '' }}</td>
                                            <td class="py-1.5 pl-3 font-mono text-xs text-gray-400">{{ substr($c['money'], 0, 8) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div>
                        <div class="flex items-center justify-between gap-3 mb-2">
                            <h4 class="text-sm font-semibold text-gray-100">The same as text, to copy</h4>
                            <button type="button" class="px-3 py-1 bg-gray-700 hover:bg-gray-600 text-gray-100 text-xs font-medium rounded-md"
                                    x-on:click="$refs.dump.select(); navigator.clipboard?.writeText($refs.dump.value).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"
                                    x-text="copied ? 'Copied' : 'Copy'">Copy</button>
                        </div>
                        <textarea x-ref="dump" id="till-close-dump" readonly rows="8" class="w-full rounded-md bg-gray-900 border-gray-700 text-gray-300 font-mono text-xs">{{ $diagnostics['text'] }}</textarea>
                    </div>
                </div>
            </div>
        @endif

        {{-- Log --}}
        <div class="space-y-3">
            <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">Fixes made here</h3>
            <div class="bg-gray-800 rounded-lg p-5">
                @if ($log->isEmpty())
                    <p class="text-sm text-gray-400">No fixes yet. Each one is listed here with who made it and when, and can be undone.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="min-w-full text-sm">
                            <thead>
                                <tr class="text-xs uppercase tracking-wide text-gray-400 border-b border-gray-700">
                                    <th class="text-left py-1.5 pr-3">When</th>
                                    <th class="text-left py-1.5 px-3">Who</th>
                                    <th class="text-left py-1.5 px-3">Problem</th>
                                    <th class="text-left py-1.5 px-3">What was done</th>
                                    <th class="text-left py-1.5 pl-3"></th>
                                </tr>
                            </thead>
                            <tbody class="text-gray-200">
                                @foreach ($log as $fix)
                                    <tr class="border-b border-gray-700/60 align-top">
                                        <td class="py-2 pr-3 whitespace-nowrap">{{ $fix->created_at->format('j M Y H:i') }}</td>
                                        <td class="py-2 px-3 whitespace-nowrap">{{ $fix->user?->name ?? 'Unknown' }}</td>
                                        <td class="py-2 px-3">{{ $fix->pos_host }}: {{ $fix->title }}</td>
                                        <td class="py-2 px-3 text-gray-300">{{ $fix->detail }}</td>
                                        <td class="py-2 pl-3 whitespace-nowrap">
                                            @if ($fix->undone_at)
                                                <span class="text-gray-400">{{ $fix->action === 'fix' ? 'Undone' : 'Put back' }} {{ $fix->undone_at->format('j M H:i') }}{{ $fix->undoneBy ? ' by '.$fix->undoneBy->name : '' }}</span>
                                            @else
                                                <form method="POST" action="{{ route('tools.till-close-check.undo', $fix) }}"
                                                      @if ($fix->action === 'fix') onsubmit="return confirm('Undo this fix? The till rows it changed go back to how they were.');" @endif>
                                                    @csrf
                                                    <button type="submit" class="px-3 py-1 bg-gray-700 hover:bg-gray-600 text-gray-100 text-xs font-medium rounded-md">{{ $fix->action === 'fix' ? 'Undo this fix' : 'Put back on the list' }}</button>
                                                </form>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>

        {{-- Rules --}}
        <div class="bg-gray-800 rounded-lg p-5">
            <h3 class="text-lg font-semibold text-gray-100 mb-2">How a close gets flagged</h3>
            <ol class="list-decimal list-inside text-sm text-gray-300 space-y-1 max-w-3xl">
                <li><span class="text-gray-100 font-medium">Two days in one close.</span> {{ $thresholds['day'] }} or more receipts on more than one date, and an empty close that was opened in between and left open.</li>
                <li><span class="text-gray-100 font-medium">Sales on a finished close.</span> {{ $thresholds['stale'] }} or more receipts timed after the close they sit on had ended. One or two late receipts are normal and ignored.</li>
                <li><span class="text-gray-100 font-medium">Dates out of order.</span> A close that starts after it ends.</li>
                <li><span class="text-gray-100 font-medium">Close Cash not pressed.</span> Two days in one close with no spare close in between. Shown so you know; there is nothing to put back.</li>
            </ol>
            <p class="text-xs text-gray-500 mt-3 max-w-3xl">
                Receipts are moved by time (everything after the moment Close Cash was pressed), not by date, so sales rung up
                after closing on the same evening land where the till would have put them. Closes on active tills from the last
                {{ $thresholds['years'] }} years are checked. The till count shows a warning while a close it is counting is on this list.
            </p>
        </div>
    </div>
</x-admin-layout>
