<?php
/**
 * Which scripts the PDF's fonts cover (#28; F5, Must never 4).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Fonts;
use Performant\PdfInvoices\Pdf;
use Performant\PdfInvoices\Template;
use WP_UnitTestCase;

/**
 * Covers src/Fonts.php.
 */
class FontsTest extends WP_UnitTestCase {

	/**
	 * Two Latin letters and an emoji, which no bundled font has.
	 */
	private const PARTLY_MISSING = 'ab 😀';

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

	public function test_every_script_is_covered_with_the_fallback_font() {
		foreach ( Fonts::coverage() as $script => $result ) {
			$this->assertSame( 0, $result['missing'], $script );
		}
	}

	public function test_missing_lists_only_what_no_font_has() {
		$this->assertSame( array( 0x1F600 ), Fonts::missing( "Zoë 北 서울 שלום\t😀 😀" ) );
	}

	public function test_a_cjk_invoice_prints_every_name_with_the_fallback_embedded() {
		$pdf  = Pdf::render( Template::html( RtlTest::fixture( 'invoice-cjk-fonts' ) ) );
		$text = PdfText::extract( $pdf );
		if ( null === $text ) {
			$this->markTestSkipped( 'pdftotext is not in this dev image.' );
		}
		foreach ( RtlTest::expected( 'invoice-cjk-fonts' ) as $name ) {
			$this->assertStringContainsString( $name, $text );
		}

		$fallback = array_filter( (array) PdfText::fonts( $pdf ), static fn( array $font ): bool => str_contains( $font['name'], 'DroidSansFallback' ) );
		$this->assertNotEmpty( $fallback, 'Droid Sans Fallback is not in the PDF.' );
		foreach ( $fallback as $font ) {
			$this->assertTrue( $font['embedded'] );
		}

		$stats = Pdf::last_stats();
		fwrite( STDERR, sprintf( "\nCJK fixture: %d ms, %.1f MB peak\n", $stats['ms'], $stats['peak_bytes'] / MB_IN_BYTES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	}

	public function test_a_character_no_font_has_is_logged_once_and_the_pdf_still_prints() {
		$logger = new class() extends \WC_Logger {
			/**
			 * The lines logged.
			 *
			 * @var array<int, array{string, string}>
			 */
			public array $lines = array();

			/**
			 * Records a line instead of writing it.
			 *
			 * @param string               $level   Level.
			 * @param string               $message Message.
			 * @param array<string, mixed> $context Context.
			 */
			public function log( $level, $message, $context = array() ) {
				$this->lines[] = array( (string) $context['source'], (string) $message );
			}
		};
		$use    = static fn() => $logger;
		add_filter( 'woocommerce_logging_class', $use );

		$doc                     = RtlTest::fixture( 'invoice-cjk-fonts' );
		$doc['lines'][0]['name'] = 'Smile 😀 mug 😀';
		$pdf                     = Pdf::render( Template::html( $doc ), 'A4', 4242 );
		remove_filter( 'woocommerce_logging_class', $use );

		$this->assertStringStartsWith( '%PDF-', $pdf );
		$this->assertSame( array( array( 'performant-pdf-invoices', 'Order 4242: 1 characters have no font: U+1F600' ) ), $logger->lines );
	}
}
