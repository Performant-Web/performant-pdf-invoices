<?php
/**
 * Bulk actions: one PDF of the selected orders' invoices or packing slips (#25; SPEC F4, §8).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Admin\BulkActions;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\PackingSlips;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use Performant\PdfInvoices\Storage;
use WP_UnitTestCase;

/**
 * Covers BulkActions::response() and the actions it adds.
 *
 * Documents::issue() commits the suite's transaction (see DocumentsTest), so tear_down() deletes the orders, the
 * sequences and the PDF folder itself.
 */
class BulkActionsTest extends WP_UnitTestCase {

	/**
	 * Orders made by the current test, deleted in tear_down().
	 *
	 * @var int[]
	 */
	private array $order_ids = array();

	/**
	 * Users by role.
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
		foreach ( array( 'shop_manager', 'customer' ) as $role ) {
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
		wp_set_current_user( self::$users['shop_manager'] );
	}

	public function tear_down() {
		global $wpdb;
		if ( class_exists( 'WooCommerce' ) ) {
			delete_user_meta( self::$users['shop_manager'], BulkActions::NOTICE );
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

	public function test_both_lists_get_both_actions() {
		( new BulkActions() )->register();
		foreach ( array( 'woocommerce_page_wc-orders', 'edit-shop_order' ) as $screen ) {
			$actions = apply_filters( 'bulk_actions-' . $screen, array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- core's hook.
			$this->assertSame( 'PDF invoices', $actions[ BulkActions::INVOICES ] );
			$this->assertSame( 'PDF packing slips', $actions[ BulkActions::PACKING_SLIPS ] );
		}
	}

	public function test_three_invoices_print_in_the_lists_order_each_on_its_own_page() {
		$orders  = array( $this->issued_order(), $this->issued_order(), $this->issued_order() );
		$ordered = array( $orders[2], $orders[0], $orders[1] );

		$response = BulkActions::response( BulkActions::INVOICES, array_map( fn( $o ) => $o->get_id(), $ordered ) );

		$this->assertSame( 200, $response['status'] );
		$this->assertSame( 'application/pdf', $response['headers']['Content-Type'] );
		$this->assertMatchesRegularExpression( '/^inline; filename="invoices-\d{4}-\d\d-\d\d\.pdf"$/', $response['headers']['Content-Disposition'] );
		$this->assertSame( 'private, no-store', $response['headers']['Cache-Control'] );

		$pages = PdfText::pages( $response['body'] );
		$text  = PdfText::extract( $response['body'] );
		if ( null === $pages || null === $text ) {
			$this->markTestSkipped( 'poppler-utils is not installed.' );
		}
		$this->assertCount( 3, $pages );
		$pagewise = explode( "\f", $text );
		foreach ( $ordered as $i => $order ) {
			$this->assertStringContainsString( Documents::get( $this->fresh( $order ) )['formatted'], $pagewise[ $i ], 'Page ' . ( $i + 1 ) );
		}
	}

	public function test_a_bulk_pdf_of_factur_x_invoices_has_no_attachment() {
		$orders   = array( $this->issued_order(), $this->issued_order() );
		$response = BulkActions::response( BulkActions::INVOICES, array_map( fn( $o ) => $o->get_id(), $orders ) );

		$this->assertSame( 200, $response['status'] );
		$names = PdfText::attachments( $response['body'] );
		if ( null === $names ) {
			$this->markTestSkipped( 'pdfdetach is not installed.' );
		}
		$this->assertSame( array(), $names );
	}

	public function test_an_order_changed_after_issue_prints_its_snapshot() {
		$order = $this->issued_order();
		$order->set_billing_first_name( 'Changedname' );
		$order->save();

		$response = BulkActions::response( BulkActions::INVOICES, array( $order->get_id() ) );

		$this->assertSame( 200, $response['status'] );
		$text = PdfText::extract( $response['body'] );
		if ( null === $text ) {
			$this->markTestSkipped( 'pdftotext is not installed.' );
		}
		$this->assertStringContainsString( 'Erika', $text );
		$this->assertStringNotContainsString( 'Changedname', $text );
	}

	public function test_a_user_without_edit_shop_orders_is_refused() {
		$order = $this->issued_order();
		wp_set_current_user( self::$users['customer'] );

		$response = BulkActions::response( BulkActions::INVOICES, array( $order->get_id() ) );

		$this->assertSame( 403, $response['status'] );
		$this->assertStringNotContainsString( '%PDF-', $response['body'] );
	}

	public function test_an_order_without_an_invoice_is_skipped_and_named() {
		$issued = $this->issued_order();
		$bare   = $this->order();

		$response = BulkActions::response( BulkActions::INVOICES, array( $bare->get_id(), $issued->get_id() ) );

		$this->assertSame( 200, $response['status'] );
		$this->assertSame(
			'1 order was skipped because it has no invoice yet: #' . $bare->get_order_number(),
			get_user_meta( self::$users['shop_manager'], BulkActions::NOTICE, true )
		);
		$pages = PdfText::pages( $response['body'] );
		if ( null !== $pages ) {
			$this->assertCount( 1, $pages );
		}
		$this->assertNull( Documents::get( $this->fresh( $bare ) ), 'No invoice was issued.' );
	}

	public function test_no_order_with_an_invoice_goes_back_with_a_notice() {
		$response = BulkActions::response( BulkActions::INVOICES, array( $this->order()->get_id() ) );

		$this->assertSame( 303, $response['status'] );
		$this->assertSame( 'None of the selected orders has an invoice yet.', get_user_meta( self::$users['shop_manager'], BulkActions::NOTICE, true ) );
	}

	public function test_packing_slips_are_created_for_orders_without_one() {
		$sequences = $this->sequence_rows();
		$orders    = array( $this->order(), $this->order() );

		$response = BulkActions::response( BulkActions::PACKING_SLIPS, array_map( fn( $o ) => $o->get_id(), $orders ) );

		$this->assertSame( 200, $response['status'] );
		$this->assertMatchesRegularExpression( '/^inline; filename="packing-slips-/', $response['headers']['Content-Disposition'] );
		foreach ( $orders as $order ) {
			$this->assertIsArray( PackingSlips::get( $this->fresh( $order ) ) );
		}
		$this->assertSame( $sequences, $this->sequence_rows(), 'No number was taken.' );
		$pages = PdfText::pages( $response['body'] );
		if ( null !== $pages ) {
			$this->assertCount( 2, $pages );
		}
	}

	public function test_more_than_50_orders_print_nothing() {
		$response = BulkActions::response( BulkActions::INVOICES, range( 1, 51 ) );

		$this->assertSame( 303, $response['status'] );
		$this->assertSame( 'Select up to 50 orders at a time.', $response['body'] );
		$this->assertSame( 'Select up to 50 orders at a time.', get_user_meta( self::$users['shop_manager'], BulkActions::NOTICE, true ) );
	}

	public function test_other_actions_pass_through() {
		$this->assertSame( 'http://example.org/list', ( new BulkActions() )->handle( 'http://example.org/list', 'trash', array( 1 ) ) );
	}

	public function test_registering_the_actions_and_the_notice_loads_no_pdf_code() {
		// Fresh process: earlier tests in this run may already have loaded vendor-prefixed/ (SPEC Must never 6).
		$out = $this->worker();

		$this->assertStringContainsString( 'NOTICE Saved for the list.', $out );
		$this->assertStringContainsString( "VENDOR no\n", $out );
	}

	/**
	 * Register the actions and render the notice in a fresh PHP process.
	 *
	 * @return string The worker's output.
	 */
	private function worker(): string {
		global $wpdb;
		$config = ( getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : '/wordpress-phpunit' ) . '/wp-tests-config.php';
		$cmd    = array( PHP_BINARY, __DIR__ . '/fixtures/bulk-actions-worker.php', $config, $wpdb->prefix );
		$pipes  = array();
		$io     = array(
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		$proc   = proc_open( $cmd, $io, $pipes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- a clean process is the point.
		$this->assertIsResource( $proc );
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		$this->assertSame( 0, proc_close( $proc ), $err . $out );
		return $out . $err;
	}

	/**
	 * The sequence table's rows.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function sequence_rows(): array {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT * FROM ' . Sequence::table(), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * The order as stored.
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
	 * An order with its invoice issued.
	 */
	private function issued_order(): \WC_Order {
		$order = $this->order();
		$this->assertIsArray( Documents::issue( $order ) );
		return $this->fresh( $order );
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
