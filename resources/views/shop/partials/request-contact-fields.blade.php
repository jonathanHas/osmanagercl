{{--
    Phone, how the customer would like to be contacted, and the email address
    when that is the answer. Shared by the New request sheet and the edit screen.

    Expects $phone, $email and $method (the values to show). The radios post
    as plain inputs; Alpine only shows the email field when it is wanted.
--}}
@php($methods = \App\Models\CustomerRequest::CONTACT_LABELS)
<div class="shop-stack" x-data="{ contact: @js((string) $method) }">
    <div class="shop-field">
        <label class="shop-field__label" for="customer_phone">Phone &middot; not shown on the public board</label>
        <input class="shop-input" id="customer_phone" name="customer_phone" type="tel"
               inputmode="tel" value="{{ $phone }}" maxlength="40" autocomplete="off">
        @error('customer_phone')
            <span class="shop-pill shop-pill--bad">{{ $message }}</span>
        @enderror
    </div>

    <div class="shop-field">
        <span class="shop-field__label" id="contact-label">Best way to contact them</span>
        <div class="shop-seg shop-seg--block" role="radiogroup" aria-labelledby="contact-label">
            <label class="shop-seg__opt">
                <input type="radio" name="contact_method" value="" x-model="contact">
                Not asked
            </label>
            @foreach ($methods as $value => $label)
                <label class="shop-seg__opt">
                    <input type="radio" name="contact_method" value="{{ $value }}" x-model="contact">
                    {{ $label }}
                </label>
            @endforeach
        </div>
        @error('contact_method')
            <span class="shop-pill shop-pill--bad">{{ $message }}</span>
        @enderror
    </div>

    <div class="shop-field" x-show="contact === 'email' || @js(filled($email))" x-cloak>
        <label class="shop-field__label" for="customer_email">Email &middot; not shown on the public board</label>
        <input class="shop-input" id="customer_email" name="customer_email" type="email"
               inputmode="email" value="{{ $email }}" maxlength="160" autocomplete="off" autocapitalize="off">
        @error('customer_email')
            <span class="shop-pill shop-pill--bad">{{ $message }}</span>
        @enderror
    </div>
</div>
