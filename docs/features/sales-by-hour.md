# Sales by Hour (Sales Review)

The **Sales by hour** section on `/management/sales-review` (managers and admins). Pick one or more days on a calendar and read till takings per hour: one row per day, one column per hour, darker cells for more taken, with a day total and, for more than one day, an average row.

## What the figure is

Till takings **including VAT**, from the till's `PAYMENTS` joined to `RECEIPTS` on the receipt's `DATENEW` (till local time).

- Counted: cash, card (`magcard`), cheque, bank, on-account sales (`debt`), and refunds (negative).
- Left out (`HourlySalesService::EXCLUDED_PAYMENTS`): `free` (Kitchen/Coffee transfers), `debtpaid` (a customer settling their account, not a sale) and `paperin` (gift voucher redemptions; the voucher was counted when sold, and old `paperin` rows hold barcodes typed as amounts).

This is not the same figure as "Total Revenue (ex-VAT)" at the top of the page, which comes from the pre-aggregated sales tables.

## How it works

- `App\Services\HourlySalesService::forDates(array $dates)` runs one query per day over the `RECEIPTS.DATENEW` index and buckets hours in PHP (so it also runs on the SQLite test database). Days before today are cached for 24 hours (`hourly-sales:v1:<date>`); today is always read live.
- The hour columns run from the earliest to the latest hour with takings across the selected days.
- The average row, busiest and quietest hour are over the days that traded, so a closed day in the selection does not pull them down.
- `GET /management/sales-review/hourly?dates[]=Y-m-d…` (`SalesReviewController::hourly`, route `management.sales-review.hourly`) returns the JSON. At most `MAX_DAYS` (62) dates, none in the future.
- The calendar and grid are an Alpine component (`salesByHour()`) at the bottom of `resources/views/management/sales-review/index.blade.php`. It starts on the page's end date (or today) and is independent of the page's date range. Any day can be clicked off, and *Clear* empties the selection, so going back to an older month does not drag today along.

## Tests

`tests/Feature/SalesReviewHourlyTest.php`.
