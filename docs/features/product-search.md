# Product Search (`x-product-search`)

One Blade component, backed by one JSON endpoint, for every page that needs to find a
product. It replaces the per-page typeaheads that each had their own controller method
and JSON shape.

| Piece | Location |
|---|---|
| Component | `resources/views/components/product-search.blade.php` |
| Endpoint | `GET /api/products/search` → `App\Http\Controllers\Api\ProductSearchController` (auth) |
| Service | `App\Services\ProductSearch\ProductSearchService` (+ `ProductSearchCriteria`, `ProductSearchVocabulary`) |
| Test page | `/products/search-test` (both modes, debug panel with `took_ms`) |
| Tests | `tests/Feature/ProductSearchApiTest.php`, `tests/Unit/ProductSearchVocabularyTest.php`, `tests/Concerns/CreatesProductSearchPosTables.php` |
| First consumer | `/products` (`ProductController@index`, `resources/views/products/index.blade.php`) |

## Using the component

```blade
{{-- Picker: choose one product, the page reacts --}}
<div x-data="{ product: null }" x-on:product-search:selected="product = $event.detail">
    <x-product-search mode="picker" name="product_id" placeholder="Scan or type a product…" />
    <p x-text="product ? product.name : ''"></p>
</div>

{{-- List: full results table with your own actions per row --}}
<x-product-search mode="list" :initial="$initial" :camera="true">
    <x-slot:row-actions>
        <a :href="product.edit_url">Edit</a>
    </x-slot:row-actions>
</x-product-search>
```

### Props

| Prop | Default | Notes |
|---|---|---|
| `mode` | `picker` | `picker` (dropdown) or `list` (results table with pagination) |
| `url` | `route('api.products.search')` | Override only to point at a compatible endpoint |
| `stocked` | `true` | Initial state of the stocked filter |
| `show-stocked-toggle` | `true` | Renders the "Include unstocked" checkbox |
| `show-till` | `false` | Picker: marks each row "on till" / "not on till" (sends `with_till=1`) |
| `supplier-id`, `category-id` | `null` | Hidden fixed filters sent with every request |
| `exclude-ids` | `[]` | Product IDs never returned (e.g. already on an order) |
| `per-page` | 10 picker / 20 list | Max 50 |
| `placeholder` | generic text | |
| `min-length` | `1` | Characters before a picker search runs |
| `debounce` | `250` | ms after the last keystroke |
| `autofocus` | `false` | |
| `camera` | `false` | Adds the camera button and pushes `resources/js/barcode-scanner.js` once |
| `initial` | `null` | List mode: a server-rendered first response (`ProductSearchService::search()` array) so the first paint needs no fetch |
| `sync-url` | `true` | List mode: mirror `q`, `stocked=0`, `page` into the address bar with `history.replaceState` |
| `name` | `null` | Picker: name of a hidden input that receives the selected product ID |

### Slots

- `row-actions` (list mode) — rendered inside the `x-for` template, so Alpine expressions on `product` work (`:href="product.edit_url"`, `x-on:click="doThing(product.id)"`). Nested `x-data` inside the slot can read `product` too.
- `empty` — text for the "No products found" state.

### Thumbnails and the hover preview

Each result row renders `resources/views/components/product-search/thumb.blade.php`
(`@include`d, because it reads `product` from the Alpine `x-for` scope rather than
taking a prop). It shows the 40 px thumbnail from `image_url`, falls back to a grey
placeholder icon when there is no image or the CDN URL 404s, and on hover shows a
256 px preview with the product name — the same idea as the `x-product-image`
component's hover mode used on `/delivery-legacy/match`, which the Alpine-rendered
search rows cannot use.

- The preview is `x-teleport`ed to `<body>` at `z-[99999]`, so table overflow, the
  picker dropdown and the customer-requests modal cannot clip it.
- It opens below the thumbnail and flips above when there is not enough room, and is
  clamped to the viewport horizontally.
- **List mode** also supports click/tap, which pins a centred overlay with a backdrop
  and a close button (Escape closes it) — touch screens have no hover.
- **Picker mode is hover-only**: the row itself is the select button, so a tap must
  still select the product rather than open a preview.
- A thumbnail whose image fails to load shows the placeholder and no preview.

The preview uses the same `image_url` as the thumbnail, scaled up. For Udea that is the
Ekoplaza `/small/` CDN image, which is larger than 40 px but not full resolution.

> Blade compiles component tags **before** it strips comments, so never write a literal
> `x-…` component tag inside a comment in these files — it renders for real. (This cost
> a broken `/products` page once.)

### Events (bubble from the component root)

| Event | `detail` | When |
|---|---|---|
| `product-search:selected` | the product item (see JSON below) | picker row chosen (click, Enter, scanner) |
| `product-search:cleared` | — | the × button / Escape cleared the input |
| `product-search:results` | `{ data, meta, url }` | every successful search (both modes) |

### Keyboard / scanner behaviour

- ↑ / ↓ move the highlight, Enter selects, Escape closes (picker) or clears (list).
- Enter with no dropdown open runs the search immediately and, in picker mode, commits the
  top match. A USB barcode scanner sends the code followed by Enter, so a scan selects the
  product in one go.
- The camera button opens a modal driven by `window.BarcodeScanner`; a decoded barcode is
  put in the input and searched (picker mode also selects the top match). GS1 `01` AIs are
  unwrapped to the GTIN-14.
- Responses are guarded by a request counter: a slow earlier response never overwrites a
  newer one.

## Endpoint

`GET /api/products/search` (inside the `auth` group; unauthenticated JSON requests get 401).

| Param | Type | Default |
|---|---|---|
| `q` | string ≤100 | `""` (browse listing ordered by name) |
| `stocked` | `0/1/true/false` | `1` |
| `with_till` | `0/1/true/false` | `0`; when on, each item's `on_till` is true/false (is a till button, `PRODUCTS_CAT`) instead of `null`; one extra POS query |
| `or_till` | `0/1/true/false` | `0`; with `stocked` on, also returns till buttons (`PRODUCTS_CAT`) that have no `stocking` row, lists till buttons first, and fills `on_till` and a true `is_stocked`. Much of the fruit and veg is on the till but not marked as stocked. Uses two plucked lists (`stocking` barcodes, till product IDs) in `WHERE IN`; a `LEFT JOIN stocking` took 9 s on a one-letter search. Used by the Christmas order and hamper form |
| `with_incoming` | `0/1/true/false` | `0`; when on, each item's `incoming` holds what is on delivery dockets not yet received (see below), or `null` when nothing is due; one extra query on the app database |
| `supplier_id`, `category_id` | string | — |
| `exclude` | comma-separated product IDs (≤200) | — |
| `page` | int ≥1 | 1 |
| `per_page` | int 1–50 | 20 |

Response (this shape is canonical; do not add per-page variants):

```json
{
  "data": [
    {
      "id": "98f8a46e-…", "code": "8721325594341", "reference": "8721325594341",
      "name": "Chocolatemakers forest fruit milk chocolate 100 gram", "display": null,
      "category_id": "…", "category_name": "Chocolate",
      "price_sell": 5.08, "price_with_vat": 6.25, "vat_rate": 0.23, "vat_label": "23.0%",
      "vat_badge_class": "bg-red-100 text-red-800 dark:bg-red-800 dark:text-red-100",
      "stock_units": 7, "stock_location": null, "has_stock_record": true,
      "is_stocked": true, "is_service": false, "on_till": null, "incoming": null, "has_image": false,
      "image_url": "https://cdn.ekoplaza.nl/ekoplaza/producten/small/8721325594341.jpg",
      "supplier": { "id": "5", "name": "Udea", "code": "6001397", "website_url": "https://www.udea.nl/search/?qry=6001397" },
      "case_units": 6,
      "edit_url": "/products/98f8a46e-…/edit", "match_rank": 3
    }
  ],
  "meta": {
    "query": "chocolatemakers fruit", "corrected_query": null,
    "total": 1, "page": 1, "per_page": 20, "last_page": 1,
    "stocked": true, "took_ms": 44.6
  }
}
```

`supplier` is `null` without a `supplier_link` row. `case_units` is the supplier case size
(`supplier_link.CaseUnits`), `null` when there is no link or the size is unknown or 1 (sold singly). `image_url` is the POS blob route when
the product has an image, else the supplier CDN URL (Udea by barcode; Independent by supplier
code via `supplier_image_cache`, template URL when uncached), else `null`. `match_rank` is
`null` for the browse listing.

## Matching and ranking

1. **Tokenising** — the query is lower-cased, split on whitespace, stripped to
   `[a-z0-9%.-]`, de-duplicated, max 6 tokens. Every token must match (`AND`).
   `%`, `_` and `!` are escaped (`ESCAPE '!'`, which works on MySQL and SQLite). There is no
   separate "barcode mode": a full barcode is simply a long digit token.
2. **Token classification** — an all-digit token of **4+ characters** is a code fragment and
   matches `CODE`, `REFERENCE` (`LIKE '%t%'`) and the barcodes whose
   `supplier_link.SupplierCode` contains it — **never `NAME`**. Only 80 of 10,649 product
   names contain a 4-digit run, so matching those against names ("Vitamin D3 1000iu") buried
   the real barcode hits. Shorter tokens, including 3-digit ones like `100` or `500` that are
   usually sizes, also match `NAME`. The supplier-code lookup runs for tokens of 3+ chars and
   is skipped when a token matches 500 or more links (too generic).
3. **Ranking** (`match_rank`, then `NAME`), lower is better:

   | Tier | Matches |
   |---|---|
   | 0 | `CODE` or `REFERENCE` equals the whole query |
   | 1 | code, reference **or supplier code ends with** a **4+ digit** token |
   | 2 | `NAME` starts with the phrase |
   | 3 | `NAME` contains the phrase |
   | 4 | every token starts a word in `NAME` |
   | 5 | code, reference or supplier code ends with a **3-digit** token |
   | 6 | anything else |

   Tiers 1 and 5 are what make "type the last few digits of the barcode" work: `4341` puts the
   codes *ending* in those digits above the ones that merely contain them, and an exact supplier
   code such as `6001397` ranks straight after an exact barcode. Each tier is OR-ed across the
   qualifying tokens.

   **The suffix rule is split at 4 digits on purpose.** A 4+ digit run is only ever a barcode
   fragment, so it outranks the name tiers. A 3-digit run is usually a size — and on 10,649
   products, 7–17 unrelated 13-digit barcodes happen to end in `100`, `250` or `500` — so those
   coincidences sit *below* the name matches. This needs no "is it a size?" guess: when nothing
   is named after the digits (`341`, where no product name contains those characters) the name
   tiers are empty and the suffix matches surface at the top anyway.

   **`match_rank` values above 0 changed on 2026-09-19** when the suffix tiers were added
   (old 1–4 are now 2–5, and 5/6 are new). Nothing outside the tests reads specific values.
4. **Typo fallback** — if the tokenised search returns nothing, each token is corrected by
   `ProductSearchVocabulary::correct()` and the search reruns once; `meta.corrected_query`
   carries the corrected string and the UI shows "Showing results for …". All-digit tokens are
   never corrected, so a mistyped digit simply returns nothing.

### Typo-correction rules (`ProductSearchVocabulary`)

- Vocabulary = every distinct word (≥3 chars, `[a-z0-9]`) across all `PRODUCTS.NAME`, with
  frequencies; built from one `pluck('NAME')` and cached for an hour under
  `product-search:vocab`. `ProductController@store` / `@update` call `forget()`.
- Tokens shorter than 4 chars or all digits are never corrected.
- A token that is a substring of any vocabulary word is a partial word, not a typo → no correction.
- Candidates must be within ±2 chars in length. Accepted distance: ≤1 for 4–6 char tokens,
  ≤2 for longer; an adjacent transposition (`friut`→`fruit`) counts as 1. Ties go to the
  more frequent word.

## Performance rules (measured on the live POS DB — read before touching the query)

`PRODUCTS.CODE` (`utf8_general_ci`) and `stocking.Barcode` / `supplier_link.Barcode`
(`latin1_swedish_ci`) have different collations, so a correlated comparison between them
cannot use an index. See the
[known-issues entry](../development/known-issues.md#pos-collation-mismatch-never-where-exists-against-stocking--supplier_link)
for the timing table (JOIN 30–40 ms vs `WHERE EXISTS` 20 s).

- Stocked filter is `join('stocking', 'stocking.Barcode', '=', 'PRODUCTS.CODE')`. Never `Product::stocked()`.
- Supplier filter and supplier-code matching pre-pluck barcodes from `supplier_link` and use `whereIn`.
- `supplier_link`, `suppliers`, `STOCKCURRENT`, `TAXES`, `CATEGORIES` are eager-loaded on the
  page of ≤50 results only, never joined into the main query.
- Explicit `select()` list plus a `CASE` expression for `has_image`; never `PRODUCTS.*` (the
  `IMAGE` mediumblob would be read for every row).
- The page is fetched before the `COUNT(*)`; when page 1 comes back short the total is
  already known and the count (~30 ms) is skipped.
- Image URLs are resolved in one batch per page (`supplier_image_cache` `whereIn`), never
  per row, and `resolveAndCacheImageUrl()` is never called from a search.

Typical server times: exact/barcode 35–50 ms, multi-word 45–95 ms, typo path 80–100 ms,
single character "a" ~130 ms, browse listing ~70 ms.

## Migrating a page to `x-product-search`

Eight pages still have their own typeaheads (customer requests migrated). For each:

1. Replace the page's search input + dropdown markup with `<x-product-search mode="picker" …>`.
2. Listen for `product-search:selected` on a parent element and map `$event.detail` (the
   JSON item above) onto whatever the page did with its old row (`code`, `name`, `price_sell`,
   `price_with_vat`, `supplier`, `stock_units` are all there).
3. Pass fixed filters as props (`:stocked="false"`, `:supplier-id`, `:exclude-ids`) instead
   of building a query string.
4. Delete the page's controller search method and route once nothing else calls it, and
   drop its `@push('scripts')` search code.
5. Check the picker still works with a barcode scanner (Enter commits the top match).

Call sites (view → current endpoint):

| View | Current endpoint |
|---|---|
| `resources/views/orders/partials/review-table.blade.php` | `orders.product-search` (`OrderController@searchProducts`) |
| `resources/views/customer-invoices/create.blade.php` | customer-invoice product search |
| `resources/views/kitchen/create.blade.php` | `kitchen.api.products.search` (`KitchenController@searchProducts`) |
| `resources/views/kitchen/edit.blade.php` | `kitchen.api.products.search` |
| kitchen ingredient profiles | `kitchen.api.profiles.products.search` (`KitchenIngredientProfileController@searchProducts`) |
| `resources/views/kds/products.blade.php` | `kds.products.search` (`KdsProductController@searchPos`) |
| fruit-veg manage / quick search | `fruit-veg.search`, `fruit-veg.quick-search` (`FruitVegController`) |
| `resources/views/fruit-veg/waste.blade.php` | `fruit-veg.waste.search` (`WasteController@search`) |

Out of scope until those migrations: `Product::scopeSearch()`, `Product::scopeStocked()` and
`ProductRepository::searchProducts()` stay as they are because those pages still call them.

## Reusing the picture resolver

`ProductSearchService::imageUrlsByCode(array $codes): array` returns `CODE => url`
for a batch of product codes, resolved by exactly the rules the search API uses —
POS photo (`products.image`) first, supplier CDN second, `null` if neither. A code
that matches no product is absent from the result; an empty list runs no query.

A second argument, `?callable $posPhotoUrl`, replaces the URL used for a product whose picture is the till's own photo; supplier resolution is unchanged and callers that pass nothing get exactly what they got before. The public customer-requests board uses it to point at its own guest-readable thumbnail route.

It exists so a page that already holds product codes — a customer request's lines,
an order, a delivery — shows the same picture the staff member saw when they picked
the product, without a second implementation of the rules. It never selects
`PRODUCTS.IMAGE` (a mediumblob); presence is a computed `has_image` column shared
with the search query.

## Incoming stock (`with_incoming=1`)

Used by Shop > Find product (`/shop/find`) to show a `+24 due in` pill and an
**Incoming** fact beside the till stock. `IncomingStockService::forProducts()`
fills it for the page of results:

```json
"incoming": {
  "units": 18,
  "dockets": [
    { "id": 181, "delivery_number": "DEL-…", "delivery_date": "2026-12-15", "expected_date": "2026-12-21", "supplier": "Udea", "units": 12 },
    { "id": 183, "delivery_number": "DEL-…", "delivery_date": "2026-12-18", "expected_date": null, "supplier": "Udea", "units": 6 }
  ]
}
```

- **Arrival day** (`deliveries.expected_date`, 2026-12-19): the day the goods
  are due in the shop, typed as **Arriving on** on the PDF and CSV upload forms
  and editable on the docket page (`POST /deliveries/{delivery}/expected-date`).
  The upload form fills in next Monday for Udea (suppliers in
  `suppliers.external_links.udea.supplier_ids`) until the user types a date;
  other suppliers start empty. `delivery_date` stays the docket's own date.
  Find product quotes the earliest arrival day (`+24 due Mon, 21 Dec`), and
  falls back to the docket date when no docket has one.
- **Which dockets count**: any supplier's docket on `/deliveries` with status
  `draft` or `receiving` and an arrival day (else docket date) within the last
  `config('deliveries.incoming_window_days')` days (10; `.env`
  `DELIVERIES_INCOMING_WINDOW_DAYS`). Receiving's Complete sets the docket
  `completed`, which takes it off. The window is there because a docket that is
  never completed through Receiving stays `draft` for ever.
- **Quantity**: per line, what the supplier says it sent
  (`invoice_delivered_quantity`, or `total_weight` on a weighed line) less
  anything already received. The same figure `ReceivingService` sends to
  Receiving, so a line the supplier was out of counts as nothing. It is not the
  ordered quantity that order generation's "Include in Orders" uses.
- **Limits**: till stock only changes when Receiving presses Complete, so a
  delivery being scanned still shows in full as incoming. A docket received in
  a scan session it was never sent to shows for up to the window. Lines with no
  matched product cannot show. Dynamis lines are counted in boxes, not till
  units.

