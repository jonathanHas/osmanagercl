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

<x-shop-layout :title="$order->isHamperOrder() ? 'Hamper order' : 'Christmas order'" :back="route('customer-requests.christmas.index')">
    <main class="shop-page shop-page--narrow shop-print">
        <section class="shop-card">
            <div class="shop-between shop-between--top">
                <h2 class="shop-title">{{ $order->customer_name }}</h2>
                <span class="shop-row__qty">{{ ChristmasOrderService::whenLabel($order) }}</span>
            </div>

            <div class="shop-inline">
                @if ($order->isHamperOrder())
                    <span class="shop-pill shop-pill--sage shop-pill--lg"><x-shop.icon name="gift" size="sm" />{{ $order->hamperLabel() }}</span>
                @endif
                <span class="shop-pill {{ $stateTone[$state][0] }}">{{ $stateTone[$state][1] }}</span>
                <span class="shop-pill {{ $order->isPaid() ? 'shop-pill--ok' : 'shop-pill--warn' }}">{{ $order->paymentLabel() }}</span>
            </div>

            @if ($order->customer_phone || $order->customer_email || $order->contact_method)
                <div class="shop-req__meta">
                    @include('shop.partials.request-contact', ['request' => $order])
                </div>
            @endif

            @if ($order->notes)
                @if ($order->isHamperOrder())
                    <div class="shop-xmas-note">
                        <span class="shop-field__label">What the customer wants</span>
                        <p>{{ $order->notes }}</p>
                    </div>
                @else
                    <p class="shop-meta">{{ $order->notes }}</p>
                @endif
            @endif

            @if ($order->isHamperOrder() && ($contentsValue = $order->hamperContentsValue()) !== null)
                <div class="shop-ledger">
                    <div class="shop-ledger__line"><span>Contents of one hamper, at till prices</span><span>€{{ number_format($contentsValue, 2) }}</span></div>
                    @if ($order->hamper_budget !== null)
                        <div class="shop-ledger__line"><span>Budget</span><span>€{{ number_format((float) $order->hamper_budget, 2) }}</span></div>
                        @php($left = (float) $order->hamper_budget - $contentsValue)
                        <div class="shop-ledger__line is-total {{ $left < 0 ? 'shop-xmas-over' : '' }}">
                            <span>{{ $left < 0 ? 'Over budget by' : 'Left to fill' }}</span><span>€{{ number_format(abs($left), 2) }}</span>
                        </div>
                    @endif
                </div>
            @endif

            <p class="shop-meta">
                Taken {{ $order->created_at->format('D j M H:i') }}
                · by {{ optional($order->creator)->name ?? 'unknown' }}
            </p>
        </section>

        @foreach (Line::SECTION_LABELS as $key => $label)
            @continue(! $sections->has($key))

            <section class="shop-stack shop-stack--tight">
                <h2 class="shop-group-title">
                    {{ $order->isHamperOrder() && $key !== Line::SECTION_HAMPER ? $label.' in each hamper' : $label }}
                    @if ($key !== Line::SECTION_HAMPER)
                        <small>{{ $sections[$key]->count() }}</small>
                    @endif
                </h2>
                <div class="shop-list">
                    @foreach ($sections[$key] as $item)
                        @php($gone = in_array($item->status, [Line::STATUS_CANCELLED, Line::STATUS_NOT_AVAILABLE], true))
                        <div class="shop-row shop-xmas-pack {{ $gone ? 'is-off' : '' }}">
                            <span class="shop-xmas-tick {{ in_array($item->status, [Line::STATUS_PUT_ASIDE, Line::STATUS_COLLECTED], true) ? 'is-done' : '' }}">
                                <x-shop.icon name="check" size="sm" />
                            </span>
                            <span class="shop-noprint"><x-shop.photo :url="$images[$item->product_code] ?? null" :alt="$item->label()" /></span>
                            <div class="shop-row__main">
                                <span class="shop-row__title">{{ $item->label() }}</span>
                                @if ($item->notes)
                                    <span class="shop-row__meta">{{ $item->notes }}</span>
                                @endif
                                @if ($order->isHamperOrder() && $item->section !== Line::SECTION_HAMPER && $item->lineValue() !== null)
                                    <span class="shop-row__meta">
                                        €{{ number_format($item->lineValue(), 2) }}@if ($item->unit_price !== null && $item->unit !== Line::UNIT_EUR) · €{{ number_format((float) $item->unit_price, 2) }} {{ $item->unit === Line::UNIT_KG ? 'per kg' : 'each' }}@endif
                                    </span>
                                @endif
                                @if ($item->section === Line::SECTION_HAMPER)
                                @elseif (! $item->isLinkedToProduct())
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

        @if ($order->isHamperOrder())
            <section class="shop-card shop-noprint" x-data>
                <h2 class="shop-subtitle">Photo of the hamper</h2>

                @if ($order->hamper_photo_path)
                    <a href="{{ route('customer-requests.christmas.photo', [$order, 'v' => md5($order->hamper_photo_path)]) }}" target="_blank" rel="noopener">
                        <img class="shop-xmas-photo" alt="The finished hamper for {{ $order->customer_name }}"
                             src="{{ route('customer-requests.christmas.photo', [$order, 'v' => md5($order->hamper_photo_path)]) }}">
                    </a>
                @else
                    <p class="shop-meta">Take a picture of the finished hamper. It is kept with the order as a reference for next year.</p>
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
                    {{-- Two inputs: one opens the camera on a phone or tablet, the other the files. --}}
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
        @endif

        @if ($order->isHamperOrder())
            <section class="shop-card shop-noprint" id="set">
                <h2 class="shop-subtitle">{{ $set->isEmpty() ? 'More hampers for this customer' : 'This customer\'s other hampers' }}</h2>

                @if ($set->isNotEmpty())
                    <div class="shop-list">
                        @foreach ($set as $other)
                            @php($otherState = $other->packingState())
                            <a class="shop-row" href="{{ route('customer-requests.christmas.show', $other) }}">
                                <div class="shop-row__main">
                                    <span class="shop-row__title">{{ $other->hamperLabel() }}</span>
                                    <span class="shop-row__meta">
                                        {{ ChristmasOrderService::whenLabel($other) }}
                                        @if (($otherValue = $other->hamperContentsValue()) !== null)
                                            · contents €{{ number_format($otherValue, 2) }}
                                        @endif
                                    </span>
                                </div>
                                <div class="shop-inline">
                                    @if (in_array($setTill[$other->id] ?? null, [\App\Models\TillPin::STATE_PINNED, \App\Models\TillPin::STATE_OPEN], true))
                                        <span class="shop-pill shop-pill--sage">{{ \App\Models\TillPin::STATE_LABELS[$setTill[$other->id]] }}</span>
                                    @endif
                                    <span class="shop-pill {{ $other->isPaid() ? 'shop-pill--ok' : 'shop-pill--warn' }}">{{ $other->paymentLabel() }}</span>
                                    <span class="shop-pill {{ $stateTone[$otherState][0] }}">{{ $stateTone[$otherState][1] }}</span>
                                </div>
                            </a>
                        @endforeach
                    </div>
                @endif

                <p class="shop-meta">
                    @if ($order->hamper_count > 1)
                        The {{ $order->hamper_count }} hampers on this order are all the same.
                        For one that is different, add another hamper and change it.
                        For one that is collected or paid for on its own, split it off.
                    @else
                        For a hamper that is different, add another: it starts as a copy of this one, with its own contents, photo, collection and payment.
                    @endif
                </p>

                <div class="shop-inline">
                    <form method="POST" action="{{ route('customer-requests.christmas.hampers.copy', $order) }}">
                        @csrf
                        <button class="shop-btn shop-btn--secondary" type="submit">
                            <x-shop.icon name="plus" />
                            Add another hamper
                        </button>
                    </form>
                    @if ($order->hamper_count > 1)
                        <form method="POST" action="{{ route('customer-requests.christmas.hampers.split', $order) }}">
                            @csrf
                            <button class="shop-btn shop-btn--secondary" type="submit">Split off one</button>
                        </form>
                    @endif
                </div>
            </section>
        @endif

        @if ($till !== null)
            @include('shop.christmas.partials.till-card', ['order' => $order, 'till' => $till])
        @endif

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
