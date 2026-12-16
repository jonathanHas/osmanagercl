{{-- Where a docket's invoice PDF has got to in accounts (DeliveryInvoiceHandoffService). --}}
@php
    $uploadFile = $document->invoiceUploadFile;
    $batch = $uploadFile?->bulkUpload;
    // The bulk upload screens belong to whoever owns the batch.
    $batchUrl = $batch && $batch->user_id === auth()->id()
        ? route('invoices.bulk-upload.preview', $batch->batch_id)
        : null;
@endphp
@if($uploadFile)
    @if($uploadFile->invoice_id)
        <a href="{{ route('invoices.show', $uploadFile->invoice_id) }}" class="text-xs font-medium text-green-700 dark:text-green-400 hover:underline">Invoice in accounts</a>
    @else
        @php
            [$label, $colour] = match (true) {
                in_array($uploadFile->status, ['failed', 'rejected']) => ['Not in accounts: could not be read', 'text-red-700 dark:text-red-400'],
                in_array($uploadFile->status, ['review', 'parsed', 'amazon_pending']) => ['Waiting for review in accounts', 'text-amber-700 dark:text-amber-400'],
                default => ['Being read for accounts', 'text-gray-500 dark:text-gray-400'],
            };
        @endphp
        @if($batchUrl)
            <a href="{{ $batchUrl }}" class="text-xs font-medium {{ $colour }} hover:underline">{{ $label }}</a>
        @else
            <span class="text-xs font-medium {{ $colour }}">{{ $label }}@if($batch?->user) ({{ $batch->user->name }}'s upload)@endif</span>
        @endif
    @endif
@endif
