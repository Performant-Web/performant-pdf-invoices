<?php
/**
 * Uninstall and deactivation (SPEC §10, STANDARDS §5.3, Must never 5).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Plugin;
use Performant\PdfInvoices\PrintTimes;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use WP_UnitTestCase;

/**
 * Runs uninstall.php for real. The sequence table is a real table here, not the suite's temporary stand-in, so
 * uninstall's DROP TABLE is the one a site runs; that DDL commits, so tear_down() removes what a test made.
 */
class UninstallTest extends WP_UnitTestCase {

	/**
	 * Orders the test made.
	 *
	 * @var int[]
	 */
	private array $order_ids = array();

	/**
	 * A second site the test made (multisite).
	 *
	 * @var int
	 */
	private int $site_id = 0;

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed in this test environment.' );
		}
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		Sequence::install();
	}

	public function tear_down() {
		global $wpdb;
		if ( class_exists( 'WooCommerce' ) ) {
			foreach ( $this->order_ids as $id ) {
				$order = wc_get_order( $id );
				if ( $order ) {
					$order->delete( true );
				}
			}
			if ( $this->site_id ) {
				wp_delete_site( $this->site_id );
			}
			$this->remove_folder();
			delete_option( Settings::OPTION );
			delete_option( Sequence::HIGH_WATER_OPTION );
			Sequence::install();
			$wpdb->query( 'DELETE FROM ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$this->order_ids = array();
		$this->site_id   = 0;
		parent::tear_down();
	}

	public function test_uninstall_removes_our_data_and_keeps_the_records_and_the_folder() {
		update_option( Settings::OPTION, array( 'prefix' => 'INV-' ) );
		Sequence::next( 'invoice' );
		set_transient( 'perfpdf_test_failed_1', 'cause', MINUTE_IN_SECONDS );
		update_option( PrintTimes::OPTION, array( 120, 340, 90 ), false );
		$order = $this->order_with_record( 5, '2026-03-01T10:00:00+00:00' );
		$order->update_meta_data( '_perfpdf_packing_slip', array( 'number' => 5 ) );
		$order->update_meta_data( '_perfpdf_failure', array( 'message' => 'x' ) );
		$order->update_meta_data( '_perfpdf_facturx_failed', '1' );
		$order->save();
		$file   = $this->stored_pdf();
		$action = $this->schedule_action();

		$this->uninstall();

		$this->assertFalse( get_option( Settings::OPTION ) );
		$this->assertFalse( get_option( Sequence::VERSION_OPTION ) );
		$this->assertFalse( $this->table_exists( Sequence::table() ) );
		$this->assertFalse( get_transient( 'perfpdf_test_failed_1' ) );
		$this->assertFalse( get_option( PrintTimes::OPTION ) );
		$this->assertSame( array( 'invoice' => 1 ), get_option( Sequence::HIGH_WATER_OPTION ) );
		// WordPress 6.6+ writes 'off' where older versions wrote 'no'; either way it is not loaded on every request.
		$this->assertContains( $this->autoload_of( Sequence::HIGH_WATER_OPTION ), array( 'no', 'off' ) );
		$fresh = $this->fresh( $order );
		$this->assertSame( 5, $fresh->get_meta( Documents::META, true, 'edit' )['number'] );
		$this->assertSame( array( 'number' => 5 ), $fresh->get_meta( '_perfpdf_packing_slip', true, 'edit' ) );
		$this->assertSame( '', $fresh->get_meta( '_perfpdf_failure', true, 'edit' ) );
		$this->assertSame( '', $fresh->get_meta( '_perfpdf_facturx_failed', true, 'edit' ) );
		$this->assertFileExists( $file );
		if ( $action ) {
			$this->assertFalse( as_has_scheduled_action( 'perfpdf_uninstall_test' ) );
		}
	}

	public function test_uninstall_deletes_the_folder_when_the_box_is_ticked() {
		update_option( Settings::OPTION, array( 'delete_files_on_uninstall' => true ) );
		$order = $this->order_with_record( 1, '2026-03-01T10:00:00+00:00' );
		$file  = $this->stored_pdf();

		$this->uninstall();

		$this->assertFileDoesNotExist( $file );
		$this->assertDirectoryDoesNotExist( $this->folder() );
		$this->assertIsArray( $this->fresh( $order )->get_meta( Documents::META, true, 'edit' ) );
	}

	public function test_uninstall_cleans_every_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		update_option( Settings::OPTION, array( 'prefix' => 'A-' ) );
		$this->site_id = (int) self::factory()->blog->create();
		switch_to_blog( $this->site_id );
		update_option( Settings::OPTION, array( 'prefix' => 'B-' ) );
		Sequence::install();
		$second_table = Sequence::table();
		restore_current_blog();
		$this->assertTrue( $this->table_exists( $second_table ) );

		$this->uninstall();

		$this->assertFalse( get_option( Settings::OPTION ) );
		$this->assertFalse( $this->table_exists( Sequence::table() ) );
		$this->assertFalse( get_blog_option( $this->site_id, Settings::OPTION ) );
		$this->assertFalse( get_blog_option( $this->site_id, Sequence::VERSION_OPTION ) );
		$this->assertFalse( $this->table_exists( $second_table ) );
	}

	public function test_deactivation_unschedules_our_actions_and_keeps_everything_else() {
		update_option( Settings::OPTION, array( 'prefix' => 'INV-' ) );
		Sequence::next( 'invoice' );
		$action = $this->schedule_action();

		Plugin::deactivate();

		$this->assertSame( array( 'prefix' => 'INV-' ), get_option( Settings::OPTION ) );
		$this->assertSame( Sequence::DB_VERSION, get_option( Sequence::VERSION_OPTION ) );
		$this->assertSame( 1, Sequence::peek( 'invoice' ) );
		if ( ! $action ) {
			$this->markTestIncomplete( 'Action Scheduler is not loaded: the unscheduling was not checked.' );
		}
		$this->assertFalse( as_has_scheduled_action( 'perfpdf_uninstall_test' ) );
	}

	public function test_a_reinstall_continues_the_numbering_from_the_kept_records() {
		$this->order_with_record( 11, '2026-02-01T10:00:00+00:00' );
		$this->order_with_record( 12, '2026-03-01T10:00:00+00:00' );
		$this->order_with_record( 40, '2025-12-01T10:00:00+00:00' );

		$this->uninstall();
		Sequence::install();

		$this->assertSame( 41, Sequence::next( 'invoice' ) );
		$this->assertSame( 13, Sequence::next( 'invoice:2026' ) );
		$this->assertSame( 41, Sequence::next( 'invoice:2025' ) );
		$this->assertSame( 1, Sequence::next( 'invoice:2027' ) );
	}

	public function test_a_reinstall_does_not_reuse_the_number_of_a_deleted_order() {
		for ( $i = 0; $i < 5; $i++ ) {
			Sequence::next( 'invoice' );
		}
		foreach ( array( 1, 2, 3, 4 ) as $number ) {
			$this->order_with_record( $number, '2026-03-01T10:00:00+00:00' );
		}

		$this->uninstall();
		Sequence::install();

		$this->assertSame( 6, Sequence::next( 'invoice' ) );
	}

	public function test_a_yearly_sequence_keeps_its_own_highest_number() {
		for ( $i = 0; $i < 3; $i++ ) {
			Sequence::next( 'invoice:2026' );
		}
		$this->order_with_record( 1, '2026-02-01T10:00:00+00:00' );
		$this->order_with_record( 2, '2026-03-01T10:00:00+00:00' );

		$this->uninstall();
		Sequence::install();

		$this->assertSame( 4, Sequence::next( 'invoice:2026' ) );
	}

	public function test_ticking_delete_everything_also_forgets_the_kept_number() {
		update_option( Settings::OPTION, array( 'delete_files_on_uninstall' => true ) );
		for ( $i = 0; $i < 3; $i++ ) {
			Sequence::next( 'invoice' );
		}

		$this->uninstall();

		$this->assertFalse( get_option( Sequence::HIGH_WATER_OPTION ) );
		Sequence::install();
		$this->assertSame( 1, Sequence::next( 'invoice' ) );
	}

	public function test_the_kept_number_is_per_site() {
		global $wpdb;
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		Sequence::next( 'invoice' );
		$this->site_id = (int) self::factory()->blog->create();
		switch_to_blog( $this->site_id );
		Sequence::install();
		// A blog ID can be reused by a later test, and its table is ours, not WordPress's, so start from empty.
		$wpdb->query( 'DELETE FROM ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( 0, Sequence::peek( 'invoice' ) );
		for ( $i = 0; $i < 3; $i++ ) {
			Sequence::next( 'invoice' );
		}
		restore_current_blog();

		$this->uninstall();

		$this->assertSame( array( 'invoice' => 1 ), get_option( Sequence::HIGH_WATER_OPTION ) );
		$this->assertSame( array( 'invoice' => 3 ), get_blog_option( $this->site_id, Sequence::HIGH_WATER_OPTION ) );
		Sequence::install();
		$this->assertSame( 2, Sequence::next( 'invoice' ) );
		switch_to_blog( $this->site_id );
		Sequence::install();
		$this->assertSame( 4, Sequence::next( 'invoice' ) );
		restore_current_blog();
	}

	public function test_a_reinstall_issues_the_next_invoice_after_the_last_kept_one() {
		$this->order_with_record( 12, gmdate( DATE_ATOM ) );

		$this->uninstall();
		Sequence::install();

		$record = Documents::issue( $this->order() );
		$this->assertIsArray( $record );
		$this->assertSame( 13, $record['number'] );
	}

	/**
	 * Run uninstall.php as WordPress does.
	 */
	private function uninstall(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
			define( 'WP_UNINSTALL_PLUGIN', 'performant-pdf-invoices/performant-pdf-invoices.php' );
		}
		include dirname( __DIR__, 2 ) . '/uninstall.php';
		wp_cache_flush();
	}

	/**
	 * An order with an invoice record as Documents saves it (the fields Sequence reads).
	 *
	 * @param int    $number The invoice number.
	 * @param string $date   The issue date.
	 */
	private function order_with_record( int $number, string $date ): \WC_Order {
		$order = $this->order();
		$order->update_meta_data(
			Documents::META,
			array(
				'number'    => $number,
				'formatted' => (string) $number,
				'date'      => $date,
				'status'    => 'issued',
				'data'      => array(),
				'hash'      => '',
			)
		);
		$order->save();
		return $order;
	}

	private function order(): \WC_Order {
		$order = wc_create_order();
		$order->set_billing_country( 'DE' );
		$order->save();
		$this->order_ids[] = $order->get_id();
		return $order;
	}

	private function fresh( \WC_Order $order ): \WC_Order {
		wp_cache_flush();
		$fresh = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $fresh );
		return $fresh;
	}

	/**
	 * A scheduled action in our group, or false without Action Scheduler.
	 */
	private function schedule_action(): bool {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return false;
		}
		as_schedule_single_action( time() + HOUR_IN_SECONDS, 'perfpdf_uninstall_test', array(), Plugin::GROUP );
		$this->assertTrue( as_has_scheduled_action( 'perfpdf_uninstall_test' ) );
		return true;
	}

	private function folder(): string {
		return wp_upload_dir( null, false )['basedir'] . '/performant-pdf-invoices';
	}

	/**
	 * A stored PDF in the documents folder.
	 */
	private function stored_pdf(): string {
		$dir = $this->folder() . '/2026';
		wp_mkdir_p( $dir );
		$file = $dir . '/uninstall-test.pdf';
		file_put_contents( $file, '%PDF-1.4' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $file;
	}

	private function remove_folder(): void {
		$file = $this->folder() . '/2026/uninstall-test.pdf';
		if ( file_exists( $file ) ) {
			wp_delete_file( $file );
		}
	}

	private function autoload_of( string $option ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private function table_exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
