<?php
/**
 * DocumentData: the snapshot of an order that a document is built from (#3).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\PdfInvoices\DocumentData;
use Performant\PdfInvoices\Settings;
use Performant\PdfInvoices\TaxSummary;
use WP_UnitTestCase;

/**
 * Covers DocumentData::from_order().
 */
class DocumentDataTest extends WP_UnitTestCase {

	private const SHOP = array(
		'name'        => 'Acme GmbH',
		'address'     => array( 'Hafenstr. 9', '20457 Hamburg' ),
		'country'     => 'DE',
		'tax_id'      => 'DE123456789',
		'logo'        => 0,
		'accent'      => '#1a73e8',
		'footer'      => 'Thank you for your order.',
		'tax_display' => 'excl',
	);

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed in this test environment.' );
		}
		// No automatic invoice (Automation): issuing commits, and this test's orders live only in its transaction.
		update_option( Settings::OPTION, array( 'invoice_statuses' => array() ) );
		// A German store: EUR after the amount, comma decimals, VAT on.
		update_option( 'woocommerce_default_country', 'DE' );
		update_option( 'woocommerce_currency', 'EUR' );
		update_option( 'woocommerce_currency_pos', 'right_space' );
		update_option( 'woocommerce_price_decimal_sep', ',' );
		update_option( 'woocommerce_price_thousand_sep', '.' );
		update_option( 'woocommerce_price_num_decimals', '2' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_total_display', 'itemized' );
		\WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'DE',
				'tax_rate'          => '19.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => '',
			)
		);
	}

	public function test_an_invoice_holds_everything_the_document_prints() {
		$order = $this->full_order();
		$fee   = current( $order->get_fees() );

		$expected = array(
			'version'     => 1,
			'type'        => 'invoice',
			'document'    => array(
				'number'  => '',
				'date'    => '',
				'facturx' => 'MINIMUM',
			),
			'shop'        => array(
				'name'    => 'Acme GmbH',
				'address' => array( 'Hafenstr. 9', '20457 Hamburg' ),
				'country' => 'DE',
				'tax_id'  => 'DE123456789',
				'logo'    => 0,
				'accent'  => '#1a73e8',
				'footer'  => 'Thank you for your order.',
			),
			'order'       => array(
				'id'             => $order->get_id(),
				'number'         => (string) $order->get_id(),
				'date'           => '2026-12-01T10:00:00+00:00',
				'status'         => 'processing',
				'currency'       => 'EUR',
				'payment_method' => 'Direct bank transfer',
				'customer_note'  => 'Leave it at the door.',
			),
			'billing'     => array(
				'name'    => 'Erika Mustermann',
				'company' => 'Beispiel AG',
				'address' => array( 'Hauptstr. 1', '10115 Berlin' ),
				'email'   => 'erika@example.com',
				'phone'   => '+49 30 123456',
			),
			'shipping'    => array(
				'name'    => 'Erika Mustermann',
				'company' => '',
				'address' => array( 'Gartenweg 2', '10117 Berlin' ),
				'method'  => 'Flat rate',
			),
			'lines'       => array(
				array(
					'name'      => 'Mug',
					'sku'       => 'MUG-1',
					'meta'      => array(),
					'quantity'  => 2,
					'price'     => $this->money( '10.00', "10,00\u{a0}€" ),
					'total'     => $this->money( '20.00', "20,00\u{a0}€" ),
					'net'       => $this->money( '20.00', "20,00\u{a0}€" ),
					'tax'       => $this->money( '3.80', "3,80\u{a0}€" ),
					'tax_rates' => array( '19' ),
				),
				array(
					'name'      => 'T-shirt',
					'sku'       => 'TS-L',
					'meta'      => array(
						array(
							'label' => 'Size',
							'value' => 'Large',
						),
					),
					'quantity'  => 1,
					'price'     => $this->money( '15.00', "15,00\u{a0}€" ),
					'total'     => $this->money( '15.00', "15,00\u{a0}€" ),
					'net'       => $this->money( '15.00', "15,00\u{a0}€" ),
					'tax'       => $this->money( '2.85', "2,85\u{a0}€" ),
					'tax_rates' => array( '19' ),
				),
			),
			'totals'      => array(
				$this->row( 'cart_subtotal', 'Subtotal:', "35,00\u{a0}€" ),
				$this->row( 'discount', 'Discount:', "-5,00\u{a0}€" ),
				$this->row( 'shipping', 'Shipping:', "5,00\u{a0}€\u{a0}via Flat rate" ),
				$this->row( 'fee_' . $fee->get_id(), 'Gift wrap:', "2,00\u{a0}€" ),
				$this->row( 'de-vat-1', 'VAT:', "7,03\u{a0}€" ),
				$this->row( 'payment_method', 'Payment method:', 'Direct bank transfer' ),
				$this->row( 'order_total', 'Total:', "44,03\u{a0}€" ),
			),
			'locale'      => 'en_US',
			'rtl'         => false,
			'amounts'     => array(
				'subtotal' => $this->money( '35.00', "35,00\u{a0}€" ),
				'discount' => $this->money( '5.00', "5,00\u{a0}€" ),
				'shipping' => $this->money( '5.00', "5,00\u{a0}€" ),
				'fees'     => $this->money( '2.00', "2,00\u{a0}€" ),
				'tax'      => $this->money( '7.03', "7,03\u{a0}€" ),
				'total'    => $this->money( '44.03', "44,03\u{a0}€" ),
			),
			'tax_summary' => array(
				array(
					'label' => 'VAT',
					'rate'  => '19',
					'base'  => $this->money( '37.00', "37,00\u{a0}€" ),
					'tax'   => $this->money( '7.03', "7,03\u{a0}€" ),
				),
			),
		);

		$this->assertSame( $expected, DocumentData::from_order( $order, 'invoice', self::SHOP ) );
	}

	public function test_euro_after_the_amount_with_a_comma_decimal() {
		$data = DocumentData::from_order( $this->full_order(), 'invoice', self::SHOP );
		$this->assertSame( "12,50\u{a0}€", $this->line_price( '12.50', 'EUR' ) );
		$this->assertSame( "10,00\u{a0}€", $data['lines'][0]['price']['text'] );
	}

	public function test_yen_has_no_decimals() {
		update_option( 'woocommerce_price_num_decimals', '0' );
		update_option( 'woocommerce_price_decimal_sep', '.' );
		update_option( 'woocommerce_price_thousand_sep', ',' );
		update_option( 'woocommerce_currency_pos', 'left' );

		$this->assertSame( '¥1,250', $this->line_price( '1250', 'JPY' ) );
	}

	public function test_billing_address_follows_the_billing_countrys_format() {
		$order = $this->full_order();
		$order->set_billing_address_1( '1 Main St' );
		$order->set_billing_city( 'San Francisco' );
		$order->set_billing_state( 'CA' );
		$order->set_billing_postcode( '94103' );
		$order->set_billing_country( 'US' );

		$data = DocumentData::from_order( $order, 'invoice', self::SHOP );

		$this->assertSame( array( '1 Main St', 'San Francisco, CA 94103', 'United States (US)' ), $data['billing']['address'] );
	}

	public function test_an_order_without_a_shipping_address_has_empty_shipping_values() {
		$order = $this->full_order();
		$order->set_shipping_address( array_fill_keys( array_keys( $order->get_address( 'shipping' ) ), '' ) );

		$data = DocumentData::from_order( $order, 'invoice', self::SHOP );

		$this->assertSame( '', $data['shipping']['name'] );
		$this->assertSame( '', $data['shipping']['company'] );
		$this->assertSame( array(), $data['shipping']['address'] );
	}

	public function test_the_shops_country_is_in_an_invoice_and_a_packing_slip() {
		$order = $this->full_order();
		$this->assertSame( 'DE', DocumentData::from_order( $order, 'invoice', self::SHOP )['shop']['country'] );
		$this->assertSame( 'DE', DocumentData::from_order( $order, 'packing-slip', self::SHOP )['shop']['country'] );
		$this->assertSame( '', DocumentData::from_order( $order, 'invoice', array() )['shop']['country'] );
	}

	public function test_a_packing_slip_has_no_amounts_anywhere() {
		$data = DocumentData::from_order( $this->full_order(), 'packing-slip', self::SHOP );

		$this->assertSame( 'packing-slip', $data['type'] );
		$this->assertSame( array(), $data['totals'] );
		$this->assertSame( array( 'name', 'sku', 'meta', 'quantity' ), array_keys( $data['lines'][0] ) );
		array_walk_recursive(
			$data,
			function ( $value, $key ) {
				$this->assertNotContains( $key, array( 'price', 'total', 'amount' ), 'An amount key in a packing slip.' );
				$this->assertStringNotContainsString( '€', (string) $value, 'An amount in a packing slip.' );
			}
		);
	}

	public function test_a_packing_slip_has_no_tax_keys() {
		$data = DocumentData::from_order( $this->full_order(), 'packing-slip', self::SHOP );

		$this->assertArrayNotHasKey( 'tax_summary', $data );
		$this->assertArrayNotHasKey( 'amounts', $data );
		$this->assertSame( array( 'name', 'sku', 'meta', 'quantity' ), array_keys( $data['lines'][0] ) );
	}

	/**
	 * A tax summary that throws is left out and logged once, and the rest of the snapshot is unchanged.
	 */
	public function test_a_failing_tax_summary_is_logged_and_issuing_goes_on() {
		// A filter, not a logger object: wc_get_logger() would keep that object for the rest of the run.
		$lines = array();
		add_filter(
			'woocommerce_logger_log_message',
			static function ( $message, $level, $context, $handler ) use ( &$lines ) {
				// The filter runs once per log handler: count what each handler was given.
				$lines[ spl_object_id( $handler ) ][] = ( $context['source'] ?? '' ) . ': ' . $message;
				return null;
			},
			10,
			4
		);
		TaxSummary::$fail_with = new \RuntimeException( 'boom' );
		$order                 = $this->full_order();
		try {
			$data = DocumentData::from_order( $order, 'invoice', self::SHOP );
		} finally {
			TaxSummary::$fail_with = null;
		}

		$this->assertArrayNotHasKey( 'tax_summary', $data );
		$this->assertArrayHasKey( 'amounts', $data );
		$this->assertSame( array( 'performant-pdf-invoices: Order ' . $order->get_id() . ': tax summary not built: boom' ), current( $lines ) );
		$this->assertSame( array( current( $lines ) ), array_values( array_unique( $lines, SORT_REGULAR ) ) );
	}

	public function test_the_snapshot_survives_a_json_round_trip() {
		$data = DocumentData::from_order( $this->full_order(), 'invoice', self::SHOP );
		$this->assertSame( $data, json_decode( (string) wp_json_encode( $data ), true ) );
	}

	public function test_the_filter_return_value_is_what_from_order_returns() {
		$order = $this->full_order();
		$seen  = array();
		add_filter(
			'perfpdf_document_data',
			static function ( $data, $filtered_order, $type ) use ( &$seen ) {
				$seen = array( $data['version'], $filtered_order->get_id(), $type );
				return array( 'replaced' => true );
			},
			10,
			3
		);

		$this->assertSame( array( 'replaced' => true ), DocumentData::from_order( $order, 'packing-slip', self::SHOP ) );
		$this->assertSame( array( 1, $order->get_id(), 'packing-slip' ), $seen );
	}

	public function test_an_unknown_type_is_refused() {
		$this->expectException( \InvalidArgumentException::class );
		DocumentData::from_order( $this->full_order(), 'receipt', self::SHOP );
	}

	public function test_reads_no_post_meta_and_no_options() {
		$source = (string) file_get_contents( PERFPDF_DIR . '/src/DocumentData.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringNotContainsString( 'get_post_meta', $source );
		$this->assertStringNotContainsString( 'get_option', $source );
	}

	public function test_works_on_an_hpos_only_order() {
		$this->assertTrue( OrderUtil::custom_orders_table_usage_is_enabled(), 'The test suite runs WooCommerce with HPOS on.' );
		$this->assertFalse( OrderUtil::is_custom_order_tables_in_sync(), 'HPOS without the posts sync.' );

		$order = $this->full_order();
		$this->assertSame( array(), get_post_meta( $order->get_id() ), 'The order lives only in the HPOS tables.' );

		$data = DocumentData::from_order( wc_get_order( $order->get_id() ), 'invoice', self::SHOP );
		$this->assertSame( 'Erika Mustermann', $data['billing']['name'] );
		$this->assertCount( 2, $data['lines'] );
	}

	/**
	 * A processing order with a simple product, a variation, a coupon, a fee, shipping and VAT.
	 */
	private function full_order(): \WC_Order {
		$mug = new \WC_Product_Simple();
		$mug->set_props(
			array(
				'name'          => 'Mug',
				'sku'           => 'MUG-1',
				'regular_price' => '10',
			)
		);
		$mug->save();

		$size = new \WC_Product_Attribute();
		$size->set_name( 'Size' );
		$size->set_options( array( 'Small', 'Large' ) );
		$size->set_visible( true );
		$size->set_variation( true );
		$shirt = new \WC_Product_Variable();
		$shirt->set_name( 'T-shirt' );
		$shirt->set_attributes( array( $size ) );
		$shirt->save();
		$large = new \WC_Product_Variation();
		$large->set_props(
			array(
				'parent_id'     => $shirt->get_id(),
				'attributes'    => array( 'size' => 'Large' ),
				'sku'           => 'TS-L',
				'regular_price' => '15',
			)
		);
		$large->save();

		$coupon = new \WC_Coupon();
		$coupon->set_props(
			array(
				'code'          => 'save5',
				'discount_type' => 'fixed_cart',
				'amount'        => '5',
			)
		);
		$coupon->save();

		$order   = new \WC_Order();
		$address = array(
			'first_name' => 'Erika',
			'last_name'  => 'Mustermann',
			'address_1'  => 'Hauptstr. 1',
			'city'       => 'Berlin',
			'postcode'   => '10115',
			'country'    => 'DE',
		);
		$order->set_billing_address( $address + array( 'company' => 'Beispiel AG', 'email' => 'erika@example.com', 'phone' => '+49 30 123456' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$order->set_shipping_address( array_merge( $address, array( 'address_1' => 'Gartenweg 2', 'postcode' => '10117' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$order->set_currency( 'EUR' );
		$order->set_payment_method( 'bacs' );
		$order->set_payment_method_title( 'Direct bank transfer' );
		$order->set_customer_note( 'Leave it at the door.' );
		$order->set_date_created( '2026-12-01T10:00:00+00:00' );
		$order->add_product( $mug, 2 );
		$order->add_product( $large, 1, array( 'name' => 'T-shirt' ) );

		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_props(
			array(
				'method_title' => 'Flat rate',
				'method_id'    => 'flat_rate',
				'total'        => '5',
			)
		);
		$order->add_item( $shipping );
		$fee = new \WC_Order_Item_Fee();
		$fee->set_props(
			array(
				'name'       => 'Gift wrap',
				'amount'     => '2',
				'total'      => '2',
				'tax_status' => 'taxable',
			)
		);
		$order->add_item( $fee );

		$order->calculate_totals();
		$order->apply_coupon( 'save5' );
		$order->set_status( 'processing' );
		$order->save();
		// The processing email adds this filter at priority 5 and WooCommerce removes it at 10, so it stays on.
		remove_all_filters( 'woocommerce_formatted_address_force_country_display' );
		return $order;
	}

	/**
	 * The text of a one-item line at $price in $currency.
	 *
	 * @param string $price    Unit price.
	 * @param string $currency Currency code.
	 */
	private function line_price( string $price, string $currency ): string {
		$product = new \WC_Product_Simple();
		$product->set_props(
			array(
				'name'          => 'Thing',
				'regular_price' => $price,
			)
		);
		$product->save();
		$order = new \WC_Order();
		$order->set_currency( $currency );
		$order->add_product( $product, 1 );
		$order->calculate_totals( false );
		$order->save();

		return DocumentData::from_order( $order, 'invoice', self::SHOP )['lines'][0]['price']['text'];
	}

	/**
	 * A money value as the snapshot holds it.
	 *
	 * @param string $amount Decimal string.
	 * @param string $text   Formatted text.
	 * @return array{amount: string, text: string}
	 */
	private function money( string $amount, string $text ): array {
		return array(
			'amount' => $amount,
			'text'   => $text,
		);
	}

	/**
	 * A totals row as the snapshot holds it.
	 *
	 * @param string $key   WooCommerce's row key.
	 * @param string $label Label.
	 * @param string $value Plain-text value.
	 * @return array{key: string, label: string, value: string}
	 */
	private function row( string $key, string $label, string $value ): array {
		return array(
			'key'   => $key,
			'label' => $label,
			'value' => $value,
		);
	}
}
