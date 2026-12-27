<?php
/**
 * The e-invoice's budget (SPEC §8, F10; #216): a 10-line invoice's XML under 100 ms and 8 MB, a 200-line one under 1 s.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Einvoice\UblInvoice;
use Performant\PdfInvoices\Einvoice\UblRules;
use WP_UnitTestCase;

/**
 * Median of 5 builds of a hand-made record, so it measures UblInvoice and not WooCommerce.
 *
 * @group budget
 */
class EinvoiceBudgetTest extends WP_UnitTestCase {

	private const RUNS = 5;

	public function test_ten_lines_under_100_ms_and_8_mb() {
		$record = $this->record( 10 );
		UblInvoice::xml( $record ); // Warm up: the classes load.

		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage(); // PHP 8.2+: the peak since here, not the suite's.
		}
		$before = memory_get_usage();
		$median = $this->median_ms( $record );
		$used   = max( 0, memory_get_peak_usage() - $before );

		fwrite( STDERR, sprintf( "\nUBL 10 lines: median %.1f ms, peak +%.1f MB\n", $median, $used / 1048576 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertLessThan( 100, $median );
		$this->assertLessThan( 8 * 1048576, $used );
	}

	public function test_two_hundred_lines_under_1_s() {
		$record = $this->record( 200 );
		UblInvoice::xml( $record );

		$median = $this->median_ms( $record );

		fwrite( STDERR, sprintf( "\nUBL 200 lines: median %.1f ms\n", $median ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertLessThan( 1000, $median );
		$this->assertSame( array(), UblRules::check( UblInvoice::xml( $record ) ) );
	}

	/**
	 * Median build time in milliseconds.
	 *
	 * @param array<string, mixed> $record Record.
	 */
	private function median_ms( array $record ): float {
		$times = array();
		for ( $i = 0; $i < self::RUNS; $i++ ) {
			$start = hrtime( true );
			UblInvoice::xml( $record );
			$times[] = ( hrtime( true ) - $start ) / 1e6;
		}
		sort( $times );
		return $times[ intdiv( self::RUNS, 2 ) ];
	}

	/**
	 * A record with n lines of 10.00, 10% tax.
	 *
	 * @param int $n Lines.
	 * @return array<string, mixed>
	 */
	private function record( int $n ): array {
		$record = UblRulesTest::record();
		$net    = number_format( 10 * $n, 2, '.', '' );
		$tax    = number_format( $n, 2, '.', '' );
		$lines  = array();
		for ( $i = 1; $i <= $n; $i++ ) {
			$lines[] = UblRulesTest::line( "Item $i", 1, '10.00' );
		}
		$record['data']['lines']       = $lines;
		$record['data']['amounts']     = UblRulesTest::amounts( $net, '0.00', $tax, number_format( 11 * $n, 2, '.', '' ) );
		$record['data']['tax_summary'] = array( UblRulesTest::tax_row( $net, $tax ) );
		return $record;
	}
}
