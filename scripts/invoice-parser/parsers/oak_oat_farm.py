import re
import sys

# Table amounts are bare ("374.60"); only the totals carry the euro sign ("€374.60")
AMOUNT = r'-?[\d,]+\.\d{2}'
EURO = r'-?€\s*-?[\d,]+\.\d{2}'
QTY = r'-?[\d,]+(?:\.\d+)?'

# The header block is interleaved with the Bill To address:
#   "Organic Store Birr Invoice No.: 010"
#   "Birr Issue date: 14/12/2026"
INVOICE_NUMBER_RE = re.compile(r'Invoice\s+No\.?\s*:?\s*(\S+)', re.IGNORECASE)
INVOICE_DATE_RE = re.compile(r'Issue\s+date\s*:?\s*(\d{1,2})/(\d{1,2})/(\d{2,4})', re.IGNORECASE)

# "TOTAL (EUR): €374.60" is the invoice total. "TOTAL DUE (EUR) €374.60" is what is still
# owed, which would be lower on a part-paid invoice, so it is only a fallback.
TOTAL_RE = re.compile(r'^TOTAL\s*\(EUR\)\s*:?\s*(' + EURO + r')', re.MULTILINE)
TOTAL_DUE_RE = re.compile(r'^TOTAL\s+DUE\s*\(EUR\)\s*:?\s*(' + EURO + r')', re.MULTILINE)
# No tax row is printed today. If one appears the supplier has started charging VAT.
TAX_RE = re.compile(r'^(?:VAT|TAX)\b[^\n]*?(' + EURO + r'|' + AMOUNT + r')\s*$',
                    re.MULTILINE | re.IGNORECASE)

ITEM_HEADER_RE = re.compile(r'^DESCRIPTION\b.*\bAMOUNT\b', re.IGNORECASE)

# <description> <qty> <unit price> <discount %> <amount>
# Four trailing numbers are required, so the free-text notes under a line (delivery dates,
# "5 x trays of 30 eggs", "boxes of 6 x 52@ €2.80") can never be taken for a line item.
LINE_ITEM_RE = re.compile(
    r'^(?P<desc>.*?\S)\s+'
    r'(?P<qty>' + QTY + r')\s+'
    r'(?P<price>' + AMOUNT + r')\s+'
    r'(?P<discount>' + AMOUNT + r')\s+'
    r'(?P<total>' + AMOUNT + r')$'
)

# The hand-typed price breakdown in the notes: "trays of 30 x16 @ €10", "boxes of 6 x 52@ €2.80"
BREAKDOWN_RE = re.compile(r'x\s*(\d+)\s*@\s*€?\s*(\d+(?:\.\d{1,2})?)\s*$', re.IGNORECASE)


def _amount(raw):
    """Convert '374.60', '€374.60' or '-€35.24' into a float."""
    return float(raw.replace('€', '').replace(',', '').replace(' ', ''))


def _empty_buckets():
    return {'0': 0.0, '9': 0.0, '13.5': 0.0, '23': 0.0}


def _read_table(text):
    """
    Walk the item table (header row to the TOTAL row).

    Returns (sum of line amounts, number of lines, sum of the notes' price breakdown or None).
    """
    line_sum = 0.0
    rows = 0
    breakdown_sum = 0.0
    breakdown_rows = 0
    in_table = False

    for line in text.split('\n'):
        line = line.strip()
        if ITEM_HEADER_RE.match(line):
            in_table = True
            continue
        if not in_table or not line:
            continue
        if line.upper().startswith('TOTAL'):
            break
        match = LINE_ITEM_RE.match(line)
        if match:
            rows += 1
            line_sum += _amount(match.group('total'))
            continue
        breakdown = BREAKDOWN_RE.search(line)
        if breakdown:
            breakdown_rows += 1
            breakdown_sum += int(breakdown.group(1)) * float(breakdown.group(2))

    return (
        round(line_sum, 2),
        rows,
        round(breakdown_sum, 2) if breakdown_rows else None,
    )


def parse_invoice(text, filename):
    """
    Parser for Oak & Oat Farm invoices (organic eggs, several deliveries billed together).

    Written from invoice 010 (14/12/2026). The invoice carries a single priced line
    ("Organic eggs delivered 1 374.60 0.00 374.60") followed by free-text notes listing each
    delivery and a price breakdown per pack size. The supplier is not VAT registered — no
    VAT number and no tax row appear anywhere — so the invoice is tax free and the whole
    amount belongs in the 0% bucket.
    """
    print(f"[DEBUG] Parsing Oak & Oat Farm invoice: {filename}", file=sys.stderr)

    try:
        warnings = []

        number_match = INVOICE_NUMBER_RE.search(text)
        invoice_number = number_match.group(1) if number_match else 'Not found'
        print(f"[DEBUG] Invoice Number: {invoice_number}", file=sys.stderr)

        date_match = INVOICE_DATE_RE.search(text)
        if date_match:
            day, month, year = date_match.groups()
            if len(year) == 2:
                year = '20' + year
            invoice_date = f"{int(day):02d}/{int(month):02d}/{year}"
        else:
            invoice_date = 'Not found'
        print(f"[DEBUG] Invoice Date: {invoice_date}", file=sys.stderr)

        line_sum, rows, breakdown_sum = _read_table(text)
        print(f"[DEBUG] {rows} line items summing to {line_sum}; notes breakdown "
              f"{breakdown_sum}", file=sys.stderr)
        if not rows:
            warnings.append('No line items could be read from the invoice')

        total_match = TOTAL_RE.search(text)
        due_match = TOTAL_DUE_RE.search(text)
        if total_match:
            total_amount = _amount(total_match.group(1))
        elif due_match:
            warnings.append('Invoice total not found; using the total due')
            total_amount = _amount(due_match.group(1))
        else:
            warnings.append('Invoice total not found; using the sum of the line items')
            total_amount = line_sum
        print(f"[DEBUG] Total: {total_amount}", file=sys.stderr)

        # With no VAT the line amounts add up to the total. A gap means tax, a charge or a
        # layout change the parser does not understand.
        if rows and abs(line_sum - total_amount) > 0.01:
            warnings.append(
                f"Line items sum to €{line_sum:.2f} but the invoice total is "
                f"€{total_amount:.2f}; this invoice needs checking by hand"
            )

        tax_match = TAX_RE.search(text)
        if tax_match and abs(_amount(tax_match.group(1))) > 0.005:
            warnings.append(
                f"Invoice states €{_amount(tax_match.group(1)):.2f} of tax; the VAT rate "
                f"needs confirming by hand"
            )

        # The notes price each pack size ("trays of 30 x16 @ €10"). They are typed by hand,
        # so their sum is the one independent check on the single priced line.
        if breakdown_sum is not None and abs(breakdown_sum - total_amount) > 0.01:
            warnings.append(
                f"The price breakdown in the notes adds up to €{breakdown_sum:.2f} but the "
                f"invoice total is €{total_amount:.2f}"
            )

        nets = _empty_buckets()
        nets['0'] = total_amount

        is_credit_note = total_amount < 0 or 'CREDIT NOTE' in text.upper()

        parsed_data = {
            'Filename': filename,
            'Supplier': 'Oak & Oat Farm',
            'Invoice Number': invoice_number,
            'Invoice Date': invoice_date,
            'Tax Free': True,
            'Credit Note': is_credit_note,
            'VAT 0%': f"{nets['0']:.2f}",
            'VAT 9%': f"{nets['9']:.2f}",
            'VAT 13.5%': f"{nets['13.5']:.2f}",
            'VAT 23%': f"{nets['23']:.2f}",
            # Stated rather than computed, so the dispatcher keeps the invoice's own total
            'VAT Amounts': _empty_buckets(),
            'Total': f"{total_amount:.2f}",
            'Total_VAT': 0.0,
        }
        if warnings:
            parsed_data['Parse_Warnings'] = warnings

        print(f"[DEBUG] Parsed Data: {parsed_data}", file=sys.stderr)
        return parsed_data

    except Exception as e:
        print(f"[ERROR] Exception during parsing {filename}: {e}", file=sys.stderr)
        import traceback
        traceback.print_exc(file=sys.stderr)
        raise
