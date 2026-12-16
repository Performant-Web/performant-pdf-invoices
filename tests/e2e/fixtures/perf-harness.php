<?php
/**
 * Test-only performance harness (factory QUALITY §5.1, performant-pdf-invoices#63), ported from
 * performant-3d-viewer's. tests/ never ships (.distignore).
 *
 * Loaded as a must-use plugin through perf-harness-loader.php, so it runs the same way with our plugin
 * active or inactive. On every front-end request it appends one JSON line (URL, query count, query time,
 * peak memory, request time, and which of our plugin's PHP files were included) to
 * wp-content/uploads/perfpdf-e2e/requests.jsonl, which tests/e2e/org/frontend-zero.spec.ts reads.
 * Requests carrying an X-Perfpdf-Tag header record it, so the spec can tell its own requests apart.
 * Admin, REST, AJAX, cron and WP-CLI requests are left alone. It makes no query of its own.
 *
 * @package Performant\PdfInvoices
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- test-only, never shipped.
// phpcs:disable WordPress.WP.AlternativeFunctions -- writes a test log without the filesystem API.

if ( ! defined( 'SAVEQUERIES' ) ) {
	define( 'SAVEQUERIES', true );
}

// WP-Cron spawns from whichever front-end request finds an event due and the lock free, and that request
// then counts the lock's queries, and the events it runs (Action Scheduler's queue, WooCommerce's periodic
// checks) change options and transients the next requests read: background work that lands in either state
// at random (#88). Off for both states; the spec runs the due events itself before measuring each state.
if ( ! defined( 'DISABLE_WP_CRON' ) ) {
	define( 'DISABLE_WP_CRON', true );
}

add_action(
	'shutdown',
	static function (): void {
		global $wpdb;

		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}

		$time = 0.0;
		foreach ( (array) $wpdb->queries as $query ) {
			$time += (float) ( $query[1] ?? 0 );
		}

		// Our plugin's files this request included, relative to its folder; the harness itself is not ours.
		$root  = wp_normalize_path( WP_PLUGIN_DIR . '/performant-pdf-invoices/' );
		$files = array();
		foreach ( get_included_files() as $file ) {
			$file = wp_normalize_path( $file );
			if ( str_starts_with( $file, $root ) && ! str_starts_with( $file, $root . 'tests/' ) ) {
				$files[] = substr( $file, strlen( $root ) );
			}
		}

		$dir = WP_CONTENT_DIR . '/uploads/perfpdf-e2e';
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0775, true );
		}

		$line = array(
			'url'        => isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '',
			'tag'        => isset( $_SERVER['HTTP_X_PERFPDF_TAG'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_PERFPDF_TAG'] ) ) : '',
			'queries'    => (int) $wpdb->num_queries,
			'query_ms'   => round( $time * 1000, 2 ),
			'peak_bytes' => memory_get_peak_usage(),
			'request_ms' => round( ( microtime( true ) - (float) ( $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime( true ) ) ) * 1000, 2 ),
			'files'      => $files,
		);
		file_put_contents( $dir . '/requests.jsonl', wp_json_encode( $line ) . "\n", FILE_APPEND | LOCK_EX );
	},
	PHP_INT_MAX
);
