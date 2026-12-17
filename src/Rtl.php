<?php
/**
 * Right-to-left text for the PDF engine (SPEC F6, Must never 4).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Dompdf lays every text run out left to right and draws one glyph per character, so Hebrew and Arabic come out
 * mirrored and Arabic letters unjoined. This class runs on the document's HTML before Dompdf: it maps Arabic letters
 * to their joined presentation forms (U+FB50–U+FDFF, U+FE70–U+FEFF) and puts each text run containing right-to-left
 * letters in visual order with the rules of the Unicode bidirectional algorithm an invoice needs: strong letters,
 * numbers with their separators and currency signs, neutrals between them, and mirrored brackets. Explicit embeddings
 * and isolates (U+202A–U+202E, U+2066–U+2069) are not handled.
 */
final class Rtl {

	/**
	 * Hebrew, Arabic and their presentation forms.
	 */
	private const RTL_LETTERS = '/[\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFF}]/u';

	/**
	 * Arabic letter => its forms: isolated, final, initial, medial. Two forms: the letter joins only to the one
	 * before it (it is right-joining).
	 */
	private const FORMS = array(
		0x0621 => array( 0xFE80 ),
		0x0622 => array( 0xFE81, 0xFE82 ),
		0x0623 => array( 0xFE83, 0xFE84 ),
		0x0624 => array( 0xFE85, 0xFE86 ),
		0x0625 => array( 0xFE87, 0xFE88 ),
		0x0626 => array( 0xFE89, 0xFE8A, 0xFE8B, 0xFE8C ),
		0x0627 => array( 0xFE8D, 0xFE8E ),
		0x0628 => array( 0xFE8F, 0xFE90, 0xFE91, 0xFE92 ),
		0x0629 => array( 0xFE93, 0xFE94 ),
		0x062A => array( 0xFE95, 0xFE96, 0xFE97, 0xFE98 ),
		0x062B => array( 0xFE99, 0xFE9A, 0xFE9B, 0xFE9C ),
		0x062C => array( 0xFE9D, 0xFE9E, 0xFE9F, 0xFEA0 ),
		0x062D => array( 0xFEA1, 0xFEA2, 0xFEA3, 0xFEA4 ),
		0x062E => array( 0xFEA5, 0xFEA6, 0xFEA7, 0xFEA8 ),
		0x062F => array( 0xFEA9, 0xFEAA ),
		0x0630 => array( 0xFEAB, 0xFEAC ),
		0x0631 => array( 0xFEAD, 0xFEAE ),
		0x0632 => array( 0xFEAF, 0xFEB0 ),
		0x0633 => array( 0xFEB1, 0xFEB2, 0xFEB3, 0xFEB4 ),
		0x0634 => array( 0xFEB5, 0xFEB6, 0xFEB7, 0xFEB8 ),
		0x0635 => array( 0xFEB9, 0xFEBA, 0xFEBB, 0xFEBC ),
		0x0636 => array( 0xFEBD, 0xFEBE, 0xFEBF, 0xFEC0 ),
		0x0637 => array( 0xFEC1, 0xFEC2, 0xFEC3, 0xFEC4 ),
		0x0638 => array( 0xFEC5, 0xFEC6, 0xFEC7, 0xFEC8 ),
		0x0639 => array( 0xFEC9, 0xFECA, 0xFECB, 0xFECC ),
		0x063A => array( 0xFECD, 0xFECE, 0xFECF, 0xFED0 ),
		0x0641 => array( 0xFED1, 0xFED2, 0xFED3, 0xFED4 ),
		0x0642 => array( 0xFED5, 0xFED6, 0xFED7, 0xFED8 ),
		0x0643 => array( 0xFED9, 0xFEDA, 0xFEDB, 0xFEDC ),
		0x0644 => array( 0xFEDD, 0xFEDE, 0xFEDF, 0xFEE0 ),
		0x0645 => array( 0xFEE1, 0xFEE2, 0xFEE3, 0xFEE4 ),
		0x0646 => array( 0xFEE5, 0xFEE6, 0xFEE7, 0xFEE8 ),
		0x0647 => array( 0xFEE9, 0xFEEA, 0xFEEB, 0xFEEC ),
		0x0648 => array( 0xFEED, 0xFEEE ),
		0x0649 => array( 0xFEEF, 0xFEF0 ),
		0x064A => array( 0xFEF1, 0xFEF2, 0xFEF3, 0xFEF4 ),
		0x067E => array( 0xFB56, 0xFB57, 0xFB58, 0xFB59 ),
		0x0686 => array( 0xFB7A, 0xFB7B, 0xFB7C, 0xFB7D ),
		0x0698 => array( 0xFB8A, 0xFB8B ),
		0x06A9 => array( 0xFB8E, 0xFB8F, 0xFB90, 0xFB91 ),
		0x06AF => array( 0xFB92, 0xFB93, 0xFB94, 0xFB95 ),
		0x06CC => array( 0xFBFC, 0xFBFD, 0xFBFE, 0xFBFF ),
	);

	/**
	 * Lam followed by these alefs => the ligature's isolated and final form.
	 */
	private const LAM_ALEF = array(
		0x0622 => array( 0xFEF5, 0xFEF6 ),
		0x0623 => array( 0xFEF7, 0xFEF8 ),
		0x0625 => array( 0xFEF9, 0xFEFA ),
		0x0627 => array( 0xFEFB, 0xFEFC ),
	);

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
	 * The HTML with every text run that holds right-to-left letters shaped and put in visual order, and, in a
	 * right-to-left document, table columns mirrored. The style sheet and the title are left alone.
	 *
	 * @param string $html The document's HTML.
	 * @param bool   $rtl  Whether the document's direction is right to left (the paragraphs' base direction).
	 */
	public static function html( string $html, bool $rtl ): string {
		if ( $rtl ) {
			$html = self::mirror_columns( $html );
		}
		if ( ! preg_match( self::RTL_LETTERS, $html ) ) {
			return $html;
		}
		$body = strpos( $html, '<body' );
		$head = false === $body ? '' : substr( $html, 0, $body );
		$rest = false === $body ? $html : substr( $html, $body );

		return $head . (string) preg_replace_callback(
			'/>([^<]+)</u',
			static function ( array $m ) use ( $rtl ): string {
				if ( ! preg_match( self::RTL_LETTERS, $m[1] ) ) {
					return $m[0];
				}
				$text = html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				return '>' . htmlspecialchars( self::line( $text, $rtl ), ENT_NOQUOTES, 'UTF-8' ) . '<';
			},
			$rest
		);
	}

	/**
	 * Every table row's cells in reverse order: Dompdf lays table columns out left to right whatever the direction.
	 *
	 * @param string $html The document's HTML.
	 */
	private static function mirror_columns( string $html ): string {
		$dom = new \DOMDocument();
		// The XML declaration makes libxml read the HTML as UTF-8 whatever its meta tags say.
		if ( ! @$dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- HTML5 tags libxml does not know are fine here.
			return $html;
		}
		foreach ( iterator_to_array( $dom->getElementsByTagName( 'tr' ) ) as $row ) {
			$cells = array();
			foreach ( iterator_to_array( $row->childNodes ) as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM's own property.
				if ( $child instanceof \DOMElement && in_array( strtolower( $child->nodeName ), array( 'td', 'th' ), true ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM's own property.
					$cells[] = $row->removeChild( $child );
				}
			}
			foreach ( array_reverse( $cells ) as $cell ) {
				$row->appendChild( $cell );
			}
		}
		return "<!DOCTYPE html>\n" . $dom->saveHTML( $dom->documentElement ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM's own property.
	}

	/**
	 * One line of text, shaped and in visual (left-to-right drawing) order.
	 *
	 * @param string $text Logical-order UTF-8 text.
	 * @param bool   $rtl  Whether the base direction is right to left.
	 */
	public static function line( string $text, bool $rtl ): string {
		$chars  = mb_str_split( self::shape( $text ), 1, 'UTF-8' );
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
	 * Arabic letters in their joined forms, lam-alef as one ligature; everything else unchanged.
	 *
	 * @param string $text Logical-order UTF-8 text.
	 */
	public static function shape( string $text ): string {
		$points = array_map( 'mb_ord', mb_str_split( $text, 1, 'UTF-8' ) );
		$out    = array();
		$count  = count( $points );
		for ( $i = 0; $i < $count; $i++ ) {
			$point = $points[ $i ];
			if ( ! isset( self::FORMS[ $point ] ) ) {
				$out[] = $point;
				continue;
			}
			$before = self::joins_forward( $points, $i );
			$next   = self::next_letter( $points, $i );
			if ( 0x0644 === $point && null !== $next && isset( self::LAM_ALEF[ $points[ $next ] ] ) && $next === $i + 1 ) {
				$out[] = self::LAM_ALEF[ $points[ $next ] ][ $before ? 1 : 0 ];
				++$i;
				continue;
			}
			$after = 4 === count( self::FORMS[ $point ] ) && null !== $next
				&& ( isset( self::FORMS[ $points[ $next ] ] ) || 0x0640 === $points[ $next ] );
			$forms = self::FORMS[ $point ];
			$out[] = $forms[ ( $before ? 1 : 0 ) + ( $after ? 2 : 0 ) ] ?? $forms[ $before ? 1 : 0 ] ?? $forms[0];
		}
		return implode( '', array_map( 'mb_chr', $out ) );
	}

	/**
	 * Whether the letter before $i (marks skipped) joins to the letter after it: a dual-joining letter or tatweel.
	 *
	 * @param int[] $points Code points.
	 * @param int   $i      Position of the current letter.
	 */
	private static function joins_forward( array $points, int $i ): bool {
		for ( $j = $i - 1; $j >= 0; $j-- ) {
			if ( ! self::is_mark( $points[ $j ] ) ) {
				return 0x0640 === $points[ $j ] || 4 === count( self::FORMS[ $points[ $j ] ] ?? array() );
			}
		}
		return false;
	}

	/**
	 * Position of the next character after $i that is not a combining mark, or null at the end.
	 *
	 * @param int[] $points Code points.
	 * @param int   $i      Position of the current letter.
	 */
	private static function next_letter( array $points, int $i ): ?int {
		$count = count( $points );
		for ( $j = $i + 1; $j < $count; $j++ ) {
			if ( ! self::is_mark( $points[ $j ] ) ) {
				return $j;
			}
		}
		return null;
	}

	/**
	 * Arabic vowel marks, which sit on a letter and do not break the joining.
	 *
	 * @param int $point A code point.
	 */
	private static function is_mark( int $point ): bool {
		return ( $point >= 0x064B && $point <= 0x065F ) || 0x0670 === $point;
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
