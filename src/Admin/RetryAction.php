<?php
/**
 * The Status tab's Retry button for a failed invoice PDF, and its admin-post route (SPEC F5, Must never 2, P4).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Admin;

use Performant\PdfInvoices\Automation;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Storage;

/**
 * Prints the order's invoice again through Storage::invoice_pdf() (kept as a file in `files` mode), so it is ready on
 * the order screen and in My Account. It emails no one: resending is WooCommerce's "Resend order details". Hooked by
 * class name on admin_post_perfpdf_retry in admin requests only, so it loads only when a retry is posted.
 */
final class RetryAction {

	public const ACTION = 'perfpdf_retry';

	private const CAPABILITY = 'manage_woocommerce';

	/**
	 * The nonce action for one order's Retry.
	 *
	 * @param int $order_id The order ID.
	 */
	public static function nonce_action( int $order_id ): string {
		return self::ACTION . '_' . $order_id;
	}

	/**
	 * The Retry button: a POST form to the route, one per row.
	 *
	 * @param \WC_Order $order The order.
	 * @return string Escaped markup.
	 */
	public static function button( \WC_Order $order ): string {
		$id = $order->get_id();
		return sprintf(
			'<form method="post" action="%1$s"><input type="hidden" name="_wpnonce" value="%2$s"><button type="submit" class="button perfpdf-retry">%3$s<span class="screen-reader-text"> %4$s</span></button></form>',
			esc_url(
				add_query_arg(
					array(
						'action' => self::ACTION,
						'order'  => $id,
					),
					admin_url( 'admin-post.php' )
				)
			),
			esc_attr( wp_create_nonce( self::nonce_action( $id ) ) ),
			esc_html__( 'Retry', 'performant-pdf-invoices' ),
			/* translators: %s: the order number. */
			esc_html( sprintf( __( 'order #%s', 'performant-pdf-invoices' ), $order->get_order_number() ) )
		);
	}

	/**
	 * The notice after a retry, from the message kept for the current user (never from the URL).
	 */
	public static function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- shows a notice; changes nothing.
		if ( ! isset( $_GET['retry'] ) ) {
			return;
		}
		$notice = get_transient( self::transient() );
		if ( ! is_array( $notice ) || ! is_string( $notice['message'] ?? null ) ) {
			return;
		}
		delete_transient( self::transient() );
		$type = in_array( $notice['type'] ?? '', array( 'success', 'error', 'info' ), true ) ? $notice['type'] : 'info';
		printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $type ), esc_html( $notice['message'] ) );
	}

	/**
	 * Answer the request and stop.
	 */
	public static function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- checked in response().
		$order_id = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		$nonce    = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification
		$response = self::response( $order_id, $nonce );
		if ( 403 === $response['status'] ) {
			wp_die( esc_html( $response['location'] ), '', array( 'response' => 403 ) );
		}
		wp_safe_redirect( $response['location'], 303 );
		exit;
	}

	/**
	 * What the route answers, without sending it: 403 with its message, or 303 back to the Status tab.
	 *
	 * @param int    $order_id The order ID.
	 * @param string $nonce    The nonce from the form.
	 * @return array{status: int, location: string} The redirect, or the 403's message in `location`.
	 */
	public static function response( int $order_id, string $nonce ): array {
		if ( ! current_user_can( self::CAPABILITY ) || ! wp_verify_nonce( $nonce, self::nonce_action( $order_id ) ) ) {
			return array(
				'status'   => 403,
				'location' => __( 'You are not allowed to do this.', 'performant-pdf-invoices' ),
			);
		}
		$order   = wc_get_order( $order_id );
		$failure = $order instanceof \WC_Order ? $order->get_meta( Automation::FAILURE_META ) : null;
		if ( ! $order instanceof \WC_Order || ! is_array( $failure ) ) {
			return self::back( 'info', __( 'Nothing to retry for this order.', 'performant-pdf-invoices' ) );
		}

		$cause = self::print( $order );
		if ( null === $cause ) {
			$order->delete_meta_data( Automation::FAILURE_META );
			$order->save();
			$number = (string) ( Documents::get( $order )['formatted'] ?? '' );
			/* translators: %s: the invoice number, as printed. */
			$order->add_order_note( sprintf( __( 'PDF invoice %s printed on retry.', 'performant-pdf-invoices' ), $number ) );
			/* translators: %s: the invoice number, as printed. */
			return self::back( 'success', sprintf( __( 'PDF invoice %s printed. It is ready on the order screen and in the customer’s account; no email was sent.', 'performant-pdf-invoices' ), $number ) );
		}

		$order->update_meta_data(
			Automation::FAILURE_META,
			array(
				'cause'    => $cause,
				'time'     => time(),
				'attempts' => absint( $failure['attempts'] ?? 0 ) + 1,
			)
		);
		$order->save();
		wc_get_logger()->error( sprintf( 'Could not print the PDF invoice for order %d on retry: %s', $order_id, $cause ), array( 'source' => Storage::DIR ) );
		/* translators: %s: why the PDF could not be made. */
		return self::back( 'error', sprintf( __( 'The PDF could not be made: %s.', 'performant-pdf-invoices' ), rtrim( $cause, '.' ) ) );
	}

	/**
	 * Print the order's invoice.
	 *
	 * @param \WC_Order $order The order.
	 * @return string|null Why it failed, or null when the PDF was made.
	 */
	private static function print( \WC_Order $order ): ?string {
		try {
			$pdf = Storage::invoice_pdf( $order );
			return is_wp_error( $pdf ) ? $pdf->get_error_message() : null;
		} catch ( \Throwable $e ) {
			return $e->getMessage();
		}
	}

	/**
	 * Keep the notice for this user for a minute and go back to the Status tab.
	 *
	 * @param string $type    success, error or info.
	 * @param string $message The notice.
	 * @return array{status: int, location: string}
	 */
	private static function back( string $type, string $message ): array {
		set_transient(
			self::transient(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS
		);
		return array(
			'status'   => 303,
			'location' => add_query_arg( 'retry', $type, SettingsScreen::url( StatusScreen::TAB ) ),
		);
	}

	/**
	 * The transient holding the last retry's notice, one per user.
	 */
	private static function transient(): string {
		return 'perfpdf_retry_' . get_current_user_id();
	}
}
