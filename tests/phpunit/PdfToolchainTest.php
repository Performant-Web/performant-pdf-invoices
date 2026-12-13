<?php
/**
 * The PDF toolchain: the bundled Dompdf makes a PDF, and poppler reads it back.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Vendor\Dompdf\Dompdf;
use Performant\PdfInvoices\Vendor\Dompdf\Options;
use WP_UnitTestCase;

require_once __DIR__ . '/PdfText.php';

/**
 * Covers vendor-prefixed/ (built by bin/prefix) and the PdfText helper. The PDF engine's own tests build on both.
 */
class PdfToolchainTest extends WP_UnitTestCase {

	private const LIBRARIES = PERFPDF_DIR . '/vendor-prefixed/autoload.php';

	/**
	 * Whether the libraries were already loaded before this class asked for them.
	 *
	 * @var bool
	 */
	private static $loaded_before = false;

	/**
	 * The test document, made once.
	 *
	 * @var string
	 */
	private static $pdf = '';

	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::$loaded_before = class_exists( Dompdf::class, false ) || in_array( self::LIBRARIES, get_included_files(), true );
		require_once self::LIBRARIES;
	}

	/**
	 * A small document in the shape of an invoice: header, parties, a table, a total, a footer.
	 *
	 * @return string The PDF's bytes.
	 */
	private static function pdf(): string {
		if ( '' === self::$pdf ) {
			$options = new Options();
			$options->setTempDir( get_temp_dir() );
			$options->setFontCache( get_temp_dir() );
			$options->setIsRemoteEnabled( false );
			$options->setDefaultFont( 'DejaVu Sans' );

			$dompdf = new Dompdf( $options );
			$dompdf->loadHtml(
				'<html><head><meta charset="utf-8"><style>body { font-family: DejaVu Sans; } th { text-align: left; }</style></head><body>'
				. '<h1>Invoice 42</h1>'
				. '<p>Bill to: Zoë Müller, Αθήνα</p>'
				. '<table><thead><tr><th>Product</th><th>Quantity</th><th>Total</th></tr></thead><tbody>'
				. '<tr><td>Widget</td><td>2</td><td>12,50 €</td></tr>'
				. '<tr><td>Gadget</td><td>1</td><td>7,00 €</td></tr>'
				. '</tbody></table>'
				. '<p>Amount due 19,50 €</p>'
				. '<p>Footer text</p>'
				. '</body></html>'
			);
			$dompdf->setPaper( 'A4' );
			$dompdf->render();
			self::$pdf = (string) $dompdf->output();
		}
		return self::$pdf;
	}

	public function test_the_libraries_are_not_loaded_when_the_plugin_boots() {
		// SPEC Must never 6: no PDF code on a request that does not make a PDF.
		$this->assertFalse( self::$loaded_before );
	}

	public function test_dompdf_is_our_prefixed_copy() {
		$this->assertTrue( class_exists( Dompdf::class ) );
		$this->assertFalse( class_exists( 'Dompdf\Dompdf', false ), 'The unprefixed Dompdf must not be loaded.' );
		$this->assertStringStartsWith( PERFPDF_DIR . '/vendor-prefixed/', ( new \ReflectionClass( Dompdf::class ) )->getFileName() );
	}

	public function test_it_makes_a_pdf() {
		$this->assertStringStartsWith( '%PDF-', self::pdf() );
	}

	public function test_pdftotext_reads_the_document_in_order() {
		$text = PdfText::extract( self::pdf() );
		if ( null === $text ) {
			$this->markTestSkipped( 'pdftotext is not in this dev image yet.' );
		}

		$last = -1;
		foreach ( array( 'Invoice 42', 'Zoë Müller, Αθήνα', 'Product', 'Widget', 'Gadget', 'Amount due 19,50 €', 'Footer text' ) as $part ) {
			$at = strpos( $text, $part );
			$this->assertNotFalse( $at, "\"$part\" is missing from the text:\n$text" );
			$this->assertGreaterThan( $last, $at, "\"$part\" is out of order in the text:\n$text" );
			$last = $at;
		}
	}

	public function test_every_font_is_embedded() {
		$fonts = PdfText::fonts( self::pdf() );
		if ( null === $fonts ) {
			$this->markTestSkipped( 'pdffonts is not in this dev image yet.' );
		}

		$this->assertNotEmpty( $fonts );
		foreach ( $fonts as $font ) {
			$this->assertTrue( $font['embedded'], $font['name'] . ' is not embedded.' );
		}
	}
}
