<?php
/**
 * Must-use loader for outbound-logger.php (test-only, performant-pdf-invoices#42).
 * Copied into the tests site's wp-content/mu-plugins by tests/e2e/org/no-outbound.spec.ts
 * and removed in its afterAll, as debug-log.spec.ts does with deliberate-notice-loader.php.
 *
 * @package Performant\PdfInvoices
 */

require WP_PLUGIN_DIR . '/performant-pdf-invoices/tests/e2e/fixtures/outbound-logger.php';
