<?php

namespace Tests\Feature;

use App\Models\AccountingSupplier;
use App\Models\Invoice;
use App\Models\Role;
use App\Models\SupplierPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Supplier payments: one record per payment per supplier, kept in step with
 * the invoices' own payment columns, and the page and CSV built on them.
 */
class SupplierPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function actor(): User
    {
        $role = Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin']);

        return User::factory()->create(['role_id' => $role->id]);
    }

    private function supplier(string $name): AccountingSupplier
    {
        return AccountingSupplier::create(['code' => strtoupper($name), 'name' => $name]);
    }

    private function invoice(AccountingSupplier $supplier, float $total, array $extra = []): Invoice
    {
        return Invoice::create(array_merge([
            'invoice_number' => 'INV-'.(++$this->seq),
            'supplier_id' => $supplier->id,
            'supplier_name' => $supplier->name,
            'invoice_date' => '2026-11-01',
            'total_amount' => $total,
        ], $extra));
    }

    public function test_bulk_mark_paid_creates_one_payment_per_supplier_with_the_note(): void
    {
        $udea = $this->supplier('Udea');
        $dynamis = $this->supplier('Dynamis');
        $a = $this->invoice($udea, 100);
        $b = $this->invoice($udea, 50.50, ['notes' => 'Existing note']);
        $c = $this->invoice($dynamis, 20);

        $this->actingAs($this->actor())->postJson(route('invoices.bulk-mark-paid'), [
            'invoice_ids' => [$a->id, $b->id, $c->id],
            'payment_date' => '2026-12-01',
            'payment_method' => 'bank_transfer',
            'payment_reference' => 'TXN-1',
            'notes' => 'Includes 5.50 carried over',
        ])->assertOk()->assertJson(['updated_count' => 3]);

        $this->assertSame(2, SupplierPayment::count());

        $payment = SupplierPayment::where('supplier_id', $udea->id)->with('invoices')->sole();
        $this->assertSame('Includes 5.50 carried over', $payment->notes);
        $this->assertSame('TXN-1', $payment->payment_reference);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $payment->invoices->pluck('id')->all());
        $this->assertSame(150.50, $payment->total);

        $this->assertSame('paid', $a->fresh()->payment_status);
        $this->assertStringStartsWith('Existing note', $b->fresh()->notes);
        $this->assertStringEndsWith('Includes 5.50 carried over', $b->fresh()->notes);
    }

    public function test_two_payments_to_one_supplier_on_one_day_stay_separate(): void
    {
        $udea = $this->supplier('Udea');
        $user = $this->actor();

        foreach ([$this->invoice($udea, 10), $this->invoice($udea, 20)] as $invoice) {
            $this->actingAs($user)->post(route('invoices.mark-paid', $invoice), [
                'payment_date' => '2026-12-01',
                'payment_method' => 'bank_transfer',
            ])->assertRedirect();
        }

        $this->assertSame(2, SupplierPayment::count());
    }

    public function test_marking_paid_from_the_invoice_page_keeps_the_invoices_own_notes(): void
    {
        $invoice = $this->invoice($this->supplier('Udea'), 10, ['notes' => 'Keep me']);

        $this->actingAs($this->actor())->post(route('invoices.mark-paid', $invoice), [
            'payment_date' => '2026-12-01',
        ])->assertRedirect();

        $this->assertSame('Keep me', $invoice->fresh()->notes);
    }

    public function test_marking_unpaid_detaches_and_removes_an_emptied_payment(): void
    {
        $udea = $this->supplier('Udea');
        $a = $this->invoice($udea, 10);
        $b = $this->invoice($udea, 20);
        $user = $this->actor();

        $this->actingAs($user)->postJson(route('invoices.bulk-mark-paid'), [
            'invoice_ids' => [$a->id, $b->id],
            'payment_date' => '2026-12-01',
        ])->assertOk();

        $this->actingAs($user)->patch(route('invoices.mark-unpaid', $a))->assertRedirect();

        $this->assertNull($a->fresh()->supplier_payment_id);
        $this->assertSame(20.0, SupplierPayment::with('invoices')->sole()->total);

        $this->actingAs($user)->patch(route('invoices.mark-unpaid', $b))->assertRedirect();

        $this->assertSame(0, SupplierPayment::count());
    }

    public function test_an_invoice_paid_by_any_other_route_still_gets_a_payment(): void
    {
        $udea = $this->supplier('Udea');
        $a = $this->invoice($udea, 10);
        $b = $this->invoice($udea, 20);

        // What the bank reconciliation and the OSAccounts sync do.
        $a->update(['payment_status' => 'paid', 'payment_date' => '2026-12-02', 'payment_method' => 'bank_transfer']);
        $b->update(['payment_status' => 'paid', 'payment_date' => '2026-12-02', 'payment_method' => 'bank_transfer']);

        $payment = SupplierPayment::with('invoices')->sole();
        $this->assertSame(30.0, $payment->total);

        // Correcting one invoice's date moves it to a payment of its own.
        $b->update(['payment_date' => '2026-12-03']);

        $this->assertSame(2, SupplierPayment::count());
        $this->assertNotSame($a->fresh()->supplier_payment_id, $b->fresh()->supplier_payment_id);
    }

    public function test_page_filters_by_supplier_and_shows_invoices_and_note(): void
    {
        $udea = $this->supplier('Udea');
        $dynamis = $this->supplier('Dynamis');
        $user = $this->actor();

        $this->actingAs($user)->postJson(route('invoices.bulk-mark-paid'), [
            'invoice_ids' => [
                $this->invoice($udea, 100, ['invoice_number' => 'UD-1'])->id,
                $this->invoice($udea, 25, ['invoice_number' => 'UD-2'])->id,
                $this->invoice($dynamis, 40, ['invoice_number' => 'DY-1'])->id,
            ],
            'payment_date' => '2026-12-01',
            'notes' => 'Paid short by agreement',
        ])->assertOk();

        $range = ['start_date' => '2026-12-01', 'end_date' => '2026-12-31'];

        $this->actingAs($user)->get(route('suppliers.payments', $range))
            ->assertOk()->assertSee('UD-1')->assertSee('DY-1')->assertSee('165.00');

        $this->actingAs($user)->get(route('suppliers.payments', $range + ['supplier_id' => $udea->id]))
            ->assertOk()
            ->assertSee('UD-1')->assertSee('UD-2')->assertDontSee('DY-1')
            ->assertSee('Paid short by agreement')
            ->assertSee('125.00');

        $this->actingAs($user)->get(route('suppliers.payments', ['start_date' => '2026-11-01', 'end_date' => '2026-11-30']))
            ->assertOk()->assertDontSee('UD-1');
    }

    public function test_csv_has_one_row_per_invoice_for_the_chosen_supplier(): void
    {
        $udea = $this->supplier('Udea');
        $dynamis = $this->supplier('Dynamis');
        $user = $this->actor();

        $this->actingAs($user)->postJson(route('invoices.bulk-mark-paid'), [
            'invoice_ids' => [
                $this->invoice($udea, 1100, ['invoice_number' => 'UD-1'])->id,
                $this->invoice($udea, 25, ['invoice_number' => 'UD-2'])->id,
                $this->invoice($dynamis, 40, ['invoice_number' => 'DY-1'])->id,
            ],
            'payment_date' => '2026-12-01',
            'payment_method' => 'bank_transfer',
            'payment_reference' => 'TXN-9',
            'notes' => 'A note, with a comma',
        ])->assertOk();

        $response = $this->actingAs($user)->get(route('suppliers.payments.export', [
            'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'supplier_id' => $udea->id,
        ]))->assertOk();

        $this->assertStringContainsString('supplier-payments-udea-2026-12-01-to-2026-12-31.csv', $response->headers->get('Content-Disposition'));

        $lines = array_values(array_filter(explode("\n", ltrim($response->streamedContent(), "\xEF\xBB\xBF"))));
        $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', '\\'), $lines);

        $this->assertCount(3, $rows);
        $this->assertSame('Invoice Number', $rows[0][5]);
        $this->assertSame(['01/12/2026', 'Udea', 'Bank Transfer', 'TXN-9', '1125.00', 'UD-1', '', '01/11/2026', '1100.00', 'A note, with a comma'], $rows[1]);
        $this->assertSame('UD-2', $rows[2][5]);
    }
}
