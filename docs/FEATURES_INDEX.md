# Features Index

This document provides a comprehensive overview of all features in the OSManager CL application, organized by category.

**Quick Navigation:**
- [Product Management](#product-management)
- [Stock Management](#stock-management)
- [Kitchen Management](#kitchen-management)
- [Supplier Management](#supplier-management)
- [Order Management](#order-management)
- [Voucher Management](#voucher-management)
- [Customer Accounts](#customer-accounts)
- [Financial Systems](#financial-systems)
- [Analytics & Reporting](#analytics--reporting)
- [POS Integration](#pos-integration)
- [Staff Procedures](#staff-procedures)
- [User Management](#user-management)
- [AI & Automation](#ai--automation)

---

## Product Management

### Auto-Barcode Suggestion System
Comprehensive, configuration-driven barcode suggestion system for streamlined product creation.
- **Multi-Category Support**: Coffee Fresh, Fruit, Vegetables, Bakery, Zero Waste Food, and Lunches
- **Smart Numbering Logic**: Fill gaps or increment based on category-specific rules
- **Global Uniqueness**: Prevents barcode conflicts across all categories
- **Category-Specific URLs**: Direct links for each category (e.g., `/products/create?category=081`)
- **User-Friendly Interface**: Visual indicators, descriptions, and override capability
- **Configuration-Driven**: Easy to add new categories via `config/barcode_patterns.php`

📖 [Auto-Barcode Suggestion System Documentation](./features/barcode-suggestion-system.md)

### Product Search Bar (`x-product-search`)
One reusable Blade component and one JSON endpoint (`GET /api/products/search`) for finding products anywhere in the app.
- **Two Modes**: `picker` (dropdown, select one product, page reacts via `product-search:selected`) and `list` (full results table, used by `/products`)
- **Fast**: ~40–95 ms server time on the live POS DB; stocked filter via `JOIN stocking`, two-phase hydration
- **Word-Order Independent**: "chocolatemakers fruit" finds "Chocolatemakers forest fruit milk chocolate 100 gram"; ranked exact code → name prefix → phrase → word starts
- **Typo Tolerant**: "chocolatmakers friut" is corrected against a cached vocabulary of product-name words and the UI says "Showing results for …"
- **Thumbnails**: POS blob first, then Udea / Independent CDN, with a placeholder fallback
- **Barcode Scanner Ready**: Enter commits the top match; optional camera button
- **Test Page**: `/products/search-test` shows both modes and per-request `took_ms`

📖 [Product Search Documentation](./features/product-search.md)

### Barcode Editing
Safe barcode modification for correcting scanner errors.
- **Safety Warnings**: Clear indication of affected records before changes
- **Transaction Safety**: All updates wrapped in database transaction
- **Comprehensive Updates**: Automatically updates supplier links, stocking, labels, and metadata
- **Audit Trail**: Tracks changes in label_logs with old/new values
- **Validation**: Ensures new barcode is unique across products

📖 [Product Management Documentation](./features/product-management.md#barcode-editing-feature-2025-08-07)

### Alternate Barcode (NEW! 2026-01)
Create linked product copies when suppliers change packaging barcodes.
- **Supplier Link Transfer**: Moves (not copies) supplier connection to new product
- **Complete Data Copy**: All product details, stocking, till visibility inherited
- **Name Uniqueness**: Auto-appends `[alt]` suffix (editable after creation)
- **Expandable UI**: Minimal footprint panel at bottom of edit page
- **Camera Scanning** (NEW! 2026-04-17): Green camera button next to the "New Barcode" input fills the field from a live phone-camera scan; auto-stops when the panel is collapsed (HTTPS required)

📖 [Product Management Documentation](./features/product-management.md#alternate-barcode-feature-2026-01)

### Categories Management System
Universal category management interface for all product categories.
- **Universal Interface**: Manage any category with consistent tools
- **Sales Analytics**: Pre-aggregated data for instant performance metrics
- **Till Visibility Control**: Toggle products on/off POS per category
- **Category Visibility Management** (NEW! 2026-01-14): Toggle which categories appear in dropdown filters
  - Eye icon toggle on category cards for instant visibility changes
  - "Show hidden categories" checkbox on Products page
  - Visible/hidden count stats in Categories header
- **Product Management**: Inline editing of prices and display names
- **Stock Display & Editing** (NEW! 2026-01-20): View and edit stock levels directly from category products page
  - "Show Stock" toggle to display stock column
  - Click-to-edit inline stock values with adaptive decimal display
  - Automatic formatting: decimals for liquids, whole numbers for regular items
- **Subcategory Support**: Navigate category hierarchies
- **Search & Filter**: Find products and categories quickly

📖 [Categories Management Documentation](./features/categories-management.md)

### Product Management
Comprehensive product catalog management with unified edit page consolidating all product features.
- **Consolidated Product Page** (NEW! 2026-04-16): Show page merged into edit page — single page for all product management with show route redirecting to edit
- **Quick Stats Bar** (NEW! 2026-04-16): Stock level with inline edit, stocking status AJAX toggle, min stock override (admin/manager), VAT rate badge — all on the edit page
- **Sales History Collapsible** (NEW! 2026-04-16): Collapsible sales chart section on edit page with Chart.js, time period selection, stats cards, and monthly table
- **Supplier Product Images** (NEW! 2026-04-16): Product images from Udea, Udea Frozen, and Independent displayed on edit and create pages using cached image resolution
- **Label Management Buttons** (NEW! 2026-04-16): Requeue Label and Print Label buttons in product edit header
- **Kitchen Toggle** (NEW! 2026-04-16): Kitchen product toggle button on product edit page and delivery show page
- **Real-time Barcode Validation** (NEW! 2025-11-01): Instant duplicate detection when creating products with direct links to edit existing products
- **Supplier Link Duplicate Prevention** (NEW! 2025-11-01): Real-time warning and override system for duplicate supplier codes with full audit trail
- **Inline Editing**: Edit product names, tax categories, prices, and costs directly from product edit page
- **Stock Editing**: Inline stock editing on products list and edit pages with 2 decimal precision (arrow keys increment by 1)
- **Stocking Management**: AJAX toggle for products in/out of stock management with visual badge indicators
- **Delivery Integration**: Create products directly from delivery items with pre-populated data and supplier images
- **Smart Navigation**: Context-aware navigation maintaining delivery workflow state
- **Validation & Error Handling**: Robust form validation with user-friendly error messages
- **Lazy-Loaded Sales Data** (NEW! 2026-01-22): Sales history loads asynchronously for instant page rendering
- **Detailed Sales History Modal** (NEW! 2026-01-22): Interactive drill-down from weekly → daily → transaction level views
- **Image Upload at Creation** (NEW! 2026-03-16): Upload product image during creation with client-side preview

📖 [Product Management Documentation](./features/product-management.md)

### Label System with Barcode Scanner
Complete label printing system with integrated barcode scanning for quick product queue management.
- **Scan to Label Modal**: Instant barcode scanning interface with auto-focus and real-time feedback
- **Scanner-Optimized Layout**: Prominent scan button in page header, compact stats, streamlined interface
- **Queue Management**: Live counter showing products in labels queue with session tracking
- **Touch-Free Workflow**: Virtual keyboard suppression and automatic focus management for continuous scanning
- **Keyboard Toggle** (NEW! 2026-01-24): Toggle button to show/hide virtual keyboard for manual barcode entry when needed
- **Filter by Add Method**: Select labels by how they were added (New Products, Price Updates, Scanned/Re-queued) with visual indicators and real-time counts
- **F&V Queue Indicators** (NEW! 2026-03-18): Products on the print list are visually highlighted with amber row background and checkmark badge on the F&V manage page

📖 [Label System Documentation](./features/label-system.md)

### Barcode Scanner (NEW! 2026-03-10)
Live camera barcode scanning for product lookup on mobile devices.
- **Live Camera Feed**: Real-time barcode detection using phone camera via `html5-qrcode`
- **Multi-Format Support**: EAN-13, EAN-8, UPC-A, UPC-E, Code-128
- **Product Lookup**: Scanned barcodes auto-lookup against POS database showing name, code, price
- **Manual Input**: Text field fallback for typed/pasted barcodes
- **Scan History**: Session-based log of all scanned barcodes and results
- **HTTPS Required**: Uses camera API which requires secure context on mobile

### Label Translation System (NEW! 2026-03-09)
AI-powered label translation for imported products using phone camera capture and Zebra thermal printing.
- **Camera Capture**: Snap photos of foreign-language labels directly from mobile Chrome
- **AI Translation**: Google Gemini 2.5 Flash translates labels and generates ZPL printer code
- **Allergen Highlighting**: 14 EU allergens emphasised in CAPS for HSE compliance
- **Zebra Printing**: Direct print to networked Zebra GX430t via CUPS/IPP
- **Image Optimization**: Client-side resize to 1600px before upload (JPEG 85%), plus server-side resize to 1200px before API call
- **ZPL Code Viewer**: Collapsible dropdown to inspect raw ZPL code on the review step
- **Dynamic Label Layout**: Word-wrap-aware line estimation with auto-fit scaling prevents text overlap; compact product name maximises content space
- **EU Nutrition Compliance**: Nutrition values include "Per 100g/100ml" reference quantity as required by EU food labelling regulations
- **Print Step Adjustments**: Label size and text scale controls available directly on the print step for quick reprints
- **Delivery Auto-Printing** (UPDATED! 2026-09-09): Bulk-print translated labels for scanned products from the delivery match page. A `delivery_label_prints` ledger records every batch **before** the job reaches CUPS, so a press only prints `scanned − already printed` — pressing Print twice no longer reprints the whole delivery. Already-printed products sit behind a disclosure for explicit reprints, and the last batch can be undone (`deliveries.manage`)
- **Per-Translation Auto-Print Toggle**: Controls inclusion in delivery printing, on the Translated Labels tab. A new translation **inherits** the toggle from the product's previous one rather than defaulting to on
- **Printer Queue** (NEW! 2026-09-09): Live view of the jobs queued on the printer host (`lpstat -h`), with per-job Cancel and Cancel all. The spool lives on `ZEBRA_PRINTER_HOST`, **not** the web server — clearing the local CUPS queue has no effect on stuck label jobs

📖 [Label Translation System Documentation](./features/label-translation-system.md)

### Zebra Label Storage (NEW! 2026-03-12)
Store and print ZebraDesigner label exports (.prn/.zpl) directly from the web app.
- **Upload & Store**: Upload .prn/.zpl files or paste ZPL code, stored in database with barcode and product link
- **Editable Fields**: Modify product name, price, weight, origin, class, and other text fields before printing
- **ZPL Hex Support**: Automatic decode/encode of ZPL hex codes (€, £, $) for human-readable display
- **Smart Print Quantity**: Parses `^PQ` from ZPL, modifiable per-print without repeating graphics
- **Live Preview**: Client-side ZPL rendering with "Update Preview" for field changes
- **Direct Printing**: Sends to Zebra GX430t via existing CUPS infrastructure
- **Standalone Labels**: Labels without a barcode appear in their own section on the main zebra page for easy printing

### Pricing Management
Advanced pricing with VAT calculations and supplier comparison.
- **Enhanced Price Editor Modal**: Inline cost price editing with real-time margin updates
- **Supplier-Specific UI**: UDEA suppliers get additional pricing cards and quick actions
- **Quick Cost Updates**: Arrow buttons in deliveries for instant cost synchronization

📖 [Pricing System Documentation](./features/pricing-system.md)

### Coffee Module
Comprehensive Coffee Fresh product management with till visibility control.
- **Till Visibility**: Toggle products on/off POS till using PRODUCTS_CAT table
- **Inline Editing**: Click-to-edit pricing and display names
- **Sales Analytics**: Optimized performance with pre-aggregated data
- **Context Navigation**: Smart back button routing from product detail pages

📖 [Coffee Module Documentation](./features/coffee-module.md)

### F&V Price Sync Management System (NEW! 2025-08-28, Updated 2026-03-19)
Cross-database price synchronization management with web-based interface.
- **Discrepancy Detection**: Identifies price mismatches between POS and Laravel databases
- **Manage Page Mismatch Indicators**: Amber warnings on `/fruit-veg/manage` when history price differs from POS price, with inline quick-sync buttons
- **Bidirectional Sync**: Choose sync direction (History→POS or POS→History)
- **Bulk Operations**: Select and sync multiple products simultaneously, or "Sync All" from manage page banner
- **Statistics Dashboard**: Real-time sync status overview with detailed reporting
- **Transaction Safety**: Proper cross-database transaction management
- **Production Interface**: Web-based tool eliminates need for terminal access
- **Audit Preservation**: Maintains complete price change history during sync
- **Access**: Available at `/fruit-veg/price-sync` from F&V dashboard, mismatch indicators on `/fruit-veg/manage`

**Critical Fix**: Resolved cross-database transaction issue where Laravel `DB::transaction()` only applied to default connection, causing POS updates to not commit properly. Now uses separate transaction management for each database connection.

📖 [F&V System Documentation](./features/fruit-veg-system.md#price-sync-management-system)

### F&V Order Generation System (NEW! 2026-01-09)
Supplier-agnostic order generation based on historical sales data for all F&V products.
- **Sales-Based Ordering**: Generate order suggestions from sales history analysis
- **Configurable Period**: Select any date range for sales analysis and coverage days
- **Category Groupings**: Products organized by Fruits, Vegetables, and Barcoded
- **Weekly Analytics**: Average and peak weekly sales with visual trend charts
- **Interactive Review**: Editable quantities with same layout as main order system
- **Client-Side Sorting**: Sort by sales volume or product name without page reload
- **Product groups** (2026-12-23): hand-made groups such as *Apples*, with a total row under the group's products (totals kept per unit)
- **Quick Access**: Available at `/fruit-veg/orders` from F&V dashboard

📖 [F&V System Documentation](./features/fruit-veg-system.md#order-generation-system)

### F&V Waste Log (NEW! 2026-06-06)
Inline quick-log for recording spoiled/discarded produce, with live value totals.
- **Instant Save**: Type a weight or count on any row and it saves automatically (debounced AJAX); zero/cleared amounts delete the entry
- **Till Range + Search-All**: Defaults to till-visible products; search bar covers the full F&V range (SUB1/SUB2/SUB3) with "On till" / "Full range" badges
- **Native Units**: Unit label in the amount field is a quiet kg/units dropdown switcher (tucked away to avoid accidental taps); +/− steppers in units mode; last-used unit remembered per product
- **Value Tracking**: Price and value snapshotted per entry; running totals bar shows items, kg + units, and est. value lost
- **One Row Per Day**: `UNIQUE (waste_date, product_code)` — re-saving a date edits in place; date picker for past days
- **History**: `/fruit-veg/waste/history` groups entries by date with counts, unit totals, est. value, delete and edit links
- **Mobile Responsive**: Columns collapse gracefully at narrow widths; numeric keypad on phones; sticky totals bar
- **Access**: Available at `/fruit-veg/waste` ("Log Waste" on the F&V dashboard)

📖 [F&V System Documentation](./features/fruit-veg-system.md#waste-log)

---

## Stock Management

### Stocking Scanner (NEW! 2026-01-22)
Mobile-first store room scanner for checking stock levels and managing inventory.
- **Stock Level Display**: Scan product barcodes to see current stock count prominently displayed
- **Stock Adjustment**: Adjust stock levels directly with +/- buttons and number input
- **Add to Label Queue**: Quick button to add scanned products to the label print queue
- **Audit Trail**: All adjustments logged with user, timestamp, and old/new values
- **Keyboard Toggle**: Button to show/hide mobile keyboard (scanner mode vs manual entry)
- **Camera Scanning with Persistent Mode** (NEW! 2026-04-17): Live phone-camera barcode scanning via `html5-qrcode`; camera auto-restarts after each stock update so users can scan continuously without pressing the button (HTTPS required)
- **Scan History**: Recent scans stored locally for quick reference
- **Mobile-Optimized**: Large touch targets, minimal UI, designed for handheld scanners

📖 [Stocking Documentation](./features/stocking.md)

### Stock Adjustment Logs (NEW! 2026-01-22)
Admin-only page to view and audit all stock adjustments.
- **Comprehensive Logging**: View all stock changes with user attribution
- **Filtering**: Filter by barcode, user, and date range
- **Visual Indicators**: Green for increases, red for decreases
- **Product Links**: Direct links to product detail pages
- **Pagination**: Handle large volumes of adjustment records

📖 [Stocking Documentation](./features/stocking.md#stock-adjustment-logs)

### Stock Check Review (NEW! 2026-03-21)
Review physical stock checks by category, identify unchecked products, and bulk-zero stale inventory.
- **Category Review**: Color-coded product list grouped by status — items needing attention shown first
- **Scanner Modal**: Fullscreen barcode scanner with camera support for performing stock checks
- **Set to Zero**: Bulk zero unchecked products with confirmation modal and full audit trail
- **History**: Combined timeline of old and new set-to-zero operations
- **Product Images**: Click-to-enlarge thumbnails from database and supplier CDNs
- **Mobile-Optimized**: Collapsible controls, card layout, bottom-sheet modals
- **Sales Data**: Optional lazy-loaded last 5 months sales per product

📖 [Stock Check Review Documentation](./features/stock-check-review.md)

### Destock Review & Audit (NEW! 2026-03-22)
Audit trail for destock/restock actions with intelligent restock suggestions based on sales data.
- **Audit Log**: Full history of every destock/restock action with user, timestamp, and source context
- **Restock Suggestions**: Identifies destocked products with ongoing sales that may need restocking
- **Supplier Integration**: Filter by supplier, links to Udea/Independent product pages
- **Sales Analysis**: Configurable period, min units threshold, sort by units/revenue/days/last sale
- **Product Images**: Thumbnails from supplier CDNs with hover preview
- **One-Click Restock**: Re-add products to stock management directly from the suggestions page
- **Sales Chart**: View detailed weekly/daily sales history per product
- **Search & Filter**: Search by name/barcode, exclude F&V, filter by supplier

📖 [Destock Review Documentation](./features/destock-review.md)

---

## Kitchen Management

### Kitchen Supplier Orders (NEW! 2026-09-16)
Build, confirm and export a kitchen ingredient order to one supplier at a time, with a standing weekly order that pre-fills each new one.
- **Create Order page**: `/kitchen/orders/create`, reached from the Create Order button on `/kitchen/products` or the sidebar; one supplier at a time, defaulting to the one with the most kitchen products
- **Quantities are cases**: case size comes from `supplier_link.CaseUnits` (empty = 1); rows show product image, supplier code, case size and the last three orders for that supplier
- **Confirm then download**: confirming logs the order and lands on a page with **Download CSV** (`Quantity,Supplier Code,Product Name,Case Size`); no CSV of an unlogged draft
- **Snapshots keep CSVs stable**: supplier code, product name and case size are copied server-side at confirm time, so re-downloads never change when POS data does
- **Order History**: `/kitchen/orders` with a supplier filter and CSV re-download
- **Standing Weekly Order**: `/kitchen/standing-order` stores a case quantity per product that is pre-filled on every new order — nothing is sent or logged automatically
- **Laravel-side tables only**: nothing is written to the POS database; the shop's sales-driven order system is not involved

📖 [Kitchen Orders Documentation](./features/kitchen-orders.md)

### Kitchen Wholesale Pricing (NEW! 2026-07-31)
Price full batches of each recipe for wholesale buyers, with a POS product created and kept in step automatically.
- **Batch pricing page**: `/kitchen/wholesale`, reached from the Wholesale button on `/kitchen` or the sidebar
- **One unit = one full batch**: costed against the recipe's whole-yield `total_cost`, not cost per portion
- **Inc-VAT entry, ex-VAT storage**: type the price customers pay; the ex-VAT `PRICESELL` and live margin are derived automatically
- **Automatic POS product**: creates `"<recipe name> Wholesale"` with a generated barcode, stock record, till visibility and metadata
- **Category and VAT inherited** from the recipe's linked retail product; unlinked recipes get dropdowns instead of being locked out
- **Re-pricing updates, never duplicates** — with a name-lookup fallback that adopts an orphaned product and self-healing for links broken in uniCenta
- **Target margin helper**: set a page-wide or per-row target and fill the price that hits it, individually or across all unpriced recipes
- **Review aids**: expandable ingredients/labour/electricity/packaging breakdown, portions and cost per portion, and a *Cost changed* badge when ingredient costs have drifted since the price was set
- **Below-cost prices warn rather than block** — a loss-leader is a business decision, not an error

📖 [Kitchen Recipe Costing Documentation](./features/kitchen-recipe-costing.md)

### Kitchen Products Management (NEW! 2026-01-21)
Manage products that regularly go to the kitchen with quick flagging and ingredient profile creation.
- **Kitchen Products List**: Dedicated page at `/kitchen/products` showing all flagged kitchen products
- **Quick Flag from Orders**: "Kitchen" toggle button on Orders page to quickly flag products
- **Quick Flag from Deliveries** (NEW! 2026-04-16): "Kitchen" toggle button on delivery show page for matched products (mobile and desktop)
- **Quick Flag from Product Edit** (NEW! 2026-04-16): "Kitchen" toggle button on product edit page
- **Product Search & Add**: Search and add products by name, barcode, or supplier code directly from kitchen products page
- **Supplier Code Quick Copy**: Click-to-copy supplier codes for easy ordering
- **Shop Stock Display**: Real-time stock levels from POS STOCKCURRENT table
- **Kitchen Stock Placeholder**: Column ready for future kitchen inventory tracking
- **Ingredient Profile Integration**: Direct links to create/edit ingredient profiles for each product
- **Filtering Options**: Filter by supplier, group by category, text search
- **Statistics Dashboard**: Overview cards showing total products and profile coverage

📖 [Kitchen Products Documentation](./features/kitchen-products.md)

### Kitchen Recipe Costing System (NEW! 2025-12-08)
Comprehensive recipe costing system with ingredient profiles, overhead calculations, margin analysis, and batch scaling tools.
- **Recipe Management**: Create, edit, and manage recipes with ingredients linked to POS products
- **Ingredient Profiles**: Define ingredient costing with purchase units, recipe units, and density conversions
- **Labour Cost Calculation**: Automatic labour cost from `(prep_time + cook_time)` × hourly rate
- **Electricity Cost Calculation**: Automatic electricity cost from `cook_time` × power (kW) × rate (€/kWh)
- **Packaging Cost** (NEW! 2025-12-10): Per-portion packaging costs for containers, lids, labels
- **Per-Recipe Overrides**: Override global labour rate, electricity rate, cooking power, and packaging per recipe
- **Cost Breakdown Display**: Detailed breakdown showing ingredients, labour, electricity, packaging, and total costs
- **Margin Analysis**: Profit margin calculation with color-coded status indicators:
  - Excellent (40%+) - Green
  - Good (20-40%) - Yellow
  - Low (10-20%) - Orange
  - Critical (<10%) - Red
- **Batch Scaling Calculator** (NEW! 2025-12-10): Analyze cost efficiencies when scaling recipes
  - Independent scaling for ingredients, labour, and electricity
  - Smart default factors based on batch size
  - Real-time cost comparison and savings percentage
  - Save scaled version as new recipe
- **Cost History Tracking**: Record cost snapshots over time for trend analysis
- **Delivery Markup Support**: Apply delivery markup percentage to imported products (Udea, Dynamis suppliers)
- **Unit Conversions**: Smart weight↔volume conversions using density factors (e.g., flour density 0.593)
- **Linked Products**: Connect recipes to POS products for automatic sell price and margin calculation

**Configuration** (`config/kitchen.php`):
- `KITCHEN_LABOUR_RATE` - Default labour rate per hour (€15.00)
- `KITCHEN_ELECTRICITY_RATE` - Electricity cost per kWh (€0.25)
- `KITCHEN_AVG_COOKING_POWER` - Average cooking power in kW (2.0)

📖 [Kitchen Recipe Costing Documentation](./features/kitchen-recipe-costing.md)

---

## Supplier Management

### Supplier Integration
External supplier connectivity for images, pricing, and product data.

📖 [Supplier Integration Documentation](./features/supplier-integration.md)

### Udea Pallet Volumes (NEW! 2026-09-09)
Captures Udea's per-product pallet-space figures and shows a running pallet-fill total while building an order.
- **Why a sync is needed**: Udea publishes this data **only on the logged-in basket page**, and only for products currently in the basket — product pages, search listings and the site JS carry none of it, and there is no API
- **Admin sync page**: **System Tools → Udea Pallet Volumes** — empty the Udea basket, bulk-upload the range via Udea's own Excel importer, press **Sync from basket**. Read-only against Udea; never adds, changes or removes anything there
- **Running total on the order page**: Europallet/blockpallet steppers with a live fill percentage on `/orders/{order}` for Udea orders, mirroring Udea's own calculator (including its per-line rounding, which is what reproduces their displayed figure exactly)
- **Storage**: three columns on `udea_product_cards` keyed by `supplier_code` — deliberately not on `PRODUCTS`, since this is supplier-specific logistics data
- **CLI equivalent**: `php artisan udea:sync-pallet-volumes [--dry-run]`
- **Coverage-aware**: lines with a quantity but no pallet data are counted and flagged, so an understated total is always visible as such

📖 [Udea Pallet Volumes Documentation](./features/udea-pallet-volumes.md)

### Delivery Dockets & Receiving
Two pages, one flow (renamed 2026-11-07): **Delivery Dockets** (`/deliveries`) imports supplier dockets (PDF / CSV / XLSX), keeps the documents, creates new products and pushes cost / sell-price changes; **Receiving** (`/delivery-legacy`, plus the Shop *Receive delivery* screens) scans the goods in against the docket and is the only place POS stock is written. **Send to Receiving** on a docket hands its lines to Receiving. The docket module's own scan/complete path (which never updated stock) was removed. The invoice PDF of a Dynamis or Independent docket is also sent to accounts through Invoice Bulk Upload (`DeliveryInvoiceHandoffService`, see `docs/deliveries/README.md`, *Invoices to accounts*).
- **Print Translated Labels** (UPDATED! 2026-09-09): Bulk-print translated labels for the products scanned into a delivery, one label per unit still outstanding. Backed by a print ledger, so a second press prints only what has been scanned since the last one instead of the whole delivery again. 📖 [Label Translation System Documentation](./features/label-translation-system.md)
- **Udea Deviation Report Generator** (NEW! 2026-06-16): On the delivery match page, tick missing/short Udea items in the **Qty Mismatches** and **Missing – Not Scanned** tables and generate a pre-filled Udea deviation report `.xlsx` (order number, article code, product name, amount, deviation reason). Udea-only, desktop-only; values re-queried server-side and written into the official template via PhpSpreadsheet. 📖 [Udea Deviation Report Documentation](./features/udea-deviation-report.md)
- **IIHF (Independent) Goods Return Sheet Generator** (NEW! 2026-06-16): PDF counterpart to the Udea report for Independent (IIHF, supplier 37). Tick missing/short items and generate a pre-filled official "Goods Return Record" `.pdf` — data overlaid onto the flat PDF form via FPDI/FPDF (Invoice No., Product Code, Description, Quantity, Value, VAT, reason A; plus account name/no, contact name and date). Independent-only, desktop-only. 📖 [IIHF Goods Return Sheet Documentation](./features/iihf-goods-return-sheet.md)
- **Dynamis Fruit & Veg XLSX Import** (NEW! 2026-04-22): Accepts Dynamis `Historique(NN).xlsx` delivery files on the **XLSX (Dynamis)** tab at `/deliveries/create`. Parsed in PHP via PhpSpreadsheet; matches lines to till-visible F&V products via name-based fuzzy match (SupplierLink unused for F&V). Persistent `dynamis_product_links` table means subsequent imports auto-match. Optional **Suggest with AI** button (uses the `dynamis_matcher` feature on `AiSettingsService`). Freight row (`DIV0010`) routed to `freight_charge`. 📖 [Dynamis Delivery Import Documentation](./features/dynamis-delivery-import.md)
- **Dynamis Invoice Pricing** (NEW! 2026-11-11, managers and admins): upload the Dynamis invoice PDF on the **Dynamis invoice (pricing)** tab at `/deliveries/create`. Creates the docket and opens a pricing page: guide RRP per line (cost × transport 1.2 × markup 1.5, both editable per invoice, actual transport shown), price each fruit & veg line **per kg** or **each** (box ÷ count, count read from "12 PIECES" / "SIZE 22" or typed in), or skip it. Apply writes the till price, price history and label queue (same path as Fruit & Veg → Manage). Line → till product links and the per-kg / each choice are remembered per Dynamis code. Barcoded lines are listed but priced on the docket. A phone layout of the same page is in Shop mode at `/shop/fv/pricing` (Shop → Fruit & veg → **Pricing**, 2026-11-25), calling the same endpoints. 📖 [Dynamis Invoice Pricing Documentation](./features/dynamis-pricing.md)
- **Invoice/Order Number Extraction** (NEW! 2026-04-15): Automatically extracts order/invoice numbers from delivery PDFs and displays them as badges on each item
  - Udea: Extracts order numbers (e.g., "Order 4452479") from PDF content or filename
  - Independent (IIH): Extracts invoice numbers (e.g., "Invoice No: IN466447") from PDF content
  - Stored per-item and per-document for traceability across multi-PDF deliveries
- **Partial Delivery Detection** (NEW! 2026-03-19): INVOICED column now shows delivered quantity (not ordered), with orange highlighting for partial deliveries and "Ordered: X" sub-detail when quantities differ
- **Phone Camera Barcode Scanning** (NEW! 2026-03-19): Scan barcodes with phone camera directly on delivery show page
  - "Scan Barcode" button on new product items without a barcode
  - Camera scanner modal saves barcode to delivery item without creating a product
  - Enables scanning barcodes on warehouse floor, then completing product creation on desktop later
  - Manual barcode entry fallback
- **Manual Resolution of Unparsed Lines** (NEW! 2026-02-28): Manually create delivery items from lines the PDF parser couldn't parse
  - Unparsed lines persisted to database (survive page refresh)
  - Interactive inline form with auto-lookup by supplier code (pre-fills description, cost, VAT, case size, barcode)
  - Fallback lookup: exact supplier → any supplier → past delivery items
  - Manually added totals reflected in parsing discrepancy section with remaining difference calculation
  - Dismiss option for lines that don't need resolution
- **Parsing Totals Verification** (NEW! 2026-01-29, enhanced 2026-02-19): Detects missing items by comparing parsed totals against PDF-stated totals
  - Extracts "Total to deliver", "Total barrels delivered", "Total including vat" from Udea PDFs
  - Extracts "Gross Total", "Subtotal", "Nett" from Independent PDFs
  - €0.50 tolerance for rounding differences
  - Totals verification table in upload preview with match/mismatch indicators
  - Persistent discrepancy tracking in database for audit trail
  - Warning banner on delivery show page when discrepancy detected
  - Per-document breakdown for multi-PDF deliveries showing which file has the mismatch (2026-02-19)
  - Post-parse cross-validation: compares item codes in PDF text vs parsed output, warns on missing codes (2026-02-19)
- **Delivery Document Storage** (NEW! 2026-01-27): Permanent storage and viewing of delivery documents
  - PDF and CSV files preserved permanently after upload
  - Document viewer with clean minimal interface in popup window
  - Collapsible documents section on delivery detail page
  - Documents synced to legacy delivery pages
  - Automatic cleanup when delivery is deleted
- **Create Legacy Scan Session** (NEW! 2026-01-27): Create new scan sessions directly from `/delivery-legacy`
  - Supplier selection with one-click session creation
  - UUID-based session IDs
  - Immediate redirect to match page for new session
- **Merge Sessions** (NEW! 2026-02-24): Combine two pending scan sessions into one
  - Checkbox selection on pending sessions, merge button when exactly 2 selected
  - Modal dialog to choose which session to keep; other is merged in and deleted
  - Overlapping barcodes have quantities summed; unique items are moved
  - Different-supplier warning (kept session's supplier is preserved)
- **Change Supplier** (NEW! 2026-02-24): Update supplier on a pending scan session
  - Inline edit icon next to supplier name with dropdown and confirm dialog
  - Only available for pending (not completed) sessions
- **Weight-Based Product Support** (NEW! 2026-01-27): Full support for products sold by weight (kg/g)
  - Automatic detection of weight-based products from Udea PDFs
  - Stores weight_per_unit, weight_unit, total_weight in database
  - INVOICED column shows `invoice_delivered_quantity` (total weight for weight-based products)
  - Correct price validation using weight × price
  - Legacy sync uses total_weight for stock verification
  - Decimal input enabled for all scanned quantity fields
- **Barcode Exists Highlighting** (NEW! 2026-01-26): Visual indicator when refreshed barcode already exists in POS
  - Green highlighting with checkmark icon for existing barcodes
  - Clickable link opens product page in new tab for verification
  - Prevents accidental duplicate product creation
  - Persists through auto-refresh polling
- **PDF Delivery Parsing** (NEW! 2026-01-23): Parse supplier PDF invoices directly
  - Independent Irish Health Foods: Case/unit breakdown, RSP extraction, VAT calculation
  - UDEA B.V.: European number formatting, weight-based products, three-tier regex matching
  - The Natural Medicine Company (NEW! 2026-03-10): Stock code, RRP, trade price, discount %, multi-line descriptions, multi-page support
  - Automatic supplier detection from PDF text
  - Python-based parsing with pdfplumber
- **Multi-PDF Upload** (NEW! 2026-01-23): Combine multiple PDFs into single delivery
  - Per-file status reporting in preview
  - Item merging with aggregated totals
  - Confidence scoring across files
- **Send to Receiving** (2026-01-19; reworked 2026-11-07): The Receiving card on a docket sends its lines into a new or open scan session (POS `delivery` rows tagged with the session, no more truncating), links the two (`deliveries.scan_session_id`), and when Receiving completes the session the docket's lines get their received quantities and the docket becomes **Completed**; undo puts it back to Draft. Receiving and the Shop list show the docket number per session
- **Mobile Card Layouts** (NEW! 2026-04-01): Fully mobile-friendly delivery-legacy pages
  - Index page: scan sessions as compact cards with touch-friendly action buttons
  - Match page: all 7 table sections render as color-coded cards on mobile with product images, stock, and inline editing
  - Pending section displayed first for quick end-of-scan review
  - Tap-to-enlarge product images with close button overlay
- **Delivery Legacy Page** (NEW! 2026-01-18): Redesigned invoice match interface with financial dashboard, issues-first layout, collapsible sections, and quick filters for faster verification
- **Product Images in Legacy** (NEW! 2026-01-26, updated 2026-04-01): Product image thumbnails in all tables with hover preview (desktop) and tap-to-enlarge with close button (mobile)
- **Category Filter** (NEW! 2026-03-07): Toggle category names on items and filter by category with multi-select dropdown

📖 [Delivery System Documentation](./features/delivery-system.md)

### Barrel Deposit Tracking (NEW! 2026-01-26)
Track returnable deposit items (crates, bottles, pallets) from supplier deliveries.
- **Automatic Extraction**: Barrel data parsed automatically from Udea delivery PDFs
- **Reference Database**: Barrel codes auto-populated from imports with supplier linkage
- **Per-Delivery Tracking**: Each delivery records barrel line items with quantities and values
- **Custom Naming**: Add your own names to barrel codes for easier identification
- **Image Support**: Upload photos for visual identification of barrel types
- **Collapsible Display**: Barrel section on delivery pages collapsed by default to save space
- **Management Page**: Browse, filter, and edit all barrel codes at `/barrel-codes`
- **Customer Bottle Deposits** (NEW! 2026-10): Udea's per-line deposit code (313 / 315 / 9936) is captured on delivery lines, suggested per product and confirmed at `/deposits`; confirmed products get a deposit line added automatically at the till, with refund buttons (`deposits:*` commands)

📖 [Barrel Deposit Tracking Documentation](./features/barrel-deposit-tracking.md)

### Unified Supplier Management System (NEW! 2025-09-11)
Complete supplier management with seamless POS integration and auto-code generation.
- **Auto-Generated Codes**: Automatic supplier codes (SUP-0001, SUP-0002) with manual override option
- **POS Integration**: Optional checkbox to create suppliers in both Laravel and POS databases simultaneously
- **Cross-Database Sync**: Creates entries in both accounting (port 3306) and POS (port 3307) databases
- **Inline RTD Classification** (NEW! 2026-02-22): Color-coded dropdown on suppliers index for quick RTD classification assignment (Simple/Parser/Service/N/A) with AJAX save
- **Inline VAT Treatment**: Country and VAT treatment dropdowns on suppliers index with AJAX save
- **Smart Validation**: Default payment terms (30 days) and comprehensive error handling
- **User Feedback**: Loading states, success/error messages, and detailed validation errors
- **Edit Integration**: Link existing suppliers to POS or update POS names when changed
- **Transaction Safety**: All operations wrapped in database transactions for data integrity
- **Role-based Access**: Protected routes with appropriate permissions

📖 [Supplier Management Documentation](./features/supplier-management.md)

### Organic Trust Supplier Report (2026-03-14, enhanced 2026-03-23)
Comprehensive report for the annual Organic Trust return, covering bought-in organic products and organic product sales.
- **Date Range Selection**: View product supplier spend and sales for any period (defaults to current year)
- **Organic Toggle**: Mark/unmark suppliers as organic with persistent toggle switches (AJAX, no page reload)
- **Product Type & Certification Body**: Inline dropdowns per supplier with customizable preset options
- **Sales Revenue**: Per-supplier POS sales data, plus organic sales by category breakdown
- **Summary Statistics**: Total suppliers, spend, sales, organic supplier count, organic spend, organic sales (all ex. VAT)
- **Submission-Ready Exports**: "Bought In Organic Products" and "Sales of Organic Products" CSVs
- **Navigation**: Accessible via green "Organic Trust" button on suppliers index

📖 [Supplier Management Documentation](./features/supplier-management.md)

### Supplier Payments Report (NEW! 2026-01-12)
Comprehensive payment history report with flexible sorting and grouping options.
- **Date Range Selection**: View payments within any selected date range
- **Sort Options**: Sort by date (newest/oldest) or supplier name (A-Z/Z-A)
- **Group by Supplier**: Toggle grouped view with collapsible supplier sections
- **Expand/Collapse All**: Quick toggle to show or hide all supplier details
- **Summary Statistics**: Total payments, count, and breakdown by payment method
- **Invoice Date Display**: Shows both payment date and invoice date (dd/mm/yyyy format)
- **Payment Method Tags**: Color-coded badges for Bank Transfer, Cash, Cheque, Card
- **CSV Export**: Download filtered data respecting current sort order
- **Navigation**: Accessible via green "Payments" button on suppliers index

📖 [Supplier Management Documentation](./features/supplier-management.md#supplier-payments-report)

### Order Manager (NEW! 2026-01-20)
Decision-support tool for monitoring stock levels of smaller, non-routine suppliers.
- **Managed Supplier Selection**: Mark specific POS-linked suppliers for stock monitoring
- **Per-Supplier Thresholds**: Set custom stock threshold for each managed supplier (default: 10 units)
- **Expandable Product View**: Click to expand and see all products with current stock levels
- **Stock Status Indicators**: Color-coded badges (Out of Stock, Low Stock, OK)
- **Stock Check Report**: User-initiated check showing suppliers and products needing attention
- **Real-time Updates**: Threshold changes immediately refresh the expanded view
- **Support Tool Only**: Highlights ordering needs—does not place orders automatically

📖 [Order Manager Documentation](./features/order-manager.md)

---

## Order Management

### Order Generation System
Intelligent order suggestion system with sales history analysis and coverage planning.
- **Sales-Driven Suggestions**: Automatic quantity calculations based on weekly sales averages
- **Coverage Window**: Configure target coverage period (e.g., 2 weeks, 3 weeks)
- **Category Overrides**: Different coverage periods for different product categories (Cheese, Refrigerated, etc.)
- **Safety Stock Factors**: Per-product safety multipliers for high-demand items
- **Current Stock Integration**: Automatically accounts for existing inventory
- **Case Product Support**: Smart rounding for case-based ordering (6-packs, 12-packs, etc.)
- **Priority Classification**: Products flagged as "Review", "Standard", or "Safe" based on analysis
- **Min Stock Override**: User-defined minimum stock levels with absolute unit control
- **Internal Customer Tracking**: Charts display Coffee (☕ purple) and Kitchen (🍳 orange) department transfers alongside regular sales
- **Shop Order Review** (NEW! 2026-10-06): Draft orders reviewed on the shop-floor tablet at `/shop/orders` — weekly sales chart, stock snapshot, cover, case stepper, CSV export; permission `orders.review`. 📖 [Shop Mode](./features/shop-mode.md#orders-list-and-order-review)
- **Incoming stock on Find product** (NEW! 2026-12-19): Shop > Find product (`/shop/find`) shows a `+24 due in` pill and an Incoming line beside till stock, from delivery dockets not yet completed in Receiving and dated in the last 10 days, with the arrival day typed at upload (**Arriving on**, next Monday by default for Udea, editable on the docket) (all suppliers; `IncomingStockService`, search flag `with_incoming=1`). 📖 [Product Search](./features/product-search.md#incoming-stock-with_incoming1)
- **Udea Pallet Fill** (NEW! 2026-09-09): For Udea orders, a running pallet-space total at the top of the order review page with Europallet/blockpallet selectors. 📖 [Udea Pallet Volumes Documentation](./features/udea-pallet-volumes.md)

📖 [Order Generation Documentation](./features/order-management/order-generation.md)

### Christmas Comparison Feature (NEW! 2025-12-01)
Seasonal order planning with historical Christmas sales comparison.
- **Dual-Window Analysis**: Compare recent sales (8-week) vs historical Christmas periods
- **Flexible Date Range**: Custom start/end dates (e.g., Dec 10-26) for comparison window
- **Multi-Year Comparison**: Select 1-2 previous years (2024, 2023) for analysis
- **Max Mode Calculation**: Automatically uses higher of regular or Christmas-based suggestions
- **Side-by-Side Display**: Visual comparison panels showing both recommendations
- **Enhanced Timeline Charts**: Extended Chart.js graphs (640x220px) with multiple datasets
  - Blue line: Recent sales trend
  - Purple line: Christmas 2024 historical data
  - Pink line: Christmas 2023 historical data
  - Interactive legend and hover tooltips
- **December Banner**: Auto-suggestion when creating orders with December delivery dates
- **Delta Indicators**: Highlights significant differences (>5 units) between suggestions
- **Opt-In Design**: Feature enabled via toggle, doesn't affect normal ordering workflow
- **Zero-Risk Deployment**: Separate Christmas review pages, original order system untouched

📖 [Christmas Comparison Documentation](./features/order-management/christmas-comparison.md)

### Order Comparison & Difference Orders (NEW! 2026-09-09)
Compare two orders side by side, then turn the gap between them into a new draft order.
- **Two-Order Selection**: Tick any two orders on `/orders`; a bar at the foot of the page offers **Compare**
- **Four-Way Split**: *Only in A*, *Only in B*, *In both, quantity changed* (with delta), and a collapsed *Identical* list
- **Sales Sparklines**: Each row carries the sales trend (with the current stock plotted after the last week), current stock and ordered quantity from its session's snapshot
- **Mismatch Warnings**: Banners when the two orders are for different suppliers, or snapshot different sales-history windows
- **Order the Difference** (NEW! 2026-09-09): One click creates a draft holding, per product, what one order has over the other — both directions offered
  - **Case-Aware Rounding**: Shortfalls round up to whole cases; a 25-unit gap on a 12-pack is 3 cases, because part of a case cannot be bought
  - **Metadata Copied, Not Recalculated**: Cost, case size, review priority and the whole sales/stock snapshot carry over from the source item, with per-row provenance
  - **Coverage Re-Anchored**: The new order's coverage window follows the delivery date you pick; stale per-category overrides are dropped
  - **Guarded**: Blocked for orders from different suppliers (an order belongs to one supplier) and when there is no shortfall in that direction
- **Pick Lines from Both** (NEW! 2026-12-02): A checkbox on every row (A-or-B on changed rows); a sticky bar creates one draft from the picked lines, each at the quantity of the order it came from
- **Christmas Sales on Request** (NEW! 2026-12-02): A 🎄 button here and on the order review page plots the last two Christmases' weekly sales to the left of the recent weeks on every product chart (gap and colour per year) with totals under the product; off by default, remembered per browser. Also on the F&V order review (`/fruit-veg/orders`, 2026-12-17), where it adds a list of what sold at Christmas but not in the chosen period
- **Date Range Sales** (NEW! 2026-12-26): A 📅 Date range button beside it plots the weekly sales of any dates picked (whole weeks, up to 26) on the same charts in teal, with a totals line; alone or together with Christmas; not remembered. Served by `SalesRangeService`.
- **Trimming Workflow**: Generate a large order, generate a smaller one, compare, then place the remainder as its own order

📖 [Order Comparison Documentation](./features/order-management/order-comparison.md)

### Order Review & Adjustment
Interactive review interface with inline editing and approval workflow.
- **Product-Level Charts**: Chart.js graphs showing sales trends, stock levels, and projections
- **Sales Chart Modal** (NEW! 2025-12-09): Click any chart to open expandable sales history popup
  - Navigate with +/- 1 month and +/- 2 months controls (4 weeks to 2 years)
  - Statistics bar: total sales, peak week, average, and active weeks
  - Available on both regular and Christmas review pages
- **Supplier Website Links** (NEW! 2025-12-09): Direct links to view products on supplier websites
  - "View →" link next to supplier code for Udea and Independent Health Foods products
  - Opens supplier search page in new tab
- **Destock/Restock Toggle** (NEW! 2025-12-09): Quick stock management from order review
  - Red "Destock" button removes product from stock management (won't appear in future orders)
  - Green "Restock" button adds product back to stock management
  - Confirmation dialog before action with clear messaging
- **Inline Quantity Editing**: Adjust suggested quantities with +/- buttons or direct input
- **Priority Filtering**: Filter by Review/Standard/Safe classification
- **Approval Workflow**: Complete orders when ready, mark items for adjustment
- **Export to CSV**: Download order for external processing
- **Multiple Layout Options**: A2, A2 Dense, Grid View for different preferences

---

## Voucher Management

### Gift Vouchers (NEW! 2026-06)
Gift-voucher system with scannable barcodes, server-tracked balances and a full audit trail, redeemable at the till.
- **Unique Barcodes**: App-generated, randomised, non-sequential CODE-128 codes (`GV` + 10 chars, CSPRNG) — printable on the Zebra small label (56×30mm)
- **Lifecycle**: `inactive` (printed, not sold) → `active` (issued with a balance) → `exhausted`; plus admin `deactivated` (balance preserved)
- **Till Redemption** (2026-09-27): Redeemed in the normal uniCenta sale — scan the voucher label (a hidden €0.00 product whose name shows the balance), pay with the till's Voucher tender; `vouchers:sync-till` (every minute + on lookup) deducts it automatically and logs `Till #N`. Anything odd (over-tender, no voucher tender, inactive voucher, refund) lands on the manager **Till exceptions** page (`/vouchers/exceptions`)
- **Admin Changeover Tools** (2026-09-29): admins can bulk make-for-sale (return unused hand-activated vouchers to unsold at their value), deactivate, reactivate, delete (soft, with a reason, restorable) and restore vouchers on `/vouchers/list`, and retire the old "Voucher 10/20/50 Euro" till products with `vouchers:retire-fixed-products`; all behind `VOUCHER_ADMIN_TOOLS`
- **Sold at the Till** (2026-09-30): vouchers are generated with a value; the label scanned as an item charges that value and the sale activates the voucher automatically. Quantity > 1, the Free tender, a second sale, a price edit or a refund activate nothing and are flagged for a manager
- **Live Activity Screen** (2026-09-29): `/vouchers/activity` for managers — every issue, till/manual redemption, status change and till exception, newest first, refreshing every 5 s; today's totals; a health banner saying when the till was last checked, whether the scheduler is running the check, and how many vouchers cannot be scanned at the till
- **Manual Fallback**: Mobile/tablet screen reusing the shared camera scanner (same as `/stocking`), with photo-decode and manual-entry fallbacks; leads with balance + history, manual deduct one tap away
- **Double-Spend Safe**: `DB::transaction` + `lockForUpdate()` row locking re-validates the balance under lock; no overspend across concurrent tills
- **Full Audit Log**: `voucher_transactions` records every issue/deduct/deactivate/activate with amount, balance-after, optional note, user and timestamp
- **Admin Controls**: Edit modal to deactivate/reactivate a voucher (with reason); admin-only
- **Sponsorship Activation** (2026-10-23): admins can activate an unsold voucher **without a sale** for a charity or fundraiser (Sponsor button on `/vouchers/list`: amount, who it was given to, note). Marked Sponsored on the list, the voucher log and the activity screen; the Sales Accounting report and its CSV list the period's sponsored vouchers with a total so the accounts book them as sponsorship, not voucher sales
- **Tiered Access**: `vouchers.redeem` (employees redeem only), `vouchers.manage` (managers activate/generate/print), deactivate/reactivate (admin)

📖 [Voucher Management Documentation](./features/voucher-management.md)

---

## Customer Accounts

### Customer Requests (NEW! 2026-09-10)
Pre-orders and "please source this" asks, moved out of the spreadsheet into a board that reminds staff to put items aside.
- **Public board**: `/customer-requests` renders without a login for the shop-floor tablet, due today / overdue first, auto-refreshing every 5 minutes
- **Login to write**: Adding, editing and every status change need `customer-requests.manage`, so the request records who took it and who moved each line
- **One or more lines per request**: Each line is a stocked POS product (scan or typeahead, name snapshotted) or free text to source, with its own status
- **Lifecycle**: `pending → ordered → put_aside → collected`, plus `not_available` and `cancelled`, with undo moves and an append-only status log; a request closes itself when every line is terminal
- **Reminders**: Dashboard banner counting requests due and items put aside awaiting collection; a pink **Put aside for …** badge and summary card on the legacy delivery match screen; a scanner prompt with a one-tap **Mark put aside**
- **Shop mode shell**: `<x-shop-layout>` — the board, detail and edit pages all render in Shop mode; it renders for guests (the admin layout cannot)

📖 [Customer Requests Documentation](./features/customer-requests.md)

### Christmas Orders (NEW! 2026-12-05)
- **Order form**: `/customer-requests/christmas/create` lists favourites and the till's veg, fruit and cheese with a quantity and unit beside each; shop-wide search and "add as typed" for anything else
- **Totals**: every open order added up per item and unit, per collection day, with typed lines to match to a till item
- **Orders and packing sheet**: by collection day and slot, payment state, Packed / Collected, printable
- **Separate from the board**: a request of type `christmas`, left out of the everyday tabs, dashboard counts and Receiving flags

- **Hamper orders**: separate form (count, budget each, what the customer wants, cheese by kg and any product, priced from the till against the budget), photo of the finished hamper, Hamper photos gallery

- **Send to till** (NEW! 2026-12-15): a hamper order goes on the till's pinned tickets as a ready-made ticket; the sale is found afterwards and the order marked paid
- **Sample hampers** (NEW! 2026-12-15): `/customer-requests/christmas/samples`, hampers made up from the shop, sent to the till each time one sells

📖 [Christmas Orders Documentation](./features/christmas-orders.md)
📖 [Till Pinned Tickets Documentation](./features/till-pinned-tickets.md)

### Customer Statements (NEW! 2026-09-05, Updated 2026-09-07)
Statements of account for customers — on screen, on paper, as a PDF, by email, plus an aged-debtors report.
- **Print**: A4 light-themed print view with repeating table headers and page-break control (the screen ledger is dark-themed and printed as a black page before this)
- **Aging**: `current / 1–30 / 31–60 / 61–90 / 90+` buckets driven by an *effective* due date — `due_date` falls back to the customer's `payment_terms_days` (default 30), since the invoice due date is optional and was blank on every invoice
- **Open items**: Outstanding-invoice list with per-invoice balance and days overdue, alongside the running-balance ledger
- **Unallocated credit**: Reported separately so `aged total − unallocated credit == closing balance` always holds — and actionable, not just reported (see Customer Payment Matching below)
- **Payment detail** (NEW! 2026-09-07): Each payment shows its per-invoice split with amounts; money not yet applied is named on the line rather than left implicit
- **Payments on account** (NEW! 2026-09-07): Section listing unapplied payments with dates and references — credit spans every payment up to the as-at date, while the ledger only covers the selected range
- **Shows its own proof** (NEW! 2026-09-07): "€X outstanding on invoices, less €Y received on account, leaves a balance of €Z" on screen, print and PDF, so a broken identity reads as a wrong sentence rather than a silently wrong number
- **Email** (Updated 2026-09-07): Opt-in per customer (`send_statements`), queued Mailable with the PDF attached, `statement_last_sent_at` tracking; a Paid column when any invoice is part-paid, and the same arithmetic spelled out when credit exists
- **Aged debtors**: Balance column and "owing only" filter on the customer list, a bucketed debtors report with totals, and CSV export
- **Bulk run**: `customers:send-statements` (with `--dry-run`), scheduled monthly on the 1st; the debtors-page button dispatches the same service method
- **One source of truth**: `CustomerStatementService::build()` feeds every surface, so screen, paper, PDF and email cannot disagree

📖 [Customer Statements Documentation](./features/customer-statements.md)

### Customer Payment Matching (NEW! 2026-09-05)
Recording a customer payment against their invoices — and re-matching it afterwards, from either side.
- **Match from either direction**: Edit a recorded payment's allocations, or apply a customer's existing credit to an outstanding invoice
- **One-click selection**: Tick an invoice to settle it in full; an invoice whose outstanding equals the payment exactly is badged *exact match*
- **Auto-match**: Apply oldest-first in one click, leaving any remainder as on-account credit
- **The payment stays immutable**: Amount, date, method and till are fixed once banked — only the matching changes, stamped with `last_matched_at` / `last_matched_by`
- **One validator, every path**: Allocations cannot exceed the payment, target another customer's invoice, target a void invoice, or double-count duplicate rows — previously €500 could be applied to a €50 invoice and the excess silently vanished
- **Nothing denormalized**: Invoice `outstanding_amount`, payment status and the customer balance are all derived from `customer_payment_allocations`; there is no "mark as paid" flag
- **Credit is visible**: Header stat and *unmatched only* filter on the payments index, a Credit column on the aged debtors report and its CSV, and a line on the customer page
- **Voiding an invoice frees its payment** (NEW! 2026-09-07): The money returns to on-account credit instead of being swallowed, and unvoiding restores the allocation losslessly

📖 [Customer Statements Documentation](./features/customer-statements.md)

---

## Financial Systems

### Invoice Bulk Upload System
Modern multi-file invoice upload system with drag-and-drop interface.
- **Drag-and-Drop Interface**: Upload up to 50 files simultaneously
- **Client-Side Image Compression** (NEW! 2026-03-06): Auto-compresses JPG/PNG images before upload (e.g. 3.3MB → 250KB) to avoid PHP upload limits
- **Multi-Format Support**: PDF, JPG, PNG, TIFF, **DOC, DOCX, XLS, XLSX** documents
- **Automatic PDF Repair**: Detects and fixes corrupted PDFs (e.g., Klee Paper invoices) during upload
- **Document Processing**: Microsoft Office formats supported with LibreOffice conversion
- **Real-Time Progress**: Individual file upload progress tracking
- **Batch Management**: Unique batch IDs for tracking uploads
- **File Preview**: Review uploaded files before processing with file-type-specific icons
- **Parsed Data Summary** (Updated 2026-03-06): Preview shows total, supplier, and invoice date for each parsed file
- **Edit Form Pre-Population** (Updated 2026-03-06): Supplier dropdown, invoice date, and VAT breakdown auto-filled from parsed data
- **Retry Functionality**: Re-process failed files after parser improvements
- **Configurable Limits**: Customizable file count and size limits
- **Recent History**: View and manage recent upload batches
- **Python Parser Ready**: Foundation for automated data extraction (Phase 2)
- **Camera Invoice Capture** (NEW! 2026-04-11): Phone camera tab for photographing paper invoices with AI-powered extraction
- **Multi-Provider AI Parsing** (NEW! 2026-04-11): Supports Gemini, Mistral Vision, Mistral OCR, and OpenAI for camera-captured images

📖 [Invoice Bulk Upload Documentation](./features/invoice-bulk-upload-system.md)
📖 [Invoice Parser Integration Guide](./features/invoice-parser-integration.md) (Phase 2)
📖 [AI Integration Documentation](./features/ai-integration.md)

### Udea Invoice Parser (NEW! 2026-01-28, Updated 2026-02-12)
Debug and data extraction tool for UDEA B.V. invoice PDFs with structured output.
- **Credit Note Support** (NEW! 2026-02-12): Parses negative totals for returned crates/barrels, sets `is_credit_note: true`
- **Header Extraction**: Invoice number, date, totals, zero-VAT confirmation, "Total products" expected
- **Product Line Parsing**: Article codes, descriptions, quantities, prices, totals
- **Line Classification**: Automatic categorization by Gb.rek account code (30302=AGF, 30322=DKW, etc.)
- **Partial Line Extraction** (NEW!): When Gb.rek is corrupted, extracts article code, quantity, total, description
- **Decimal Quantity Support** (NEW!): Handles weighted items like `60.212` (6 units × 0.212kg)
- **"Total products" Validation** (NEW!): Validates parsed totals against PDF-stated "Total products" value
- **Barrel/Deposit Extraction**: Automatic detection of returnable deposit items
- **Freight/Costs Detection**: Extracts transport and service charges
- **Validation**: Reconciles line totals against invoice total with tolerance checking
- **PDF Corruption Handling**: Handles common text extraction issues (merged characters, scrambled codes)
- **100% Line Capture**: All lines contribute to totals (full or partial parse status)
- **Web Interface**: "Parse Udea" button on bulk-upload preview page

📖 [Udea Invoice Parser Documentation](./features/udea-invoice-parser.md)

### RTD (Return of Trading Details) System (NEW! 2026-02-01, Updated 2026-02-10)
VAT categorization system for Udea, Dynamis, and IIH invoices to support Irish VAT return preparation.
- **Multi-Supplier Support**: Udea (SupplierLink), Dynamis (EAN barcodes), IIH (VAT summary direct)
- **Automatic VAT Categorization**: Classifies invoice line items by Irish VAT rates (0%, 9%, 13.5%, 23%)
- **Non-Retail Classification** (NEW!): Mark fallback entries as non-retail to route to `excluded.service_overhead` instead of inflating T1 goods
- **IIH Flexible Rate Matching** (NEW!): Handles non-standard VAT rates in IIH invoices (e.g., 22.50% → 23%)
- **IIH DRS Exclusion**: Deposit Return Scheme amounts excluded from 0% goods for resale
- **Force Reparse Mode**: Settings toggle to re-parse any invoice with latest RTD parser, bypassing validation
- **Unfreeze Mode** (NEW! 2026-02-23): Settings toggle to unfreeze frozen invoices for recomputation; includes per-row and bulk "Unfreeze All Visible" actions; blocks invoices in submitted submissions
- **Article Code Resolution**: Maps supplier codes to products via SupplierLink, EAN barcodes, or manual fallbacks
- **AJAX-Powered Actions**: Parse, Compute, Freeze operations preserve scroll position with per-row loading indicators
- **PDF Quick View**: View invoice PDF in popup window directly from RTD dashboard
- **In-Place Updates**: Row status and detail section update without page reload
- **Reconciliation Layout**: 4-column detail view showing how Goods + Excluded + Unresolved = Invoice Total with balance indicator
- **Year Report Improvements**: Enhanced readability with orange-themed warning panel for non-frozen invoices
- **Fallback Management**: Bulk assign VAT rates to unresolved article codes with optional non-retail flag
- **Excluded Items Tracking**: Separates freight, deposits, DRS, and non-retail items from goods for resale
- **RTD Freezing**: Create immutable snapshots for audit compliance
- **Unresolved Items View**: Aggregate view of all unmatched codes across invoices
- **Batch Recomputation**: Update all affected invoices when fallbacks are added
- **Invoice Integration**: RTD summary section on invoice show page
- **Submission Tracking** (NEW! 2026-02-10, Updated 2026-02-13): Create submissions linking frozen invoices to Revenue filings, track which invoices were included, auto-surface unsubmitted invoices for next filing, import newly frozen invoices into existing draft submissions
- **Submission Paperin Fix** (FIX 2026-02-16, Updated 2026-02-17): Sales figures now correctly deduct paperin (gift voucher redemption) gross from 0% net across all data source tiers including Tier 1 (`by_rate` stores pre-deduction figures), fixing D1 overstatement

📖 [RTD System Documentation](./features/rtd-system.md)

### Invoice Document Viewing System (NEW! 2025-09-03)
On-the-fly document conversion system for viewing DOC/XLS invoice attachments directly in browser.
- **Universal Document Viewing**: DOC, DOCX, XLS, XLSX files display directly in browser without download
- **On-Demand PDF Conversion**: LibreOffice headless conversion to PDF for browser compatibility
- **Seamless User Experience**: Click document icon to view any supported file type
- **Intelligent Caching**: Converted PDFs cached for improved performance on subsequent views
- **Permission-Safe Operations**: Temporary directory strategy avoids web server permission issues
- **Automatic Cleanup**: Converted files cleaned up when original attachments are deleted
- **Visual Indicators**: File type icons and conversion status messages for user clarity
- **Fallback Support**: Graceful fallback to download if conversion fails

**System Requirements**: LibreOffice must be installed on server (`sudo apt-get install libreoffice`)
**Performance**: First view triggers conversion (2-3 seconds), subsequent views instant

### Invoice Attachments System
Secure file management for invoice attachments with missing file detection.
- **Multiple Attachments**: Support for up to 5 files per invoice with categorization
- **Secure Storage**: Files stored outside web root with controlled access
- **Quick View Integration**: One-click viewing from invoice list via attachment badge
- **Missing File Detection** (NEW! 2026-02): Badge indicator for missing attachments with popup modal
- **Replacement Upload** (NEW! 2026-02): Upload replacement files directly from missing files modal
- **Parser Validation** (NEW! 2026-02): Validates replacement files against invoice data before accepting

📖 [Invoice Attachments Documentation](./features/invoice-attachments-system.md)

### Supplier Payments
`/suppliers/payments` (Financial → Supplier Payments): each payment to a supplier with the invoices it covered and its note.
- **Real payment records** (NEW! 2026-12-11): one `supplier_payments` row per supplier per Mark as Paid action; invoices link to it. Existing paid invoices were grouped into payments by the migration.
- **Supplier and date filters**, totals by payment method
- **CSV for the supplier**: one row per invoice with the payment's date, reference, total and note, to help them allocate what they received

📖 [Supplier Payments Documentation](./features/supplier-payments.md)

### Invoice Payment Management System
Comprehensive supplier payment management with bulk processing and status synchronization.
- **Enhanced Payment Date Sorting**: Smart toggle between payment status and payment date sorting - click "Status/Paid On" column to sort by payment date (most recent first)
- **Outstanding Report Bulk Payments**: NEW! Mark invoices as paid directly from outstanding report with collapsible supplier sections, alphabetical ordering, and sticky bulk actions bar
- **Outstanding Report Pop-out Viewer** (2026-04-17): "View Invoice" links on the outstanding report open the invoice's primary attachment in a standalone pop-out window using the chrome-free minimal viewer; multiple invoices can be opened in separate windows for side-by-side comparison
- **Comprehensive CSV Export**: Export current view with statistics cards (Total Unpaid, Overdue, etc.) and complete invoice table data, respecting all active filters and sorting
- **Unified Unpaid Filter**: Combined view of pending, overdue, and partial invoices
- **Bulk Payment Processing**: Multi-invoice selection with real-time total calculations
- **Supplier Grouping**: Automatic payment breakdown by supplier in selection interface
- **Payment Status Toggle**: Mark invoices paid/unpaid from detail pages with audit trail
- **OSAccounts Sync**: Automated payment status synchronization from legacy system
- **Transaction Safety**: All bulk operations use database transactions for data integrity
- **Payment Methods Support**: Bank transfer, cash, cheque, credit card options with reference tracking

📖 [Invoice Payment Management Documentation](./features/invoice-payment-management.md)

### Bank Reconciliation System (NEW! 2025-09-08)
Comprehensive bank transaction reconciliation with AI-powered bulk auto-reconciliation and intelligent pattern learning.
- **Bulk Auto-Reconciliation**: AI-powered system that learns payment patterns and processes multiple transactions simultaneously
- **Intelligent Pattern Recognition**: Machine learning system that identifies recurring payments (wages, fees, supplier payments) with confidence scoring
- **Bulk Credit & Debit Categorization**: Mass categorization for both credit transactions (Card/Cash Lodgements, Rent) and debit transactions (Wages, Utilities, Stock, Rent, etc.)
- **Visual Prediction Interface**: Smart prediction badges showing confidence levels and expense categories with intuitive icons
- **Comprehensive Search & Filtering**: Advanced filtering by text, status, date range, amounts, and transaction types
- **Preview & Confirmation**: Preview modal shows exactly what will be processed before bulk operations
- **Learning System**: Automatically improves accuracy from successful matches, building confidence scores over time
- **Non-Supplier Expense Handling**: Support for wages, taxes, bank fees, insurance without creating fake suppliers
- **Multi-Invoice Allocation**: Single transactions can be allocated across multiple invoices with detailed tracking
- **Real-time Synchronization**: Livewire-powered interface with instant checkbox and selection updates
- **Audit Trail**: Complete reconciliation history with user tracking and status changes

📖 [Bank Reconciliation System Documentation](./features/bank-reconciliation-system.md)

### Card Transaction Reconciliation System (NEW! 2026-01-07)
Comprehensive card transaction reconciliation with myPOS integration and intelligent matching.
- **myPOS XLS Import**: Upload card transaction exports for reconciliation against POS records
- **Intelligent Matching**: Confidence-based matching using amount, time, and card type scoring
- **Discrepancy Detection**: Automatically identifies declined, mismatched, and orphan transactions
- **Auto-Match Orphans**: Batch matching with configurable criteria and preview mode
  - Adjustable time window (15 min to 2 hours)
  - Minimum confidence threshold (70-90%)
  - Exact amount only option
  - Card/cash payment filtering
- **Preview Before Matching**: Review all proposed matches with payment method details before confirming
- **Manual Matching**: Find nearby POS payments for unmatched transactions
- **Configurable Settings**: User-defined time windows and auto-match thresholds
- **Batch Management**: Upload history, reprocess, delete, and export batches
- **CSV Export**: Download reconciliation results with full transaction details

📖 [Card Transaction Reconciliation Documentation](./features/card-reconciliation.md)

### VAT on Purchases Report (NEW! 2026-02-23)
Purchase invoice VAT analysis split by Retail (T1) vs Non-Retail (T2) classification.
- **Date Range Selection**: View any date range, defaulting to current month
- **RTD-Based Classification**: Invoices split by supplier RTD classification — Retail (goods_simple + goods_parser), Non-Retail (service_overhead), Unclassified (not_applicable)
- **Summary Cards**: Three cards showing total net, VAT, and invoice count per classification
- **VAT Rate Breakdown Table**: Net and VAT by rate (0%, 9%, 13.5%, 23%) for each classification with grand totals
- **Invoice Detail Table**: Collapsible list of all invoices with date, supplier, RTD badge, and amounts
- **Navigation**: Sidebar → Revenue → VAT on Purchases

### VAT Returns Management System
Complete Irish Revenue Online Service (ROS) VAT returns with automated calculations.
- **ROS Compliance**: All required fields (T1, T2, T3, T4, E1, E2) automatically calculated
- **Bi-Monthly Periods**: Supports Irish VAT periods (Jan-Feb, Mar-Apr, May-Jun, etc.)
- **Complete VAT Integration**: Sales VAT from POS + Purchase VAT from invoices
- **EU Trade Tracking**: Automatic INTRASTAT reporting for EU suppliers (Dynamis, Udea)
- **Invoice Deletion Protection** (NEW! 2026-02-12): Blocks deletion of invoices with VAT on finalized returns; allows zero-VAT invoice removal with warning
- **Auto-Selection UX**: All period invoices selected by default with smart controls
- **Comprehensive Exports**: Automatic CSV download with all ROS data and breakdowns
- **Dual Performance**: Uses optimized data (100x+ faster) with real-time fallback
- **Role-based Access**: Admin and Manager only with full audit trail

📖 [VAT Returns Management Documentation](./features/vat-returns.md)

### VAT Dashboard System
Comprehensive VAT return management dashboard with proactive deadline alerts.
- **Outstanding Periods Alert**: Automatic detection of overdue VAT periods with direct links
- **Current Period Tracking**: Real-time display of current period status and progress
- **Next Deadline Tracker**: Visual countdown with color-coded urgency indicators
- **Unsubmitted Invoices Summary**: Monthly breakdown with totals and trends
- **Recent Submissions**: Quick view of latest VAT returns with status tracking
- **Complete History View**: Paginated archive with year and status filtering
- **Role-based Access**: Protected for Admin and Manager roles only

📖 [VAT Dashboard Documentation](./features/vat-dashboard.md)

### Electricity (NEW! 2026-11-20)
- **Location**: `/management/electricity` (Sidebar → Financial → Electricity; managers and admins)
- **Bills in one shape**: every electricity bill, whoever the supplier, stored with charge lines in fixed categories and meter reading rows with read types; keyed by MPRN
- **Readers**: `FlogasBillParser` (both Flogas layouts, credit notes, reversed estimates), Claude for layouts no parser knows; every result goes through the same arithmetic checks
- **Review**: bills that pass every check confirm themselves; the rest are corrected and confirmed beside the PDF
- **Figures**: monthly kWh from actual meter readings, cost by type of charge, all-in cost per kWh, solar export, each meter's share of the cost (CSV)
- **Intake**: picked up from bulk-uploaded utility invoices, `electricity:import-from-invoices`, or upload on the page
- **Docs**: [Electricity](./features/electricity.md)

### Wages Management (NEW! 2026-02-28)
Payroll import and P&L integration for employee wage tracking.
- **XLS Import**: Upload "Gross to Net Total By Week Number" exports from payroll software
- **Auto-Detect Layout**: Handles different file format years with dynamic column detection
- **Upsert Logic**: Re-importing updates existing entries (matched on year + week number)
- **Full Breakdown**: Gross Pay, Tax, USC+Levy, PRSI(EE), LPT, Net Pay, PRSI(ER), Employer Cost per week
- **Year Filtering**: Tab-based year selector with bulk delete per year
- **P&L Integration**: Automatically included in Profit & Loss cost breakdown (Gross Pay + Employer PRSI)
- **Date Range Queries**: Week-based overlap matching for accurate period reporting
- **Previous Period Comparison**: Wages included in P&L period-over-period comparison
- Navigation: Sidebar → Wages

### OSAccounts Integration System
Complete invoice and supplier data migration from legacy OSAccounts system.
- **Supplier Sync Command**: Automatic mapping of POS IDs to OSAccounts IDs
- **Full Invoice Import**: Import with correct supplier names and relationships
- **VAT Line Migration**: Detailed VAT breakdown with Irish tax rate support
- **VAT Returns Recovery**: Reconstruct historical VAT returns from invoice assignments
- **Attachment Import**: File migration with proper web server permissions
- **Production-Ready Workflow**: Tested and optimized import process
- **Data Integrity**: Transaction-safe imports with validation
- **Cross-Database Support**: Handles EXPENSES_JOINED supplier table

📖 [OSAccounts Integration Documentation](./features/osaccounts-integration.md)

---

## Analytics & Reporting

### Sales by Hour (NEW! 2026-12-13)
Till takings including VAT per hour for hand-picked days, on Sales Review (`/management/sales-review`, admins and managers).
- **Calendar**: click any days on or off, or use Today, Yesterday, This week, Last week, Last 4 of today's weekday
- **Grid**: one row per day, one column per hour, darker for more taken, with day totals and an average row
- **Headline figures**: takings, average per day, busiest and quietest hour
- **Leaves out**: Kitchen/Coffee transfers, account payments and voucher redemptions

📖 [Sales by Hour Documentation](./features/sales-by-hour.md)

### Supplier Sales (NEW! 2026-12-02)
One supplier's products ranked by sales, with a weekly graph and consistency measures per product (`/management/supplier-sales`, admins and managers).
- **Supplier Choice**: "Udea (all)" covers the three Udea accounts; any single POS supplier can be picked instead
- **Period**: 13, 26 or 52 complete weeks ending on a chosen week
- **Steady Strong Sellers**: top quarter by average weekly units, sold in at least 90% of weeks, with even weekly sales; also Rising, Falling and Occasional views
- **Product Pictures**: till photo or supplier picture on every row, larger on hover
- **Per-Product Graph**: weekly sales sparkline with the current stock point; click for the larger chart with range buttons and daily breakdown
- **Measures**: units, revenue, weeks sold, steadiness, trend, current stock; filter by category, search, stocked only
- **Fast**: reads `sales_daily_summary` only (0.3 s for the Udea range over 52 weeks), cached for 10 minutes

📖 [Supplier Sales Documentation](./features/supplier-sales-analysis.md)

### Stock Valuation
Point-in-time valuation of stock on hand, for accounts and internal reporting (`/management/stock-valuation`).
- **Live View**: current value of all stock by category, with drill-down to individual products
- **Basis**: cost price (`PRODUCTS.PRICEBUY`) × units on hand, **ex-VAT** — a replacement-cost basis, not FIFO or lower-of-cost-and-NRV
- **Positive-Stock Flooring** (FIX 2026-07-28): products must be net-positive across all locations to count. Previously the total summed negative stock too and reported **−€86,074.74**; it now reports **€56,840.22**
- **Excluded Lines Reported**: 365 permanently-negative lines (made-to-order coffee, quiche, loose eggs/fruit/veg — sold at the till but never booked in) are listed separately with their notional value rather than silently dropped
- **Cost Price Anomalies**: flags stocked products whose cost exceeds sell price (usually a case cost entered against a unit price) — included in the total but surfaced for correction
- **In-Place Cost Correction** (2026-07-28): a "divide cost by" box on each anomaly line converts a bulk/case cost to a per-unit cost, with a live preview of the resulting cost, margin and stock value before committing. Suggested divisors come from `supplier_link.CaseUnits` or the pack size in the product name, and are always click-to-apply rather than automatic
- **Highest Value Stock Lines** (2026-07-28): top 50 lines by value (excluding cost anomalies) with **days of cover** — units divided by the 90-day sales rate — to distinguish a fast seller from a wrong quantity. Quantities can be corrected inline; changes are recorded in the existing `stock_adjustments` table with a `valuation_high_value` source. Lazy-loaded so the velocity lookup never lands on page load
- **No-Reload Updates**: corrections apply via AJAX (58 ms round trip vs a 1,000 ms / 460 KB page reload), with the Total Stock Value, anomaly count and anomaly subtotal updating live from an exact server-returned delta. Requires JavaScript
- **Cost Change Audit**: every adjustment is recorded in `cost_price_adjustments` (old cost, new cost, divisor, user) — the POS keeps no price history, so this is the only way back from a mistaken change. The audit and the POS write are atomic across both databases
- **Snapshots**: named point-in-time valuations (e.g. "Year End 2026") with draft → finalized workflow; finalized snapshots are locked against refresh, override and delete
- **Category Overrides**: manual value override per category with a recorded reason, for stocktake adjustments
- **Exact Reconciliation**: header total, category summary and every detail line tie to the cent, and survive finalization
- **Audit Trail**: `diagnostics` JSON on each snapshot records what was excluded at the time the valuation was taken
- **CSV Export**: category summary, full product detail, plus excluded-lines and anomaly blocks
- **Performance**: single aggregate query on the POS connection (~260ms) with batched snapshot writes
- **Role-based Access**: Admin and Manager only

### Sales Accounting Report System
VAT-compliant sales analysis with proper revenue/transfer separation and comprehensive export capabilities.
- **Accurate Revenue Calculation**: Excludes voucher sales to provide true customer revenue figures
- **Dynamic VAT Columns**: Only displays VAT rate columns with actual data for cleaner interface
- **Stock Transfer Separation**: Internal movements excluded from revenue with collapsible display
- **Gift Voucher Handling**: Paperin/paperin adjust system prevents double-counting
- **Comprehensive CSV Export**: Structured export with date range, VAT breakdown, and summary metrics
- **Dual Performance Mode**: Uses pre-aggregated data (100x+ faster) with real-time fallback
- **Optimized POS Import** (FIX 2026-02-16): Index-friendly range queries replace `DATE_FORMAT()` — import drops from ~36s to <2s per day
- **Professional Formatting**: Tables match website layout for easy accounting review
- **Role-based Access**: Admin and Manager access only for financial data security

📖 [Sales Accounting Report Documentation](./features/sales-accounting-report.md)

### Bank Statement Analysis System (NEW! 2025-09-09)
Comprehensive POS vs Bank reconciliation system for accurate financial tracking and variance identification.
- **Daily Reconciliation Grid**: Side-by-side comparison of POS sales against bank lodgements
- **Automatic Pattern Detection**: Smart matching for exact amounts, weekend combining, card settlements
- **Manual Matching Interface**: Link specific POS days to bank transactions with audit trail
- **Variance Analysis**: Real-time calculation of discrepancies with significance indicators
- **Performance Caching**: Pre-aggregated POS summaries for instant analysis
- **Export Functionality**: Professional CSV reports for accounting reconciliation

📖 [Bank Statement Analysis Documentation](./features/bank-statement-analysis.md)

### Cash Reconciliation (Till Count)
End-of-day till count, rewritten 2026-11-07: one form on the Shop tablet (`/shop/till-count`) and in the office (`/cash-reconciliation`).
- **Who is counting**: PIN (trusted device) or password identifies the counter without changing who is signed in
- **Count the drawer**: nine denominations with steppers and a numpad, float kept, bag to lodge
- **Expected from the till**: cash and card tenders per till close (refunds netted), customer-invoice till payments added, vouchers/free/debt shown as information
- **Variance**: one formula in `TillCountService`, previous float from the previous counted close of the same till, stored with the row; note required over €20
- **Stable tills**: `tills` table replaces the positional till number
- **Supplier payments and money added**: kept by id on re-save; feed the P&L
- **Legacy**: one-off import of the old system's counts, per-close re-import for pre-cut-over days, `cash:recalculate-variances` repair
- **Bag Verification & Lodgement**: count bags, verify against expected, create bank lodgements (lodgements page lists closes needing a count)
- **Export to CSV**

📖 [Cash Reconciliation Documentation](./features/cash-reconciliation.md)
📖 [Cash Closed (bags and lodgements)](./features/cash-closed.md)

---

## POS Integration

### Receipts Management System
Complete till review and transaction analysis for POS data with modern interface.
- **Transaction Review**: View all POS transactions including receipts, drawer opens, and voided items
- **Color-coded Interface**: Visual highlighting by payment type (Cash: Green, Card: Purple, Free: Orange, Debt: Yellow)
- **Interactive Filtering**: Clickable summary cards for instant payment type filtering
- **Advanced Search**: Filter by date, time, terminal, cashier, transaction type, and amounts
- **Real-time Analytics**: Dynamic summary calculations with optimized caching layer
- **Export Capabilities**: CSV export functionality with comprehensive transaction data
- **Audit Trail**: Complete audit logging for compliance and security monitoring

📖 [Receipts Management Documentation](./management/receipts.md)

### Coffee Stock
Shop screen for noting stock taken from the shop for the coffee bar.
- **Take 1 / Take 2 or scan**: lowers the till stock at once, listed under Taken today with Undo
- **Stock review**: till stock, taken today and in 7 days, and last count for every listed product; Fix count
- **Order graphs**: movements are added to the purple Coffee line

📖 [Coffee Stock Documentation](./features/coffee-stock.md)

### Till Close Check
Admin page for till closes that went wrong (the "closed cash disappears" fault).
- **Finds**: two days in one close, sales on a finished close, dates out of order, Close Cash not pressed
- **Shows**: a day-by-day timeline now and after, each close's totals before and after, the exact rows written
- **Fixes**: apply with a confirm step, undo from the log; till counts on the closes are worked out again
- **Warns**: banner on the till count (Shop and office) and a line on the admin dashboard

📖 [Till Close Check Documentation](./features/till-close-check.md)

### Coffee KDS (Kitchen Display System)
Real-time coffee order tracking system for baristas with optimized performance.
- **Fast Order Detection**: 2-3 second detection time using direct database polling
- **Real-time Updates**: Server-sent events (SSE) for instant display updates
- **Audio Notifications**: Sound alerts for new coffee orders
- **Order Management**: Simple one-click completion with restore capability
- **Complete All Orders**: Mark all active orders as completed (prevents re-import issues)
- **System Monitoring**: Live connection status and response time display
- **Completed Orders**: Track recently completed orders with quick restore
- **Modifier Badges**: Per-modifier shapes and colours on the card (ice cube, milk puddle, syrup drip, espresso crema), chosen per option on `/coffee/metadata`
- **Mobile Optimized**: Responsive design for tablets and phones
- **No Queue Dependencies**: Direct polling eliminates queue worker requirements

📖 [KDS Documentation](./features/kds-coffee-system.md)

---

## Staff Procedures

### Procedures (SOPs) from BookStack (NEW! 2026-09-30)
A "How to do this" button on each screen opens the written procedure for it, read from BookStack and shown inside our own layouts (Shop mode or office).
- **Written in BookStack**: owner and managers author SOPs there; the app only reads them through the API (GET only)
- **Linked by tag**: a BookStack page tag `screen` = the route name links it to a screen; the empty help page tells managers the value
- **Shop + Office**: topbar icon button in Shop mode, a sidebar row in the office layout; managers also get a "Procedures (BookStack)" sidebar link
- **Safe by default**: only tagged pages are served, HTML sanitised, images through a proxy (no SVG), token never leaves the server
- **Resilient**: 5-minute index cache with a last-good fallback, 10-minute page cache, manager Refresh; blank `BOOKSTACK_URL` switches it off

📖 [Staff Procedures Documentation](./features/sops-bookstack.md)

---

## User Management

### Shop Mode (NEW! 2026-09-23, Updated 2026-09-27)
The simplified, touch-first interface for shop-floor staff at `/shop` — the same models and endpoints as the office, in a different shell.
- **Shell**: `<x-shop-layout>`, `shop-*` classes only, behaviour in `resources/js/shop/`, enforced by `ShopViewContractTest`
- **Trusted devices**: A manager trusts a shared tablet once with their password; the device holds a hashed, one-year cookie
- **PIN sign-in**: Shop-floor staff take over a trusted device with a 4–6 digit PIN (screens 16–18: Switch user, Enter PIN, Locked)
- **Confined**: A PIN session reaches the Shop and nothing else; the office asks for the password, which then ends the confinement
- **Idle lock**: A trusted device locks itself after 5 minutes of no input and shows a clock; a personal phone never locks
- **Audited**: `shop_switch_logs` records every trust, switch, failed PIN, lockout, lock and revoke
- **Managed**: `/shop-devices` lists trusted devices and the switch log, and revokes a device that has walked off
- **Self-service**: Staff set or remove their own PIN on the profile page, with their password

📖 [Shop Mode Documentation](./features/shop-mode.md)

### User Roles & Permissions System
Role-based access control (RBAC) with granular permissions.
- **Three-tier Role System**: Admin, Manager, and Employee roles with hierarchical permissions
- **Granular Permissions**: 30+ specific permissions organized by modules
- **Middleware Protection**: Route-level protection using role and permission middleware
- **Flexible Authorization**: Check permissions in controllers, views, and middleware
- **User Management**: Assign roles, manage permissions, audit access

📖 [User Roles & Permissions Documentation](./features/user-roles-permissions.md)

---

## AI & Automation

### AI Integration (NEW! 2026-04-11)
Multi-provider AI integration with per-feature configuration, admin-switchable from the UI.
- **Multi-Provider Support**: Google Gemini, Mistral Vision, Mistral OCR, OpenAI
- **Per-Feature Configuration**: Invoice parsing, invoice AI fallback, and label translation can use different providers
- **Admin UI**: Switch providers/models from System Tools > AI Diagnostics without server access
- **Camera Invoice Capture**: Phone camera captures paper invoices, AI extracts data via queue jobs
- **AI Fallback for Failed Parses** (NEW! 2026-04-17): "Send to AI" button on bulk-upload preview reroutes failed/review files through the AI pipeline; PDFs supported via Mistral OCR's native `document_url`
- **Provider Badge on AI Pages** (NEW! 2026-04-17): Small pill next to the page title on every AI-consuming page shows which provider is currently configured (tooltip reveals the model); reusable `<x-ai-provider-badge>` Blade component
- **Admin-Only Diagnostics** (NEW! 2026-04-17): `/tools/ai-diagnostics` and its sub-routes require the `admin` role; sidebar entry hidden for non-admins
- **Config-Cache-Safe Key Resolution** (NEW! 2026-04-17): Mistral and OpenAI API keys now resolved via `config('invoices.ai_parsing.api_key')` with `env()` fallback, mirroring Gemini and surviving `php artisan config:cache` on production
- **Supplier Fuzzy Matching**: 4-layer matching algorithm (exact, substring, cleaned, word-based with Levenshtein)
- **Date Validation**: Flags suspicious dates (> 2 months old, wrong year, future dates)
- **VAT Safety**: Only assigns VAT rates explicitly shown on invoice
- **Connection Diagnostics**: Test text, vision, and OCR endpoints with response timing
- **Database-Backed Settings**: `app_settings` table, API keys stay in `.env`

📖 [AI Integration Documentation](./features/ai-integration.md)

### Camera Invoice Capture (NEW! 2026-04-11)
Phone camera feature for the bulk upload page allowing users to photograph paper invoices.
- **Capture Queue Pattern**: Take multiple photos without waiting -- each is uploaded and queued for AI processing immediately
- **Tab-Based UI**: "Upload Files" (existing) and "Camera Capture" tabs, camera defaults on mobile
- **Live Status Polling**: Thumbnail grid with real-time status badges (uploading, processing, done, failed)
- **Feeds Existing Pipeline**: Results go through the same review/create flow as digital file uploads
- **Client-Side Resize**: Images compressed before upload (1600px max, 85% JPEG)

📖 [AI Integration Documentation](./features/ai-integration.md)
📖 [Invoice Bulk Upload Documentation](./features/invoice-bulk-upload-system.md)

---

## Performance Optimization

🔥 **For comprehensive performance optimization guidance**, see:
- **[Sales Data Import Plan](./features/sales-data-import-plan.md)** - Proven 100x+ performance improvements pattern
- **[Performance Optimization Guide](./development/performance-optimization-guide.md)** - Complete optimization strategies
- **[Architecture Overview](./architecture/overview.md)** - System design and optimization patterns
