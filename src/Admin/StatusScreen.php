<?php
/**
 * WooCommerce → PDF Invoices → Status: the checks, then every issued invoice, newest first (F5, P5).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Admin;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Fonts;
use Performant\PdfInvoices\Refunds;

/**
 * The checks, the test PDF button, the fonts' coverage, then the orders that have an invoice record, from the record
 * itself (the issue-time snapshot), never from the live order; a refund mark (Refunds) shows beside the number. Reads order meta only, through WooCommerce's own
 * query classes (HPOS on or off). Only the Fonts table loads the bundled font library, on this tab alone.
 * Rendered by SettingsScreen, which checks the capability.
 */
final class StatusScreen {

	public const TAB = 'status';

	private const PER_PAGE = 20;

	/**
	 * Print one page of the list.
	 *
	 * @param int $page The page, from 1.
	 */
	public function render( int $page ): void {
		TestPdf::notice();
		( new StatusChecks() )->render();
		TestPdf::render();
		$this->fonts();
		echo '<h2>' . esc_html__( 'Issued invoices', 'performant-pdf-invoices' ) . '</h2>';
		$result = wc_get_orders( self::query( max( 1, $page ) ) );

		if ( empty( $result->orders ) ) {
			echo '<p>' . esc_html__( 'No invoices yet. An invoice is created when an order reaches a status you chose in Settings, or from an order’s “Create PDF invoice” action.', 'performant-pdf-invoices' ) . '</p>';
			return;
		}

		echo '<table class="wp-list-table widefat fixed striped perfpdf-status"><caption>' . esc_html__( 'Issued invoices', 'performant-pdf-invoices' ) . '</caption><thead><tr>';
		foreach ( $this->columns() as $column ) {
			echo '<th scope="col">' . esc_html( $column ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $result->orders as $order ) {
			$this->row( $order );
		}
		echo '</tbody></table>';

		$this->pagination( max( 1, $page ), (int) $result->max_num_pages );
	}

	/**
	 * The Fonts table: one row per script, with a sample and whether the PDF's fonts have its characters.
	 */
	private function fonts(): void {
		$coverage = Fonts::coverage();
		echo '<h2>' . esc_html__( 'Fonts', 'performant-pdf-invoices' ) . '</h2>';
		echo '<table class="widefat striped perfpdf-fonts"><caption class="screen-reader-text">' . esc_html__( 'Fonts', 'performant-pdf-invoices' ) . '</caption><thead><tr>';
		foreach ( array( __( 'Script', 'performant-pdf-invoices' ), __( 'Sample', 'performant-pdf-invoices' ), __( 'Result', 'performant-pdf-invoices' ) ) as $column ) {
			echo '<th scope="col">' . esc_html( $column ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( Fonts::labels() as $script => $label ) {
			$row    = $coverage[ $script ];
			$result = 0 === $row['missing']
				? __( 'Covered', 'performant-pdf-invoices' )
				/* translators: 1: characters the fonts lack, 2: characters in the sample. */
				: sprintf( __( 'Missing %1$d of %2$d characters', 'performant-pdf-invoices' ), $row['missing'], $row['total'] );
			printf(
				'<tr><th scope="row">%s</th><td>%s</td><td>%s</td></tr>',
				esc_html( $label ),
				esc_html( $row['sample'] ),
				esc_html( $result )
			);
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Covered means the fonts have the characters. Right-to-left layout and joined Arabic letters are checked in the test PDF.', 'performant-pdf-invoices' ) . '</p>';
	}

	/**
	 * The order query: orders with a record, newest first. HPOS reads the condition from meta_query only;
	 * the posts store rejects meta_query but hands meta_key and meta_compare on to WP_Query.
	 *
	 * @param int $page The page, from 1.
	 * @return array<string, mixed>
	 */
	private static function query( int $page ): array {
		$args = array(
			'type'     => 'shop_order',
			'limit'    => self::PER_PAGE,
			'paged'    => $page,
			'paginate' => true,
			'orderby'  => 'date',
			'order'    => 'DESC',
		);
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin screen, 20 rows a page.
			$args['meta_query'] = array(
				array(
					'key'     => Documents::META,
					'compare' => 'EXISTS',
				),
			);
			return $args;
		}
		$args['meta_key']     = Documents::META; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- as above.
		$args['meta_compare'] = 'EXISTS';
		return $args;
	}

	/**
	 * Whether the record's hash still matches its snapshot (SPEC §5.1).
	 *
	 * @param array<string, mixed> $record The invoice record.
	 */
	public static function intact( array $record ): bool {
		$json = wp_json_encode( $record['data'] ?? null );
		return false !== $json && is_string( $record['hash'] ?? null ) && hash_equals( $record['hash'], hash( 'sha256', $json ) );
	}

	/**
	 * Column headings, in screen order.
	 *
	 * @return list<string>
	 */
	private function columns(): array {
		return array(
			__( 'Invoice', 'performant-pdf-invoices' ),
			__( 'Order', 'performant-pdf-invoices' ),
			__( 'Issued', 'performant-pdf-invoices' ),
			__( 'Customer', 'performant-pdf-invoices' ),
			__( 'Total', 'performant-pdf-invoices' ),
		);
	}

	/**
	 * One invoice's row.
	 *
	 * @param \WC_Order $order The order.
	 */
	private function row( \WC_Order $order ): void {
		$record = Documents::get( $order ) ?? array();
		$data   = is_array( $record['data'] ?? null ) ? $record['data'] : array();

		echo '<tr><td>' . esc_html( (string) ( $record['formatted'] ?? '' ) );
		$refunded = Refunds::label( $order );
		if ( '' !== $refunded ) {
			echo ' <strong class="perfpdf-refunded">' . esc_html( $refunded ) . '</strong>';
		}
		if ( ! self::intact( $record ) ) {
			// WordPress's error colour (#d63638), as on its own form errors.
			echo ' <strong class="perfpdf-changed" style="color:#d63638">' . esc_html__( 'Record changed outside the plugin', 'performant-pdf-invoices' ) . '</strong>';
		}
		echo '</td>';

		printf(
			'<td><a href="%s">%s</a></td>',
			esc_url( $order->get_edit_order_url() ),
			/* translators: %s: the order number. */
			esc_html( sprintf( __( '#%s', 'performant-pdf-invoices' ), $order->get_order_number() ) )
		);
		echo '<td>' . $this->issued( (string) ( $record['date'] ?? '' ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in issued().
		echo '<td>' . esc_html( (string) ( $data['billing']['name'] ?? '' ) ) . '</td>';
		echo '<td>' . esc_html( $this->total( $data ) ) . '</td></tr>';
	}

	/**
	 * The issue date in the site's timezone and date format, in a time element holding the UTC value.
	 *
	 * @param string $date The record's date (ISO 8601, UTC).
	 * @return string Escaped markup.
	 */
	private function issued( string $date ): string {
		$timestamp = strtotime( $date );
		if ( false === $timestamp ) {
			return '';
		}
		return sprintf(
			'<time datetime="%s">%s</time>',
			esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ) ),
			esc_html( (string) wp_date( (string) get_option( 'date_format' ), $timestamp ) )
		);
	}

	/**
	 * The order total as the snapshot holds it (formatted at issue time).
	 *
	 * @param array<string, mixed> $data The snapshot.
	 */
	private function total( array $data ): string {
		foreach ( (array) ( $data['totals'] ?? array() ) as $row ) {
			if ( is_array( $row ) && 'order_total' === ( $row['key'] ?? '' ) ) {
				return (string) ( $row['value'] ?? '' );
			}
		}
		return '';
	}

	/**
	 * WordPress's page links, below the table.
	 *
	 * @param int $current The page shown.
	 * @param int $total   The number of pages.
	 */
	private function pagination( int $current, int $total ): void {
		if ( $total < 2 ) {
			return;
		}
		$links = paginate_links(
			array(
				'base'    => add_query_arg( 'paged', '%#%', SettingsScreen::url( self::TAB ) ),
				'format'  => '',
				'current' => $current,
				'total'   => $total,
			)
		);
		printf(
			'<nav class="tablenav bottom" aria-label="%s"><div class="tablenav-pages">%s</div></nav>',
			esc_attr__( 'Issued invoices, pages', 'performant-pdf-invoices' ),
			wp_kses_post( (string) $links )
		);
	}
}
