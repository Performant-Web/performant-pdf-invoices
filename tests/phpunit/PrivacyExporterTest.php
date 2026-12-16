<?php
/**
 * Personal-data export: invoice and packing-slip records join WooCommerce's order export (#44, SPEC §10).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\DocumentData;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\PackingSlips;
use Performant\PdfInvoices\PrivacyExporter;
use Performant\PdfInvoices\Settings;
use WC_Privacy_Exporters;
use WP_Privacy_Policy_Content;
use WP_UnitTestCase;

/**
 * Covers src/PrivacyExporter.php. Nothing here issues an invoice through Documents::issue(), so the suite's
 * transaction rolls every order back; the records are written directly from a snapshot instead.
 */
class PrivacyExporterTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed in this test environment.' );
		}
		// Plugin::boot() hooks this only in admin requests, so the suite hooks it the same way the admin does.
		add_filter( 'woocommerce_privacy_export_order_personal_data', array( PrivacyExporter::class, 'add_to_order' ), 10, 2 );
	}

	public function tear_down() {
		remove_filter( 'woocommerce_privacy_export_order_personal_data', array( PrivacyExporter::class, 'add_to_order' ), 10 );
		parent::tear_down();
	}

	public function test_each_invoiced_order_exports_its_invoice_rows_from_the_snapshot() {
		$email    = 'erika@example.test';
		$first    = $this->order( $email );
		$second   = $this->order( $email );
		$unissued = $this->order( $email );
		$this->issue( $first, 'INV-0001' );
		$this->issue( $second, 'INV-0002' );

		// The live billing name changes after issue: the export must still show the name on the invoice.
		$first->set_billing_first_name( 'Changed' );
		$first->save();

		$rows = $this->export( $email );

		$this->assertSame( 'INV-0001', $rows[ $this->item( $first ) ]['Invoice number'] );
		$this->assertSame( 'INV-0002', $rows[ $this->item( $second ) ]['Invoice number'] );
		$this->assertStringContainsString( 'Erika Mustermann', $rows[ $this->item( $first ) ]['Billing address on the invoice'] );
		$this->assertStringNotContainsString( 'Changed', $rows[ $this->item( $first ) ]['Billing address on the invoice'] );
		$this->assertStringContainsString( 'Hauptstraße 1', $rows[ $this->item( $first ) ]['Shipping address on the invoice'] );
		$this->assertNotEmpty( $rows[ $this->item( $first ) ]['Invoice date'] );
		$this->assertArrayNotHasKey( 'Invoice number', $rows[ $this->item( $unissued ) ], 'An order without a record adds nothing of ours.' );
	}

	public function test_an_order_with_a_packing_slip_adds_its_two_rows() {
		$email = 'erika@example.test';
		$order = $this->order( $email );
		PackingSlips::create( $order );

		$rows = $this->export( $email );

		$ours = $rows[ $this->item( $order ) ];
		$this->assertArrayHasKey( 'Packing slip created', $ours );
		$this->assertStringContainsString( 'Hauptstraße 1', $ours['Shipping address on the packing slip'] );
		$this->assertArrayNotHasKey( 'Invoice number', $ours );
	}

	public function test_an_email_with_no_orders_exports_nothing_of_ours() {
		$result = WC_Privacy_Exporters::order_data_exporter( 'nobody@example.test', 1 );

		$this->assertSame( array(), $result['data'] );
	}

	public function test_a_guest_order_matched_by_billing_email_is_included_with_its_rows() {
		$email = 'guest@example.test';
		$guest = $this->order( $email, 0 );
		$this->issue( $guest, 'INV-0007' );

		$rows = $this->export( $email );

		$this->assertSame( 'INV-0007', $rows[ $this->item( $guest ) ]['Invoice number'] );
	}

	public function test_the_policy_text_is_suggested_under_the_plugin_name() {
		set_current_screen( 'dashboard' );

		// Core stores suggested text only once admin_init has fired. Firing it would run core's own admin_init work,
		// which calls WordPress.org, so the test records the action as fired and calls our callback directly.
		global $wp_actions;
		$fired = $wp_actions['admin_init'] ?? 0;
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- core's own record of fired actions; restored below.
		$wp_actions['admin_init'] = $fired + 1;
		PrivacyExporter::suggest_policy();
		$wp_actions['admin_init'] = $fired;
		// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited

		// Core returns the suggestions as a nested array; the encoded text holds the plugin's section and its wording.
		$text = (string) wp_json_encode( WP_Privacy_Policy_Content::get_suggested_policy_text() );
		$this->assertStringContainsString( PrivacyExporter::PLUGIN_NAME, $text );
		$this->assertStringContainsString(
			'When an order is invoiced, we keep a copy of the order\'s billing and shipping details with the invoice. Invoices are accounting records and are kept for as long as the law requires, even if you ask us to erase your other data.',
			$text
		);
	}

	/**
	 * Run WooCommerce's order exporter for an email and key each order's rows by name.
	 *
	 * @param string $email The email address.
	 * @return array<string, array<string, string>> Name => value rows, by WooCommerce's item ID.
	 */
	private function export( string $email ): array {
		$result  = WC_Privacy_Exporters::order_data_exporter( $email, 1 );
		$by_item = array();
		foreach ( $result['data'] as $item ) {
			$by_item[ $item['item_id'] ] = array_column( $item['data'], 'value', 'name' );
		}
		return $by_item;
	}

	/**
	 * WooCommerce's export item ID for an order.
	 *
	 * @param \WC_Order $order The order.
	 */
	private function item( \WC_Order $order ): string {
		return 'order-' . $order->get_id();
	}

	/**
	 * Give an order an invoice record built from its snapshot, as Documents::issue() would store it.
	 *
	 * @param \WC_Order $order  The order.
	 * @param string    $number The formatted invoice number.
	 */
	private function issue( \WC_Order $order, string $number ): void {
		$data                       = DocumentData::from_order( $order, DocumentData::INVOICE, Settings::shop() );
		$data['document']['number'] = $number;
		$order->update_meta_data(
			Documents::META,
			array(
				'number'    => 1,
				'formatted' => $number,
				'date'      => '2026-12-01T10:00:00+00:00',
				'status'    => 'issued',
				'data'      => $data,
				'hash'      => hash( 'sha256', $number ),
			)
		);
		$order->save();
	}

	/**
	 * A pending order billed to an email, shipped to Hauptstraße 1.
	 *
	 * @param string $email       The billing email.
	 * @param int    $customer_id The customer, or 0 for a guest.
	 */
	private function order( string $email, int $customer_id = 1 ): \WC_Order {
		$order = wc_create_order( array( 'customer_id' => $customer_id ) );
		$order->set_billing_first_name( 'Erika' );
		$order->set_billing_last_name( 'Mustermann' );
		$order->set_billing_email( $email );
		$order->set_billing_address_1( 'Hauptstraße 1' );
		$order->set_billing_city( 'Berlin' );
		$order->set_billing_postcode( '10115' );
		$order->set_billing_country( 'DE' );
		$order->set_shipping_first_name( 'Erika' );
		$order->set_shipping_last_name( 'Mustermann' );
		$order->set_shipping_address_1( 'Hauptstraße 1' );
		$order->set_shipping_city( 'Berlin' );
		$order->set_shipping_postcode( '10115' );
		$order->set_shipping_country( 'DE' );
		$order->save();
		return $order;
	}
}
