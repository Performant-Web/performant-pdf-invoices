<?php
/**
 * The orders list's bulk actions: one PDF of the selected orders' invoices or packing slips (SPEC F4, §8).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Admin;

use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\PackingSlips;
use Performant\PdfInvoices\Pdf;
use Performant\PdfInvoices\PdfFailed;
use Performant\PdfInvoices\Storage;
use Performant\PdfInvoices\Template;

/**
 * Adds "PDF invoices" and "PDF packing slips" to the orders list, HPOS and legacy: each order's record, on its own
 * page, in the list's order (Must never 1). Registering loads no PDF code and no query (SPEC §8).
 */
final class BulkActions {

	public const INVOICES      = 'perfpdf_bulk_invoices';
	public const PACKING_SLIPS = 'perfpdf_bulk_packing_slips';

	/** Orders per PDF; larger runs are Pro (decided on #25). */
	public const LIMIT = 50;

	/** The user meta holding the notice for the next orders list. */
	public const NOTICE = 'perfpdf_bulk_notice';

	/** The orders list screens: HPOS, then legacy. */
	private const SCREENS = array( 'woocommerce_page_wc-orders', 'edit-shop_order' );

	/** Hook both orders lists and the notice. */
	public function register(): void {
		foreach ( self::SCREENS as $screen ) {
			add_filter( 'bulk_actions-' . $screen, array( $this, 'add' ) );
			add_filter( 'handle_bulk_actions-' . $screen, array( $this, 'handle' ), 10, 3 );
		}
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * Add the two actions.
	 *
	 * @param mixed $actions Bulk actions, `key => label`.
	 * @return mixed
	 */
	public function add( $actions ) {
		if ( ! is_array( $actions ) ) {
			return $actions;
		}
		$actions[ self::INVOICES ]      = __( 'PDF invoices', 'performant-pdf-invoices' );
		$actions[ self::PACKING_SLIPS ] = __( 'PDF packing slips', 'performant-pdf-invoices' );
		return $actions;
	}

	/**
	 * Serve the PDF and stop, or go back to the list with a notice. Other actions pass through untouched.
	 *
	 * @param mixed $redirect The list's URL.
	 * @param mixed $action   The action applied.
	 * @param mixed $ids      The selected order IDs.
	 * @return mixed
	 */
	public function handle( $redirect, $action, $ids ) {
		if ( ! in_array( $action, array( self::INVOICES, self::PACKING_SLIPS ), true ) ) {
			return $redirect;
		}
		$response = self::response( (string) $action, array_map( 'absint', (array) $ids ) );
		if ( 403 === $response['status'] ) {
			wp_die( esc_html( $response['body'] ), '', array( 'response' => 403 ) );
		}
		if ( 200 !== $response['status'] ) {
			return $redirect;
		}
		status_header( 200 );
		foreach ( $response['headers'] as $name => $value ) {
			header( $name . ': ' . $value );
		}
		echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the PDF's bytes, served as application/pdf.
		exit;
	}

	/**
	 * What the action answers, unsent: 200 with the PDF, 403, or 303 back to the list with its notice.
	 *
	 * @param string $action self::INVOICES or self::PACKING_SLIPS.
	 * @param int[]  $ids    The selected order IDs, in the list's order.
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	public static function response( string $action, array $ids ): array {
		if ( ! current_user_can( 'edit_shop_orders' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's shop staff capability.
			return array(
				'status'  => 403,
				'headers' => array(),
				'body'    => __( 'You are not allowed to print these documents.', 'performant-pdf-invoices' ),
			);
		}
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( count( $ids ) > self::LIMIT ) {
			return self::back( __( 'Select up to 50 orders at a time.', 'performant-pdf-invoices' ) );
		}

		$invoices = self::INVOICES === $action;
		$found    = self::collect( $invoices, $ids );
		if ( isset( $found['answer'] ) ) {
			return $found['answer'];
		}
		if ( array() === $found['docs'] ) {
			return self::back(
				$invoices
					? __( 'None of the selected orders has an invoice yet.', 'performant-pdf-invoices' )
					: __( 'None of the selected orders has a packing slip yet.', 'performant-pdf-invoices' )
			);
		}

		try {
			$pdf = Pdf::render( self::combine( $found['docs'] ), Storage::paper( $found['docs'][0] ) );
		} catch ( PdfFailed $e ) {
			return self::failed( null, $e->getMessage() );
		}

		self::save_notice( self::skipped_notice( $found['skipped'] ) );
		return self::pdf_answer( ( $invoices ? 'invoices-' : 'packing-slips-' ) . gmdate( 'Y-m-d' ) . '.pdf', $pdf );
	}

	/**
	 * On admin_notices: the notice a bulk action left, once, on the orders list.
	 */
	public function notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || ! in_array( $screen->id, self::SCREENS, true ) ) {
			return;
		}
		$user    = get_current_user_id();
		$message = $user > 0 ? get_user_meta( $user, self::NOTICE, true ) : '';
		if ( ! is_string( $message ) || '' === $message ) {
			return;
		}
		delete_user_meta( $user, self::NOTICE );
		echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * One HTML document of every body, each on its own page in its language and direction.
	 *
	 * @param array<int, array<string, mixed>> $docs The snapshots.
	 */
	public static function combine( array $docs ): string {
		$head  = '';
		$parts = array();
		foreach ( $docs as $i => $data ) {
			$html = Template::html( $data );
			if ( ! preg_match( '/^(.*?<body[^>]*>)(.*)<\/body>/is', $html, $m ) ) {
				$m = array( '', '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>', $html );
			}
			$head    = 0 === $i ? $m[1] : $head;
			$lang    = preg_match( '/<html[^>]*\slang="([^"]*)"/i', $m[1], $l ) ? $l[1] : '';
			$style   = 0 === $i ? '' : ' style="page-break-before: always;"';
			$dir     = empty( $data['rtl'] ) ? 'ltr' : 'rtl';
			$parts[] = '<div lang="' . esc_attr( $lang ) . '" dir="' . $dir . '"' . $style . '>' . $m[2] . '</div>';
		}
		return $head . implode( "\n", $parts ) . '</body></html>';
	}

	/**
	 * Each order's document in list order; `skipped` names orders with no invoice. A failure gives an `answer`.
	 *
	 * @param bool  $invoices Invoices, else packing slips.
	 * @param int[] $ids      Order IDs.
	 * @return array{docs: array<int, array<string, mixed>>, skipped: string[]}|array{answer: array{status: int, headers: array<string, string>, body: string}}
	 */
	private static function collect( bool $invoices, array $ids ): array {
		$docs    = array();
		$skipped = array();
		foreach ( self::orders( $ids ) as $order ) {
			$record = $invoices ? Documents::get( $order ) : PackingSlips::create( $order );
			if ( is_array( $record ) && Storage::intact( $record ) ) {
				$docs[] = $record['data'];
			} elseif ( $invoices && null === $record ) {
				$skipped[] = '#' . $order->get_order_number();
			} else {
				$cause = is_wp_error( $record ) ? $record->get_error_message() : __( 'a record no longer matches its hash.', 'performant-pdf-invoices' );
				return array( 'answer' => self::failed( $order, $cause ) );
			}
		}
		return array(
			'docs'    => $docs,
			'skipped' => $skipped,
		);
	}

	/**
	 * The 200 answer that serves the PDF.
	 *
	 * @param string $name File name.
	 * @param string $pdf  The bytes.
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	private static function pdf_answer( string $name, string $pdf ): array {
		return array(
			'status'  => 200,
			'headers' => array(
				'Content-Type'           => 'application/pdf',
				'Content-Disposition'    => 'inline; filename="' . $name . '"',
				'X-Content-Type-Options' => 'nosniff',
				'Cache-Control'          => 'private, no-store',
			),
			'body'    => $pdf,
		);
	}

	/**
	 * The selected orders, loaded in one batch, in the list's order.
	 *
	 * @param int[] $ids Order IDs.
	 * @return \WC_Order[]
	 */
	private static function orders( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		$found = array();
		$query = array(
			'post__in' => $ids,
			'type'     => 'shop_order',
			'limit'    => self::LIMIT,
			'status'   => 'any',
		);
		foreach ( (array) wc_get_orders( $query ) as $order ) {
			if ( $order instanceof \WC_Order ) {
				$found[ $order->get_id() ] = $order;
			}
		}
		return array_values( array_filter( array_map( fn( $id ) => $found[ $id ] ?? null, $ids ) ) );
	}

	/**
	 * The notice naming the orders skipped for having no invoice, or ''.
	 *
	 * @param string[] $skipped Order numbers, as `#123`.
	 */
	private static function skipped_notice( array $skipped ): string {
		if ( array() === $skipped ) {
			return '';
		}
		return sprintf(
			/* translators: 1: how many orders, 2: their numbers, as "#123, #124". */
			_n( '%1$d order was skipped because it has no invoice yet: %2$s', '%1$d orders were skipped because they have no invoice yet: %2$s', count( $skipped ), 'performant-pdf-invoices' ),
			count( $skipped ),
			implode( ', ', $skipped )
		);
	}

	/**
	 * Log a failure as Storage does, and go back to the list saying why.
	 *
	 * @param \WC_Order|null $order The order it failed on, if one.
	 * @param string         $cause What went wrong.
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	private static function failed( ?\WC_Order $order, string $cause ): array {
		$where = null === $order ? '' : ' (order ' . $order->get_id() . ')';
		wc_get_logger()->error( "Could not print the bulk PDF$where: $cause", array( 'source' => Storage::DIR ) );
		/* translators: %s: what went wrong. */
		return self::back( sprintf( __( 'The PDF could not be made: %s', 'performant-pdf-invoices' ), $cause ) );
	}

	/**
	 * Back to the list, with the notice saved for it.
	 *
	 * @param string $message The notice.
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	private static function back( string $message ): array {
		self::save_notice( $message );
		return array(
			'status'  => 303,
			'headers' => array(),
			'body'    => $message,
		);
	}

	/**
	 * Save, or with '' clear, the current user's notice for the next orders list.
	 *
	 * @param string $message The notice.
	 */
	private static function save_notice( string $message ): void {
		$user = get_current_user_id();
		if ( '' === $message ) {
			delete_user_meta( $user, self::NOTICE );
			return;
		}
		update_user_meta( $user, self::NOTICE, $message );
	}
}
