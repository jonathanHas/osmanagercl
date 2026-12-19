<x-shop-layout title="Till" :back="route('shop.home')">
    {{-- One screen for every size. On a phone it is a scan list with the send bar
         at the bottom; from 1024 px it is laid out like the till: ticket and
         number pad on top, the total bar, then categories and product buttons. --}}
    <main class="shop-page shop-page--wide shop-till" x-data="shopTill()"
          data-basket="{{ json_encode($basket) }}"
          data-categories="{{ json_encode($categories) }}"
          data-today="{{ json_encode($today) }}"
          data-index-url="{{ route('shop.till.index') }}"
          data-scan-url="{{ route('shop.till.scan') }}"
          data-unknown-url="{{ route('shop.till.unknown') }}"
          data-products-url="{{ route('shop.till.products') }}"
          data-basket-url="{{ route('shop.till.baskets.show', ['basket' => '__B__']) }}"
          data-search-url="{{ route('api.products.search') }}"
          @scan="onScan($event.detail.code)">

        @if ($error)
            <p class="shop-notice shop-notice--bad"><x-shop.icon name="alert" size="sm" />{{ $error }}</p>
        @endif
        @unless ($enabled)
            <p class="shop-notice"><x-shop.icon name="info" size="sm" />Sending to the till is switched off. You can build a basket, but not send it.</p>
        @endunless

        {{-- Today's baskets as a strip, on screens wide enough for the till layout. --}}
        <nav class="shop-till__strip" aria-label="Today's baskets" x-show="live.length" x-cloak>
            <template x-for="b in live" :key="b.id">
                <button class="shop-till__chip" type="button" :aria-current="b.id === basket?.id ? 'true' : null" :disabled="busy" @click="open(b)">
                    <span class="shop-till__chipname" x-text="b.number + (b.label ? ' · ' + b.label : '')"></span>
                    <span class="shop-till__chipmeta" x-text="(b.total !== null ? money(b.total) + ' · ' : '') + b.state_label"></span>
                </button>
            </template>
            <button class="shop-till__chip shop-till__chip--new" type="button" x-show="basket" :disabled="busy" @click="fresh()"><x-shop.icon name="plus" size="sm" />New basket</button>
        </nav>

        {{-- Where the basket's ticket stands, once it has been sent. --}}
        <section class="shop-card shop-till__sent" x-show="sent" x-cloak :class="'is-' + state">
            <div class="shop-between">
                <div class="shop-stack shop-stack--tight">
                    <span class="shop-label" x-text="state === 'sold' ? 'Paid at the till' : (state === 'open' ? 'Open on a till' : 'On the till as')"></span>
                    <span class="shop-till__number" x-text="basket?.number"></span>
                    <span class="shop-meta" x-text="sentMeta"></span>
                </div>
                <span class="shop-pill shop-pill--lg" :class="pillClass(state)" x-text="basket?.state_label"></span>
            </div>
            <p class="shop-notice shop-notice--warn" x-show="basket?.stale" x-cloak><x-shop.icon name="alert" size="sm" />The basket has changed since it was sent. Update the ticket so the till has it.</p>
            <p class="shop-notice" x-show="state === 'open'" x-cloak><x-shop.icon name="info" size="sm" />A till has this ticket open, so changes here will not reach it. Tell them what to add.</p>
            <div class="shop-inline">
                <button class="shop-btn shop-btn--primary" type="button" x-show="basket?.stale" x-cloak :disabled="busy" @click="updateTicket()">Update the ticket</button>
                <button class="shop-btn shop-btn--secondary" type="button" x-show="state === 'pinned'" x-cloak :disabled="busy" @click="takeBack()">Remove from till</button>
                <button class="shop-btn shop-btn--secondary" type="button" :disabled="busy" @click="fresh()"><x-shop.icon name="plus" size="sm" />New basket</button>
            </div>
        </section>

        <div class="shop-till__tools" x-show="! locked">
            <x-shop.scan-input placeholder="Scan or type a barcode" :inline="true" />
            <button class="shop-btn shop-btn--secondary" type="button" @click="openFind()"><x-shop.icon name="search" size="sm" />Find by name</button>
            <label class="shop-till__name">
                <span class="shop-sr-only">Name for the ticket</span>
                <input class="shop-input" type="text" maxlength="80" autocomplete="off" placeholder="Customer name (optional)" x-model="label" @change="rename()">
            </label>
        </div>

        {{-- A barcode nothing was found for. --}}
        <section class="shop-card shop-card--linking" x-show="prompt?.type === 'unknown'" x-cloak>
            <h2 class="shop-subtitle">Barcode not found</h2>
            <p class="shop-meta">Nothing on the till has the barcode <span class="shop-code" x-text="prompt?.code"></span>.</p>
            <div class="shop-inline">
                <button class="shop-btn shop-btn--primary" type="button" @click="closePrompt()"><x-shop.icon name="scan" size="sm" />Scan again</button>
                <button class="shop-btn shop-btn--secondary" type="button" @click="openFind()"><x-shop.icon name="search" size="sm" />Find by name</button>
                <button class="shop-btn shop-btn--secondary" type="button" :disabled="busy" @click="keepUnknown()"><x-shop.icon name="alert" size="sm" />Keep as a &ldquo;Not found&rdquo; line</button>
            </div>
        </section>

        {{-- A supplier's case barcode: one, or the whole case? --}}
        <section class="shop-card shop-card--linking" x-show="prompt?.type === 'case'" x-cloak>
            <h2 class="shop-subtitle">That is a case barcode</h2>
            <p class="shop-meta"><span x-text="prompt?.product?.name"></span>, <span x-text="prompt?.case_units"></span> in a case.</p>
            <div class="shop-inline">
                <button class="shop-btn shop-btn--primary" type="button" :disabled="busy" @click="addCase(prompt.case_units)" x-text="'Add the case of ' + prompt?.case_units"></button>
                <button class="shop-btn shop-btn--secondary" type="button" :disabled="busy" @click="addCase(1)">Add one</button>
                <button class="shop-btn shop-btn--ghost" type="button" @click="closePrompt()">Cancel</button>
            </div>
        </section>

        {{-- Find by name: the shared product search. --}}
        <section class="shop-card" x-show="finding" x-cloak>
            <div class="shop-between">
                <h2 class="shop-subtitle">Find by name</h2>
                <button class="shop-iconbtn shop-iconbtn--ghost" type="button" aria-label="Close" @click="closeFind()"><x-shop.icon name="x" /></button>
            </div>
            <div class="shop-search">
                <x-shop.icon name="search" />
                <input class="shop-input" type="search" x-model="query" x-ref="find" autocomplete="off" enterkeyhint="search" placeholder="Search all products"
                       x-on:input.debounce.250ms="search()" x-on:keydown.enter.prevent="pickFirst()">
            </div>
            <p class="shop-notice" x-show="searchError" x-cloak><x-shop.icon name="alert" size="sm" /><span x-text="searchMessage"></span></p>
            <button class="shop-btn shop-btn--ghost" type="button" x-show="searchError === 'failed'" x-cloak @click="search()">Try again</button>
            <div class="shop-list" x-show="results.length" x-cloak>
                <template x-for="p in results" :key="p.id">
                    <button class="shop-row" type="button" @click="pickResult(p)">
                        <x-shop.product-thumb />
                        <span class="shop-row__main">
                            <span class="shop-row__title" x-text="p.name"></span>
                            <span class="shop-row__meta shop-code" x-text="p.code + ' · ' + money(p.price_with_vat)"></span>
                        </span>
                    </button>
                </template>
            </div>
            <p class="shop-meta" x-show="total > results.length" x-cloak>Showing the first <span x-text="results.length"></span>, type to narrow</p>
            <p class="shop-meta" x-show="noMatches" x-cloak>No products match</p>
        </section>

        <div class="shop-till__top">
            <section class="shop-till__ticket" aria-label="Ticket">
                <div class="shop-till__empty" x-show="! lines.length">
                    <x-shop.icon name="scan" size="xl" />
                    <p class="shop-empty__title">Nothing on the ticket yet</p>
                    <p class="shop-meta">Scan a barcode, find a product by name or tap a product button.</p>
                </div>
                <template x-for="line in lines" :key="line.id">
                    <div class="shop-till__line" :class="{ 'is-selected': selected === line.id, 'is-unknown': line.unknown, 'is-problem': line.problem }" @click="select(line)">
                        <div class="shop-row__main">
                            <span class="shop-row__title" x-text="line.name"></span>
                            <span class="shop-row__meta" x-text="lineMeta(line)"></span>
                        </div>
                        <div class="shop-qty" x-show="! locked">
                            <button class="shop-iconbtn" type="button" x-show="! line.by_weight && ! line.unknown" :aria-label="'One fewer ' + line.name" :disabled="busy" @click.stop="step(line, -1)"><x-shop.icon name="minus" /></button>
                            <button class="shop-till__qty" type="button" x-show="! line.unknown" :aria-label="'Change the quantity of ' + line.name" @click.stop="editQuantity(line)" x-text="quantityLabel(line)"></button>
                            <button class="shop-iconbtn" type="button" x-show="! line.by_weight && ! line.unknown" :aria-label="'One more ' + line.name" :disabled="busy" @click.stop="step(line, 1)"><x-shop.icon name="plus" /></button>
                            <button class="shop-iconbtn shop-iconbtn--ghost" type="button" :aria-label="'Remove ' + line.name" :disabled="busy" @click.stop="removeLine(line)"><x-shop.icon name="trash" /></button>
                        </div>
                        <span class="shop-till__qty" x-show="locked && ! line.unknown" x-text="quantityLabel(line)"></span>
                        <span class="shop-till__value" x-text="money(line.value)"></span>
                    </div>
                </template>
            </section>

            {{-- The number pad: a quantity for the selected line, or the weight of
                 the product just scanned or tapped. Always there on the wide
                 layout; on a phone it slides up when it is needed. --}}
            <section class="shop-till__pad" :class="{ 'is-open': padOpen }" x-show="! locked" aria-label="Number pad">
                <div class="shop-between shop-till__padhead">
                    <span class="shop-label" x-text="padLabel"></span>
                    <button class="shop-iconbtn shop-iconbtn--ghost shop-till__padclose" type="button" aria-label="Close" @click="closePad()"><x-shop.icon name="x" /></button>
                </div>
                <div class="shop-numpad">
                    <div class="shop-numpad__display">
                        <span x-text="pad === '' ? '0' : pad"></span>
                        <span class="shop-label" x-text="padHint"></span>
                    </div>
                    @foreach (['7', '8', '9', '4', '5', '6', '1', '2', '3'] as $digit)
                        <button class="shop-key" type="button" @click="key('{{ $digit }}')">{{ $digit }}</button>
                    @endforeach
                    <button class="shop-key shop-key--fn" type="button" aria-label="Decimal point" @click="key('.')">.</button>
                    <button class="shop-key" type="button" @click="key('0')">0</button>
                    <button class="shop-key shop-key--fn" type="button" aria-label="Delete" @click="key('backspace')"><x-shop.icon name="backspace" size="lg" /></button>
                    <button class="shop-key shop-key--fn" type="button" @click="clearPad()">Clear</button>
                    <button class="shop-key shop-key--ok shop-key--wide" type="button" :disabled="busy || ! padReady" @click="padOk()" x-text="padAction"></button>
                </div>
            </section>
        </div>

        <div class="shop-till__total">
            <div class="shop-till__sum">
                <span class="shop-till__count" x-text="plural(lines.length, 'line')"></span>
                <span class="shop-till__amount" x-text="money(basket?.total ?? 0)"></span>
            </div>
            <button class="shop-btn shop-btn--ghost shop-till__clear" type="button" x-show="state === 'building' && lines.length" x-cloak :disabled="busy" @click="abandon()">Clear</button>
            @if ($enabled)
                <button class="shop-btn shop-btn--primary shop-btn--lg" type="button" x-show="state === 'building'" :disabled="busy || ! lines.length" @click="send()">
                    <x-shop.icon name="check" />Send to till
                </button>
                <button class="shop-btn shop-btn--primary shop-btn--lg" type="button" x-show="basket?.stale" x-cloak :disabled="busy" @click="updateTicket()">Update the ticket</button>
            @endif
        </div>

        {{-- The bar has no room for Clear on a phone, so it sits here instead. --}}
        <button class="shop-btn shop-btn--ghost shop-till__clear2" type="button" x-show="state === 'building' && lines.length" x-cloak :disabled="busy" @click="abandon()"><x-shop.icon name="trash" size="sm" />Clear this basket</button>

        <button class="shop-btn shop-btn--secondary shop-till__browsebtn" type="button" x-show="! locked" :aria-expanded="browsing" @click="browsing = ! browsing">
            <x-shop.icon name="list-checks" size="sm" /><span x-text="browsing ? 'Hide the till buttons' : 'Pick from the till buttons'"></span>
        </button>

        <section class="shop-till__browse" :class="{ 'is-open': browsing }" x-show="! locked" aria-label="Till buttons">
            <nav class="shop-till__cats" aria-label="Categories">
                <button class="shop-till__cat shop-till__cat--up" type="button" x-show="path.length" x-cloak @click="up()"><x-shop.icon name="back" size="sm" /><span x-text="path.length ? path[path.length - 1].name : ''"></span></button>
                <template x-for="c in shownCategories" :key="c.id">
                    <button class="shop-till__cat" type="button" :class="{ 'is-current': category?.id === c.id }" @click="openCategory(c)">
                        <span x-text="c.name"></span>
                        <x-shop.icon name="chevron-right" size="sm" x-show="c.children.length" />
                    </button>
                </template>
            </nav>
            <div class="shop-till__grid">
                <p class="shop-meta" x-show="! category" x-cloak>Pick a category to see its buttons.</p>
                <p class="shop-meta" x-show="category && loadingProducts" x-cloak>Loading…</p>
                <p class="shop-meta" x-show="category && ! loadingProducts && ! products.length" x-cloak>No product buttons here. Pick one of its categories.</p>
                <template x-for="p in products" :key="p.code">
                    <button class="shop-till__product" type="button" :disabled="busy" @click="tap(p)">
                        <img class="shop-till__pic" x-show="hasImage(p)" :src="p.image_url" alt="" loading="lazy" decoding="async" x-on:error="imageFailed(p)">
                        <span class="shop-till__pic shop-till__pic--none" x-show="! hasImage(p)" aria-hidden="true"></span>
                        <span class="shop-till__pname" x-text="p.name"></span>
                        <span class="shop-till__price" x-text="money(p.price) + (p.by_weight ? ' /kg' : '')"></span>
                    </button>
                </template>
            </div>
        </section>

        <section class="shop-stack shop-stack--tight shop-till__today" :class="{ 'is-alllive': live.length === today.length }" x-show="today.length" x-cloak>
            <div class="shop-between">
                <h2 class="shop-subtitle">Today&rsquo;s baskets</h2>
                @if ($canSeePinned)
                    <a class="shop-link" href="{{ route('shop.till.pinned') }}">Everything pinned on the till</a>
                @endif
            </div>
            <div class="shop-list">
                <template x-for="b in today" :key="b.id">
                    <a class="shop-row" :class="{ 'is-live': b.state !== 'sold' }" :href="basketLink(b)" :aria-current="b.id === basket?.id ? 'true' : null" @click.prevent="open(b)">
                        <span class="shop-row__main">
                            <span class="shop-row__title" x-text="b.number + (b.label ? ' · ' + b.label : '')"></span>
                            <span class="shop-row__meta" x-text="b.time + ' · ' + plural(b.lines, 'line') + (b.total !== null ? ' · ' + money(b.total) : '') + (b.payment ? ' · ' + b.payment : '')"></span>
                        </span>
                        <span class="shop-pill" :class="pillClass(b.state)" x-text="b.state_label"></span>
                        <x-shop.icon name="chevron-right" class="shop-row__chev" />
                    </a>
                </template>
            </div>
        </section>
        @if ($canSeePinned)
            <a class="shop-link" href="{{ route('shop.till.pinned') }}" x-show="! today.length">Everything pinned on the till</a>
        @endif

        <div class="shop-toasts" role="status" x-show="toast" x-cloak>
            <div class="shop-toast" :class="toast && 'shop-toast--' + toast.tone">
                <span class="shop-toast__icon"><x-shop.icon name="alert" size="sm" /></span>
                <span class="shop-toast__text" x-text="toast?.text"></span>
            </div>
        </div>
    </main>
</x-shop-layout>
