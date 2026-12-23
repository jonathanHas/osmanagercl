# Coffee Stock

Shop > **Coffee stock** (`/shop/coffee-stock`): staff note what they take off the
shop's shelves for the coffee bar (milk, beans). It replaces scanning those items
through the till on the *Coffee* customer, which was not kept up and left the
till stock wrong.

## What the screen does

- Lists every product on the coffee list with its **till stock now**, what was
  taken today and in the last 7 days, and when it was last counted. A stock
  figure below zero is highlighted.
- **Take 1 / Take 2** (Take 2 on tablet and wider), or scanning the product's
  barcode, lowers the till stock at once and adds a line to **Taken today**
  with the time and the person.
- Taps by the same person on the same product within 30 seconds of their last
  one (`CoffeeStockService::MERGE_SECONDS`) add to that line instead of making
  a new one, so six taps for six bottles is one line of 6. Undo takes the whole
  line back.
- Each row shows the product's picture where there is one (till photo, else the
  supplier's picture, via `ProductImageUrls`); otherwise a placeholder.
- **Undo** on a line puts the stock back. Only today's lines can be undone; an
  older mistake is corrected with a count.
- Tapping the stock figure opens **Fix count**: type what is on the shelf and
  save. This sets the till stock and writes a `stock_adjustments` row with
  source `coffee-stock`, which is also what "Counted … ago" reads (with stock
  scan adjustments and `/stock-review` checks).
- Managers and admins choose the list: **Add a product to this list** (product
  search) and **Take off the coffee list** inside Fix count.

## Permissions

| Permission | Who | Allows |
|---|---|---|
| `coffee_stock.use` | admin, manager, employee, barista | open the screen, take, undo, fix a count |
| `coffee_stock.manage` | admin, manager | add and remove products |

Baristas hold `coffee_stock.use` (migration `2026_12_23_000001`) and nothing
else beyond the KDS. They still land on the KDS: its top bar has a **Stock**
chip that opens this screen, and the back arrow here returns them to the KDS.

## How it is built

- `App\Services\CoffeeStock\CoffeeStockService` holds every rule and is the only
  writer of `coffee_stock_movements`. Stock moves with a single
  `increment` on POS `STOCKCURRENT` (a product with no row gets one at
  location `0`); nothing is written to `STOCKDIARY` and no till ticket is made.
- Tables: `coffee_stock_products` (the list, `product_id` = POS `PRODUCTS.ID`)
  and `coffee_stock_movements` (product, quantity, user, `taken_at`,
  `undone_at`). An undone movement is kept and ignored (`scopeStanding`).
  Removing a product from the list keeps its movements.
- `Shop\CoffeeStockController` is thin; every write answers with the whole
  screen state (`state()`), and a refused change answers 422 with a message and
  the state. Routes are `shop.coffee-stock.*`, so PIN sessions reach them.
- Front end: `resources/views/shop/coffee-stock.blade.php`,
  `resources/js/shop/coffee-stock.js`, `.shop-coffee*` rules in `shop.css`.

## Order graphs

The purple **Coffee dept** line on order review (and the 🎄 Christmas coffee
lines) used to come only from till tickets on the Coffee customer.
`SalesRepository::getBulkInternalCustomerWeeklySales()` and
`getInternalCustomerDailySales()` now add the movements from
`CoffeeStockService::dailyUnits()` to those Coffee figures. Both sources are
summed, so an item scanned to the Coffee customer **and** noted here counts
twice: use one route per item.

Order suggestions are unchanged: they are worked out from till sales, and the
Coffee line is shown beside them, not added to the suggested quantity.

## Tests

`tests/Feature/Shop/ShopCoffeeStockTest.php`.
