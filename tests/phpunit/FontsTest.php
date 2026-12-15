<?php
/**
 * Which scripts the PDF's fonts cover (#28; F5, Must never 4).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Fonts;
use WP_UnitTestCase;

/**
 * Covers src/Fonts.php.
 */
class FontsTest extends WP_UnitTestCase {

	/**
	 * Two Latin letters and one Han character, which DejaVu Sans does not have.
	 */
	private const PARTLY_MISSING = 'ab 北';

	public function test_the_bundled_fonts_exist() {
		foreach ( Fonts::files() as $file ) {
			$this->assertFileIsReadable( $file );
		}
	}

	public function test_dejavu_covers_latin_greek_and_cyrillic() {
		$coverage = Fonts::coverage();

		foreach ( array( 'latin', 'greek', 'cyrillic' ) as $script ) {
			$this->assertSame( 0, $coverage[ $script ]['missing'], $script );
			$this->assertGreaterThan( 0, $coverage[ $script ]['total'], $script );
		}
	}

	public function test_every_script_has_a_label_and_a_result() {
		$coverage = Fonts::coverage();

		$this->assertSame( array( 'latin', 'greek', 'cyrillic', 'hebrew', 'arabic', 'chinese', 'japanese', 'korean' ), array_keys( Fonts::labels() ) );
		$this->assertSame( array_keys( Fonts::labels() ), array_keys( $coverage ) );
	}

	public function test_a_character_the_fonts_lack_is_counted() {
		$coverage = Fonts::coverage( array( 'mixed' => self::PARTLY_MISSING ) );

		$this->assertSame(
			array(
				'sample'  => self::PARTLY_MISSING,
				'missing' => 1,
				'total'   => 3,
			),
			$coverage['mixed']
		);
	}
}
