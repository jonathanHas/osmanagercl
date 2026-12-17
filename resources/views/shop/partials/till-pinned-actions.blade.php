{{-- What can be done with one ticket on the pinned tickets page. Expects $ticket,
     $stored, $pin and $canStore from the list.

     A till's own ticket can be taken off the till and kept here; a kept one can be
     put back. A ticket sent from here has its own Remove on its basket or order. --}}
@if ($stored)
    @if ($canStore)
        <form class="shop-pinned__actions" method="POST" action="{{ route('shop.till.kept.put-back', $stored) }}">
            @csrf
            <button class="shop-btn shop-btn--primary" type="submit"><x-shop.icon name="check" size="sm" />Put back on the till</button>
            <span class="shop-meta">It goes back to the pinned list exactly as it was.</span>
        </form>
    @endif
@elseif ($pin === null)
    @if ($canStore)
        <form class="shop-pinned__actions" method="POST" action="{{ route('shop.till.pinned.keep', ['ticket' => $ticket['id']]) }}">
            @csrf
            <input type="hidden" name="hash" value="{{ $ticket['hash'] }}">
            <button class="shop-btn shop-btn--secondary" type="submit"><x-shop.icon name="inbox" size="sm" />Take off the till and keep here</button>
            <span class="shop-meta">Nothing is deleted. It is kept under &ldquo;Kept here&rdquo; and can be put back.</span>
        </form>
    @endif
@elseif ($pin->basket !== null && $canUseTill)
    <p class="shop-pinned__actions"><a class="shop-link" href="{{ route('shop.till.index', ['basket' => $pin->basket->id]) }}">Open this basket to change or remove it</a></p>
@endif
