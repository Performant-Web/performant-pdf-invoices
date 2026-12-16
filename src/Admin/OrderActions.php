<?php
/**
 * The plugin's entries in the order screen's Order actions: create the invoice, create or update the packing slip.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Admin;

use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\PackingSlips;

/**
 * Offers "Create PDF invoice" while the order has no invoice, and "Create packing slip" or, once it has one, "Update
 * packing slip". Hooked from Plugin::boot() in admin requests only. WooCommerce checks the nonce and the user's
 * right to edit the order before an action runs. None of them loads PDF code.
 */
final class OrderActions {

	public const ACTION = 'perfpdf_create_invoice';

	public const CREATE_PACKING_SLIP = 'perfpdf_create_packing_slip';

	public const UPDATE_PACKING_SLIP = 'perfpdf_update_packing_slip';

	/**
	 * Hook the action list and the handlers.
	 */
	public function register(): void {
		add_filter( 'woocommerce_order_actions', array( $this, 'add' ), 10, 2 );
		add_action( 'woocommerce_order_action_' . self::ACTION, array( $this, 'create' ) );
		add_action( 'woocommerce_order_action_' . self::CREATE_PACKING_SLIP, array( $this, 'create_packing_slip' ) );
		add_action( 'woocommerce_order_action_' . self::UPDATE_PACKING_SLIP, array( $this, 'update_packing_slip' ) );
	}

	/**
	 * Add the actions that apply to the order.
	 *
	 * @param mixed $actions Order actions, `key => label`.
	 * @param mixed $order   The order on screen.
	 * @return mixed
	 */
	public function add( $actions, $order = null ) {
		if ( ! $order instanceof \WC_Order ) {
			$order = $GLOBALS['theorder'] ?? null;
		}
		if ( ! is_array( $actions ) || ! $order instanceof \WC_Order ) {
			return $actions;
		}
		if ( null === Documents::get( $order ) ) {
			$actions[ self::ACTION ] = __( 'Create PDF invoice', 'performant-pdf-invoices' );
		}
		if ( null === PackingSlips::get( $order ) ) {
			$actions[ self::CREATE_PACKING_SLIP ] = __( 'Create packing slip', 'performant-pdf-invoices' );
		} else {
			$actions[ self::UPDATE_PACKING_SLIP ] = __( 'Update packing slip', 'performant-pdf-invoices' );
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

	/**
	 * Create the packing slip, unless the order has one, and say so in an order note.
	 *
	 * @param mixed $order The order.
	 */
	public function create_packing_slip( $order ): void {
		if ( $order instanceof \WC_Order && null === PackingSlips::get( $order ) ) {
			self::note( $order, PackingSlips::create( $order ), __( 'Packing slip created.', 'performant-pdf-invoices' ) );
		}
	}

	/**
	 * Replace the packing slip with the order as it is now, and say so in an order note.
	 *
	 * @param mixed $order The order.
	 */
	public function update_packing_slip( $order ): void {
		if ( $order instanceof \WC_Order ) {
			self::note( $order, PackingSlips::update( $order ), __( 'Packing slip updated.', 'performant-pdf-invoices' ) );
		}
	}

	/**
	 * The order note for a packing slip action.
	 *
	 * @param \WC_Order                      $order  The order.
	 * @param array<string, mixed>|\WP_Error $result The record, or why there is none.
	 * @param string                         $done   The note when it worked.
	 */
	private static function note( \WC_Order $order, $result, string $done ): void {
		/* translators: %s: why the packing slip was not saved. */
		$failed = __( 'Packing slip not saved: %s', 'performant-pdf-invoices' );
		$order->add_order_note( is_wp_error( $result ) ? sprintf( $failed, $result->get_error_message() ) : $done );
	}
}
