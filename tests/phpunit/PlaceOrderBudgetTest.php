<?php
/**
 * The place-order request's budget for packing slips (#24; SPEC §8): when checkout moves an order to Processing, our
 * work in that request is at most one read of perfpdf_settings and one order-meta write, and no PDF code.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Automation;
use Performant\PdfInvoices\PackingSlips;
use Performant\PdfInvoices\Plugin;
use WP_UnitTestCase;

/**
 * Places an order the way WooCommerce's checkout does (cart, WC_Checkout::create_order(), then the gateway's
 * payment_complete()) and counts the queries that touch our option and our meta. CI's budget step measures page
 * loads only, so this is the check for the checkout request.
 */
class PlaceOrderBudgetTest extends WP_UnitTestCase {

	/**
	 * Every query run while the order was placed.
	 *
	 * @var array<int, string>
	 */
	private array $queries = array();

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed in this test environment.' );
		}
		wp_set_current_user( 0 );
		// Automatic invoices (Automation) commit the suite's transaction when they issue; this test is not about them.
		remove_action( 'woocommerce_order_status_changed', array( Automation::class, 'status_changed' ), 10 );
		remove_filter( 'woocommerce_email_attachments', array( Automation::class, 'attach' ), 10 );
		wc_load_cart();
		WC()->cart->empty_cart();
	}

	public function tear_down() {
		remove_filter( 'query', array( $this, 'record' ) );
		WC()->cart->empty_cart();
		parent::tear_down();
	}

	/**
	 * Remember a query and let it run.
	 *
	 * @param string $query The SQL.
	 */
	public function record( $query ) {
		$this->queries[] = (string) $query;
		return $query;
	}

	public function test_placing_an_order_costs_one_settings_read_one_meta_write_and_no_pdf_code() {
		$this->assertNotFalse( has_action( 'woocommerce_order_status_changed', array( PackingSlips::class, 'status_changed' ) ) );
		$product = new \WC_Product_Simple();
		$product->set_name( 'Notebook' );
		$product->set_sku( 'NB-BUDGET' );
		$product->set_regular_price( '12.50' );
		$product->save();
		WC()->cart->add_to_cart( $product->get_id(), 2 );
		WC()->cart->calculate_totals();

		// As on a site where the option was saved and the request starts with an empty object cache.
		update_option( Plugin::SETTINGS_OPTION, array( 'packing_slip_statuses' => array( 'processing' ) ), false );
		wp_cache_delete( Plugin::SETTINGS_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$files     = get_included_files();
		$templates = did_filter( 'perfpdf_template_path' );

		add_filter( 'query', array( $this, 'record' ) );
		$order_id = WC()->checkout()->create_order( $this->posted() );
		$this->assertIsInt( $order_id, 'WooCommerce could not create the order.' );
		$order = wc_get_order( $order_id );
		$this->assertInstanceOf( \WC_Order::class, $order );
		$this->assertCount( 1, $order->get_items(), 'The cart item did not reach the order.' );
		// The status a paid order that still has to be shipped gets; the test site may complete orders on payment.
		add_filter( 'woocommerce_payment_complete_order_status', static fn() => 'processing' );
		$order->payment_complete( 'TXN-1' );
		remove_filter( 'query', array( $this, 'record' ) );

		$this->assertSame( 'processing', $order->get_status() );
		$this->assertIsArray( PackingSlips::get( wc_get_order( $order_id ) ), 'The order got no packing slip.' );

		$reads = $this->matching( '/^\s*SELECT\b.*perfpdf_settings/is' );
		$this->assertCount( 1, $reads, "Settings reads:\n" . implode( "\n", $reads ) );

		$writes = $this->matching( '/^\s*(INSERT|UPDATE|REPLACE|DELETE)\b.*_perfpdf_/is' );
		$this->assertCount( 1, $writes, "Meta writes:\n" . implode( "\n", $writes ) );

		$loaded = array_filter( array_diff( get_included_files(), $files ), static fn( $file ) => str_contains( $file, '/vendor-prefixed/' ) );
		$this->assertSame( array(), array_values( $loaded ), 'PDF libraries were loaded.' );
		$this->assertSame( $templates, did_filter( 'perfpdf_template_path' ), 'A template was rendered.' );
	}

	/**
	 * The recorded queries that match a pattern.
	 *
	 * @param string $pattern The regular expression.
	 * @return array<int, string>
	 */
	private function matching( string $pattern ): array {
		return array_values( array_filter( $this->queries, static fn( $query ) => 1 === preg_match( $pattern, $query ) ) );
	}

	/**
	 * The checkout form, as WC_Checkout::get_posted_data() would give it.
	 *
	 * @return array<string, mixed>
	 */
	private function posted(): array {
		$address = array(
			'first_name' => 'Erika',
			'last_name'  => 'Mustermann',
			'address_1'  => 'Hauptstraße 1',
			'city'       => 'Berlin',
			'postcode'   => '10115',
			'country'    => 'DE',
		);
		$posted  = array(
			'payment_method'            => 'cod',
			'billing_email'             => 'erika@example.com',
			'ship_to_different_address' => false,
		);
		foreach ( $address as $key => $value ) {
			$posted[ 'billing_' . $key ]  = $value;
			$posted[ 'shipping_' . $key ] = $value;
		}
		return $posted;
	}
}
