@php
    use App\Models\CustomerRequest;
    use App\Models\TillPin;

    $stateTone = [
        'new' => ['shop-pill--muted', 'To pack'],
        'part' => ['shop-pill--warn', 'Part packed'],
        'packed' => ['shop-pill--ok', 'Packed'],
        'collected' => ['shop-pill--ok', 'Collected'],
        'cancelled' => ['shop-pill--muted', 'Cancelled'],
    ];
@endphp

<x-shop-layout title="Christmas orders" :back="route('customer-requests.index')">
    <main class="shop-page">
        <div class="shop-between">
            <div class="shop-seg" role="group" aria-label="View">
                <a class="shop-seg__opt" href="{{ route('customer-requests.christmas.index') }}" @if (! $collected) aria-current="page" @endif>
                    To do {{ $openCount }}
                </a>
                <a class="shop-seg__opt" href="{{ route('customer-requests.christmas.index', ['show' => 'collected']) }}" @if ($collected) aria-current="page" @endif>
                    Finished
                </a>
            </div>

            <div class="shop-inline">
                <a class="shop-btn shop-btn--secondary" href="{{ route('customer-requests.christmas.totals') }}">
                    <x-shop.icon name="list-checks" />
                    Totals
                </a>
                <a class="shop-btn shop-btn--secondary" href="{{ route('customer-requests.christmas.hampers') }}">
                    <x-shop.icon name="camera" />
                    Hamper photos
                </a>
                <a class="shop-btn shop-btn--secondary" href="{{ route('customer-requests.christmas.samples.index') }}">
                    <x-shop.icon name="gift" />
                    Sample hampers
                </a>
                @if ($canEditFavourites)
                    <a class="shop-btn shop-btn--secondary" href="{{ route('customer-requests.christmas.favourites') }}">
                        <x-shop.icon name="bookmark" />
                        Favourites
                    </a>
                @endif
            </div>
        </div>

        @forelse ($days as $date => $orders)
            <section class="shop-stack shop-stack--tight">
                <h2 class="shop-group-title">
                    {{ $date === '' ? 'No collection day' : \Illuminate\Support\Carbon::parse($date)->format('l j F') }}
                    <small>{{ $orders->count() }} {{ $orders->count() === 1 ? 'order' : 'orders' }}</small>
                </h2>

                <div class="shop-list">
                    @foreach ($orders as $order)
                        @php
                            $state = $order->packingState();
                            $contents = $order->items->reject(fn ($item) => $item->section === \App\Models\CustomerRequestItem::SECTION_HAMPER);
                            $names = $contents->take(4)->map(fn ($item) => $item->label())->implode(', ');
                            $more = $contents->count() - 4;
                        @endphp
                        <div class="shop-row shop-xmas-order">
                            <a class="shop-row__main" href="{{ route('customer-requests.christmas.show', $order) }}">
                                <span class="shop-row__title">{{ $order->customer_name }}</span>
                                <span class="shop-row__meta">
                                    {{ $order->collection_slot ?: 'Any time' }}
                                    @if ($contents->isNotEmpty())
                                        · {{ $contents->count() }} {{ $contents->count() === 1 ? 'item' : 'items' }}:
                                        {{ $names }}@if ($more > 0), +{{ $more }} more @endif
                                    @elseif ($order->notes)
                                        · {{ \Illuminate\Support\Str::limit($order->notes, 90) }}
                                    @endif
                                </span>
                            </a>

                            <div class="shop-inline">
                                @if ($order->isHamperOrder())
                                    <span class="shop-pill shop-pill--sage"><x-shop.icon name="gift" size="sm" />{{ $order->hamperLabel() }}</span>
                                    @if (($setSizes[$order->hamper_group_id] ?? 0) > $order->hamper_count)
                                        <span class="shop-pill shop-pill--muted">of {{ $setSizes[$order->hamper_group_id] }} for this customer</span>
                                    @endif
                                @endif
                                @if (in_array($tillStates[$order->id] ?? null, [TillPin::STATE_PINNED, TillPin::STATE_OPEN], true))
                                    <span class="shop-pill shop-pill--sage">{{ TillPin::STATE_LABELS[$tillStates[$order->id]] }}</span>
                                @endif
                                <span class="shop-pill {{ $order->isPaid() ? 'shop-pill--ok' : 'shop-pill--warn' }}">{{ $order->paymentLabel() }}</span>
                                <span class="shop-pill {{ $stateTone[$state][0] }}">{{ $stateTone[$state][1] }}</span>
                            </div>

                            @if (in_array($state, ['new', 'part', 'packed'], true))
                                <form method="POST" action="{{ route('customer-requests.christmas.stage', $order) }}">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="stage" value="{{ $state === 'packed' ? 'collected' : 'packed' }}">
                                    <button class="shop-btn {{ $state === 'packed' ? 'shop-btn--primary' : 'shop-btn--secondary' }}" type="submit">
                                        <x-shop.icon name="check" />
                                        {{ $state === 'packed' ? 'Collected' : 'Packed' }}
                                    </button>
                                </form>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>
        @empty
            <div class="shop-empty">
                <div class="shop-empty__icon"><x-shop.icon name="gift" size="xl" /></div>
                <p class="shop-empty__title">{{ $collected ? 'Nothing finished yet' : 'No Christmas orders yet' }}</p>
                <p class="shop-empty__text">{{ $collected ? 'Orders collected or cancelled in the last 30 days show here.' : 'Take the first one with New order.' }}</p>
            </div>
        @endforelse

        <div class="shop-actions">
            <a class="shop-btn shop-btn--secondary shop-btn--lg" href="{{ route('customer-requests.christmas.hampers.create') }}">
                <x-shop.icon name="gift" />
                <span class="shop-xmas-wide">New hamper order</span>
                <span class="shop-xmas-narrow">Hamper</span>
            </a>
            <a class="shop-btn shop-btn--primary shop-btn--lg" href="{{ route('customer-requests.christmas.create') }}">
                <x-shop.icon name="plus" />
                <span class="shop-xmas-wide">New fruit, veg &amp; cheese order</span>
                <span class="shop-xmas-narrow">Fruit &amp; veg</span>
            </a>
        </div>
    </main>
</x-shop-layout>
