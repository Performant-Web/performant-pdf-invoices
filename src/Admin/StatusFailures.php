<?php
/**
 * The Status tab's Failures section: orders whose invoice PDF failed, with the cause and a Retry button (SPEC F5, P4).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Admin;

use Performant\PdfInvoices\Automation;
use Performant\PdfInvoices\Documents;

/**
 * Lists the orders with a `_perfpdf_failure` (written by Automation), 20 a page, newest failure first, through
 * StatusScreen's query (HPOS on or off). Saving a failure saves the order, so its last save orders the list. Reads
 * order meta only; loads no PDF code. A success, automatic or manual, removes the failure, so the row goes.
 */
final class StatusFailures {

	/**
	 * Print the section, or its empty state.
	 *
	 * @param int $page The page, from 1.
	 */
	public static function render( int $page ): void {
		echo '<h2>' . esc_html__( 'Failures', 'performant-pdf-invoices' ) . '</h2>';
		$result = wc_get_orders( StatusScreen::query( Automation::FAILURE_META, $page, 'modified' ) );
		$orders = array_values( array_filter( (array) $result->orders, array( self::class, 'failed' ) ) );
		if ( array() === $orders ) {
			echo '<p>' . esc_html__( 'No failed PDFs.', 'performant-pdf-invoices' ) . '</p>';
			return;
		}
		// Within the page, by the failure's own time, newest first.
		usort(
			$orders,
			static function ( \WC_Order $a, \WC_Order $b ): int {
				return self::failure( $b )['time'] <=> self::failure( $a )['time'];
			}
		);
		$columns = array(
			__( 'Order', 'performant-pdf-invoices' ),
			__( 'Invoice', 'performant-pdf-invoices' ),
			__( 'Cause', 'performant-pdf-invoices' ),
			__( 'Time', 'performant-pdf-invoices' ),
			__( 'Attempts', 'performant-pdf-invoices' ),
			__( 'Retry', 'performant-pdf-invoices' ),
		);
		StatusScreen::table( 'perfpdf-failures', __( 'Failed PDFs', 'performant-pdf-invoices' ), $columns, $orders, array( self::class, 'row' ) );
		StatusScreen::pagination( 'paged_failures', $page, (int) $result->max_num_pages, array(), __( 'Failed PDFs, pages', 'performant-pdf-invoices' ) );
	}

	/**
	 * One failure's row.
	 *
	 * @param \WC_Order $order The order.
	 */
	public static function row( \WC_Order $order ): void {
		$failure = self::failure( $order );
		$number  = (string) ( Documents::get( $order )['formatted'] ?? '' );
		echo '<tr><td>' . StatusScreen::order_link( $order ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in order_link().
		echo '<td>' . esc_html( '' !== $number ? $number : __( 'None', 'performant-pdf-invoices' ) ) . '</td>';
		echo '<td>' . esc_html( $failure['cause'] ) . '</td>';
		echo '<td>' . self::time( $failure['time'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in time().
		echo '<td>' . esc_html( (string) $failure['attempts'] ) . '</td>';
		echo '<td>' . RetryAction::button( $order ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in button().
	}

	/**
	 * Whether the order holds a failure.
	 *
	 * @param mixed $order An order from the query.
	 */
	public static function failed( $order ): bool {
		return $order instanceof \WC_Order && is_array( $order->get_meta( Automation::FAILURE_META ) );
	}

	/**
	 * The order's failure, with each key's type settled.
	 *
	 * @param \WC_Order $order The order.
	 * @return array{cause: string, time: int, attempts: int}
	 */
	private static function failure( \WC_Order $order ): array {
		$failure = (array) $order->get_meta( Automation::FAILURE_META );
		return array(
			'cause'    => is_scalar( $failure['cause'] ?? null ) ? (string) $failure['cause'] : '',
			'time'     => absint( $failure['time'] ?? 0 ),
			'attempts' => absint( $failure['attempts'] ?? 0 ),
		);
	}

	/**
	 * When it failed, in the site's timezone, date and time format, in a time element holding the UTC value.
	 *
	 * @param int $timestamp The failure's time.
	 * @return string Escaped markup.
	 */
	private static function time( int $timestamp ): string {
		$format = (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' );
		return sprintf(
			'<time datetime="%s">%s</time>',
			esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ) ),
			esc_html( (string) wp_date( $format, $timestamp ) )
		);
	}
}
