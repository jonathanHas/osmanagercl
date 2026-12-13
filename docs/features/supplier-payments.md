# Supplier Payments

**Status**: Implemented (2026-12-11)
**Page**: `/suppliers/payments` (sidebar: Financial → Supplier Payments; also the Payments button on Suppliers)
**Access**: `invoices.manage`

## What it is for

Shows each payment made to a supplier, the invoices that payment covered, and any note typed when it was made. Filter by supplier and date range, then export a CSV to send to a supplier who needs help allocating what they received.

## Data model

A payment is a row in `supplier_payments` (`App\Models\SupplierPayment`): supplier, payment date, method, reference, notes, who recorded it. Each invoice it paid points at it through `invoices.supplier_payment_id`.

- **One payment per supplier per Mark as Paid action.** Selecting invoices from three suppliers and paying them in one go makes three payments, each with the same note.
- **The amount is not stored.** It is the sum of the attached invoices' `total_amount`, so it cannot drift. If the money actually sent differed (an overpayment carried forward, say), put that in the note.
- The invoice's own `payment_status`, `payment_date`, `payment_method` and `payment_reference` columns are unchanged and still drive every other screen.

## How payments are written

Everything goes through `App\Services\SupplierPaymentService`.

| Route in | What happens |
|---|---|
| Mark as Paid (invoice list, outstanding report, invoice page) | `record()` creates the payment(s) with the note and attaches the invoices. The note is also appended to each invoice's notes, as before. |
| Anything else that changes an invoice's payment columns (bank reconciliation, OSAccounts payment sync, Mark as Unpaid, an edit) | `InvoicePaymentObserver` calls `syncInvoice()`. A newly paid invoice joins the payment with the same supplier, date, method and reference, or gets a new one. An invoice no longer paid is detached. |
| A payment left with no invoices | Deleted (`prune()`). |

The observer only fires on Eloquent saves. A query-builder `Invoice::where(...)->update([...])` on payment columns would bypass it; do not write one.

## History before 2026-12-11

The migration built payments from the invoices already marked paid: invoices of one supplier sharing payment date, method and reference became one payment. Two separate payments to a supplier on the same day with no reference are therefore merged in the history; from now on they stay separate.

Payment notes used to be appended to each invoice's notes as `[dd/mm/yyyy hh:mm] text`. The migration lifted those lines onto the payment.

Paid invoices with no payment date (old OSAccounts imports) have no payment record and do not appear on the page.

## CSV

One row per invoice, payment details repeated on each row:

`Payment Date, Supplier, Payment Method, Payment Reference, Payment Total, Invoice Number, Supplier Invoice Ref, Invoice Date, Invoice Amount, Payment Notes`

The file follows the filters on screen and is named `supplier-payments-<supplier>-<from>-to-<to>.csv`.

## Tests

`tests/Feature/SupplierPaymentsTest.php`
