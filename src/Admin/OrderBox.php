<?php
/**
 * The "PDF documents" box on the order screen (SPEC F1).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Admin;

use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Download;
use Performant\PdfInvoices\PackingSlips;
use Performant\PdfInvoices\Refunds;

/**
 * Shows the order's invoice and packing slip, each with a link to download it, on the HPOS and the legacy order screens. Hooked from
 * Plugin::boot() in admin requests only. It reads the order's meta, which the screen has loaded, and no PDF code.
 */
final class OrderBox {

	public const ID = 'perfpdf_documents';

	/**
	 * Hook the box.
	 */
	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add' ) );
	}

	/**
	 * Add the box to both order screens.
	 */
	public function add(): void {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box( self::ID, __( 'PDF documents', 'performant-pdf-invoices' ), array( $this, 'render' ), $screen, 'side' );
		}
	}

	/**
	 * The box's content.
	 *
	 * @param mixed $post_or_order The order (HPOS) or its post (legacy).
	 */
	public function render( $post_or_order ): void {
		$order = $post_or_order instanceof \WP_Post ? wc_get_order( $post_or_order->ID ) : $post_or_order;
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$this->invoice( $order );
		$this->packing_slip( $order );
	}

	/**
	 * The invoice's line and its download link.
	 *
	 * @param \WC_Order $order The order.
	 */
	private function invoice( \WC_Order $order ): void {
		$record = Documents::get( $order );
		if ( null === $record ) {
			echo '<p>' . esc_html__( 'No invoice yet.', 'performant-pdf-invoices' ) . '</p>';
			return;
		}

		$date = self::date( $record );
		/* translators: 1: the invoice number, as printed; 2: the issue date. */
		$label = esc_html( sprintf( __( 'Invoice %1$s, %2$s', 'performant-pdf-invoices' ), (string) $record['formatted'], (string) $date ) );

		$refunded = Refunds::label( $order );
		if ( '' !== $refunded ) {
			$label .= ' ' . sprintf( '<strong class="perfpdf-refunded">%s</strong>', esc_html( $refunded ) );
		}
		echo '<p>' . $label . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.

		// Storage refuses to print a record whose hash no longer matches, so a link would only lead to a 500.
		if ( ! StatusScreen::intact( $record ) ) {
			echo '<p class="notice notice-warning inline">' . esc_html__( 'Record changed outside the plugin, so no PDF can be made from it. Restore this order\'s record from a backup.', 'performant-pdf-invoices' ) . '</p>';
			return;
		}
		printf(
			'<p><a href="%1$s" target="_blank" rel="noopener">%2$s</a></p>',
			esc_url( Download::url( $order, 'invoice' ) ),
			esc_html__( 'Download invoice (PDF)', 'performant-pdf-invoices' )
		);
		if ( ! array_key_exists( 'tax_summary', (array) ( $record['data'] ?? array() ) ) ) {
			echo '<p>' . esc_html__( 'No e-invoice for invoices issued before version 0.2.', 'performant-pdf-invoices' ) . '</p>';
			return;
		}
		printf(
			'<p><a href="%1$s">%2$s</a></p>',
			esc_url( Download::url( $order, 'e-invoice' ) ),
			esc_html__( 'Download e-invoice (XML)', 'performant-pdf-invoices' )
		);
	}

	/**
	 * The packing slip's line and its download link.
	 *
	 * @param \WC_Order $order The order.
	 */
	private function packing_slip( \WC_Order $order ): void {
		$slip = PackingSlips::get( $order );
		if ( null === $slip ) {
			echo '<p>' . esc_html__( 'No packing slip yet.', 'performant-pdf-invoices' ) . '</p>';
			return;
		}
		/* translators: %s: the date the packing slip was created. */
		echo '<p>' . esc_html( sprintf( __( 'Packing slip, %s', 'performant-pdf-invoices' ), self::date( $slip ) ) ) . '</p>';
		printf(
			'<p><a href="%1$s" target="_blank" rel="noopener">%2$s</a></p>',
			esc_url( Download::url( $order, 'packing-slip' ) ),
			esc_html__( 'Download packing slip (PDF)', 'performant-pdf-invoices' )
		);
	}

	/**
	 * A record's date in the site's date format.
	 *
	 * @param array<string, mixed> $record The invoice or packing slip record.
	 */
	private static function date( array $record ): string {
		return (string) wp_date( (string) get_option( 'date_format' ), (int) strtotime( (string) $record['date'] ) );
	}
}
