<?php

namespace Tests\Feature;

use App\Jobs\ParseInvoiceFile;
use App\Models\AccountingSupplier;
use App\Models\Delivery;
use App\Models\DeliveryDocument;
use App\Models\Invoice;
use App\Models\InvoiceBulkUpload;
use App\Models\InvoiceUploadFile;
use App\Models\User;
use App\Services\DeliveryInvoiceHandoffService;
use App\Services\InvoiceCreationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A Dynamis or Independent docket's invoice PDF is put through Invoice Bulk
 * Upload automatically (docs/deliveries/README.md, "Invoices to accounts").
 */
class DeliveryInvoiceHandoffTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('private');
        Queue::fake();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    private function accountsSupplier(string $name, int $posId): AccountingSupplier
    {
        return AccountingSupplier::create([
            'code' => strtoupper($name), 'name' => $name,
            'external_pos_id' => (string) $posId, 'is_pos_linked' => true,
        ]);
    }

    private function docket(int $posSupplierId): Delivery
    {
        return Delivery::create([
            'delivery_number' => 'DEL-TEST-'.$posSupplierId.'-'.(Delivery::count() + 1),
            'supplier_id' => $posSupplierId,
            'delivery_date' => '2026-12-10',
            'status' => 'draft',
        ]);
    }

    private function document(Delivery $delivery, string $name, string $type = 'invoice_pdf', ?string $contents = null): DeliveryDocument
    {
        $contents ??= self::PDF.$name;
        $path = "deliveries/2026/12/{$delivery->id}/{$name}";
        Storage::disk('private')->put($path, $contents);

        return DeliveryDocument::create([
            'delivery_id' => $delivery->id,
            'original_filename' => $name,
            'stored_filename' => $name,
            'file_path' => $path,
            'mime_type' => $type === 'invoice_pdf' ? 'application/pdf' : 'text/csv',
            'file_size' => strlen($contents),
            'file_hash' => hash('sha256', $contents),
            'document_type' => $type,
            'uploaded_by' => $this->user->id,
        ]);
    }

    private function handoff(Delivery $delivery): ?InvoiceBulkUpload
    {
        return app(DeliveryInvoiceHandoffService::class)->handoff($delivery);
    }

    public function test_a_dynamis_docket_pdf_goes_into_a_bulk_upload_batch_and_is_queued(): void
    {
        $supplier = $this->accountsSupplier('Dynamis', 56);
        $delivery = $this->docket(56);
        $document = $this->document($delivery, 'FC10006631.pdf');

        $batch = $this->handoff($delivery);

        $this->assertNotNull($batch);
        $this->assertSame('processing', $batch->status);
        $this->assertSame(1, $batch->total_files);
        $this->assertSame($this->user->id, $batch->user_id);
        $this->assertSame($delivery->id, $batch->metadata['delivery_id']);

        $file = InvoiceUploadFile::sole();
        $this->assertSame($document->file_hash, $file->file_hash);
        $this->assertSame('FC10006631.pdf', $file->original_filename);
        $this->assertSame('uploaded', $file->status);
        $this->assertSame($supplier->id, $file->accounting_supplier_id);
        $this->assertSame(self::PDF.'FC10006631.pdf', Storage::disk('local')->get($file->temp_path));

        $this->assertSame($file->id, $document->fresh()->invoice_upload_file_id);
        Queue::assertPushed(ParseInvoiceFile::class, 1);
    }

    public function test_an_independent_docket_with_two_pdfs_makes_two_files_in_one_batch(): void
    {
        $this->accountsSupplier('Independent', 37);
        $delivery = $this->docket(37);
        $this->document($delivery, 'a.pdf');
        $this->document($delivery, 'b.pdf');

        $batch = $this->handoff($delivery);

        $this->assertSame(1, InvoiceBulkUpload::count());
        $this->assertSame(2, $batch->files()->count());
        Queue::assertPushed(ParseInvoiceFile::class, 2);
    }

    public function test_a_pdf_already_in_accounts_is_linked_not_uploaded_again(): void
    {
        $this->accountsSupplier('Dynamis', 56);
        $delivery = $this->docket(56);
        $document = $this->document($delivery, 'FC1.pdf');

        $earlier = InvoiceBulkUpload::create(['batch_id' => 'BATCH-EARLIER', 'user_id' => $this->user->id, 'total_files' => 1, 'status' => 'completed']);
        $existing = InvoiceUploadFile::create([
            'bulk_upload_id' => $earlier->id, 'original_filename' => 'FC1.pdf', 'stored_filename' => 'x.pdf',
            'mime_type' => 'application/pdf', 'file_size' => 10, 'file_hash' => $document->file_hash, 'status' => 'completed',
        ]);

        $this->assertNull($this->handoff($delivery));

        $this->assertSame(1, InvoiceUploadFile::count());
        $this->assertSame($existing->id, $document->fresh()->invoice_upload_file_id);
        Queue::assertNothingPushed();
    }

    public function test_handing_off_twice_does_nothing_the_second_time(): void
    {
        $this->accountsSupplier('Dynamis', 56);
        $delivery = $this->docket(56);
        $this->document($delivery, 'FC1.pdf');

        $this->handoff($delivery);
        $this->assertNull($this->handoff($delivery));

        $this->assertSame(1, InvoiceUploadFile::count());
        Queue::assertPushed(ParseInvoiceFile::class, 1);
    }

    public function test_other_suppliers_and_non_invoice_documents_are_left_alone(): void
    {
        $udea = $this->docket(5);
        $this->document($udea, 'Order_123.pdf');

        $independentCsv = $this->docket(37);
        $this->document($independentCsv, 'order.csv', 'csv_import');

        $dynamisXlsx = $this->docket(56);
        $this->document($dynamisXlsx, 'historique.xlsx', 'dynamis_xlsx');

        $this->assertNull($this->handoff($udea));
        $this->assertNull($this->handoff($independentCsv));
        $this->assertNull($this->handoff($dynamisXlsx));

        $this->assertSame(0, InvoiceBulkUpload::count());
        Queue::assertNothingPushed();
    }

    public function test_it_can_be_switched_off(): void
    {
        config(['invoices.delivery_handoff.enabled' => false]);
        $delivery = $this->docket(56);
        $this->document($delivery, 'FC1.pdf');

        $this->assertNull($this->handoff($delivery));
        $this->assertSame(0, InvoiceUploadFile::count());
    }

    public function test_a_failure_is_swallowed_and_leaves_nothing_behind(): void
    {
        $this->accountsSupplier('Dynamis', 56);
        $delivery = $this->docket(56);
        $document = $this->document($delivery, 'FC1.pdf');

        // Make creating the batch fail.
        InvoiceBulkUpload::creating(fn () => throw new \RuntimeException('boom'));

        $this->assertNull($this->handoff($delivery));

        $this->assertSame(0, InvoiceUploadFile::count());
        $this->assertNull($document->fresh()->invoice_upload_file_id);
        Queue::assertNothingPushed();

        InvoiceBulkUpload::flushEventListeners();
    }

    private function parsedFile(array $attributes): InvoiceUploadFile
    {
        $batch = InvoiceBulkUpload::create(['batch_id' => 'BATCH-'.uniqid(), 'user_id' => $this->user->id, 'total_files' => 1, 'status' => 'processing']);

        return InvoiceUploadFile::create(array_merge([
            'bulk_upload_id' => $batch->id, 'original_filename' => 'FC1.pdf', 'stored_filename' => 'x.pdf',
            'mime_type' => 'application/pdf', 'file_size' => 10, 'file_hash' => uniqid(), 'status' => 'parsed',
            'parsed_invoice_date' => '2026-12-10', 'parsed_total_amount' => 100,
            'parsed_vat_data' => ['vat_23' => ['net' => 0, 'vat' => 0], 'vat_13_5' => ['net' => 0, 'vat' => 0], 'vat_9' => ['net' => 0, 'vat' => 0], 'vat_0' => ['net' => 100, 'vat' => 0]],
        ], $attributes));
    }

    public function test_a_handed_off_file_uses_the_dockets_supplier_whatever_name_was_read(): void
    {
        $supplier = $this->accountsSupplier('Dynamis', 56);

        $file = $this->parsedFile([
            'supplier_detected' => 'Dynamis France SAS', 'accounting_supplier_id' => $supplier->id,
            'parsed_invoice_number' => 'FC10006631',
        ]);

        $invoice = (new InvoiceCreationService)->createFromParsedFile($file);

        $this->assertNotNull($invoice);
        $this->assertSame($supplier->id, $invoice->supplier_id);
        $this->assertSame('FC10006631', $invoice->supplier_invoice_reference);
        $this->assertSame(1, AccountingSupplier::count());
    }

    public function test_the_same_supplier_invoice_number_is_a_duplicate_whatever_the_date_and_amount(): void
    {
        $supplier = $this->accountsSupplier('Dynamis', 56);

        Invoice::create([
            'invoice_number' => 'BU-2026-000001', 'supplier_invoice_reference' => 'FC10006631',
            'supplier_id' => $supplier->id, 'supplier_name' => 'Dynamis',
            'invoice_date' => '2026-11-01', 'total_amount' => 999,
        ]);

        $file = $this->parsedFile(['supplier_detected' => 'Dynamis', 'parsed_invoice_number' => 'FC10006631']);

        $this->assertNull((new InvoiceCreationService)->createFromParsedFile($file));
        $this->assertSame('review', $file->fresh()->status);
        $this->assertStringContainsString('BU-2026-000001', $file->fresh()->error_message);
        $this->assertSame(1, Invoice::count());

        // A different number from the same supplier is not held back.
        $other = $this->parsedFile(['supplier_detected' => 'Dynamis', 'parsed_invoice_number' => 'FC10006632']);
        $this->assertNotNull((new InvoiceCreationService)->createFromParsedFile($other));
    }

    public function test_the_invoice_knows_its_docket(): void
    {
        $supplier = $this->accountsSupplier('Dynamis', 56);
        $delivery = $this->docket(56);
        $document = $this->document($delivery, 'FC1.pdf');
        $this->handoff($delivery);

        $invoice = Invoice::create([
            'invoice_number' => 'BU-1', 'supplier_id' => $supplier->id, 'supplier_name' => 'Dynamis',
            'invoice_date' => '2026-12-10', 'total_amount' => 10,
        ]);
        $document->fresh()->invoiceUploadFile->update(['invoice_id' => $invoice->id]);

        $this->assertSame([$delivery->id], $invoice->deliveries()->pluck('id')->all());
    }
}
