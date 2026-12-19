# Till Pinned Tickets (hamper orders and sample hampers)

## Overview

A hamper order, or a sample hamper made up from the shop, can be sent to the till as a ready-made ticket. It appears in uniCenta's pinned tickets on every till; staff open it, correct a weight if needed and take payment. Nothing has to be scanned, and stock comes off through the sale as usual.

| Screen | URL | What it does |
|---|---|---|
| Hamper order page | `/customer-requests/christmas/{order}` | **Till** card: what would go on the ticket, **Send to till**, then **Update on till** / **Remove from till** |
| Sample hampers | `/customer-requests/christmas/samples` | The samples on the go, with what each comes to and how many have sold |
| Sample hamper page | `…/samples/{order}` | Contents, photo, **Send one to the till** (again each time one sells), tickets sent so far |

All need `customer-requests.manage`; the route names are `customer-requests.christmas.till.*` and `customer-requests.christmas.samples.*`, so PIN sessions reach them through the existing `customer-requests.*` allow-list entry.

## Switching it on

Off by default. `TILL_PINS_ENABLED=true` in `.env` (then `php artisan config:cache` on production) turns on the Till card and every write. With it off nothing reads or writes `SHAREDTICKETS`.

**Before switching on in the shop**: send one test sample hamper, open it on a till, change a weight, pin it again, open it again and delete it. The ticket format below was checked against the 3.91.3 classes built from source, not against the shop's own `unicentaopos.jar`.

## What goes on the ticket

`TillPinService::preview()` builds it from the order's lines, reading prices from the till at that moment (not the prices stored with the order):

| Order line | Ticket line |
|---|---|
| each / bag / bunch | quantity × number of hampers |
| kg | weight × number of hampers |
| € worth | amount ÷ till price (VAT included), to the gram, × number of hampers |
| typed line with a price | the till's own typed-in line (see below): quantity × number of hampers at the price typed |
| typed line by € worth | one typed-in line of that amount for each hamper |
| typed line with no price | left off; listed on the card as "add at the till" |
| product no longer on the till, or with no tax rate | left off, with the reason |
| the service's own `hamper` line, cancelled lines | left off |

- Price is `PRODUCTS.PRICESELL` exactly as stored (the unrounded net price), and the tax is the `TAXES` row of the product's `TAXCAT` that has no customer category. The total on the card is what the till will show.
- Each line carries the properties the till itself sets (`product.name`, `product.taxcategoryid`, `product.categoryid`, the `product.*` flags) on top of the product's own `PRODUCTS.ATTRIBUTES`.
- **Typed lines**: an item that is not on the till is typed on the hamper form with a name and a price each. It goes on the ticket exactly as the till makes a line when an amount is keyed in and named (`JPanelTicket.getInputProduct()`): product `xxx999_999xxx_x9x9x9` (`TillTicketBuilder::FREE_LINE_PRODUCT`, a real `PRODUCTS` row named `***`), the zero rate (every typed-in line the till has sold is at Tax Zero), the name in `product.name` and the six `product.*` flags `false`. The price is the amount charged. Left off, with a reason, if the till has no such product row or no `000` tax. The ticket's hash includes a typed line's name, so renaming one offers **Update on till**.
- **Bottle deposits**: the till adds a deposit line from the `ticket.addline` script as a product is scanned. A pinned ticket never passes through that script, so a product with `deposit.*` attributes gets its deposit line added here, the same way as `resources/pos/deposit/script.Deposit.AddLine.bsh`.
- Ticket name: `Hamper: <customer> (<day> <slot>)` or `Sample: <name>`. If a till pins the ticket again, uniCenta renames it to its usual time-based name; the id does not change.

## Following a ticket

Every push is a row in `till_pins` (`App\Models\TillPin`); its `uuid` is the `SHAREDTICKETS.ID` and is stamped on every line of the ticket as `osm.pin` (with `osm.order`). uniCenta saves a line's properties with the sale in `TICKETLINES.ATTRIBUTES`.

| Shown as | Means |
|---|---|
| On the till | the row is in `SHAREDTICKETS` |
| Open at a till | the row has gone and no sale has been found: a till has the ticket open (uniCenta deletes the row while it is open), or it was deleted there |
| Sold | a sale's lines carry the pin's `osm.pin` |
| Removed | taken off from OS Manager |

- **Update on till** appears when the order, or a till price, has changed since the ticket was sent. It rewrites the row in one statement keyed on the pin's id; if a till opened the ticket a moment before, nothing is written.
- **Remove from till** deletes the row. If the row has already gone it only closes the record ("Stop following").
- **Send to till again** shows on a hamper order or sample whose ticket is "Open at a till". uniCenta loses a pinned ticket that is opened on the screen where no user is picked: the row is deleted and never written back. `TillPinService::resend()` closes the lost ticket's record and sends a new ticket under a new id, at the till's prices of the moment. It is refused while the row is still on the till, and when the sale turns up in the check it makes first. If a till did still have the old ticket open there are then two tickets, and a sale of the old one is no longer looked for; the card says to check first.
- **Sale**: `TillPinService::sync()` looks through receipts since the push for sale tickets (`TICKETTYPE` 0, so not refunds) with `osm.pin` on a line. It records the receipt, ticket number, tenders and total on the pin. One plain tender sets the order's payment: `cash` → Paid cash, `magcard` → Paid card. Split or other tenders are shown on the card and the order is left for staff; an order already marked paid is never changed. A sample hamper has no payment status.
- **Collected**: a customer's hamper order whose ticket is sold is also moved to Collected (`ChristmasOrderService::setStage()`, logged against whoever sent the ticket), whatever it was paid with, so it closes without anyone pressing Collected. A sample hamper stays open to be sent again.
- `sync()` runs when an order or sample page is opened and from `till:sync-pins` every five minutes (`routes/console.php`). It reads the till only, and only while a sent ticket is neither pinned nor sold.
- A customer order has one ticket on the till at a time; once it is sold or removed it can be sent again. A sample hamper can have several.

## Safety rules

`TillPinService` is the only writer of `SHAREDTICKETS`.

- It inserts new rows, and updates or deletes only rows whose id is in `till_pins`. Tickets pinned at the till are never touched.
- The `till_pins` row is written first, so there is never a row on the till that is not on record.
- Every write checks `till.pins_enabled`.
- A typed line is never matched to a product by guesswork: with a price it goes on as a typed-in line, without one it is left off and named on the card.

## The ticket format

`SHAREDTICKETS.CONTENT` is a Java object stream holding one `com.openbravo.pos.ticket.TicketInfo`. `App\Services\Till\SharedTicketEncoder` writes it in PHP: no Java runs on the server.

- `TicketInfo` is `Externalizable`: id, type 0, ticket number 0, no customer, date, an empty `Properties`, an `ArrayList` of `TicketLineInfo`.
- `TicketLineInfo` and `TaxInfo` use default serialisation. Their field lists, and each class's `serialVersionUID`, are in the encoder's `CLASSES` table, with the JDK classes they hold (`Date`, `Properties`/`Hashtable`, `ArrayList`, `Integer`).
- Source of truth: `TicketInfo.java`, `TicketLineInfo.java` and `TaxInfo.java` in the 3.91.3 source.

**This is tied to uniCenta 3.91.3.** uniCenta 5.0 has no `com.openbravo` package, so the upgrade needs a second class table (and the same checks) before pinned tickets work there. A ticket in a format the till cannot read fails when it is opened, not when the list is shown.

### Checking the encoder against the real classes

`tests/Fixtures/till-pins/harness/` has two small Java programs: `Dump` reads a blob with the real classes and prints what the till would see; `Ref` writes the same sample ticket from Java. On the dev PC the classes are built from the 3.91.3 source in `~/unicenta-lab` (see the README beside them).

`tests/Fixtures/till-pins/sample-ticket.bin` is a PHP-written ticket that `Dump` read back correctly (its output is `sample-ticket.dump.txt`). `SharedTicketEncoderTest` holds the encoder to those bytes. If that test fails after a change, run the harness again before replacing the fixture.

Checked on 2026-12-15 with Java 8 and Java 11: the sample; a ticket fetched back from MySQL 5.7 after a push; emoji, 80 KB strings, 30 properties and 61 lines.

## The Till section

Shop > **Till** (`/shop/till`, permission `till.use`) builds a basket and sends it to the pinned list; `/shop/till/pinned` (`till.pins.view`) lists everything pinned. Both are Shop screens, so PIN sessions reach them.

### The screens

One view, `shop/till.blade.php`, for every size (`resources/js/shop/till.js`, classes `shop-till__*`):

- **Phone**: scan field with the camera, *Find by name*, an optional customer name, the ticket with steppers, and a sticky total bar with *Send to till*. The till's buttons are behind *Pick from the till buttons*.
- **From 1024 px**: laid out like the till (the owner chose this over a ticket-on-the-right layout): ticket and number pad on top, the dark total bar, categories down the left and product buttons beside them.

The server owns the basket. Every action posts to a `shop.till.*` endpoint on `Shop\TillController` and the answer carries the basket as `TillScreen::basket()` draws it (lines at the till's prices of the moment, total, state, `stale`); a refusal is a 422 with a `message` the screen shows. The basket is opened by the first thing added and its id then sits in the address (`?basket=`).

`POST shop.till.scan` answers `added`, or a question for the screen: `weigh` (a weighed product with no weight yet; the number pad takes it), `case` (a supplier's case barcode: add one or the case), `unknown` (keep it as a NOT FOUND line via `shop.till.unknown`, scan again, or find by name). Find by name is the shared product search.

Once sent, a banner shows the number to tell the customer and where the ticket stands. The basket can still be changed while it is pinned; the screen then offers *Update the ticket*. A sold basket is locked.

### Taking a till's ticket off the till, and putting it back

On the pinned list a ticket that a till pinned opens to show *Take off the till and keep here* (permission `till.pins.store`, all shop staff; hidden while `TILL_PINS_ENABLED` is off). Nothing is deleted outright:

- `TillPinService::store()` copies the till's `SHAREDTICKETS` row into `till_stored_tickets` (id, name, `APPUSER`, `PICKUPID` and the content as base64, with its SHA-256, who and when), then deletes the row.
- The page sends the hash of the ticket it showed, and the delete is conditional on the content, so a ticket a till has opened and pinned again since is refused and left alone. If the delete removes nothing, the copy is dropped.
- *Kept here* lists kept tickets, read from the kept bytes. `TillPinService::restore()` checks the copy against its hash and inserts the row back unchanged (refused if that id is on the till again). The record stays, with who put it back and when.
- Tickets this app sent are not kept this way: they are removed from their basket or order, which can send them again.
- A ticket that cannot be read can still be kept and put back; the bytes are never interpreted on the way.

These are the only writes to `SHAREDTICKETS` rows that are not in `till_pins`. Checked on the dev till: a real till-made ticket taken off and put back was byte-identical and read by the real 3.91.3 classes.

### Baskets

A basket (`till_baskets`, `till_basket_lines`) is a customer's shopping scanned on a phone or rung up on a till-style screen. `TillBasketService` builds it; `TillPinService::pushBasket()` sends it, and from there it is followed like a hamper ticket (`refresh()`, `remove()`, `sync()` take any pin).

- A `till_pins` row now belongs to a hamper order or sample (`customer_request_id`) **or** a basket (`till_basket_id`); one of the two is set. Basket lines are stamped `osm.basket` in place of `osm.order`.
- Ticket name: `Scan 14 - Mary (Katelyn 10:42)`. The number is counted per day; the name in the middle is there only when somebody typed one. An update keeps the name the ticket was sent under.
- **Barcodes** (`lookup()`): the till looks a code up in `PRODUCTS.CODE` only, whether or not the product has a button, and so does this. A supplier's case barcode (`supplier_link.OuterCode`) is recognised and reported as a case, never added by itself.
- **Not found**: `addUnknown()` keeps the barcode, and the ticket carries a €0 line `NOT FOUND <barcode>` with no product and `product.service` on, so nothing happens to stock. Whoever takes the payment deletes it and rings up the item.
- **Weighed products**: `ISSCALE` is off on every product and the till has no scale, so a product is asked for as a weight when its `vegDetails` unit is kg or its category is in `till.weighed_categories` (`TILL_WEIGHED_CATEGORIES`, default `032` Cheese). A counted product scanned again adds to its line; each weighing is its own line.
- A barcode with a weight or price inside it (13 digits starting 20 to 25, 28 or 02) is **not** decoded. The till's own handling of these is unreliable (a weight prefix multiplies the weight in twice), only five products have such a code and none is sold by scanning one.
- A basket can be changed until it is sold or abandoned; it is not abandoned while its ticket is on the till.

### Pricing

`TillTicketBuilder` holds what used to be the body of `TillPinService::preview()`: `TicketRow`s in (product code, quantity, unit), till lines out. Hamper orders and baskets both go through it, so prices, tax, line properties and deposit lines are worked out in one place.

### Everything on the pinned list

`PinnedTicketList::all()` lists every row of `SHAREDTICKETS`, ours and those pinned at a till: name, when it was pinned, the customer account if a till put one on it, lines, total, and our `TillPin` when the id is one we sent. It reads the till whether or not `TILL_PINS_ENABLED` is on, and writes nothing.

- `SHAREDTICKETS` has no date column. A ticket's age is the date inside its content, so the list depends on `SharedTicketDecoder`.
- `SharedTicketDecoder` is a plain reader of a Java object stream (the stream describes its own classes, so there is no class table) plus the part that knows 3.91.3: the order `TicketInfo.writeExternal()` writes in, and the field names of the line, tax and customer classes. uniCenta 5.0 needs that part checked again.
- A ticket it cannot read is listed by name with nothing else, and stays on the till untouched.
- Checked against the real classes: the 11 till-made tickets in the dev till's `sharedtickets_bak` (December 2022, one without a customer account) decode to exactly what `Dump` prints. Two of them are the fixtures `till-made-plain.bin` and `till-made-customer.bin`, each with its dump.

### The button screen

`TillCatalogue` gives the till's own buttons by the till's rules (3.91.3 `DataLogicSales`): root buttons are categories with no parent and `CATSHOWNAME` on, by name; all of a category's children show under it; a product has a button when it has a `PRODUCTS_CAT` row, in `CATORDER` then name. A category with no button product in or under it is left out. On the October snapshot that is 14 root buttons and 415 products. It never reads an `IMAGE` blob; pictures are for the screen to ask for by URL (`ProductImageUrls`).

`TillProductBrowser::categories()` (used by customer invoicing) is a different list: it ignores `CATSHOWNAME`.

### Permissions

`till.use` (build and send a basket), `till.pins.view` (see the pinned list) and `till.pins.store` (take a till's ticket off and put it back), all for employees, managers and admins (migrations `2026_12_17_000003` and `000004`). The routes check them; the Home tile needs `till.use`.

### Not built yet

Deleting a kept ticket for good, and the office extras. Taking payment on the phone was assessed and not recommended.

## Sample hampers

A sample hamper is a customer request of type `hamper_sample` (`CustomerRequest::TYPE_HAMPER_SAMPLE`): `customer_name` holds its name, `hamper_count` is always 1, `hamper_budget` is the price to aim for, with contents and a photo as on a hamper order. No customer, collection day or payment.

- It is neither `general` nor `christmas`, so the orders list, totals, the requests board, the dashboard counts and Receiving all leave it out without knowing about it.
- It shares the hamper form (`form.blade.php` with `$sample`), `ChristmasOrderRequest` (`isSample()`: by route name) and the photo routes. `ChristmasOrderService::createSample()` and `sampleHampers()`.
- **Retire sample** cancels its lines, which closes it and takes it off the list; refused while a ticket is still on the till.
- The stored line prices are those when the sample was saved; the ticket always uses the till's prices on the day.

## Code

- `App\Services\Till\TillPinService`: `preview()`, `push()`, `refresh()`, `remove()`, `resend()`, `states()`, `sync()`, `card()` (the Till card's data), `orderStates()` (pills on lists).
- `App\Services\Till\SharedTicketEncoder`, `TillTicketLine`, `TillTax`.
- `App\Services\Till\TillTicketBuilder`, `TicketRow`; `TillBasketService`, `TillCatalogue`, `PinnedTicketList`; `SharedTicketDecoder`, `DecodedTicket`, `DecodedTicketLine`.
- `App\Models\TillBasket`, `TillBasketLine`; migrations `2026_12_17_000002_create_till_baskets_tables`, `2026_12_17_000003_add_till_permissions`.
- `App\Models\TillPin`, `App\Models\POS\SharedTicket`; migration `2026_12_15_000001_create_till_pins_table`.
- `App\Http\Controllers\TillPinController`, `SampleHamperController`; `App\Console\Commands\SyncTillPins`.
- Views: `resources/views/shop/christmas/partials/till-card.blade.php`, `samples/index.blade.php`, `samples/show.blade.php`. No new CSS or JavaScript.
- `config/till.php`.

## Testing

- `tests/Unit/SharedTicketEncoderTest.php` (5): the fixture bytes, class descriptors written once, characters outside the basic plane.
- `tests/Unit/SharedTicketDecoderTest.php` (5): the till-made fixtures against their dumps, the encoder read back, anything else refused.
- `tests/Feature/Shop/TillBasketTest.php` (9): day numbers, what a barcode is, adding up and weighing, the ticket a basket becomes (read back with the decoder), update and take back, finding the sale, the switch, the pinned list with till-made tickets, the buttons by the till's rules.
- `tests/Feature/Shop/TillPinTest.php` (18): what goes on the ticket (× hampers, € worth, tax rate, full price, deposit line, lines left off), the switch, one ticket per order, update and remove touching only our own row, a ticket open at a till, a lost ticket sent again (and not when it is still pinned, sold or switched off), finding the sale (refund ignored, cash / card / split), sample hampers end to end and kept out of everything else, permissions.

## Limitations

- Not yet opened on a real till. See "Switching it on".
- A sale is matched whole: a ticket split at the till, or with lines removed there, still counts as sold once any stamped line is paid.
- A ticket deleted at the till looks the same as one that is open there ("Open at a till") until someone presses Stop following or Send to till again. Baskets from the Till section have no Send again yet. Its sale stops being looked for 45 days after it was sent (`TillPinService::SYNC_DAYS`).
- Weights are the ordered weights; the real weight is corrected at the till.
