<?php

namespace App\Services;

use App\Jobs\ParseInvoiceFile;
use App\Models\AccountingSupplier;
use App\Models\Delivery;
use App\Models\DeliveryDocument;
use App\Models\InvoiceBulkUpload;
use App\Models\InvoiceUploadFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Hands a docket's invoice PDF to accounts.
 *
 * Some suppliers (Dynamis, Independent) send one PDF that is both the delivery
 * docket and the accounts invoice. When such a docket is imported, each PDF is
 * put into the Invoice Bulk Upload pipeline as if it had been uploaded there:
 * same parser, same review queue, same auto-create rules. Nothing about the
 * invoice is taken from the docket's own parse.
 *
 * See docs/deliveries/README.md ("Invoices to accounts").
 */
class DeliveryInvoiceHandoffService
{
    /** Upload-file states that do not count as "already in accounts". */
    private const DEAD_STATUSES = ['failed', 'rejected'];

    /**
     * Never throws: a problem here must not fail the docket import.
     * Returns the batch the PDFs went into, or null when nothing was handed off.
     */
    public function handoff(Delivery $delivery): ?InvoiceBulkUpload
    {
        try {
            return $this->run($delivery);
        } catch (\Throwable $e) {
            Log::error('Delivery invoice handoff failed', [
                'delivery_id' => $delivery->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /** Whether dockets of this till supplier send their invoice PDF to accounts. */
    public function applies(Delivery $delivery): bool
    {
        return config('invoices.delivery_handoff.enabled', true)
            && in_array((int) $delivery->supplier_id, config('invoices.delivery_handoff.pos_supplier_ids', []), true);
    }

    private function run(Delivery $delivery): ?InvoiceBulkUpload
    {
        if (! $this->applies($delivery)) {
            return null;
        }

        $documents = $delivery->documents()
            ->where('document_type', 'invoice_pdf')
            ->whereNull('invoice_upload_file_id')
            ->get()
            ->filter(fn (DeliveryDocument $document) => $document->isPdf() && $document->exists());

        if ($documents->isEmpty()) {
            return null;
        }

        $supplier = AccountingSupplier::where('external_pos_id', (string) $delivery->supplier_id)->first();
        $userId = auth()->id() ?? $documents->first()->uploaded_by;

        if (! $userId) {
            throw new \RuntimeException('No user to own the invoice upload batch.');
        }

        $storedPaths = [];

        try {
            [$batch, $files] = DB::transaction(function () use ($delivery, $documents, $supplier, $userId, &$storedPaths) {
                $batch = null;
                $files = [];

                foreach ($documents as $document) {
                    // The same PDF already went to accounts (bulk-uploaded first, or on another docket).
                    $existing = InvoiceUploadFile::where('file_hash', $document->file_hash)
                        ->whereNotIn('status', self::DEAD_STATUSES)
                        ->latest('id')
                        ->first();

                    if ($existing) {
                        $document->update(['invoice_upload_file_id' => $existing->id]);

                        continue;
                    }

                    $batch ??= InvoiceBulkUpload::create([
                        'batch_id' => InvoiceBulkUpload::generateBatchId(),
                        'user_id' => $userId,
                        'total_files' => 0,
                        'status' => 'uploading',
                        'metadata' => [
                            'source' => 'delivery',
                            'delivery_id' => $delivery->id,
                            'delivery_number' => $delivery->delivery_number,
                        ],
                    ]);

                    $file = $this->copyIntoBatch($batch, $document, $supplier, $storedPaths);
                    $document->update(['invoice_upload_file_id' => $file->id]);
                    $files[] = $file;
                }

                if ($batch) {
                    $batch->update(['total_files' => count($files), 'status' => 'uploaded']);
                    $batch->markAsStarted();
                }

                return [$batch, $files];
            });
        } catch (\Throwable $e) {
            foreach ($storedPaths as $path) {
                Storage::disk('local')->delete($path);
            }

            throw $e;
        }

        foreach ($files as $file) {
            $this->prepare($file);
            ParseInvoiceFile::dispatch($file);
        }

        if ($batch) {
            Log::info('Delivery invoice PDFs handed to accounts', [
                'delivery_id' => $delivery->id,
                'batch_id' => $batch->batch_id,
                'files' => count($files),
            ]);
        }

        return $batch;
    }

    /** Copy the docket's PDF into the batch's temp folder, as the bulk upload does with an uploaded file. */
    private function copyIntoBatch(InvoiceBulkUpload $batch, DeliveryDocument $document, ?AccountingSupplier $supplier, array &$storedPaths): InvoiceUploadFile
    {
        $folder = config('invoices.bulk_upload.temp_path').'/'.$batch->batch_id;
        $disk = Storage::disk('local');

        $disk->makeDirectory($folder);
        // The queue worker runs as another user and must be able to read and write here.
        @chmod($disk->path($folder), 0775);

        $storedName = Str::uuid().'.pdf';
        $path = $folder.'/'.$storedName;

        $disk->put($path, Storage::disk('private')->get($document->file_path));
        $storedPaths[] = $path;
        @chmod($disk->path($path), 0664);

        return InvoiceUploadFile::create([
            'bulk_upload_id' => $batch->id,
            'original_filename' => $document->original_filename,
            'stored_filename' => $storedName,
            'temp_path' => $path,
            'mime_type' => $document->mime_type,
            'file_size' => $document->file_size,
            // The docket document's hash, so the same PDF bulk-uploaded later is recognised.
            'file_hash' => $document->file_hash,
            'accounting_supplier_id' => $supplier?->id,
            'status' => 'uploaded',
            'upload_progress' => 100,
            'uploaded_at' => now(),
        ]);
    }

    /** Compression and page count, as after a bulk upload. Neither is needed for parsing. */
    private function prepare(InvoiceUploadFile $file): void
    {
        try {
            $compression = app(PdfCompressionService::class)->compress($file->temp_file_path);
            if ($compression['compressed'] ?? false) {
                $file->update(['file_size' => $compression['new_size']]);
            }

            $pages = app(PdfSplittingService::class)->getPageCount($file);
            if ($pages > 0) {
                $file->update(['page_count' => $pages]);
            }
        } catch (\Throwable $e) {
            Log::warning('Delivery invoice handoff: could not compress or count pages', [
                'file_id' => $file->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
