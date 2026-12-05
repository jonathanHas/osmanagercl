{{--
    Staff board v2: segmented view filter, live search, request rows and the
    "New request" sheet.

    Two small Alpine scopes, deliberately separate: the list owns the search, the
    bottom bar and sheet own the open flag. Keeping the sheet's scope as a literal
    `{ open: … }` is also what keeps CustomerRequestTest's three assertions on
    that markup green.

    The sheet's wrapper is `shop-contents` (display: contents): it generates no
    box, so the bar is laid out as a child of <main> and sticks to the bottom of
    the screen. As a plain div it was only as tall as the bar, so the bar could
    not stick and sat at the end of the list.
--}}
@php
    $views = [
        'all' => ['label' => 'All', 'count' => $rows['counts']['all'], 'query' => ['show' => 'all']],
        'open' => ['label' => 'Open', 'count' => $rows['counts']['open'], 'query' => []],
        'ordered' => ['label' => 'Ordered', 'count' => $rows['counts']['ordered'], 'query' => ['show' => 'ordered']],
        'aside' => ['label' => 'Put aside', 'count' => $rows['counts']['aside'], 'query' => ['show' => 'aside']],
        'done' => ['label' => 'Done', 'count' => null, 'query' => ['show' => 'done']],
    ];

    $sorts = ['due' => 'Due date', 'taken' => 'Requested: oldest', 'newest' => 'Requested: newest'];

    // By date taken the list is one run, not split into due and coming up.
    $groups = match (true) {
        $view === 'done' => [['done', $sort === 'due' ? 'Done recently' : 'Done, '.($sort === 'newest' ? 'newest request first' : 'oldest request first'), null]],
        $sort === 'due' => [['due', 'Due today', null], ['open', 'Coming up', null]],
        default => [['open', $sort === 'newest' ? 'Newest request first' : 'Oldest request first', null]],
    };

    // The view's own URL without a sort (the session remembers it), and the
    // same view under each sort.
    $viewUrl = fn (string $key) => route('customer-requests.index', $views[$key]['query']);
    $sortUrl = fn (string $key) => route('customer-requests.index', $views[$view]['query'] + ['sort' => $key]);

    $emptyText = match ($view) {
        'all' => 'Nothing outstanding',
        'ordered' => 'Nothing on order',
        'aside' => 'Nothing put aside',
        'done' => 'Nothing finished in the last 30 days',
        default => 'No open requests',
    };

    $hasRows = count($rows['due']) || count($rows['open']) || count($rows['done']);
@endphp

<div class="shop-stack" x-data="shopRequestsBoard()"
     data-others-url="{{ route('customer-requests.index', $views[$view]['query'] + ['others' => 1]) }}">
    <div class="shop-between shop-reqs-bar">
        {{-- Phones: five tabs do not fit, so the view is a dropdown instead. --}}
        <select class="shop-input shop-select shop-reqs-bar__view" aria-label="View"
                @change="location.href = $event.target.value">
            @foreach ($views as $key => $meta)
                <option value="{{ $viewUrl($key) }}" @selected($view === $key)>
                    {{ $meta['label'] }}@if ($meta['count'] !== null) ({{ $meta['count'] }})@endif
                </option>
            @endforeach
        </select>

        <div class="shop-seg shop-reqs-bar__tabs" role="group" aria-label="View">
            @foreach ($views as $key => $meta)
                <a class="shop-seg__opt"
                   href="{{ route('customer-requests.index', $meta['query']) }}"
                   @if ($view === $key) aria-current="page" @endif>
                    {{ $meta['label'] }}@if ($meta['count'] !== null) {{ $meta['count'] }}@endif
                </a>
            @endforeach
        </div>

        <select class="shop-input shop-select shop-reqs-bar__sort" aria-label="Sort by"
                @change="location.href = $event.target.value">
            @foreach ($sorts as $key => $label)
                <option value="{{ $sortUrl($key) }}" @selected($sort === $key)>{{ $label }}</option>
            @endforeach
        </select>

        <div class="shop-search shop-search--grow">
            <x-shop.icon name="search" />
            <input class="shop-input" type="search" x-model="q"
                   placeholder="Search all tabs: customer, item or phone" autocomplete="off" aria-label="Search every tab by customer, item or phone">
        </div>
    </div>

    @foreach ($groups as [$key, $heading, $groupEmpty])
        @if (count($rows[$key]))
            <section class="shop-stack shop-stack--tight" x-show="groupMatches($el)">
                <h2 class="shop-group-title">{{ $heading }} <small>{{ count($rows[$key]) }}</small></h2>
                <div class="shop-reqs">
                    @foreach ($rows[$key] as $row)
                        @include('shop.partials.request-row', ['item' => $row['item'], 'request' => $row['request'], 'image' => $row['image_url'] ?? null])
                    @endforeach
                </div>
            </section>
        @endif
    @endforeach

    @unless ($hasRows)
        <div class="shop-empty" x-show="! searching">
            <div class="shop-empty__icon"><x-shop.icon name="inbox" size="xl" /></div>
            <p class="shop-empty__title">Nothing here</p>
            <p class="shop-empty__text">{{ $emptyText }}</p>
        </div>
    @endunless

    {{-- A search reaches every tab: the rows of the other tabs are fetched once,
         on the first keystroke, and filtered here like the ones above. --}}
    <div class="shop-stack" x-ref="others" x-show="searching" x-cloak></div>

    {{-- Nothing matched as typed, so spelling mistakes are forgiven: say so. --}}
    <p class="shop-notice" x-show="searching && others !== 'loading' && close && anyMatch()" x-cloak>
        <x-shop.icon name="info" size="sm" />No exact match. Showing the closest ones.
    </p>

    <p class="shop-meta" x-show="searching && others === 'loading'" x-cloak>Searching the other tabs&hellip;</p>

    <div class="shop-inline" x-show="searching && others === 'failed'" x-cloak>
        <p class="shop-notice"><x-shop.icon name="alert" size="sm" />Could not search the other tabs.</p>
        <button class="shop-btn shop-btn--ghost" type="button" @click="loadOthers()">Try again</button>
    </div>

    {{-- Search hides rows and their groups; say so rather than showing a blank board. --}}
    <div class="shop-empty" x-show="searching && others !== 'loading' && ! anyMatch()" x-cloak>
        <div class="shop-empty__icon"><x-shop.icon name="search" size="xl" /></div>
        <p class="shop-empty__title">No matches</p>
        <p class="shop-empty__text">Nothing matches your search in any tab.</p>
    </div>
</div>

<div class="shop-contents" x-data="{ open: @js($openNew) }" x-on:keydown.escape.window="open = false">
    <div class="shop-actions">
        {{-- Christmas orders are kept off this board. The way in shows while there
             are open ones, and through November and December. --}}
        @if (($christmasCount ?? 0) > 0 || in_array(now()->month, [11, 12], true))
            <a class="shop-btn shop-btn--secondary shop-btn--lg" href="{{ route('customer-requests.christmas.index') }}">
                <x-shop.icon name="gift" />
                Christmas orders
                @if (($christmasCount ?? 0) > 0)
                    <span class="shop-pill shop-pill--ok">{{ $christmasCount }}</span>
                @endif
            </a>
        @endif
        <button class="shop-btn shop-btn--primary shop-btn--lg" type="button" @click="open = true">
            <x-shop.icon name="plus" />
            New request
        </button>
    </div>

    <div class="shop-sheet-backdrop" x-show="open" x-cloak @click.self="open = false">
        <section class="shop-sheet" role="dialog" aria-modal="true" aria-label="New request">
            <div class="shop-sheet__head">
                <h2 class="shop-subtitle">New request</h2>
                <button class="shop-iconbtn shop-iconbtn--ghost" type="button" aria-label="Close" @click="open = false">
                    <x-shop.icon name="x" />
                </button>
            </div>

            <div class="shop-sheet__body">
                @include('shop.partials.request-form', [
                    'searchUrl' => $searchUrl,
                    'seedItems' => $seedItems,
                ])
            </div>

            <div class="shop-sheet__foot">
                <button class="shop-btn shop-btn--secondary shop-btn--lg" type="button" @click="open = false">Cancel</button>
                <button class="shop-btn shop-btn--primary shop-btn--lg" type="submit" form="new-request-form">
                    <x-shop.icon name="check" />
                    Add request
                </button>
            </div>
        </section>
    </div>
</div>
