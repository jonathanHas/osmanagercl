@php
    use App\Services\ChristmasOrderService;
@endphp

<x-shop-layout title="Hamper photos" :back="route('customer-requests.christmas.index')">
    <main class="shop-page">
        <p class="shop-meta">Every hamper that was photographed, newest first, with what the customer asked for.</p>

        @if ($orders->isEmpty())
            <div class="shop-empty">
                <div class="shop-empty__icon"><x-shop.icon name="camera" size="xl" /></div>
                <p class="shop-empty__title">No hamper photos yet</p>
                <p class="shop-empty__text">Open a hamper order and use Take a photo once it is made up.</p>
            </div>
        @endif

        <div class="shop-xmas-gallery">
            @foreach ($orders as $order)
                <a class="shop-card shop-xmas-gallery__item" href="{{ route('customer-requests.christmas.show', $order) }}">
                    <img class="shop-xmas-photo" loading="lazy" decoding="async" alt="Hamper for {{ $order->customer_name }}"
                         src="{{ route('customer-requests.christmas.photo', [$order, 'v' => md5($order->hamper_photo_path)]) }}">
                    <span class="shop-row__title">{{ $order->customer_name }}</span>
                    <span class="shop-row__meta">
                        {{ $order->wanted_on?->format('j M Y') ?? 'No date' }} · {{ $order->hamperLabel() }}
                        @if (($value = $order->hamperContentsValue()) !== null)
                            · contents €{{ number_format($value, 2) }}
                        @endif
                    </span>
                    @if ($order->notes)
                        <span class="shop-meta">{{ \Illuminate\Support\Str::limit($order->notes, 160) }}</span>
                    @endif
                </a>
            @endforeach
        </div>
    </main>
</x-shop-layout>
