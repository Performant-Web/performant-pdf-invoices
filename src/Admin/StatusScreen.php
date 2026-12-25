<?php
/**
 * WooCommerce → PDF Invoices → Status: the checks, then every issued invoice and packing slip, newest first (F5, P5).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Admin;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Fonts;
use Performant\PdfInvoices\PackingSlips;
use Performant\PdfInvoices\Refunds;

/**
 * The checks, the test PDF button, the fonts' coverage, then the orders that have an invoice record and those that
 * have a packing slip record, each list from the record itself (its snapshot), never from the live order; a refund mark (Refunds) shows beside the number. Reads order meta only, through WooCommerce's own
 * query classes (HPOS on or off). Only the Fonts table loads the bundled font library, on this tab alone.
 * Rendered by SettingsScreen, which checks the capability.
 */
final class StatusScreen {

	public const TAB = 'status';

	private const PER_PAGE = 20;

	/**
	 * Print the tab, with one page of each list.
	 *
	 * @param int $page          The invoices' page, from 1.
	 * @param int $slips_page    The packing slips' page, from 1.
	 * @param int $failures_page The failures' page, from 1.
	 */
	public function render( int $page, int $slips_page = 1, int $failures_page = 1 ): void {
		TestPdf::notice();
		RetryAction::notice();
		( new StatusChecks() )->render();
		StatusFailures::render( max( 1, $failures_page ) );
		StatusQueue::render();
		TestPdf::render();
		$this->fonts();
		$this->invoices( max( 1, $page ), max( 1, $slips_page ) );
		$this->packing_slips( max( 1, $slips_page ), max( 1, $page ) );
	}

	/**
	 * The Issued invoices list.
	 *
	 * @param int $page       Its page.
	 * @param int $slips_page The packing slips' page, kept in its links.
	 */
	private function invoices( int $page, int $slips_page ): void {
		echo '<h2>' . esc_html__( 'Issued invoices', 'performant-pdf-invoices' ) . '</h2>';
		$result = wc_get_orders( self::query( Documents::META, $page ) );
		if ( empty( $result->orders ) ) {
			echo '<p>' . esc_html__( 'No invoices yet. An invoice is created when an order reaches a status you chose in Settings, or from an order’s “Create PDF invoice” action.', 'performant-pdf-invoices' ) . '</p>';
			return;
		}
		$columns = array(
			__( 'Invoice', 'performant-pdf-invoices' ),
			__( 'Order', 'performant-pdf-invoices' ),
			__( 'Issued', 'performant-pdf-invoices' ),
			__( 'Customer', 'performant-pdf-invoices' ),
			__( 'Total', 'performant-pdf-invoices' ),
		);
		self::table( 'perfpdf-status', __( 'Issued invoices', 'performant-pdf-invoices' ), $columns, $result->orders, array( $this, 'row' ) );
		self::pagination( 'paged', $page, (int) $result->max_num_pages, array( 'paged_slips' => $slips_page ), __( 'Issued invoices, pages', 'performant-pdf-invoices' ) );
	}

	/**
	 * The Packing slips list, from each slip's record. A slip has no number or amounts, hence its own columns.
	 *
	 * @param int $page         Its page, from 1.
	 * @param int $invoice_page The invoices' page, kept in its links.
	 */
	public function packing_slips( int $page, int $invoice_page ): void {
		echo '<h2>' . esc_html__( 'Packing slips', 'performant-pdf-invoices' ) . '</h2>';
		$result = wc_get_orders( self::query( PackingSlips::META, max( 1, $page ) ) );
		if ( empty( $result->orders ) ) {
			echo '<p>' . esc_html__( 'No packing slips yet. A packing slip is created when an order reaches a status you chose in Settings.', 'performant-pdf-invoices' ) . '</p>';
			return;
		}
		$columns = array(
			__( 'Order', 'performant-pdf-invoices' ),
			__( 'Created', 'performant-pdf-invoices' ),
			__( 'Customer', 'performant-pdf-invoices' ),
			__( 'Items', 'performant-pdf-invoices' ),
		);
		self::table( 'perfpdf-packing-slips', __( 'Packing slips', 'performant-pdf-invoices' ), $columns, $result->orders, array( $this, 'slip_row' ) );
		self::pagination( 'paged_slips', max( 1, $page ), (int) $result->max_num_pages, array( 'paged' => $invoice_page ), __( 'Packing slips, pages', 'performant-pdf-invoices' ) );
	}

	/**
	 * A native list table: caption, column headings, one row per order.
	 *
	 * @param string                    $name    The table's class.
	 * @param string                    $caption Its caption.
	 * @param string[]                  $columns Column headings.
	 * @param array<int, mixed>         $orders  The orders.
	 * @param callable(\WC_Order): void $row     Prints one row.
	 */
	public static function table( string $name, string $caption, array $columns, array $orders, callable $row ): void {
		self::scroll_start( $caption );
		printf( '<table class="widefat striped %s"><caption class="screen-reader-text">%s</caption><thead><tr>', esc_attr( $name ), esc_html( $caption ) );
		foreach ( $columns as $column ) {
			echo '<th scope="col">' . esc_html( $column ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $orders as $order ) {
			if ( $order instanceof \WC_Order ) {
				$row( $order );
			}
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Opens the box a Status table sits in. Cell content can make a table wider than a phone screen; the box scrolls
	 * instead of pushing the whole page sideways. It is focusable and named, so a keyboard user can scroll it. The rule
	 * is inline because this screen loads no stylesheet of its own.
	 *
	 * @param string $caption The table's caption, which names the box.
	 */
	public static function scroll_start( string $caption ): void {
		printf(
			'<div class="perfpdf-table-scroll" role="region" tabindex="0" aria-label="%s" style="overflow-x:auto">',
			esc_attr( $caption )
		);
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

			// The browser may lack CJK fonts and show boxes, so name the characters by code point too.
			$sample = $row['sample'];
			if ( in_array( $script, array( 'chinese', 'japanese', 'korean' ), true ) ) {
				$points  = array_map(
					static fn( int $point ): string => sprintf( 'U+%04X', $point ),
					array_values( (array) unpack( 'N*', mb_convert_encoding( $sample, 'UTF-32BE', 'UTF-8' ) ) )
				);
				$sample .= ' (' . implode( ' ', $points ) . ')';
			}
			printf(
				'<tr><th scope="row">%s</th><td>%s</td><td>%s</td></tr>',
				esc_html( $label ),
				esc_html( $sample ),
				esc_html( $result )
			);
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Covered means the PDF fonts have these characters; your browser may show some as boxes, which does not affect the PDF. Right-to-left layout and joined Arabic letters are checked in the test PDF.', 'performant-pdf-invoices' ) . '</p>';
	}

	/**
	 * The order query: orders with a record, newest first. HPOS reads the condition from meta_query only;
	 * the posts store rejects meta_query but hands meta_key and meta_compare on to WP_Query.
	 *
	 * @param string $meta    The record's meta key.
	 * @param int    $page    The page, from 1.
	 * @param string $orderby `date` (the order's) or `modified` (its last save).
	 * @return array<string, mixed>
	 */
	public static function query( string $meta, int $page, string $orderby = 'date' ): array {
		$args = array(
			'type'     => 'shop_order',
			'limit'    => self::PER_PAGE,
			'paged'    => $page,
			'paginate' => true,
			'orderby'  => $orderby,
			'order'    => 'DESC',
		);
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin screen, 20 rows a page.
			$args['meta_query'] = array(
				array(
					'key'     => $meta,
					'compare' => 'EXISTS',
				),
			);
			return $args;
		}
		$args['meta_key']     = $meta; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- as above.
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
	 * One invoice's row.
	 *
	 * @param \WC_Order $order The order.
	 */
	public function row( \WC_Order $order ): void {
		$record = Documents::get( $order ) ?? array();
		$data   = is_array( $record['data'] ?? null ) ? $record['data'] : array();

		echo '<tr><td>' . esc_html( (string) ( $record['formatted'] ?? '' ) );
		$refunded = Refunds::label( $order );
		if ( '' !== $refunded ) {
			echo ' <strong class="perfpdf-refunded">' . esc_html( $refunded ) . '</strong>';
		}
		self::changed( $record );
		echo '</td><td>' . self::order_link( $order ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in order_link().
		echo '<td>' . $this->issued( (string) ( $record['date'] ?? '' ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in issued().
		echo '<td>' . esc_html( (string) ( $data['billing']['name'] ?? '' ) ) . '</td>';
		echo '<td>' . esc_html( $this->total( $data ) ) . '</td></tr>';
	}

	/**
	 * One packing slip's row: the order, when the slip was created, the customer it ships to and its line count.
	 *
	 * @param \WC_Order $order The order.
	 */
	public function slip_row( \WC_Order $order ): void {
		$record = PackingSlips::get( $order ) ?? array();
		$data   = is_array( $record['data'] ?? null ) ? $record['data'] : array();
		$name   = (string) ( $data['shipping']['name'] ?? '' );
		$name   = '' !== $name ? $name : (string) ( $data['billing']['name'] ?? '' );

		echo '<tr><td>' . self::order_link( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in order_link().
		self::changed( $record );
		echo '</td><td>' . $this->issued( (string) ( $record['date'] ?? '' ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in issued().
		echo '<td>' . esc_html( $name ) . '</td>';
		echo '<td>' . esc_html( (string) count( (array) ( $data['lines'] ?? array() ) ) ) . '</td></tr>';
	}

	/**
	 * The flag for a record whose hash no longer matches its snapshot.
	 *
	 * @param array<string, mixed> $record The record.
	 */
	private static function changed( array $record ): void {
		if ( ! self::intact( $record ) ) {
			// WordPress's error colour (#d63638), as on its own form errors.
			echo ' <strong class="perfpdf-changed" style="color:#d63638">' . esc_html__( 'Record changed outside the plugin', 'performant-pdf-invoices' ) . '</strong>';
		}
	}

	/**
	 * The order's number, linked to its edit screen.
	 *
	 * @param \WC_Order $order The order.
	 * @return string Escaped markup.
	 */
	public static function order_link( \WC_Order $order ): string {
		return sprintf(
			'<a href="%s">%s</a>',
			esc_url( $order->get_edit_order_url() ),
			/* translators: %s: the order number. */
			esc_html( sprintf( __( '#%s', 'performant-pdf-invoices' ), $order->get_order_number() ) )
		);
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
	 * WordPress's page links, below a table. Each list has its own page parameter; the other list's page is kept.
	 *
	 * @param string             $param   This list's page parameter.
	 * @param int                $current The page shown.
	 * @param int                $total   The number of pages.
	 * @param array<string, int> $keep    The other list's parameter and page.
	 * @param string             $label   The navigation's accessible name.
	 */
	public static function pagination( string $param, int $current, int $total, array $keep, string $label ): void {
		if ( $total < 2 ) {
			return;
		}
		$args  = array_filter(
			$keep,
			static function ( int $page ): bool {
				return $page > 1;
			}
		);
		$links = paginate_links(
			array(
				'base'    => add_query_arg( array_merge( $args, array( $param => '%#%' ) ), SettingsScreen::url( self::TAB ) ),
				'format'  => '',
				'current' => $current,
				'total'   => $total,
			)
		);
		printf(
			'<nav class="tablenav bottom" aria-label="%s"><div class="tablenav-pages">%s</div></nav>',
			esc_attr( $label ),
			wp_kses_post( (string) $links )
		);
	}
}
