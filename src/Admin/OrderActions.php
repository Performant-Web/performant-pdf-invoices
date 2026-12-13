<?php
/**
 * "Create PDF invoice" in the order screen's Order actions.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Admin;

use Performant\PdfInvoices\Documents;

/**
 * Offers the action while the order has no invoice, and issues it. Hooked from Plugin::boot() in admin
 * requests only. WooCommerce checks the nonce and the user's right to edit the order before it runs.
 */
final class OrderActions {

	public const ACTION = 'perfpdf_create_invoice';

	/**
	 * Hook the action list and the handler.
	 */
	public function register(): void {
		add_filter( 'woocommerce_order_actions', array( $this, 'add' ), 10, 2 );
		add_action( 'woocommerce_order_action_' . self::ACTION, array( $this, 'create' ) );
	}

	/**
	 * Add the action while the order has no invoice.
	 *
	 * @param mixed $actions Order actions, `key => label`.
	 * @param mixed $order   The order on screen.
	 * @return mixed
	 */
	public function add( $actions, $order = null ) {
		if ( ! $order instanceof \WC_Order ) {
			$order = $GLOBALS['theorder'] ?? null;
		}
		if ( is_array( $actions ) && $order instanceof \WC_Order && null === Documents::get( $order ) ) {
			$actions[ self::ACTION ] = __( 'Create PDF invoice', 'performant-pdf-invoices' );
		}
		return $actions;
	}

	/**
	 * Issue the invoice and say what happened in an order note.
	 *
	 * @param mixed $order The order.
	 */
	public function create( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$result = Documents::issue( $order );
		if ( is_wp_error( $result ) ) {
			/* translators: %s: why the invoice was not created. */
			$order->add_order_note( sprintf( __( 'PDF invoice not created: %s', 'performant-pdf-invoices' ), $result->get_error_message() ) );
			return;
		}
		/* translators: %s: the invoice number, as printed. */
		$order->add_order_note( sprintf( __( 'PDF invoice %s issued.', 'performant-pdf-invoices' ), $result['formatted'] ) );
	}
}
