# Order Comparison & Difference Orders

**Status:** ✅ Implemented (comparison July 2026, difference orders September 2026, picked lines and picked differences December 2026)
**Module:** Order Management
**Related Files:** `OrderController::compare()` / `storeDifference()` / `storeSelection()`, `OrderService::differenceItems()` / `selectedItemSpecs()`, `resources/views/orders/compare.blade.php`

---

## Overview

Two orders for the same supplier can be placed side by side to see what one holds that the other
does not. The gap between them can be turned into a new draft order in one click, or individual
lines can be ticked from either order and ordered together as a new draft.

The workflow it exists for is **trimming an oversized order**: generate a large order, generate a
smaller one against a shorter coverage window, compare the two to see what the smaller one does
without, then place that shortfall as a separate order — next week, or with a second supplier run.

---

## Business Problem

Order generation produces a single answer for a single coverage window. In practice a buyer often
wants two: "what would I order for two weeks?" against "what would I order for one?" — then a way
to act on the gap without transcribing dozens of products by hand.

Before this, the comparison could be seen but not used. Acting on it meant reading a table on one
screen and re-keying products into the search-add box on another.

---

## Using It

### Comparing two orders

1. Go to `/orders`.
2. Tick the checkbox on **two** orders (first column of the table).
3. A bar appears at the foot of the page — click **Compare**.

The selection is capped at two and evicts oldest-first, so ticking a third replaces the first.

### The comparison page

`/orders/compare?a=<id>&b=<id>` splits the two sessions into four sections:

| Section | Contents |
|---|---|
| **Only in Order A** | Products A orders that B does not |
| **Only in Order B** | Products B orders that A does not |
| **In both, quantity changed** | Ordered in both at different quantities, with the delta and a flag when the case size differs between sessions |
| **Identical in both orders** | Collapsed by default — noise against the "what changed?" question |

Each row shows the product name, supplier code, a sales sparkline, current stock and the ordered
quantity (in cases where the product is case-ordered). The sparkline also plots the current stock
as a grey point after the last week, on the same scale as the weekly sales, the way the review
page's chart does (`<x-sales-sparkline :stock="...">`; hover reads "n units in stock").

Two warning banners appear when relevant: **different suppliers**, and **different sales history
windows** (each session snapshots its sales history over whatever `sales_history_weeks` was set to
at generation, so the two sets of sparklines can span different periods).

### Ordering the difference

The **Order the difference** card sits directly under the two order summaries and offers both
directions:

```
Order A − Order B                                    37 products
What order #300 orders over and above order #301 — 112 units, €254.80.

Delivery date  [ 2026-08-17 ]
[ Create draft order ]
```

Submitting creates a new draft order session and redirects to it.

### Picking lines from both orders

Every row in the four sections carries a checkbox (hidden when the two orders are for different
suppliers). Ticking lines shows a sticky bar at the foot of the page:

```
3 lines picked — 5 units, €23.82
2 from order #361, 1 from order #353. Each line keeps the quantity of the order it was picked from.
                                   Delivery date [ 2026-11-02 ]  Clear  [ Create draft order from picked lines ]
```

- **Only in A / Only in B** have a header checkbox that picks every line in the panel.
- **In both, quantity changed** shows a checkbox beside each of the two quantities: tick the one
  you want. Ticking a product in one order unticks it in the other, so a product is never ordered twice.
- Where Order A orders **more** than Order B, the Change column offers a third choice,
  **Order the difference** (e.g. 6 in A, 4 in B: 2 units). It is exclusive with the row's two
  quantities, and the column header has *Order all n where A is more*. This is for a normal order
  (B) already placed and a larger Christmas order (A): pick the new products from *Only in Order A*
  and the top-up on the products both hold, into one draft. Rows where B orders more offer no
  difference; swap which order is A to get the other direction.
- **Identical in both orders** picks the line (both orders hold the same quantity).

Submitting creates a draft containing exactly the ticked lines at their ordered quantities
(differences at the case-rounded gap, as the difference card rounds them) and redirects to it. The delivery date defaults to Order A's.

### Christmas sales (opt-in)

The **🎄 Christmas sales** button in the page header (also on the order review page) plots the
last two Christmases on every product's existing sales chart, in time order from the left: the
older Christmas's weeks in amber, a gap, the latest Christmas's weeks in red, a gap, then the
recent weeks the chart already showed (with its stock point still last), all on the same y-scale, so a product that spikes at
Christmas stands out at a glance. Under each product a totals
line reads e.g. `🎄 2024: 8.56 · 2025: 6.66`, or `no sales 2024/2025`. It is off by default, fetched
only when pressed, and the choice is remembered per browser (`localStorage`), so a buyer who wants
it in December keeps it and everyone else never sees it.

- **Weeks, like the existing chart**: each Christmas is the Monday-started weeks that overlap
  10–26 December (three weeks; e.g. the weeks of 8, 15 and 22 Dec 2025). Whole weeks, so a bucket
  compares like for like with the recent weekly points; a part week would read as a dip.
- Data: `GET /orders/{order}/christmas-sales` (`OrderController::christmasSales()`), one call per
  order on the page, served by `App\Services\ChristmasSalesService::weeklyFor()` from
  `sales_daily_summary` (one indexed query per week, six in all). Payload: `years` oldest first,
  each with its week labels, and `products` as `{product_id: {year: [units per week]}}`; products
  with no sales in either year are omitted.
- **Coffee and Kitchen**: `sales_daily_summary` holds till sales to customers only; tickets on the
  Coffee and Kitchen customers are left out of it on import. The order endpoint therefore adds
  `internal: {coffee: {...}, kitchen: {...}}` in the same shape as `products`, read from the till's
  ticket lines by `SalesRepository::getInternalCustomerDailySales()` (one query per year) and
  bucketed into the same weeks by `ChristmasSalesService::internalFor()`. On the review chart each
  becomes a `Christmas <year> · to coffee` / `· to kitchen` line in the department's own colour
  (purple, dashed orange), matching the recent weeks; the totals line reads
  `🎄 2024: 352 + ☕ 78 + 🍳 1 · 2025: 540 + ☕ 195`. The comparison sparklines show the totals text
  only. The F&V endpoint does not send `internal`.
- "Last two Christmases" means the two whose window has already closed: on 2 December 2026 that is
  2024 and 2025; from 27 December 2026 it is 2025 and 2026.
- The window and year count are constants on the service. This is read-only context and separate
  from **Christmas comparison mode**, which changes the suggested quantities
  (see [Christmas Comparison](./christmas-comparison.md)).
- Markup: `<x-christmas-sales-toggle :urls="[...]" />`, charts found as
  `canvas.sales-sparkline[data-product]` (the sparkline component's `product` prop) and any other
  `canvas[data-product-id]` (the review table's `window.productCharts`, the F&V order review), and an empty `<div data-christmas-product="{{ $productId }}" hidden>`
  wherever the totals line should appear. The toggle prepends the Christmas columns, shifting the
  chart's own series (and their per-point style arrays) right by the same count, and adds
  `Christmas <year>` datasets. Switching off trims those columns from the chart *as it is then*
  (not a snapshot from when it was switched on), so stock points moved by a quantity change in
  the meantime survive. The review table's tooltip callback labels those datasets.
- Scale: the review table exposes `window.rescaleProductChart(chart)`, which fits the y axis to
  everything currently plotted. Its quantity handler and the toggle both call it, so adjusting an
  order with the Christmas weeks showing keeps them in scale (before this the handler rescaled
  from the recent sales and stock only, and the Christmas series jumped off the top). The sparkline component's
  `data-sparkline-width` / `data-sparkline-wide-width` say which widths to switch between.
- Chart size: the two *Only in* panels are stacked (not side by side) and use
  `<x-sales-sparkline size="lg">` (256px wide, 416px with Christmas on); elsewhere the default
  small sparkline is 112px, 160px with Christmas on.

#### On the F&V order review

The same button is on the F&V order review (`/fruit-veg/orders`, after *Generate Order*). That page
has no saved order, so its endpoint is `GET /fruit-veg/orders/christmas-sales`
(`FruitVegController::orderChristmasSales()`, `orders.manage`), served by
`ChristmasSalesService::weeklyForCategories(['SUB1','SUB2','SUB3'])`: every fruit and veg product
that sold over those weeks, not only the ones on the page. The payload also carries `details`
(`{product_id: {name, code, category}}`, from `sales_daily_summary` as last sold over a Christmas,
so a product since removed from the till still shows).

- Each row's chart gets the Christmas weeks in front of the period's weeks and the totals line
  under the product code. Pressing a Christmas week opens that week day by day
  (`chart.$christmasWeekStarts`, set by the toggle, gives its Monday).
- Under the three sections a **🎄 Sold at Christmas, not in this sales period** table lists the
  products in the payload with no row on the page, best seller of the latest Christmas first, with
  units per week and a total per year. The page builds it on the toggle's document event
  `christmas-sales:change` (`detail: { on, data }`).
- The toggle skips `borderDash` when it shifts per-point arrays: a dash pattern `[6, 4]` is as long
  as the labels on a two-week chart, which is the usual F&V period.

### Date range sales

Beside the Christmas button, **📅 Date range** opens a small panel (From, To, **Show**, **Clear**)
and plots the weekly sales of any dates picked on the same charts, in teal, with its own totals
line under each product (`📅 3 Jun – 28 Jun 2026: 12 + ☕ 3`, or `no sales …`). It is on all three
pages that have the Christmas button and works with it or alone; with both on, the blocks sit in
time order. Unlike Christmas it is **not remembered**: it lasts for the page view.

- **Whole weeks**: the Monday-started weeks overlapping the dates (3–28 June 2026 plots the weeks
  of 1, 8, 15 and 22 June), at most `SalesRangeService::MAX_WEEKS` (26). The label and totals name
  the dates as picked.
- Data: `GET /orders/{order}/range-sales?from=&to=` (`OrderController::rangeSales()`) and
  `GET /fruit-veg/orders/range-sales?from=&to=` (`FruitVegController::orderRangeSales()`), both
  validated by `SalesRangeRequest` and served by `App\Services\SalesRangeService` from
  `sales_daily_summary` (one query, bucketed into weeks in PHP). Payload:
  `period: {from, to, label, weeks}` and `products` as `{product_id: [units per week]}`; the order
  endpoint adds `internal` (coffee, kitchen) as for Christmas, the F&V one does not.
- Markup: the same component, `<x-christmas-sales-toggle :urls="[...]" :range-urls="[...]" />`.
  Its script treats each Christmas year and the picked range as a *period* (a block of weeks, a
  colour, a way to read a product's values) and plots whichever are on. Every series it adds
  carries `$extraPeriod: true` and `$icon`; the tooltip callbacks on the review table and the F&V
  review test that flag, not the label. `chart.$christmasShift` and `chart.$christmasWeekStarts`
  cover all prepended columns, so pressing a range week on the F&V chart opens that week too.
- The document event `christmas-sales:change` still carries Christmas-only `on` and `data`, plus
  `wide` (true when anything is plotted), which the F&V page uses for its graph column width.
- Not there: an F&V "sold in this range, not on the page" table, and extra sparkline width for
  long ranges (the small comparison sparklines get tight past about ten weeks).

The sales sparkline tooltip is an HTML element outside the canvas (Chart.js `tooltip.external`),
because a tooltip drawn on a 112×32 canvas was cut off.

---

## How the Quantities Are Derived

### The "ordered" predicate

Throughout the comparison, **"ordered" means `final_quantity > 0`**.

A session carries a candidate row for *every* product the supplier stocks, most of them at
quantity zero — session #1 holds 1,504 rows against 353 actual orders. Treating a row's existence
as an order would bury the comparison in noise, and would also make a product look "already
covered" when the other order merely considered it.

The predicate lives in exactly one place, `OrderService::orderedItemsByProduct()`, shared by the
comparison and the difference builder.

### The shortfall

For each product the source order (`from`) orders:

```
shortfall = from.final_quantity − to.final_quantity
```

with `to.final_quantity` treated as 0 when the other order does not order the product at all — so
only-in-A products come across in full. A shortfall below `0.001` produces no line; that is the
same epsilon `compare()` uses to split *changed* from *identical*, and that `OrderItem::wasAdjusted()`
uses.

### Case rounding

Case products round the shortfall **up to whole cases**, as everywhere else in `OrderService`:

```php
$finalCases    = ceil($shortfall / $caseUnits);
$finalQuantity = $finalCases * $caseUnits;
```

This can exceed the raw shortfall. A 25-unit gap on a 12-pack becomes **3 cases (36 units)** —
which is the honest answer, because part of a case cannot be bought. Capping it would write a
non-case-aligned `final_quantity` into a brand-new order and break the invariant every other
write path maintains. The raw figure is preserved in `context_data.derived_from.raw_shortfall`.

Unit products (`case_units = 1`) keep the raw shortfall unrounded, matching the unit branch of
`updateOrderItemQuantity()`.

### When the two orders disagree on case size

`case_units` is a **per-session snapshot** and can drift between generations; units are the source
of truth. So the delta is computed in units and rounded with the **source** order's case size.

Worked example: `from` orders 24 units at 12/case, `to` orders 10 units at 6/case. The gap is 14
units, which against a 12-pack is 2 cases — **24 units**, the whole of the source quantity. For
coarse case sizes a difference order can approach the size of the order it came from. The card's
unit total reflects the rounded figure, so what the button promises is what gets created.

---

## Picked Lines

`OrderController::storeSelection()` receives `a`, `b`, `order_date` and `items[]` (order_item ids).
It loads the items constrained to those two sessions and to `final_quantity > 0`, so an id from any
other order, or a zero-quantity candidate row, fails the count check and is refused with a flash
error. A product present twice (ticked in both orders) is refused server-side as well as prevented
in the UI. Different suppliers are refused as for a difference.

`OrderService::selectedItemSpecs()` copies each line at its stored `final_quantity` / `final_cases`
without re-rounding (a stored line is already case-aligned), through the same `copiedItemSpec()`
that the difference builder uses, so the inherited fields below apply to both kinds of order.
Provenance per row is `derived_from: {type: "order_selection", order_session_id, order_item_id}`.
Order A lends the session its `coverage_days` and `sales_history_weeks`; the `notes` string records
how many lines came from each order.

**Differences as picks.** The form also posts `differences[]`: order_item ids whose line is ordered
at what it holds over the other order's line for the same product. Each goes through
`OrderService::differenceSpec()`, the per-line half of `differenceItemsFor()`, so the rounding and
the `order_difference` provenance are identical to the difference card's. `items` is
`required_without:differences`. A product in both lists, or a difference the other order already
covers, is refused. The page only offers A over B (`compare()` puts the spec on each changed row
as `difference`; the Alpine key is `d<Order A item id>`), but the server accepts either direction.

Both builders create the session through one private `createOrderFromSpecs()`.

---

## What the New Order Inherits

### Session

| Field | Value |
|---|---|
| `user_id` | The person clicking, not the source order's creator |
| `supplier_id`, `sales_history_weeks` | Copied from the source order |
| `order_date` | Set on the form (see below) |
| `coverage_days` | Copied |
| `coverage_ends_on` | **Re-anchored** to the new delivery date, as `duplicate()` does — the source order's window may already have closed |
| `coverage_overrides` | **Dropped** — per-category override dates are anchored to the source order's delivery date and are stale against the new one |
| `christmas_comparison_enabled` | **Forced false** — `show()` diverts to the Christmas review whenever it is set, and that page frames items against a Christmas window, the wrong lens for a shortfall order |
| `status` | `draft` |
| `notes` | Provenance string, rendered in the order header |

**The delivery date is set on the form** because `OrderController::update()` accepts only `notes` —
an order's date cannot be changed after creation. The field defaults to the source order's date.

### Items

Metadata is **copied, not recalculated**:

| Field | Value |
|---|---|
| `product_id`, `unit_cost`, `case_units`, `review_priority` | Copied from the source item |
| `context_data` | Copied verbatim, plus a `derived_from` key |
| `final_quantity` / `final_cases` | The rounded shortfall |
| `suggested_quantity` / `suggested_cases` | Equal to the final values, so rows do not read as already adjusted |
| `auto_approved` | **`false`** — nobody has approved the new quantity |
| `added_via_search` | **`false`** — these rows are the order's own content, not ad-hoc search additions |
| `adjustment_reason` | `null` |

Copying `context_data` is the cheapest correct option: it carries `case_units` / `is_case_product`
(which drive the case/unit split in the review table), `weekly_sales` (the sparklines),
`current_stock`, `avg_weekly_sales` and `supplier_code` (Udea pallet volumes). The values are a
snapshot from when the source order was generated — which is exactly the provenance wanted, since
that is what the buyer was looking at when the shortfall arose.

Provenance added per row:

```json
"derived_from": {
    "type": "order_difference",
    "from_quantity": 24.0,
    "to_quantity": 10.0,
    "raw_shortfall": 14.0
}
```

---

## Guards

| Condition | Behaviour |
|---|---|
| Different suppliers | The card renders an explanation instead of the forms, and the POST is refused server-side. An `OrderSession` belongs to exactly one supplier, so a cross-supplier difference has no valid `supplier_id`. |
| No shortfall in that direction | That side of the card says so instead of offering a button; a direct POST is refused with a flash error. |
| Same order on both sides | Rejected by validation (`different:to`). |
| Not signed in | Redirected to login — orders routes carry the bare `auth` middleware. |

Neither order needs to be editable: differencing a completed order is legitimate and reads nothing
mutable.

---

## Technical Notes

### Preview and write share one code path

`compare()` calls `OrderService::differenceItemsFor()` for both directions and passes the counts to
the view. Deriving them instead from the already-computed *Only in A* / *changed* collections would
be free, but would give the **raw** unit delta while the create action writes **case-rounded**
quantities — the button would promise 112 units and the resulting order would show 120. Running
both through the same code keeps them honest.

The two extra calls are pure in-memory work over collections `compare()` has already eager-loaded;
they add no queries.

### The write path avoids the POS connection

`storeDifference()` loads its sessions with the items relation constrained to
`final_quantity > 0` (using the existing index on that column) and does **not** eager-load
`items.product` the way `compare()` must. Sessions run to 1,500+ rows each carrying a multi-KB
`context_data` blob, and nothing in the write path needs product data.

The whole write is wrapped in `DB::transaction()`.

### `total_items` reads differently

`OrderSession::updateTotals()` sets `total_items = items()->count()`, which on a generated order
counts every zero-quantity candidate row. A difference order contains **only** real lines, so its
Items column on `/orders` shows the true product count — it will look strikingly smaller than its
neighbours (e.g. 37 against 1,400). This is correct, not a bug.

### Eligibility filters are bypassed — deliberately

Generation only considers products that have a supplier link, a stocking record, and sales in the
last six months. Copying rows sidesteps all three, so a difference order can contain a product a
fresh generation would now exclude. That is the intent: it re-orders what the source order actually
ordered.

---

## Known Limitations

- **Regenerating a difference order destroys the difference.** Touching the category coverage
  controls calls `OrderService::regenerateOrderSession()`, which deletes all items and rebuilds from
  live suggestions. Nothing in the schema marks an order as derived, so this cannot be blocked
  without a migration; the `notes` string warns about it. If it becomes a real problem the fix is a
  `created_from` column and an early return in `regenerateOrderSession()`.
- **The delivery date cannot be changed afterwards** — `update()` accepts only `notes`. Hence the
  date field on the form.
- **`old('order_date')` repopulates both cards** after a validation failure, since both forms use
  the same field name. Harmless — only one form submits.

---

## Testing

| File | Covers |
|---|---|
| `tests/Unit/OrderDifferenceTest.php` | The arithmetic, against unsaved models — no database, no POS scaffolding. Full-quantity carryover, shortfall, equal/greater coverage, the epsilon, case rounding, the deliberate overshoot, disagreeing case sizes, missing case size, unadjusted/unapproved flags, context provenance. |
| `tests/Feature/OrderDifferenceCreationTest.php` | The HTTP round-trip: field mapping, re-anchored coverage, zero-quantity rows ignored on both sides, and all four guards. |
| `tests/Feature/OrderSelectionCreationTest.php` | Picked lines: quantities copied from whichever order each line came from, provenance, lines picked as the difference (unit and case-rounded, alone or mixed with copied lines), and the guards (foreign line, zero-quantity row, product picked twice or as both line and difference, difference already covered, different suppliers, empty pick, guest). |
| `tests/Feature/OrderChristmasSalesTest.php` | Christmas sales: which two years count on either side of 26 December, window-edge days summed per product per year, products off the order and empty results, guests. |

The unit test runs against unsaved models deliberately rather than merely for convenience: the
`decimal:3` / `decimal:2` casts return **strings** on an unsaved model exactly as they do on a
persisted one, so the string-vs-float hazard is exercised for real.

The feature test does **not** follow the redirect — rendering `orders.show` would pull in the
`PRODUCTS` table and the whole supplier eager-load chain on the POS connection.

---

## Related Features

- [Order Generation](./order-generation.md) — how the orders being compared are produced
- [Christmas Comparison](./christmas-comparison.md) — a different kind of comparison, against historical seasonal sales

---

## Changelog

- **2026-12-08** — *Order the difference* on changed rows where Order A orders more, pickable
  alongside lines from either order, with a pick-all in the column header.
- **2026-12-02** — Pick lines from both orders: checkboxes on every row, A-or-B choice on changed
  rows, sticky bar creating a draft from the picked lines. Sparkline peaks no longer clipped
  (canvas padding, monotone curve) and the hover tooltip moved out of the canvas. Opt-in
  **Christmas sales**: the last two Christmases' weeks plotted to the left of the recent weeks on
  every chart, here and on the order review page. *Only in* panels stacked with larger charts that also plot the current stock.
- **2026-09-09** — Difference orders: both directions, case-aware rounding, copied item metadata,
  supplier and empty-difference guards. Flash messages and `notes` now render on the orders pages
  (neither did before, so redirect messages here — and `duplicate()`'s — arrived silently).
- **2026-07-15** — Order comparison page: four-way split, sparklines, supplier and sales-window
  warnings, selection UI on `/orders`.
