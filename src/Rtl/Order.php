<?php
/**
 * Visual order for one line of text (SPEC F6, Must never 4): the bidirectional runs an invoice needs, and mirrored
 * brackets.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Rtl;

/**
 * Dompdf lays text out left to right, so each right-to-left run must be reversed here. Strong letters, numbers with
 * their separators and currency signs, neutrals between them, and mirrored brackets follow the Unicode bidirectional
 * algorithm's rules for the runs an invoice has. Explicit embeddings and isolates are not handled.
 */
final class Order {

	/**
	 * Hebrew, Arabic and their presentation forms.
	 */
	private const RTL_LETTERS = '/[\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFF}]/u';

	/**
	 * Brackets that swap when they sit in right-to-left text.
	 */
	private const MIRRORS = array(
		'(' => ')',
		')' => '(',
		'[' => ']',
		']' => '[',
		'{' => '}',
		'}' => '{',
		'<' => '>',
		'>' => '<',
		'«' => '»',
		'»' => '«',
	);

	/**
	 * One line of text, shaped and in visual (left-to-right drawing) order.
	 *
	 * @param string $text Logical-order UTF-8 text.
	 * @param bool   $rtl  Whether the base direction is right to left.
	 */
	public static function line( string $text, bool $rtl ): string {
		$chars  = mb_str_split( Shaping::shape( $text ), 1, 'UTF-8' );
		$levels = self::levels( self::types( $chars ), $rtl );

		for ( $level = max( array_merge( array( 0 ), $levels ) ); $level > 0; $level-- ) {
			$chars  = self::reverse_runs( $chars, $levels, $level );
			$levels = self::reverse_runs( $levels, $levels, $level );
		}
		foreach ( $chars as $i => $char ) {
			if ( 1 === $levels[ $i ] % 2 && isset( self::MIRRORS[ $char ] ) ) {
				$chars[ $i ] = self::MIRRORS[ $char ];
			}
		}
		return implode( '', $chars );
	}

	/**
	 * Whether the text holds any Hebrew or Arabic letter, in logical or presentation form.
	 *
	 * @param string $text UTF-8 text.
	 */
	public static function has_rtl_letters( string $text ): bool {
		return 1 === preg_match( self::RTL_LETTERS, $text );
	}

	/**
	 * Each character's bidirectional type: R, L, EN (digits and what belongs to a number) or N (neutral).
	 *
	 * @param string[] $chars Characters.
	 * @return list<string>
	 */
	private static function types( array $chars ): array {
		$types = array();
		foreach ( $chars as $char ) {
			if ( preg_match( self::RTL_LETTERS, $char ) ) {
				$types[] = preg_match( '/[\x{0660}-\x{0669}\x{06F0}-\x{06F9}]/u', $char ) ? 'EN' : 'R';
			} elseif ( preg_match( '/\d/u', $char ) ) {
				$types[] = 'EN';
			} elseif ( preg_match( '/[\p{L}\p{M}]/u', $char ) ) {
				$types[] = 'L';
			} else {
				$types[] = 'N';
			}
		}
		$count = count( $types );
		for ( $i = 1; $i < $count - 1; $i++ ) {
			// A separator between two digits is part of the number: 1,234.50 or 12:30 or 2026-12-01.
			if ( 'N' === $types[ $i ] && 'EN' === $types[ $i - 1 ] && 'EN' === $types[ $i + 1 ] && preg_match( '#^[.,:/\-]$#', $chars[ $i ] ) ) {
				$types[ $i ] = 'EN';
			}
		}
		foreach ( $chars as $i => $char ) {
			// Currency signs and % next to a number go with it.
			if ( 'N' === $types[ $i ] && preg_match( '/^[\p{Sc}%#+]$/u', $char ) && ( 'EN' === ( $types[ $i - 1 ] ?? '' ) || 'EN' === ( $types[ $i + 1 ] ?? '' ) ) ) {
				$types[ $i ] = 'EN';
			}
		}
		return $types;
	}

	/**
	 * Each character's embedding level: even is left to right, odd right to left.
	 *
	 * @param string[] $types The types from types().
	 * @param bool     $rtl   Whether the base direction is right to left.
	 * @return list<int>
	 */
	private static function levels( array $types, bool $rtl ): array {
		$base   = $rtl ? 1 : 0;
		$strong = $rtl ? 'R' : 'L';
		// A number after left-to-right letters is part of them; after right-to-left ones it stays a number.
		foreach ( $types as $i => $type ) {
			if ( 'L' === $type || 'R' === $type ) {
				$strong = $type;
			} elseif ( 'EN' === $type && 'L' === $strong ) {
				$types[ $i ] = 'L';
			}
		}
		$types = self::resolve_neutrals( $types, $rtl ? 'R' : 'L' );

		$levels = array();
		foreach ( $types as $type ) {
			if ( 'L' === $type ) {
				$levels[] = $rtl ? 2 : 0;
			} elseif ( 'R' === $type ) {
				$levels[] = 1;
			} else {
				$levels[] = 2; // A number: left to right inside right-to-left text.
			}
		}
		return 0 === $base ? $levels : array_map( static fn( int $l ): int => max( 1, $l ), $levels );
	}

	/**
	 * Neutrals between two runs of the same direction take it (numbers count as right to left here); any other
	 * neutral takes the base direction.
	 *
	 * @param string[] $types Types with numbers resolved.
	 * @param string   $base  L or R.
	 * @return list<string>
	 */
	private static function resolve_neutrals( array $types, string $base ): array {
		$count = count( $types );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( 'N' !== $types[ $i ] ) {
				continue;
			}
			$end = $i;
			while ( $end < $count && 'N' === $types[ $end ] ) {
				++$end;
			}
			$before = $i > 0 ? self::direction( $types[ $i - 1 ] ) : $base;
			$after  = $end < $count ? self::direction( $types[ $end ] ) : $base;
			$type   = $before === $after ? $before : $base;
			for ( $j = $i; $j < $end; $j++ ) {
				$types[ $j ] = $type;
			}
			$i = $end - 1;
		}
		return array_values( $types );
	}

	/**
	 * The direction a type counts as for its neighbours.
	 *
	 * @param string $type L, R or EN.
	 */
	private static function direction( string $type ): string {
		return 'L' === $type ? 'L' : 'R';
	}

	/**
	 * Reverses every run of items whose level is $level or higher.
	 *
	 * @param array<int, mixed> $items  The characters or the levels.
	 * @param int[]             $levels The levels, in the same order as $items.
	 * @param int               $level  The lowest level reversed.
	 * @return list<mixed>
	 */
	private static function reverse_runs( array $items, array $levels, int $level ): array {
		$out = array();
		$run = array();
		foreach ( $items as $i => $item ) {
			if ( $levels[ $i ] >= $level ) {
				$run[] = $item;
				continue;
			}
			array_push( $out, ...array_reverse( $run ) );
			$run   = array();
			$out[] = $item;
		}
		array_push( $out, ...array_reverse( $run ) );
		return $out;
	}
}
