<?php
/**
 * Packing slips: created on the configured statuses, printed on demand from their snapshot (#24; SPEC F1, decision 4).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Automation;
use Performant\PdfInvoices\Admin\OrderActions;
use Performant\PdfInvoices\Admin\OrderBox;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Download;
use Performant\PdfInvoices\PackingSlips;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use WP_UnitTestCase;

/**
 * Covers PackingSlips, its order actions, its line in the order box, the download route for it, and the emails.
 *
 * Nothing here issues an invoice, so the suite's transaction rolls every order back.
 */
class PackingSlipsTest extends WP_UnitTestCase {

	/**
	 * Users by role: administrator, shop_manager, customer.
	 *
	 * @var array<string, int>
	 */
	private static array $users = array();

	/**
	 * Make the users once, and the sequence table, so the test can see it does not move.
	 *
	 * @param \WP_UnitTest_Factory $factory The factory.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		Sequence::install();
		foreach ( array( 'administrator', 'shop_manager', 'customer' ) as $role ) {
			self::$users[ $role ] = $factory->user->create( array( 'role' => $role ) );
		}
	}

	public static function tear_down_after_class() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		parent::tear_down_after_class();
	}

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed in this test environment.' );
		}
		wp_set_current_user( 0 );
		// Automatic invoices (Automation) commit the suite's transaction when they issue; this test is not about them.
		remove_action( 'woocommerce_order_status_changed', array( Automation::class, 'status_changed' ), 10 );
		remove_filter( 'woocommerce_email_attachments', array( Automation::class, 'attach' ), 10 );
	}

	public function test_an_order_moving_to_processing_gets_a_packing_slip_with_no_number() {
		$sequences = $this->sequence_rows();
		$order     = $this->order();

		$order->set_status( 'processing' );
		$order->save();

		$slip = PackingSlips::get( $this->fresh( $order ) );
		$this->assertIsArray( $slip );
		$this->assertSame( array( 'date', 'data', 'hash' ), array_keys( $slip ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', $slip['date'] );
		$this->assertSame( 'packing-slip', $slip['data']['type'] );
		$this->assertSame( '', $slip['data']['document']['number'] );
		$this->assertSame( hash( 'sha256', (string) wp_json_encode( $slip['data'] ) ), $slip['hash'] );
		$this->assertNull( Documents::get( $this->fresh( $order ) ) );
		$this->assertSame( $sequences, $this->sequence_rows(), 'The invoice sequence did not move.' );
	}

	public function test_a_second_status_change_does_not_replace_it() {
		$order = $this->order();
		$order->set_status( 'processing' );
		$order->save();
		$first = PackingSlips::get( $this->fresh( $order ) );

		$order = $this->fresh( $order );
		$order->set_billing_first_name( 'Erika-Maria' );
		$order->set_status( 'on-hold' );
		$order->save();
		$order = $this->fresh( $order );
		$order->set_status( 'processing' );
		$order->save();

		$this->assertSame( $first, PackingSlips::get( $this->fresh( $order ) ) );
	}

	public function test_only_the_configured_statuses_create_it() {
		update_option( Settings::OPTION, array( 'packing_slip_statuses' => array( 'completed' ) ) );
		$order = $this->order();

		$order->set_status( 'processing' );
		$order->save();
		$this->assertNull( PackingSlips::get( $this->fresh( $order ) ) );

		$order = $this->fresh( $order );
		$order->set_status( 'completed' );
		$order->save();
		$this->assertIsArray( PackingSlips::get( $this->fresh( $order ) ) );
	}

	public function test_creating_it_loads_no_pdf_code() {
		$files = get_included_files();
		$order = $this->order();
		$order->set_status( 'processing' );
		$order->save();

		$this->assertIsArray( PackingSlips::get( $this->fresh( $order ) ) );
		$loaded = array_filter( array_diff( get_included_files(), $files ), static fn( $file ) => str_contains( $file, '/vendor-prefixed/' ) );
		$this->assertSame( array(), array_values( $loaded ) );
	}

	public function test_the_printed_slip_has_products_skus_and_quantities_in_line_order_and_no_amounts() {
		$order = $this->order();
		$this->assertIsArray( PackingSlips::create( $order ) );

		$text = $this->text( PackingSlips::pdf( $this->fresh( $order ) ) );

		$this->assertMatchesRegularExpression( '/Product SKU Quantity\s+Notebook NB-001 2\s+Pencil PC-002 5\s/', $text );
		foreach ( array( '12.50', '25.00', '1.20', '6.00', '31.00', 'Total', 'Price' ) as $amount ) {
			$this->assertStringNotContainsString( $amount, $text );
		}
	}

	public function test_after_an_order_edit_it_prints_its_snapshot_until_updated() {
		$order = $this->order();
		PackingSlips::create( $order );
		$order = $this->fresh( $order );
		foreach ( $order->get_items() as $item ) {
			$item->set_quantity( 7 );
			$item->save();
		}
		$order->save();

		$this->assertMatchesRegularExpression( '/Notebook NB-001 2\s+Pencil PC-002 5\s/', $this->text( PackingSlips::pdf( $this->fresh( $order ) ) ) );

		wp_set_current_user( self::$users['shop_manager'] );
		( new OrderActions() )->update_packing_slip( $this->fresh( $order ) );

		$this->assertMatchesRegularExpression( '/Notebook NB-001 7\s+Pencil PC-002 7\s/', $this->text( PackingSlips::pdf( $this->fresh( $order ) ) ) );
		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
		$this->assertSame( 'Packing slip updated.', $notes[0]->content );
	}

	public function test_the_order_actions_offer_create_then_update() {
		$order   = $this->order();
		$actions = new OrderActions();

		$offered = $actions->add( array(), $order );
		$this->assertSame( 'Create packing slip', $offered['perfpdf_create_packing_slip'] );
		$this->assertArrayNotHasKey( 'perfpdf_update_packing_slip', $offered );

		$actions->create_packing_slip( $order );
		$order = $this->fresh( $order );
		$this->assertIsArray( PackingSlips::get( $order ) );
		$this->assertSame( 'Packing slip created.', wc_get_order_notes( array( 'order_id' => $order->get_id() ) )[0]->content );

		$offered = $actions->add( array(), $order );
		$this->assertSame( 'Update packing slip', $offered['perfpdf_update_packing_slip'] );
		$this->assertArrayNotHasKey( 'perfpdf_create_packing_slip', $offered );
	}

	public function test_no_woocommerce_email_carries_a_packing_slip() {
		$order = $this->order();
		$order->set_status( 'processing' );
		$order->save();
		$order = $this->fresh( $order );
		$this->assertIsArray( PackingSlips::get( $order ) );

		foreach ( WC()->mailer()->get_emails() as $email ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's filter, applied as its emails apply it.
			$attachments = apply_filters( 'woocommerce_email_attachments', array(), $email->id, $order, $email );
			$this->assertSame( array(), $attachments, $email->id );
		}
	}

	/**
	 * Who asks for the packing slip, and what they get.
	 *
	 * @return array<string, array{string, int}>
	 */
	public static function askers(): array {
		return array(
			'administrator'         => array( 'administrator', 200 ),
			'shop manager'          => array( 'shop_manager', 200 ),
			'the order\'s customer' => array( 'customer', 403 ),
		);
	}

	/**
	 * Staff get the slip; the customer, even their own order's, gets 403.
	 *
	 * @dataProvider askers
	 * @param string $who    The user, by key in self::$users.
	 * @param int    $status The expected status.
	 */
	public function test_the_route_gives_the_slip_to_staff_only( string $who, int $status ) {
		$order = $this->order();
		PackingSlips::create( $order );
		$order = $this->fresh( $order );
		wp_set_current_user( self::$users[ $who ] );

		$response = $this->ask( $order );

		$this->assertSame( $status, $response['status'] );
		if ( 200 === $status ) {
			$this->assertSame( 'application/pdf', $response['headers']['Content-Type'] );
			$this->assertSame( 'inline; filename="packing-slip-' . $order->get_order_number() . '.pdf"', $response['headers']['Content-Disposition'] );
			$this->assertStringStartsWith( '%PDF-', $response['body'] );
		} else {
			$this->assertSame( 'You are not allowed to download this document.', $response['body'] );
		}
	}

	public function test_the_route_says_when_there_is_no_packing_slip() {
		$order = $this->order();
		wp_set_current_user( self::$users['administrator'] );

		$response = $this->ask( $order );

		$this->assertSame( 404, $response['status'] );
		$this->assertSame( 'This order has no packing slip yet.', $response['body'] );
	}

	public function test_a_changed_record_is_not_printed() {
		$order = $this->order();
		$slip  = PackingSlips::create( $order );

		$slip['data']['shipping']['name'] = 'Mallory';
		$order->update_meta_data( PackingSlips::META, $slip );
		$order->save();

		$this->assertWPError( PackingSlips::pdf( $this->fresh( $order ) ) );
	}

	public function test_the_order_box_shows_the_packing_slip_or_says_there_is_none() {
		$order = $this->order();
		wp_set_current_user( self::$users['administrator'] );
		$this->assertStringContainsString( '<p>No packing slip yet.</p>', $this->capture( fn() => ( new OrderBox() )->render( $order ) ) );

		$slip  = PackingSlips::create( $order );
		$order = $this->fresh( $order );
		$html  = $this->capture( fn() => ( new OrderBox() )->render( $order ) );

		$date = wp_date( (string) get_option( 'date_format' ), (int) strtotime( $slip['date'] ) );
		$this->assertStringContainsString( 'Packing slip, ' . $date, $html );
		$this->assertStringContainsString( 'Download packing slip (PDF)', $html );
		$this->assertStringContainsString( esc_url( Download::url( $order, 'packing-slip' ) ), $html );
	}

	/**
	 * Ask the route for the order's packing slip with the current user's signed URL.
	 *
	 * @param \WC_Order $order The order.
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	private function ask( \WC_Order $order ): array {
		return Download::response( $order->get_id(), 'packing-slip', wp_create_nonce( 'perfpdf_download_' . $order->get_id() . '_packing-slip' ) );
	}

	/**
	 * The PDF's text in reading order, or skip without pdftotext.
	 *
	 * @param mixed $pdf The PDF's bytes.
	 */
	private function text( $pdf ): string {
		$this->assertIsString( $pdf );
		$text = PdfText::extract( $pdf );
		if ( null === $text ) {
			$this->markTestSkipped( 'pdftotext is not installed.' );
		}
		return (string) preg_replace( '/[ \t]+/', ' ', $text );
	}

	/**
	 * What a callback prints.
	 *
	 * @param callable $callback The callback.
	 */
	private function capture( callable $callback ): string {
		ob_start();
		$callback();
		return (string) ob_get_clean();
	}

	/**
	 * The rows in the sequence table.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function sequence_rows(): array {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT * FROM ' . Sequence::table(), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * The order as read back from the database.
	 *
	 * @param \WC_Order $order The order.
	 */
	private function fresh( \WC_Order $order ): \WC_Order {
		wp_cache_flush();
		$fresh = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $fresh );
		return $fresh;
	}

	/**
	 * A pending order for two notebooks (NB-001) and five pencils (PC-002), in that order.
	 */
	private function order(): \WC_Order {
		$order = wc_create_order( array( 'customer_id' => self::$users['customer'] ) );
		$order->set_address(
			array(
				'first_name' => 'Erika',
				'last_name'  => 'Mustermann',
				'address_1'  => 'Hauptstraße 1',
				'city'       => 'Berlin',
				'postcode'   => '10115',
				'country'    => 'DE',
			),
			'shipping'
		);
		foreach ( array( array( 'Notebook', 'NB-001', 12.5, 2 ), array( 'Pencil', 'PC-002', 1.2, 5 ) ) as list( $name, $sku, $price, $quantity ) ) {
			$product = new \WC_Product_Simple();
			$product->set_name( $name );
			$product->set_sku( $sku );
			$product->set_regular_price( (string) $price );
			$product->save();
			$order->add_product( $product, $quantity );
		}
		$order->calculate_totals( false );
		$order->save();
		return $order;
	}
}
