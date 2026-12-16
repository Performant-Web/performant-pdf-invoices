<?php
/**
 * Packing slips: the snapshot, taken on the configured statuses, and its PDF, printed on demand (SPEC F1, decision 4).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Gives an order its packing slip record and prints it.
 *
 * The record is one order meta, written through the order's CRUD methods (HPOS on or off): the date, the
 * DocumentData snapshot and its hash. A packing slip has no number and takes nothing from the invoice sequence.
 * Creating it loads no PDF code; the PDF is printed from the snapshot each time it is asked for and never kept.
 */
final class PackingSlips {

	public const META = '_perfpdf_packing_slip';

	/**
	 * The order's packing slip record, or null when it has none.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string, mixed>|null Keys date, data, hash.
	 */
	public static function get( \WC_Order $order ): ?array {
		$record = $order->get_meta( self::META, true, 'edit' );
		return is_array( $record ) && isset( $record['date'], $record['data'], $record['hash'] ) ? $record : null;
	}

	/**
	 * On woocommerce_order_status_changed: create the slip when the order reaches a configured status and has none.
	 * A failure is logged and never stops the status change (it can run in the checkout request).
	 *
	 * @param mixed $order_id The order ID.
	 * @param mixed $from     The old status.
	 * @param mixed $to       The new status.
	 * @param mixed $order    The order.
	 */
	public static function status_changed( $order_id, $from, $to, $order = null ): void {
		unset( $order_id, $from );
		if ( ! $order instanceof \WC_Order || null !== self::get( $order ) ) {
			return;
		}
		if ( ! in_array( (string) $to, (array) Settings::get()['packing_slip_statuses'], true ) ) {
			return;
		}
		$result = self::create( $order );
		if ( is_wp_error( $result ) ) {
			wc_get_logger()->error(
				sprintf( 'Could not create the packing slip for order %d: %s', $order->get_id(), $result->get_error_message() ),
				array( 'source' => Storage::DIR )
			);
		}
	}

	/**
	 * Create the order's packing slip. An order that has one keeps it; this returns it and changes nothing.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string, mixed>|\WP_Error The record, or why there is none.
	 */
	public static function create( \WC_Order $order ) {
		$record = self::get( $order );
		return null === $record ? self::save( $order ) : $record;
	}

	/**
	 * Replace the order's packing slip with the order as it is now.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string, mixed>|\WP_Error The new record, or why there is none (the old one is kept).
	 */
	public static function update( \WC_Order $order ) {
		return self::save( $order );
	}

	/**
	 * The packing slip's PDF, printed from its snapshot.
	 *
	 * @param \WC_Order $order The order.
	 * @return string|\WP_Error The PDF's bytes, or why there are none.
	 */
	public static function pdf( \WC_Order $order ) {
		$record = self::get( $order );
		if ( null === $record ) {
			return new \WP_Error( 'perfpdf_no_packing_slip', __( 'this order has no packing slip yet.', 'performant-pdf-invoices' ) );
		}
		if ( ! Storage::intact( $record ) ) {
			return new \WP_Error( 'perfpdf_record_changed', __( 'the packing slip record no longer matches its hash, so no PDF was made from it.', 'performant-pdf-invoices' ) );
		}
		return Storage::print( $order, $record['data'] );
	}

	/**
	 * Take the snapshot and save it as the order's record.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string, mixed>|\WP_Error
	 * @throws \RuntimeException Caught here: when the snapshot can't be encoded.
	 */
	private static function save( \WC_Order $order ) {
		try {
			$date = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) )->format( DATE_ATOM );
			$data = DocumentData::from_order( $order, DocumentData::PACKING_SLIP, Settings::shop() );

			$data['document']['date'] = $date;
			$json                     = wp_json_encode( $data );
			if ( false === $json ) {
				throw new \RuntimeException( 'The packing slip data could not be encoded.' );
			}
			$record = array(
				'date' => $date,
				'data' => $data,
				'hash' => hash( 'sha256', $json ),
			);
			$order->update_meta_data( self::META, $record );
			$order->save();
			return $record;
		} catch ( \Throwable $e ) {
			/* translators: %s: what went wrong. */
			return new \WP_Error( 'perfpdf_not_saved', sprintf( __( 'the packing slip could not be saved (%s).', 'performant-pdf-invoices' ), $e->getMessage() ) );
		}
	}
}
