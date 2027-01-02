# src/Einvoice/: the e-invoice

The UBL 2.1 e-invoice of an issued invoice, under `Performant\PdfInvoices\Einvoice` (design:
[SPEC §7](../../SPEC.md#7-design), §12 F10). Built from the record's snapshot alone, on request, never stored; one hook (`EinvoiceAttachment`, F11), no PDF code.

| Class | What it does | Hooks or public methods | Tests |
| --- | --- | --- | --- |
| `UblInvoice` | The UBL 2.1 `Invoice` XML from a record's snapshot; the same bytes every time | `xml()` | `UblInvoiceTest`, `EinvoiceBudgetTest` |
| `UblBuilder` | Writes the `cac:` and `cbc:` elements for `UblInvoice` (internal) | `add()`, `money()` | `UblInvoiceTest` |
| `UblRules` | Required parts, totals that add up (0.01) and one currency; an empty list passes | `check()` | `UblRulesTest` |
| `CiiInvoice` | The Factur-X MINIMUM CII XML from a record's snapshot; the same bytes every time (SPEC §13) | `xml()` | `CiiInvoiceTest` |
| `CiiRules` | Required parts, guideline ID, two-decimal amounts, totals that add up (0.01), one currency; an empty list passes | `check()` | `CiiRulesTest` |
| `EinvoiceAttachment` | Adds `invoice-<number>.xml` after the PDF to every email that carries the invoice PDF, when `attach_einvoice` is on; any failure leaves the PDF only | `attach()` on `woocommerce_email_attachments` (11) | `EinvoiceAttachmentTest` |
| `EinvoiceUnavailable` | Thrown for a record issued before version 0.2 (exception) | (exception) | `UblInvoiceTest` |
