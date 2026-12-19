{{--
    A hamper order or sample hamper as a ticket on the till's pinned list:
    what would be sent, Send / Update / Remove, and the tickets sent so far.
    $till comes from TillPinService::card(); $order is the order or sample.
--}}
@php
    use App\Models\CustomerRequestItem as Line;
    use App\Models\TillPin;

    $sample = $order->isHamperSample();
    $preview = $till['preview'];
    $livePins = $till['pins']->filter(fn (TillPin $pin) => $pin->isLive())->values();
    $pastPins = $till['pins']->reject(fn (TillPin $pin) => $pin->isLive())->values();
    $canSend = $till['enabled'] && $preview !== null && $preview['ticket'] !== [] && ($sample || $livePins->isEmpty());
    $tone = [
        TillPin::STATE_PINNED => 'shop-pill--ok',
        TillPin::STATE_OPEN => 'shop-pill--warn',
        TillPin::STATE_SOLD => 'shop-pill--ok',
        TillPin::STATE_REMOVED => 'shop-pill--muted',
    ];
    $quantity = fn (array $line) => $line['by_weight']
        ? rtrim(rtrim(number_format($line['quantity'], 3), '0'), '.').' kg at €'.number_format($line['price'], 2).' per kg'
        : '× '.Line::formatQuantity($line['quantity']).' at €'.number_format($line['price'], 2);
@endphp

@if ($till['enabled'] || $till['pins']->isNotEmpty())
    <section class="shop-card shop-noprint" id="till">
        <h2 class="shop-subtitle">Till</h2>

        @if ($till['error'])
            <p class="shop-notice"><x-shop.icon name="alert" size="sm" /><span>{{ $till['error'] }}</span></p>
        @endif

        @foreach ($livePins as $pin)
            @php
                $state = $till['states'][$pin->id] ?? TillPin::STATE_OPEN;
                $stale = $preview !== null && $pin->content_hash !== $preview['hash'];
            @endphp
            <div class="shop-stack shop-stack--tight" x-data="{ sure: false, again: false }">
                <div class="shop-inline">
                    <span class="shop-pill {{ $tone[$state] }}">{{ TillPin::STATE_LABELS[$state] }}</span>
                    <span class="shop-row__qty">€{{ number_format((float) $pin->total, 2) }}</span>
                </div>

                @if ($state === TillPin::STATE_PINNED)
                    <p class="shop-meta">
                        In the till's pinned tickets as &ldquo;{{ $pin->name }}&rdquo;, sent {{ $pin->pushed_at->format('D j M H:i') }}@if ($pin->pusher) by {{ $pin->pusher->name }}@endif.
                        Open it at any till to check the weights and take payment.
                    </p>
                @else
                    <p class="shop-meta">
                        Sent {{ $pin->pushed_at->format('D j M H:i') }}. It has left the pinned list: a till has it open, or it was deleted there.
                        It shows as sold here once it is paid.
                        If no till has it open it has been lost, and can be sent again.
                    </p>
                    @if ($till['enabled'])
                        <p class="shop-notice" x-show="again" x-cloak><x-shop.icon name="alert" size="sm" /><span>Check first that no till has this ticket open. If one does, sending it again puts a second ticket for the same {{ $sample ? 'sample' : 'order' }} on the till.</span></p>
                    @endif
                @endif

                @if ($stale && $state === TillPin::STATE_PINNED)
                    <p class="shop-notice"><x-shop.icon name="info" size="sm" /><span>The {{ $sample ? 'sample' : 'order' }} or a till price has changed since this was sent. It would now come to €{{ number_format($preview['total'], 2) }}.</span></p>
                @endif

                @if ($till['enabled'])
                    <div class="shop-inline">
                        @if ($stale && $state === TillPin::STATE_PINNED)
                            <form method="POST" action="{{ route('customer-requests.christmas.till.refresh', $pin) }}">
                                @csrf
                                @method('PUT')
                                <button class="shop-btn shop-btn--primary" type="submit">
                                    <x-shop.icon name="check" />
                                    Update on till
                                </button>
                            </form>
                        @endif

                        @if ($state === TillPin::STATE_OPEN)
                            <button class="shop-btn shop-btn--primary" type="button" x-show="! again" @click="again = true; sure = false">
                                <x-shop.icon name="cash" />
                                Send to till again
                            </button>
                            <form method="POST" action="{{ route('customer-requests.christmas.till.resend', $pin) }}" x-show="again" x-cloak>
                                @csrf
                                <button class="shop-btn shop-btn--primary" type="submit">Yes, send it again</button>
                            </form>
                        @endif

                        <button class="shop-btn shop-btn--ghost" type="button" x-show="! sure" @click="sure = true; again = false">
                            {{ $state === TillPin::STATE_PINNED ? 'Remove from till' : 'Stop following' }}
                        </button>
                        <form method="POST" action="{{ route('customer-requests.christmas.till.remove', $pin) }}" x-show="sure" x-cloak>
                            @csrf
                            @method('DELETE')
                            <button class="shop-btn shop-btn--danger" type="submit">
                                {{ $state === TillPin::STATE_PINNED ? 'Yes, remove it' : 'Yes, stop following it' }}
                            </button>
                        </form>
                    </div>
                @endif
            </div>
        @endforeach

        @if ($canSend)
            <p class="shop-meta">
                {{ $sample
                    ? 'When one of these sells, send it to the till instead of scanning what is in it. This is what goes on the ticket, at today\'s till prices:'
                    : 'Puts this order on the till\'s pinned tickets, ready to pay for at collection. This is what goes on the ticket, at today\'s till prices:' }}
            </p>

            <div class="shop-list">
                @foreach ($preview['lines'] as $line)
                    <div class="shop-row">
                        <div class="shop-row__main">
                            <span class="shop-row__title">{{ $line['name'] }}</span>
                            <span class="shop-row__meta">{{ $quantity($line) }}</span>
                        </div>
                        <span class="shop-row__qty">€{{ number_format($line['value'], 2) }}</span>
                    </div>
                @endforeach
            </div>

            <div class="shop-ledger">
                <div class="shop-ledger__line is-total">
                    <span>Ticket total{{ ! $sample && $order->hamper_count > 1 ? ' for '.$order->hamper_count.' hampers' : '' }}</span>
                    <span>€{{ number_format($preview['total'], 2) }}</span>
                </div>
            </div>
        @elseif ($till['enabled'] && $preview !== null && $preview['ticket'] === [])
            <p class="shop-meta">Nothing here can be sent to the till yet: add products from the shop to the {{ $sample ? 'sample' : 'order' }} first.</p>
        @endif

        @if ($till['enabled'] && $preview !== null && $preview['skipped'] !== [] && ($canSend || $livePins->isNotEmpty()))
            <div class="shop-stack shop-stack--tight">
                <p class="shop-notice"><x-shop.icon name="alert" size="sm" /><span>Not on the ticket; add at the till:</span></p>
                @foreach ($preview['skipped'] as $skipped)
                    <p class="shop-meta">{{ $skipped['name'] }} &middot; {{ $skipped['reason'] }}</p>
                @endforeach
            </div>
        @endif

        @if ($canSend)
            <form method="POST" action="{{ route('customer-requests.christmas.till.push', $order) }}">
                @csrf
                <button class="shop-btn shop-btn--primary shop-btn--lg" type="submit">
                    <x-shop.icon name="cash" />
                    {{ $sample ? 'Send one to the till' : 'Send to till' }}
                </button>
            </form>
        @endif

        @if ($pastPins->isNotEmpty())
            <div class="shop-stack shop-stack--tight">
                <h3 class="shop-field__label">Sent before</h3>
                <div class="shop-list">
                    @foreach ($pastPins as $pin)
                        @php($state = $till['states'][$pin->id] ?? TillPin::STATE_REMOVED)
                        <div class="shop-row">
                            <div class="shop-row__main">
                                <span class="shop-row__title">
                                    @if ($state === TillPin::STATE_SOLD)
                                        Sold {{ $pin->sold_at->format('D j M H:i') }}
                                    @else
                                        Removed {{ $pin->removed_at->format('D j M H:i') }}
                                    @endif
                                </span>
                                <span class="shop-row__meta">
                                    Sent {{ $pin->pushed_at->format('D j M H:i') }}
                                    @if ($state === TillPin::STATE_SOLD)
                                        @if ($pin->ticket_number) &middot; receipt {{ $pin->ticket_number }} @endif
                                        @if ($pin->paymentLabel()) &middot; {{ $pin->paymentLabel() }} @endif
                                    @endif
                                </span>
                            </div>
                            <div class="shop-row__aside">
                                <span class="shop-row__qty">€{{ number_format((float) ($pin->sold_total ?? $pin->total), 2) }}</span>
                                <span class="shop-pill {{ $tone[$state] }}">{{ TillPin::STATE_LABELS[$state] }}</span>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </section>
@endif
