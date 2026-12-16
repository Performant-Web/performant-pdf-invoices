<?php
/**
 * The signed download route for an order's PDF (SPEC F1, §7, §10).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Serves an order's invoice PDF through admin-post.php to shop staff or to the customer who placed the order, and its
 * packing slip to shop staff only.
 *
 * The URL carries a nonce for that user, that order and that type. It runs only on admin-post.php, which no
 * front-end page load or checkout request reaches (Must never 6); WooCommerce lets customers through to it.
 */
final class Download {

	public const ACTION = 'perfpdf_download';

	/**
	 * The document types the route serves.
	 */
	private const TYPES = array( 'invoice', 'packing-slip' );

	/**
	 * Hook the route. Logged-out requests reach the nopriv hook, which sends them to the login screen.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * The signed URL of an order's document, for the current user.
	 *
	 * @param \WC_Order $order The order.
	 * @param string    $type  The document type: invoice or packing-slip.
	 */
	public static function url( \WC_Order $order, string $type ): string {
		$url = add_query_arg(
			array(
				'action' => self::ACTION,
				'order'  => $order->get_id(),
				'type'   => $type,
			),
			admin_url( 'admin-post.php' )
		);
		return wp_nonce_url( $url, self::nonce_action( $order->get_id(), $type ) );
	}

	/**
	 * Answer the request and stop.
	 */
	public function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce is checked in response().
		$order = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		$type  = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '';
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$response = self::response( $order, $type, $nonce );
		if ( 302 === $response['status'] ) {
			auth_redirect();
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
	 * What the route answers, without sending it: the status, the headers and the body (the PDF's bytes, or the
	 * message wp_die() shows). 302 means "log in first".
	 *
	 * @param int    $order_id The order ID from the URL.
	 * @param string $type     The document type from the URL.
	 * @param string $nonce    The nonce from the URL.
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	public static function response( int $order_id, string $type, string $nonce ): array {
		if ( ! is_user_logged_in() ) {
			return self::answer( 302, '' );
		}

		$order = $order_id > 0 ? wc_get_order( $order_id ) : false;
		if (
			! in_array( $type, self::TYPES, true )
			|| ! wp_verify_nonce( $nonce, self::nonce_action( $order_id, $type ) )
			|| ! $order instanceof \WC_Order
			|| ! self::may_download( $order, $type )
		) {
			// An unknown order answers like someone else's, so the route does not tell which orders exist.
			return self::answer( 403, __( 'You are not allowed to download this document.', 'performant-pdf-invoices' ) );
		}

		$name = self::file_name( $order, $type );
		if ( null === $name ) {
			$message = 'invoice' === $type
				? __( 'This order has no invoice yet.', 'performant-pdf-invoices' )
				: __( 'This order has no packing slip yet.', 'performant-pdf-invoices' );
			return self::answer( 404, $message );
		}

		$pdf = 'invoice' === $type ? Storage::invoice_pdf( $order ) : PackingSlips::pdf( $order );
		if ( is_wp_error( $pdf ) ) {
			// Storage has logged the cause, or the record no longer matches its hash.
			return self::answer( 500, __( 'The PDF could not be made. Please try again later.', 'performant-pdf-invoices' ) );
		}

		$headers = array(
			'Content-Type'           => 'application/pdf',
			'Content-Disposition'    => 'inline; filename="' . sanitize_file_name( $name ) . '"',
			'X-Content-Type-Options' => 'nosniff',
			'Cache-Control'          => 'private, no-store',
		);
		return array(
			'status'  => 200,
			'headers' => $headers,
			'body'    => $pdf,
		);
	}

	/**
	 * Shop staff, or for the invoice the logged-in customer who placed the order. Guest orders and packing slips
	 * are staff only.
	 *
	 * @param \WC_Order $order The order.
	 * @param string    $type  The document type.
	 */
	public static function may_download( \WC_Order $order, string $type = 'invoice' ): bool {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability for shop staff.
		if ( current_user_can( 'edit_shop_orders' ) ) {
			return true;
		}
		if ( 'invoice' !== $type ) {
			return false;
		}
		$customer = $order->get_customer_id();
		return $customer > 0 && get_current_user_id() === $customer;
	}

	/**
	 * The PDF's file name, or null when the order has no such document yet.
	 *
	 * @param \WC_Order $order The order.
	 * @param string    $type  The document type.
	 */
	private static function file_name( \WC_Order $order, string $type ): ?string {
		if ( 'invoice' === $type ) {
			$record = Documents::get( $order );
			return null === $record ? null : 'invoice-' . $record['formatted'] . '.pdf';
		}
		return null === PackingSlips::get( $order ) ? null : 'packing-slip-' . $order->get_order_number() . '.pdf';
	}

	/**
	 * The nonce action: one per order and type, so a URL is signed for that user and that order.
	 *
	 * @param int    $order_id The order ID.
	 * @param string $type     The document type.
	 */
	private static function nonce_action( int $order_id, string $type ): string {
		return self::ACTION . '_' . $order_id . '_' . $type;
	}

	/**
	 * A response without a PDF.
	 *
	 * @param int    $status  The HTTP status.
	 * @param string $message The message.
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	private static function answer( int $status, string $message ): array {
		return array(
			'status'  => $status,
			'headers' => array(),
			'body'    => $message,
		);
	}
}
