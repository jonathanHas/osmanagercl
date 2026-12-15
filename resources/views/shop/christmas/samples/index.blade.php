@php
    use App\Models\TillPin;
@endphp

<x-shop-layout title="Sample hampers" :back="route('customer-requests.christmas.index')">
    <main class="shop-page">
        <p class="shop-meta">
            Hampers made up from the shop to sell as they stand. When one sells, send it to the till from its page
            instead of scanning what is in it: the stock comes off as usual when the ticket is paid.
        </p>

        @if ($samples->isNotEmpty())
            <div class="shop-list">
                @foreach ($samples as $sample)
                    @php
                        $contents = $sample->items->reject(fn ($item) => $item->section === \App\Models\CustomerRequestItem::SECTION_HAMPER);
                        $names = $contents->take(4)->map(fn ($item) => $item->label())->implode(', ');
                        $more = $contents->count() - 4;
                        $value = $sample->hamperContentsValue();
                        $sold = $sample->tillPins->whereNotNull('sold_at')->count();
                        $state = $tillStates[$sample->id] ?? null;
                    @endphp
                    <a class="shop-row shop-xmas-order" href="{{ route('customer-requests.christmas.samples.show', $sample) }}">
                        <div class="shop-row__main">
                            <span class="shop-row__title">{{ $sample->customer_name }}</span>
                            <span class="shop-row__meta">
                                @if ($contents->isNotEmpty())
                                    {{ $contents->count() }} {{ $contents->count() === 1 ? 'item' : 'items' }}:
                                    {{ $names }}@if ($more > 0), +{{ $more }} more @endif
                                @else
                                    Nothing in it yet
                                @endif
                            </span>
                        </div>

                        <div class="shop-inline">
                            @if (in_array($state, [TillPin::STATE_PINNED, TillPin::STATE_OPEN], true))
                                <span class="shop-pill shop-pill--sage">{{ TillPin::STATE_LABELS[$state] }}</span>
                            @endif
                            @if ($sold > 0)
                                <span class="shop-pill shop-pill--ok">{{ $sold }} sold</span>
                            @endif
                            @if ($value !== null)
                                <span class="shop-row__qty">€{{ number_format($value, 2) }}</span>
                            @endif
                        </div>
                        <x-shop.icon name="chevron-right" />
                    </a>
                @endforeach
            </div>
        @else
            <div class="shop-empty">
                <div class="shop-empty__icon"><x-shop.icon name="gift" size="xl" /></div>
                <p class="shop-empty__title">No sample hampers yet</p>
                <p class="shop-empty__text">Make one up with New sample hamper, then send it to the till whenever one sells.</p>
            </div>
        @endif

        <div class="shop-actions">
            <a class="shop-btn shop-btn--primary shop-btn--lg" href="{{ route('customer-requests.christmas.samples.create') }}">
                <x-shop.icon name="plus" />
                New sample hamper
            </a>
        </div>
    </main>
</x-shop-layout>
