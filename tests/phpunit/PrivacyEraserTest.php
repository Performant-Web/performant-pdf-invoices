<?php
/**
 * Personal-data erasure: invoices are retained, packing slips anonymised (#45, SPEC §10).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\PdfInvoices\Admin\StatusScreen;
use Performant\PdfInvoices\DocumentData;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\PackingSlips;
use Performant\PdfInvoices\PrivacyEraser;
use Performant\PdfInvoices\Settings;
use Performant\PdfInvoices\Storage;
use WC_Privacy_Erasers;
use WP_UnitTestCase;

/**
 * Covers src/PrivacyEraser.php. Erasure runs as core runs it: our eraser, then WooCommerce's order eraser (which
 * fires woocommerce_privacy_remove_order_personal_data). Records are written directly from a snapshot, so the
 * suite's transaction rolls every order back; the one kept file is deleted in tear_down().
 */
class PrivacyEraserTest extends WP_UnitTestCase {

	private const EMAIL = 'erika@example.test';

	/**
	 * Files written by the current test.
	 *
	 * @var string[]
	 */
	private array $files = array();

	/**
	 * Orders made by the current test, deleted in tear_down().
	 *
	 * @var int[]
	 */
	private array $order_ids = array();

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed in this test environment.' );
		}
		// Plugin::boot() hooks these only in admin requests, so the suite hooks them the same way the admin does.
		add_filter( 'wp_privacy_personal_data_erasers', array( PrivacyEraser::class, 'register' ), 20 );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( PrivacyEraser::class, 'order_data_removed' ) );
	}

	public function tear_down() {
		remove_filter( 'wp_privacy_personal_data_erasers', array( PrivacyEraser::class, 'register' ), 20 );
		remove_action( 'woocommerce_privacy_remove_order_personal_data', array( PrivacyEraser::class, 'order_data_removed' ) );
		delete_option( 'woocommerce_erasure_request_removes_order_data' );
		// WooCommerce refuses to switch storage while orders are out of sync, so the orders go first.
		foreach ( $this->order_ids as $id ) {
			$order = wc_get_order( $id );
			if ( $order ) {
				$order->delete( true );
			}
		}
		update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		foreach ( $this->files as $file ) {
			wp_delete_file( $file );
		}
		parent::tear_down();
	}

	/**
	 * HPOS on and off.
	 *
	 * @return array<string, array{string}>
	 */
	public function storage_modes(): array {
		return array(
			'HPOS on'  => array( 'yes' ),
			'HPOS off' => array( 'no' ),
		);
	}

	/**
	 * Erasure in both order storage modes.
	 *
	 * @dataProvider storage_modes
	 *
	 * @param string $hpos The custom orders table setting.
	 */
	public function test_with_the_setting_off_nothing_of_ours_changes_or_is_reported( string $hpos ) {
		$this->use_hpos( $hpos );
		$order = $this->order();
		$this->issue( $order, 'INV-0001' );
		PackingSlips::create( $order );
		$invoice = $this->raw_meta( $order, Documents::META );
		$slip    = $this->raw_meta( $order, PackingSlips::META );

		$response = $this->erase();

		$this->assertFalse( $response['items_removed'] );
		$this->assertFalse( $response['items_retained'] );
		$this->assertSame( array(), $response['messages'] );
		$this->assertSame( $invoice, $this->raw_meta( $order, Documents::META ) );
		$this->assertSame( $slip, $this->raw_meta( $order, PackingSlips::META ) );
	}

	/**
	 * Erasure in both order storage modes.
	 *
	 * @dataProvider storage_modes
	 *
	 * @param string $hpos The custom orders table setting.
	 */
	public function test_with_the_setting_on_the_invoice_is_retained_unchanged( string $hpos ) {
		$this->use_hpos( $hpos );
		update_option( 'woocommerce_erasure_request_removes_order_data', 'yes' );
		$order  = $this->order();
		$record = $this->issue( $order, 'INV-0002' );
		$file   = $this->keep_file( $order, $record );
		$meta   = $this->raw_meta( $order, Documents::META );

		$response = $this->erase();

		$this->assertSame( $meta, $this->raw_meta( $order, Documents::META ), 'The invoice record is byte for byte the same.' );
		$after = Documents::get( wc_get_order( $order->get_id() ) );
		$this->assertSame( $record['hash'], $after['hash'] );
		$this->assertTrue( Storage::intact( $after ) );
		$this->assertSame( 'kept PDF bytes', file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertTrue( $response['items_retained'] );
		$this->assertContains( 'Invoice INV-0002 retained: accounting record', $response['messages'] );
		$this->assertSame( 'deleted@site.invalid', wc_get_order( $order->get_id() )->get_billing_email(), 'WooCommerce did erase the order.' );
	}

	/**
	 * Erasure in both order storage modes.
	 *
	 * @dataProvider storage_modes
	 *
	 * @param string $hpos The custom orders table setting.
	 */
	public function test_with_the_setting_on_the_packing_slip_is_anonymised_and_still_intact( string $hpos ) {
		$this->use_hpos( $hpos );
		update_option( 'woocommerce_erasure_request_removes_order_data', 'yes' );
		$order = $this->order();
		$order->set_customer_note( 'Ring Erika twice.' );
		$order->save();
		PackingSlips::create( $order );

		$response = $this->erase();

		$slip = PackingSlips::get( wc_get_order( $order->get_id() ) );
		$json = (string) wp_json_encode( $slip['data'] );
		foreach ( array( 'Erika', 'Mustermann', 'Hauptstra', 'Berlin', '10115', self::EMAIL, '030 123456' ) as $personal ) {
			$this->assertStringNotContainsString( $personal, $json, "The slip still holds {$personal}." );
		}
		$this->assertSame( array(), $slip['data']['shipping']['address'] );
		$this->assertTrue( Storage::intact( $slip ), 'The hash matches the anonymised snapshot.' );
		$this->assertTrue( $response['items_removed'] );
		$this->assertContains( sprintf( 'Removed personal data from the packing slip of order %s.', $order->get_order_number() ), $response['messages'] );
	}

	public function test_the_status_tab_still_lists_the_order_without_the_changed_flag() {
		update_option( 'woocommerce_erasure_request_removes_order_data', 'yes' );
		$order = $this->order();
		$this->issue( $order, 'INV-0003' );
		PackingSlips::create( $order );

		$this->erase();

		ob_start();
		( new StatusScreen() )->render( 1 );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'INV-0003', $html );
		$this->assertStringNotContainsString( 'Record changed outside the plugin', $html );
		$reloaded = wc_get_order( $order->get_id() );
		$this->assertTrue( StatusScreen::intact( Documents::get( $reloaded ) ) );
		$this->assertTrue( StatusScreen::intact( PackingSlips::get( $reloaded ) ) );
	}

	public function test_our_eraser_is_listed_just_before_woocommerces_order_eraser() {
		$keys = array_keys( apply_filters( 'wp_privacy_personal_data_erasers', array() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's list.

		$this->assertSame( array_search( 'woocommerce-customer-orders', $keys, true ) - 1, array_search( PrivacyEraser::ID, $keys, true ) );
	}

	public function test_removing_personal_data_from_the_orders_list_anonymises_the_slip_too() {
		$order = $this->order();
		PackingSlips::create( $order );

		WC_Privacy_Erasers::remove_order_personal_data( $order );

		$slip = PackingSlips::get( wc_get_order( $order->get_id() ) );
		$this->assertStringNotContainsString( 'Erika', (string) wp_json_encode( $slip['data'] ) );
		$this->assertTrue( Storage::intact( $slip ) );
	}

	/**
	 * Run the erasure as core does: our eraser, then WooCommerce's order eraser, for one page.
	 *
	 * @return array<string, mixed> Our eraser's response.
	 */
	private function erase(): array {
		$response = PrivacyEraser::erase( self::EMAIL, 1 );
		WC_Privacy_Erasers::order_data_eraser( self::EMAIL, 1 );
		return $response;
	}

	/**
	 * The order meta as stored in the database, serialised.
	 *
	 * @param \WC_Order $order The order.
	 * @param string    $key   The meta key.
	 */
	private function raw_meta( \WC_Order $order, string $key ): string {
		global $wpdb;
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the stored bytes are the point.
			return (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->prefix}wc_orders_meta WHERE order_id = %d AND meta_key = %s", $order->get_id(), $key ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the stored bytes are the point.
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $order->get_id(), $key ) );
	}

	/**
	 * Switch WooCommerce's order storage.
	 *
	 * @param string $hpos 'yes' for the custom orders table, 'no' for posts.
	 */
	private function use_hpos( string $hpos ): void {
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos );
		$this->assertSame( 'yes' === $hpos, OrderUtil::custom_orders_table_usage_is_enabled() );
	}

	/**
	 * Give an order an invoice record built from its snapshot, as Documents::issue() stores it.
	 *
	 * @param \WC_Order $order  The order.
	 * @param string    $number The formatted invoice number.
	 * @return array<string, mixed> The record.
	 */
	private function issue( \WC_Order $order, string $number ): array {
		$data                       = DocumentData::from_order( $order, DocumentData::INVOICE, Settings::shop() );
		$data['document']['number'] = $number;
		$data['document']['date']   = '2026-12-01T10:00:00+00:00';
		$record                     = array(
			'number'    => 1,
			'formatted' => $number,
			'date'      => '2026-12-01T10:00:00+00:00',
			'status'    => 'issued',
			'data'      => $data,
			'hash'      => hash( 'sha256', (string) wp_json_encode( $data ) ),
		);
		$order->update_meta_data( Documents::META, $record );
		$order->save();
		return $record;
	}

	/**
	 * Put a file where Storage keeps the invoice's PDF.
	 *
	 * @param \WC_Order            $order  The order.
	 * @param array<string, mixed> $record The invoice record.
	 */
	private function keep_file( \WC_Order $order, array $record ): string {
		$file = Storage::invoice_file( $order, $record );
		wp_mkdir_p( dirname( $file ) );
		file_put_contents( $file, 'kept PDF bytes' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->files[] = $file;
		return $file;
	}

	/**
	 * A pending order of a customer, billed to and shipped to Hauptstraße 1, with a phone number.
	 */
	private function order(): \WC_Order {
		$order = wc_create_order( array( 'customer_id' => 1 ) );
		$order->set_billing_first_name( 'Erika' );
		$order->set_billing_last_name( 'Mustermann' );
		$order->set_billing_email( self::EMAIL );
		$order->set_billing_phone( '030 123456' );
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
		$this->order_ids[] = $order->get_id();
		return $order;
	}
}
