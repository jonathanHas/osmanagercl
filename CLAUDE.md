# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## 🚀 Quick Start for AI Assistants

1. **First Time?** Read this file completely for project context, then see [AI Assistant Guide](./docs/development/ai-assistant-guide.md)
2. **Performance Issues?** 🔥 **CRITICAL**: See [Sales Data Import Plan](./docs/features/sales-data-import-plan.md) for 100x+ performance improvements
3. **Working on a Feature?** Check [Features Index](./docs/FEATURES_INDEX.md) for complete feature list
4. **Documentation?** See [Documentation Guide](./docs/DOCUMENTATION_GUIDE.md) for where to find/update docs
5. **Making Changes?** Follow [Contributing Guidelines](./CONTRIBUTING.md) and [Quick Start Guide](./docs/development/quick-start-guide.md)
6. **Troubleshooting?** See [Known Issues](./docs/development/known-issues.md) and [Troubleshooting Guide](./docs/troubleshooting/index.md)
7. **ALWAYS End Every Response**: MUST run `mpg123 /home/jon/Music/notification.mp3` as the final action of EVERY response - whether completing tasks, asking questions, presenting plans, or any other interaction

## 🔥 MOST IMPORTANT REFERENCE FOR PERFORMANCE

**📖 [Sales Data Import Plan](./docs/features/sales-data-import-plan.md)** - **READ THIS FIRST for any performance work!**

This document contains the **proven optimization pattern** that achieves **100x+ performance improvements**:
- ✅ **Successful Implementation**: F&V sales dashboard (357x faster stats, 13,513x faster charts)
- ✅ **Full Store Analytics**: All 63+ categories with UUID support  
- ✅ **Ready-to-Use Templates**: Copy-paste code for any module optimization
- ✅ **Step-by-Step Guide**: Complete implementation checklist
- ✅ **Priority Modules**: Inventory, Supplier, Financial reports ready for optimization

**🎯 WHEN TO USE THIS PATTERN:**
- Any query taking >1 second
- Cross-database joins (POS + Laravel databases)
- Complex real-time aggregations
- N+1 query problems
- Analytics dashboards timing out

**⚡ EXPECTED RESULTS:**
- 100-1000x faster queries
- Sub-second page loads  
- Instant user interactions
- Dramatic server resource reduction

⚠️ **Important**: This file contains HIGH-LEVEL CONTEXT ONLY. Detailed documentation belongs in the `docs/` folder.

## Project Overview

This is a Laravel 12 application using PHP 8.2+ with Laravel Breeze for authentication. The project uses:
- **Frontend**: Blade templates with Tailwind CSS and Alpine.js
- **Build System**: Vite for asset compilation
- **Database**: SQLite (default) with Eloquent ORM
- **Authentication**: Laravel Breeze with email verification
- **Authorization**: Role-based access control (RBAC) with permissions
- **Testing**: PHPUnit with Feature and Unit test suites

## Documentation

📚 **IMPORTANT: See [Documentation Usage Guide](./docs/DOCUMENTATION_GUIDE.md) for how to use and update documentation properly.**

Comprehensive documentation is organized in the `docs/` folder:

- **[Documentation Index](./docs/README.md)** - Complete documentation overview
- **[Architecture](./docs/architecture/overview.md)** - System design and patterns
- **[Features](./docs/features/)** - Detailed feature documentation
- **[Development](./docs/development/)** - Setup and development guides
- **[Fresh Install Guide](./docs/development/fresh-install-guide.md)** - Set up a new dev machine (three databases across two engines — read before touching DB config)
- **[API Reference](./docs/api/)** - API documentation

## Planning

- **[Planning Documents](./planning/README.md)** - Future features and improvements
- **[Contributing](./CONTRIBUTING.md)** - Development guidelines and standards
- **[Changelog](./CHANGELOG.md)** - Version history and releases

## Essential Development Commands

For day-to-day commands, see **[Quick Start Guide](./docs/development/quick-start-guide.md)**.
To set up a machine from scratch, see **[Fresh Install Guide](./docs/development/fresh-install-guide.md)**.

### Quick Reference
```bash
# Start development (all services)
composer run dev

# Run tests
php artisan test

# Format code
./vendor/bin/pint

# Clear caches
php artisan optimize:clear
```

## Architecture Overview

For detailed architecture information, see **[Quick Start Guide](./docs/development/quick-start-guide.md#architecture-overview)**.

### Tech Stack
- **Framework**: Laravel 12 with PHP 8.2+
- **Frontend**: Blade templates, Tailwind CSS, Alpine.js, Vite
- **Database**: SQLite (default) with Eloquent ORM
- **Authentication**: Laravel Breeze with email verification
- **Authorization**: Role-based access control (RBAC)
- **Testing**: PHPUnit (Feature and Unit tests)

### Key Architectural Patterns
- **Dual Database Support**: Primary (Laravel) + POS (uniCenta) connections
- **Repository Pattern**: Clean data access layer (e.g., `ProductRepository`)
- **Service Layer**: Business logic in service classes
- **Performance Optimization**: Pre-aggregated data tables for 100x+ speed improvements

### Development Best Practices

**Core Principles:**
- **Always use Eloquent models** - Never access tables directly
- **Use model-based validation** - `exists:App\Models\ModelName,column` not `exists:table_name,column`
- **Service layer for business logic** - Keep controllers thin
- **Repository pattern for data access** - Consistent data queries
- **Write tests** - For all new features and bug fixes

For detailed guidelines, see:
- **[AI Assistant Guide](./docs/development/ai-assistant-guide.md)** - Complete development guidelines
- **[Contributing Guidelines](./CONTRIBUTING.md)** - Coding standards

## Database

- **Primary**: SQLite by default (`database/database.sqlite`)
- **POS Database**: uniCenta connection (read-only)
- See [POS Integration Documentation](./docs/features/pos-integration.md) for details
- See [Quick Start Guide](./docs/development/quick-start-guide.md#database-operations) for common operations

## Troubleshooting

- **[Known Issues](./docs/development/known-issues.md)** - Previously resolved issues and solutions
- **[Troubleshooting Guide](./docs/development/troubleshooting.md)** - Comprehensive debugging procedures
- **[Label Template Issues](./docs/troubleshooting/label-template-layout-issues.md)** - Grid 4x9 Custom layout diagnostics

## Features Overview

For a complete list of all features with detailed descriptions, see **[Features Index](./docs/FEATURES_INDEX.md)**.

### Feature Categories

**Product Management**
- Product Search Bar (`x-product-search`, `/api/products/search`)
- Auto-Barcode Suggestion System
- Barcode Editing
- Categories Management
- Product CRUD with inline editing
- Label System with Scanner
- Pricing Management
- Coffee Module
- F&V Price Sync

**Supplier Management**
- Supplier Integration
- Delivery Dockets (`/deliveries`: docket import, new products, cost/price updates) & Receiving (`/delivery-legacy` + Shop *Receive delivery*: scan sessions, the only POS stock write; Dynamis and Independent invoice PDFs are also sent to accounts via bulk upload by `DeliveryInvoiceHandoffService`; see `docs/deliveries/README.md`)
- Unified Supplier Management
- Udea Pallet Volumes (pallet-space data + running pallet fill on Udea orders)
- Dynamis Invoice Pricing (invoice PDF → docket + pricing page: guide RRP, per kg / each, applies F&V till prices; managers and admins; phone layout at `/shop/fv/pricing`)

**Order Management**
- Order Generation (sales-driven suggestions, coverage windows, category overrides)
- Order Comparison & Difference Orders (compare two orders, order the gap between them, or pick lines from both into a new draft; opt-in 🎄 Christmas sales line and 📅 date range sales here and on order review)
- Christmas Comparison (seasonal ordering against historical Christmas sales)
- Order Review & Adjustment (inline editing, priority filtering, CSV export)

**Financial Systems**
- Invoice Bulk Upload
- Invoice Document Viewing
- Invoice Payment Management
- Supplier Payments (`/suppliers/payments`: one record per payment per supplier, the invoices it covered and its note, supplier filter, per-invoice CSV for the supplier; written only by `SupplierPaymentService`)
- Bank Reconciliation (AI-powered)
- Electricity (`/management/electricity`: bills read into one provider-neutral shape, arithmetic checks, kWh from meter readings, cost per kWh, per-meter cost split; managers and admins)
- VAT Returns & Dashboard
- OSAccounts Integration

**Voucher Management**
- Gift Vouchers (barcoded, balance tracking, Zebra label printing; generated with a value and activated by their sale at the till; redeemed at the uniCenta till via the Voucher tender, auto-synced by `vouchers:sync-till`, manager exceptions list, live activity screen with till-check health at `/vouchers/activity`)

**Customer Accounts**
- Customer Invoicing (draft → issue → void, PDF)
- Payment Matching & On-Account Credit
- Statements, Aged Debtors & Emailed Statements
- Customer Requests (pre-orders / sourcing asks, public shop-floor board, put-aside flag on deliveries)
- Christmas Orders (`/customer-requests/christmas`: fruit, veg and cheese order form, hamper orders priced from the till with a photo of the finished hamper, totals per item across orders, packing sheets; requests of type `christmas`, kept off the everyday board)
- Hampers to the till (Till card on a hamper order and Sample hampers at `/customer-requests/christmas/samples`: the contents go on the till's pinned tickets as a ready-made ticket, the sale is found afterwards and the order marked paid; off until `TILL_PINS_ENABLED`)
- Till (`/shop/till`: scan a customer's basket on a phone or ring it up on a till-style screen, send it to the till's pinned tickets; `/shop/till/pinned` lists everything pinned; see Till Pinned Tickets)

**Analytics & Reporting**
- Sales Accounting Reports
- Sales by Hour (section on `/management/sales-review`: pick days on a calendar, till takings inc. VAT per hour; managers and admins)
- Supplier Sales (`/management/supplier-sales`: one supplier's products ranked by sales, weekly graph per product, steady strong sellers picked out; defaults to all Udea accounts; managers and admins)
- Bank Statement Analysis
- Cash Reconciliation / Till count (`/shop/till-count` and `/cash-reconciliation`: one form, PIN or password identifies the counter, stable `tills`, one variance formula in `TillCountService`)

**AI & Automation**
- Multi-Provider AI Integration (Gemini, Mistral, OpenAI)
- Camera Invoice Capture
- AI Diagnostics & Settings

**Staff Procedures**
- Procedures (SOPs) from BookStack ("How to do this" button per screen, read-only API, `screen` tag = route name, shown in Shop and office layouts)

**Shop Mode**
- Shop Mode shell (`/shop`, touch-first, `<x-shop-layout>`, view contract)
- Trusted Devices, PIN Sign-in & Idle Lock (shared shop-floor tablets)

**POS Integration**
- Receipts Management
- Coffee KDS (Kitchen Display)
- Coffee Stock (`/shop/coffee-stock`: note stock taken off the shelves for the coffee bar, lowers till stock at once, undo the same day, fix a count; movements feed the Coffee line on order graphs; written only by `CoffeeStockService`)
- Till Close Check (`/tools/till-close-check`: finds till closes where two days ended up together or sales sit on a finished close, shows each on a timeline, applies and undoes the fix; warning on the till count; admins; the only writes to `RECEIPTS.MONEY` and `CLOSEDCASH` dates, by `TillCloseFixService`)
- User Roles & Permissions

See **[Features Index](./docs/FEATURES_INDEX.md)** for complete details on each feature.

## 🔔 NOTIFICATION REQUIREMENT
**CRITICAL**: You MUST run this command at the end of EVERY response:
```bash
mpg123 /home/jon/Music/notification.mp3
```
This alerts the user that you have finished your response. Do this without fail in ALL scenarios:
- ✅ After completing any task or coding work
- ✅ When presenting a plan and waiting for approval
- ✅ When asking questions or waiting for user input
- ✅ When providing explanations or analysis
- ✅ After ANY response - no exceptions

**ALWAYS play the notification sound as the last action of every single response.**

## Guidelines for AI Assistants

For comprehensive guidelines, see **[AI Assistant Guide](./docs/development/ai-assistant-guide.md)**.

### Quick Reference

**Code Generation:**
- Always use Eloquent models - never access tables directly
- Edit existing files instead of creating new ones
- Use service/repository layers for business logic
- Write tests for new features

**Performance Optimization:**
- **PROACTIVELY suggest** performance improvements
- Reference [Sales Data Import Plan](./docs/features/sales-data-import-plan.md) for 100x+ improvements
- Use OptimizedSalesRepository patterns for analytics/dashboards
- Pre-aggregate data for cross-database queries

**Specialized Agents:**
- **User Roles Agent** - For authentication/authorization work
- **Independent Delivery Agent** - For supplier delivery integration

**Common Pitfalls:**
- Don't access database tables directly
- Don't build a new product search input or endpoint - use `<x-product-search>` and `GET /api/products/search` (see [Product Search](./docs/features/product-search.md))
- Don't put business logic in controllers
- Don't ignore existing patterns
- Don't forget to run tests

**Key Commands:**
```bash
./vendor/bin/pint              # Format code
php artisan test               # Run tests
php artisan optimize:clear     # Clear caches
```

**Where to Find Information:**
- 🔥 **Performance**: [Sales Data Import Plan](./docs/features/sales-data-import-plan.md)
- **AI Integration**: [AI Integration](./docs/features/ai-integration.md) - Multi-provider AI config, camera capture, diagnostics
- **Product Search**: [Product Search](./docs/features/product-search.md) - `x-product-search` component, `/api/products/search` JSON shape, POS collation performance rules
- **Shop Mode**: [Shop Mode](./docs/features/shop-mode.md) - The `/shop` shell and view contract, trusted devices, PIN sign-in and confinement, idle lock
- **Customer Accounts**: [Customer Statements & Receivables](./docs/features/customer-statements.md) - Invoicing, payment matching, statements, aged debtors
- **Staff Procedures**: [Staff Procedures (SOPs) from BookStack](./docs/features/sops-bookstack.md) - Help button per screen, `screen` tag, caching, image proxy, owner setup in BookStack
- **Customer Requests**: [Customer Requests](./docs/features/customer-requests.md) - Public board, login-gated writes, line status lifecycle, delivery put-aside flag
- **Christmas Orders**: [Christmas Orders](./docs/features/christmas-orders.md) - Order form catalogue (favourites + till products by section), units, totals and matching typed lines, hamper orders (service-owned hamper line, till prices, photo storage), how they are kept apart from everyday requests
- **Till Pinned Tickets**: [Till Pinned Tickets](./docs/features/till-pinned-tickets.md) - `TillPinService` as the one writer of POS `SHAREDTICKETS`, the Java ticket format written by `SharedTicketEncoder` (uniCenta 3.91.3 only) and how it is checked against the real classes, `osm.pin` line stamp and sale detection, sample hampers (type `hamper_sample`)
- **Order Comparison**: [Order Comparison & Difference Orders](./docs/features/order-management/order-comparison.md) - Comparing two orders, creating an order from the difference, or from lines picked off both
- **Dynamis Pricing**: [Dynamis Invoice Pricing](./docs/features/dynamis-pricing.md) - PDF parser, guide RRP formula (PHP + mirrored in the office page's JS and the Shop screen's `dynamis-pricing.js`), box counts, `FruitVegPriceService` as the one F&V till price write
- **Sales by Hour**: [Sales by Hour](./docs/features/sales-by-hour.md) - Calendar + hour grid on Sales Review, `HourlySalesService`, which payment types count as takings
- **Supplier Sales**: [Supplier Sales](./docs/features/supplier-sales-analysis.md) - `SupplierSalesAnalysisService`, how steadiness / strong / trend are worked out, threshold constants, why weeks are bucketed in PHP
- **Supplier Payments**: [Supplier Payments](./docs/features/supplier-payments.md) - `supplier_payments` + `invoices.supplier_payment_id`, `SupplierPaymentService` as the one writer, the observer that keeps other payment routes in step, how history was backfilled
- **Electricity**: [Electricity](./docs/features/electricity.md) - Neutral bill shape, `FlogasBillParser` quirks, checks, how monthly kWh and cost are derived, adding a provider parser
- **Coffee Stock**: [Coffee Stock](./docs/features/coffee-stock.md) - `CoffeeStockService` as the one writer of `coffee_stock_movements`, the `STOCKCURRENT` write, permissions, how movements join the Coffee figures on order graphs
- **Till Close Check**: [Till Close Check](./docs/features/till-close-check.md) - The closed-cash fault, the four kinds flagged and their thresholds, `TillCloseFixService` as the one writer, what a fix records for undo, how till counts follow a fix, the till count warning
- **Udea Pallet Space**: [Udea Pallet Volumes](./docs/features/udea-pallet-volumes.md) - Basket-only data source, sync page, order-page pallet fill
- **Features**: [Features Index](./docs/FEATURES_INDEX.md)
- **Troubleshooting**: [Known Issues](./docs/development/known-issues.md)
- **Backups**: [Backups](./docs/development/backups.md) - Nightly spatie/laravel-backup on production (`backup:clean` 01:00, `backup:run` 01:30, `backup:monitor` 02:30), `BACKUP_PATH` outside the project, restore steps
- **Development**: [Quick Start Guide](./docs/development/quick-start-guide.md)

For complete guidelines, see **[AI Assistant Guide](./docs/development/ai-assistant-guide.md)**.



## Project notes vault

Local setup, gotchas and a dated history for this project live outside the repo, in Claude's Obsidian vault:
`~/Documents/Obsidian/Claude/projects/osmanagercl.md`. Read it at the start of a session, and after substantive work add a dated Log entry there (see `~/Documents/Obsidian/Claude/Conventions.md`). Credentials are never stored in the vault.
