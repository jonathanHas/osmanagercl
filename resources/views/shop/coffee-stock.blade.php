<x-shop-layout title="Coffee stock" subtitle="Note what you take off the shelves for the coffee bar" :back="route('shop.home')">
    {{-- Each Take lowers the till stock at once and is listed under Taken today,
         where it can be undone. The stock figure opens the count for a product
         whose shelf and till disagree. Rules: CoffeeStockService. --}}
    <main class="shop-page shop-page--wide" x-data="shopCoffeeStock()"
          data-state-url="{{ route('shop.coffee-stock.state') }}"
          data-take-url="{{ route('shop.coffee-stock.take') }}"
          data-count-url="{{ route('shop.coffee-stock.count') }}"
          data-undo-url="{{ route('shop.coffee-stock.undo', ['movement' => '__ID__']) }}"
          @if ($canManage)
              data-add-url="{{ route('shop.coffee-stock.products.add') }}"
              data-remove-url="{{ route('shop.coffee-stock.products.remove', ['productId' => '__ID__']) }}"
              data-search-url="{{ route('api.products.search') }}"
          @endif
          @scan="takeCode($event.detail.code)">
        <div class="shop-coffee">
            <div class="shop-stack">
                <x-shop.scan-input placeholder="Scan a barcode to take one" :camera="false" />

                <p class="shop-notice shop-notice--warn" x-show="loadError" x-cloak>
                    <x-shop.icon name="alert" size="sm" /><span x-text="loadError"></span>
                </p>

                <div class="shop-list" x-show="products.length" x-cloak>
                    <div class="shop-coffee__row shop-coffee__row--head">
                        <span class="shop-label">Product</span>
                        <span class="shop-label shop-coffee__num">In stock now</span>
                        <span class="shop-label shop-coffee__num shop-coffee__wide">Today</span>
                        <span class="shop-label shop-coffee__num shop-coffee__wide">7 days</span>
                        <span></span>
                    </div>
                    <template x-for="p in products" :key="p.id">
                        <div class="shop-coffee__row" :class="{ 'is-below': p.stock < 0 }">
                            <div class="shop-coffee__product">
                                <x-shop.product-thumb placeholder="coffee" />
                                <div class="shop-row__main">
                                    <span class="shop-row__title" x-text="p.name"></span>
                                    <span class="shop-row__meta" x-text="meta(p)"></span>
                                </div>
                            </div>
                            <button class="shop-coffee__stock" type="button" :aria-label="'Fix the count of ' + p.name" x-on:click="openFix(p)">
                                <span x-text="fmt(p.stock)"></span>
                                <x-shop.icon name="pencil" size="sm" />
                            </button>
                            <span class="shop-coffee__num shop-coffee__taken shop-coffee__wide" x-text="fmt(p.today)"></span>
                            <span class="shop-coffee__num shop-coffee__wide" x-text="fmt(p.week)"></span>
                            <div class="shop-coffee__actions">
                                <button class="shop-btn shop-btn--secondary shop-coffee__wide" type="button" :disabled="busy" x-on:click="take(p, 2)">Take 2</button>
                                <button class="shop-btn shop-btn--primary" type="button" :disabled="busy" x-on:click="take(p, 1)">
                                    <x-shop.icon name="coffee" size="sm" />Take 1
                                </button>
                            </div>
                        </div>
                    </template>
                </div>

                <section class="shop-empty" x-show="loaded && ! products.length" x-cloak>
                    <div class="shop-empty__icon"><x-shop.icon name="coffee" size="xl" /></div>
                    <p class="shop-empty__title">No products on the coffee list yet</p>
                    <p class="shop-empty__text">{{ $canManage ? 'Add the milk, beans and anything else the coffee bar takes from the shop.' : 'Ask a manager to add the products the coffee bar takes from the shop.' }}</p>
                </section>

                @if ($canManage)
                    <button class="shop-btn shop-btn--ghost" type="button" x-show="! adding" x-cloak x-on:click="openAdd()">
                        <x-shop.icon name="plus" size="sm" />Add a product to this list
                    </button>

                    <section class="shop-card" x-show="adding" x-cloak>
                        <div class="shop-between">
                            <h2 class="shop-subtitle">Add a product to this list</h2>
                            <button class="shop-iconbtn shop-iconbtn--ghost" type="button" aria-label="Close" x-on:click="closeAdd()">
                                <x-shop.icon name="x" />
                            </button>
                        </div>

                        <div class="shop-search">
                            <x-shop.icon name="search" />
                            <input class="shop-input" type="search" x-model="query" x-ref="addSearch" autocomplete="off" enterkeyhint="search"
                                   placeholder="Name or barcode" x-on:input.debounce.250ms="search()" x-on:keydown.enter.prevent="pickFirst()">
                        </div>

                        <p class="shop-notice" x-show="searchError" x-cloak><x-shop.icon name="alert" size="sm" /><span x-text="searchMessage"></span></p>
                        <button class="shop-btn shop-btn--ghost" type="button" x-show="searchError === 'failed'" x-cloak x-on:click="search()">Try again</button>

                        <div class="shop-list" x-show="results.length" x-cloak>
                            <template x-for="r in results" :key="r.id">
                                <button class="shop-row" type="button" x-on:click="pickResult(r)">
                                    <div class="shop-row__main">
                                        <span class="shop-row__title" x-text="r.name"></span>
                                        <span class="shop-row__meta shop-code" x-text="r.code"></span>
                                    </div>
                                </button>
                            </template>
                        </div>
                        <p class="shop-meta" x-show="noMatches" x-cloak>No products match</p>
                    </section>
                @endif
            </div>

            <aside class="shop-card shop-coffee__log">
                <div class="shop-between">
                    <h2 class="shop-subtitle">Taken today</h2>
                    <span class="shop-coffee__taken" x-text="fmt(totalToday) + (totalToday === 1 ? ' item' : ' items')"></span>
                </div>

                <div class="shop-coffee__entries" x-show="log.length" x-cloak>
                    <template x-for="row in log" :key="row.id">
                        <div class="shop-coffee__entry">
                            <span class="shop-coffee__qty" x-text="fmt(row.quantity)"></span>
                            <div class="shop-row__main">
                                <span class="shop-row__title" x-text="row.name"></span>
                                <span class="shop-row__meta" x-text="row.time + ' · ' + row.who"></span>
                            </div>
                            <button class="shop-btn shop-btn--ghost" type="button" :disabled="busy" x-on:click="undo(row)">Undo</button>
                        </div>
                    </template>
                </div>
                <p class="shop-meta" x-show="loaded && ! log.length" x-cloak>Nothing taken yet today.</p>

                <p class="shop-meta">Each line comes off the till stock and shows on order graphs as coffee use.</p>
            </aside>
        </div>

        <template x-if="fix">
            <div class="shop-sheet-backdrop shop-count-sheet" x-on:click.self="closeFix()">
                <div class="shop-sheet" role="dialog" aria-modal="true" :aria-label="'Fix the count of ' + fix.name">
                    <div class="shop-sheet__head">
                        <h2 class="shop-subtitle" x-text="fix.name"></h2>
                        <button class="shop-iconbtn shop-iconbtn--ghost" type="button" aria-label="Close" x-on:click="closeFix()"><x-shop.icon name="x" /></button>
                    </div>
                    <div class="shop-sheet__body">
                        <p class="shop-meta">The till says <strong x-text="fmt(fix.stock)"></strong>. How many are on the shelf and in the fridge?</p>
                        <div class="shop-stepper">
                            <button class="shop-iconbtn shop-iconbtn--lg" type="button" aria-label="One fewer" x-on:click="stepFix(-1)"><x-shop.icon name="minus" size="lg" /></button>
                            <input class="shop-stepper__value shop-coffee__count" type="text" inputmode="decimal" aria-label="Counted" x-model="fixValue" x-ref="fixInput" x-on:keydown.enter.prevent="saveFix()">
                            <button class="shop-iconbtn shop-iconbtn--lg" type="button" aria-label="One more" x-on:click="stepFix(1)"><x-shop.icon name="plus" size="lg" /></button>
                        </div>
                        <p class="shop-meta" x-text="fixNote"></p>
                        @if ($canManage)
                            <button class="shop-btn shop-btn--ghost" type="button" :disabled="busy" x-on:click="removeFromList()">
                                <x-shop.icon name="trash" size="sm" />Take off the coffee list
                            </button>
                        @endif
                    </div>
                    <div class="shop-sheet__foot">
                        <button class="shop-btn shop-btn--secondary" type="button" x-on:click="closeFix()">Cancel</button>
                        <button class="shop-btn shop-btn--primary" type="button" :disabled="busy || fixCount === null" x-on:click="saveFix()">Save count</button>
                    </div>
                </div>
            </div>
        </template>

        <div class="shop-toasts" role="status" x-show="toast" x-cloak>
            <div class="shop-toast" :class="toast && 'shop-toast--' + toast.tone">
                <span class="shop-toast__icon" x-show="! toast || toast.tone === 'ok'"><x-shop.icon name="check" size="sm" /></span>
                <span class="shop-toast__icon" x-show="toast && toast.tone !== 'ok'" x-cloak><x-shop.icon name="alert" size="sm" /></span>
                <span class="shop-toast__text" x-text="toast?.text"></span>
            </div>
        </div>
    </main>
</x-shop-layout>
