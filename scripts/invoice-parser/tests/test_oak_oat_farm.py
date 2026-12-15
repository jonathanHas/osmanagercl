"""
Regression tests for the Oak & Oat Farm parser.

Oak & Oat Farm supply organic eggs and bill several deliveries on one invoice: a single
priced line followed by free-text notes (each delivery, then a price breakdown per pack
size). They are not VAT registered — no VAT number and no tax row appear on the invoice —
so the whole amount is tax free and belongs in the 0% bucket.
The fixture is real extracted invoice text with contact and bank details redacted.
"""
import os
import sys

import pytest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

import invoice_parser_laravel  # noqa: E402
from parsers import oak_oat_farm  # noqa: E402

FIXTURE_DIR = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'fixtures', 'oak_oat_farm')

FIXTURES = [
    '2026-12-14_invoice_010.txt',
]


def read(fixture):
    with open(os.path.join(FIXTURE_DIR, fixture), encoding='utf-8') as fh:
        return fh.read()


def parse(fixture):
    return oak_oat_farm.parse_invoice(read(fixture), fixture)


@pytest.fixture(scope='module')
def invoice_010():
    """010, 2026-12-14. One priced line covering five egg deliveries."""
    return parse('2026-12-14_invoice_010.txt')


def synthetic(*body, total='€160.00', due=None):
    return '\n'.join([
        'INVOICE',
        'Oak & Oat Farm',
        'BILL TO',
        'Organic Store Birr Invoice No.: 011',
        'Birr Issue date: 4/1/2027',
        'Ireland Due date: 18/01/2027',
        'DESCRIPTION QUANTITY UNIT PRICE (€) DISCOUNT % AMOUNT (€)',
        *body,
        f'TOTAL (EUR): {total}',
        f'TOTAL DUE (EUR) {due or total}',
        'PAYMENT DETAILS:',
    ]) + '\n'


def test_the_dispatcher_routes_the_invoice_to_this_parser():
    parser, name = invoice_parser_laravel.detect_supplier(read('2026-12-14_invoice_010.txt'))
    assert parser is oak_oat_farm
    # Must equal the accounting supplier's name exactly: Laravel looks the supplier up by it
    assert name == 'Oak & Oat Farm'


def test_invoice_010_header(invoice_010):
    assert invoice_010['Supplier'] == 'Oak & Oat Farm'
    assert invoice_010['Invoice Number'] == '010'
    assert invoice_010['Invoice Date'] == '14/12/2026'
    assert invoice_010['Credit Note'] is False


def test_invoice_date_is_the_issue_date_not_the_due_date(invoice_010):
    # "Birr Issue date: 14/12/2026" then "Ireland Due date: 28/12/2026"
    assert invoice_010['Invoice Date'] == '14/12/2026'


def test_invoice_010_is_tax_free_and_all_zero_rated(invoice_010):
    assert invoice_010['Tax Free'] is True
    assert invoice_010['VAT 0%'] == '374.60'
    assert invoice_010['VAT 9%'] == '0.00'
    assert invoice_010['VAT 13.5%'] == '0.00'
    assert invoice_010['VAT 23%'] == '0.00'
    assert invoice_010['Total_VAT'] == 0.0
    assert invoice_010['Total'] == '374.60'


def test_invoice_010_notes_breakdown_agrees_with_the_total(invoice_010):
    # 16 x 10.00 + 52 x 2.80 + 15 x 4.60 = 160.00 + 145.60 + 69.00 = 374.60
    assert 'Parse_Warnings' not in invoice_010


def test_delivery_notes_are_not_read_as_line_items():
    # Only the priced row counts; "5 x trays of 30 eggs" and the dates carry no amounts
    line_sum, rows, breakdown = oak_oat_farm._read_table(read('2026-12-14_invoice_010.txt'))
    assert rows == 1
    assert line_sum == 374.60
    assert breakdown == 374.60


def test_a_breakdown_that_does_not_add_up_is_flagged():
    text = synthetic(
        'Organic eggs delivered 1 160.00 0.00 160.00',
        '2/1/27',
        '15 x trays of 30 eggs',
        'trays of 30 x15 @ €10',
    )
    data = oak_oat_farm.parse_invoice(text, 'synthetic.txt')
    assert data['Total'] == '160.00'
    assert any('price breakdown' in warning for warning in data.get('Parse_Warnings', []))


def test_an_invoice_without_a_breakdown_parses_cleanly():
    text = synthetic('Organic eggs delivered 1 160.00 0.00 160.00', '16 x trays of 30 eggs')
    data = oak_oat_farm.parse_invoice(text, 'synthetic.txt')
    assert data['Invoice Number'] == '011'
    assert data['Invoice Date'] == '04/01/2027'
    assert data['VAT 0%'] == '160.00'
    assert 'Parse_Warnings' not in data


def test_several_priced_lines_are_summed():
    text = synthetic(
        'Trays of 30 eggs 16 10.00 0.00 160.00',
        'Boxes of 6 eggs 52 2.80 0.00 145.60',
        total='€305.60',
    )
    data = oak_oat_farm.parse_invoice(text, 'synthetic.txt')
    assert data['Total'] == '305.60'
    assert 'Parse_Warnings' not in data


def test_the_invoice_total_is_used_not_the_total_due():
    # A part-paid invoice owes less than it was issued for
    text = synthetic('Organic eggs delivered 1 160.00 0.00 160.00', due='€60.00')
    data = oak_oat_farm.parse_invoice(text, 'synthetic.txt')
    assert data['Total'] == '160.00'
    assert 'Parse_Warnings' not in data


def test_a_taxed_invoice_is_flagged_for_review():
    """Oak & Oat Farm have never charged VAT. If a tax row appears the rate cannot be
    inferred from the layout, so the invoice must land in review."""
    text = synthetic(
        'Organic eggs delivered 1 160.00 0.00 160.00',
        total='€181.60',
    ).replace('TOTAL (EUR):', 'VAT €21.60\nTOTAL (EUR):')
    data = oak_oat_farm.parse_invoice(text, 'synthetic.txt')
    warnings = data.get('Parse_Warnings', [])
    assert any('needs confirming by hand' in warning for warning in warnings)
    assert any('needs checking by hand' in warning for warning in warnings)


def test_a_negative_total_is_a_credit_note():
    text = synthetic('Organic eggs returned -1 20.00 0.00 -20.00', total='-€20.00')
    data = oak_oat_farm.parse_invoice(text, 'synthetic.txt')
    assert data['Credit Note'] is True
    assert data['Total'] == '-20.00'
    assert 'Parse_Warnings' not in data


@pytest.mark.parametrize('fixture', FIXTURES)
def test_every_fixture_reconciles_net_plus_vat_to_total(fixture):
    data = parse(fixture)
    nets = sum(float(data[k]) for k in ('VAT 0%', 'VAT 9%', 'VAT 13.5%', 'VAT 23%'))
    assert round(nets + data['Total_VAT'], 2) == float(data['Total'])


@pytest.mark.parametrize('fixture', FIXTURES)
def test_every_fixture_parses_cleanly(fixture):
    data = parse(fixture)
    assert data['Supplier'] == 'Oak & Oat Farm'
    assert data['Invoice Number'] != 'Not found'
    assert data['Invoice Date'] != 'Not found'
    assert 'Parse_Warnings' not in data
