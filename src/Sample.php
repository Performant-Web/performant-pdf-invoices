<?php
/**
 * The sample invoice the Status tab's "Print a test PDF" button prints (SPEC F5).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * A version-1 document (the DocumentData shape) from the shop settings and fixed sample data. It takes no number
 * from the sequence, reads no order and writes nothing, so a test print never touches the store's invoices.
 */
final class Sample {

	public const NUMBER = 'TEST';

	public const CUSTOMER = 'Zoë Müller';

	/**
	 * Sample lines: name, unit price, quantity. Latin, Greek and Cyrillic, so the print shows the fonts at work.
	 */
	private const LINES = array(
		array( 'Café crème mug', 12.5, 2 ),
		array( 'Χάρτης Αθήνα', 8.0, 1 ),
		array( 'Открытка Москва', 3.2, 3 ),
	);

	/**
	 * Item meta on the first line, as a variation's attribute prints.
	 */
	private const META = array(
		array(
			'label' => 'Farbe',
			'value' => 'Blau',
		),
	);

	/**
	 * The sample document.
	 *
	 * @return array<string, mixed>
	 */
	public static function document(): array {
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'EUR';
		$now      = gmdate( 'c' );
		$address  = array( 'Hauptstraße 1', '10115 Berlin', 'Deutschland' );
		$lines    = array();
		$subtotal = 0.0;
		foreach ( self::LINES as $i => list( $name, $price, $quantity ) ) {
			$lines[]   = array(
				'name'      => $name,
				'sku'       => 'SAMPLE-' . ( $i + 1 ),
				'meta'      => 0 === $i ? self::META : array(),
				'quantity'  => $quantity,
				'price'     => self::money( $price, $currency ),
				'total'     => self::money( $price * $quantity, $currency ),
				'net'       => self::money( $price * $quantity, $currency ),
				'tax'       => self::money( 0.0, $currency ),
				'tax_rates' => array( '0' ),
			);
			$subtotal += $price * $quantity;
		}
		$total = self::money( $subtotal, $currency )['text'];

		return array(
			'version'     => DocumentData::VERSION,
			'type'        => DocumentData::INVOICE,
			'document'    => array(
				'number'  => self::NUMBER,
				'date'    => $now,
				'facturx' => 'MINIMUM',
			),
			'shop'        => Settings::shop(),
			'order'       => array(
				'id'             => 0,
				'number'         => self::NUMBER,
				'date'           => $now,
				'status'         => 'processing',
				'currency'       => $currency,
				'payment_method' => __( 'Sample payment', 'performant-pdf-invoices' ),
				'customer_note'  => '',
			),
			'billing'     => array(
				'name'    => self::CUSTOMER,
				'company' => '',
				'address' => $address,
				'email'   => 'zoe@example.com',
				'phone'   => '',
			),
			'shipping'    => array(
				'name'    => self::CUSTOMER,
				'company' => '',
				'address' => $address,
				'method'  => __( 'Sample shipping', 'performant-pdf-invoices' ),
			),
			'lines'       => $lines,
			'totals'      => array(
				array(
					'key'   => 'cart_subtotal',
					'label' => __( 'Subtotal:', 'performant-pdf-invoices' ),
					'value' => $total,
				),
				array(
					'key'   => 'order_total',
					'label' => __( 'Total:', 'performant-pdf-invoices' ),
					'value' => $total,
				),
			),
			'locale'      => get_locale(),
			'rtl'         => self::site_is_rtl(),
			// The sample is untaxed: one zero-rate row, so the keys a template reads are all present.
			'amounts'     => array(
				'subtotal' => self::money( $subtotal, $currency ),
				'discount' => self::money( 0.0, $currency ),
				'shipping' => self::money( 0.0, $currency ),
				'fees'     => self::money( 0.0, $currency ),
				'tax'      => self::money( 0.0, $currency ),
				'total'    => self::money( $subtotal, $currency ),
			),
			'tax_summary' => array(
				array(
					'label' => __( 'Sample tax', 'performant-pdf-invoices' ),
					'rate'  => '0',
					'base'  => self::money( $subtotal, $currency ),
					'tax'   => self::money( 0.0, $currency ),
				),
			),
		);
	}

	/**
	 * A money value as DocumentData builds it: the decimal string and WooCommerce's text for the currency.
	 *
	 * @param float  $amount   The amount.
	 * @param string $currency Currency code.
	 * @return array{amount: string, text: string}
	 */
	private static function money( float $amount, string $currency ): array {
		if ( ! function_exists( 'wc_price' ) ) {
			$text = number_format( $amount, 2 ) . ' ' . $currency;
			return array(
				'amount' => number_format( $amount, 2, '.', '' ),
				'text'   => $text,
			);
		}
		return array(
			'amount' => (string) wc_format_decimal( $amount, wc_get_price_decimals() ),
			'text'   => trim( html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $currency ) ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ),
		);
	}

	/**
	 * Whether the site's language (not the current user's) is written right to left, as on a real invoice.
	 */
	private static function site_is_rtl(): bool {
		$switched = switch_to_locale( get_locale() );
		$rtl      = is_rtl();
		if ( $switched ) {
			restore_previous_locale();
		}
		return $rtl;
	}
}
