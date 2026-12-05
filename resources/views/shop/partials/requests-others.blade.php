{{--
    The other tabs' rows, fetched once by the board's search and dropped into
    the board, where the same x-show filters apply. Expects $others: rows keyed
    by view. A view with no rows renders nothing.
--}}
@php($titles = ['open' => 'In Open', 'ordered' => 'In Ordered', 'aside' => 'In Put aside', 'done' => 'In Done'])
@foreach ($others as $key => $rows)
    @if (count($rows))
        <section class="shop-stack shop-stack--tight" x-show="groupMatches($el)">
            <h2 class="shop-group-title">{{ $titles[$key] ?? $key }}</h2>
            <div class="shop-reqs">
                @foreach ($rows as $row)
                    @include('shop.partials.request-row', ['item' => $row['item'], 'request' => $row['request'], 'image' => $row['image_url'] ?? null])
                @endforeach
            </div>
        </section>
    @endif
@endforeach
