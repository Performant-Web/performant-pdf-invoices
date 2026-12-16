<?php
/**
 * Personal-data export: the invoice and packing-slip records join WooCommerce's order export, and the policy text (#44, SPEC §10).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Adds an order's record rows to WooCommerce's per-order export, and suggests the privacy policy text.
 *
 * Every row comes from a record's snapshot, never the live order: the export shows what the issued document holds.
 * Hooked from Plugin::boot() in admin and AJAX requests only, where the export runs (Tools → Export Personal Data).
 */
final class PrivacyExporter {

	public const PLUGIN_NAME = 'Performant PDF Invoices for WooCommerce';

	/**
	 * Add the order's invoice and packing-slip rows to the export. An order without a record adds nothing.
	 *
	 * @param mixed $personal_data The name and value pairs WooCommerce exports for the order.
	 * @param mixed $order         The order.
	 * @return mixed
	 */
	public static function add_to_order( $personal_data, $order ) {
		if ( ! $order instanceof \WC_Order || ! is_array( $personal_data ) ) {
			return $personal_data;
		}
		return array_merge( $personal_data, self::invoice_rows( $order ), self::packing_slip_rows( $order ) );
	}

	/**
	 * Register the policy text for Settings → Privacy's suggested text, once per admin request.
	 */
	public static function suggest_policy(): void {
		wp_add_privacy_policy_content(
			self::PLUGIN_NAME,
			wp_kses_post(
				wpautop(
					__(
						'When an order is invoiced, we keep a copy of the order\'s billing and shipping details with the invoice. Invoices are accounting records and are kept for as long as the law requires, even if you ask us to erase your other data.',
						'performant-pdf-invoices'
					)
				)
			)
		);
	}

	/**
	 * The invoice number, date and the billing and shipping addresses as the invoice holds them.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<int, array{name: string, value: string}>
	 */
	private static function invoice_rows( \WC_Order $order ): array {
		$record = Documents::get( $order );
		if ( null === $record ) {
			return array();
		}
		return self::rows(
			array(
				array( __( 'Invoice number', 'performant-pdf-invoices' ), (string) $record['formatted'] ),
				array( __( 'Invoice date', 'performant-pdf-invoices' ), self::site_date( (string) $record['date'] ) ),
				array( __( 'Billing address on the invoice', 'performant-pdf-invoices' ), self::party( $record['data']['billing'] ?? array() ) ),
				array( __( 'Shipping address on the invoice', 'performant-pdf-invoices' ), self::party( $record['data']['shipping'] ?? array() ) ),
			)
		);
	}

	/**
	 * The packing slip's creation date and the shipping address it was printed with.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<int, array{name: string, value: string}>
	 */
	private static function packing_slip_rows( \WC_Order $order ): array {
		$slip = PackingSlips::get( $order );
		if ( null === $slip ) {
			return array();
		}
		return self::rows(
			array(
				array( __( 'Packing slip created', 'performant-pdf-invoices' ), self::site_date( (string) $slip['date'] ) ),
				array( __( 'Shipping address on the packing slip', 'performant-pdf-invoices' ), self::party( $slip['data']['shipping'] ?? array() ) ),
			)
		);
	}

	/**
	 * Name and value pairs, leaving out the rows with nothing to show.
	 *
	 * @param array<int, array{string, string}> $pairs Label and value, in export order.
	 * @return array<int, array{name: string, value: string}>
	 */
	private static function rows( array $pairs ): array {
		$rows = array();
		foreach ( $pairs as list( $name, $value ) ) {
			if ( '' !== $value ) {
				$rows[] = array(
					'name'  => $name,
					'value' => $value,
				);
			}
		}
		return $rows;
	}

	/**
	 * One party's details from a snapshot block, on one line. The shipping block has no email or phone.
	 *
	 * @param array<string, mixed> $block The billing or shipping block of a snapshot.
	 */
	private static function party( array $block ): string {
		$parts = array_merge(
			array( $block['name'] ?? '', $block['company'] ?? '' ),
			(array) ( $block['address'] ?? array() ),
			array( $block['email'] ?? '', $block['phone'] ?? '' )
		);
		return implode( ', ', array_filter( array_map( 'strval', $parts ), static fn( string $part ): bool => '' !== $part ) );
	}

	/**
	 * A record's ISO date, in the site's date and time format and time zone.
	 *
	 * @param string $iso The date, as stored.
	 */
	private static function site_date( string $iso ): string {
		return (string) wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), ( new \DateTimeImmutable( $iso ) )->getTimestamp() );
	}
}
