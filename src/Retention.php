<?php
/**
 * An issued invoice outlives its order (#66; SPEC §5.1, §5.5, §7 Storage, §10).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * When an order with an invoice is permanently deleted, its PDF is kept as a file (printed once from the record
 * in `snapshot` mode) and one line goes to WooCommerce's log. Nothing of ours is deleted and the sequence is not
 * touched, so the number is never reused. A failure is logged and never stops the deletion.
 */
final class Retention {

	/**
	 * Orders handled in this request: with HPOS and sync on, one deletion fires both hooks.
	 *
	 * @var array<int, true>
	 */
	private static array $handled = array();

	/**
	 * Hook the deletion of an order (HPOS) and of an order post (legacy).
	 */
	public static function register(): void {
		add_action( 'woocommerce_before_delete_order', array( self::class, 'order_deleted' ), 10, 2 );
		add_action( 'before_delete_post', array( self::class, 'post_deleted' ), 10, 2 );
	}

	/**
	 * On woocommerce_before_delete_order.
	 *
	 * @param int|mixed $order_id The order ID.
	 * @param mixed     $order    The order, when WooCommerce passes it.
	 */
	public static function order_deleted( $order_id, $order = null ): void {
		if ( ! $order instanceof \WC_Order ) {
			$order = wc_get_order( (int) $order_id );
		}
		if ( $order instanceof \WC_Order ) {
			self::keep( $order );
		}
	}

	/**
	 * On before_delete_post: only orders, for stores on the legacy posts table.
	 *
	 * @param int|mixed $post_id The post ID.
	 * @param mixed     $post    The post.
	 */
	public static function post_deleted( $post_id, $post = null ): void {
		if ( ! $post instanceof \WP_Post || 'shop_order' !== $post->post_type ) {
			return;
		}
		self::order_deleted( $post_id );
	}

	/**
	 * Keep the order's invoice PDF and log where it is.
	 *
	 * @param \WC_Order $order The order being deleted.
	 */
	private static function keep( \WC_Order $order ): void {
		$id = $order->get_id();
		if ( isset( self::$handled[ $id ] ) ) {
			return;
		}
		$record = Documents::get( $order );
		if ( null === $record ) {
			return;
		}
		self::$handled[ $id ] = true;

		try {
			$file = Storage::keep_invoice( $order );
		} catch ( \Throwable $e ) {
			$file = new \WP_Error( 'perfpdf_not_kept', $e->getMessage() );
		}

		$logger = wc_get_logger();
		$number = (string) $record['formatted'];
		if ( is_wp_error( $file ) ) {
			$logger->error( sprintf( 'Order %d with invoice %s was deleted; its PDF could not be kept: %s', $id, $number, $file->get_error_message() ), array( 'source' => Storage::DIR ) );
			return;
		}
		$kept = basename( dirname( $file ) ) . '/' . basename( $file );
		$logger->info( sprintf( 'Order %d with invoice %s was deleted; its PDF is kept as %s.', $id, $number, $kept ), array( 'source' => Storage::DIR ) );
	}
}
