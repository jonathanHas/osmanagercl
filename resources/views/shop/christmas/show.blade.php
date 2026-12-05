@php
    use App\Models\CustomerRequestItem as Line;
    use App\Services\ChristmasOrderService;

    $state = $order->packingState();
    $stateTone = [
        'new' => ['shop-pill--muted', 'To pack'],
        'part' => ['shop-pill--warn', 'Part packed'],
        'packed' => ['shop-pill--ok', 'Packed'],
        'collected' => ['shop-pill--ok', 'Collected'],
        'cancelled' => ['shop-pill--muted', 'Cancelled'],
    ];

    // Whole-order moves from where it stands: stage, button text, button style.
    $moves = match ($state) {
        'new', 'part' => [['packed', 'All packed', 'shop-btn--primary']],
        'packed' => [['new', 'Not packed', 'shop-btn--secondary'], ['collected', 'Collected', 'shop-btn--primary']],
        'collected' => [['packed', 'Not collected', 'shop-btn--secondary']],
        default => [],
    };
@endphp

<x-shop-layout title="Christmas order" :back="route('customer-requests.christmas.index')">
    <main class="shop-page shop-page--narrow shop-print">
        <section class="shop-card">
            <div class="shop-between shop-between--top">
                <h2 class="shop-title">{{ $order->customer_name }}</h2>
                <span class="shop-row__qty">{{ ChristmasOrderService::whenLabel($order) }}</span>
            </div>

            <div class="shop-inline">
                <span class="shop-pill {{ $stateTone[$state][0] }}">{{ $stateTone[$state][1] }}</span>
                <span class="shop-pill {{ $order->isPaid() ? 'shop-pill--ok' : 'shop-pill--warn' }}">{{ $order->paymentLabel() }}</span>
            </div>

            @if ($order->customer_phone || $order->customer_email || $order->contact_method)
                <div class="shop-req__meta">
                    @include('shop.partials.request-contact', ['request' => $order])
                </div>
            @endif

            @if ($order->notes)
                <p class="shop-meta">{{ $order->notes }}</p>
            @endif

            <p class="shop-meta">
                Taken {{ $order->created_at->format('D j M H:i') }}
                · by {{ optional($order->creator)->name ?? 'unknown' }}
            </p>
        </section>

        @foreach (Line::SECTION_LABELS as $key => $label)
            @continue(! $sections->has($key))

            <section class="shop-stack shop-stack--tight">
                <h2 class="shop-group-title">{{ $label }} <small>{{ $sections[$key]->count() }}</small></h2>
                <div class="shop-list">
                    @foreach ($sections[$key] as $item)
                        @php($gone = in_array($item->status, [Line::STATUS_CANCELLED, Line::STATUS_NOT_AVAILABLE], true))
                        <div class="shop-row {{ $gone ? 'is-off' : '' }}">
                            <span class="shop-xmas-tick {{ in_array($item->status, [Line::STATUS_PUT_ASIDE, Line::STATUS_COLLECTED], true) ? 'is-done' : '' }}">
                                <x-shop.icon name="check" size="sm" />
                            </span>
                            <span class="shop-noprint"><x-shop.photo :url="$images[$item->product_code] ?? null" :alt="$item->label()" /></span>
                            <div class="shop-row__main">
                                <span class="shop-row__title">{{ $item->label() }}</span>
                                @if ($item->notes)
                                    <span class="shop-row__meta">{{ $item->notes }}</span>
                                @endif
                                @if (! $item->isLinkedToProduct())
                                    <span class="shop-row__meta shop-noprint">Typed by hand, not matched to a till item yet</span>
                                @elseif ($item->description && $item->description !== $item->product_name)
                                    <span class="shop-row__meta">Asked for as &ldquo;{{ $item->description }}&rdquo;</span>
                                @endif
                            </div>
                            <div class="shop-row__aside">
                                <span class="shop-row__qty">{{ $item->unit === Line::UNIT_UNIT ? '× '.$item->quantityLabel() : $item->quantityLabel() }}</span>
                                @if ($gone)
                                    <span class="shop-pill shop-pill--muted">{{ $item->statusLabel() }}</span>
                                @endif
                            </div>
                            @if ($item->status === Line::STATUS_PENDING)
                                <form class="shop-noprint" method="POST" action="{{ route('customer-requests.items.status', $item) }}">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="status" value="{{ Line::STATUS_PUT_ASIDE }}">
                                    <button class="shop-btn shop-btn--secondary" type="submit">Packed</button>
                                </form>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>
        @endforeach

        <div class="shop-actions" x-data="{ sure: false }">
            <button class="shop-btn shop-btn--secondary shop-btn--lg" type="button" @click="window.print()">
                <x-shop.icon name="printer" />
                Print
            </button>
            <a class="shop-btn shop-btn--secondary shop-btn--lg" href="{{ route('customer-requests.christmas.edit', $order) }}">
                <x-shop.icon name="pencil" />
                Edit
            </a>

            @if (in_array($state, ['new', 'part', 'packed'], true))
                <button class="shop-btn shop-btn--ghost shop-btn--lg" type="button" x-show="! sure" @click="sure = true">Cancel order</button>
                <form class="shop-contents" method="POST" action="{{ route('customer-requests.christmas.cancel', $order) }}" x-show="sure" x-cloak>
                    @csrf
                    <button class="shop-btn shop-btn--danger shop-btn--lg" type="submit">Yes, cancel it</button>
                </form>
            @endif

            @foreach ($moves as [$stage, $label, $tone])
                <form class="shop-contents" method="POST" action="{{ route('customer-requests.christmas.stage', $order) }}">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="stage" value="{{ $stage }}">
                    <button class="shop-btn {{ $tone }} shop-btn--lg" type="submit">{{ $label }}</button>
                </form>
            @endforeach
        </div>
    </main>
</x-shop-layout>
