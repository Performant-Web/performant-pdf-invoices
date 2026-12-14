<?php
/**
 * Must-use loader for perf-harness.php (test-only, performant-pdf-invoices#63).
 * Copied into the tests site's wp-content/mu-plugins by tests/e2e/org/frontend-zero.spec.ts
 * in its beforeAll, and removed in its afterAll however the spec ends.
 *
 * @package Performant\PdfInvoices
 */

require WP_PLUGIN_DIR . '/performant-pdf-invoices/tests/e2e/fixtures/perf-harness.php';
