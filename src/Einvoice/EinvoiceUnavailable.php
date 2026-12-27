<?php
/**
 * Thrown when a record cannot be described as an e-invoice.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Einvoice;

/**
 * The invoice was issued before version 0.2 (no tax summary, amounts or line net amounts), so `UblInvoice::xml()`
 * cannot describe it fully. Callers map it to "no e-invoice" (SPEC §12 F10, Older invoice).
 */
final class EinvoiceUnavailable extends \RuntimeException {}
