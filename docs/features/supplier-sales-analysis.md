# Supplier Sales

`/management/supplier-sales` (sidebar: Financial → Supplier Sales; admins and managers).

Pick a supplier and a period and see every product that supplier sold, ranked, with a weekly sales graph and measures of how consistently each one sells. The default view is **Udea (all)**, 26 weeks, **Steady strong sellers**. Built 2026-12-02, mainly for reviewing the Udea range.

## Using it

| Filter | Options | Default |
|---|---|---|
| Supplier | **Udea (all)** (the ids in `config('suppliers.external_links.udea.supplier_ids')`: Udea, Udea Veg, Udea Frozen), or any single POS supplier | Udea (all) |
| Period | 13, 26 or 52 weeks | 26 |
| Week ending | Any date; snapped back to the Sunday ending the last complete Monday–Sunday week | The last complete week the sales summary has data for |
| Show | Steady strong sellers, All products sold, Rising, Falling, Occasional | Steady strong sellers |
| Category, Search, Stocked only | Search matches name, barcode or supplier code | none |
| Sort by | Units, revenue, average per week, steadiness, weeks sold, name | Units |

The filters are plain query parameters, so a view can be bookmarked.

Each row starts with the product's picture (hover for a larger one), resolved by `ProductSearchService::imageUrlsByCode()` exactly as the product search does: the till photo if there is one, else the supplier's picture (Udea by barcode), else a grey placeholder. Only the 50 rows on screen are looked up.

Each row then shows the weekly graph (`<x-sales-sparkline size="lg">`), units and peak week, revenue, weeks sold, steadiness, trend and current stock. Clicking a graph opens the larger chart (`<x-sales-chart-modal>`), the same one the product page uses, with the 4 to 104 week range buttons and the daily breakdown. That larger chart always ends at the current week and reads the till's own lines; the row graph covers the chosen period and reads the summary table. Its day view (bars plus a day × hour grid) is described in [Order Generation](./order-management/order-generation.md#2026-12-04-press-a-week-on-a-graph-that-week-day-by-day).

The summary cards above the table describe the whole supplier for the period, not the filtered list.

## How the measures are worked out

All in `App\Services\SupplierSalesAnalysisService`. Each product is measured from its **first week with a sale in the period**, so a product that arrived half-way through is not marked down for the weeks before it existed.

- **Weeks sold**: weeks with any sale ÷ weeks since that first sale.
- **Steadiness**: `1 − (standard deviation ÷ mean)` of weekly units, floored at 0. 100% is the same number every week.
- **Trend**: average of the later half of those weeks against the earlier half. Beyond ±15% is Rising / Falling. Not claimed with under 8 weeks of history.
- **Strong**: average weekly units in the top 25% of the supplier's sold products for the period.
- **Steady strong seller**: strong, sold in at least 90% of its weeks, steadiness at least 35%, at least 8 weeks of history.
- **Occasional**: sold in fewer than 50% of its weeks.

The thresholds are the class constants `STRONG_PERCENTILE`, `STEADY_MIN_WEEKS_SOLD`, `STEADY_MIN_STEADINESS`, `MIN_HISTORY_WEEKS`, `TREND_THRESHOLD` and `OCCASIONAL_MAX_WEEKS_SOLD`. The page's "How this is worked out" note reads them, so changing a constant changes the note too.

**Why steadiness is 35%, not higher.** Small weekly counts are noisy by nature: a line selling about 5 a week at a perfectly even rate still scores around 55%. On the dev copy of the Udea range (26 weeks to 11 Oct 2026, 1,891 products sold) a 50% bar gave 64 products and left out obvious regulars (sheep yoghurt, Vivani bars at 40–49%); lines under 30% were visibly lumpy (bulk buys, promotions). 35% gave 117.

### Limits

- A week with no sale because the product was **out of stock** counts against it. The sales data cannot tell that from no demand.
- Sales to the internal Kitchen and Coffee accounts are not in the summary table, so they are not counted.
- `sales_daily_summary.total_revenue` is what the till took, discounts included.
- A product linked to two of the chosen suppliers appears once, with one of its supplier codes.

## How it works

1. Barcodes for the supplier ids come from POS `supplier_link` (`SupplierLink`). The link is in the POS database and the sales are in the app database, so there is no join: the barcodes are used as a `whereIn` filter, as `DestockReviewController::suggestions` and `SupplierSalesReportService` do.
2. `SalesDailySummary` rows for those barcodes in the window are read with a cursor and bucketed into Monday-start weeks **in PHP**. `SalesRepository::getBulkProductWeeklySales()` was not reused: it uses MySQL-only date SQL (so it cannot run under the SQLite tests) and always ends at the current week.
3. `score()` works out the measures per product; `build()` then sets the strong / steady / occasional flags.
4. The result is cached for 10 minutes per supplier ids + week ending + period. Filtering, sorting and paging (50 a page) run on the cached rows in `Management\SupplierSalesController@index`.
5. Current stock (`STOCKCURRENT`) and the stocked flag (`stocking`) are read for the 50 rows on screen only.

Measured on dev for Udea: 0.3 s uncached at 52 weeks (2,184 products), about 70 MB peak memory.

### The stock point on the graph

The sparkline plots current stock as a grey point after the last week, on the sales scale. The page only passes it when stock is between 0 and three times the product's peak week. Loose fruit and veg carry large negative stock (lemons: −5,368 on dev) and a stockpile many times the weekly peak would flatten the sales line. The Stock column always shows the real figure.

## Files

- `app/Services/SupplierSalesAnalysisService.php`
- `app/Http/Controllers/Management/SupplierSalesController.php`
- `resources/views/management/supplier-sales/index.blade.php`
- `routes/web.php` (`management.supplier-sales.index`, in the `role:admin,manager` management group)
- `resources/views/layouts/admin.blade.php` (sidebar link)
- Tests: `tests/Unit/SupplierSalesScoreTest.php`, `tests/Feature/SupplierSalesAnalysisTest.php`

## Not built

- The 🎄 Christmas sales line (its endpoint belongs to an order). The 52-week period and the larger chart both reach back over last Christmas.
- CSV export, and a link from an order's review page to this page for that order's supplier.
- The sparkline and the chart modal each load Chart.js from the CDN, so this page loads it twice, as the pages that already use both do.
