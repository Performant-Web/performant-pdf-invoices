<?php
/**
 * Download, the order box and My Account: the invoice PDF for staff and the order's customer (#22; SPEC F1, §7, §10).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Account;
use Performant\PdfInvoices\Admin\OrderBox;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Download;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use Performant\PdfInvoices\Storage;
use WP_UnitTestCase;
use WPDieException;

/**
 * Covers every answer of the download route, its success headers, and the links to it.
 *
 * Documents::issue() commits the suite's transaction (see DocumentsTest), so tear_down() deletes the orders, the
 * sequences and the PDF folder itself.
 */
class DownloadTest extends WP_UnitTestCase {

	/**
	 * Orders made by the current test, deleted in tear_down().
	 *
	 * @var int[]
	 */
	private array $order_ids = array();

	/**
	 * Users by role: administrator, shop_manager, customer, other (a second customer), subscriber.
	 *
	 * @var array<string, int>
	 */
	private static array $users = array();

	/**
	 * Make the users once.
	 *
	 * @param \WP_UnitTest_Factory $factory The factory.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		Sequence::install();
		foreach ( array( 'administrator', 'shop_manager', 'customer', 'subscriber' ) as $role ) {
			self::$users[ $role ] = $factory->user->create( array( 'role' => $role ) );
		}
		self::$users['other'] = $factory->user->create( array( 'role' => 'customer' ) );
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
		// The roles WooCommerce added after the users' caps were first read.
		wp_set_current_user( 0 );
	}

	public function tear_down() {
		global $wpdb;
		if ( class_exists( 'WooCommerce' ) ) {
			wp_set_current_user( 0 );
			foreach ( $this->order_ids as $id ) {
				$order = wc_get_order( $id );
				if ( $order ) {
					$order->delete( true );
				}
			}
			delete_option( Settings::OPTION );
			$wpdb->query( 'DELETE FROM ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->remove_dir( Storage::base_dir() );
		}
		$this->order_ids = array();
		parent::tear_down();
	}

	/**
	 * Who asks, and what they get for the customer's invoiced order through their own signed URL.
	 *
	 * @return array<string, array{string, int}>
	 */
	public static function askers(): array {
		return array(
			'administrator'    => array( 'administrator', 200 ),
			'shop manager'     => array( 'shop_manager', 200 ),
			'the customer'     => array( 'customer', 200 ),
			'another customer' => array( 'other', 403 ),
			'a subscriber'     => array( 'subscriber', 403 ),
		);
	}

	/**
	 * Staff and the order's customer get the PDF; anyone else gets 403, even with a nonce of their own.
	 *
	 * @dataProvider askers
	 * @param string $who    The user, by key in self::$users.
	 * @param int    $status The expected status.
	 */
	public function test_who_may_download( string $who, int $status ) {
		$order = $this->issued_order();
		wp_set_current_user( self::$users[ $who ] );

		$response = $this->ask( $order );

		$this->assertSame( $status, $response['status'] );
		if ( 403 === $status ) {
			$this->assertSame( 'You are not allowed to download this document.', $response['body'] );
		}
	}

	public function test_success_headers_are_exact_and_the_body_is_a_pdf() {
		$order = $this->issued_order();
		wp_set_current_user( self::$users['customer'] );

		$response = $this->ask( $order );

		$this->assertSame(
			array(
				'Content-Type'           => 'application/pdf',
				'Content-Disposition'    => 'inline; filename="invoice-1.pdf"',
				'X-Content-Type-Options' => 'nosniff',
				'Cache-Control'          => 'private, no-store',
			),
			$response['headers']
		);
		$this->assertStringStartsWith( '%PDF-', $response['body'] );
	}

	public function test_logged_out_is_sent_to_log_in() {
		$order = $this->issued_order();
		wp_set_current_user( self::$users['customer'] );
		$url = Download::url( $order, 'invoice' );
		wp_set_current_user( 0 );

		$this->assertSame( 302, $this->ask_url( $url )['status'] );
	}

	public function test_another_customers_url_is_refused() {
		$order = $this->issued_order();
		wp_set_current_user( self::$users['customer'] );
		$url = Download::url( $order, 'invoice' );
		wp_set_current_user( self::$users['other'] );

		$this->assertSame( 403, $this->ask_url( $url )['status'] );
	}

	public function test_a_bad_nonce_is_refused() {
		$order = $this->issued_order();
		wp_set_current_user( self::$users['administrator'] );

		$this->assertSame( 403, Download::response( $order->get_id(), 'invoice', 'not-a-nonce' )['status'] );
	}

	public function test_a_nonce_for_another_order_is_refused() {
		$order = $this->issued_order();
		$other = $this->issued_order();
		wp_set_current_user( self::$users['administrator'] );
		$query = $this->query( Download::url( $other, 'invoice' ) );

		$this->assertSame( 403, Download::response( $order->get_id(), 'invoice', $query['_wpnonce'] )['status'] );
	}

	public function test_an_unknown_type_is_refused() {
		$order = $this->issued_order();
		wp_set_current_user( self::$users['administrator'] );

		$this->assertSame( 403, $this->ask( $order, 'credit-note' )['status'] );
	}

	public function test_an_unknown_order_answers_like_someone_elses() {
		wp_set_current_user( self::$users['administrator'] );
		$missing = 999999;
		$nonce   = wp_create_nonce( 'perfpdf_download_' . $missing . '_invoice' );

		$response = Download::response( $missing, 'invoice', $nonce );

		$this->assertSame( 403, $response['status'] );
		$this->assertSame( 'You are not allowed to download this document.', $response['body'] );
	}

	public function test_an_order_without_an_invoice_is_404() {
		$order = $this->order();
		wp_set_current_user( self::$users['customer'] );

		$response = $this->ask( $order );

		$this->assertSame( 404, $response['status'] );
		$this->assertSame( 'This order has no invoice yet.', $response['body'] );
	}

	public function test_the_e_invoice_is_served_to_staff_and_the_customer_with_exact_headers() {
		$order = $this->issued_order();
		$xml   = \Performant\PdfInvoices\Einvoice\UblInvoice::xml( Documents::get( $order ) );

		foreach ( array( 'administrator', 'shop_manager', 'customer' ) as $who ) {
			wp_set_current_user( self::$users[ $who ] );
			$response = $this->ask( $order, 'e-invoice' );

			$this->assertSame( 200, $response['status'], $who );
			$this->assertSame(
				array(
					'Content-Type'           => 'application/xml; charset=utf-8',
					'Content-Disposition'    => 'attachment; filename="invoice-1.xml"',
					'X-Content-Type-Options' => 'nosniff',
					'Cache-Control'          => 'private, no-store',
				),
				$response['headers']
			);
			$this->assertSame( $xml, $response['body'] );
			$this->assertSame( $response['body'], $this->ask( $order, 'e-invoice' )['body'] );
		}
	}

	public function test_the_e_invoice_is_refused_to_others() {
		$order = $this->issued_order();
		foreach ( array( 'other', 'subscriber' ) as $who ) {
			wp_set_current_user( self::$users[ $who ] );
			$this->assertSame( 403, $this->ask( $order, 'e-invoice' )['status'], $who );
		}

		wp_set_current_user( self::$users['customer'] );
		$this->assertSame( 403, Download::response( $order->get_id(), 'e-invoice', 'bad' )['status'] );

		$guest = $this->issued_order();
		$guest->set_customer_id( 0 );
		$guest->save();
		$this->assertSame( 403, $this->ask( $guest, 'e-invoice' )['status'] );

		wp_set_current_user( 0 );
		$this->assertSame( 302, $this->ask( $order, 'e-invoice' )['status'] );
	}

	public function test_the_e_invoice_is_404_without_an_invoice_or_before_v0_2() {
		wp_set_current_user( self::$users['administrator'] );
		$this->assertSame( 404, $this->ask( $this->order(), 'e-invoice' )['status'] );

		$old = $this->issued_order();
		$this->rewrite( $old, 'tax_summary', null );
		$this->assertSame( 404, $this->ask( $old, 'e-invoice' )['status'] );
	}

	public function test_the_e_invoice_of_a_changed_record_is_500_and_no_xml_is_made() {
		$order                             = $this->issued_order();
		$record                            = Documents::get( $order );
		$record['data']['billing']['name'] = 'Mallory';
		$order->update_meta_data( Documents::META, $record );
		$order->save();
		wp_set_current_user( self::$users['administrator'] );

		$response = $this->ask( $order, 'e-invoice' );

		$this->assertSame( 500, $response['status'] );
		$this->assertStringContainsString( 'no longer matches its hash', $response['body'] );
		$this->assertStringNotContainsString( '<Invoice', $response['body'] );
	}

	public function test_a_failing_rule_is_500_and_logged_once() {
		$order = $this->issued_order();
		$this->rewrite( $order, 'amounts', array_merge( Documents::get( $order )['data']['amounts'], array( 'total' => '999.00' ) ) );
		// The filter runs once per log handler, so entries are told apart by their text.
		$logged = array();
		$count  = static function ( $message ) use ( &$logged ) {
			if ( str_contains( (string) $message, 'e-invoice' ) ) {
				$logged[] = (string) $message;
			}
			return $message;
		};
		add_filter( 'woocommerce_logger_log_message', $count );
		wp_set_current_user( self::$users['administrator'] );

		$response = $this->ask( $order, 'e-invoice' );

		remove_filter( 'woocommerce_logger_log_message', $count );
		$this->assertSame( 500, $response['status'] );
		$this->assertStringStartsWith( 'The e-invoice could not be made:', $response['body'] );
		$this->assertCount( 1, array_unique( $logged ) );
	}

	public function test_the_e_invoice_keeps_the_issue_time_seller_name() {
		$order = $this->issued_order();
		$name  = Documents::get( $order )['data']['shop']['name'];
		update_option( Settings::OPTION, array_merge( Settings::get(), array( 'shop_name' => 'Renamed Shop' ) ) );
		wp_set_current_user( self::$users['administrator'] );

		$body = $this->ask( $order, 'e-invoice' )['body'];

		$this->assertStringContainsString( '<cbc:Name>' . $name . '</cbc:Name>', $body );
		$this->assertStringNotContainsString( 'Renamed Shop', $body );
	}

	public function test_a_storage_error_is_500() {
		$order  = $this->issued_order();
		$record = Documents::get( $order );
		// A record changed outside the plugin: Storage refuses to print it.
		$record['data']['billing']['first_name'] = 'Mallory';
		$order->update_meta_data( Documents::META, $record );
		$order->save();
		wp_set_current_user( self::$users['administrator'] );

		$response = $this->ask( $order );

		$this->assertSame( 500, $response['status'] );
		$this->assertSame( 'The PDF could not be made. Please try again later.', $response['body'] );
	}

	public function test_handle_answers_a_refusal_with_wp_die_and_403() {
		$order = $this->issued_order();
		wp_set_current_user( self::$users['other'] );
		$_GET = $this->query( Download::url( $order, 'invoice' ) );
		$died = array();
		add_filter(
			'wp_die_handler',
			static function () use ( &$died ) {
				return static function ( $message, $title, $args ) use ( &$died ) {
					$died = array( $message, $args['response'] ?? null );
					throw new WPDieException( (string) $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output.
				};
			},
			20
		);

		try {
			( new Download() )->handle();
			$this->fail( 'handle() should have died.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( array( 'You are not allowed to download this document.', 403 ), $died );
		} finally {
			$_GET = array();
		}
	}

	public function test_the_route_is_hooked_on_admin_post_only() {
		( new Download() )->register();

		$this->assertNotFalse( has_action( 'admin_post_perfpdf_download' ) );
		$this->assertNotFalse( has_action( 'admin_post_nopriv_perfpdf_download' ) );
	}

	public function test_the_url_is_admin_post_with_the_order_type_and_nonce() {
		$order = $this->issued_order();
		wp_set_current_user( self::$users['customer'] );

		$url   = Download::url( $order, 'invoice' );
		$query = $this->query( $url );

		$this->assertStringStartsWith( admin_url( 'admin-post.php?' ), $url );
		$this->assertSame( 'perfpdf_download', $query['action'] );
		$this->assertSame( (string) $order->get_id(), $query['order'] );
		$this->assertSame( 'invoice', $query['type'] );
		$this->assertSame( 1, wp_verify_nonce( $query['_wpnonce'], 'perfpdf_download_' . $order->get_id() . '_invoice' ) );
	}

	public function test_the_order_box_shows_the_invoice_and_its_link() {
		$order = $this->issued_order();
		wp_set_current_user( self::$users['administrator'] );

		$html = $this->render_box( $order );

		$this->assertStringContainsString( 'Invoice 1, ' . wp_date( (string) get_option( 'date_format' ), (int) strtotime( Documents::get( $order )['date'] ) ), $html );
		$this->assertStringContainsString( 'Download invoice (PDF)', $html );
		$this->assertStringContainsString( 'target="_blank"', $html );
		$this->assertStringContainsString( esc_url( Download::url( $order, 'invoice' ) ), $html );
	}

	public function test_the_order_box_says_when_there_is_no_invoice() {
		$order = $this->order();
		wp_set_current_user( self::$users['administrator'] );

		$this->assertStringStartsWith( '<p>No invoice yet.</p>', $this->render_box( $order ) );
	}

	public function test_the_order_box_is_on_both_order_screens() {
		global $wp_meta_boxes;
		( new OrderBox() )->add();

		foreach ( array_unique( array( 'shop_order', wc_get_page_screen_id( 'shop-order' ) ) ) as $screen ) {
			$this->assertSame( 'PDF documents', $wp_meta_boxes[ $screen ]['side']['default'][ OrderBox::ID ]['title'] ?? null, $screen );
		}
	}

	public function test_my_account_offers_the_invoice_for_an_invoiced_order_only() {
		$order   = $this->issued_order();
		$pending = $this->order();
		wp_set_current_user( self::$users['customer'] );
		$account = new Account();

		$actions = $account->actions( array( 'view' => array() ), $order );
		$this->assertSame( 'Invoice', $actions['perfpdf-invoice']['name'] );
		$this->assertSame( Download::url( $order, 'invoice' ), $actions['perfpdf-invoice']['url'] );
		$this->assertSame( array( 'view' => array() ), $account->actions( array( 'view' => array() ), $pending ) );

		$this->assertStringContainsString( 'Download invoice (PDF)', $this->capture( fn() => $account->link( $order ) ) );
		$this->assertSame( '', $this->capture( fn() => $account->link( $pending ) ) );
	}

	public function test_my_account_links_run_no_query_and_load_no_pdf_code() {
		global $wpdb;
		$order = $this->issued_order();
		wp_set_current_user( self::$users['customer'] );
		$account = new Account();
		$account->actions( array(), $order ); // Warm the user's caps and session, which every page load reads anyway.

		$before = $wpdb->num_queries;
		$files  = get_included_files();
		$account->actions( array(), $order );
		$this->capture( fn() => $account->link( $order ) );

		$this->assertSame( $before, $wpdb->num_queries );
		$loaded = array_filter( array_diff( get_included_files(), $files ), static fn( $file ) => str_contains( $file, '/vendor-prefixed/' ) );
		$this->assertSame( array(), array_values( $loaded ) );
	}

	/**
	 * Set (or with null remove) one key of an issued order's record data, keeping its hash right.
	 *
	 * @param \WC_Order $order An issued order.
	 * @param string    $key   The key of the record's data.
	 * @param mixed     $value The new value, or null to remove the key.
	 */
	private function rewrite( \WC_Order $order, string $key, $value ): void {
		$record = Documents::get( $order );
		if ( null === $value ) {
			unset( $record['data'][ $key ] );
		} else {
			$record['data'][ $key ] = $value;
		}
		$record['hash'] = hash( 'sha256', (string) wp_json_encode( $record['data'] ) );
		$order->update_meta_data( Documents::META, $record );
		$order->save();
	}

	/**
	 * Ask the route for the order's document with the current user's signed URL.
	 *
	 * @param \WC_Order $order The order.
	 * @param string    $type  The type.
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	private function ask( \WC_Order $order, string $type = 'invoice' ): array {
		$nonce = wp_create_nonce( 'perfpdf_download_' . $order->get_id() . '_' . $type );
		return Download::response( $order->get_id(), $type, $nonce );
	}

	/**
	 * Ask the route with a URL's query.
	 *
	 * @param string $url The URL.
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	private function ask_url( string $url ): array {
		$query = $this->query( $url );
		return Download::response( (int) $query['order'], $query['type'], $query['_wpnonce'] );
	}

	/**
	 * A URL's query arguments.
	 *
	 * @param string $url The URL.
	 * @return array<string, string>
	 */
	private function query( string $url ): array {
		parse_str( (string) wp_parse_url( html_entity_decode( $url ), PHP_URL_QUERY ), $query );
		return array_map( 'strval', $query );
	}

	/**
	 * The order box's HTML.
	 *
	 * @param \WC_Order $order The order.
	 */
	private function render_box( \WC_Order $order ): string {
		return $this->capture( fn() => ( new OrderBox() )->render( $order ) );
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
	 * An order with its invoice issued, as read back from the database.
	 */
	private function issued_order(): \WC_Order {
		$order = $this->order();
		$this->assertIsArray( Documents::issue( $order ) );
		wp_cache_flush();
		$fresh = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $fresh );
		return $fresh;
	}

	/**
	 * The customer's order for two notebooks.
	 */
	private function order(): \WC_Order {
		$order = wc_create_order( array( 'customer_id' => self::$users['customer'] ) );
		$order->set_address(
			array(
				'first_name' => 'Erika',
				'last_name'  => 'Mustermann',
				'country'    => 'DE',
				'email'      => 'erika@example.com',
			),
			'billing'
		);
		$item = new \WC_Order_Item_Product();
		$item->set_props(
			array(
				'name'     => 'Notebook',
				'quantity' => 2,
				'subtotal' => 20,
				'total'    => 20,
			)
		);
		$order->add_item( $item );
		$order->calculate_totals( false );
		$order->save();
		$this->order_ids[] = $order->get_id();
		return $order;
	}

	/**
	 * Delete a folder and everything in it.
	 *
	 * @param string $dir The folder.
	 */
	private function remove_dir( string $dir ): void {
		if ( is_file( $dir ) ) {
			wp_delete_file( $dir );
			return;
		}
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$this->remove_dir( $dir . '/' . $entry );
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
