<?php
/**
 * Test-only observer (performant-pdf-invoices#42): every server-side HTTP request the site makes,
 * one JSON line each in wp-content/uploads/perfpdf-outbound.log, for tests/e2e/org/no-outbound.spec.ts.
 * tests/ never ships (.distignore).
 *
 * Requests to the site itself (WP-Cron's loopback) go ahead unchanged. Requests to any other host
 * are logged, then answered with a WP_Error instead of being sent (performant-pdf-invoices#78):
 * on a tests site without network they would hang until they time out and fail the flow that made
 * them, whatever the spec is checking. Each line says which request (or WP-CLI command) made the
 * call and whether our plugin's code is on the call stack, so a failing spec can name the culprit.
 *
 * @package Performant\PdfInvoices
 */

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$ours = false;
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
			$file = isset( $frame['file'] ) ? wp_normalize_path( $frame['file'] ) : '';
			if ( str_contains( $file, '/plugins/performant-pdf-invoices/' ) && ! str_contains( $file, '/performant-pdf-invoices/tests/' ) ) {
				$ours = true;
				break;
			}
		}
		$line = wp_json_encode(
			array(
				'url'  => (string) $url,
				'ours' => $ours,
				'from' => defined( 'WP_CLI' ) && WP_CLI ? 'wp-cli' : ( isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '' ),
			)
		);
		file_put_contents( WP_CONTENT_DIR . '/uploads/perfpdf-outbound.log', $line . "\n", FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$site_hosts = array( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( site_url(), PHP_URL_HOST ) );
		if ( in_array( wp_parse_url( (string) $url, PHP_URL_HOST ), $site_hosts, true ) ) {
			return $pre;
		}
		return new WP_Error( 'perfpdf_outbound_blocked', 'Blocked by the tests\' outbound logger.' );
	},
	PHP_INT_MIN,
	3
);
