<?php
/**
 * Which writing systems the PDF's fonts can print (SPEC F5, Must never 4).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

use Performant\PdfInvoices\Vendor\FontLib\Font;

/**
 * Reads the character maps of the fonts the PDF uses with the bundled php-font-lib and checks a sample string per
 * script against them. Called only when the Status tab renders, so the libraries load in that admin request only
 * (Must never 6).
 */
final class Fonts {

	/**
	 * One sample per script SPEC Must never 4 names.
	 */
	public const SAMPLES = array(
		'latin'    => 'Zoë Müller, Łódź, Ærø, Ñandú',
		'greek'    => 'Αθήνα',
		'cyrillic' => 'Москва',
		'hebrew'   => 'ירושלים',
		'arabic'   => 'القاهرة',
		'chinese'  => '北京',
		'japanese' => 'とうきょう',
		'korean'   => '서울',
	);

	/**
	 * The code points the fonts map, merged, once per request.
	 *
	 * @var array<int, true>|null
	 */
	private static ?array $map = null;

	/**
	 * The font files the PDF prints with: DejaVu Sans, regular and bold (the default template's font).
	 *
	 * @return list<string> Absolute paths.
	 */
	public static function files(): array {
		$dir = PERFPDF_DIR . '/vendor-prefixed/dompdf/dompdf/lib/fonts/';
		return array( $dir . 'DejaVuSans.ttf', $dir . 'DejaVuSans-Bold.ttf' );
	}

	/**
	 * The script names, translated, in table order.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'latin'    => __( 'Latin', 'performant-pdf-invoices' ),
			'greek'    => __( 'Greek', 'performant-pdf-invoices' ),
			'cyrillic' => __( 'Cyrillic', 'performant-pdf-invoices' ),
			'hebrew'   => __( 'Hebrew', 'performant-pdf-invoices' ),
			'arabic'   => __( 'Arabic', 'performant-pdf-invoices' ),
			'chinese'  => __( 'Chinese', 'performant-pdf-invoices' ),
			'japanese' => __( 'Japanese', 'performant-pdf-invoices' ),
			'korean'   => __( 'Korean', 'performant-pdf-invoices' ),
		);
	}

	/**
	 * Each sample's result: how many of its distinct characters (white space aside) none of the fonts has.
	 *
	 * @param array<string, string> $samples Script => sample text.
	 * @return array<string, array{sample: string, missing: int, total: int}>
	 */
	public static function coverage( array $samples = self::SAMPLES ): array {
		$map    = self::map();
		$result = array();
		foreach ( $samples as $script => $sample ) {
			$points            = self::code_points( $sample );
			$result[ $script ] = array(
				'sample'  => $sample,
				'missing' => count( array_diff_key( $points, $map ) ),
				'total'   => count( $points ),
			);
		}
		return $result;
	}

	/**
	 * The distinct code points in a string, white space left out, as keys.
	 *
	 * @param string $text UTF-8 text.
	 * @return array<int, true>
	 */
	private static function code_points( string $text ): array {
		$points = array();
		foreach ( (array) preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY ) as $char ) {
			if ( ! preg_match( '/\s/u', (string) $char ) ) {
				$points[ self::code_point( (string) $char ) ] = true;
			}
		}
		return $points;
	}

	/**
	 * One character's code point: UTF-32BE is the code point as four bytes (WordPress polyfills mb_ord() only from 7.1).
	 *
	 * @param string $char One UTF-8 character.
	 */
	private static function code_point( string $char ): int {
		$bytes = unpack( 'N', (string) mb_convert_encoding( $char, 'UTF-32BE', 'UTF-8' ) );
		return is_array( $bytes ) ? (int) $bytes[1] : 0;
	}

	/**
	 * Every code point any of the fonts maps to a glyph.
	 *
	 * @return array<int, true>
	 */
	private static function map(): array {
		if ( null !== self::$map ) {
			return self::$map;
		}
		require_once PERFPDF_DIR . '/vendor-prefixed/autoload.php';

		$map = array();
		foreach ( self::files() as $file ) {
			if ( ! is_readable( $file ) ) {
				continue;
			}
			$font = Font::load( $file );
			if ( ! $font ) {
				continue;
			}
			foreach ( (array) $font->getUnicodeCharMap() as $point => $glyph ) {
				if ( $glyph > 0 ) {
					$map[ (int) $point ] = true;
				}
			}
			$font->close();
		}
		self::$map = $map;
		return $map;
	}
}
