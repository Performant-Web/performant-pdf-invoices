<?php
/**
 * Retention: an issued invoice outlives its deleted order, and switching storage keeps existing files (#66).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\PdfInvoices\Admin\SettingsFields;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Retention;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use Performant\PdfInvoices\Storage;
use ReflectionProperty;
use WP_UnitTestCase;

/**
 * Covers src/Retention.php and Storage::keep_invoice(). Documents::issue() commits the suite's transaction (see
 * DocumentsTest), so tear_down() deletes the orders, the sequences and the PDF folder itself.
 */
class RetentionTest extends WP_UnitTestCase {

	/**
	 * Orders made by the current test, deleted in tear_down() if the test did not.
	 *
	 * @var int[]
	 */
	private array $order_ids = array();

	/**
	 * What WooCommerce's logger was given.
	 *
	 * @var array<int, array{level: string, message: string, context: array<string, mixed>}>
	 */
	private array $logged = array();

	public static function set_up_before_class() {
		parent::set_up_before_class();
		Sequence::install();
	}

	public static function tear_down_after_class() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		parent::tear_down_after_class();
	}

	/**
	 * The store's base country before the test.
	 *
	 * @var mixed
	 */
	private $base_country;

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed in this test environment.' );
		}
		$this->remove_dir( Storage::base_dir() );
		$this->base_country = get_option( 'woocommerce_default_country' );
		update_option( 'woocommerce_default_country', 'DE:BE' ); // Factur-X needs the seller's country.
		// The once-per-request guard is static; each test is its own "request", so an order ID the database
		// reuses after a rollback is handled again.
		$handled = new ReflectionProperty( Retention::class, 'handled' );
		$handled->setAccessible( true );
		$handled->setValue( null, array() );
		Retention::register();
		$this->capture_log();
	}

	public function tear_down() {
		global $wpdb;
		if ( class_exists( 'WooCommerce' ) ) {
			update_option( 'woocommerce_default_country', $this->base_country );
			remove_all_actions( 'woocommerce_before_delete_order' );
			remove_all_actions( 'before_delete_post' );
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
		$this->logged    = array();
		parent::tear_down();
	}

	public function test_files_deleting_the_order_keeps_its_pdf_and_logs_it_with_hpos_on() {
		$this->assertTrue( OrderUtil::custom_orders_table_usage_is_enabled() );
		$this->assert_files_mode_keeps_the_pdf();
	}

	public function test_files_deleting_the_order_keeps_its_pdf_and_logs_it_with_hpos_off() {
		update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
		try {
			$this->assertFalse( OrderUtil::custom_orders_table_usage_is_enabled() );
			$this->assert_files_mode_keeps_the_pdf();
		} finally {
			update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		}
	}

	public function test_snapshot_deleting_the_order_writes_the_pdf_first_with_hpos_on() {
		$this->assert_snapshot_mode_writes_the_pdf();
	}

	public function test_snapshot_deleting_the_order_writes_the_pdf_first_with_hpos_off() {
		update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
		try {
			$this->assertFalse( OrderUtil::custom_orders_table_usage_is_enabled() );
			$this->assert_snapshot_mode_writes_the_pdf();
		} finally {
			update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		}
	}

	public function test_a_write_failure_is_logged_and_the_order_is_still_deleted() {
		update_option( Settings::OPTION, array( 'storage' => 'snapshot' ) );
		$order  = $this->issued_order();
		$record = Documents::get( $order );
		$file   = Storage::invoice_file( $order, $record );
		// A file where the year folder should be: no folder can be made there, even when the tests run as root.
		wp_mkdir_p( Storage::base_dir() );
		file_put_contents( dirname( $file ), 'not a folder' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$id = $order->get_id();
		$this->assertTrue( $order->delete( true ) );

		$this->assertFalse( wc_get_order( $id ) );
		$this->assertFileDoesNotExist( $file );
		$this->assertCount( 1, $this->logged );
		$this->assertSame( 'error', $this->logged[0]['level'] );
		$this->assertStringStartsWith( sprintf( 'Order %d with invoice %s was deleted; its PDF could not be kept: ', $id, $record['formatted'] ), $this->logged[0]['message'] );
	}

	public function test_an_order_without_an_invoice_is_deleted_without_a_file_or_a_log() {
		$order = wc_create_order();
		$order->save();

		$this->assertTrue( $order->delete( true ) );

		$this->assertFileDoesNotExist( Storage::base_dir() );
		$this->assertSame( array(), $this->logged );
	}

	public function test_switching_to_snapshot_leaves_kept_files_alone() {
		$order = $this->issued_order();
		$file  = Storage::invoice_file( $order, Documents::get( $order ) );
		$pdf   = Storage::invoice_pdf( $order );
		$this->assertFileExists( $file );

		update_option( Settings::OPTION, array( 'storage' => 'snapshot' ) );
		$this->assertSame( 'snapshot', Settings::get()['storage'] );
		Storage::invoice_pdf( $this->fresh( $order ) );

		$this->assertSame( $pdf, file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_the_storage_setting_says_kept_pdfs_stay() {
		ob_start();
		SettingsFields::render( ( new SettingsFields() )->all()['storage'] + array( 'key' => 'storage' ) );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'PDFs already kept stay in uploads/performant-pdf-invoices.', $html );
	}

	/**
	 * In `files` mode, delete an order whose PDF is kept: the file stays, one line is logged, no number is taken.
	 */
	private function assert_files_mode_keeps_the_pdf(): void {
		$order  = $this->issued_order();
		$record = Documents::get( $order );
		$file   = Storage::invoice_file( $order, $record );
		$pdf    = Storage::invoice_pdf( $order );
		$this->assertFileExists( $file );
		$sequences = Sequence::all();

		$id = $order->get_id();
		$this->assertTrue( $order->delete( true ) );

		$this->assertFalse( wc_get_order( $id ) );
		$this->assertSame( $pdf, file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assert_logged_once( $id, $record['formatted'], $file );
		$this->assertSame( $sequences, Sequence::all(), 'The sequence is untouched.' );
	}

	/**
	 * In `snapshot` mode, delete an invoiced order: the PDF is printed and kept, then the order is gone.
	 */
	private function assert_snapshot_mode_writes_the_pdf(): void {
		update_option( Settings::OPTION, array( 'storage' => 'snapshot' ) );
		$order  = $this->issued_order();
		$record = Documents::get( $order );
		$file   = Storage::invoice_file( $order, $record );
		$this->assertFileDoesNotExist( $file );
		$sequences = Sequence::all();

		$id = $order->get_id();
		$this->assertTrue( $order->delete( true ) );

		$this->assertFalse( wc_get_order( $id ) );
		$this->assertFileExists( $file );
		$this->assertStringStartsWith( '%PDF-', (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assert_logged_once( $id, $record['formatted'], $file );
		$this->assertSame( $sequences, Sequence::all(), 'The sequence is untouched.' );
	}

	/**
	 * The one info line a kept invoice gets.
	 *
	 * @param int    $id     The order ID.
	 * @param string $number The formatted invoice number.
	 * @param string $file   The kept file.
	 */
	private function assert_logged_once( int $id, string $number, string $file ): void {
		$this->assertCount( 1, $this->logged );
		$this->assertSame( 'info', $this->logged[0]['level'] );
		$this->assertSame( sprintf( 'Order %d with invoice %s was deleted; its PDF is kept as %s/%s.', $id, $number, basename( dirname( $file ) ), basename( $file ) ), $this->logged[0]['message'] );
		$this->assertSame( 'performant-pdf-invoices', $this->logged[0]['context']['source'] );
	}

	/**
	 * Route WooCommerce's log to $this->logged.
	 */
	private function capture_log(): void {
		$test   = $this;
		$logger = new class( $test ) extends \WC_Logger {
			/**
			 * The test that reads the log.
			 *
			 * @var RetentionTest
			 */
			private RetentionTest $test;

			/**
			 * Keep the test.
			 *
			 * @param RetentionTest $test The test.
			 */
			public function __construct( RetentionTest $test ) {
				parent::__construct();
				$this->test = $test;
			}

			/**
			 * Keep the entry instead of writing it.
			 *
			 * @param string               $level   Level.
			 * @param string               $message Message.
			 * @param array<string, mixed> $context Context.
			 */
			public function log( $level, $message, $context = array() ) {
				$this->test->record_log( compact( 'level', 'message', 'context' ) );
			}
		};
		add_filter( 'woocommerce_logging_class', static fn() => $logger );
	}

	/**
	 * Keep one log entry from our source.
	 *
	 * @param array{level: string, message: string, context: array<string, mixed>} $entry The entry.
	 */
	public function record_log( array $entry ): void {
		if ( 'performant-pdf-invoices' === ( $entry['context']['source'] ?? '' ) ) {
			$this->logged[] = $entry;
		}
	}

	/**
	 * An order with its invoice issued.
	 */
	private function issued_order(): \WC_Order {
		$order = wc_create_order();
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
				'quantity' => 1,
				'subtotal' => 10,
				'total'    => 10,
			)
		);
		$order->add_item( $item );
		$order->calculate_totals( false );
		$order->save();
		$this->order_ids[] = $order->get_id();
		$this->assertIsArray( Documents::issue( $order ) );
		return $this->fresh( $order );
	}

	/**
	 * The order as the database has it now, not a cached copy.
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
