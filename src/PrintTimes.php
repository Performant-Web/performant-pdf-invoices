<?php
/**
 * Recent print times: defer checkout invoices while this site's prints are over budget (SPEC §7 PDF engine, §8).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Keeps the last few invoice print times, in milliseconds, in one option that is never autoloaded. The site is slow
 * when enough are recorded and their median is over SPEC §8's typical invoice budget; the median, so one cold-cache
 * print doesn't switch it. Deferred prints are recorded too, so a site whose prints get faster stops deferring.
 */
final class PrintTimes {

	public const OPTION = 'perfpdf_print_times';

	/**
	 * How many print times are kept.
	 */
	public const KEEP = 5;

	/**
	 * How many must be recorded before the site can be slow.
	 */
	public const MIN = 3;

	/**
	 * SPEC §8: a typical 10-line invoice prints in under 300 ms.
	 */
	public const BUDGET_MS = 300;

	/**
	 * Record one print's time. Never throws: it runs on the email path (Must never 2).
	 *
	 * @param int $ms The print's time in milliseconds.
	 */
	public static function record( int $ms ): void {
		try {
			$times   = self::all();
			$times[] = max( 0, $ms );
			update_option( self::OPTION, array_slice( $times, -self::KEEP ), false );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * The recorded times, oldest first; an unreadable option is empty.
	 *
	 * @return int[]
	 */
	public static function all(): array {
		$times = get_option( self::OPTION, array() );
		if ( ! is_array( $times ) ) {
			return array();
		}
		return array_values( array_map( 'intval', array_filter( $times, 'is_numeric' ) ) );
	}

	/**
	 * The median of the recorded times, or null when there are none.
	 */
	public static function median(): ?int {
		$times = self::all();
		$count = count( $times );
		if ( 0 === $count ) {
			return null;
		}
		sort( $times );
		$mid = intdiv( $count, 2 );
		return 1 === $count % 2 ? $times[ $mid ] : (int) round( ( $times[ $mid - 1 ] + $times[ $mid ] ) / 2 );
	}

	/**
	 * Whether this site's recent prints are over budget: at least MIN recorded and their median over the limit.
	 */
	public static function slow(): bool {
		if ( count( self::all() ) < self::MIN ) {
			return false;
		}
		/**
		 * The median print time, in milliseconds, over which checkout invoices are printed in the background.
		 *
		 * @param int $limit 300 (SPEC §8's typical invoice).
		 */
		$limit = (int) apply_filters( 'perfpdf_defer_after_ms', self::BUDGET_MS );
		return self::median() > $limit;
	}
}
