<?php
/**
 * TaxSummary: the issue-time tax rows (F9).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Settings;
use Performant\PdfInvoices\TaxSummary;
use WP_UnitTestCase;

/**
 * Covers TaxSummary::from_order().
 */
class TaxSummaryTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed in this test environment.' );
		}
		// No automatic invoice (Automation): issuing commits, and this test's orders live only in its transaction.
		update_option( Settings::OPTION, array( 'invoice_statuses' => array() ) );
		// Rates from another test's transaction can linger in WooCommerce's cache.
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		\WC_Cache_Helper::invalidate_cache_group( 'taxes' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_default_country', 'CA:ON' );
		update_option( 'woocommerce_price_num_decimals', '2' );
	}

	public function test_one_rate_one_row() {
		$this->rate( 'HST', '13', 'standard' );
		$order = $this->order( array( array( '10', 2, '' ) ) );

		$rows = TaxSummary::from_order( $order );

		$this->assertCount( 1, $rows );
		$this->assertSame( 'HST', $rows[0]['label'] );
		$this->assertSame( '13', $rows[0]['rate'] );
		$this->assertSame( '20.00', $rows[0]['base']['amount'] );
		$this->assertSame( '2.60', $rows[0]['tax']['amount'] );
	}

	public function test_two_rates_sorted_and_summing_to_the_order_tax() {
		$this->rate( 'HST', '13', 'standard' );
		$this->rate( 'GST', '5', 'reduced-rate' );
		$order = $this->order( array( array( '10', 1, '' ), array( '20', 1, 'reduced-rate' ) ) );

		$rows = TaxSummary::from_order( $order );

		$this->assertSame( array( '5', '13' ), array_column( $rows, 'rate' ) );
		$this->assertSame( '20.00', $rows[0]['base']['amount'] );
		$this->assertSame( '10.00', $rows[1]['base']['amount'] );
		$this->assertEqualsWithDelta( (float) $order->get_total_tax(), array_sum( array_map( static fn( $r ) => (float) $r['tax']['amount'], $rows ) ), 0.001 );
	}

	public function test_a_tax_free_order_has_no_rows() {
		$this->assertSame( array(), TaxSummary::from_order( $this->order( array( array( '10', 1, '' ) ) ) ) );
	}

	public function test_rounding_keeps_the_row_equal_to_the_order_tax() {
		$this->rate( 'Odd', '7.5', 'standard' );
		$order = $this->order( array( array( '3.33', 3, '' ) ) );

		$rows = TaxSummary::from_order( $order );

		$this->assertSame( '7.5', $rows[0]['rate'] );
		$this->assertSame( wc_format_decimal( $order->get_total_tax(), 2 ), $rows[0]['tax']['amount'] );
	}

	public function test_a_refund_changes_nothing() {
		$this->rate( 'HST', '13', 'standard' );
		$order = $this->order( array( array( '10', 2, '' ) ) );
		$order->set_status( 'processing' );
		$order->save();
		$before = TaxSummary::from_order( $order );

		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => '5.00',
				'line_items' => array(),
			)
		);

		$this->assertSame( $before, TaxSummary::from_order( $order ) );
	}

	public function test_taxed_shipping_counts_in_base_and_tax() {
		$this->rate( 'HST', '13', 'standard', true );
		$order = $this->order( array( array( '10', 1, '' ) ), '5' );

		$rows = TaxSummary::from_order( $order );

		$this->assertSame( '15.00', $rows[0]['base']['amount'] );
		$this->assertSame( '1.95', $rows[0]['tax']['amount'] );
	}

	/**
	 * Add a CA:ON rate.
	 *
	 * @param string $name     Label.
	 * @param string $percent  Rate.
	 * @param string $tax_class    Tax class slug.
	 * @param bool   $shipping Whether it applies to shipping.
	 */
	private function rate( string $name, string $percent, string $tax_class, bool $shipping = false ): void {
		if ( 'standard' !== $tax_class ) {
			\WC_Tax::create_tax_class( $tax_class );
		}
		\WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'CA',
				'tax_rate_state'    => 'ON',
				'tax_rate'          => $percent,
				'tax_rate_name'     => $name,
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => $shipping ? 1 : 0,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => 'standard' === $tax_class ? '' : $tax_class,
			)
		);
	}

	/**
	 * A saved order with taxes calculated.
	 *
	 * @param array<int, array{0: string, 1: int, 2: string}> $items    Price, quantity and tax class.
	 * @param string                                          $shipping Shipping cost, '' for none.
	 */
	private function order( array $items, string $shipping = '' ): \WC_Order {
		$order = new \WC_Order();
		$order->set_currency( 'CAD' );
		$address = array(
			'country' => 'CA',
			'state'   => 'ON',
		);
		$order->set_billing_address( $address );
		$order->set_shipping_address( $address );
		foreach ( $items as $spec ) {
			$product = new \WC_Product_Simple();
			$product->set_props(
				array(
					'name'          => 'Item',
					'regular_price' => $spec[0],
					'tax_class'     => 'standard' === $spec[2] ? '' : $spec[2],
				)
			);
			$product->save();
			$order->add_product( $product, $spec[1] );
		}
		if ( '' !== $shipping ) {
			$line = new \WC_Order_Item_Shipping();
			$line->set_props(
				array(
					'method_title' => 'Flat rate',
					'method_id'    => 'flat_rate',
					'total'        => $shipping,
				)
			);
			$order->add_item( $line );
		}
		$order->calculate_totals();
		$order->save();
		return $order;
	}
}
