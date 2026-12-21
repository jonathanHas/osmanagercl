@php
    use App\Models\CustomerRequest;
    use App\Models\CustomerRequestItem as Line;
    use App\Services\ChristmasOrderService;

    // Old input wins wholesale on a validation bounce so nothing typed is lost.
    $hasOld = session()->hasOldInput();
    $value = fn (string $field, $default = '') => $hasOld ? old($field, '') : ($order?->{$field} ?? $default);
    $wantedOn = $hasOld ? old('wanted_on', '') : optional($order?->wanted_on)->toDateString();
    $slot = (string) $value('collection_slot');
    $slotChoice = in_array($slot, ['', ...CustomerRequest::COLLECTION_SLOTS], true) ? $slot : 'time';
    $payment = (string) ($value('payment_status') ?: CustomerRequest::PAYMENT_UNPAID);

    $hamper = $hamper ?? false;
    // A sample hamper: the hamper form without a customer, a collection day or a count.
    $sample = $sample ?? false;

    // The hamper form lists cheese, the order form veg, fruit and cheese; anything
    // else in the shop comes from the search and sits under the last tab.
    $sections = $hamper
        ? [Line::SECTION_CHEESE => 'Cheese', Line::SECTION_OTHER => 'Other products']
        : array_intersect_key(Line::SECTION_LABELS, array_flip(ChristmasOrderService::FORM_SECTIONS))
            + [Line::SECTION_OTHER => Line::SECTION_LABELS[Line::SECTION_OTHER]];
    $categorySections = $hamper
        ? array_filter(ChristmasOrderService::CATEGORY_SECTIONS, fn ($section) => $section === Line::SECTION_CHEESE)
        : ChristmasOrderService::CATEGORY_SECTIONS;
    $options = $hamper ? [
        'hamper' => true,
        'count' => $value('hamper_count', 1) ?: 1,
        'budget' => $value('hamper_budget') === null ? '' : Line::formatQuantity($value('hamper_budget')),
    ] : [];
    $noun = $sample ? 'sample hamper' : ($hamper ? 'hamper order' : 'Christmas order');
    $back = match (true) {
        $sample && $order !== null => route('customer-requests.christmas.samples.show', $order),
        $sample => route('customer-requests.christmas.samples.index'),
        $order !== null => route('customer-requests.christmas.show', $order),
        default => route('customer-requests.christmas.index'),
    };
    $action = match (true) {
        $sample && $order !== null => route('customer-requests.christmas.samples.update', $order),
        $sample => route('customer-requests.christmas.samples.store'),
        $order !== null => route('customer-requests.christmas.update', $order),
        default => route('customer-requests.christmas.store'),
    };
@endphp

<x-shop-layout :title="($order ? 'Edit ' : 'New ').$noun" :back="$back">
    <main class="shop-page">
        @if ($errors->any())
            <section class="shop-card shop-card--flat">
                <div class="shop-inline">
                    <x-shop.icon name="alert" />
                    <h2 class="shop-subtitle">Please fix these before saving</h2>
                </div>
                @foreach ($errors->all() as $error)
                    <p class="shop-meta">{{ $error }}</p>
                @endforeach
            </section>
        @endif

        <form method="POST" class="shop-stack"
              action="{{ $action }}"
              x-data="shopChristmasOrder(@js($catalogue), @js($seedLines), @js($categorySections), @js(Line::SECTION_LABELS), @js($options))"
              data-search-url="{{ route('api.products.search') }}"
              @submit="submitGuard($event)">
            @csrf
            @if ($order)
                @method('PUT')
            @endif
            @if ($hamper)
                <input type="hidden" name="hamper" value="1">
            @endif

            @if ($sample)
                <section class="shop-card">
                    <h2 class="shop-subtitle">Sample hamper</h2>

                    <div class="shop-xmas-fields">
                        <div class="shop-field">
                            <label class="shop-field__label" for="customer_name">Name</label>
                            <input class="shop-input" id="customer_name" name="customer_name" type="text"
                                   value="{{ $value('customer_name') }}" maxlength="120" required autocomplete="off"
                                   placeholder="e.g. Cheese lover's hamper" @keydown.enter.prevent>
                        </div>
                        <div class="shop-field">
                            <label class="shop-field__label" for="hamper_budget">Price to aim for, in euro</label>
                            <input class="shop-input" id="hamper_budget" name="hamper_budget" type="text" inputmode="decimal"
                                   x-model="budget" placeholder="e.g. 50" autocomplete="off" @keydown.enter.prevent>
                        </div>
                    </div>

                    <div class="shop-field">
                        <label class="shop-field__label" for="notes">Notes</label>
                        <textarea class="shop-input" id="notes" name="notes" rows="2" maxlength="2000"
                                  placeholder="e.g. in the wicker basket, red ribbon">{{ $value('notes') }}</textarea>
                    </div>
                </section>
            @else
            <section class="shop-card">
                <h2 class="shop-subtitle">Customer</h2>

                <div class="shop-xmas-fields">
                    <div class="shop-stack">
                        <div class="shop-field">
                            <label class="shop-field__label" for="customer_name">Name</label>
                            <input class="shop-input" id="customer_name" name="customer_name" type="text"
                                   value="{{ $value('customer_name') }}" maxlength="120" required autocomplete="off"
                                   @keydown.enter.prevent>
                        </div>

                        @include('shop.partials.request-contact-fields', [
                            'phone' => $value('customer_phone'),
                            'email' => $value('customer_email'),
                            'method' => $value('contact_method'),
                        ])
                    </div>

                    <div class="shop-stack">
                        <div class="shop-field">
                            <label class="shop-field__label" for="wanted_on">Collection day</label>
                            <input class="shop-input" id="wanted_on" name="wanted_on" type="date" value="{{ $wantedOn }}" required>
                        </div>

                        <div class="shop-field" x-data="{ slot: @js($slotChoice), time: @js($slotChoice === 'time' ? $slot : '') }">
                            <span class="shop-field__label" id="slot-label">Collection time</span>
                            <input type="hidden" name="collection_slot" :value="slot === 'time' ? time : slot">
                            <div class="shop-seg shop-seg--block" role="radiogroup" aria-labelledby="slot-label">
                                <label class="shop-seg__opt"><input type="radio" value="" x-model="slot">Any time</label>
                                @foreach (CustomerRequest::COLLECTION_SLOTS as $option)
                                    <label class="shop-seg__opt"><input type="radio" value="{{ $option }}" x-model="slot">{{ $option }}</label>
                                @endforeach
                                <label class="shop-seg__opt"><input type="radio" value="time" x-model="slot">A time</label>
                            </div>
                            <input class="shop-input" type="text" x-show="slot === 'time'" x-cloak x-model="time" maxlength="40"
                                   placeholder="e.g. after 2pm" aria-label="Collection time" autocomplete="off" @keydown.enter.prevent>
                        </div>

                        <div class="shop-field">
                            <span class="shop-field__label" id="payment-label">Payment</span>
                            <div class="shop-seg shop-seg--block" role="radiogroup" aria-labelledby="payment-label">
                                @foreach (CustomerRequest::PAYMENT_LABELS as $key => $label)
                                    <label class="shop-seg__opt">
                                        <input type="radio" name="payment_status" value="{{ $key }}" @checked($payment === $key)>
                                        {{ $label }}
                                    </label>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>

                @unless ($hamper)
                    <div class="shop-field">
                        <label class="shop-field__label" for="notes">Notes</label>
                        <textarea class="shop-input" id="notes" name="notes" rows="2" maxlength="2000">{{ $value('notes') }}</textarea>
                    </div>
                @endunless
            </section>
            @endif

            @if ($hamper && ! $sample)
                <section class="shop-card">
                    <h2 class="shop-subtitle">Hampers</h2>

                    <div class="shop-xmas-fields">
                        <div class="shop-field">
                            <label class="shop-field__label" for="hamper_count">How many like this</label>
                            <input class="shop-input" id="hamper_count" name="hamper_count" type="text" inputmode="numeric"
                                   x-model="hamperCount" required autocomplete="off" @keydown.enter.prevent>
                        </div>
                        <div class="shop-field">
                            <label class="shop-field__label" for="hamper_budget">Budget for each, in euro</label>
                            <input class="shop-input" id="hamper_budget" name="hamper_budget" type="text" inputmode="decimal"
                                   x-model="budget" placeholder="e.g. 60" autocomplete="off" @keydown.enter.prevent>
                        </div>
                    </div>

                    <p class="shop-meta">
                        Hampers that are all the same go on one order. For one that is different, or collected or paid for on its own,
                        use <strong>Save and add another hamper</strong> below: it starts as a copy of this one for you to change.
                    </p>

                    <div class="shop-field">
                        <label class="shop-field__label" for="notes">What the customer wants</label>
                        <textarea class="shop-input" id="notes" name="notes" rows="4" maxlength="2000"
                                  placeholder="e.g. mainly Mossfield cheese, crackers, beetroot chutney; same as last year; do not wrap until she comes in">{{ $value('notes') }}</textarea>
                    </div>
                </section>
            @endif

            <div class="shop-xmas">
                <section class="shop-card">
                    <div class="shop-between">
                        <h2 class="shop-subtitle">{{ $sample ? 'In the hamper' : ($hamper ? 'In each hamper' : 'Items') }}</h2>
                        <div class="shop-seg" role="group" aria-label="Section">
                            @foreach ($sections as $key => $label)
                                <button class="shop-seg__opt" type="button"
                                        :aria-pressed="(! filtering && tab === '{{ $key }}').toString()"
                                        @click="tab = '{{ $key }}'; query = ''; onType()">
                                    {{ $label }}
                                    <span class="shop-pill shop-pill--ok" x-show="count('{{ $key }}')" x-cloak x-text="count('{{ $key }}')"></span>
                                </button>
                            @endforeach
                        </div>
                    </div>

                    <div class="shop-xmas-find">
                    <div class="shop-search">
                        <x-shop.icon name="search" />
                        <input class="shop-input" type="search" x-model="query"
                               @input.debounce.250ms="onType()" @keydown.enter.prevent="onEnter()"
                               placeholder="{{ $hamper ? 'Find a cheese or any product, or scan a barcode' : 'Find any product, or scan a barcode' }}" autocomplete="off" enterkeyhint="search"
                               aria-label="{{ $hamper ? 'Find a cheese or any product in the shop' : 'Find veg, fruit, cheese or any product in the shop' }}">
                    </div>
                        {{-- A phone or tablet has no scanner but its camera. --}}
                        <button class="shop-iconbtn shop-touch-only" type="button" :aria-pressed="cameraOpen.toString()"
                                aria-label="Scan barcodes with the camera" title="Scan with the camera" @click="toggleCamera()">
                            <x-shop.icon name="camera" />
                        </button>
                    </div>

                    <div class="shop-scan" :class="cameraOpen && 'is-camera'" x-show="cameraOpen" x-cloak>
                        {{-- html5-qrcode replaces the children of its mount, so it gets its own empty div. --}}
                        <div class="shop-scan__camera"><div class="shop-scan__mount" :id="cameraId"></div><div class="shop-scan__reticle"></div><span class="shop-scan__camlabel" x-text="cameraPaused ? 'Got it' : 'Point at the barcode'">Point at the barcode</span></div>
                    </div>
                    <p class="shop-notice" x-show="cameraError" x-cloak><x-shop.icon name="alert" size="sm" /><span x-text="cameraError"></span></p>
                    <p class="shop-xmas-scanned" x-show="scanNote" x-cloak :class="scanNote && ! scanNote.ok && 'is-bad'" role="status" x-text="scanNote?.text"></p>

                    <p class="shop-meta" x-show="! filtering && tab === 'other' && ! visible.length" x-cloak>Search above to add crackers, chutney, chocolate or anything else in the shop.</p>

                    <div class="shop-list" x-show="visible.length" x-cloak>
                        <template x-for="row in visible" :key="row.key">
                            <div class="shop-row shop-xmas-row" :class="isOn(row) && 'is-on'">
                                <x-shop.product-thumb expr="row" />
                                <div class="shop-row__main">
                                    <span class="shop-row__title" x-text="row.name"></span>
                                    <span class="shop-row__meta" x-show="rowMeta(row)" x-text="rowMeta(row)"></span>
                                </div>
                                <input class="shop-input" type="text" inputmode="decimal" x-model="row.qty"
                                       :data-qty="row.key" :aria-label="`Quantity of ${row.name}`"
                                       placeholder="0" autocomplete="off" @keydown.enter.prevent="nextQty($event)">
                                <select class="shop-input shop-select" x-model="row.unit" :aria-label="`Unit for ${row.name}`">
                                    @foreach (Line::CHRISTMAS_UNIT_LABELS as $unit => $label)
                                        <option value="{{ $unit }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </template>
                    </div>

                    <div class="shop-stack shop-stack--tight" x-show="filtering" x-cloak>
                        <p class="shop-meta" x-show="! visible.length && ! elsewhere.length && ! noMatches && ! searchError">Not in the list. Looking in the rest of the shop&hellip;</p>

                        {{-- A failed search must not read as "no products". --}}
                        <p class="shop-notice" x-show="searchError"><x-shop.icon name="alert" size="sm" /><span x-text="searchMessage"></span></p>
                        <p class="shop-meta" x-show="noMatches && ! visible.length">Nothing in the shop matches.</p>

                        <div class="shop-stack shop-stack--tight" x-show="elsewhere.length">
                            <h3 class="shop-field__label">Elsewhere in the shop</h3>
                            <div class="shop-list">
                                <template x-for="p in elsewhere" :key="p.id">
                                    <button class="shop-row" type="button" @click="pickResult(p)">
                                        <x-shop.product-thumb />
                                        <div class="shop-row__main">
                                            <span class="shop-row__title" x-text="p.name"></span>
                                            <span class="shop-row__meta shop-code" x-text="p.code"></span>
                                        </div>
                                        <span class="shop-pill shop-pill--ok" x-show="p.on_till">On till</span>
                                        @if ($hamper)
                                            <span class="shop-row__qty" x-show="p.price_with_vat" x-text="money(p.price_with_vat ?? 0)"></span>
                                        @endif
                                        <x-shop.icon name="plus" />
                                    </button>
                                </template>
                            </div>
                        </div>

                        <div class="shop-inline">
                            <button class="shop-btn shop-btn--secondary" type="button" @click="addTyped()">
                                <x-shop.icon name="plus" />
                                <span>Add &ldquo;<span x-text="query.trim()"></span>&rdquo; as typed</span>
                            </button>
                        </div>
                    </div>
                </section>

                <section class="shop-card shop-xmas__order">
                    <h2 class="shop-group-title">{{ $sample ? 'In the hamper' : ($hamper ? 'In each hamper' : 'On this order') }} <small x-text="lines.length"></small></h2>
                    @if ($hamper)
                        <div class="shop-ledger" x-show="lines.length || budgetValue" x-cloak>
                            <div class="shop-ledger__line"><span>{{ $sample ? 'Contents' : 'Contents of one hamper' }}</span><span x-text="money(contentsValue)"></span></div>
                            <div class="shop-ledger__line" x-show="budgetValue"><span>{{ $sample ? 'Price to aim for' : 'Budget' }}</span><span x-text="money(budgetValue)"></span></div>
                            <div class="shop-ledger__line is-total" x-show="budgetValue" :class="budgetLeft < 0 && 'shop-xmas-over'">
                                <span x-text="budgetLeft < 0 ? '{{ $sample ? 'Over by' : 'Over budget by' }}' : 'Left to fill'"></span>
                                <span x-text="money(Math.abs(budgetLeft))"></span>
                            </div>
                            <div class="shop-ledger__line" x-show="hamperCountValue > 1">
                                <span x-text="`${hamperCountValue} hampers`"></span>
                                <span x-text="money((budgetValue || contentsValue) * hamperCountValue)"></span>
                            </div>
                        </div>
                        <p class="shop-notice" x-show="unpriced" x-cloak>
                            <x-shop.icon name="info" size="sm" />
                            <span x-text="unpriced === 1 ? '1 line has no price, so it is not in the total. Type a price under it if it is not on the till.' : `${unpriced} lines have no price, so they are not in the total.`"></span>
                        </p>
                        <p class="shop-meta" x-show="! lines.length">Type a weight beside a cheese, or search for a product, to add it. {{ $sample ? '' : 'A note on its own is enough to save the order.' }}</p>
                    @else
                            <p class="shop-meta" x-show="! lines.length">Type a quantity beside an item to add it.</p>
                    @endif
                    <span class="shop-pill shop-pill--bad" x-show="tooFew && ! lines.length" x-cloak>Add at least one item before saving.</span>

                    <div class="shop-list" x-show="lines.length" x-cloak>
                        <template x-for="(row, idx) in lines" :key="row.key">
                            <div class="shop-row shop-xmas-line">
                                <input type="hidden" :name="`items[${idx}][id]`" :value="row.id ?? ''">
                                <input type="hidden" :name="`items[${idx}][product_code]`" :value="row.code">
                                <input type="hidden" :name="`items[${idx}][product_name]`" :value="row.code ? row.name : ''">
                                <input type="hidden" :name="`items[${idx}][description]`" :value="row.description || row.name">
                                <input type="hidden" :name="`items[${idx}][quantity]`" :value="quantityValue(row)">
                                <input type="hidden" :name="`items[${idx}][unit]`" :value="row.unit">
                                <input type="hidden" :name="`items[${idx}][section]`" :value="row.section">
                                @if ($hamper)
                                    {{-- Only a typed line posts a price; a product's is read from the till on save. --}}
                                    <template x-if="isTyped(row)">
                                        <input type="hidden" :name="`items[${idx}][unit_price]`" :value="priceValue(row)">
                                    </template>
                                @endif

                                <x-shop.product-thumb expr="row" />
                                <div class="shop-row__main">
                                    <span class="shop-row__title" x-text="row.name"></span>
                                    <span class="shop-row__meta" x-text="lineMeta(row)"></span>
                                    <input class="shop-input" type="text" :name="`items[${idx}][notes]`" x-model="row.note"
                                           maxlength="500" placeholder="Note, e.g. small ones" autocomplete="off"
                                           :aria-label="`Note for ${row.name}`" @keydown.enter.prevent>
                                    @if ($hamper)
                                        {{-- Not on the till: name it and price it here, and it goes on the ticket as a typed line. --}}
                                        <input class="shop-input" type="text" inputmode="decimal" x-model="row.price"
                                               x-show="isTyped(row) && row.unit !== 'eur'"
                                               placeholder="Price each in €, e.g. 4.50" autocomplete="off"
                                               :aria-label="`Price of ${row.name}`" @keydown.enter.prevent>
                                    @endif
                                </div>
                                <button class="shop-iconbtn shop-iconbtn--ghost" type="button"
                                        :aria-label="`Another line of ${row.name}`" title="Another line of this item" @click="again(row)">
                                    <x-shop.icon name="plus" />
                                </button>
                                <button class="shop-iconbtn shop-iconbtn--ghost" type="button"
                                        :aria-label="`Remove ${row.name}`" @click="clear(row)">
                                    <x-shop.icon name="x" />
                                </button>
                            </div>
                        </template>
                    </div>
                </section>
            </div>

            <div class="shop-actions {{ $hamper && ! $sample ? 'shop-xmas-actions' : '' }}">
                <a class="shop-btn shop-btn--secondary shop-btn--lg shop-xmas-cancel" href="{{ $back }}">Cancel</a>
                @if ($hamper && ! $sample)
                    {{-- Saves this hamper, then opens a copy of it for the same customer. --}}
                    <button class="shop-btn shop-btn--secondary shop-btn--lg" type="submit" name="then" value="another">
                        <x-shop.icon name="plus" />
                        <span class="shop-xmas-wide">Save and add another hamper</span>
                        <span class="shop-xmas-narrow">Another</span>
                    </button>
                @endif
                <button class="shop-btn shop-btn--primary shop-btn--lg" type="submit">
                    <x-shop.icon name="check" />
                    @if ($hamper && ! $sample)
                        <span class="shop-xmas-wide">Save order</span>
                        <span class="shop-xmas-narrow">Save</span>
                    @else
                        {{ $sample ? 'Save sample' : 'Save order' }}
                    @endif
                </button>
            </div>
        </form>
    </main>
</x-shop-layout>
