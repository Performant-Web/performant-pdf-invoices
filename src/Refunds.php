<?php
/**
 * Refunds: mark an issued invoice refunded, beside it, never in it (SPEC decision 2, Must never 1).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * When an invoiced order is refunded, adds the refund to a list in its own order meta and notes it on the order.
 * The invoice record, its hash, its snapshot and its PDF are never touched: the mark is shown to staff only, in the
 * admin screens. Plugin::boot() hooks mark() by class name on every request, since a gateway may refund from a
 * webhook, so this file loads only when a refund is made. It loads no PDF code.
 */
final class Refunds {

	public const META = '_perfpdf_refunds';

	/**
	 * Add the refund to the order's marks, once, if the order has an invoice.
	 *
	 * @param int|mixed $order_id  The refunded order's ID.
	 * @param int|mixed $refund_id The refund's ID.
	 */
	public static function mark( $order_id, $refund_id ): void {
		$order  = wc_get_order( (int) $order_id );
		$refund = wc_get_order( (int) $refund_id );
		if ( ! $order instanceof \WC_Order || ! $refund instanceof \WC_Order_Refund || null === Documents::get( $order ) ) {
			return;
		}
		$marks = self::marks( $order );
		if ( in_array( $refund->get_id(), array_column( $marks, 'refund_id' ), true ) ) {
			return;
		}

		$marks[] = array(
			'refund_id' => $refund->get_id(),
			'amount'    => wc_format_decimal( $refund->get_amount() ),
			'date'      => gmdate( DATE_ATOM ),
		);
		$order->update_meta_data( self::META, $marks );
		$order->save();

		$record = Documents::get( $order );
		$order->add_order_note(
			sprintf(
				/* translators: %s: the invoice number, as printed. */
				self::fully_refunded( $order ) ? __( 'Invoice %s marked as refunded.', 'performant-pdf-invoices' ) : __( 'Invoice %s marked as partly refunded.', 'performant-pdf-invoices' ),
				(string) ( $record['formatted'] ?? '' )
			)
		);
	}

	/**
	 * Take a deleted refund off the order's marks, if it was marked, and note what the mark now says (#129).
	 * WooCommerce fires woocommerce_refund_deleted after the refund is gone, so its total refunded no longer counts it.
	 *
	 * @param int|mixed $refund_id The deleted refund's ID.
	 * @param int|mixed $order_id  Its order's ID.
	 */
	public static function unmark( $refund_id, $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || null === Documents::get( $order ) ) {
			return;
		}
		$marks = self::marks( $order );
		$left  = array_values( array_filter( $marks, static fn( array $mark ): bool => (int) $refund_id !== $mark['refund_id'] ) );
		if ( count( $left ) === count( $marks ) ) {
			return;
		}

		if ( array() === $left ) {
			$order->delete_meta_data( self::META );
			/* translators: %s: the invoice number, as printed. */
			$note = __( 'Refund removed; invoice %s no longer marked as refunded.', 'performant-pdf-invoices' );
		} else {
			$order->update_meta_data( self::META, $left );
			$note = self::fully_refunded( $order )
				/* translators: %s: the invoice number, as printed. */
				? __( 'Refund removed; invoice %s marked as refunded.', 'performant-pdf-invoices' )
				/* translators: %s: the invoice number, as printed. */
				: __( 'Refund removed; invoice %s marked as partly refunded.', 'performant-pdf-invoices' );
		}
		$order->save();

		$record = Documents::get( $order );
		$order->add_order_note( sprintf( $note, (string) ( $record['formatted'] ?? '' ) ) );
	}

	/**
	 * The order's refund marks, oldest first.
	 *
	 * @param \WC_Order $order The order.
	 * @return list<array{refund_id: int, amount: string, date: string}>
	 */
	public static function marks( \WC_Order $order ): array {
		$marks = $order->get_meta( self::META, true, 'edit' );
		if ( ! is_array( $marks ) ) {
			return array();
		}
		$valid = array();
		foreach ( $marks as $mark ) {
			if ( is_array( $mark ) && isset( $mark['refund_id'], $mark['amount'], $mark['date'] ) ) {
				$valid[] = array(
					'refund_id' => (int) $mark['refund_id'],
					'amount'    => (string) $mark['amount'],
					'date'      => (string) $mark['date'],
				);
			}
		}
		return $valid;
	}

	/**
	 * What staff see beside the invoice: "Refunded", "Partly refunded", or '' when it has no mark.
	 *
	 * @param \WC_Order $order The order.
	 */
	public static function label( \WC_Order $order ): string {
		if ( array() === self::marks( $order ) ) {
			return '';
		}
		return self::fully_refunded( $order ) ? __( 'Refunded', 'performant-pdf-invoices' ) : __( 'Partly refunded', 'performant-pdf-invoices' );
	}

	/**
	 * Whether WooCommerce's total refunded has reached the order total, to the store's decimals.
	 *
	 * @param \WC_Order $order The order.
	 */
	private static function fully_refunded( \WC_Order $order ): bool {
		$decimals = wc_get_price_decimals();
		return round( (float) $order->get_total_refunded(), $decimals ) >= round( (float) $order->get_total(), $decimals );
	}
}
