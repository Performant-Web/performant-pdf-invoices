<?php
/**
 * The invoice links in My Account (SPEC F1).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Adds an "Invoice" button to the orders list and a download link to the view-order page, for orders with an
 * invoice. It reads only the order's meta, which WooCommerce has already loaded: no query, and no PDF code until
 * the link is followed (SPEC §8, Must never 6).
 */
final class Account {

	/**
	 * Hook the orders list and the view-order page.
	 */
	public function register(): void {
		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'actions' ), 10, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'link' ) );
	}

	/**
	 * The "Invoice" button in the orders list.
	 *
	 * @param mixed $actions The order's actions, `key => array( url, name )`.
	 * @param mixed $order   The order.
	 * @return mixed
	 */
	public function actions( $actions, $order = null ) {
		if ( is_array( $actions ) && self::downloadable( $order ) ) {
			$actions['perfpdf-invoice'] = array(
				'url'  => Download::url( $order, 'invoice' ),
				'name' => __( 'Invoice', 'performant-pdf-invoices' ),
			);
		}
		return $actions;
	}

	/**
	 * The download link after the view-order page's order table.
	 *
	 * @param mixed $order The order.
	 */
	public function link( $order ): void {
		if ( ! self::downloadable( $order ) ) {
			return;
		}
		printf(
			'<p class="perfpdf-download"><a class="woocommerce-button button" href="%1$s">%2$s</a></p>',
			esc_url( Download::url( $order, 'invoice' ) ),
			esc_html__( 'Download invoice (PDF)', 'performant-pdf-invoices' )
		);
	}

	/**
	 * Whether the current user would be served this order's invoice.
	 *
	 * @param mixed $order The order.
	 * @phpstan-assert-if-true \WC_Order $order
	 */
	private static function downloadable( $order ): bool {
		return $order instanceof \WC_Order && null !== Documents::get( $order ) && Download::may_download( $order );
	}
}
