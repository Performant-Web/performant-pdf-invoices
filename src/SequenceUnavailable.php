<?php
/**
 * Thrown when no number can be taken.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * The sequence table is missing or the database refused the statement. Nothing is issued without a number.
 */
final class SequenceUnavailable extends \RuntimeException {
}
