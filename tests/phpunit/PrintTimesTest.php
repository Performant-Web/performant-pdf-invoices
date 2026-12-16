<?php
/**
 * Recent print times: the site is slow when the median of its last prints is over SPEC §8's budget (#130).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\PrintTimes;
use WP_UnitTestCase;

/**
 * Covers src/PrintTimes.php.
 */
class PrintTimesTest extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( PrintTimes::OPTION );
		remove_all_filters( 'perfpdf_defer_after_ms' );
		parent::tear_down();
	}

	public function test_keeps_only_the_last_five() {
		foreach ( array( 1, 2, 3, 4, 5, 6, 7 ) as $ms ) {
			PrintTimes::record( $ms );
		}

		$this->assertSame( array( 3, 4, 5, 6, 7 ), PrintTimes::all() );
		$this->assertSame( 5, PrintTimes::median() );
	}

	public function test_not_slow_with_fewer_than_three() {
		PrintTimes::record( 5000 );
		PrintTimes::record( 5000 );

		$this->assertFalse( PrintTimes::slow() );
		PrintTimes::record( 5000 );
		$this->assertTrue( PrintTimes::slow() );
	}

	public function test_slow_when_the_median_is_301_not_300() {
		foreach ( array( 100, 2000, 300, 50, 900 ) as $ms ) {
			PrintTimes::record( $ms );
		}
		$this->assertSame( 300, PrintTimes::median() );
		$this->assertFalse( PrintTimes::slow(), 'A median of 300 ms is within budget.' );

		delete_option( PrintTimes::OPTION );
		foreach ( array( 100, 2000, 301, 50, 900 ) as $ms ) {
			PrintTimes::record( $ms );
		}
		$this->assertSame( 301, PrintTimes::median() );
		$this->assertTrue( PrintTimes::slow(), 'One cold print does not switch it, but a median of 301 ms does.' );
	}

	public function test_the_filter_changes_the_limit() {
		foreach ( array( 200, 200, 200 ) as $ms ) {
			PrintTimes::record( $ms );
		}
		$this->assertFalse( PrintTimes::slow() );

		add_filter( 'perfpdf_defer_after_ms', static fn() => 150 );
		$this->assertTrue( PrintTimes::slow() );
	}

	public function test_the_option_is_not_autoloaded() {
		global $wpdb;
		PrintTimes::record( 120 );

		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", PrintTimes::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertContains( $autoload, array( 'no', 'off' ) );
	}

	public function test_no_prints_or_an_unreadable_option_is_not_slow() {
		$this->assertNull( PrintTimes::median() );
		$this->assertFalse( PrintTimes::slow() );

		update_option( PrintTimes::OPTION, 'garbage', false );
		$this->assertSame( array(), PrintTimes::all() );
		$this->assertFalse( PrintTimes::slow() );
		PrintTimes::record( 80 );
		$this->assertSame( array( 80 ), PrintTimes::all() );
	}
}
