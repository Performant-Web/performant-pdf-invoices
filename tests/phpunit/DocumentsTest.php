<?php
/**
 * Documents: an invoice's number, date and snapshot, fixed once (#6; SPEC §5.1, §5.5, F2, F7).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Admin\OrderActions;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use WP_UnitTestCase;

/**
 * Covers Documents::issue() and Documents::get().
 *
 * Documents::issue() runs its own transaction, and START TRANSACTION commits the test suite's open one, so what a
 * test writes before issuing is real. tear_down() deletes it and commits. The sequence table is real (not
 * the suite's temporary stand-in), so the worker processes see it, and it is dropped at the end.
 */
class DocumentsTest extends WP_UnitTestCase {

	/**
	 * Orders made by the current test, deleted in tear_down().
	 *
	 * @var int[]
	 */
	private array $order_ids = array();

	public static function set_up_before_class() {
		parent::set_up_before_class();
		Sequence::install();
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
		$this->empty_sequences();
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
			delete_option( Settings::OPTION );
			$this->empty_sequences();
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$this->order_ids = array();
		parent::tear_down();
	}

	public function test_two_orders_get_one_and_two_and_a_second_issue_changes_nothing() {
		$first  = $this->order();
		$second = $this->order();

		$record = Documents::issue( $first );
		$this->assertIsArray( $record );
		$this->assertSame( 1, $record['number'] );
		$this->assertSame( '1', $record['formatted'] );
		$this->assertSame( 'issued', $record['status'] );
		$this->assertSame( '1', $record['data']['document']['number'] );
		$this->assertSame( $record['date'], $record['data']['document']['date'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', $record['date'] );
		$this->assertSame( hash( 'sha256', (string) wp_json_encode( $record['data'] ) ), $record['hash'] );

		$this->assertSame( 2, Documents::issue( $second )['number'] );

		$again = Documents::issue( wc_get_order( $first->get_id() ) );
		$this->assertSame( $record, $again );
		$this->assertSame( 2, Sequence::peek( 'invoice' ), 'The sequence moved for an order that already had an invoice.' );
	}

	public function test_a_new_invoice_is_marked_factur_x_and_the_hash_covers_it() {
		$order  = $this->order();
		$record = Documents::issue( $order );

		$this->assertIsArray( $record );
		$this->assertSame( 'MINIMUM', $record['data']['document']['facturx'] );
		$this->assertSame( hash( 'sha256', wp_json_encode( $record['data'] ) ), $record['hash'] );
	}

	public function test_get_is_null_before_issue_and_the_record_after() {
		$order = $this->order();
		$this->assertNull( Documents::get( $order ) );

		$record = Documents::issue( $order );
		$this->assertSame( $record, Documents::get( $this->fresh( $order ) ) );
	}

	public function test_a_large_order_is_issued_and_its_stored_record_fits_a_text_column() {
		$order = $this->order();
		for ( $i = 1; $i <= 250; $i++ ) {
			$item = new \WC_Order_Item_Product();
			$item->set_props(
				array(
					'name'     => 'Large order line ' . $i,
					'quantity' => 1,
					'subtotal' => 1,
					'total'    => 1,
				)
			);
			$order->add_item( $item );
		}
		$order->calculate_totals( false );
		$order->save();

		// HPOS keeps order meta in a TEXT column (64 KB): the record of a long order has to fit.
		$record = Documents::issue( $order );
		$this->assertIsArray( $record, is_wp_error( $record ) ? $record->get_error_message() : '' );
		$this->assertSame( 1, $record['number'] );
		$this->assertCount( 251, $record['data']['lines'] );

		$stored = Documents::get( $this->fresh( $order ) );
		$this->assertSame( $record, $stored, 'The record reads back exactly as it was issued.' );
		$this->assertSame( hash( 'sha256', (string) wp_json_encode( $stored['data'] ) ), $stored['hash'] );
		$this->assertLessThan( 65535, strlen( $this->raw_record( $order ) ) );
		$this->assertSame( 2, Documents::issue( $this->order() )['number'], 'No number was lost or reused.' );
	}

	public function test_a_small_record_is_stored_as_it_always_was() {
		$order = $this->order();
		Documents::issue( $order );

		$raw = maybe_unserialize( $this->raw_record( $order ) );
		$this->assertIsArray( $raw['data'] );
		$this->assertArrayNotHasKey( 'packed', $raw );
	}

	public function test_the_snapshot_and_hash_survive_changes_to_the_order() {
		$order  = $this->order();
		$record = Documents::issue( $order );
		$this->assertContains( 'Hafenstr. 9', $record['data']['billing']['address'] );

		$order = $this->fresh( $order );
		$order->set_billing_address_1( 'Elbchaussee 1' );
		$order->set_billing_postcode( '22763' );
		$item = new \WC_Order_Item_Product();
		$item->set_props(
			array(
				'name'     => 'Added later',
				'quantity' => 3,
				'subtotal' => 30,
				'total'    => 30,
			)
		);
		$order->add_item( $item );
		$order->calculate_totals( false );
		$order->save();

		$stored = Documents::get( $this->fresh( $order ) );
		$this->assertSame( $record, $stored );
		$this->assertCount( 1, $stored['data']['lines'] );
		$this->assertSame( hash( 'sha256', (string) wp_json_encode( $stored['data'] ) ), $stored['hash'] );
	}

	public function test_the_starting_number_and_the_yearly_reset() {
		update_option( Settings::OPTION, array( 'start_number' => 100 ) );
		$this->assertSame( 100, Documents::issue( $this->order() )['number'] );
		$this->assertSame( 101, Documents::issue( $this->order() )['number'] );

		update_option(
			Settings::OPTION,
			array(
				'start_number' => 100,
				'yearly_reset' => true,
			)
		);
		$record = Documents::issue( $this->order() );
		$year   = ( new \DateTimeImmutable( $record['date'] ) )->setTimezone( wp_timezone() )->format( 'Y' );

		$this->assertSame( 100, $record['number'] );
		$this->assertSame( "{$year}-100", $record['formatted'] );
		$this->assertSame( 100, Sequence::peek( "invoice:{$year}" ) );
		$this->assertSame( 101, Sequence::peek( 'invoice' ), 'The yearly sequence drew from the plain one.' );
	}

	public function test_a_failed_save_takes_no_number_and_leaves_no_record() {
		$order = $this->order();
		Documents::issue( $this->order() );

		$fail = static function () {
			throw new \RuntimeException( 'Disk full' );
		};
		add_action( 'woocommerce_before_order_object_save', $fail );
		$result = Documents::issue( $order );
		remove_action( 'woocommerce_before_order_object_save', $fail );

		$this->assertWPError( $result );
		$this->assertSame( 'perfpdf_not_saved', $result->get_error_code() );
		$this->assertSame( 1, Sequence::peek( 'invoice' ), 'The failed issue kept its number.' );
		$this->assertNull( Documents::get( $order ), 'The order object kept the record.' );
		$this->assertNull( Documents::get( $this->fresh( $order ) ), 'The database kept the record.' );

		$this->assertSame( 2, Documents::issue( $this->fresh( $order ) )['number'] );
	}

	public function test_when_the_sequence_table_is_missing_and_cannot_be_made_issue_returns_an_error_and_touches_nothing() {
		global $wpdb;
		$order    = $this->order();
		$modified = $this->fresh( $order )->get_date_modified();
		// Drop and create the real table, not the test suite's temporary stand-in.
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		$wpdb->query( 'DROP TABLE ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// And the issue path's last resort can't make it again (#51).
		add_filter( 'dbdelta_create_queries', '__return_empty_array' );

		try {
			$result = Documents::issue( $order );
		} finally {
			remove_filter( 'dbdelta_create_queries', '__return_empty_array' );
			Sequence::install();
		}

		$this->assertWPError( $result );
		$this->assertSame( 'perfpdf_no_number', $result->get_error_code() );
		$fresh = $this->fresh( $order );
		$this->assertNull( Documents::get( $fresh ) );
		$this->assertEquals( $modified, $fresh->get_date_modified() );
		$this->assertSame( 0, Sequence::peek( 'invoice' ) );
	}

	public function test_without_the_sequence_table_issue_makes_it_and_takes_number_one() {
		global $wpdb;
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		$wpdb->query( 'DROP TABLE ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		try {
			$record = Documents::issue( $this->order() );
			$peek   = Sequence::peek( 'invoice' );
		} finally {
			Sequence::install();
		}

		$this->assertIsArray( $record );
		$this->assertSame( 1, $record['number'] );
		$this->assertSame( 1, $peek );
	}

	public function test_issue_is_refused_while_another_request_holds_the_order() {
		$order = $this->order();
		$other = $this->second_connection();
		$name  = 'perfpdf_issue_' . get_current_blog_id() . '_' . $order->get_id();
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK( %s, 0 )', $name ) ) );

		try {
			$result = Documents::issue( $order );
		} finally {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
			$other->close();
		}

		$this->assertWPError( $result );
		$this->assertSame( 'perfpdf_busy', $result->get_error_code() );
		$this->assertSame( 0, Sequence::peek( 'invoice' ) );
		$this->assertNull( Documents::get( $this->fresh( $order ) ) );
	}

	public function test_two_processes_issuing_one_order_take_one_number_between_them() {
		global $wpdb;
		$order = $this->order();
		// The workers have their own connections: they see only what is committed.
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$config   = ( getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : '/wordpress-phpunit' ) . '/wp-tests-config.php';
		$start_at = (string) ( microtime( true ) + 3 );
		$workers  = array();
		for ( $i = 0; $i < 2; $i++ ) {
			$cmd   = array( PHP_BINARY, __DIR__ . '/fixtures/issue-worker.php', $config, $wpdb->prefix, (string) $order->get_id(), $start_at );
			$pipes = array();
			$io    = array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			);
			$proc  = proc_open( $cmd, $io, $pipes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- separate processes are the point of this test (SPEC §9).
			$this->assertIsResource( $proc );
			$workers[] = array( $proc, $pipes );
		}

		$numbers = array();
		foreach ( $workers as list( $proc, $pipes ) ) {
			$out = (string) stream_get_contents( $pipes[1] );
			$err = (string) stream_get_contents( $pipes[2] );
			$this->assertSame( 0, proc_close( $proc ), $err . $out );
			$this->assertMatchesRegularExpression( '/^RESULT (\d+)$/m', $out, $err . $out );
			preg_match( '/^RESULT (\d+)$/m', $out, $match );
			$numbers[] = (int) $match[1];
		}

		$this->assertSame( array( 1, 1 ), $numbers );
		$this->assertSame( 1, Sequence::peek( 'invoice' ) );
		$this->assertSame( 1, Documents::get( $this->fresh( $order ) )['number'] );
	}

	public function test_the_order_action_is_offered_until_it_issues_and_notes_the_result() {
		$order   = $this->order();
		$actions = new OrderActions();
		$this->assertArrayHasKey( OrderActions::ACTION, $actions->add( array(), $order ) );

		$actions->create( $order );

		$order = $this->fresh( $order );
		$this->assertArrayNotHasKey( OrderActions::ACTION, $actions->add( array(), $order ) );
		$this->assertContains( 'PDF invoice 1 issued.', $this->notes( $order ) );
	}

	public function test_the_order_action_notes_a_failure() {
		$order = $this->order();
		$fail  = static function () {
			throw new \RuntimeException( 'Disk full' );
		};
		add_action( 'woocommerce_before_order_object_save', $fail );
		( new OrderActions() )->create( $order );
		remove_action( 'woocommerce_before_order_object_save', $fail );

		$notes = $this->notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringStartsWith( 'PDF invoice not created: ', $notes[0] );
	}

	/**
	 * The order's notes, as text.
	 *
	 * @param \WC_Order $order The order.
	 * @return string[]
	 */
	private function notes( \WC_Order $order ): array {
		return array_map( static fn( $note ): string => (string) $note->content, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
	}

	/**
	 * A German order with one line, saved.
	 */
	private function order(): \WC_Order {
		$order = wc_create_order();
		$order->set_address(
			array(
				'first_name' => 'Erika',
				'last_name'  => 'Mustermann',
				'address_1'  => 'Hafenstr. 9',
				'postcode'   => '20457',
				'city'       => 'Hamburg',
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
	 * The invoice meta's stored value, as the database holds it.
	 *
	 * @param \WC_Order $order The order.
	 */
	private function raw_record( \WC_Order $order ): string {
		global $wpdb;
		$table  = \Automattic\WooCommerce\Utilities\OrderUtil::get_table_for_order_meta();
		$column = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'order_id' : 'post_id';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$table} WHERE {$column} = %d AND meta_key = %s", $order->get_id(), Documents::META ) );
		$this->assertIsString( $value );
		return $value;
	}

	/**
	 * Another database connection, as a parallel request would have.
	 */
	private function second_connection(): \wpdb {
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other->suppress_errors( true );
		return $other;
	}

	/**
	 * Remove every sequence row.
	 */
	private function empty_sequences(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
