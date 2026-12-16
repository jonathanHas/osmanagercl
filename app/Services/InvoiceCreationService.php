<?php

namespace App\Services;

use App\Models\AccountingSupplier;
use App\Models\Invoice;
use App\Models\InvoiceUploadFile;
use App\Models\InvoiceVatLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class InvoiceCreationService
{
    /**
     * Create an invoice from a parsed upload file
     *
     * @param  bool  $skipDuplicateCheck  Whether to skip duplicate checking (for manual review override)
     */
    public function createFromParsedFile(InvoiceUploadFile $file, bool $skipDuplicateCheck = false): ?Invoice
    {
        try {
            return DB::transaction(function () use ($file, $skipDuplicateCheck) {
                // Find or create supplier
                // A file handed over from a delivery docket already knows its supplier.
                $supplier = ($file->accounting_supplier_id ? AccountingSupplier::find($file->accounting_supplier_id) : null)
                    ?? $this->findOrCreateSupplier($file->supplier_detected);

                // Parse VAT data from JSON
                $vatData = is_string($file->parsed_vat_data)
                    ? json_decode($file->parsed_vat_data, true)
                    : $file->parsed_vat_data;

                // Handle missing VAT data
                if (empty($vatData)) {
                    $vatData = [
                        'vat_23' => ['net' => 0, 'vat' => 0],
                        'vat_13_5' => ['net' => 0, 'vat' => 0],
                        'vat_9' => ['net' => 0, 'vat' => 0],
                        'vat_0' => ['net' => 0, 'vat' => 0],
                    ];
                }

                // Handle both old format (simple floats) and new format (net/vat objects)
                // Check if we have the new format (with 'net' and 'vat' keys)
                if (isset($vatData['vat_0']) && is_array($vatData['vat_0']) && isset($vatData['vat_0']['net'])) {
                    // New format with net and vat amounts
                    $standardNet = $vatData['vat_23']['net'] ?? 0;
                    $standardVat = $vatData['vat_23']['vat'] ?? 0;
                    $reducedNet = $vatData['vat_13_5']['net'] ?? 0;
                    $reducedVat = $vatData['vat_13_5']['vat'] ?? 0;
                    $secondReducedNet = $vatData['vat_9']['net'] ?? 0;
                    $secondReducedVat = $vatData['vat_9']['vat'] ?? 0;
                    $zeroNet = $vatData['vat_0']['net'] ?? 0;
                    $zeroVat = 0; // Always 0 for zero-rated
                } else {
                    // Old format with simple floats (net amounts only)
                    // Calculate VAT amounts based on rates
                    $zeroNet = $vatData['vat_0'] ?? 0;
                    $zeroVat = 0;
                    $secondReducedNet = $vatData['vat_9'] ?? 0;
                    $secondReducedVat = $secondReducedNet * 0.09;
                    $reducedNet = $vatData['vat_13_5'] ?? 0;
                    $reducedVat = $reducedNet * 0.135;
                    $standardNet = $vatData['vat_23'] ?? 0;
                    $standardVat = $standardNet * 0.23;
                }

                // Calculate totals
                $subtotal = $standardNet + $reducedNet + $secondReducedNet + $zeroNet;
                $vatAmount = $standardVat + $reducedVat + $secondReducedVat + $zeroVat;
                // Always calculate total from subtotal + VAT for accuracy
                $totalAmount = $subtotal + $vatAmount;

                // Check for duplicate invoices (unless explicitly skipped)
                if (! $skipDuplicateCheck) {
                    $duplicateCheck = $this->checkForDuplicateInvoice(
                        $supplier->id,
                        $file->parsed_invoice_date,
                        $totalAmount,
                        $file->parsed_invoice_number
                    );

                    if ($duplicateCheck) {
                        // Mark as review if potential duplicate found
                        $file->status = 'review';
                        $file->error_message = 'Potential duplicate invoice found: '.$duplicateCheck->invoice_number.
                                              ' (ID: '.$duplicateCheck->id.')';
                        $file->save();

                        Log::warning('Potential duplicate invoice detected', [
                            'file_id' => $file->id,
                            'existing_invoice_id' => $duplicateCheck->id,
                            'existing_invoice_number' => $duplicateCheck->invoice_number,
                            'supplier' => $supplier->name,
                            'date' => $file->parsed_invoice_date,
                            'amount' => $totalAmount,
                        ]);

                        return null;
                    }
                } else {
                    // Log that we're creating despite potential duplicate
                    Log::info('Creating invoice with duplicate check skipped (manual override)', [
                        'file_id' => $file->id,
                        'supplier' => $supplier->name,
                        'date' => $file->parsed_invoice_date,
                        'amount' => $totalAmount,
                    ]);
                }

                // Always generate system invoice number (consistent sequential)
                $invoiceNumber = 'BU-'.date('Y').'-'.str_pad($file->id, 6, '0', STR_PAD_LEFT);

                // Get supplier's invoice reference if available
                $supplierInvoiceReference = $file->parsed_invoice_number;

                // Create invoice
                $invoice = Invoice::create([
                    'invoice_number' => $invoiceNumber,
                    'supplier_invoice_reference' => $supplierInvoiceReference,
                    'supplier_id' => $supplier->id,
                    'supplier_name' => $supplier->name,
                    'invoice_date' => $file->parsed_invoice_date ?: now(),
                    'due_date' => $file->parsed_invoice_date ?
                        \Carbon\Carbon::parse($file->parsed_invoice_date)->addDays(30) :
                        now()->addDays(30),
                    'subtotal' => $subtotal,
                    'vat_amount' => $vatAmount,
                    'total_amount' => $totalAmount,

                    // VAT breakdown
                    'standard_net' => $standardNet,
                    'standard_vat' => $standardVat,
                    'reduced_net' => $reducedNet,
                    'reduced_vat' => $reducedVat,
                    'second_reduced_net' => $secondReducedNet,
                    'second_reduced_vat' => $secondReducedVat,
                    'zero_net' => $zeroNet,
                    'zero_vat' => $zeroVat,

                    // Status and metadata
                    'payment_status' => $this->determinePaymentStatus($file),
                    'payment_date' => $this->determinePaymentDate($file),
                    'payment_method' => $this->determinePaymentMethod($file),
                    'expense_category' => 'bulk_upload',
                    'notes' => $this->buildInvoiceNotes($file),

                    // Audit fields
                    'created_by' => auth()->id() ?: $file->created_by,
                    'updated_by' => auth()->id() ?: $file->created_by,
                ]);

                // Create VAT lines for better detail tracking
                $this->createVatLines($invoice, $vatData);

                // Link the uploaded file to the created invoice
                $file->invoice_id = $invoice->id;
                $file->status = 'completed';
                $file->save();

                // Move uploaded file to invoice attachments
                $this->createInvoiceAttachment($invoice, $file);

                Log::info('Invoice created from bulk upload', [
                    'invoice_id' => $invoice->id,
                    'file_id' => $file->id,
                    'supplier' => $supplier->name,
                    'total' => $totalAmount,
                ]);

                // Compute RTD for Udea invoices with parsed line data
                $this->computeRtdIfApplicable($invoice, $file);

                // Utility bills also feed the Electricity section (docs/features/electricity.md)
                $this->queueElectricityImport($invoice, $supplier);

                return $invoice;
            });
        } catch (\Exception $e) {
            Log::error('Failed to create invoice from parsed file', [
                'file_id' => $file->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            // Mark file as failed
            $file->status = 'failed';
            $file->error_message = 'Failed to create invoice: '.$e->getMessage();
            $file->save();

            return null;
        }
    }

    /**
     * Find or create supplier based on detected name
     */
    private function findOrCreateSupplier(string $supplierName): AccountingSupplier
    {
        // Clean the supplier name
        $supplierName = trim($supplierName);

        // Try exact match first
        $supplier = AccountingSupplier::where('name', $supplierName)->first();

        // Try case-insensitive match
        if (! $supplier) {
            $supplier = AccountingSupplier::whereRaw('LOWER(name) = ?', [strtolower($supplierName)])->first();
        }

        // Try partial match for common variations
        if (! $supplier) {
            // Remove common suffixes like Ltd, Limited, etc.
            $cleanName = preg_replace('/\s+(ltd|limited|inc|corp|plc|co\.|company)\.?$/i', '', $supplierName);
            $supplier = AccountingSupplier::whereRaw('LOWER(name) LIKE ?', ['%'.strtolower($cleanName).'%'])->first();
        }

        // Create new supplier if not found
        if (! $supplier) {
            $supplier = AccountingSupplier::create([
                'code' => $this->generateSupplierCode($supplierName),
                'name' => $supplierName,
                'supplier_type' => 'other',
                'status' => 'active',
                'is_active' => true,
                'is_bulk_upload_created' => true,
                'created_by' => auth()->id() ?: 1,
                'updated_by' => auth()->id() ?: 1,
            ]);

            Log::info('Created new supplier from bulk upload', [
                'supplier_id' => $supplier->id,
                'name' => $supplierName,
            ]);
        }

        return $supplier;
    }

    /**
     * Generate a unique supplier code
     */
    private function generateSupplierCode(string $name): string
    {
        // Create code from name (first 3-4 letters)
        $nameCode = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name), 0, 4));

        // Add timestamp for uniqueness
        $timestamp = now()->format('ymd');
        $code = $nameCode.$timestamp;

        // Ensure uniqueness
        $counter = 1;
        $originalCode = $code;
        while (AccountingSupplier::where('code', $code)->exists()) {
            $code = $originalCode.$counter;
            $counter++;
        }

        return $code;
    }

    /**
     * Create VAT lines for the invoice
     */
    private function createVatLines(Invoice $invoice, array $vatData): void
    {
        $lineNumber = 1;

        // Standard rate (23%)
        if (($vatData['vat_23']['net'] ?? 0) > 0) {
            InvoiceVatLine::create([
                'invoice_id' => $invoice->id,
                'vat_category' => 'STANDARD',
                'net_amount' => $vatData['vat_23']['net'],
                'line_number' => $lineNumber++,
                'created_by' => $invoice->created_by,
            ]);
        }

        // Reduced rate (13.5%)
        if (($vatData['vat_13_5']['net'] ?? 0) > 0) {
            InvoiceVatLine::create([
                'invoice_id' => $invoice->id,
                'vat_category' => 'REDUCED',
                'net_amount' => $vatData['vat_13_5']['net'],
                'line_number' => $lineNumber++,
                'created_by' => $invoice->created_by,
            ]);
        }

        // Second reduced rate (9%)
        if (($vatData['vat_9']['net'] ?? 0) > 0) {
            InvoiceVatLine::create([
                'invoice_id' => $invoice->id,
                'vat_category' => 'SECOND_REDUCED',
                'net_amount' => $vatData['vat_9']['net'],
                'line_number' => $lineNumber++,
                'created_by' => $invoice->created_by,
            ]);
        }

        // Zero rate (0%)
        if (($vatData['vat_0']['net'] ?? 0) > 0) {
            InvoiceVatLine::create([
                'invoice_id' => $invoice->id,
                'vat_category' => 'ZERO',
                'net_amount' => $vatData['vat_0']['net'],
                'line_number' => $lineNumber++,
                'created_by' => $invoice->created_by,
            ]);
        }
    }

    /**
     * Create invoice attachment from uploaded file
     */
    private function createInvoiceAttachment(Invoice $invoice, InvoiceUploadFile $file): void
    {
        // Check if temp file exists
        if (! $file->temp_path || ! $file->tempFileExists()) {
            Log::warning('Temp file not found for attachment creation', [
                'invoice_id' => $invoice->id,
                'file_id' => $file->id,
                'temp_path' => $file->temp_path,
            ]);

            return;
        }

        try {
            // Set umask to ensure proper permissions for new files/directories
            $oldUmask = umask(0002); // This ensures group write permissions

            // Get the full path to the temp file
            $tempFilePath = $file->temp_file_path;

            // Generate filename for permanent storage
            $filename = $file->stored_filename ?: \Str::uuid().'.'.pathinfo($file->original_filename, PATHINFO_EXTENSION);

            // Create permanent path using year/month structure to avoid permission issues
            $year = $invoice->invoice_date ? $invoice->invoice_date->format('Y') : now()->format('Y');
            $month = $invoice->invoice_date ? $invoice->invoice_date->format('m') : now()->format('m');
            $permanentPath = "invoices/{$year}/{$month}/{$invoice->id}/{$filename}";

            // Ensure directories exist with proper permissions
            $this->ensureDirectoryExistsWithPermissions($permanentPath);

            // Copy file to permanent location
            $tempFileContent = file_get_contents($tempFilePath);
            Storage::disk('local')->put($permanentPath, $tempFileContent);

            // Fix file and directory permissions to ensure web server can access files
            $this->fixAttachmentPermissions($permanentPath);

            // Restore original umask
            umask($oldUmask);

            // Create attachment record
            $invoice->attachments()->create([
                'original_filename' => $file->original_filename,
                'stored_filename' => $filename,
                'file_path' => $permanentPath,
                'file_size' => $file->file_size,
                'mime_type' => $file->mime_type,
                'file_hash' => $file->file_hash,
                'attachment_type' => 'invoice_scan',  // Changed to valid enum value
                'is_primary' => true,
                'uploaded_by' => $invoice->created_by,
                'uploaded_at' => now(),
            ]);

            Log::info('Invoice attachment created successfully', [
                'invoice_id' => $invoice->id,
                'file_id' => $file->id,
                'attachment_path' => $permanentPath,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to create invoice attachment', [
                'invoice_id' => $invoice->id,
                'file_id' => $file->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    /**
     * Check for potential duplicate invoices
     */
    private function checkForDuplicateInvoice(int $supplierId, ?string $invoiceDate, float $totalAmount, ?string $supplierReference = null): ?Invoice
    {
        // Same supplier, same invoice number: the same invoice whatever the date or amount read.
        if ($byReference = Invoice::findBySupplierReference($supplierId, $supplierReference)) {
            return $byReference;
        }

        if (! $invoiceDate) {
            return null;
        }

        $dateCarbon = \Carbon\Carbon::parse($invoiceDate);

        // Look for invoices from the same supplier within 1 day and similar amount
        $query = Invoice::where('supplier_id', $supplierId)
            ->whereBetween('invoice_date', [
                $dateCarbon->copy()->subDay()->format('Y-m-d'),
                $dateCarbon->copy()->addDay()->format('Y-m-d'),
            ]);

        // Check for similar amounts (within €0.50)
        $potentialDuplicates = $query->get()->filter(function ($invoice) use ($totalAmount) {
            return abs($invoice->total_amount - $totalAmount) <= 0.50;
        });

        return $potentialDuplicates->first();
    }

    /**
     * Build invoice notes including batch information
     */
    private function buildInvoiceNotes(InvoiceUploadFile $file): string
    {
        return "Imported from bulk upload batch: {$file->bulk_upload_id}";
    }

    /**
     * Determine payment status based on supplier and invoice type
     */
    private function determinePaymentStatus(InvoiceUploadFile $file): string
    {
        // Amazon invoices are always paid on the invoice date
        if ($file->supplier_detected === 'Amazon' || $file->status === 'amazon_pending') {
            return 'paid';
        }

        // Check if there's payment adjustment data indicating it's already paid
        $parsedData = $file->parsed_data ?? [];
        if (isset($parsedData['amazon_payment_adjusted']) && $parsedData['amazon_payment_adjusted'] === true) {
            return 'paid';
        }

        // Default to pending for other suppliers
        return 'pending';
    }

    /**
     * Determine payment date based on supplier and invoice type
     */
    private function determinePaymentDate(InvoiceUploadFile $file): ?\Carbon\Carbon
    {
        // Amazon invoices are always paid on the invoice date
        if ($file->supplier_detected === 'Amazon' || $file->status === 'amazon_pending') {
            if ($file->parsed_invoice_date) {
                return \Carbon\Carbon::parse($file->parsed_invoice_date);
            }
        }

        // Check if there's payment adjustment data
        $parsedData = $file->parsed_data ?? [];
        if (isset($parsedData['amazon_payment_adjusted']) && $parsedData['amazon_payment_adjusted'] === true) {
            if ($file->parsed_invoice_date) {
                return \Carbon\Carbon::parse($file->parsed_invoice_date);
            }
        }

        // No payment date for other suppliers
        return null;
    }

    /**
     * Determine payment method based on supplier
     */
    private function determinePaymentMethod(InvoiceUploadFile $file): ?string
    {
        // Amazon is always paid by credit card
        if ($file->supplier_detected === 'Amazon' || $file->status === 'amazon_pending') {
            return 'credit_card';
        }

        // Check if there's payment adjustment data
        $parsedData = $file->parsed_data ?? [];
        if (isset($parsedData['amazon_payment_adjusted']) && $parsedData['amazon_payment_adjusted'] === true) {
            return 'credit_card';
        }

        // No default payment method for other suppliers
        return null;
    }

    /**
     * Ensure directory exists with proper permissions
     */
    private function ensureDirectoryExistsWithPermissions(string $filePath): void
    {
        $directory = dirname($filePath);
        $fullDirPath = Storage::disk('local')->path($directory);

        // Create directory structure if it doesn't exist
        if (! Storage::disk('local')->exists($directory)) {
            Storage::disk('local')->makeDirectory($directory, 0775, true);
        }

        // Always fix permissions on the full directory chain, even if the directory
        // already exists. Parent directories (e.g. invoices/2026/02/) may have been
        // created by a different process (web server) with restrictive permissions.
        $this->fixDirectoryPermissions($fullDirPath);
    }

    /**
     * Fix permissions for attachment files and directories
     */
    private function fixAttachmentPermissions(string $filePath): void
    {
        try {
            $fullPath = Storage::disk('local')->path($filePath);
            $directory = dirname($fullPath);

            // Set file permissions (readable by group)
            if (file_exists($fullPath)) {
                chmod($fullPath, 0664);

                // Try to set group ownership if possible (jon user is in www-data group)
                try {
                    chgrp($fullPath, 'www-data');
                } catch (\Exception $e) {
                    Log::debug('Could not change file group ownership', [
                        'file' => $fullPath,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Fix directory permissions recursively
            $this->fixDirectoryPermissions($directory);

        } catch (\Exception $e) {
            Log::warning('Failed to set permissions for invoice attachment', [
                'path' => $filePath,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Fix directory permissions recursively
     */
    private function fixDirectoryPermissions(string $directory): void
    {
        try {
            // Set directory permissions (775 = rwxrwxr-x)
            chmod($directory, 0775);

            // Try to set group ownership if possible
            try {
                chgrp($directory, 'www-data');
            } catch (\Exception $e) {
                Log::debug('Could not change directory group ownership', [
                    'directory' => $directory,
                    'error' => $e->getMessage(),
                ]);
            }

            // Also ensure parent directories have correct permissions
            $parentDir = dirname($directory);
            if (is_dir($parentDir) && $parentDir !== $directory) {
                // Only process invoices subdirectories, not higher-level storage dirs
                if (strpos($parentDir, '/invoices/') !== false) {
                    $this->fixDirectoryPermissions($parentDir);
                }
            }

        } catch (\Exception $e) {
            Log::debug('Could not fix directory permissions', [
                'directory' => $directory,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Compute RTD breakdown for Udea invoices with parsed line data
     */
    /**
     * Queue the Electricity section's reader for a utility supplier's PDF.
     * It decides for itself whether the PDF is an electricity bill, and a
     * failure here must never stop the invoice being created.
     */
    private function queueElectricityImport(Invoice $invoice, AccountingSupplier $supplier): void
    {
        if ($supplier->supplier_type !== 'utility') {
            return;
        }

        try {
            \App\Jobs\ImportElectricityBill::dispatch($invoice)
                ->onQueue(config('invoices.parsing.queue_name') ?: 'invoices')
                ->afterCommit();
        } catch (\Throwable $e) {
            Log::warning('Could not queue electricity bill import', [
                'invoice_id' => $invoice->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function computeRtdIfApplicable(Invoice $invoice, InvoiceUploadFile $file): void
    {
        try {
            // Only compute RTD for Udea invoices with parsed line data
            if ($file->supplier_detected !== 'Udea') {
                return;
            }

            $parsedData = $file->parsed_data;
            if (! $parsedData || ! isset($parsedData['lines']) || empty($parsedData['lines'])) {
                return;
            }

            $rtdService = app(RtdResolutionService::class);
            $result = $rtdService->computeRtd($invoice);

            $invoice->update([
                'rtd_breakdown' => $result['breakdown'],
                'rtd_resolution_issues' => $result['issues'],
                'rtd_status' => 'computed',
                'rtd_computed_at' => now(),
            ]);

            Log::info('RTD computed for Udea invoice', [
                'invoice_id' => $invoice->id,
                'resolved_lines' => $result['breakdown']['stats']['resolved_lines'] ?? 0,
                'unresolved_count' => $result['breakdown']['unresolved']['count'] ?? 0,
            ]);

        } catch (\Exception $e) {
            Log::warning('Failed to compute RTD for invoice', [
                'invoice_id' => $invoice->id,
                'error' => $e->getMessage(),
            ]);
            // Don't fail the invoice creation if RTD computation fails
        }
    }
}
