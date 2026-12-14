<?php
/**
 * Test-only: the number of database queries an admin page made, as an HTML comment after the page
 * (performant-pdf-invoices#52). tests/e2e/large.spec.ts reads it from the response body.
 * Loaded by query-count-loader.php, which the spec copies into wp-content/mu-plugins and removes again.
 *
 * @package Performant\PdfInvoices
 */

add_action(
	'shutdown',
	static function (): void {
		if ( ! is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		global $wpdb;
		printf( "\n<!-- perfpdf-queries: %d -->\n", (int) $wpdb->num_queries );
	},
	PHP_INT_MAX
);
