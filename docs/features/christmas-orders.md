# Christmas Orders

## Overview

Customer orders taken ahead for Christmas and collected on a set day: fruit, veg, cheese and hampers. Replaces the yearly spreadsheet, where an order's contents were free text and nobody could see a total per item.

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
- **Search**: filters all three sections as you type and, at the same time, searches the whole shop (`GET /api/products/search`, 50 per page), listing the hits under **Elsewhere in the shop**. The search sends `or_till=1`, so a till button that is not marked as stocked (much of the fruit and veg) is found too; till buttons come first and carry an **On till** pill. A product picked there that is not veg, fruit or cheese goes under the **Other** tab, by the item. The tab is always shown, so staff can see that crackers, wine or anything else on the till can go on the order. While a listed row matches, shop-wide hits from the veg, fruit and cheese categories are left out (`elsewhere` in `christmas-order.js`): they are varieties that are not on the till screen and would bury the other products.
- **Add as typed**: adds the search text as a line with no product. It is saved as typed and matched to the exact item later, on the Totals screen.
- **On this order**: the lines so far, each with a note ("small ones") and a **+** that adds a second line of the same item (another unit, or another size of piece).

## Pictures

Every product row carries its picture: on the form's list and order summary, the shop-wide search results, the totals and the packing sheet (left off the printed sheets). URLs come from `App\Services\Shop\ProductImageUrls::byCode()` in one batched lookup per page: the till photo as the Shop's cached 112 px thumbnail (`shop.product-photo`), else the supplier's picture, else a placeholder. A favourite or typed line with no product shows the placeholder until it is linked.

## Hamper orders

A hamper order is a Christmas order with `hamper_count` set (`CustomerRequest::isHamperOrder()`); migration `2026_12_05_000003`. It is taken on its own form (`/customer-requests/christmas/hampers/create`, the same `form.blade.php` with `$hamper = true`) and then lives in the same list, packing sheet and stages as any other Christmas order.

- **Header**: the same customer, collection and payment fields, plus how many hampers, the budget for each (`hamper_budget`, optional) and "What the customer wants" (the order's `notes`). A note alone is enough to save the order.
- **Contents** are per hamper. The form lists cheese (favourites first, by kg); the search looks through the whole shop as on the order form, and anything that is not cheese is added under "Other products" by the item. Typed lines work as elsewhere.
- **Prices**: rows and search results show the till price, VAT included. The form adds the contents up against the budget ("Left to fill" / "Over budget by") in `christmas-order.js`. On save `ChristmasOrderService::hamperLines()` reads each line's price from the till again and stores it in `customer_request_items.unit_price`; nothing posted by the form is trusted for price. A line by "€ worth" counts as its amount; a typed line (an item that is not on the till) has a **Price each** box on the hamper form: the one price the form posts (`items.*.unit_price`), kept only for a line with no product code. With a price it counts in the total and goes on the till ticket as a typed-in line; without one it is left out of the total, with a notice saying so.
- **The hamper line**: the service keeps one line with `section = hamper`, quantity = number of hampers, so an order with no contents can still be marked Packed and Collected. The form never posts or shows it (the request refuses `section=hamper`), and it keeps its id across edits.
- **Totals**: a hamper order's content lines are multiplied by the number of hampers; the hamper line itself is left out.
- **Photo**: on the order's page, "Take a photo" (opens the camera on a phone or tablet) or "Choose a picture". `storeHamperPhoto()` turns it upright from EXIF, shrinks it to 1600 px and saves it as a JPEG under `storage/app/private/christmas-hampers/` (local disk, so it is in the nightly backup); a new photo replaces the old file. Served through `customer-requests.christmas.photo`, behind the same permission as the order.
- **Hamper photos** (`/customer-requests/christmas/hampers`): every photographed hamper, newest first and across years, with the customer, budget, contents value and note, linking to the order.

- **Till**: with `TILL_PINS_ENABLED` on, the order's page has a Till card that sends the order to the till's pinned tickets, and marks it paid once the ticket is cashed out. See [Till Pinned Tickets](./till-pinned-tickets.md).

## Scanning with a phone's camera

The form's search box has a camera button on touch devices (`shop-touch-only`). `resources/js/shop/camera-scan.js` is the camera half of the Shop scan field as a mixin (start, freeze on the frame read, resume): the form cannot use `<x-shop.scan-input>`, which keeps its own field focused and catches every keystroke. Each code goes to the form's `onScan()`: a product already listed gets a quantity of 1, or one more if it is sold by the item; anything else is looked up through the product search and added. Nothing is focused, so the keyboard stays down. The camera needs HTTPS, as on every Shop scan screen.

## Several hampers for one customer

`hamper_count` means that many hampers **of the same kind**. Hampers that differ, or that are collected or paid for apart, are each their own hamper order, tied together as a set by `customer_requests.hamper_group_id` (the id of the set's first hamper, on every member; null on an order that stands alone). Each has its own contents, photo, collection day, payment and till ticket.

- **Add another hamper** (order page): `ChristmasOrderService::copyHamper()` makes a new order for one hamper with the same customer, day, budget and contents (priced again from the till), not paid, no photo, and opens it for editing.
- **Save and add another hamper** (hamper form, new or edit): the form posts `then=another`; the controller saves, then calls `copyHamper()` and opens the copy. This is how an order for several different hampers is taken in one go.
- **Split off one** (when the order is for more than one): `splitOffOne()` lowers the count by one and makes the one taken out its own order, as packed as the original was. A ticket already on the till for the original then shows **Update on till**.
- The order page lists the customer's other hampers (`hamperSet()`); the orders list says "of N for this customer" (`hamperSetSizes()`).
- Totals and packing sheets need nothing: every hamper is an order.

## Sample hampers

Hampers made up from the shop to sell as they stand (`/customer-requests/christmas/samples`): requests of type `hamper_sample`, on the same form without the customer block, sent to the till each time one sells. They are not Christmas orders and appear on none of the screens above. See [Till Pinned Tickets](./till-pinned-tickets.md#sample-hampers).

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
