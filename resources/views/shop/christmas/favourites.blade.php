@php
    use App\Models\CustomerRequestItem as Line;
    use App\Services\ChristmasOrderService;

    $sections = array_intersect_key(Line::SECTION_LABELS, array_flip(ChristmasOrderService::FORM_SECTIONS));
@endphp

<x-shop-layout title="Christmas favourites" :back="route('customer-requests.christmas.index')">
    <main class="shop-page shop-page--narrow">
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

        <form method="POST" action="{{ route('customer-requests.christmas.favourites.save') }}" class="shop-stack"
              x-data="shopChristmasFavourites(@js($favourites), @js(ChristmasOrderService::CATEGORY_SECTIONS))"
              data-search-url="{{ route('api.products.search') }}">
            @csrf
            @method('PUT')

            <p class="shop-meta">These are listed first on the Christmas order form, ready for a quantity. Link each one to its till item so orders for it add up under that item.</p>

            {{-- Every row posts, whichever tab is showing. --}}
            <template x-for="(row, idx) in rows" :key="row.key">
                <div class="shop-contents">
                    <input type="hidden" :name="`favourites[${idx}][section]`" :value="row.section">
                    <input type="hidden" :name="`favourites[${idx}][name]`" :value="row.name">
                    <input type="hidden" :name="`favourites[${idx}][product_code]`" :value="row.product_code">
                    <input type="hidden" :name="`favourites[${idx}][default_unit]`" :value="row.default_unit">
                </div>
            </template>

            <section class="shop-card">
                <div class="shop-seg shop-seg--block" role="group" aria-label="Section">
                    @foreach ($sections as $key => $label)
                        <button class="shop-seg__opt" type="button" :aria-pressed="(tab === '{{ $key }}').toString()" @click="tab = '{{ $key }}'">{{ $label }}</button>
                    @endforeach
                </div>

                <p class="shop-meta" x-show="! inTab().length">No favourites in this section yet.</p>

                <div class="shop-list" x-show="inTab().length" x-cloak>
                    <template x-for="row in inTab()" :key="row.key">
                        <div class="shop-row shop-xmas-fav">
                            <div class="shop-row__main">
                                <input class="shop-input" type="text" x-model="row.name" maxlength="255" required
                                       aria-label="Name" autocomplete="off" @keydown.enter.prevent>
                                <div class="shop-inline">
                                    <select class="shop-input shop-select" x-model="row.default_unit" aria-label="Usually ordered by">
                                        @foreach (Line::CHRISTMAS_UNIT_LABELS as $unit => $label)
                                            <option value="{{ $unit }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    <span class="shop-pill shop-pill--ok" x-show="row.product_code">Linked <span class="shop-code" x-text="row.product_code"></span></span>
                                    <button class="shop-btn shop-btn--ghost" type="button" x-show="row.product_code" @click="unlink(row)">Unlink</button>
                                    <span class="shop-pill shop-pill--warn" x-show="! row.product_code">Not linked</span>
                                    <button class="shop-btn shop-btn--secondary" type="button" x-show="! row.product_code" @click="link(row)">Link to a till item</button>
                                </div>
                            </div>
                            <div class="shop-row__aside">
                                <div class="shop-inline">
                                    <button class="shop-iconbtn shop-iconbtn--ghost" type="button" aria-label="Move up" @click="move(row, -1)"><x-shop.icon name="chevron-down" class="shop-xmas-up" /></button>
                                    <button class="shop-iconbtn shop-iconbtn--ghost" type="button" aria-label="Move down" @click="move(row, 1)"><x-shop.icon name="chevron-down" /></button>
                                    <button class="shop-iconbtn shop-iconbtn--ghost" type="button" :aria-label="`Remove ${row.name}`" @click="remove(row)"><x-shop.icon name="trash" /></button>
                                </div>
                            </div>
                        </div>
                    </template>
                </div>
            </section>

            <section class="shop-card">
                <h2 class="shop-subtitle" x-text="linking ? `Link &quot;${linking.name}&quot; to a till item` : 'Add a favourite'">Add a favourite</h2>

                <div class="shop-search">
                    <x-shop.icon name="search" />
                    <input class="shop-input" type="search" x-model="query" data-fav-search
                           @input.debounce.250ms="search()" @keydown.enter.prevent="pickFirst()"
                           placeholder="Type a name or scan a barcode" autocomplete="off" enterkeyhint="search"
                           aria-label="Find a till item">
                </div>

                <p class="shop-notice" x-show="searchError" x-cloak><x-shop.icon name="alert" size="sm" /><span x-text="searchMessage"></span></p>
                <p class="shop-meta" x-show="noMatches" x-cloak>No products match</p>

                <div class="shop-list" x-show="results.length" x-cloak>
                    <template x-for="p in results" :key="p.id">
                        <button class="shop-row" type="button" @click="pickResult(p)">
                            <x-shop.product-thumb />
                            <div class="shop-row__main">
                                <span class="shop-row__title" x-text="p.name"></span>
                                <span class="shop-row__meta shop-code" x-text="p.code"></span>
                            </div>
                        </button>
                    </template>
                </div>

                <div class="shop-inline">
                    <button class="shop-btn shop-btn--secondary" type="button" x-show="! linking && query.trim()" x-cloak @click="addTyped()">
                        <x-shop.icon name="plus" />
                        <span>Add &ldquo;<span x-text="query.trim()"></span>&rdquo; without a till item</span>
                    </button>
                    <button class="shop-btn shop-btn--ghost" type="button" x-show="linking" x-cloak @click="linking = null; query = ''; search()">Stop linking</button>
                </div>
            </section>

            <div class="shop-actions">
                <a class="shop-btn shop-btn--secondary shop-btn--lg" href="{{ route('customer-requests.christmas.index') }}">Cancel</a>
                <button class="shop-btn shop-btn--primary shop-btn--lg" type="submit">
                    <x-shop.icon name="check" />
                    Save favourites
                </button>
            </div>
        </form>
    </main>
</x-shop-layout>
