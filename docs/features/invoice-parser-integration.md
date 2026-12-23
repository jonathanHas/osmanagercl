# Invoice Parser Integration Guide (Phase 2)

## Overview

This document outlines the integration plan for connecting the Python invoice parser with the Laravel bulk upload system. The parser will automatically extract data from uploaded invoice files, supporting both text-based PDFs and scanned documents requiring OCR.

## Architecture

```
Laravel App → Queue Job → Python Parser → JSON Response → Database
     ↓            ↓            ↓              ↓            ↓
 Upload UI    Redis Queue   Extract Data   Validate    Store Result
```

## Python Parser Requirements

### Dependencies

```bash
# Core parsing libraries
pip install pdfplumber      # PDF text extraction
pip install pytesseract     # OCR for scanned documents
pip install pdf2image       # Convert PDF to images for OCR
pip install invoice2data    # Template-based extraction
pip install pandas          # Data processing
pip install python-dateutil # Date parsing

# Document processing
pip install python-docx     # Word document processing
pip install xlrd            # Excel file processing (.xls)
pip install openpyxl        # Excel file processing (.xlsx)

# Image processing
pip install Pillow          # Image manipulation
pip install opencv-python   # Advanced image processing

# System dependencies
apt-get install tesseract-ocr
apt-get install poppler-utils  # For pdf2image
apt-get install libreoffice   # For .doc to .docx conversion
```

### Expected Parser Interface

The Python parser should accept command-line arguments:

```bash
# Supported file types
python3 /path/to/invoice_parser.py --file /path/to/invoice.pdf --output json
python3 /path/to/invoice_parser.py --file /path/to/invoice.jpg --output json
python3 /path/to/invoice_parser.py --file /path/to/invoice.doc --output json
python3 /path/to/invoice_parser.py --file /path/to/invoice.docx --output json
python3 /path/to/invoice_parser.py --file /path/to/invoice.xls --output json
python3 /path/to/invoice_parser.py --file /path/to/invoice.xlsx --output json
```

### Expected JSON Output Format

This is what `invoice_parser_laravel.py` actually prints on stdout — a real response, for a Klee
Paper invoice:

```json
{
  "success": true,
  "confidence": 0.85,
  "data": {
    "invoice_number": "WS061108",
    "invoice_date": "2026-06-29",
    "supplier_name": "Klee Paper",
    "is_tax_free": false,
    "is_credit_note": false,
    "vat_breakdown": {
      "vat_0":    {"net": 0.0,    "vat": 0.0},
      "vat_9":    {"net": 0.0,    "vat": 0.0},
      "vat_13_5": {"net": 0.0,    "vat": 0.0},
      "vat_23":   {"net": 1278.7, "vat": 294.12}
    },
    "total_amount": 1572.82,

    "Invoice Number": "WS061108",
    "VAT Amounts": {"0": 0.0, "9": 0.0, "13.5": 0.0, "23": 294.12},
    "Total": "1572.82",
    "Total_VAT": 294.12,
    "Filename": "inv.pdf"
  },
  "errors": [],
  "warnings": [],
  "metadata": {
    "filename": "inv.pdf",
    "parsing_method": "pdfplumber",
    "ocr_used": false,
    "supplier_detected": "Klee Paper",
    "processing_time": 0.0004
  }
}
```

Three things about this shape are easy to get wrong:

- **`invoice_date` is normalised to `YYYY-MM-DD`** by `format_invoice_date()`, even though every
  parser returns `DD/MM/YYYY`. A date the function cannot parse is passed through unchanged.
- **Any key a parser returns that is not one of the consumed names is merged into `data`
  verbatim.** That is why `Invoice Number`, `VAT Amounts`, `Total`, `Total_VAT` and `Filename`
  appear alongside the formatted keys above — the dispatcher copies everything except
  `Invoice Date`, `Supplier`, `Tax Free`, `Credit Note` and the four `VAT n%` keys, which it has
  already consumed. Custom fields (Amazon's `GBP_Total`, for instance) survive this way.
- **`additional_invoices`** appears inside `data` only when the parser returned several records.
  See *Files containing several invoices* below.

`confidence` is `0.85` when nothing was flagged and `0.50` otherwise; the auto-create threshold is
80, so 0.50 routes the file to review.

### Error Response Format

```json
{
    "success": false,
    "confidence": 0.0,
    "data": null,
    "errors": [
        {
            "code": "PARSE_ERROR",
            "message": "Could not extract invoice number",
            "field": "invoice_number"
        }
    ]
}
```

## Laravel Integration

### 1. Create Parsing Service

```php
<?php

namespace App\Services;

use App\Models\InvoiceUploadFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Log;

class InvoiceParsingService
{
    protected string $parserPath;
    protected string $pythonPath;
    
    public function __construct()
    {
        $this->parserPath = config('invoices.parsing.python_parser_path');
        $this->pythonPath = config('invoices.parsing.python_executable');
    }
    
    public function parseFile(InvoiceUploadFile $file): array
    {
        $filePath = $file->temp_file_path;
        
        // Execute Python parser
        $result = Process::timeout(60)->run([
            $this->pythonPath,
            $this->parserPath,
            '--file', $filePath,
            '--output', 'json'
        ]);
        
        if (!$result->successful()) {
            Log::error('Parser failed', [
                'file_id' => $file->id,
                'error' => $result->errorOutput()
            ]);
            
            throw new \Exception('Parser execution failed: ' . $result->errorOutput());
        }
        
        $output = json_decode($result->output(), true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Invalid JSON from parser: ' . json_last_error_msg());
        }
        
        return $output;
    }
    
    public function processParserOutput(InvoiceUploadFile $file, array $output): void
    {
        if ($output['success']) {
            $file->markAsParsed($output['data'], $output['confidence']);
        } else {
            $file->parsing_errors = $output['errors'];
            $file->status = 'failed';
            $file->error_message = 'Parsing failed: ' . ($output['errors'][0]['message'] ?? 'Unknown error');
            $file->save();
        }
    }
}
```

### 2. Create Queue Job

```php
<?php

namespace App\Jobs;

use App\Models\InvoiceUploadFile;
use App\Services\InvoiceParsingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ParseInvoiceFile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    
    public function __construct(
        protected InvoiceUploadFile $file
    ) {}
    
    public function handle(InvoiceParsingService $parser): void
    {
        try {
            $this->file->markAsParsing();
            
            $result = $parser->parseFile($this->file);
            $parser->processParserOutput($this->file, $result);
            
            // Update batch statistics
            $this->file->bulkUpload->updateStatistics();
            
        } catch (\Exception $e) {
            $this->file->markAsFailed($e->getMessage());
            $this->file->bulkUpload->updateStatistics();
            
            throw $e; // Re-throw for retry logic
        }
    }
    
    public function failed(\Throwable $exception): void
    {
        $this->file->markAsFailed('Job failed: ' . $exception->getMessage());
    }
}
```

### 3. Controller Method for Starting Processing

```php
public function startProcessing($batchId)
{
    $batch = InvoiceBulkUpload::where('batch_id', $batchId)
        ->where('user_id', auth()->id())
        ->firstOrFail();
    
    if ($batch->status !== 'uploaded') {
        return response()->json([
            'success' => false,
            'error' => 'Batch is not ready for processing'
        ], 400);
    }
    
    $batch->markAsStarted();
    
    // Queue parsing jobs for each file
    foreach ($batch->files as $file) {
        if ($file->status === 'uploaded') {
            ParseInvoiceFile::dispatch($file);
        }
    }
    
    return response()->json([
        'success' => true,
        'message' => 'Processing started for ' . $batch->files->count() . ' files'
    ]);
}
```

## Python Parser Template

```python
#!/usr/bin/env python3
"""
Invoice Parser for Laravel Integration
Extracts structured data from PDF invoices
"""

import argparse
import json
import sys
from datetime import datetime
from typing import Dict, Any, Optional
import re

import pdfplumber
import pytesseract
from PIL import Image
from pdf2image import convert_from_path

class InvoiceParser:
    def __init__(self, file_path: str):
        self.file_path = file_path
        self.confidence = 1.0
        self.used_ocr = False
        
    def parse(self) -> Dict[str, Any]:
        """Main parsing method"""
        try:
            # Try text extraction first
            data = self.extract_from_text()
            
            if not self.is_valid_data(data):
                # Fall back to OCR
                data = self.extract_with_ocr()
                self.used_ocr = True
                self.confidence = 0.7
                
            return self.format_response(True, data)
            
        except Exception as e:
            return self.format_response(False, None, [
                {'code': 'PARSE_ERROR', 'message': str(e)}
            ])
    
    def extract_from_text(self) -> Dict[str, Any]:
        """Extract data from text-based PDF"""
        with pdfplumber.open(self.file_path) as pdf:
            text = ""
            for page in pdf.pages:
                text += page.extract_text() or ""
                
        return self.parse_text(text)
    
    def extract_with_ocr(self) -> Dict[str, Any]:
        """Extract data using OCR for scanned documents"""
        # Convert PDF to images
        images = convert_from_path(self.file_path)
        
        text = ""
        for image in images:
            # Perform OCR
            text += pytesseract.image_to_string(image)
            
        return self.parse_text(text)
    
    def parse_text(self, text: str) -> Dict[str, Any]:
        """Parse extracted text into structured data"""
        data = {
            'invoice_number': self.find_invoice_number(text),
            'invoice_date': self.find_date(text, 'invoice'),
            'due_date': self.find_date(text, 'due'),
            'supplier': self.find_supplier_info(text),
            'amounts': self.find_amounts(text),
            'vat_lines': self.find_vat_lines(text),
            'line_items': self.find_line_items(text)
        }
        
        return data
    
    def find_invoice_number(self, text: str) -> Optional[str]:
        """Extract invoice number using patterns"""
        patterns = [
            r'Invoice\s*#?\s*:?\s*([A-Z0-9\-]+)',
            r'Invoice Number\s*:?\s*([A-Z0-9\-]+)',
            r'INV\s*-?\s*([0-9]+)',
        ]
        
        for pattern in patterns:
            match = re.search(pattern, text, re.IGNORECASE)
            if match:
                return match.group(1)
        
        return None
    
    def find_date(self, text: str, date_type: str) -> Optional[str]:
        """Extract dates from text"""
        # Implementation depends on expected date formats
        # This is a simplified example
        if date_type == 'invoice':
            pattern = r'Invoice Date\s*:?\s*(\d{1,2}[-/]\d{1,2}[-/]\d{2,4})'
        else:
            pattern = r'Due Date\s*:?\s*(\d{1,2}[-/]\d{1,2}[-/]\d{2,4})'
            
        match = re.search(pattern, text, re.IGNORECASE)
        if match:
            # Parse and standardize date format
            return self.standardize_date(match.group(1))
        
        return None
    
    def find_supplier_info(self, text: str) -> Dict[str, Optional[str]]:
        """Extract supplier information"""
        return {
            'name': self.find_supplier_name(text),
            'vat_number': self.find_vat_number(text),
            'address': None,  # Complex extraction
            'email': self.find_email(text)
        }
    
    def find_amounts(self, text: str) -> Dict[str, float]:
        """Extract monetary amounts"""
        amounts = {
            'subtotal': 0.0,
            'vat_amount': 0.0,
            'total': 0.0
        }
        
        # Find total amount (most reliable)
        total_pattern = r'Total\s*:?\s*€?\s*([0-9,]+\.?\d*)'
        match = re.search(total_pattern, text, re.IGNORECASE)
        if match:
            amounts['total'] = self.parse_amount(match.group(1))
        
        # Find VAT amount
        vat_pattern = r'VAT\s*:?\s*€?\s*([0-9,]+\.?\d*)'
        match = re.search(vat_pattern, text, re.IGNORECASE)
        if match:
            amounts['vat_amount'] = self.parse_amount(match.group(1))
            amounts['subtotal'] = amounts['total'] - amounts['vat_amount']
        
        return amounts
    
    def find_vat_lines(self, text: str) -> list:
        """Extract VAT breakdown"""
        # This would need to be customized based on invoice formats
        vat_lines = []
        
        # Look for Irish VAT rates
        if '23%' in text or '0.23' in text:
            # Extract amounts at 23% rate
            pass
        if '13.5%' in text or '0.135' in text:
            # Extract amounts at 13.5% rate
            pass
            
        return vat_lines
    
    def find_line_items(self, text: str) -> list:
        """Extract individual line items"""
        # This is complex and depends heavily on invoice format
        # Would need table extraction logic
        return []
    
    def find_vat_number(self, text: str) -> Optional[str]:
        """Extract VAT number"""
        # Irish VAT pattern
        pattern = r'(IE\d{7}[A-Z]{1,2})'
        match = re.search(pattern, text)
        return match.group(1) if match else None
    
    def find_email(self, text: str) -> Optional[str]:
        """Extract email address"""
        pattern = r'([a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,})'
        match = re.search(pattern, text)
        return match.group(1) if match else None
    
    def find_supplier_name(self, text: str) -> Optional[str]:
        """Extract supplier name - this is complex and may need templates"""
        # Simplified: look for company identifiers
        lines = text.split('\n')
        for line in lines[:10]:  # Check first 10 lines
            if 'Ltd' in line or 'Limited' in line or 'Company' in line:
                return line.strip()
        return None
    
    def parse_amount(self, amount_str: str) -> float:
        """Parse amount string to float"""
        # Remove currency symbols and spaces
        amount_str = amount_str.replace('€', '').replace(',', '').strip()
        try:
            return float(amount_str)
        except ValueError:
            return 0.0
    
    def standardize_date(self, date_str: str) -> str:
        """Convert date to ISO format"""
        # This would need proper date parsing logic
        # For now, return as-is
        return date_str
    
    def is_valid_data(self, data: Dict[str, Any]) -> bool:
        """Check if extracted data is valid"""
        # Minimum requirements
        return (
            data.get('invoice_number') is not None and
            data.get('amounts', {}).get('total', 0) > 0
        )
    
    def format_response(self, success: bool, data: Optional[Dict], 
                        errors: list = None) -> Dict[str, Any]:
        """Format response for Laravel"""
        response = {
            'success': success,
            'confidence': self.confidence if success else 0.0,
            'data': data,
            'errors': errors or []
        }
        
        if data and success:
            response['data']['metadata'] = {
                'parsing_method': 'ocr' if self.used_ocr else 'text',
                'ocr_used': self.used_ocr,
                'processing_time': 0.0  # Would need timing logic
            }
        
        return response

def main():
    parser = argparse.ArgumentParser(description='Parse invoice PDF files')
    parser.add_argument('--file', required=True, help='Path to PDF file')
    parser.add_argument('--output', default='json', choices=['json', 'text'],
                       help='Output format')
    
    args = parser.parse_args()
    
    invoice_parser = InvoiceParser(args.file)
    result = invoice_parser.parse()
    
    if args.output == 'json':
        print(json.dumps(result, indent=2))
    else:
        print(result)
    
    # Exit with appropriate code
    sys.exit(0 if result['success'] else 1)

if __name__ == '__main__':
    main()
```

## Implementation Steps

### Phase 2.1: Basic Integration
1. Install Python dependencies on server
2. Create/adapt Python parser script
3. Create Laravel parsing service
4. Create queue job for processing
5. Add "Start Processing" button to preview page
6. Test with sample invoices

### Phase 2.2: Review Interface
1. Create review page for parsed data
2. Display extracted fields with confidence scores
3. Allow inline editing of parsed values
4. Side-by-side view with original document
5. Approve/reject functionality

### Phase 2.3: Invoice Creation
1. Convert approved data to invoice records
2. Auto-match suppliers
3. Create VAT lines
4. Move files to permanent storage
5. Link as invoice attachments

### Phase 2.4: Advanced Features
1. Template management for known suppliers
2. Machine learning improvements
3. Duplicate detection
4. Batch approval workflows
5. Email notifications

## Configuration Updates

Add to `config/invoices.php`:

```php
'parsing' => [
    'python_parser_path' => env('INVOICE_PARSER_PATH', base_path('scripts/invoice_parser.py')),
    'python_executable' => env('PYTHON_EXECUTABLE', 'python3'),
    'max_parse_time' => 60,
    'enable_ocr' => true,
    'ocr_confidence_threshold' => 70,
    'queue_name' => 'invoice-parsing',
    'max_retries' => 3,
],
```

## Queue Configuration

Add to `.env`:

```env
# Invoice Parser
INVOICE_PARSER_PATH=/path/to/invoice_parser.py
PYTHON_EXECUTABLE=/usr/bin/python3

# Queue for parsing
# Requires a worker on this queue: php artisan queue:work --queue=invoices
QUEUE_CONNECTION=database
INVOICE_PARSING_QUEUE=invoices
```

## Testing Strategy

### Unit Tests
- Test parsing service methods
- Test data validation
- Test error handling

Supplier parsers are pure `parse_invoice(text, filename)` functions, so they are tested directly
against committed fixtures of extracted invoice text (bank details redacted) under
`scripts/invoice-parser/tests/fixtures/<supplier>/`:

```bash
scripts/invoice-parser/venv/bin/python -m pytest scripts/invoice-parser/tests/ -v
```

When a supplier changes layout, add a fixture for the new layout **and keep the old one** — both
tend to stay in circulation across the archive.

`tests/test_invoice_parser_laravel.py` is the exception to that pattern: it tests the
**dispatcher** rather than a supplier, so it has no fixture. It stubs `extract_text` and
`detect_supplier` with `monkeypatch` and drives `process_invoice()` over records built in the
test, which is what lets it cover multi-record files without committing a multi-invoice PDF.

### Integration Tests
- Test Python script execution
- Test queue job processing
- Test database updates

### End-to-End Tests
- Upload files → Parse → Review → Create invoices
- Test various invoice formats
- Test error scenarios

## Performance Optimization

1. **Parallel Processing**: Process multiple files simultaneously
2. **Caching**: Cache supplier templates
3. **OCR Optimization**: Pre-process images for better OCR
4. **Queue Priority**: High priority for smaller files
5. **Resource Limits**: Prevent memory exhaustion

## Monitoring

Track these metrics:
- Parse success rate per supplier
- Average confidence scores
- Processing time per file
- OCR usage percentage
- Queue backlog size

## Troubleshooting

### Parser Not Found
```bash
# Check Python installation
which python3
python3 --version

# Test parser directly
python3 /path/to/invoice_parser.py --file test.pdf --output json
```

### Queue Not Processing
```bash
# Check queue worker
php artisan queue:work --queue=invoice-parsing

# Check Redis connection
redis-cli ping
```

### Low Confidence Scores
- Improve image quality for OCR
- Add supplier-specific templates
- Train on more examples

## Security Considerations

1. **Sandbox Python Execution**: Use Docker or restricted user
2. **File Validation**: Verify file integrity before parsing
3. **Input Sanitization**: Clean parsed data before storage
4. **Resource Limits**: Prevent DOS via large files
5. **Audit Logging**: Track all parsing activities

## Implemented Parsers

The following supplier-specific parsers have been implemented:

### Udea Invoice Parser
Located at `scripts/invoice-parser/parsers/invoice_udea.py`, this parser handles UDEA B.V. supplier invoices with:
- Invoice header extraction (number, date, totals, VAT status, "Total products" expected)
- Product line classification by Gb.rek account codes
- **Partial line extraction** when Gb.rek is corrupted (extracts article, quantity, total, description)
- **Decimal quantity support** for weighted items (e.g., `60.212` for 6 units × 0.212kg)
- **"Total products" validation** comparing parsed totals against PDF-stated value
- Barrel/deposit tracking
- Freight/cost extraction
- 100% line capture with `parse_status: "full"` or `"partial"`

See [Udea Invoice Parser Documentation](./udea-invoice-parser.md) for full details.

### Delivery PDFs
The `scripts/invoice-parser/parsers/delivery_udea.py` parser handles Udea delivery PDFs for the delivery verification system.

See [Delivery System Documentation](./delivery-system.md) for details.

### BreaDelicious Invoice Parser

`scripts/invoice-parser/parsers/breadelicious.py` handles **four layouts**. BreaDelicious
changed invoicing software between 2026-06-28 and 2026-07-06, Xero changed its invoice
template again by 2026-10-11 (INV-0467), and from 2026-12-13 (INV-0745) the Xero invoices price
their lines VAT-exclusive. All remain in the archive, so the parser dispatches on the
text: `Issue date:` (with the colon) means Fakturownia, otherwise one shared Xero code path whose
regexes accept every Xero template.

| | Fakturownia (to 2026-06-28) | Xero (2026-07-06 →) | Xero new template (2026-10-11 →) | Xero VAT-exclusive (2026-12-13 →) |
|---|---|---|---|---|
| Date | `Issue date: 2025-12-28` | `InvoiceDate` with `9Aug2026` on the next line | `Due date  Issue date` header row, `18 Oct 2026  11 Oct 2026` beneath | `Issue date  Due date` header row, `13 Dec 2026  20 Dec 2026` beneath |
| Invoice number | `2026/0829` | `INV-0180` | `INV`+icon-font glyph+`0467` (U+E088 in place of the hyphen) | `INV-0745` (a real hyphen) |
| Quantity | — | 2dp (`6.00`) | bare (`12`) | bare |
| Unit price | — | 2dp | 2dp | 2 to 4dp (`4.5815`, `-2.467`) |
| Tax label | — | `13.5%` / `Taxon` | `13.5%` / `0%` | `13.5%` / `0%` |
| Line amounts | net | **VAT-inclusive** | **VAT-inclusive** | **net** |
| VAT | explicit `Net / Rate / VAT / Gross` summary table | stated once as `INCLUDES SALES ON TAX 13.5%` | stated once as `Includes tax 13.5% of 5.95` | added under the Subtotal as `Total VAT 13.5% 2.14` |
| Total | `Total gross price EUR` | `TOTAL EUR` | `Total` (after `Subtotal`) | `Total` = `Subtotal` + `Total VAT` |

Points that matter when this layout changes again:

- On the Xero layout the tax column reads `13.5%` for VAT-bearing lines, `Tax on Sales` for
  zero-rated bread (which wraps, so only `Taxon` lands on the item line once pdfplumber strips
  intra-word spaces), and is **absent entirely** on zero-quantity lines.
- Credit lines are parenthesised: `(4.80)` means −4.80.
- On the newer templates the header row (`Due date  Issue date` or `Issue date  Due date`) says
  which of the two dates beneath it is the issue date. The two swapped places on 2026-12-13, and
  the old rule (the last date before the invoice number) then read the due date. That rule is
  kept only for text with no such header row, falling back to the earliest date.
- **Inclusive or exclusive is decided by the VAT line.** `Includes tax …` means the line amounts
  are gross and the stated VAT is taken off them. `Total VAT <rate>% …` with no `Includes` line
  means they are net and the VAT is added. On the exclusive layout the shelf price is shown net
  to four decimals (`4.5815` for the brioche), so the line regex accepts 2 to 4 decimals on the
  unit price; the amount column is always 2dp.
- The line amounts must sum to `TOTAL EUR` / `Total` (inclusive) or to the total less the added
  VAT (exclusive, also checked against `Subtotal`). On a mismatch the parser assigns the
  difference to 0% and emits a `Parse_Warnings` entry, which drops confidence to 0.50 so the
  file lands in review rather than importing silently. That is how INV-0745 and INV-0776 first
  showed up: everything in the 0% bucket, no VAT, and the due date as the invoice date.

### Beechlawn Invoice Parser

`scripts/invoice-parser/parsers/beechlawn.py` handles **two layouts**, because Beechlawn changed
Xero invoice template between 2026-07-27 and 2026-08-31. Both remain in the archive, so the parser
dispatches on the text: a `TOTAL EUR` line means the legacy layout, otherwise the current one.

| | Legacy (to 2026-07-27) | Current (from 2026-08-31) |
|---|---|---|
| pdfplumber spacing | intra-word spaces **stripped** (`InvoiceDate`, `TOTALEUR`) | spaces **preserved** |
| Date | `InvoiceDate` label with `27Jul2026` on the next line | `Issue date` column, `31 Aug 2026` |
| Invoice number | `InvoiceNumber` + `INV-31546` | `Invoice number` + `INV-32108` |
| Columns | `Description Quantity UnitPrice Tax AmountEUR` | `Description Quantity Price Amount` — **no Tax column** |
| Tax label | literal `ZeroRated` per line | absent |
| Totals | `Subtotal` / `TOTAL EUR` | `Subtotal` / `Total` / `Amount due` |
| Quantity | always 2dp (`8.00`) | bare or 1dp (`8`, `2.7`) |

Points that matter when this layout changes again:

- Beechlawn supplies certified organic produce only, so every line on every archived invoice is
  zero-rated and both layouts price their lines **net**. The whole invoice lands in the 0% bucket
  and the parser returns an all-zero `VAT Amounts` with `Total_VAT: 0.0`, which makes the
  dispatcher use the invoice's own printed total verbatim.
- If a VAT-bearing line ever appears, `Subtotal` and `Total` diverge. The parser cannot tell from
  the template alone whether Xero printed the line amounts net or gross, so it emits a
  `Parse_Warnings` entry instead of guessing; confidence drops to 0.50 and the file lands in
  review. Resolve that by looking at a real example before changing the arithmetic.
- The current layout prints the **due** date as `20 Sept 2026`. `datetime`'s `%b` only accepts the
  three-letter form, so the parser uses its own month map keyed on the first three letters. The
  issue date is selected as the last date preceding the `INV-`/`CN-` reference, with the earliest
  date in the document as a fallback.
- The line regex anchors on the trailing pair of 2dp numbers rather than the first number it
  meets, which is what lets descriptions carrying their own digits parse — `KALE, CURLY (1kg) -
  B146`, `SALAD LEAF (1 kg) - B204`, `Prepacked Red Beetroot Bunch 650g`.

### Bean2Cup Invoice Parser

`scripts/invoice-parser/parsers/bean2cup.py` handles bean2cup tech support limited — coffee
machine parts and servicing. One layout, unchanged across the whole archive (2025-09-18 to
2026-09-01), and unrelated to the Xero templates the produce suppliers use.

Parts are charged at 23% and call-out/labour at 13.5%, so most invoices span two rates.

| | |
|---|---|
| Date | `Invoice Date 14/07/2026`, already `DD/MM/YYYY`. `Due Date` is printed adjacent to it and is usually identical — take the labelled invoice date, not whichever comes first. |
| Invoice number | `Invoice Number INV-14869` |
| Line columns | `Code Description Qty/Hrs Price/Rate [Discount] VAT % Net` — the **Discount column only appears when a line carries one** |
| VAT summary | `Standard 23.00% (23.00%) € 206.70 € 47.54`, one row per rate, giving net and VAT directly |
| Totals | `Total Net` / `Total VAT` / `TOTAL €` |

Points that matter when this layout changes:

- **The VAT summary table is the source of truth**, not the line items. It states net and VAT per
  rate, so the parser returns them as `VAT Amounts` rather than recomputing. Line items are only a
  fallback, and using them raises a `Parse_Warnings` entry so the file lands in review.
- The right-hand totals block is interleaved onto the same extracted lines as the summary rows
  (`... € 206.70 € 47.54 Total VAT 47.54`), and `TOTAL € 623.00` sometimes shares a line with the
  Standard row and sometimes does not. Match the summary *row*, not the whole line.
- `TOTAL` is distinguished from `Total Net` and `Total VAT` only by the `€` that follows it.
- Amounts carry thousands separators once they pass €1,000 (`€ 1,076.00`).
- The Code column wraps over several lines (`CAFETTO` / `MFC` / `GREEN` / `MILK` / ...), so the
  item table has many continuation lines that carry no figures. The fallback bounds its scan
  between the `Code Description` header row and the `VAT Rate` row.
- A fully discounted line nets to `0.00` and must not reach any bucket — INV-14996 prices a call
  out at 90.00 with a 90.00 discount.
- The parser cross-checks its own figures against all three printed totals and warns on any
  mismatch, which drops confidence to 0.50 and routes the file to review.

### Meadow & Moss Invoice Parser

`scripts/invoice-parser/parsers/meadow_moss.py` handles Meadow & Moss — cut flower bouquets
delivered weekly. One layout, unchanged since 2026-07-23.

| | |
|---|---|
| Date | `Invoice Date: 31/08/2026`, sharing an extracted line with `Payment Due:` |
| Invoice number | `Invoice No: 005` — a bare sequence number, not an `INV-` reference, sharing a line with `Payment Terms:` |
| Line columns | `Item Delivery Date Qty Unit Price Line Total` |
| Amounts | euro-signed with the minus ahead of the sign: `€9.16`, `-€35.24` |
| Totals | `Subtotal` / `Tax` / `Total`, interleaved onto the payment-details lines |

Points that matter when this layout changes:

- **The supplier is not VAT registered.** No VAT number appears on the invoice, the `Tax` row is
  printed with no amount at all, and `Subtotal` equals `Total`. The parser therefore returns
  `Tax Free: True` with the whole amount in the 0% bucket, following the convention stated for the
  AI parser in `InvoiceGeminiParsingService` ("if no VAT is charged at all, set `is_tax_free` to
  true and put the full amount under `vat_0`") and matching `coolnagrower.py`. If a `Tax` amount
  ever appears, or Subtotal diverges from Total, the parser warns instead of guessing a rate.
- **Negative lines are not credit notes.** Returned bouquets appear as `Credit Lrg Bouq ... -1
  €17.62 -€17.62` inside an otherwise ordinary invoice, so `Credit Note` keys off a negative
  invoice *total*, never off the word "Credit" appearing in a line description.
- The totals block is interleaved with the payment details (`Payment Methods  Subtotal €360.80`,
  `IBAN ...  Total €360.80`), so the total regexes match the label wherever it falls rather than
  anchoring to the start of a line. `\bTotal` is what keeps `Total` from matching inside
  `Subtotal`, and the header's `Line Total` carries no amount so it cannot match either.
- Delivery dates are inconsistently zero-padded (`6 August 2026` against `02 July 2026`). The line
  regex anchors on the trailing pair of euro amounts and absorbs the date into the description, so
  the formatting does not matter.
- **Name collision:** the `MOSSFIELD` branch sits earlier in `detect_supplier`. Meadow & Moss's
  email is `meadowandmossfarm@gmail.com` — `MOSSFARM`, not `MOSSFIELD` — so the two do not clash,
  but any future broadening of either token needs checking against the other.

### Independent Invoice Parser

`scripts/invoice-parser/parsers/independent.py` handles Independent Irish Health Foods — the
highest-volume supplier in the archive. Invoices run to several pages of product lines followed by
a VAT summary block on the last page:

```
Tax Code Rate Taxable Tax  DRS Totals        Gross Total: 2,241.03
0   0.00  1,354.42  0.00   DRS 15c 15 2.25   Tax:           181.70
1  23.00    652.44 150.09  DRS 25c  0 0.00
2  13.50    234.17  31.61                    Total:       2,422.73
```

Points that matter when this layout changes:

- **Independent round VAT per line**, so the stated Tax column does not equal
  `round(net x rate, 2)` on the aggregate — `round(652.44 x 0.23, 2)` is 150.06 against the 150.09
  printed. The parser therefore returns the stated figures as `VAT Amounts` / `Total_VAT` (see the
  contract section below). Measured across the archive, 82 of 144 invoices differ from the
  recomputed figure, always by 5c or less. All 144 reconcile exactly against the stated column.
- **Never whitelist the rate.** One invoice (2025-07-23, IN439078) prints its standard row as
  `22.50` while charging 23% (€37.90 on €164.75). The parser used to match only
  `0.00|9.00|13.50|23.00` and dropped the row silently, reporting a €201.93 total against the
  invoice's €404.58 at full confidence. Any unrecognised rate is now snapped onto the nearest
  known rate using `tax / taxable`, with a `Parse_Warnings` entry so it lands in review.
- The row scan is bounded to the summary block (from the `Tax Code ... Rate ... Taxable` header to
  `VAT Reg No`). That is what makes it safe for the row regex to accept any rate: several hundred
  product lines sit above the header and can never be mistaken for a summary row.
- `Gross Total:` ends in `Total:`, so the grand total needs `(?<!Gross )\bTotal:` — a naive match
  picks up the net figure instead.
- Amounts use UK/US thousands separators (`1,354.42`); see the delivery-parser entry in
  `docs/development/known-issues.md` for the separator-ambiguity bug this once caused.
- The parser cross-checks its rows against all three printed totals (`Gross Total`, `Tax`,
  `Total`) and warns on any mismatch, dropping confidence to 0.50.

### Dynamis Invoice Parser

`scripts/invoice-parser/parsers/dynamis.py` handles **two layouts**, because Dynamis changed
invoice template between 2026-08-03 and 2026-08-19. The parser dispatches on the text:
`NET A PAYER` means the legacy layout, otherwise the current one.

| | Legacy (to 2026-08-03) | Current (from 2026-08-19) |
|---|---|---|
| Header | `GROUPE DYNAMIS SAS`, French throughout | `DYNAMIS SAS`, English column labels |
| Reference | `FACTURE N° 702771 DU 03/08/2026` | `INVOICE F C 1 0 0 0 0 0 7 6 dated 19/08/2026` (letter-spaced), and `Facture : FC10000076` at the foot |
| Date | the same `FACTURE ... DU` line | `Date : 19/08/2026` at the foot, or `dated 19/08/2026` |
| Total | `NET A PAYER EUR 1 908.62` | `Total Amount Incl. 1 844,32 €` |
| VAT | `TOTAL TVA 0.00` | `Total VAT Amount 0,00 €` |
| Exemption | `EXONERATION DE TVA, ARTICLE 262 TER I DU CGI.` | `« Exonération TVA, art. 262 ter-I ... »` |
| **Decimal separator** | **period** — `1 908.62` | **comma** — `1 844,32` |

Points that matter when this layout changes again:

- **The decimal separator differs between the two layouts**, while both use a plain space for
  thousands. `_amount()` decides per number, taking whichever of `.` or `,` appears last as the
  decimal point — the rule documented for `delivery_independent.py` in
  `docs/development/known-issues.md`. Reading `1 844,32` with the legacy rule yields 184432.
- **The exemption wording changed**, so the check strips accents and tolerates the missing `DE`
  (`EXONERATION\s+(?:DE\s+)?TVA`). A literal match on the old wording returns False on the new
  layout and silently drops `Tax Free` after 529 invoices of True.
- Dynamis supply Ireland from France under the intra-community exemption, so every invoice in the
  archive carries no VAT and the whole amount goes to the 0% bucket. If `Total VAT Amount` is ever
  non-zero the parser warns rather than guessing a rate, since no sample shows how one is laid out.
- **Credit notes head with `AVOIR N° ... DU ...`**, not `FACTURE N° ...`. Matching only `FACTURE`
  left both the reference and the date unparsed. The alternation is case-sensitive so the body
  line `* * * Avoir sur Facture 691185` cannot win instead.
- On a multi-page legacy invoice the totals labels repeat on every page **with no figures beside
  them**, and only the last page carries the amounts — so the totals regexes match horizontal
  whitespace only (`[^\S\n]`), never `\s`, which would run past the newline onto the next label.
- Shipping fees on the current layout (`Shipping Fees 270,00 €`) are already inside
  `Total Amount Incl.` and need no separate handling.

### Klee Paper Invoice Parser

`scripts/invoice-parser/parsers/kleepaper.py` handles Klee Paper (ecoLand, Dublin). One layout
throughout the archive. The totals block interleaves three side-by-side tables onto single
extracted lines:

```
Package Summary          VAT Summary                     Order Summary
Item Value               Code Nett Rate Total            Item Value
Items 11.00              S23 1,278.70 23.00 294.12       Nett 1,278.70
Weight Kgs 144.90                                        VAT 294.12
                                                         Total 1,572.82
Total value of this invoice: 1,572.82 Euro
```

Points that matter when this layout changes:

- **Money must be matched with the thousands separator included** (`[\d,]+\.\d{2}`). The parser
  previously used `(\d+\.\d{2})`, which cannot span the comma: against `Nett 1,278.70` the Nett
  regex failed outright and the fallback matched the fragment `278.70` from the middle of the
  number, importing a €1,572.82 invoice as €342.80 at full confidence. The bug bites only when
  **Nett** crosses €1,000, not when the total does, which is why it survived so long.
- **Klee Paper round VAT per line**, so the stated VAT is not `round(net x rate, 2)` on the
  aggregate — 10 of the 23 readable archived invoices differ by a cent or two. The parser returns
  the stated figures as `VAT Amounts` / `Total_VAT` (see the contract section below).
- **Never hardcode the rate.** The VAT-summary regex used to require a literal `23.00`, so a row
  at any other rate would have been dropped silently. The rate is now captured, and an
  unrecognised one is snapped onto the nearest known rate via `vat / nett` with a warning.
- The row scan is bounded to the totals block (from `Package Summary` / `VAT Summary` onward),
  because every product line above it also carries an `S23` tax code.
- `Total value of this invoice:` is the authoritative total; the Order Summary's `Nett`, `VAT` and
  `Total` are cross-checked against the summary rows, and any mismatch warns and drops confidence
  to 0.50.
- **Credit-note detection keys off a negative total only.** The footer boilerplate reads "All
  credit claims must be notified within 3 days", so matching the word "credit" would flag every
  invoice.

### Berlin Packaging Invoice Parser

`scripts/invoice-parser/parsers/berlin_packaging.py` handles Berlin Packaging Ireland Ltd, trading
as The Packstock. Line totals are VAT-inclusive; each line states its own rate and tax but never
its net, so the buckets are built from the lines and cross-checked against the summary block.

```
ITEM DESCRIPTION QUANTITY UNIT PRICE VAT TAX AMOUNT TOTAL
199ml (7/8oz) - Round 199.0 / Pack of 50 - SKU:  2  15.17  23%  €6.98  €37.32
Shipping Ireland                                    15.60  23%  €3.59  €19.19
SUBTOTAL €119.89
TOTAL EXCL. VAT €97.47
VAT (IE VAT) 23% €22.42
TOTAL INCL. VAT €119.89
```

Points that matter when this layout changes:

- **`SUBTOTAL` is the gross figure, not the net.** It equals `TOTAL INCL. VAT`; the net is
  `TOTAL EXCL. VAT`. Reading `SUBTOTAL` as the net overstates it by the whole VAT. The parser
  warns if the two ever stop agreeing, since that would mean the label has changed meaning.
- **Net is gross less the stated tax, never quantity times unit price.** The unit price is rounded
  for display — one line prints 70 x 0.27, which is 18.90, against a real net of 18.78.
- The item rows are identified by the trailing `<rate>% €<tax> €<total>`, because descriptions
  wrap onto a following line and the shipping row carries no quantity column at all.
- **The issue date is AP-style**: `Issue Date Sept. 5, 2026` — a four-letter abbreviation with a
  trailing period, and months like `March` written in full. `%b` parses neither, so the parser
  uses a map keyed on the first three letters.
- The parser returns `'Berlin Packaging Ltd'`, which is how `accounting_suppliers` records them
  (id 256). The invoice heads **Berlin Packaging Ireland Ltd**; returning the letterhead name
  would fail `findOrCreateSupplier()` and create a duplicate. They are also distinct from the
  unrelated `Birr Packaging Ltd` (id 173).
- The customer's own billing address reads "Mossfield Organic Store Limited". The `MOSSFIELD`
  branch sits earlier in `detect_supplier` but additionally requires `ORGANIC FARM` and excludes
  `ORGANIC STORE`, so it does not capture these invoices — verified against the sample.

### Sonett Invoice Parser

`scripts/invoice-parser/parsers/sonett.py` handles Sonett Ireland (Frank van Gent, Cornamona).
There's one page and one rate: the line totals are net, and every product is standard-rated.

```
6 Laundry Liq. Lavender 30-95C 2 l 7.56 45.36
1 Lavender 100% Organic Bodywash Soap 10 l refill 70.19 70.19
418.38
V.A.T. 23% 96.23
Final amount in Euro
514.61
```

Points that matter:

- **The net subtotal has no label.** It is the figure on its own line directly above
  `V.A.T. 23%`. That figure is authoritative. The line items only cross-check it, because a
  freight charge (€7.50 on small orders, per the footer) may appear without the leading quantity
  that the item pattern needs. When they disagree, the parser warns and keeps the stated net.
- **The RRP column is sometimes filled in** (e.g. S26-0824-2606: `6 Dishwashing Liquid Lemon
  1 l 2.69 16.14 4.95`), so a row ends in two or three figures. The line total is therefore
  the figure equal to quantity × the figure before it, not whichever figure comes last.
  Summing the last figure adds up the RRPs, which on that invoice gave €597.20 against a
  stated net of €739.60. A row that fits no pair is flagged individually.
- **Invoice numbers changed format**: `No. 2603` became `No. S26-0824-2606` in August 2026.
- **The date is long-hand** (`3 April 2026`) on a line of its own. The pattern is anchored to
  the start of the line so it skips the `to be paid before 3 May 2026` due date.
- **Detection matches `SONETT IRELAND` / `sonettireland@`, not the brand**, and runs last in
  `detect_supplier`. Wholesalers list Sonett products by name, so a bare `SONETT` would take
  their invoices.
- Returns `'Sonett'`, which is how `accounting_suppliers` records them (id 45).
- Two PDF samples exist (2603 and S26-0824-2606); earlier invoices were captured as photos. The
  tests in `tests/test_sonett.py` add synthetic cases for thousands separators, a freight line
  and a mismatched total.

### Sean Glennon & Sons Invoice Parser

`scripts/invoice-parser/parsers/glennon.py` handles Sean Glennon & Sons, the cash & carry in
Drumbane, Birr. The invoice footer has a VAT analysis block with one row per rate:

```
Total Goods: 154.25
Total VAT: 35.48
2 23.00% 154.25 35.48 Cash 0.00 Deposit Fee: 0.00
0.00% 0.00 0.00 Cheque 0.00
Invoice Total 189.73
```

Points that matter:

- **The VAT analysis rows are the source of truth.** Each rate in use has a leading VAT code.
  The unused rows print as `0.00% 0.00 0.00`. Total Goods, Total VAT, the line values and the
  Invoice Total are all checked against those rows. Any mismatch becomes a warning.
- **Line items are matched by their tail only.** That tail is ordered and supplied (cases/units,
  `3/0`), then price, value, VAT code and SRP. Long descriptions wrap above and below the code
  row. The SRP's euro sign comes out of pdfplumber as `(cid:128)`.
- **The Deposit Fee (Re-Turn) is outside VAT.** When it's non-zero, the parser keeps the stated
  total and adds a warning, so the invoice is flagged for a manual check.
- The invoice number and date are read from the line under the `INVOICE NO. INVOICE DATE` labels.
- Detection matches `SEAN GLENNON` or `GLENNONSCC.IE`. The parser returns `'Sean Glennon & Sons'`,
  which is how `accounting_suppliers` records them (id 38).
- There's only one sample so far (INV-186536, all 23%). The tests in `tests/test_glennon.py` add
  synthetic cases for a second rate, thousands separators, a deposit fee and a mismatched total.
  Credit notes are detected by a negative total or the words `CREDIT NOTE`, but no real credit
  note has been seen yet.

### Oak & Oat Farm Invoice Parser

`scripts/invoice-parser/parsers/oak_oat_farm.py` handles Oak & Oat Farm (Rahan, Tullamore) —
organic eggs, several deliveries billed on one invoice. Written from one sample, invoice 010 of
14/12/2026 (a wkhtmltopdf PDF with a text layer, no OCR needed).

| | |
|---|---|
| Date | `Issue date: 14/12/2026`, sharing an extracted line with the Bill To address; `Due date:` is on the next line |
| Invoice number | `Invoice No.: 010` — a bare sequence number, again sharing a line with the Bill To address |
| Line columns | `DESCRIPTION QUANTITY UNIT PRICE (€) DISCOUNT % AMOUNT (€)` — bare amounts, no euro sign |
| Totals | `TOTAL (EUR): €374.60` then `TOTAL DUE (EUR) €374.60` — no subtotal or tax row |

Points that matter when this layout changes:

- **The supplier is not VAT registered.** No VAT number and no tax row appear on the invoice, so
  the parser returns `Tax Free: True` with the whole amount in the 0% bucket (same convention as
  `meadow_moss.py`). If a `VAT` / `Tax` row with an amount ever appears, or the line amounts stop
  adding up to the total, the parser warns instead of guessing a rate.
- **One priced line, the detail is in free text.** The invoice has a single line (`Organic eggs
  delivered 1 374.60 0.00 374.60`) followed by notes: each delivery date with its trays and boxes,
  then a price breakdown per pack size (`trays of 30 x16 @ €10`, `boxes of 6 x 52@ €2.80`). A line
  item needs four trailing numbers, so the notes are never read as line items.
- **The breakdown is cross-checked.** The `x <count> @ €<price>` notes are summed and compared with
  the invoice total; a mismatch adds a warning, which drops confidence to 0.50 and routes the file
  to review. The notes are typed by hand, so a breakdown written in another form is simply not
  found and no check is made. The per-delivery counts are not checked against the breakdown.
- The total comes from `TOTAL (EUR)`, not `TOTAL DUE (EUR)`, which would be lower on a part-paid
  invoice; the total due is only a fallback.
- Detection matches `OAK & OAT FARM` or `OAK AND OAT FARM`. The parser returns `'Oak & Oat Farm'`,
  which is how `accounting_suppliers` records them (id 266 on dev).
- The fixture in `tests/fixtures/oak_oat_farm/` has the phone, email and bank details redacted.
  `tests/test_oak_oat_farm.py` adds synthetic cases for a wrong breakdown, several priced lines,
  a part-paid invoice, a tax row and a credit note; no real credit note has been seen yet.

### PhoneWatch Invoice Parser

`scripts/invoice-parser/parsers/phonewatch.py` handles the monthly PhoneWatch alarm invoice. Page
one is a summary; page two has the breakdown:

```
Description Quantity Price VAT Rate Biling Period Amount
Monthly Maintenance Service 1.00 42.91 13.5% 19/12/2026 18/01/2027 € 42.91 No 5.79
Monthly Monitoring add-on 0.56 23.0 % 19/12/2026 18/01/2027 € 0.56 Yes 0.56
Total before VAT € 63.17 € 63.17
VAT breakdown
13.5 % € 5.97
23 % € 4.36
Total VAT € 10.33
Totals after VAT € 73.50 € 73.50
```

Points that matter:

- **Net per rate comes from the lines, VAT per rate from the `VAT breakdown` rows.** Maintenance
  is at 13.5% and monitoring at 23%. `Total before VAT`, `Total VAT` and `Totals after VAT` are
  cross-checks; any mismatch becomes a warning.
- A line is matched by its rate, the two billing-period dates and the `€` amount. Add-on lines
  have no quantity, and the rate prints as `13.5%` or `13.5 %`.
- pdfplumber returns hidden text after each line amount (`No 5.79`, `Yes 0.56`) and repeats the
  totals, so the line regex is not anchored at its end.
- The invoice date is the `Invoice date` label, not `Due Date` or `Contract end date`.
- Detection matches `PHONEWATCH LTD` or `PHONEWATCH.IE`. The parser returns `'Phone Watch'`, which
  is how `accounting_suppliers` records them (id 82).
- There's only one sample so far (I010877470). Tests are in `tests/test_phonewatch.py`.

### Menton's Organic Farm Invoice Parser

`scripts/invoice-parser/parsers/mentons.py` handles Menton's Organic Farm. Unlike every other
parser here, there is no layout to describe: Menton's write their invoices **by hand and send
photographs of them**, so the text the parser sees is Tesseract's reading of handwriting. On the
35 archived invoices with an attachment it is essentially noise — this is a real extraction:

```
eae a ee ee ea 5 Oe Rath Pee or ke See
2 O29 (ees
ane | N VO ! C E Salita oe bs nee
x fo l® E9%ts A232.
```

That invoice's stated total is €232.00.

Points that matter:

- **Everything is zero-rated.** Menton's supply certified organic produce and have never charged
  VAT: across 577 archived invoices, `zero_net` is €92,794.09 and `standard_vat` is €0.00. The
  parser previously divided the total by 1.23 and booked the result as standard-rated whenever
  the text did not literally say "tax free"/"zero rated"/"vat exempt" — which handwriting never
  does — fabricating input VAT that was never charged and is not reclaimable.
- **A total is only accepted from an anchored position**: the `qty @ price = total` line the farm
  writes consistently, or a labelled total. The parser used to take the first digit run *anywhere*
  in the document, which on the text above yields €7.00.
- **A euro sign is not an anchor.** Tesseract reads `€5/2` out of the 2025-04-17 invoice, whose
  stated total is €58.00, so a bare euro-signed amount is refused too. Reporting nothing is safer
  than reporting a plausible wrong number.
- **Review is the expected outcome**, not a failure. When no total can be read the parser warns
  and returns 0.00, which drops the file to 0.50. For photographed handwriting that is the honest
  result; the fixtures under `tests/fixtures/mentons/` are committed illegible on purpose.

### Coolnagrower Invoice Parser

`scripts/invoice-parser/parsers/coolnagrower.py` is the **only parser that returns a list**.
Coolnagrower send a statement page followed by several invoices in one PDF, and the parser forces
OCR page by page, skipping the statement page and emitting one record per invoice. Invoice 8777
is typical: four records, €0.00 + €181.00 + €223.00 + €187.00.

Because of that it is governed by the multi-invoice rule below rather than by anything specific
to its layout: every Coolnagrower upload carries more than one record, so every one of them is
forced to review and has to be split by hand before any invoice can be created. Expect these
files to sit in the inbox — folder sync deliberately leaves `review` files there.

The amount regex is `TOTAL:\s*([0-9]+(?:[.,][0-9]{2}))`, which cannot span a thousands separator:
against `1,220.00` it would match the fragment `1,20`. No archived invoice has triggered this —
their largest is €1,220 and it OCR'd to nothing — but see the rule at the end of this section.

### Files containing several invoices

A parser may return either a single record or a **list** of them; `coolnagrower.py` is currently
the only one that returns a list. The dispatcher used to overwrite `response['data']` and
`response['confidence']` for each record in turn, so a multi-record file imported as its last
record alone — invoice 8777 imported as €187.00 against €591.00, at confidence 0.85, and
auto-created.

The contract now is:

- Every record is formatted. The first becomes `data`; the rest are kept under
  `data['additional_invoices']`.
- The combined total is reported as a warning: *"File contains 4 invoices totalling €591.00; it
  needs splitting before any of them can be created"*.
- Confidence is forced to **0.50** whenever there is more than one record. This is a **second
  route to review that is not an anomaly and not a `Parse_Warnings` entry** — elsewhere in this
  document a drop to 0.50 always means a parser flagged a reconciliation problem, and that is no
  longer the only cause.

A file maps to exactly one invoice downstream, so review is the correct destination rather than a
workaround. Splitting is a manual operator action — `scripts/invoice-parser/pdf_splitter.py`,
reached from the bulk-upload split route, which requires explicit page ranges — and nothing
splits these files automatically.

If you write a parser that returns a list, be aware that anomaly state is per record:
`format_parsed_invoice()` returns its own `has_anomalies` for each, and the dispatcher takes the
worst. A clean record can no longer mask a problem found in another.

### VAT-inclusive layouts: the `VAT Amounts` and `Total` contract

`invoice_parser_laravel.py` normally derives VAT as `round(net × rate, 2)`. That is wrong for
invoices whose issuer rounds VAT **per line**: BU-2026-001216 states €2.86 of VAT where the
aggregate calculation gives €2.85, and BU-2026-001100 states €6.62 against €6.61.

A parser may therefore return two optional keys, which the dispatcher honours:

- `'VAT Amounts'` — `{'0': 0.0, '9': 0.0, '13.5': 2.86, '23': 0.0}`, the VAT the invoice itself
  states per rate. Each present rate overwrites the computed `vat_breakdown[...]['vat']`.
- `'Total'` — the invoice's printed total. Used in place of the computed
  `Σ net × (1 + rate)` when the two differ by no more than €0.05; a larger gap is reported as a
  warning and the computed value is kept.

Both are opt-in, so parsers that do not return them are unaffected. `InvoiceCreationService`
writes `total_amount` as `subtotal + vat_amount`, so honouring the stated VAT is what makes the
stored invoice tie out to the paper one.

Parsers may also return `'Invoice Number'`, which the dispatcher maps to `invoice_number` →
`invoice_upload_files.parsed_invoice_number` → `invoices.supplier_invoice_reference`.

### Judging the severity of a money regex

A money regex that matches **nothing** is usually safe. Most parsers here write into a single VAT
bucket, so a failed match leaves all four buckets at 0.00, `detect_anomalies` raises "All VAT base
amounts are 0.00", and the file drops to 0.50 and goes to review. Loud, and no money moves.

The dangerous patterns are the ones that match the **wrong fragment**, because they produce a
non-zero figure that nothing questions:

| Pattern | `1,234.56` reads as | Failure mode |
|---|---|---|
| `[0-9]+\.[0-9]{2}` | no match → `0.00` | loud — caught by the all-zero anomaly |
| `[0-9]+(?:[.,][0-9]{2})` | `1,23` → **123.00** | silent, auto-creates at ~1/10 the value |
| `[0-9.]+` | **1** | silent, auto-creates at ~1/1000 the value |
| `[\d,]+\.\d{2}` | `1,234.56` | correct |

Prefer `[\d,]+\.\d{2}` throughout with an `_amount()` that strips commas, and capture the rate
from the invoice rather than hardcoding it. When triaging an existing parser, the question that
sorts real exposure from noise is **whether a bad match yields zero or a plausible wrong number**
— and then whether that supplier's invoices ever reach the value where it bites.

### Re-parsing stored invoices

`php artisan invoice:reparse` re-runs the parser against an invoice's stored attachment and prints
a before/after table. It is a dry run unless `--apply` is given, and it refuses to write to any
invoice that carries a `vat_return_id` or whose date falls inside a finalized VAT return period.

```bash
php artisan invoice:reparse BU-2026-001216                       # one invoice, dry run
php artisan invoice:reparse --supplier=135 --from=2026-07-01     # every invoice since a layout change
php artisan invoice:reparse --supplier=135 --from=2026-07-01 --apply
```

This is the tool to reach for when a supplier changes layout: fix the parser, dry-run the
supplier's back catalogue to confirm no regression on the old layout, then apply.

## Next Steps

1. Implement Python parser with your existing code
2. Create Laravel service and job
3. Add processing button to UI
4. Test with real invoices
5. Iterate based on results