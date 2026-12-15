@php
    use App\Models\CustomerRequestItem as Line;

    $contentsValue = $order->hamperContentsValue();
    $retired = ! $order->isOpen();
@endphp

<x-shop-layout title="Sample hamper" :back="route('customer-requests.christmas.samples.index')">
    <main class="shop-page shop-page--narrow shop-print">
        <section class="shop-card">
            <div class="shop-between shop-between--top">
                <h2 class="shop-title">{{ $order->customer_name }}</h2>
                @if ($retired)
                    <span class="shop-pill shop-pill--muted">Retired</span>
                @endif
            </div>

            @if ($order->notes)
                <p class="shop-meta">{{ $order->notes }}</p>
            @endif

            @if ($contentsValue !== null)
                <div class="shop-ledger">
                    <div class="shop-ledger__line"><span>Contents, at the till prices when it was saved</span><span>€{{ number_format($contentsValue, 2) }}</span></div>
                    @if ($order->hamper_budget !== null)
                        <div class="shop-ledger__line"><span>Price to aim for</span><span>€{{ number_format((float) $order->hamper_budget, 2) }}</span></div>
                        @php($left = (float) $order->hamper_budget - $contentsValue)
                        <div class="shop-ledger__line is-total {{ $left < 0 ? 'shop-xmas-over' : '' }}">
                            <span>{{ $left < 0 ? 'Over by' : 'Left to fill' }}</span><span>€{{ number_format(abs($left), 2) }}</span>
                        </div>
                    @endif
                </div>
            @endif

            <p class="shop-meta">
                Made {{ $order->created_at->format('D j M H:i') }}
                · by {{ optional($order->creator)->name ?? 'unknown' }}
            </p>
        </section>

        <section class="shop-stack shop-stack--tight">
            <h2 class="shop-group-title">In the hamper <small>{{ $contents->count() }}</small></h2>
            @if ($contents->isEmpty())
                <p class="shop-meta">Nothing in it yet. Use Edit to add what is in the hamper.</p>
            @else
                <div class="shop-list">
                    @foreach ($contents as $item)
                        <div class="shop-row shop-xmas-pack">
                            <span class="shop-noprint"><x-shop.photo :url="$images[$item->product_code] ?? null" :alt="$item->label()" /></span>
                            <div class="shop-row__main">
                                <span class="shop-row__title">{{ $item->label() }}</span>
                                @if ($item->notes)
                                    <span class="shop-row__meta">{{ $item->notes }}</span>
                                @endif
                                @if ($item->lineValue() !== null)
                                    <span class="shop-row__meta">
                                        €{{ number_format($item->lineValue(), 2) }}@if ($item->unit_price !== null && $item->unit !== Line::UNIT_EUR) · €{{ number_format((float) $item->unit_price, 2) }} {{ $item->unit === Line::UNIT_KG ? 'per kg' : 'each' }}@endif
                                    </span>
                                @endif
                                @unless ($item->isLinkedToProduct())
                                    <span class="shop-row__meta shop-noprint">Typed by hand: it cannot go to the till</span>
                                @endunless
                            </div>
                            <div class="shop-row__aside">
                                <span class="shop-row__qty">{{ $item->unit === Line::UNIT_UNIT ? '× '.$item->quantityLabel() : $item->quantityLabel() }}</span>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </section>

        @unless ($retired)
            @include('shop.christmas.partials.till-card', ['order' => $order, 'till' => $till])
        @endunless

        <section class="shop-card shop-noprint" x-data>
            <h2 class="shop-subtitle">Photo of the hamper</h2>

            @if ($order->hamper_photo_path)
                <a href="{{ route('customer-requests.christmas.photo', [$order, 'v' => md5($order->hamper_photo_path)]) }}" target="_blank" rel="noopener">
                    <img class="shop-xmas-photo" alt="The sample hamper {{ $order->customer_name }}"
                         src="{{ route('customer-requests.christmas.photo', [$order, 'v' => md5($order->hamper_photo_path)]) }}">
                </a>
            @else
                <p class="shop-meta">Take a picture of the hamper so everyone knows which one this is.</p>
            @endif

            @error('photo')
                <span class="shop-pill shop-pill--bad">{{ $message }}</span>
            @enderror
            @error('photo_file')
                <span class="shop-pill shop-pill--bad">{{ $message }}</span>
            @enderror

            <form class="shop-inline" method="POST" enctype="multipart/form-data"
                  action="{{ route('customer-requests.christmas.photo.store', $order) }}">
                @csrf
                <input class="shop-sr-only" type="file" name="photo" accept="image/*" capture="environment"
                       x-ref="camera" aria-label="Take a photo" x-on:change="$el.form.submit()">
                <input class="shop-sr-only" type="file" name="photo_file" accept="image/jpeg,image/png,image/webp"
                       x-ref="file" aria-label="Choose a picture" x-on:change="$el.form.submit()">
                <button class="shop-btn shop-btn--primary" type="button" @click="$refs.camera.click()">
                    <x-shop.icon name="camera" />
                    {{ $order->hamper_photo_path ? 'Take a new photo' : 'Take a photo' }}
                </button>
                <button class="shop-btn shop-btn--secondary" type="button" @click="$refs.file.click()">Choose a picture</button>
            </form>

            @if ($order->hamper_photo_path)
                <form method="POST" action="{{ route('customer-requests.christmas.photo.remove', $order) }}">
                    @csrf
                    @method('DELETE')
                    <button class="shop-btn shop-btn--ghost" type="submit">Remove photo</button>
                </form>
            @endif
        </section>

        @unless ($retired)
            <div class="shop-actions" x-data="{ sure: false }">
                <a class="shop-btn shop-btn--secondary shop-btn--lg" href="{{ route('customer-requests.christmas.samples.edit', $order) }}">
                    <x-shop.icon name="pencil" />
                    Edit
                </a>

                <button class="shop-btn shop-btn--ghost shop-btn--lg" type="button" x-show="! sure" @click="sure = true">Retire sample</button>
                <form class="shop-contents" method="POST" action="{{ route('customer-requests.christmas.samples.retire', $order) }}" x-show="sure" x-cloak>
                    @csrf
                    <button class="shop-btn shop-btn--danger shop-btn--lg" type="submit">Yes, retire it</button>
                </form>
            </div>
        @endunless
    </main>
</x-shop-layout>
