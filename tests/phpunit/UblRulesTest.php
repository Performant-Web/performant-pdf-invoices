<?php
/**
 * UblRules: the checks a built UBL invoice must pass (#216; F10).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Einvoice\UblInvoice;
use Performant\PdfInvoices\Einvoice\UblRules;
use WP_UnitTestCase;

/**
 * Builds XML from a hand-made record (no WooCommerce needed) and breaks it one way at a time.
 */
class UblRulesTest extends WP_UnitTestCase {

	/**
	 * A small valid record: two lines, 10% tax, shipping.
	 *
	 * @return array<string, mixed>
	 */
	public static function record(): array {
		return array(
			'formatted' => 'INV-1',
			'data'      => array(
				'document'    => array( 'date' => '2026-01-02T03:04:05+00:00' ),
				'shop'        => array(
					'name'    => 'Shop',
					'address' => array( '1 St' ),
					'tax_id'  => '',
				),
				'order'       => array(
					'number'   => '7',
					'currency' => 'EUR',
				),
				'billing'     => array(
					'name'    => 'Ada',
					'company' => '',
					'address' => array( '2 St' ),
				),
				'lines'       => array(
					self::line( 'A', 2, '20.00' ),
					self::line( 'B', 1, '10.00' ),
				),
				'amounts'     => self::amounts( '30.00', '5.00', '3.00', '38.00' ),
				'tax_summary' => array( self::tax_row( '30.00', '3.00' ) ),
			),
		);
	}

	/**
	 * A money value.
	 *
	 * @param string $amount Decimal string.
	 * @return array{amount: string, text: string}
	 */
	public static function money( string $amount ): array {
		return array(
			'amount' => $amount,
			'text'   => $amount,
		);
	}

	/**
	 * A snapshot line with 10% tax.
	 *
	 * @param string $name     Name.
	 * @param int    $quantity Quantity.
	 * @param string $net      Net amount.
	 * @return array<string, mixed>
	 */
	public static function line( string $name, int $quantity, string $net ): array {
		return array(
			'name'      => $name,
			'sku'       => 'SKU-' . $name,
			'quantity'  => $quantity,
			'net'       => self::money( $net ),
			'tax_rates' => array( '10' ),
		);
	}

	/**
	 * The snapshot's amounts, without discount or fees.
	 *
	 * @param string $subtotal Subtotal.
	 * @param string $shipping Shipping.
	 * @param string $tax      Tax.
	 * @param string $total    Total.
	 * @return array<string, array{amount: string, text: string}>
	 */
	public static function amounts( string $subtotal, string $shipping, string $tax, string $total ): array {
		return array(
			'subtotal' => self::money( $subtotal ),
			'discount' => self::money( '0.00' ),
			'shipping' => self::money( $shipping ),
			'fees'     => self::money( '0.00' ),
			'tax'      => self::money( $tax ),
			'total'    => self::money( $total ),
		);
	}

	/**
	 * A 10% tax summary row.
	 *
	 * @param string $base Taxable amount.
	 * @param string $tax  Tax.
	 * @return array<string, mixed>
	 */
	public static function tax_row( string $base, string $tax ): array {
		return array(
			'label' => 'VAT',
			'rate'  => '10',
			'base'  => self::money( $base ),
			'tax'   => self::money( $tax ),
		);
	}

	public function test_a_built_invoice_passes() {
		$this->assertSame( array(), UblRules::check( UblInvoice::xml( self::record() ) ) );
	}

	public function test_a_missing_payable_amount_is_named() {
		$xml = preg_replace( '#<cbc:PayableAmount.*?</cbc:PayableAmount>#s', '', UblInvoice::xml( self::record() ) );

		$failures = UblRules::check( (string) $xml );

		$this->assertCount( 1, array_filter( $failures, static fn( $f ) => str_contains( $f, 'PayableAmount is missing' ) ), implode( "\n", $failures ) );
	}

	public function test_a_changed_line_amount_fails_the_line_sum() {
		$xml = preg_replace( '#(<cac:InvoiceLine>.*?<cbc:LineExtensionAmount currencyID="EUR">)20\.00#s', '${1}25.00', UblInvoice::xml( self::record() ), 1 );

		$failures = UblRules::check( (string) $xml );

		$this->assertNotEmpty( array_filter( $failures, static fn( $f ) => str_contains( $f, 'LineExtensionAmount equals the sum of the invoice lines' ) ), implode( "\n", $failures ) );
	}

	public function test_a_second_currency_is_named() {
		$xml = preg_replace( '#(<cbc:PriceAmount currencyID=")EUR#', '${1}USD', UblInvoice::xml( self::record() ), 1 );

		$failures = UblRules::check( (string) $xml );

		$this->assertSame( array( 'currency: amounts use EUR and also USD.' ), $failures );
	}

	public function test_a_tax_total_that_is_not_the_sum_of_its_rows_fails() {
		$xml = preg_replace( '#(<cac:TaxTotal>\s*<cbc:TaxAmount currencyID="EUR">)3\.00#', '${1}4.00', UblInvoice::xml( self::record() ), 1 );

		$failures = UblRules::check( (string) $xml );

		$this->assertNotEmpty( array_filter( $failures, static fn( $f ) => str_contains( $f, 'TaxTotal TaxAmount equals the sum' ) ), implode( "\n", $failures ) );
	}

	public function test_text_that_is_not_xml_fails() {
		$this->assertSame( array( 'well-formed: the XML cannot be read.' ), UblRules::check( 'nope' ) );
	}
}
