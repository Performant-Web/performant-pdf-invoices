<?php
/**
 * The gap-free sequence (SPEC F2, §5.5, §9 numbering under concurrency).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Plugin;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\SequenceUnavailable;
use WP_UnitTestCase;

/**
 * Covers Sequence. The table is created for real (not as a temporary table) once per class, so other
 * processes and transactions can see it, and dropped at the end.
 */
class SequenceTest extends WP_UnitTestCase {

	public static function set_up_before_class() {
		parent::set_up_before_class();
		Sequence::install();
	}

	public static function tear_down_after_class() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		parent::tear_down_after_class();
	}

	public function test_install_creates_the_table_and_records_the_version() {
		global $wpdb;
		$this->assertSame( Sequence::table(), $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Sequence::table() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( Sequence::DB_VERSION, get_option( Sequence::VERSION_OPTION ) );
	}

	public function test_next_counts_up_from_one() {
		$this->assertSame( 1, Sequence::next( 'invoice' ) );
		$this->assertSame( 2, Sequence::next( 'invoice' ) );
		$this->assertSame( 3, Sequence::next( 'invoice' ) );
	}

	public function test_two_names_count_separately() {
		$this->assertSame( 1, Sequence::next( 'invoice' ) );
		$this->assertSame( 2, Sequence::next( 'invoice' ) );
		$this->assertSame( 1, Sequence::next( 'invoice:2026' ) );
		$this->assertSame( 3, Sequence::next( 'invoice' ) );
		$this->assertSame( 2, Sequence::next( 'invoice:2026' ) );
	}

	public function test_peek_is_zero_before_any_number_and_then_the_last_taken() {
		$this->assertSame( 0, Sequence::peek( 'invoice' ) );
		Sequence::next( 'invoice' );
		Sequence::next( 'invoice' );
		$this->assertSame( 2, Sequence::peek( 'invoice' ) );
		$this->assertSame( 0, Sequence::peek( 'other' ) );
	}

	public function test_raise_to_raises_and_refuses_to_lower() {
		$this->assertTrue( Sequence::raise_to( 'invoice', 100 ) );
		$this->assertSame( 100, Sequence::peek( 'invoice' ) );

		$this->assertFalse( Sequence::raise_to( 'invoice', 50 ) );
		$this->assertFalse( Sequence::raise_to( 'invoice', 100 ) );
		$this->assertFalse( Sequence::raise_to( 'invoice', 0 ) );
		$this->assertSame( 100, Sequence::peek( 'invoice' ) );

		$this->assertSame( 101, Sequence::next( 'invoice' ) );
		$this->assertTrue( Sequence::raise_to( 'invoice', 500 ) );
		$this->assertSame( 501, Sequence::next( 'invoice' ) );
	}

	public function test_parallel_processes_take_every_number_once_with_no_gap() {
		global $wpdb;
		$name     = 'concurrency-' . uniqid();
		$config   = ( getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : '/wordpress-phpunit' ) . '/wp-tests-config.php';
		$start_at = (string) ( microtime( true ) + 1.5 );
		$workers  = array();

		for ( $i = 0; $i < 4; $i++ ) {
			$cmd   = array( PHP_BINARY, __DIR__ . '/fixtures/sequence-worker.php', $config, $wpdb->prefix, $name, '50', $start_at );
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
			$numbers = array_merge( $numbers, array_map( 'intval', preg_split( '/\R/', trim( $out ) ) ) );
		}

		sort( $numbers );
		$this->assertSame( range( 1, 200 ), $numbers );
	}

	public function test_a_rolled_back_transaction_gives_its_number_back() {
		global $wpdb;
		$name = 'rollback-' . uniqid();
		$this->assertSame( 1, Sequence::next( $name ) );

		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 2, Sequence::next( $name ) );
		$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->assertSame( 1, Sequence::peek( $name ) );
		$this->assertSame( 2, Sequence::next( $name ) );
	}

	public function test_next_throws_without_the_table_and_works_after_install() {
		global $wpdb;
		// Drop and create the real table, not the test suite's temporary stand-in.
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		$wpdb->query( 'DROP TABLE ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		try {
			Sequence::next( 'invoice' );
			$this->fail( 'next() issued a number without the table.' );
		} catch ( SequenceUnavailable $e ) {
			$this->assertStringContainsString( 'invoice', $e->getMessage() );
		} finally {
			Sequence::install();
		}

		$this->assertSame( 1, Sequence::next( 'invoice' ) );
	}

	public function test_the_version_check_runs_in_admin_and_cron_only() {
		global $wpdb;
		delete_option( Sequence::VERSION_OPTION );

		$queries = $wpdb->num_queries;
		Plugin::maybe_upgrade();
		$this->assertSame( $queries, $wpdb->num_queries, 'A front-end request ran a query.' );
		$this->assertFalse( get_option( Sequence::VERSION_OPTION ) );

		add_filter( 'wp_doing_cron', '__return_true' );
		Plugin::maybe_upgrade();
		$this->assertSame( Sequence::DB_VERSION, get_option( Sequence::VERSION_OPTION ) );
	}
}
