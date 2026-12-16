<?php
/**
 * Personal-data erasure: invoices are retained as accounting records, packing slips are anonymised (#45, SPEC §10).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Follows WooCommerce's order eraser: it acts only on the orders WooCommerce removes personal data from (the
 * "Remove personal data from orders on request" setting and its `woocommerce_privacy_erase_order_personal_data`
 * filter), so the store makes one choice for both.
 *
 * An invoice's record, snapshot and PDF are never touched (SPEC §5.1); the eraser reports them as retained. A
 * packing slip's snapshot loses its personal fields and its hash is recomputed, so it still reads as intact.
 * Hooked from Plugin::boot() in admin and AJAX requests only, where Tools → Erase Personal Data runs.
 */
final class PrivacyEraser {

	public const ID = 'performant-pdf-invoices';

	/**
	 * WooCommerce's order eraser, which this one runs just before.
	 */
	private const WOOCOMMERCE_ORDERS = 'woocommerce-customer-orders';

	/**
	 * Orders per page, as WooCommerce's order eraser pages them.
	 */
	private const PER_PAGE = 10;

	/**
	 * On wp_privacy_personal_data_erasers (after WooCommerce registers its own): list this eraser just before
	 * WooCommerce's order eraser, which blanks the billing email and the customer, after which this one could no
	 * longer find the orders. Erasers run in the list's order.
	 *
	 * @param mixed $erasers The registered erasers.
	 * @return mixed
	 */
	public static function register( $erasers ) {
		if ( ! is_array( $erasers ) ) {
			return $erasers;
		}
		$ours     = array(
			self::ID => array(
				'eraser_friendly_name' => PrivacyExporter::PLUGIN_NAME,
				'callback'             => array( self::class, 'erase' ),
			),
		);
		$position = array_search( self::WOOCOMMERCE_ORDERS, array_keys( $erasers ), true );
		if ( false === $position ) {
			return array_merge( $erasers, $ours );
		}
		return array_merge( array_slice( $erasers, 0, $position, true ), $ours, array_slice( $erasers, $position, null, true ) );
	}

	/**
	 * Erase one page of an email's orders, in WordPress's eraser protocol.
	 *
	 * @param mixed $email The email address.
	 * @param mixed $page  The page, from 1.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( $email, $page = 1 ): array {
		$response = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
		$orders   = self::orders( (string) $email, max( 1, (int) $page ) );
		$enabled  = 'yes' === get_option( 'woocommerce_erasure_request_removes_order_data', 'no' );
		foreach ( $orders as $order ) {
			// WooCommerce's own filter, applied as its order eraser applies it, so both erasers decide alike.
			if ( ! apply_filters( 'woocommerce_privacy_erase_order_personal_data', $enabled, $order ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				continue;
			}
			$invoice = Documents::get( $order );
			if ( null !== $invoice ) {
				/* translators: %s: the invoice number. */
				$response['messages'][]     = sprintf( __( 'Invoice %s retained: accounting record', 'performant-pdf-invoices' ), (string) $invoice['formatted'] );
				$response['items_retained'] = true;
			}
			if ( self::anonymise_packing_slip( $order ) ) {
				/* translators: %s: the order number. */
				$response['messages'][]    = sprintf( __( 'Removed personal data from the packing slip of order %s.', 'performant-pdf-invoices' ), $order->get_order_number() );
				$response['items_removed'] = true;
			}
		}
		$response['done'] = count( $orders ) < self::PER_PAGE;
		return $response;
	}

	/**
	 * On woocommerce_privacy_remove_order_personal_data: WooCommerce has just removed the order's personal data (an
	 * erasure request, or "Remove personal data" on the orders list), so the packing slip loses its own.
	 *
	 * @param mixed $order The order.
	 */
	public static function order_data_removed( $order ): void {
		if ( $order instanceof \WC_Order ) {
			self::anonymise_packing_slip( $order );
		}
	}

	/**
	 * Replace the slip snapshot's personal fields and recompute its hash. Running it again changes nothing.
	 *
	 * @param \WC_Order $order The order.
	 * @return bool Whether the order has a packing slip, now without personal data.
	 */
	private static function anonymise_packing_slip( \WC_Order $order ): bool {
		$slip = PackingSlips::get( $order );
		if ( null === $slip ) {
			return false;
		}
		$data = self::anonymised( $slip['data'] );
		$json = wp_json_encode( $data );
		if ( $data === $slip['data'] || false === $json ) {
			return true;
		}
		$slip['data'] = $data;
		$slip['hash'] = hash( 'sha256', $json );
		$order->update_meta_data( PackingSlips::META, $slip );
		$order->save();
		return true;
	}

	/**
	 * The snapshot with the customer's name, company, address, email, phone and order note anonymised.
	 *
	 * @param mixed $data A packing slip snapshot.
	 * @return mixed
	 */
	private static function anonymised( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		$fields = array(
			'billing'  => array( 'name', 'company', 'address', 'email', 'phone' ),
			'shipping' => array( 'name', 'company', 'address' ),
			'order'    => array( 'customer_note' ),
		);
		foreach ( $fields as $block => $keys ) {
			foreach ( $keys as $key ) {
				if ( isset( $data[ $block ][ $key ] ) ) {
					$data[ $block ][ $key ] = self::anonymised_value( $key, $data[ $block ][ $key ] );
				}
			}
		}
		return $data;
	}

	/**
	 * One field's anonymised value. Empty fields stay empty, so a slip with no shipping address shows none.
	 *
	 * @param string $key   The field.
	 * @param mixed  $value Its value.
	 * @return mixed
	 */
	private static function anonymised_value( string $key, $value ) {
		if ( 'address' === $key ) {
			return array();
		}
		if ( '' === $value || ! is_string( $value ) ) {
			return $value;
		}
		$types = array(
			'email'         => 'email',
			'phone'         => 'phone',
			'customer_note' => 'longtext',
		);
		return wp_privacy_anonymize_data( $types[ $key ] ?? 'text', $value );
	}

	/**
	 * One page of the email's orders, found as WooCommerce's order eraser finds them: by billing email or customer.
	 *
	 * @param string $email The email address.
	 * @param int    $page  The page.
	 * @return \WC_Order[]
	 */
	private static function orders( string $email, int $page ): array {
		$customers = array( $email );
		$user      = get_user_by( 'email', $email );
		if ( $user instanceof \WP_User ) {
			$customers[] = (int) $user->ID;
		}
		$orders = array();
		foreach ( (array) wc_get_orders(
			array(
				'limit'    => self::PER_PAGE,
				'page'     => $page,
				'customer' => $customers,
			)
		) as $order ) {
			if ( $order instanceof \WC_Order ) {
				$orders[] = $order;
			}
		}
		return $orders;
	}
}
