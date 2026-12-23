# Fruit & Vegetables Management System

## Overview

The Fruit & Vegetables (F&V) system is a specialized module designed for organic produce management. It provides dedicated functionality for handling organic certification requirements, till visibility management, pricing updates, and label printing for fresh produce. The system now integrates with the POS database's PRODUCTS_CAT table to control which products appear on the till screen.

## Features

### 1. Product Creation & Management
- **Auto-Barcode Suggestions**: Automatic barcode suggestions when creating new Fruit & Vegetable products
  - **Fruit**: Access via `/products/create?category=SUB1` - suggests next available barcode in 1000-2999 range
  - **Vegetables**: Access via `/products/create?category=SUB2` - suggests next available barcode in 1000-2999 range
  - **Incremental Logic**: Always increments from highest existing barcode
  - **Global Uniqueness**: Checks across all categories to prevent conflicts

### 2. Till Visibility Management
- **Till Screen Control**: Manage which F&V products appear on the POS till screen
- **PRODUCTS_CAT Integration**: Direct synchronization with POS database for immediate till updates
- **Alphabetical Ordering**: Products on till automatically sorted alphabetically by name (CATORDER set to NULL)
- **Quick Search Component**: Instant visibility toggles from the main dashboard
- **Bulk Operations**: Show/hide multiple products on till simultaneously
- **Real-time Search**: AJAX-powered search across all F&V products (664 total)
- **Advanced Filtering**: Filter by category (Fruits/Vegetables) and till visibility status with database-level optimization
- **Performance Optimized**: Pagination with "Load More" functionality for handling large datasets
- **Combined Management Interface**: Unified screen combining availability and price management
- **Activity Tracking**: Complete audit trail of product additions/removals without modifying POS database
- **Reliable Interface**: Alpine.js integration with proper Blade template compatibility

### 3. Pricing Management
- **Inline Price Editing**: Click-to-edit interface with save/cancel buttons for intuitive price updates
- **Universal Price Updates**: Update prices for both visible and hidden products in manage screen
- **Dedicated Price Management**: Separate prices page for visible-only products
- **Price History**: Complete audit trail of all price changes stored in veg_price_history
- **Automatic Label Queue**: Products automatically added to print queue when prices change
- **VAT Calculations**: Integrated with existing tax system
- **Cross-Database Synchronization**: Price updates now synchronize between Laravel and POS databases
- **Transaction Safety**: Separate transaction management for each database connection ensures atomic updates

### 4. Label Printing System
- **Modern Label Layout**: 2-column × 7-row layout with 14 signs per A4 page (each sign is 40mm tall; 8 rows do not fit, fixed 2026-12-03)
- **Optimized for Cutting**: Enhanced padding (4mm) and margins (2mm) for easy label cutting
- **Clean Design**: Borderless labels with improved cutting margins for professional appearance
- **Professional Typography**: Modern font stack with Segoe UI, Roboto, Ubuntu fallbacks
- **Auto-scaling Product Names**: Dynamic font sizing (8pt-40pt) to maximize space usage, left-aligned for readability
- **Smart Unit Display**: Shows "each" for per-unit items and "per kg" for weight-based items
- **Compact Information Display**: Price with unit on same line, origin and class combined with proper margins
- **Print-Optimized**: Navigation buttons hidden during printing with enhanced CSS rules
- **Print Queue Management**: Tracks products needing new labels
- **Visual Queue Indicators**: Queued products highlighted with amber row background, "On List" badge with checkmark icon on manage page
- **Batch Printing**: Print labels for multiple products simultaneously

### 5. Product Information Management
- **Display Name Editing**: Set custom display names for products with live HTML preview
- **Country of Origin**: Select and update product origin countries with dropdown interface (main database)
- **Unit Management**: Edit unit types (kg, each) with inline editing - **synchronized with POS database** for data consistency
- **Quality Class Assignment**: Set produce quality classes (I, II, III) for certification - **synchronized with POS database** for accurate classification
- **Product Images**: Full image management with upload, preview, and binary storage in POS database
- **Comprehensive Edit Interface**: Dedicated product edit pages with tabbed layout
- **Cross-Database Synchronization**: Product details maintained across POS and Laravel databases with proper data integrity

### 6. Dashboard Features
- **Recently Added to Till Section**: Dynamic display of recently added products with real-time updates
- **Quick Till Visibility Search**: Integrated search component for rapid visibility updates
- **Clickable Product Cards**: Direct navigation to product edit pages from featured section
- **Visual Product Grid**: Responsive grid layout with product images and pricing
- **Real-time Updates**: Live addition/removal of products with smooth animations
- **Instant Visibility Changes**: Products appear/disappear immediately based till visibility changes

<a id="price-sync-management-system"></a>
### 7. Price Sync Management System (NEW! 2025-08-28 🔧, Updated 2026-03-19)
- **Cross-Database Discrepancy Detection**: Identifies products where POS and Laravel price history don't match
- **Manage Page Mismatch Indicators** (2026-03-19): The `/fruit-veg/manage` page now:
  - Always displays the **live POS price** (source of truth) instead of stale price history
  - Shows an amber warning banner when any products have price mismatches, with product count and link to price-sync page
  - Displays inline mismatch indicator per product showing the old history price
  - Provides quick "Sync" button per product and "Sync All to POS Price" bulk action
  - Automatically clears mismatch flags when a price is edited inline
- **Comprehensive Statistics Dashboard**: Shows total F&V products, products with history, and sync status
- **Price Comparison Analysis**: Side-by-side display of POS vs. price history values with exact differences
- **Bidirectional Synchronization**:
  - **History → POS**: Updates POS database from price history (recommended for recent changes)
  - **POS → History**: Updates price history from POS database (for correcting historical data)
- **Individual Product Sync**: Quick sync buttons for single products with real-time feedback
- **Bulk Operations**:
  - Select all/clear selection functionality
  - Bulk sync multiple products with progress reporting
  - Detailed error reporting for failed sync operations
  - "Sync All to POS Price" from manage page banner
- **Professional Interface**:
  - Sortable table by price difference magnitude
  - Visual indicators for sync status (✅ synchronized, ❌ out of sync)
  - Loading overlays and success/error notifications
  - Responsive design for all screen sizes
- **Production-Ready**: Web-based interface eliminates need for terminal access
- **Audit Trail Preservation**: All sync operations maintain complete price change history
- **Transaction Safety**: Proper error handling ensures database integrity
- **Access**: Available at `/fruit-veg/price-sync` from the F&V dashboard, mismatch indicators on `/fruit-veg/manage`

<a id="order-generation-system"></a>
### 8. Order Generation System (NEW! 2026-01-09 🥬)
Supplier-agnostic order generation based on historical sales data for all F&V products.

**Key Features:**
- **Supplier-Agnostic**: Generates orders for ALL F&V products regardless of which supplier provides them
- **Sales-Based Suggestions**: Order quantities calculated from historical sales within a configurable date range
- **Category Organization**: Products grouped by Fruits (SUB1), Vegetables (SUB2), and Veg Barcoded (SUB3)

**Configuration Options:**
- **Sales Period**: Select start and end dates for sales analysis
- **Coverage Days**: Specify how many days the order should cover (1-30 days)
- **Calculation**: `suggested_qty = (total_sales / period_weeks) × coverage_weeks`

**Review Interface:**
- **Matching Layout**: Same visual style as the main `/orders` review system
- **Product Information**: Name, code, image, and country of origin
- **Sales Metrics**: Total sales, weekly average, and peak weekly sales
- **Visual Charts**: Mini line charts showing weekly sales trends with average line indicator (dashed)
- **Press a week** (2026-12-04): pressing a point opens that week day by day with a day × hour grid, loaded on the press. See [Order Generation](./order-management/order-generation.md#2026-12-04-press-a-week-on-a-graph-that-week-day-by-day)
- **Dynamis history** (2026-12-04): a product that has been on a Dynamis invoice shows an amber bar on its graph in each week it was delivered and a caption under the graph, `Dynamis 9 Nov (3 weeks ago) · 2 boxes · 10 kg`, linking to that invoice's pricing page (managers and admins; plain text otherwise). Rows with no Dynamis history show nothing. See [Dynamis Invoice Pricing](./dynamis-pricing.md#on-the-fv-order-review)
- **Editable Quantities**: +/- buttons and input field to adjust suggested quantities
- **Christmas sales** (2026-12-17): the 🎄 button plots the last two Christmases' weekly sales in front of the period's weeks on every graph, with totals under the product, and lists fruit and veg that sold at Christmas but not in the chosen period. Off by default, remembered per browser. See [Order Comparison](./order-management/order-comparison.md#on-the-fv-order-review)
- **Product groups** (2026-12-23): **Edit groups** shows a tick box on every row. Tick products, type a name (e.g. *Apples*) and press **Group**: the rows are gathered together with a shaded total row under them showing total sold, weekly average, a stacked weekly graph and the quantity being ordered across the group. Groups are made by hand, saved, and used on every later order; a product is in one group at most. **Remove from group**, **Rename** and **Ungroup** are there while editing
  - Units are never mixed: a group of products sold by weight and by piece reads `84 kg + 12 each`. The unit is the product's own (`vegDetails`); a product with none set counts as kg when it sold part-units, otherwise each
  - A group spanning two sections (Fruit and Veg Barcoded) is shown in the section holding most of it
  - The 🎄 Christmas line is not drawn on group totals
- **Client-Side Sorting**: Sort by sales volume, product name or **Longest since Dynamis order** (products never on a Dynamis invoice last) without page reload. A group moves as one block: by its total, its name, or its longest-waiting product

**Weekly Analytics:**
- Weekly average calculation displayed as `/wk`
- Peak weekly sales tracking
- Mini Chart.js line charts with:
  - Blue line showing weekly sales
  - Dashed grey horizontal line indicating the weekly average
  - Grey points for zero-sales weeks, blue for actual sales
  - Amber bars behind the line for weeks with a Dynamis delivery, sized in the units the till sells (kg or pieces) so they compare with the sales points; a short pale bar when that amount is not known

**Access:**
- Dashboard: "Generate Order" button on F&V dashboard
- Direct URL: `/fruit-veg/orders`

**Technical Implementation:**
- Controller: `FruitVegController::orders()` and `generateOrder()`
- Dynamis history: `DynamisOrderHistoryService::forProducts()` (reads `delivery_items` of supplier 56 dockets)
- Product groups: tables `fruit_veg_groups` and `fruit_veg_group_products` (`product_id` unique), written only by `FruitVegGroupService`; `FruitVegGroupController` behind `orders.manage` (`fruit-veg.orders.groups.*`) answers every save with the whole product => group map. Each row carries `data-group-id`, `data-unit` and its figures, and `layoutGroups()` in `orders-review.blade.php` sorts the rows and builds the total rows in the browser, so a save redraws without losing typed quantities
- `generateOrder()` and `generateOrderWithProgress()` share `buildOrderReview()`
- Views: `fruit-veg/orders.blade.php`, `fruit-veg/orders-review.blade.php`
- Data Source: `sales_daily_summary` table (pre-aggregated for performance)

### 9. Sales Analytics & Performance (Enhanced 2025! 🚀)

**Rebuilt 2026-12-22: the page now runs up to the last sale at the till.** What follows this block describes the 2025 page and is kept for history; where the two differ, this block is right.

- **Where the figures come from** (`App\Services\FruitVegSalesService`): finished days are read from `sales_daily_summary`; today, and any recent day the import has not settled, is read straight from the till's ticket lines on the same basis as `SalesImportService` (Kitchen / Coffee transfers left out, refunds taken off, revenue net of VAT). A day is counted from one source only.
- **Settled days**: a day is settled once a completed `daily` row in `sales_import_log` covers it and finished on a later day. The 20:00 same-day import leaves a partial row for today, so it does not settle its day. `liveFrom()` returns the first unsettled day, never more than `MAX_LIVE_DAYS` (7) back, so a missed morning import shows as live figures, not as a gap.
- **Default period**: the last 30 days ending today. Presets (Today, Yesterday, Last 7 days, Last 30 days, This week, This month, Last month), arrows that step by the length of the period, and date boxes that stop at today.
- **Today so far**: revenue, units, products and till lines up to now, beside the same weekday last week up to the same time and over its whole day.
- **Refresh**: every minute while the period includes today and the tab is on screen, and on the Refresh button. A page left open on a preset moves on to the new day by itself. Open product rows and the table page are kept.
- **Chart**: one bar per day (zero on days with no sales); today's bar is lighter and its units line dashed.
- **Products table**: every product sold in the period (the old page stopped at 50), under its current till name, with a Today column when the period is longer than one day. Search and sorting are done in the browser; **Export CSV** saves what the table shows.
- **Endpoints**: `GET /fruit-veg/sales/data` and `GET /fruit-veg/sales/product/{code}/daily`, both taking `start_date` and `end_date` (`Y-m-d`). Tests: `tests/Feature/FruitVegSalesLiveTest.php`.

- **Blazing-Fast Sales Dashboard**: Revolutionary performance improvement with 100x+ speed increase
- **Sub-Second Queries**: Complete F&V sales analytics in under 20ms (previously 30+ seconds)
- **Real-time Statistics**: Instant F&V sales summaries with category breakdowns
  - Total units sold, revenue, transactions, unique products
  - Category performance (Fruits, Vegetables, Veg Barcoded)
  - Daily averages and performance metrics
- **Advanced Navigation Controls**: Intuitive date range navigation for sales analysis
  - **Week/Month Navigation**: Dedicated arrow buttons for week and month increments
  - **Quick Period Selector**: Pre-configured periods (Today, This Week, Last Month, Latest Data)
  - **Smart Date Defaults**: Automatically detects latest sales data period
  - **Manual Date Inputs**: Compact date selectors for precise range control
  - **Period Information Display**: Shows current range with duration (1 week, 30 days, etc.)
  - **Mobile Responsive**: Compact controls that work on all screen sizes
- **Interactive Daily Sales Chart**: Real-time Chart.js visualization with dual-axis display
  - **Dual-axis charts**: Revenue (€) on left axis, Units Sold on right axis
  - **Real-time Updates**: Chart updates correctly when navigating date ranges
  - **Smooth Animations**: Professional chart transitions when data changes
  - **Intelligent Error Recovery**: Automatic chart recreation on update failures
  - **Non-reactive Chart Storage**: Prevents Alpine.js recursion issues
  - **Currency Formatting**: Proper Euro (€) display in tooltips and axis labels
  - **Loading States**: Visual indicators during data fetching
  - **Empty Data Handling**: Graceful "No Data" placeholders
- **Top Products Analysis**: Instant identification of best-selling F&V products
  - Sortable by units sold, revenue, or average price
  - Product search and filtering on pre-aggregated data
  - Export capabilities for external analysis
  - **Expandable daily sales breakdown per product** with individual charts
- **Individual Product Sales Charts (NEW! 🎯)**: Interactive Chart.js visualization for each product
  - **Per-Product Daily Trends**: Click to expand any product row to see detailed daily sales chart
  - **Compact Chart Design**: 200px height charts optimized for expanded sections
  - **Dual-Axis Product Charts**: Revenue and units sold on same chart with proper scaling
  - **Chart Instance Management**: Smart chart creation/destruction when expanding/collapsing products
  - **Data Persistence**: Raw sales data cached for instant chart recreation on re-expansion
  - **Consistent UI Pattern**: Same visual style as main overview chart but compact
  - **Mobile Optimized**: Responsive charts that work well in mobile expanded sections
  - **Loading States**: Individual loading indicators for each product chart
  - **Error Handling**: Graceful fallback when product chart fails to load
- **Optimized Data Source**: Powered by pre-aggregated `sales_daily_summary` tables
  - No more slow cross-database queries
  - 100% data accuracy with validation system
  - Automatic daily data synchronization
- **Advanced Search**: Ultra-fast product search across sales data
  - Search by product name, code, or category
  - Instant results from optimized indexes
  - Smart filtering with real-time updates

### 10. Daily Sales Overview Chart (Enhanced 2025)
- **Responsive Date Range Selection**: Chart updates correctly when date ranges change
- **Data-Aware Quick Buttons**: "7 Days", "14 Days", "30 Days" buttons use available data periods
- **Smart Fallback System**: Automatic fallback to live POS queries when aggregated data missing
- **Chart Recreation Optimization**: Intelligent chart destruction/recreation only when data changes
- **Error Recovery**: Robust Chart.js error handling with user-friendly feedback
- **Currency Consistency**: Euro (€) display throughout all chart labels and statistics
- **Performance Monitoring**: Comprehensive logging for troubleshooting chart issues

<a id="waste-log"></a>
### 11. Waste Log (NEW! 2026-06-06 🗑️)
Inline quick-log for recording spoiled/discarded produce with live value totals. Records-only — no POS stock changes.

**Key Features:**
- **Instant Save**: Typing a weight or count on any row auto-saves via debounced AJAX (500ms); per-row saving/saved/failed indicator. A cleared/zero amount deletes the entry
- **Till Range + Search-All**: Default list is all till-visible F&V products (`PRODUCTS_CAT` × SUB1/SUB2/SUB3); the search bar covers the full F&V range, with "On till" (green) / "Full range" (orange) badges
- **One Row Per Day**: `UNIQUE (waste_date, product_code)` — re-saving a date edits in place; date picker (max today) to edit past days
- **Units**: Quantities logged in `kg` or `unit`. The unit label inside the amount field is a quiet dropdown switcher (deliberately low-prominence to avoid accidental taps); +/− steppers appear in units mode. Default unit chain: today's entry → last-used unit for the product → the product's veg unit
- **Value Tracking**: `unit_price` and `value` snapshotted at save time so historical totals stay stable; value is null (shown as —) when logged in a unit that differs from the priced unit
- **Live Totals Bar**: Items logged, total kg (+ units), and est. value lost (accent `#c2410c`), sticky at the bottom
- **Mobile Responsive**: Price/value columns collapse into the product cell at narrow widths; amount control wraps; numeric keypad via `inputmode="decimal"`

**History Page** (`/fruit-veg/waste/history`):
- Entries grouped by date with line counts, per-unit totals, and per-day est. value
- Per-line delete and "Edit this day" link back to the entry page

**Access:**
- Dashboard: "Log Waste" button on F&V dashboard
- Direct URL: `/fruit-veg/waste`

**Technical Implementation:**
- Controller: `WasteController` (`index`, `entry` AJAX upsert, `search` AJAX, `history`, `destroy`)
- Model: `WasteLog` (`fv_waste_logs` table, Laravel DB)
- Views: `fruit-veg/waste.blade.php` (Alpine `wasteLog` component), `fruit-veg/waste-history.blade.php`
- Routes: `fruit-veg.waste`, `fruit-veg.waste.entry` (POST), `fruit-veg.waste.search`, `fruit-veg.waste.history`, `fruit-veg.waste.destroy`
- Product scope/search via `TillVisibilityService::getProductsWithVisibility()` / `searchAllProductsWithVisibility()`; prices batch-loaded from `veg_price_history` (latest per code) with `Product::getGrossPrice()` fallback

### 12. Harvest Log (own-farm produce)
Records what Jon picks. Jon's range is every POS product whose `CODE` appears in `supplier_link` for `config('suppliers.jon')`.

- **Saves accumulate, within one unit**: `harvest.save-row` *adds* the submitted amount to whatever is already logged for that (date, product), unlike the waste log which replaces. There is a single quantity column, so an entry whose unit differs from the day's existing row is **refused** with 422 and a message naming what is logged — before 2026-09-26 it was accepted, and 5.2 kg followed by 2 units became a row reading "7.2 unit". A product with no row that day still takes either unit. Over-logging, or a genuine change of unit, is corrected by deleting the day's line in history.
- **Unit remembered per product**: `harvest_product_units` stores `kg` or `unit` per code and is updated on every save; it is the default the next time that product is picked.
- **One row per day**: `UNIQUE (harvest_date, product_code)`.
- Controller `HarvestController` (`index`, `rows`, `saveRow`, `history`, `destroy`); models `Harvest`, `HarvestProductUnit`.

### Shop mode (2026-09-26)

Both logs have shop-floor screens for staff on the counter tablet, on the existing endpoints:

| Screen | URL | Module | Reads | Writes |
|---|---|---|---|---|
| Waste log | `/shop/fv/waste` | `resources/js/shop/fv-waste.js` | `fruit-veg.waste.rows`, `fruit-veg.waste.search` | `fruit-veg.waste.entry` |
| Harvest | `/shop/fv/harvest` | `resources/js/shop/fv-harvest.js` | `fruit-veg.harvest.rows` | `fruit-veg.harvest.save-row` |

Both require `fruit_veg.operate` only — the Home tile previously asked for `fruit_veg.manage` and opened the office availability page, which is why shop-floor staff could not reach either log. The two screens share a segmented nav; Availability and F&V labels join it when those screens exist.

**The two write semantics are opposite, and the screens differ because of it.** Waste *replaces* the day's row, so the Shop screen adds client-side and sends today's total plus the new amount; a unit change therefore replaces rather than adds, and the screen says so before you tap Log. Harvest *accumulates*, so the Shop screen sends only the new amount and then re-reads, because the server also stamps the time and the user. Removing a waste entry is a save of zero; harvest corrections stay on the office history page.

After a successful harvest log, a product that has an active Zebra label gets a print card (cycle 19): copies default to the amount just logged, rounded — 4.2 kg is four labels, a count maps one to one — with a stepper, a reminder of the label size, and Skip. Each Today row with a label also carries a printer button for a reprint, defaulting to everything logged so far. The print goes to the existing `zebra-labels.print` endpoint (`labels.print`, which employees hold) — no ZPL is handled in Shop code, and the controller rewrites `^PQ` so N copies is one job. A failed print keeps the card open with the printer's message so it can be retried; the harvest entry is saved before the offer appears, so skipping or failing a print never loses the log. Products without a label behave exactly as before.

The rows endpoint returns `logged_unit` — the unit today's row is actually in, or null when nothing is logged — which is not always the product's remembered preference. The Shop screen locks its kg/units switch to it and explains why, so staff meet the refusal above only if another till logged the product first; the screen then re-reads and the lock catches up.

The Shop harvest screen lists **recent picks** by default — the same set the office page shows as rows, i.e. anything harvested in the last 30 days plus anything logged today — and searching reaches Jon's whole range, matching the office page's "Add a product" search. Logging a product found by search promotes it to a recent pick immediately, because the save is followed by a re-read. With no harvest in the last 30 days the screen shows "Nothing harvested recently" and points at the search, as the office page does.

`fruit-veg.product-image` takes an optional `?w=`, honoured for **112** and **224** only (`ProductThumbnailService::SIZES`); anything else is ignored rather than refused, so the office pages, which pass no `w`, get the stored blob byte-for-byte as before. A size returns a square JPEG at quality 80, cached on the `local` disk at `fv-thumbs/<md5(code)>-<size>-<md5(blob)>.jpg`. Writing a new thumbnail for a product and size deletes the older files for that same product and size, so a replaced photo leaves no orphan behind. That sweep only runs when something is written, so a product whose photo never changes again would keep an orphan it already has; `fruit-veg:prune-thumbnails` walks the whole folder and deletes every file that does not match a current photo (F&V products plus Jon's), and is scheduled weekly on Sunday at 05:30. **The cache folder belongs to the web server**, so a shell run as another user cannot delete from it — the command says so and exits non-zero. The reliable path is the **Tidy thumbnail cache** button on the F&V manage page (`fruit-veg.thumbnails.prune`, `fruit_veg.manage`), which runs the same prune inside a web request. The blob's hash is in the key, so replacing a product photo can never serve the old thumbnail: the new blob hashes to a new key and the stale file is simply never asked for again, so there is normally nothing to clear. Nothing in the folder is authoritative and it rebuilds on demand if emptied — but note the web server creates it, so on a normal deployment it is owned by `www-data` and removing it needs `sudo rm -rf storage/app/private/fv-thumbs`, not a plain `rm`. A blob the encoder cannot read, or a host without GD, falls back to the full image rather than failing. The office pages can adopt `?w=224` whenever someone wants to.

A thumbnail request may also carry `?v=` — the first 8 hex of the photo's md5, which the rows endpoints put in `image_url`. When `v` matches the stored photo the response is `Cache-Control: public, max-age=604800, immutable`, so a warm screen re-opens with no image requests at all; the same header goes on the 304, so a client that revalidates once is not dropped back to asking every time. Replacing a photo changes `v`, so the browser asks for a different URL rather than being told a stale one is still good. A `v` that does not match is treated as absent and the current thumbnail is served with the short-lived headers, so a guessed or stale link can never pin a picture for a week. Versioning applies to thumbnails only: the full-size URL the office pages use carries no hash, so a long lifetime there could pin a replaced photo.

Both Shop screens show the product picture on every choice tile and Today row that has one, and a carrot placeholder where there is none. The pictures are the ones the office pages already show: `PRODUCTS.IMAGE`, served by `fruit-veg.product-image`. The rows endpoints carry `image_url` — the route URL when the product has a blob, `null` when it does not — so a product with no picture is never requested at all. That matters because the route answers `200 image/png` either way, returning a 1x1 transparent PNG for a missing image, so the client cannot tell the two apart from the response. The blob is already loaded by the product query, so the check costs no extra query.

Waste reasons are not recorded — there is no column for them. The design mock shows a Reason step; adding it is a migration and a later cycle.

`fruit-veg.waste.rows` and `fruit-veg.harvest.rows` are read-only JSON views of exactly what the office pages render (harvest without the Zebra label payloads). The office pages and these endpoints share the extracted `WasteController::rowsFor()` and `HarvestController::dataFor()`.

**Both controllers use `whereDate()` for day lookups.** Comparing a `date`-cast column against a `Y-m-d` string works on MySQL, which coerces, but not on SQLite, which compares `'2026-09-26 00:00:00'` as a string and misses — so `updateOrCreate`/`firstOrNew` would create a duplicate and trip the unique index. Range predicates (`>=`) are unaffected and are left alone.

## Technical Implementation

### Database Structure

#### POS Database Integration
```sql
-- Controls which products appear on the till (POS Database)
PRODUCTS_CAT (
    PRODUCT VARCHAR(255) PRIMARY KEY,  -- Links to PRODUCTS.ID
    CATORDER INT                       -- Display order on till (nullable)
)
```

**Note:** As of August 2025, CATORDER is set to NULL for new products to enable alphabetical sorting by product name. Products on the till are automatically sorted alphabetically rather than by CATORDER values. Manual ordering functionality is preserved for future implementation.

#### F&V Specific Tables (Laravel Database)
```sql
-- Countries master data for origin labeling
CREATE TABLE countries (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    code VARCHAR(3) NOT NULL UNIQUE,
    sort_order INT DEFAULT 0,
    created_at TIMESTAMP,
    updated_at TIMESTAMP
);

-- Vegetable/Fruit quality classes
CREATE TABLE veg_classes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(50) NOT NULL, -- 'Extra', 'I', 'II', 'III'
    description VARCHAR(255),
    sort_order INT DEFAULT 0,
    created_at TIMESTAMP,
    updated_at TIMESTAMP
);

-- Unit types for produce (kg, each, bunch, etc.)
CREATE TABLE veg_units (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL, -- 'kilogram', 'each', 'bunch'
    abbreviation VARCHAR(10) NOT NULL, -- 'kg', 'ea', 'bn'
    plural_name VARCHAR(100), -- 'kilograms', 'each', 'bunches'
    sort_order INT DEFAULT 0,
    created_at TIMESTAMP,
    updated_at TIMESTAMP
);

-- Product details linking to countries, classes, and units
CREATE TABLE veg_details (
    id INT AUTO_INCREMENT PRIMARY KEY,
    product_code VARCHAR(255) NOT NULL UNIQUE,
    country_id INT,
    class_id INT,
    unit_id INT,
    created_at TIMESTAMP,
    updated_at TIMESTAMP,
    FOREIGN KEY (country_id) REFERENCES countries(id),
    FOREIGN KEY (class_id) REFERENCES veg_classes(id),
    FOREIGN KEY (unit_id) REFERENCES veg_units(id),
    INDEX idx_product_code (product_code)
);

-- Activity tracking for audit trail (without modifying POS database)
CREATE TABLE product_activity_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    product_id VARCHAR(255) NOT NULL,
    product_code VARCHAR(255) NOT NULL,
    activity_type VARCHAR(50) NOT NULL, -- 'added_to_till', 'removed_from_till'
    category VARCHAR(50), -- 'fruit_veg', 'coffee', etc.
    old_value JSON,
    new_value JSON,
    user_id INT,
    created_at TIMESTAMP,
    updated_at TIMESTAMP,
    INDEX idx_product_activity (product_id),
    INDEX idx_activity_type (activity_type),
    INDEX idx_category (category),
    INDEX idx_created_at (created_at)
);

-- Legacy table for availability (being phased out)
CREATE TABLE veg_availability (
    id INT AUTO_INCREMENT PRIMARY KEY,
    product_code VARCHAR(255) NOT NULL UNIQUE,
    is_available BOOLEAN DEFAULT FALSE,
    current_price DECIMAL(10,4),
    created_at TIMESTAMP,
    updated_at TIMESTAMP
);

-- Audit trail for price changes
CREATE TABLE veg_price_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    product_code VARCHAR(255) NOT NULL,
    old_price DECIMAL(10,4),
    new_price DECIMAL(10,4),
    changed_by INT,
    changed_at TIMESTAMP,
    created_at TIMESTAMP,
    updated_at TIMESTAMP
);

-- Print queue for labels needing to be printed
CREATE TABLE veg_print_queue (
    id INT AUTO_INCREMENT PRIMARY KEY,
    product_code VARCHAR(255) NOT NULL UNIQUE,
    reason VARCHAR(255), -- 'price_change', 'marked_available', 'unit_updated', 'class_updated', 'country_updated', etc.
    added_at TIMESTAMP,
    created_at TIMESTAMP,
    updated_at TIMESTAMP
);

-- Waste log (records-only; one editable row per product per day)
CREATE TABLE fv_waste_logs (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    waste_date DATE NOT NULL,
    product_code VARCHAR(255) NOT NULL, -- POS Product CODE; cross-connection, no FK
    product_name VARCHAR(255) NOT NULL, -- snapshot at entry time
    quantity DECIMAL(10,2) NOT NULL,
    unit VARCHAR(20) DEFAULT 'kg',      -- 'kg' | 'unit'
    unit_price DECIMAL(10,2),           -- € snapshot for stable historical totals
    value DECIMAL(10,2),                -- qty * unit_price when unit matches priced unit, else NULL
    created_by BIGINT,                  -- FK -> users.id (null on delete)
    created_at TIMESTAMP,
    updated_at TIMESTAMP,
    UNIQUE KEY (waste_date, product_code),
    INDEX idx_product_code (product_code),
    INDEX idx_waste_date (waste_date)
);
```

#### POS Database Tables (Read-Only)
- **PRODUCTS**: Main product data (name, code, price, category, images with BLOB IMAGE field)
- **CATEGORIES**: Product categories (SUB1=Fruits, SUB2=Vegetables, SUB3=Veg Barcoded)

### Models

#### VegPrintQueue
```php
// Static helper methods for queue management
VegPrintQueue::addToQueue($productCode, $reason);
VegPrintQueue::removeFromQueue($productCode);
VegPrintQueue::getQueuedProductCodes();
VegPrintQueue::clearQueue();

#### VegLabelPrintBatch
- Records every printed batch so we can audit clears and restore the last set of labels.
- Schema columns: `id`, `product_codes` (JSON array), `product_count`, `printed_at`, `restored_at`, `user_id`, timestamps.
- `VegLabelPrintBatch::latest('printed_at')->first()` is used by the UI to surface the last printable group.
```

#### Product (Enhanced)
```php
// Image handling methods
$product->hasImage();
$product->getImageThumbnailAttribute();
$product->getGrossPrice(); // Price including VAT
```

#### VegDetails
```php
// Relationships to countries, units, classes and product data
$vegDetails->country;       // Country relationship
$vegDetails->vegUnit;       // Unit relationship  
$vegDetails->vegClass;      // Class relationship
$vegDetails->product;       // Product relationship (cross-database)

// Accessor methods for backward compatibility
$vegDetails->getUnitNameAttribute();  // Returns unit abbreviation or 'kg'
$vegDetails->getClassNameAttribute(); // Returns class name or empty string
```

#### Country Model
```php
// Master data for country of origin
Country::orderBy('name')->get();
```

#### VegUnit Model  
```php
// Unit types (kg, each, bunch, punnet, bag)
VegUnit::orderBy('sort_order')->get();
```

#### VegClass Model
```php
// Quality classes (Extra, I, II, III)
VegClass::orderBy('sort_order')->get();
```

#### WasteLog Model
```php
// One row per (waste_date, product_code); Laravel DB ('mysql' connection)
WasteLog::UNITS;            // ['kg', 'unit']
$wasteLog->product;         // POS Product relationship (cross-database, by CODE)
$wasteLog->creator;         // User who recorded the entry
// quantity/unit_price/value cast decimal:2; product_name + unit_price snapshotted at save time
```

### Controller Methods

#### FruitVegController Key Methods

**Dashboard & Statistics**
- `index()` - Main F&V dashboard with statistics and recently added products
- `getAvailableCount()` - Helper for availability counts
- `getFeaturedAvailableProducts()` - Get featured products for dashboard display

**Combined Management Interface**
- `manage()` - Unified availability and price management with pagination
- `toggleAvailability()` - Toggle single product availability
- `bulkAvailability()` - Bulk update multiple products
- `searchProducts()` - AJAX search endpoint with performance optimizations

**Legacy Availability Management**
- `availability()` - Original availability page (still available)

**Price Management**
- `prices()` - Price management interface
- `updatePrice()` - Update individual product prices

**Label System**
- `labels()` - Label printing interface
- `previewLabels()` - Label preview functionality
- `printLabels()` - Print queued labels, record batch, and clear queue automatically
- `markLabelsPrinted()` - Clear items from print queue
- `restoreLastPrintedBatch()` - Requeue the most recent printed batch for re-printing

**Sales Analytics (Enhanced 2025)**
- `sales()` - Enhanced sales dashboard with advanced navigation and overview chart
- `getSalesData()` - Optimized AJAX endpoint for sales data with smart date defaults
- `getProductDailySales()` - Daily sales breakdown for individual products with chart data
  - Returns structured JSON with daily sales data optimized for Chart.js
  - Includes product summary statistics (total units, revenue, days with sales, averages)
  - Supports both pre-aggregated and live POS data fallback
  - Used by expandable product rows for individual product charts

**Product Data Management**
- `editProduct()` - Comprehensive product edit interface with tabbed layout
- `updateProductImage()` - Handle image uploads with binary storage
- `updateDisplay()` - Update product display names
- `updateCountry()` - Update country of origin
- `updateUnit()` - Update product unit type
- `updateClass()` - Update product quality class
- `getCountries()` - Country dropdown data
- `getUnits()` - Unit dropdown data
- `getClasses()` - Class dropdown data
- `productImage()` - Serve product images from database with cache headers

### Routes

All F&V routes are grouped under `/fruit-veg` prefix:

```php
Route::prefix('fruit-veg')->name('fruit-veg.')->group(function () {
    Route::get('/', [FruitVegController::class, 'index'])->name('index');
    Route::get('/manage', [FruitVegController::class, 'manage'])->name('manage'); // Combined interface
    Route::get('/availability', [FruitVegController::class, 'availability'])->name('availability');
    Route::post('/availability/toggle', [FruitVegController::class, 'toggleAvailability'])->name('availability.toggle');
    Route::post('/availability/bulk', [FruitVegController::class, 'bulkAvailability'])->name('availability.bulk');
    Route::get('/prices', [FruitVegController::class, 'prices'])->name('prices');
    Route::post('/prices/update', [FruitVegController::class, 'updatePrice'])->name('prices.update');
    Route::get('/labels', [FruitVegController::class, 'labels'])->name('labels');
    Route::get('/labels/preview', [FruitVegController::class, 'previewLabels'])->name('labels.preview');
    Route::post('/labels/print', [FruitVegController::class, 'printLabels'])->name('labels.print');
    Route::post('/labels/printed', [FruitVegController::class, 'markLabelsPrinted'])->name('labels.printed');
    Route::post('/labels/restore-last', [FruitVegController::class, 'restoreLastPrintedBatch'])->name('labels.restore-last');
    Route::post('/display/update', [FruitVegController::class, 'updateDisplay'])->name('display.update');
    Route::post('/country/update', [FruitVegController::class, 'updateCountry'])->name('country.update');
    Route::post('/unit/update', [FruitVegController::class, 'updateUnit'])->name('unit.update');
    Route::post('/class/update', [FruitVegController::class, 'updateClass'])->name('class.update');
    Route::get('/countries', [FruitVegController::class, 'getCountries'])->name('countries');
    Route::get('/units', [FruitVegController::class, 'getUnits'])->name('units');
    Route::get('/classes', [FruitVegController::class, 'getClasses'])->name('classes');
    Route::get('/search', [FruitVegController::class, 'searchProducts'])->name('search');
    Route::get('/product-image/{code}', [FruitVegController::class, 'productImage'])->name('product-image');
    Route::get('/product/{code}', [FruitVegController::class, 'editProduct'])->name('product.edit');
    Route::post('/product/{code}/update-image', [FruitVegController::class, 'updateProductImage'])->name('product.update-image');
    Route::get('/sales', [FruitVegController::class, 'sales'])->name('sales');
    Route::get('/sales/data', [FruitVegController::class, 'getSalesData'])->name('sales.data');
    Route::get('/sales/product/{code}/daily', [FruitVegController::class, 'getProductDailySales'])->name('sales.product.daily');
});
```

## User Interface

### Availability Management Page
- **Compact 6-column layout** optimized for mobile and desktop
- **Real-time search** with 500ms debounce
- **Advanced filters** for category and availability status
- **Bulk selection** with checkbox controls
- **Inline editing** for display names and country of origin
- **Product thumbnails** with fallback placeholders
- **Pagination** with "Load More" functionality (50 products per page)

### UI Components
- **Alpine.js** for reactive interface components
- **AJAX-powered** search and updates without page refreshes
- **Visual feedback** with success/error notifications
- **Mobile-responsive** design with Tailwind CSS
- **Tabbed Interface** for product edit pages (with known compatibility issues)
- **Live HTML Preview** for display name editing with entity conversion
- **Image Upload** with drag-and-drop and real-time preview

## Performance Optimizations

### Sales Analytics Performance (NEW! 🚀)
- **Revolutionary Speed Improvement**: 100x+ faster sales queries using pre-aggregated data
- **OptimizedSalesRepository Integration**: Replaced slow cross-database queries with blazing-fast pre-computed summaries
- **Performance Metrics**:
  - F&V Sales Stats: ~14ms (previously 5-10 seconds) = **357x faster**
  - Daily Sales Charts: ~1ms (previously 15+ seconds) = **13,513x faster**
  - Top Products: ~1ms (previously 10+ seconds) = **7,117x faster**
  - Full Sales Data: ~2ms (previously 30+ seconds) = **18,071x faster**
- **Pre-aggregated Tables**: Uses `sales_daily_summary` table with optimized indexes
- **Sub-Second Response Times**: Complete F&V analytics dashboard loads in under 30ms
- **100% Data Accuracy**: Validated against original POS data with comprehensive validation system

### Database Queries
- **N+1 Query Prevention**: Batch loading of price records to avoid individual queries per product
- **Database-level Filtering**: Visibility filters applied at query level before pagination
- **Eager loading** relationships to prevent additional N+1 queries
- **Indexed searches** on product codes and names
- **Efficient Pagination** with offset/limit handling up to 50 products per load
- **Optimized EXISTS queries** replaced with IN/NOT IN clauses for better cross-database performance

### Frontend Performance
- **Debounced search** to prevent excessive API calls (500ms delay)
- **Progressive loading** with "Load More" functionality for seamless user experience
- **Image caching** with appropriate cache headers (24-hour cache)
- **Optimized JavaScript** with minimal DOM manipulation and efficient state management
- **Real-time Updates** without page refreshes using Alpine.js reactivity
- **Efficient Chart Management**: Individual product charts created/destroyed on-demand
  - Chart instances stored in `productCharts` object for lifecycle management
  - Raw chart data cached in `dailySalesRawData` for instant recreation
  - Chart.js instances properly destroyed to prevent memory leaks
  - Compact chart configuration optimized for smaller display areas

## Workflow Examples

### Weekly Availability Update
1. Navigate to F&V Availability page
2. Use search/filters to find products for the week
3. Select multiple products using checkboxes
4. Click "Mark Available" for bulk update
5. Products automatically added to label print queue

### Price Updates
1. Go to F&V Prices page (shows only available products)
2. Update prices directly in the interface
3. Changes logged to price history
4. Products automatically added to print queue
5. Print new labels with updated prices

### Label Printing
1. Visit F&V Labels page
2. Review products needing labels
3. Preview labels before printing
4. Mark labels as printed to clear queue

### Individual Product Sales Analysis
1. Navigate to F&V Sales page
2. Browse products in the Product Sales Details table
3. Click the expand arrow (▼) next to any product name
4. View detailed daily sales breakdown with:
   - Summary statistics (total units, revenue, days with sales, daily average)
   - Interactive Chart.js visualization showing daily trends
   - Detailed daily sales table with trend bars
5. Collapse any product to free up screen space and chart resources
6. Multiple products can be expanded simultaneously for comparison

## Organic Certification Compliance

### Label Design Specifications
- **Layout**: 2 columns × 7 rows = 14 signs per A4 page, print margin 0 (the sheet carries its own padding)
- **Dimensions**: 32mm height per label with minimal borders
- **Spacing**: 0.5mm gaps between labels for easy cutting
- **Typography**: Modern font stack (Segoe UI, Roboto, Ubuntu, Helvetica Neue)
- **Product Names**: Left-aligned, auto-scaling 8pt-40pt for optimal space usage

### Required Label Information
- **Product name** (using NAME field, not DISPLAY)
- **Price per unit** with VAT (combined on single line)
- **Country of origin** (left-aligned on bottom row)
- **Quality class** (right-aligned on bottom row, same line as origin)

### Data Validation
- Country of origin required for all F&V products in print queue
- Unit type defaults to kilogram if not specified
- Quality class optional but recommended for certification
- Price validation ensures positive values
- Product NAME field used instead of DISPLAY field for cleaner labels

## Integration Points

### POS System Integration
- **Read-only access** to POS product data
- **Real-time price updates** reflected in availability management
- **Category mapping** for F&V product identification
- **Image serving** from POS database BLOB fields

### Laravel Application Integration
- **Authentication required** for all F&V operations
- **Audit logging** for price changes and availability updates
- **Print queue integration** with existing label system
- **Admin layout consistency** with rest of application

## Future Enhancements

### Planned Features
- **Seasonal availability templates** for recurring weekly patterns
- **Supplier price integration** for cost tracking
- **Sales performance analytics** for F&V products
- **Mobile scanning app** for quick availability updates
- **Batch import/export** for availability data

### Technical Improvements
- ✅ **Fixed Alpine.js/Blade conflicts** - Resolved ParseError issues with event handler escaping
- **Enhanced error handling** - Better debugging and troubleshooting documentation
- **Improved template reliability** - Systematic approach to template literal conflicts

### Recent Bug Fixes (2024-2025)
- **Price Update Restrictions**: Fixed issue preventing price updates for hidden products in manage screen
- **Alpine.js Scope Issues**: Resolved `$root` reference problems in nested components by implementing self-contained price editing
- **Inline Editing UX**: Added explicit save/cancel buttons for better user experience in price editing
- **ParseError Resolution**: Fixed "unexpected end of file" errors caused by Alpine.js `@error` directive conflicts with Blade compilation
- **Template Compatibility**: Resolved JavaScript template literal issues with Blade route generation
- **Compilation Stability**: Enhanced Blade template parsing for complex Alpine.js integrations
- **HTML Display Rendering**: Fixed display name rendering to properly show `<br>` tags and other HTML entities
- **SQL Query Optimization**: Fixed ordering errors when querying POS database tables
- **Image Upload Integration**: Implemented comprehensive image management with binary storage
- **Component Compatibility**: Identified and documented tab component slot access issues with working workarounds
- **Sales Table Rendering**: Fixed critical Alpine.js template structure preventing Product Sales Details from displaying
- **Chart Recursion Fix**: Resolved "too much recursion" error by storing Chart.js instance outside Alpine reactive scope
- **Table Template Structure**: Fixed nested template issues in x-for loops that prevented data rendering
- **Individual Product Charts**: Added Chart.js visualizations to expandable product rows in sales table
- **🔧 Image Upload Cache Persistence Fix (September 2025)**: Resolved issue where uploaded images appeared to upload but didn't persist visually due to browser caching
  - **Root Cause**: Images were successfully saving to POS database but 24-hour browser cache prevented updated images from displaying
  - **Transaction Management**: Added proper POS database transaction handling matching price update patterns
  - **Content-Type Detection**: Implemented automatic image format detection (PNG, JPEG, GIF, WebP) from binary data
  - **Cache-Busting**: Added timestamp-based cache invalidation with server-returned timestamps
  - **Error Handling**: Enhanced logging and rollback on failures with comprehensive debugging information
  - **Performance**: Reduced cache time to 5 minutes when cache-busting parameter present, maintains 24-hour cache otherwise

### Recent Feature Additions (2025)

#### Individual Product Sales Charts (January 2025)
- **Interactive Product-Level Analytics**: Each product in the sales table can be expanded to show individual daily sales charts
- **Chart.js Integration**: Compact 200px height charts with dual-axis display (revenue and units sold)
- **Smart Chart Management**: Automatic chart creation/destruction when expanding/collapsing products
- **Data Optimization**: Raw sales data cached for instant chart recreation on re-expansion
- **Mobile Responsive**: Charts work seamlessly in mobile expanded sections
- **Memory Efficient**: Chart instances properly destroyed to prevent memory leaks
- **Consistent Design**: Same visual styling as main overview chart but optimized for compact display
- **Error Handling**: Graceful fallback with error messages when charts fail to load
- **Performance Optimized**: Charts only created when needed, minimizing resource usage

### Recent Feature Additions (2024)

#### Product Detail Management (July 2024)
- **Complete Data Migration**: Moved countries, classes, and units from POS database to Laravel database
- **Self-Contained Migrations**: Database migrations with hardcoded reference data for deployment independence
- **Unit Editing**: Inline editing of unit types (kilogram, each, bunch, punnet, bag) in manage interface
- **Class Editing**: Quality class assignment (Extra, I, II, III) with inline editing
- **Relationship Loading**: Proper eager loading of vegDetails.country, vegDetails.vegUnit, vegDetails.vegClass
- **Alpine.js Event System**: Clean component communication using $dispatch for unit/class updates
- **API Endpoints**: RESTful endpoints for unit and class CRUD operations
- **Database Normalization**: Foreign key relationships with proper constraints and indexing

#### Combined Management Interface (July 2024)
- **Unified Availability & Price Management**: Single screen combining previously separate functions
- **Performance Optimized**: Fixed N+1 query issues with batch loading of price records
- **Database-level Filtering**: Availability filters now applied at query level for better performance
- **Progressive Loading**: Pagination with "Load More" functionality for seamless browsing
- **Real-time Dashboard Updates**: Products appear/disappear on main dashboard immediately when added/removed

#### Enhanced Dashboard Experience
- **Recently Added to Till Section**: Replaced static featured products with dynamic recently added display
- **Real-time Updates**: Live addition/removal with smooth CSS animations
- **Activity Tracking**: Complete audit trail stored in Laravel database without modifying POS
- **Instant Visibility**: Products appear on dashboard immediately when added via search
- **Filter Persistence**: User selections maintained across navigation
- **Proper HTML Rendering**: Fixed display name rendering to show `<br>` tags and entities correctly

#### Comprehensive Product Edit Interface
- Full product management page with tabbed layout
- Image upload functionality with binary database storage
- Live HTML preview for display name editing
- Price management with history tracking
- Country of origin selection with validation
- **Sales History Tab**: Full sales analytics matching general products functionality
  - Interactive time period selection (4m, 6m, 12m, YTD)
  - Dynamic sales charts with Chart.js integration
  - Sales statistics cards (total, average, current month, trend)
  - Monthly sales table with trend indicators
  - AJAX-powered data loading without page refresh
- Real-time AJAX form submissions without page refresh

#### Enhanced Image Management (Updated January 2026)
- Direct image upload to POS database IMAGE field with transaction-safe operations
- Real-time image preview before upload with drag-and-drop support
- **Image Resize**: Automatically resized to 128x128 pixels (maintains aspect ratio, no upscaling)
- **Supported Formats**: JPEG, PNG, GIF (max 2MB)
- **Intelligent Cache Management**: 24-hour cache normally, 5-minute cache with cache-busting for immediate updates
- **Automatic Content-Type Detection**: Serves images with correct MIME types (PNG, JPEG, GIF, WebP) detected from binary data
- **Cache-Busting Integration**: Server-returned timestamps ensure immediate visibility of uploaded images
- **Robust Error Handling**: Comprehensive logging and rollback on upload failures
- Fallback transparent PNG for products without images
- Image update triggers automatic addition to print queue
- **Transaction Management**: Uses same pattern as price updates with explicit POS database transactions

#### Modern Label System Redesign (July 2024)
- **Increased Density**: Changed from 4×4 to 2×8 layout for 16 labels per page
- **Professional Typography**: Upgraded from Arial to modern font stack (Segoe UI, Roboto, Ubuntu)
- **Optimized Spacing**: Reduced gaps from 5mm to 0.5mm for minimal cutting
- **Smart Text Scaling**: Auto-scaling product names (8pt-40pt) based on content length
- **Cleaner Data**: Use product NAME instead of DISPLAY field to avoid HTML formatting issues
- **Compact Layout**: Combined price with unit on same line, origin and class on shared row
- **Removed Organic Badge**: Simplified design by removing certification badge element
- **Enhanced Readability**: Left-aligned product names with improved letter spacing

### Planned Enhancements
- **Real-time updates** using WebSockets for multi-user environments
- **Advanced image processing** for better thumbnail generation
- **API endpoints** for mobile app integration
- **Caching layer** for frequently accessed product data
- **Tab component fix**: Resolve Laravel slot system compatibility for proper tab functionality

## Technical Issues

### 🚨 Known Component Compatibility Issues

#### Tab Component Slot Access Problems
**Status**: Unresolved - Workaround Implemented

**Symptoms**:
- Product edit page tabs display navigation but show "No content provided for [tab name] tab"
- Content properly defined in `<x-slot name="tabname">` sections is not rendering
- Issue affects both Products show page and Fruit-Veg product edit page

**Root Cause**: 
Laravel's slot system compatibility issue with the `<x-tab-group>` component's slot access pattern. The component cannot access named slots using dynamic slot names.

**Affected Code Pattern**:
```blade
<!-- This doesn't work in current Laravel version -->
@if(isset($slots[$tab['id']]))
    {{ $slots[$tab['id']] }}
@endif
```

**Attempted Solutions**:
1. Modified slot access pattern to `@if($slot = $slots[$tab['id']] ?? null)`
2. Verified exact slot name matching between tab definitions and slot names
3. Tested minimal component implementation

**Working Workaround**: 
Direct Alpine.js implementation bypassing Laravel's slot system:
```blade
<div x-data="{ activeTab: 0 }" class="w-full">
    <!-- Tab Navigation -->
    <div class="border-b border-gray-200">
        <nav class="-mb-px flex space-x-8">
            <button @click="activeTab = 0" 
                    :class="activeTab === 0 ? 'border-indigo-500 text-indigo-600' : 'border-transparent text-gray-500'">
                Overview
            </button>
        </nav>
    </div>
    <!-- Tab Content -->
    <div class="mt-4">
        <div x-show="activeTab === 0" x-transition>
            Content here
        </div>
    </div>
</div>
```

**Current Status**: 
- Product edit page implemented with working Alpine.js solution
- Products show page still uses broken tab component
- Need system-wide solution for tab component compatibility

### 🔧 Template Rendering Issues

#### HTML Entity Display Problems
**Status**: Resolved

**Issue**: Product display names with HTML entities (like `<br>` tags) not rendering correctly

**Solution**: 
```blade
<!-- ❌ Before - showed raw HTML -->
{{ strip_tags(html_entity_decode($product->DISPLAY)) }}

<!-- ✅ After - renders HTML properly -->
{!! nl2br(html_entity_decode($product->DISPLAY)) !!}
```

#### SQL Ordering Errors
**Status**: Resolved

**Issue**: `Unknown column 'updated_at' in 'ORDER BY'` when ordering POS database results

**Solution**: Changed ordering from non-existent `updated_at` column to `NAME` column

## Troubleshooting

### Common Issues

**Products Not Appearing in Search**
- Verify product belongs to F&V categories (SUB1, SUB2, SUB3)
- Check database connection to POS system
- Confirm product has valid CODE field

**Images Not Loading**
- Check product has IMAGE data in POS database
- Verify image serving route is accessible
- Clear browser cache if images appear corrupted

**Price Updates Not Saving**
- Ensure product is marked as available first
- Check numeric validation (positive values only)
- Verify user has proper authentication

**Labels Not Generating**
- Confirm country of origin is set for organic products
- Check print queue contains the product
- Verify VegDetails relationship exists

**Class Dropdown Not Working** (Fixed 2025-09-04)
- Issue: Validation rule mismatch between `VegClass` model primary key (`ID` uppercase) and validation rule (`id` lowercase)
- Solution: Updated validation rule to use `exists:App\Models\VegClass,ID` (uppercase)
- Added `id` accessor to VegClass model for template compatibility

**Unit Dropdown Showing Wrong Options** (Fixed 2025-09-04)
- Issue: VegUnit model incorrectly used main database instead of POS database
- Showed 5 units (kg, each, bunch, punnet, bag) when POS only has 2 (kg, each)
- Solution: Created new `PosUnit` model connecting to POS database `units` table
- Updated `VegDetails` relationship and controller to use `PosUnit`
- Ensures data consistency with POS system

**Same Product Listed Twice on the F&V Order** (Fixed 2026-12-05)
- Issue: `sales_daily_summary` stores the product's name, code and category as they were on each day. The order's totals were grouped by all of them, so a product renamed inside the sales period came back as two rows, each with part of its sales and its own suggested quantity
- Solution: `OptimizedSalesRepository::getFruitVegOrderTotals()` groups by `product_id` only; the weekly graph query does the same; name and category group come from the live product
- Rule: never group `sales_daily_summary` by `product_name`, `product_code` or `category_id` when one row per product is wanted. Other `OptimizedSalesRepository` methods (F&V sales dashboard) and the destock review still do

### Database Maintenance
```sql
-- Clean up old price history (optional)
DELETE FROM veg_price_history WHERE changed_at < DATE_SUB(NOW(), INTERVAL 1 YEAR);

-- Reset availability for new season
UPDATE veg_availability SET is_available = FALSE WHERE updated_at < DATE_SUB(NOW(), INTERVAL 1 MONTH);

-- Clear print queue
TRUNCATE TABLE veg_print_queue;
```

## Security Considerations

### Access Control
- All F&V routes require authentication
- Price change logging includes user identification
- CSRF protection on all POST requests

### Data Validation
- Input sanitization on all user inputs
- Numeric validation for prices and IDs
- SQL injection prevention through Eloquent ORM

### Image Serving
- Content-Type validation for served images
- Cache control headers to prevent abuse
- Fallback handling for missing images
