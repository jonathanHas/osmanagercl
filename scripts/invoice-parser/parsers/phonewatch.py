import re
import sys

MONEY = r'-?[\d,]+\.\d{1,2}'

INVOICE_NUMBER_RE = re.compile(r'Invoice number\s+(I\d+)')
INVOICE_DATE_RE = re.compile(r'Invoice date\s+(\d{2}/\d{2}/\d{4})')

# Breakdown rows: "<description> [<qty>] <price> <rate> % <from> <to> € <amount> ...".
# Add-on rows have no quantity, and the rate prints as "13.5%" or "13.5 %". pdfplumber
# also returns hidden text after the amount ("No 5.79"), so the row is not anchored at
# its end.
LINE_ITEM_RE = re.compile(
    r'^.+?\s(\d+(?:\.\d+)?)\s*%\s+\d{2}/\d{2}/\d{4}\s+\d{2}/\d{2}/\d{4}\s+€\s*(' + MONEY + r')',
    re.MULTILINE
)

# VAT breakdown rows, a rate and the VAT charged at it: "13.5 % € 5.97"
VAT_ROW_RE = re.compile(r'^(\d+(?:\.\d+)?)\s*%\s+€\s*(' + MONEY + r')\s*$', re.MULTILINE)

TOTAL_NET_RE = re.compile(r'Total before VAT\s+€\s*(' + MONEY + r')')
TOTAL_VAT_RE = re.compile(r'Total VAT\s+€\s*(' + MONEY + r')')
TOTAL_RE = re.compile(r'Totals? after VAT\s+€\s*(' + MONEY + r')')
# First-page summary, used when the breakdown total is missing
AMOUNT_DUE_RE = re.compile(r'Total Amount due:\s+€\s*(' + MONEY + r')')

RATE_KEYS = {0.0: '0', 9.0: '9', 13.5: '13.5', 23.0: '23'}


def _amount(raw):
    """Convert '1,234.56' into a float."""
    return float(raw.replace(',', '').strip())


def parse_invoice(text, filename):
    """
    Parser for PhoneWatch Ltd monthly alarm invoices.

    Page two carries the breakdown: service lines net of VAT at 13.5% (maintenance) and
    23% (monitoring), then the VAT charged per rate. Net per rate comes from the lines,
    VAT per rate from the "VAT breakdown" rows; "Total before VAT", "Total VAT" and
    "Totals after VAT" are cross-checks.
    """
    print(f"[DEBUG] Parsing PhoneWatch invoice: {filename}", file=sys.stderr)

    try:
        warnings = []

        number_match = INVOICE_NUMBER_RE.search(text)
        invoice_number = number_match.group(1) if number_match else 'Not found'
        date_match = INVOICE_DATE_RE.search(text)
        invoice_date = date_match.group(1) if date_match else 'Not found'
        print(f"[DEBUG] Invoice {invoice_number} dated {invoice_date}", file=sys.stderr)

        nets = {key: 0.0 for key in RATE_KEYS.values()}
        vats = {key: 0.0 for key in RATE_KEYS.values()}

        rows = 0
        for rate_raw, amount_raw in LINE_ITEM_RE.findall(text):
            key = RATE_KEYS.get(float(rate_raw))
            if key is None:
                warnings.append(
                    f"Unrecognised VAT rate {rate_raw}% on €{_amount(amount_raw):.2f}"
                )
                continue
            nets[key] = round(nets[key] + _amount(amount_raw), 2)
            rows += 1
        print(f"[DEBUG] {rows} breakdown lines, net by rate {nets}", file=sys.stderr)
        if not rows:
            warnings.append('Invoice breakdown lines not found')

        for rate_raw, vat_raw in VAT_ROW_RE.findall(text):
            key = RATE_KEYS.get(float(rate_raw))
            if key is None:
                warnings.append(f"Unrecognised VAT rate {rate_raw}% in the VAT breakdown")
                continue
            vats[key] = round(vats[key] + _amount(vat_raw), 2)
        print(f"[DEBUG] VAT by rate {vats}", file=sys.stderr)

        net_sum = round(sum(nets.values()), 2)
        vat_sum = round(sum(vats.values()), 2)

        for rate in ('9', '13.5', '23'):
            if nets[rate] and not vats[rate]:
                warnings.append(f"No VAT stated for the €{nets[rate]:.2f} of lines at {rate}%")

        net_match = TOTAL_NET_RE.search(text)
        if net_match and abs(_amount(net_match.group(1)) - net_sum) > 0.01:
            warnings.append(
                f"Breakdown lines sum to €{net_sum:.2f} but Total before VAT is "
                f"€{_amount(net_match.group(1)):.2f}"
            )

        vat_match = TOTAL_VAT_RE.search(text)
        if vat_match and abs(_amount(vat_match.group(1)) - vat_sum) > 0.01:
            warnings.append(
                f"VAT breakdown sums to €{vat_sum:.2f} but Total VAT is "
                f"€{_amount(vat_match.group(1)):.2f}"
            )

        total_match = TOTAL_RE.search(text) or AMOUNT_DUE_RE.search(text)
        if total_match:
            total_amount = _amount(total_match.group(1))
            if abs(net_sum + vat_sum - total_amount) > 0.01:
                warnings.append(
                    f"Net €{net_sum:.2f} plus VAT €{vat_sum:.2f} does not reach the "
                    f"invoice total €{total_amount:.2f}"
                )
        else:
            warnings.append('Invoice total not found; using net plus VAT')
            total_amount = round(net_sum + vat_sum, 2)
        print(f"[DEBUG] Net {net_sum} | VAT {vat_sum} | Total {total_amount}", file=sys.stderr)

        parsed_data = {
            'Filename': filename,
            # Must match accounting_suppliers exactly (id 82)
            'Supplier': 'Phone Watch',
            'Invoice Number': invoice_number,
            'Invoice Date': invoice_date,
            'Tax Free': False,
            'Credit Note': total_amount < 0 or 'CREDIT NOTE' in text.upper(),
            'VAT 0%': f"{nets['0']:.2f}",
            'VAT 9%': f"{nets['9']:.2f}",
            'VAT 13.5%': f"{nets['13.5']:.2f}",
            'VAT 23%': f"{nets['23']:.2f}",
            'VAT Amounts': {rate: vats[rate] for rate in ('0', '9', '13.5', '23')},
            'Total': f"{total_amount:.2f}",
            'Total_VAT': vat_sum,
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
