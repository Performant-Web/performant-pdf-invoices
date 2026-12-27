# src/Einvoice/: the e-invoice

The UBL 2.1 e-invoice of an issued invoice, under `Performant\PdfInvoices\Einvoice` (design:
[SPEC §7](../../SPEC.md#7-design), §12 F10). Built from the record's snapshot alone, on request, never stored; no hooks, no PDF code.

| Class | What it does | Hooks or public methods | Tests |
| --- | --- | --- | --- |
| `UblInvoice` | The UBL 2.1 `Invoice` XML from a record's snapshot; the same bytes every time | `xml()` | `UblInvoiceTest`, `EinvoiceBudgetTest` |
| `UblBuilder` | Writes the `cac:` and `cbc:` elements for `UblInvoice` (internal) | `add()`, `money()` | `UblInvoiceTest` |
| `UblRules` | Required parts, totals that add up (0.01) and one currency; an empty list passes | `check()` | `UblRulesTest` |
| `EinvoiceUnavailable` | Thrown for a record issued before version 0.2 (exception) | (exception) | `UblInvoiceTest` |
