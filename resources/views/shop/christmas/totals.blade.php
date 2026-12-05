@php
    use App\Models\CustomerRequestItem as Line;

    $bySection = collect($totals['matched'])->groupBy('section');
    $dayUrl = fn (string $date) => route('customer-requests.christmas.totals', $date === '' ? [] : ['day' => $date]);
    $nothing = $totals['matched'] === [] && $totals['unmatched'] === [];
@endphp

<x-shop-layout title="Christmas totals" :back="route('customer-requests.christmas.index')">
    <main class="shop-page shop-print" x-data="shopChristmasTotals()" data-search-url="{{ route('api.products.search') }}"
          x-on:keydown.escape.window="close()">
        <div class="shop-between shop-noprint">
            <div class="shop-seg" role="group" aria-label="Collection day">
                <a class="shop-seg__opt" href="{{ $dayUrl('') }}" @if ($day === '') aria-current="page" @endif>All days</a>
                @foreach ($days as $option)
                    <a class="shop-seg__opt" href="{{ $dayUrl($option['date']) }}" @if ($day === $option['date']) aria-current="page" @endif>
                        {{ $option['label'] }} ({{ $option['orders'] }})
                    </a>
                @endforeach
            </div>

            <button class="shop-btn shop-btn--secondary" type="button" @click="window.print()">
                <x-shop.icon name="printer" />
                Print
            </button>
        </div>

        <h2 class="shop-title">
            {{ $day === '' ? 'Everything on order' : 'On order for '.\Illuminate\Support\Carbon::parse($day)->format('l j F') }}
        </h2>

        @if ($nothing)
            <div class="shop-empty">
                <div class="shop-empty__icon"><x-shop.icon name="inbox" size="xl" /></div>
                <p class="shop-empty__title">Nothing on order</p>
                <p class="shop-empty__text">Open Christmas orders are added up here.</p>
            </div>
        @endif

        @if ($totals['unmatched'] !== [])
            <section class="shop-stack shop-stack--tight">
                <h2 class="shop-group-title">To match <small>{{ count($totals['unmatched']) }}</small></h2>
                <p class="shop-meta shop-noprint">Typed by hand when the order was taken. Match each to its till item so it is added to that item's total.</p>
                <div class="shop-list">
                    @foreach ($totals['unmatched'] as $row)
                        <div class="shop-row shop-xmas-total">
                            <x-shop.photo :url="$row['image_url']" :alt="$row['name']" />
                            <div class="shop-row__main">
                                <span class="shop-row__title">{{ $row['name'] }}</span>
                                @include('shop.christmas.partials.total-lines', ['lines' => $row['lines']])
                            </div>
                            <div class="shop-row__aside">
                                <span class="shop-row__qty">{{ $row['total'] }}</span>
                                @if ($row['packed'])
                                    <span class="shop-row__meta">{{ $row['packed'] }} packed</span>
                                @endif
                            </div>
                            <button class="shop-btn shop-btn--secondary shop-noprint" type="button"
                                    data-name="{{ $row['name'] }}"
                                    data-action="{{ route('customer-requests.christmas.match', $row['item_id']) }}"
                                    @click="start($el.dataset.name, $el.dataset.action)">
                                Match
                            </button>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        @foreach (Line::SECTION_LABELS as $key => $label)
            @continue(! $bySection->has($key))

            <section class="shop-stack shop-stack--tight">
                <h2 class="shop-group-title">{{ $label }} <small>{{ $bySection[$key]->count() }}</small></h2>
                <div class="shop-list">
                    @foreach ($bySection[$key] as $row)
                        <div class="shop-row shop-xmas-total">
                            <x-shop.photo :url="$row['image_url']" :alt="$row['name']" />
                            <div class="shop-row__main">
                                <span class="shop-row__title">{{ $row['name'] }}</span>
                                @include('shop.christmas.partials.total-lines', ['lines' => $row['lines']])
                            </div>
                            <div class="shop-row__aside">
                                <span class="shop-row__qty">{{ $row['total'] }}</span>
                                @if ($row['packed'])
                                    <span class="shop-row__meta">{{ $row['packed'] }} packed</span>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>
        @endforeach

        {{-- Posted by the sheet below once a product is picked. --}}
        <form method="POST" action="" data-match-form>
            @csrf
            @method('PATCH')
            <input type="hidden" name="product_code" value="">
            <input type="hidden" name="same_text" value="1">
        </form>

        <div class="shop-sheet-backdrop" x-show="open" x-cloak @click.self="close()">
            <section class="shop-sheet" role="dialog" aria-modal="true" aria-label="Match to a till item">
                <div class="shop-sheet__head">
                    <h2 class="shop-subtitle">Match &ldquo;<span x-text="name"></span>&rdquo;</h2>
                    <button class="shop-iconbtn shop-iconbtn--ghost" type="button" aria-label="Close" @click="close()">
                        <x-shop.icon name="x" />
                    </button>
                </div>

                <div class="shop-sheet__body">
                    <div class="shop-search">
                        <x-shop.icon name="search" />
                        <input class="shop-input" type="search" x-model="query" data-match-search
                               @input.debounce.250ms="search()" @keydown.enter.prevent="pickFirst()"
                               placeholder="Type a name or scan a barcode" autocomplete="off" enterkeyhint="search"
                               aria-label="Find the till item">
                    </div>

                    <label class="shop-switch">
                        <input type="checkbox" x-model="sameText"><span class="shop-switch__track"></span>
                        <span class="shop-meta shop-switch__label">Also match every other line typed the same way</span>
                    </label>

                    <p class="shop-notice" x-show="searchError"><x-shop.icon name="alert" size="sm" /><span x-text="searchMessage"></span></p>
                    <button class="shop-btn shop-btn--ghost" type="button" x-show="searchError === 'failed'" x-on:click="search()">Try again</button>
                    <p class="shop-meta" x-show="noMatches">No products match</p>

                    <div class="shop-list shop-dyn-results" x-show="results.length">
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
                </div>

                <div class="shop-sheet__foot">
                    <button class="shop-btn shop-btn--secondary shop-btn--lg" type="button" @click="close()">Cancel</button>
                </div>
            </section>
        </div>
    </main>
</x-shop-layout>
