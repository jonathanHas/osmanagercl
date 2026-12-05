{{--
    Who a total is for: one entry per order line, each linking to its order.
    Expects $lines from ChristmasOrderService::totals().
--}}
<span class="shop-row__meta shop-xmas-who">
    @foreach ($lines as $line)
        <a class="{{ $line['packed'] ? 'shop-xmas-who__line is-packed' : 'shop-xmas-who__line' }}"
           href="{{ route('customer-requests.christmas.show', $line['request_id']) }}">
            <strong>{{ $line['quantity'] }}</strong>
            {{ $line['customer'] }}
            <small>{{ $line['when'] }}@if ($line['notes']) · {{ $line['notes'] }}@endif @if ($line['packed']) · packed @endif</small>
        </a>
    @endforeach
</span>
