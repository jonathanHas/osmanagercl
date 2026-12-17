<x-shop-layout title="Pinned tickets" :back="$canUseTill ? route('shop.till.index') : route('shop.home')">
    {{-- Read only: everything on the till's pinned list, whoever put it there. --}}
    <main class="shop-page">
        @if ($error)
            <p class="shop-notice shop-notice--bad"><x-shop.icon name="alert" size="sm" />{{ $error }}</p>
        @else
            <div class="shop-totals">
                <div class="shop-total"><span class="shop-label">On the till</span><span class="shop-total__value">{{ $counts['all'] }}</span></div>
                <div class="shop-total"><span class="shop-label">Sent from here</span><span class="shop-total__value">{{ $counts['osm'] }}</span></div>
                <div class="shop-total"><span class="shop-label">Pinned at a till</span><span class="shop-total__value">{{ $counts['till'] }}</span></div>
                <div class="shop-total"><span class="shop-label">Waiting to be paid</span><span class="shop-total__value">&euro;{{ number_format($waiting, 2) }}</span></div>
            </div>

            <nav class="shop-seg shop-seg--block" aria-label="Which tickets">
                @foreach (['all' => 'All', 'osm' => 'Sent from here', 'till' => 'Pinned at a till'] as $key => $text)
                    <a class="shop-seg__opt" href="{{ route('shop.till.pinned', $key === 'all' ? [] : ['from' => $key]) }}"@if ($from === $key) aria-current="page"@endif>{{ $text }} ({{ $counts[$key] }})</a>
                @endforeach
            </nav>

            @if (empty($tickets))
                <div class="shop-empty">
                    <div class="shop-empty__icon"><x-shop.icon name="check" size="xl" /></div>
                    <p class="shop-empty__title">Nothing pinned</p>
                    <p class="shop-empty__text">{{ $from === 'all' ? 'The till has no pinned tickets.' : 'No tickets of this kind are on the till.' }}</p>
                </div>
            @else
                <div class="shop-pinned">
                    @foreach ($tickets as $ticket)
                        @php
                            $days = $ticket['pinned_at'] ? (int) $ticket['pinned_at']->diffInDays($now) : null;
                            $age = $ticket['pinned_at'] ? $ticket['pinned_at']->diffForHumans($now, ['syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE, 'short' => false]) : null;
                            $source = match (true) {
                                $ticket['pin'] === null => 'Pinned at a till',
                                $ticket['pin']->basket !== null => 'Scanned basket',
                                default => 'Hamper order',
                            };
                        @endphp
                        @if ($ticket['readable'])
                            <details class="shop-pinned__ticket">
                                <summary>
                                    <span class="shop-pinned__name">{{ $ticket['name'] }}</span>
                                    <span class="shop-pinned__total">&euro;{{ number_format($ticket['total'], 2) }}</span>
                                    <span class="shop-pinned__tags">
                                        <span class="shop-pill {{ $ticket['pin'] ? 'shop-pill--sage' : 'shop-pill--muted' }}">{{ $source }}</span>
                                        <span class="shop-pill {{ $days >= 7 ? 'shop-pill--bad' : ($days >= 1 ? 'shop-pill--warn' : 'shop-pill--ok') }}">{{ $age }} old</span>
                                        <span class="shop-meta">{{ count($ticket['lines']) }} {{ count($ticket['lines']) === 1 ? 'line' : 'lines' }}@if ($ticket['customer']) &middot; {{ $ticket['customer'] }}@endif @if ($ticket['pin']?->pusher) &middot; sent by {{ $ticket['pin']->pusher->name }}@endif</span>
                                    </span>
                                </summary>
                                <div class="shop-pinned__lines">
                                    <p class="shop-meta">Pinned {{ $ticket['pinned_at']->format('D j M Y, H:i') }}</p>
                                    @foreach ($ticket['lines'] as $line)
                                        <div class="shop-pinned__line">
                                            <span>{{ rtrim(rtrim(number_format($line['quantity'], 3, '.', ''), '0'), '.') }} &times;</span>
                                            <span>{{ $line['name'] }}@unless ($line['has_product']) <span class="shop-meta">(not a till product)</span>@endunless</span>
                                            <span>&euro;{{ number_format($line['value'], 2) }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </details>
                        @else
                            <div class="shop-pinned__ticket is-unreadable">
                                <div class="shop-pinned__head">
                                    <span class="shop-pinned__name">{{ $ticket['name'] }}</span>
                                    <span class="shop-pinned__total">&ndash;</span>
                                    <span class="shop-pinned__tags">
                                        <span class="shop-pill shop-pill--muted">{{ $source }}</span>
                                        <span class="shop-meta">This ticket could not be read, so only its name is shown. Open it at the till to see it.</span>
                                    </span>
                                </div>
                            </div>
                        @endif
                    @endforeach
                </div>
            @endif
        @endif
    </main>
</x-shop-layout>
