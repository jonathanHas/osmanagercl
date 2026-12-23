"""
Regression tests for the PhoneWatch parser.

PhoneWatch's monthly alarm invoice lists service lines net of VAT at 13.5% (maintenance)
and 23% (monitoring) on page two, followed by the VAT charged per rate. The fixture is
real pdfplumber text from I010877470, including the hidden text pdfplumber returns after
each line amount ("No 5.79").
"""
import os
import sys

import pytest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from parsers import phonewatch  # noqa: E402
from invoice_parser_laravel import detect_supplier, format_parsed_invoice  # noqa: E402

FIXTURE_DIR = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'fixtures', 'phonewatch')
FIXTURE = '2026-12-19_I010877470.txt'


def fixture_text():
    with open(os.path.join(FIXTURE_DIR, FIXTURE), encoding='utf-8') as fh:
        return fh.read()


@pytest.fixture(scope='module')
def invoice():
    """I010877470, 2026-12-19. Two service lines and two add-ons without a quantity."""
    return phonewatch.parse_invoice(fixture_text(), FIXTURE)


def test_header(invoice):
    assert invoice['Supplier'] == 'Phone Watch'
    assert invoice['Invoice Number'] == 'I010877470'
    # Not the due date 03/01/2027 or the contract end date
    assert invoice['Invoice Date'] == '19/12/2026'
    assert invoice['Credit Note'] is False
    assert invoice['Tax Free'] is False


def test_net_by_rate(invoice):
    # Maintenance 42.91 + add-on 1.31 (printed "13.5%" and "13.5 %")
    assert invoice['VAT 13.5%'] == '44.22'
    # Monitoring 18.39 + add-on 0.56
    assert invoice['VAT 23%'] == '18.95'
    assert invoice['VAT 0%'] == '0.00'
    assert invoice['VAT 9%'] == '0.00'


def test_vat_and_total(invoice):
    assert invoice['VAT Amounts']['13.5'] == 5.97
    assert invoice['VAT Amounts']['23'] == 4.36
    assert invoice['Total_VAT'] == 10.33
    assert invoice['Total'] == '73.50'


def test_everything_reconciles_without_warnings(invoice):
    assert 'Parse_Warnings' not in invoice


def test_laravel_output_is_clean(invoice):
    formatted, has_anomalies, warnings = format_parsed_invoice(invoice, FIXTURE)
    assert formatted['invoice_date'] == '2026-12-19'
    assert formatted['total_amount'] == 73.50
    assert formatted['vat_breakdown']['vat_13_5'] == {'net': 44.22, 'vat': 5.97}
    assert formatted['vat_breakdown']['vat_23'] == {'net': 18.95, 'vat': 4.36}
    assert has_anomalies is False, warnings


def test_detected_from_letterhead():
    parser, name = detect_supplier(fixture_text())
    assert parser is phonewatch
    assert name == 'Phone Watch'


def test_missing_line_is_flagged():
    text = fixture_text().replace(
        'Monthly Monitoring add-on 0.56 23.0 % 19/12/2026 18/01/2027 € 0.56 Yes 0.56\n', ''
    )
    result = phonewatch.parse_invoice(text, 'synthetic')
    assert result['VAT 23%'] == '18.39'
    assert any('Total before VAT' in w for w in result['Parse_Warnings'])
    assert any('does not reach' in w for w in result['Parse_Warnings'])
