<?php
/**
 * Which writing systems the PDF's fonts can print (SPEC F5, Must never 4).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

use Performant\PdfInvoices\Vendor\FontLib\Font;

/**
 * The fonts the PDF prints with, their fallback order, and which characters they lack: reads the fonts' character maps
 * with the bundled php-font-lib. Called only when the Status tab renders or a PDF is made, so the libraries never load
 * on a front-end page (Must never 6).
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
	 * Each font's code points, by file, once per request.
	 *
	 * @var array<string, array<int, true>>
	 */
	private static array $maps = array();

	/**
	 * The templates' font-family list, in fallback order: Dompdf picks, per character, the first that has it.
	 */
	public const FAMILIES = array( 'DejaVu Sans', 'Droid Sans Fallback' );

	/**
	 * The font files the PDF prints with: DejaVu Sans, regular and bold (Dompdf's own), then Droid Sans Fallback.
	 *
	 * @return list<string> Absolute paths.
	 */
	public static function files(): array {
		$dir = PERFPDF_DIR . '/vendor-prefixed/dompdf/dompdf/lib/fonts/';
		return array( $dir . 'DejaVuSans.ttf', $dir . 'DejaVuSans-Bold.ttf', self::dir() . '/DroidSansFallback.ttf' );
	}

	/**
	 * The folder of the bundled fonts, Dompdf's font directory: its installed-fonts.json registers the fallback family
	 * for every weight and style (the font has one, and a bold CJK name still needs glyphs), so nothing is written at
	 * render time.
	 */
	public static function dir(): string {
		return PERFPDF_DIR . '/assets/fonts';
	}

	/**
	 * The code points in a text that no font in the list has (white space and control characters aside), in the
	 * order they first appear.
	 *
	 * @param string $text UTF-8 text.
	 * @return list<int>
	 */
	public static function missing( string $text ): array {
		$points = self::code_points( $text );
		// Font by font, so a document DejaVu Sans covers never loads the fallback font's large map.
		foreach ( self::files() as $file ) {
			if ( array() === $points ) {
				break;
			}
			$points = array_diff_key( $points, self::font_map( $file ) );
		}
		return array_keys( $points );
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
			if ( ! preg_match( '/[\s\p{Cc}]/u', (string) $char ) ) {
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
		$map = array();
		foreach ( self::files() as $file ) {
			$map += self::font_map( $file );
		}
		return $map;
	}

	/**
	 * The code points one font maps to a glyph, read once per request.
	 *
	 * @param string $file Absolute path to the font.
	 * @return array<int, true>
	 */
	private static function font_map( string $file ): array {
		if ( isset( self::$maps[ $file ] ) ) {
			return self::$maps[ $file ];
		}
		require_once PERFPDF_DIR . '/vendor-prefixed/autoload.php';

		$map  = array();
		$font = is_readable( $file ) ? Font::load( $file ) : null;
		if ( $font ) {
			foreach ( (array) $font->getUnicodeCharMap() as $point => $glyph ) {
				if ( $glyph > 0 ) {
					$map[ (int) $point ] = true;
				}
			}
			$font->close();
		}
		self::$maps[ $file ] = $map;
		return $map;
	}
}
