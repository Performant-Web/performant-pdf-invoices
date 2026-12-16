<?php
/**
 * Test-only observer for tests/e2e/checkout.spec.ts (performant-pdf-invoices#35). tests/ never ships (.distignore).
 *
 * Two logs under wp-content/uploads/perfpdf-e2e/:
 * - requests.jsonl: every web request (page loads, the Store API and wc-ajax checkout, REST, admin), with its
 *   method, URL, X-Perfpdf-Tag header and the files of our plugin it included, so the spec can show that the
 *   customer's requests (cart, checkout, placing the order, order received) load no vendor-prefixed/ file.
 * - mail.jsonl: every email, with its WooCommerce email ID, recipients, subject and attachments (file name and whether it is a PDF).
 *   The email is then not sent (pre_wp_mail): the tests site has no mail server.
 *
 * @package Performant\PdfInvoices
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- test-only, never shipped.
// phpcs:disable WordPress.WP.AlternativeFunctions -- writes a test log without the filesystem API.

/**
 * Append one JSON line to a log in wp-content/uploads/perfpdf-e2e.
 *
 * @param string               $name The log's file name.
 * @param array<string, mixed> $line The line.
 */
function perfpdf_e2e_checkout_log( string $name, array $line ): void {
	$dir = WP_CONTENT_DIR . '/uploads/perfpdf-e2e';
	if ( ! is_dir( $dir ) ) {
		mkdir( $dir, 0775, true );
	}
	file_put_contents( $dir . '/' . $name, wp_json_encode( $line ) . "\n", FILE_APPEND | LOCK_EX );
}

// The WooCommerce email being sent: its attachments filter runs last thing before wp_mail().
add_filter(
	'woocommerce_email_attachments',
	static function ( $attachments, $email_id = '' ) {
		$GLOBALS['perfpdf_e2e_email_id'] = (string) $email_id;
		return $attachments;
	},
	PHP_INT_MAX,
	2
);

add_filter(
	'pre_wp_mail',
	static function ( $pre, $atts ) {
		$attachments = array();
		$files       = $atts['attachments'] ?? array();
		foreach ( is_array( $files ) ? $files : explode( "\n", (string) $files ) as $file ) {
			$head          = is_readable( (string) $file ) ? (string) file_get_contents( (string) $file, false, null, 0, 5 ) : '';
			$attachments[] = array(
				'name' => basename( (string) $file ),
				'pdf'  => '%PDF-' === $head,
			);
		}
		perfpdf_e2e_checkout_log(
			'mail.jsonl',
			array(
				'to'          => is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : (string) $atts['to'],
				'email'       => (string) ( $GLOBALS['perfpdf_e2e_email_id'] ?? '' ),
				'subject'     => (string) $atts['subject'],
				'attachments' => $attachments,
			)
		);
		$GLOBALS['perfpdf_e2e_email_id'] = '';
		return true;
	},
	PHP_INT_MAX,
	2
);

add_action(
	'shutdown',
	static function (): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}
		// Our plugin's files this request included, relative to its folder; this observer is not ours.
		$root  = wp_normalize_path( WP_PLUGIN_DIR . '/performant-pdf-invoices/' );
		$files = array();
		foreach ( get_included_files() as $file ) {
			$file = wp_normalize_path( $file );
			if ( str_starts_with( $file, $root ) && ! str_starts_with( $file, $root . 'tests/' ) ) {
				$files[] = substr( $file, strlen( $root ) );
			}
		}
		perfpdf_e2e_checkout_log(
			'requests.jsonl',
			array(
				'method' => isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '',
				'url'    => isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '',
				'tag'    => isset( $_SERVER['HTTP_X_PERFPDF_TAG'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_PERFPDF_TAG'] ) ) : '',
				'files'  => $files,
			)
		);
	},
	PHP_INT_MAX
);
