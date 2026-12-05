# Christmas Orders

## Overview

Customer orders taken ahead for Christmas and collected on a set day: fruit, veg and cheese (hampers are planned on the same order record). Replaces the yearly spreadsheet, where an order's contents were free text and nobody could see a total per item.

An order is a customer request of type `christmas`. It is kept off the everyday requests board and has its own screens under `/customer-requests/christmas`:

| Screen | URL | What it is for |
|---|---|---|
| Orders | `/customer-requests/christmas` | Open orders by collection day and slot, with payment and packing state; **Packed** / **Collected** per order. `?show=collected` lists those finished in the last 30 days |
| New / edit order | `…/create`, `…/{order}/edit` | The order form |
| Packing sheet | `…/{order}` | One order by section with tick boxes; prints |
| Totals | `…/totals`, `?day=YYYY-MM-DD` | Every open order added up per item; typed lines to match; prints |
| Favourites | `…/favourites` | The short list shown first on the form (managers and admins) |

All need `customer-requests.manage`; the route names are `customer-requests.christmas.*`, so PIN sessions reach them through the existing `customer-requests.*` allow-list entry. The requests board shows a **Christmas orders** button (with the open count) while there are open orders, and throughout November and December.

## Taking an order

- **Customer block**: name, phone, contact method, collection day (required), collection time (Any time / AM / PM / a typed time) and payment (Not paid / Paid cash / Paid card). No prices are calculated.
- **Items**: tabs for Veg, Fruit and Cheese. Each lists the favourites first, then every other product of that section on the till screen, with a quantity box and a unit beside it. Typing a quantity puts the item on the order; Enter moves to the next quantity box.
- **Units**: each, kg, bag, bunch, € worth. The unit starts as the favourite's default; for a till product, kg unless its F&V label unit is "each"; cheese is always kg (the till's `ISSCALE` flag is off for every cheese, so it is not used). The unit can still be changed per line, for example to € worth.
- **Search**: filters all three sections as you type. When nothing listed matches it searches the whole shop (`GET /api/products/search`); a product picked there that is not veg, fruit or cheese goes under an **Other** tab.
- **Add as typed**: adds the search text as a line with no product. It is saved as typed and matched to the exact item later, on the Totals screen.
- **On this order**: the lines so far, each with a note ("small ones") and a **+** that adds a second line of the same item (another unit, or another size of piece).

## Pictures

Every product row carries its picture: on the form's list and order summary, the shop-wide search results, the totals and the packing sheet (left off the printed sheets). URLs come from `App\Services\Shop\ProductImageUrls::byCode()` in one batched lookup per page: the till photo as the Shop's cached 112 px thumbnail (`shop.product-photo`), else the supplier's picture, else a placeholder. A favourite or typed line with no product shows the placeholder until it is linked.

## Totals and matching

`ChristmasOrderService::totals()` adds up the open orders' lines (pending and packed) per item:

- A line linked to a product groups by `product_code`; a typed line groups by its text (lower-cased, punctuation dropped) under **To match**.
- Quantities are summed per unit and never converted: `3 kg + 6 bags`. The part already packed is shown beside it.
- Each total lists who it is for, with their collection day, slot and note, linking to the order.

**Match** on a typed item opens the product search, started on the typed text. Picking a product links the line and, by default, every other open line typed the same way and an unlinked favourite of that name. The typed text stays in `description`, so the packing sheet can say *Asked for as "…"*.

## Favourites

`christmas_order_favourites`: `section`, `name`, `default_unit`, `position` and an optional `product_code`. The migration seeds a starter list from the 2025 orders, none linked.

- A favourite with a `product_code` replaces that till product's own row on the form.
- An unlinked favourite whose name is exactly a till product's name in that section ("Broccoli") is treated as that product on the form, without anything being saved.
- Any other unlinked favourite makes typed lines, which gather under **To match** until the favourite is linked on the Favourites screen or a line is matched with "every line typed the same way".

## Data model

Migration `2026_12_05_000002_add_christmas_orders`:

- `customer_requests.type` (`general` default, `christmas`), `collection_slot`, `payment_status` (`unpaid`, `cash`, `card`). `wanted_on` is the collection day.
- `customer_request_items.section` (`veg`, `fruit`, `cheese`, `other`); `unit` also takes `kg`, `bag`, `bunch`, `eur` (`unit` reads as "each").
- `christmas_order_favourites`.

Line statuses are the everyday request's, used as **pending** (to pack) → **put_aside** (packed) → **collected**. `CustomerRequest::packingState()` reads an order's state from its lines: `new`, `part`, `packed`, `collected`, `cancelled`.

## Code

- `App\Services\ChristmasOrderService`: `catalogue()` (the form's rows), `ordersByDay()`, `totals()`, `matchLine()`, `setStage()` (moves every line along the allowed transitions, so each step is logged), `saveFavourites()`. `CATEGORY_SECTIONS` maps POS categories to sections: `SUB2`, `SUB3` veg, `SUB1` fruit, `032` cheese.
- Creating and updating go through `CustomerRequestService::create()` / `update()`; every status write through `changeItemStatus()`.
- `App\Http\Controllers\ChristmasOrderController`, `App\Http\Requests\ChristmasOrderRequest`.
- `TillProductBrowser::productsInCategories()`: till-visible products of several categories with named columns only (never `PRODUCTS.*`, which reads the `IMAGE` blob).
- Views in `resources/views/shop/christmas/`; Alpine in `resources/js/shop/christmas-order.js`, `christmas-totals.js`, `christmas-favourites.js`; styles under "Christmas orders" in the app additions of `resources/css/shop.css`, including the print rules (a `<main>` with `shop-print`).

## Kept apart from everyday requests

- `CustomerRequest::scopeGeneral()` is applied to the board, its counts and the dashboard counts in `CustomerRequestService`.
- `CustomerRequestItem::scopeAwaitingArrival()` only returns lines of general requests, so Receiving never flags or stamps a Christmas line.
- `customer-requests.show` and `.edit` redirect a Christmas order to its own screens; the Christmas screens 404 for a general request.
- The everyday request form still accepts only `unit` and `case`.

## Testing

`tests/Feature/Shop/ChristmasOrdersTest.php` (17 tests): saving linked and typed lines, validation, the form's list and default units, totals per product and unit and per day, matching, pack / collect / undo, editing, isolation from the board, counts and Receiving, the favourites permission.

## Limitations

- No prices or order values.
- Totals do not convert between units (a bag has no set weight).
- Hampers are not built yet; the `section` column and the order record are ready for them.
