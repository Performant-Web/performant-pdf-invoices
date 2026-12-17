<?php
/**
 * The Status tab's "Print a test PDF" button and its admin-post route (SPEC F5, P2, P4).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Admin;

use Performant\PdfInvoices\Pdf;
use Performant\PdfInvoices\PdfFailed;
use Performant\PdfInvoices\Sample;
use Performant\PdfInvoices\Storage;
use Performant\PdfInvoices\Template;

/**
 * Prints Sample::document() with the store's settings and template, without taking an invoice number. Hooked
 * in admin requests only (admin-post.php), so no front-end page load runs it.
 */
final class TestPdf {

	public const ACTION = 'perfpdf_test_pdf';

	private const CAPABILITY = 'manage_woocommerce';

	/**
	 * Hook the route.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * The button: a form that posts to the route and opens the PDF in a new tab.
	 */
	public static function render(): void {
		echo '<h2>' . esc_html__( 'Test PDF', 'performant-pdf-invoices' ) . '</h2>';
		echo '<p>' . esc_html__( 'Print a sample invoice with your settings and template. It takes no invoice number and changes nothing.', 'performant-pdf-invoices' ) . '</p>';
		printf( '<form method="post" action="%s" target="_blank">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::ACTION, '_wpnonce', false );
		echo '<button type="submit" class="button" id="perfpdf-test-pdf">' . esc_html__( 'Print a test PDF', 'performant-pdf-invoices' ) . '</button>';
		echo '</form>';
		self::last_stats();
	}

	/**
	 * "Last test PDF: N ms, M MB peak." for this user's last successful test print in the past hour; nothing without one.
	 */
	private static function last_stats(): void {
		$stats = get_transient( self::stats_transient() );
		if ( ! is_array( $stats ) || ! isset( $stats['ms'], $stats['peak_bytes'] ) ) {
			return;
		}
		/* translators: 1: print time in milliseconds, 2: peak memory in megabytes. */
		$message = sprintf( __( 'Last test PDF: %1$s ms, %2$s MB peak.', 'performant-pdf-invoices' ), number_format_i18n( (int) $stats['ms'] ), number_format_i18n( (int) $stats['peak_bytes'] / MB_IN_BYTES, 1 ) );
		echo '<p class="description" id="perfpdf-test-pdf-stats">' . esc_html( $message ) . '</p>';
	}

	/**
	 * The error notice after a failed test print, from the cause kept for the current user.
	 */
	public static function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- shows a notice; changes nothing.
		if ( ! isset( $_GET['test'] ) || 'failed' !== sanitize_key( wp_unslash( $_GET['test'] ) ) ) {
			return;
		}
		$cause = get_transient( self::transient() );
		if ( ! is_string( $cause ) || '' === $cause ) {
			return;
		}
		/* translators: %s: why the PDF engine failed. */
		$message = sprintf( __( 'The test PDF could not be printed: %s.', 'performant-pdf-invoices' ), rtrim( $cause, '.' ) );
		echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * Answer the request and stop.
	 */
	public function handle(): void {
		$nonce    = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in response().
		$response = self::response( $nonce );
		if ( 303 === $response['status'] ) {
			wp_safe_redirect( $response['headers']['Location'], 303 );
			exit;
		}
		if ( 200 !== $response['status'] ) {
			wp_die( esc_html( $response['body'] ), '', array( 'response' => (int) $response['status'] ) );
		}
		status_header( 200 );
		foreach ( $response['headers'] as $name => $value ) {
			header( $name . ': ' . $value );
		}
		echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the PDF's bytes, served as application/pdf.
		exit;
	}

	/**
	 * What the route answers, without sending it: 200 with the PDF, 403, or 303 back to the Status tab when the
	 * engine failed (the cause is kept for a minute for this user, never put in the URL).
	 *
	 * @param string $nonce The nonce from the form.
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	public static function response( string $nonce ): array {
		if ( ! current_user_can( self::CAPABILITY ) || ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			return array(
				'status'  => 403,
				'headers' => array(),
				'body'    => __( 'You are not allowed to print a test PDF.', 'performant-pdf-invoices' ),
			);
		}

		$doc = Sample::document();
		try {
			$pdf = Pdf::render( Template::html( $doc ), Storage::paper( $doc ), (int) ( $doc['order']['id'] ?? 0 ) );
		} catch ( PdfFailed $e ) {
			set_transient( self::transient(), $e->getMessage(), MINUTE_IN_SECONDS );
			return array(
				'status'  => 303,
				'headers' => array( 'Location' => add_query_arg( 'test', 'failed', SettingsScreen::url( StatusScreen::TAB ) ) ),
				'body'    => '',
			);
		}

		set_transient( self::stats_transient(), Pdf::last_stats(), HOUR_IN_SECONDS );

		return array(
			'status'  => 200,
			'headers' => array(
				'Content-Type'           => 'application/pdf',
				'Content-Disposition'    => 'inline; filename="pdf-invoices-test.pdf"',
				'X-Content-Type-Options' => 'nosniff',
				'Cache-Control'          => 'private, no-store',
			),
			'body'    => $pdf,
		);
	}

	/**
	 * The transient holding the last failure's cause, one per user.
	 */
	private static function transient(): string {
		return 'perfpdf_test_failed_' . get_current_user_id();
	}

	/**
	 * The transient holding the last successful print's Pdf::last_stats(), one per user (SPEC §8, #128).
	 */
	private static function stats_transient(): string {
		return 'perfpdf_test_stats_' . get_current_user_id();
	}
}
