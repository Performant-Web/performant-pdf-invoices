<?php
/**
 * The PDF engine could not make a document.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Thrown by Pdf::render() with the engine's message, and the engine's own error as the previous exception.
 * The caller decides what to do: an order email is still sent without it (SPEC Must never 2).
 */
final class PdfFailed extends \RuntimeException {
}
