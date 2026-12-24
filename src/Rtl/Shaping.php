<?php
/**
 * Arabic joining for the PDF engine (SPEC F6, Must never 4): each Arabic letter in the joined presentation form its
 * neighbours give it, and lam-alef as one ligature.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Rtl;

/**
 * Dompdf draws one glyph per character and never joins Arabic letters, so this class maps them to U+FB50–U+FDFF and
 * U+FE70–U+FEFF before Dompdf sees them. Called only by Order::line() through Rtl::html(), never on a front-end load.
 */
final class Shaping {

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
}
