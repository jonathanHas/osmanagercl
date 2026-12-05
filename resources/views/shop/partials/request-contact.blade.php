{{--
    How to reach the customer, for staff only: phone, email, and the way they
    asked to be contacted as a pill that opens WhatsApp, a text or an email.
    Expects $request.
--}}
@if ($request->customer_phone)
    <span class="shop-inline"><x-shop.icon name="phone" size="sm" />{{ $request->customer_phone }}</span>
@endif
@if ($request->customer_email)
    <span>{{ $request->customer_email }}</span>
@endif
@if ($request->contactLabel())
    @if ($request->contactHref())
        <a class="shop-pill shop-pill--sage" href="{{ $request->contactHref() }}" target="_blank" rel="noopener">Prefers {{ $request->contactLabel() }}</a>
    @else
        <span class="shop-pill shop-pill--sage">Prefers {{ $request->contactLabel() }}</span>
    @endif
@endif
