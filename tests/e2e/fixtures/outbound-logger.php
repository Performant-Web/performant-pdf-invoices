<?php
/**
 * Test-only observer (performant-pdf-invoices#42): every server-side HTTP request the site makes,
 * one JSON line each in wp-content/uploads/perfpdf-outbound.log, for tests/e2e/org/no-outbound.spec.ts.
 * tests/ never ships (.distignore).
 *
 * It observes and never blocks: the filter's value goes back unchanged, so the site behaves
 * as it would without it. Each line says which request (or WP-CLI command) made the call and
 * whether our plugin's code is on the call stack, so a failing spec can name the culprit.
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
		return $pre;
	},
	PHP_INT_MIN,
	3
);
