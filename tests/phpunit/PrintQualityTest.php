<?php
/**
 * Print quality (SPEC §11 decision 3b, §9 "Print quality"): page size, margins and vector text on the fixtures.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Fonts;
use Performant\PdfInvoices\Pdf;
use Performant\PdfInvoices\Template;
use WP_UnitTestCase;

require_once __DIR__ . '/PdfText.php';

/**
 * Prints every fixture on A4 and Letter and reads the PDF back with poppler. Fonts are PdfTest's.
 */
class PrintQualityTest extends WP_UnitTestCase {

	/**
	 * The paper sizes in points, as pdfinfo reports them (rounded).
	 */
	private const PAPER = array(
		'A4'     => array( 595, 842 ),
		'letter' => array( 612, 792 ),
	);

	/**
	 * The templates' `@page { margin: 18mm 16mm; }`, less 1 mm for glyph side bearings, in mm.
	 */
	private const MIN_TOP_BOTTOM = 17;
	private const MIN_LEFT_RIGHT = 15;

	/**
	 * Every fixture on every paper.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function cases(): array {
		$cases = array();
		foreach ( array( 'invoice', 'invoice-10-lines', 'invoice-200-lines', 'packing-slip' ) as $fixture ) {
			foreach ( array_keys( self::PAPER ) as $paper ) {
				$cases[ "$fixture on $paper" ] = array( $fixture, $paper );
			}
		}
		return $cases;
	}

	/**
	 * A fixture document from tests/fixtures/documents/.
	 *
	 * @param string $name File name without .json.
	 * @return array<string, mixed>
	 */
	private static function fixture( string $name ): array {
		$json = file_get_contents( dirname( __DIR__ ) . '/fixtures/documents/' . $name . '.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return json_decode( (string) $json, true );
	}

	/**
	 * A poppler result, or a skip naming the tool when the dev image does not have it.
	 *
	 * @param mixed  $result What PdfText returned.
	 * @param string $tool   The tool's name.
	 * @return array<int, mixed>
	 */
	private function needs( $result, string $tool ): array {
		if ( null === $result ) {
			$this->markTestSkipped( "$tool is not in this dev image." );
		}
		return $result;
	}

	/**
	 * Without a logo: the paper asked for, the margins kept, and no image at all.
	 *
	 * @dataProvider cases
	 *
	 * @param string $fixture Fixture name.
	 * @param string $paper   A4 or letter.
	 */
	public function test_page_size_margins_and_no_images( string $fixture, string $paper ) {
		$pdf = Pdf::render( Template::html( self::fixture( $fixture ) ), $paper );

		$this->assert_page_size( $pdf, $paper );
		$this->assert_margins( $pdf );
		$this->assertSame( array(), $this->needs( PdfText::images( $pdf ), 'pdfimages' ), 'Without a logo the PDF must hold no image: text is drawn as text.' );
		$this->assertStringContainsString( self::fixture( $fixture )['shop']['name'], (string) PdfText::extract( $pdf ) );
	}

	/**
	 * With the e2e logo set: the margins still kept, and the logo is the one image, on the page that shows it.
	 *
	 * @dataProvider cases
	 *
	 * @param string $fixture Fixture name.
	 * @param string $paper   A4 or letter.
	 */
	public function test_the_logo_is_the_only_image( string $fixture, string $paper ) {
		$logo = self::factory()->attachment->create_upload_object( dirname( __DIR__ ) . '/e2e/fixtures/perfpdf-logo.png' );
		$doc  = self::fixture( $fixture );

		$doc['shop']['logo'] = $logo;
		try {
			$pdf = Pdf::render( Template::html( $doc ), $paper );
		} finally {
			wp_delete_attachment( $logo, true );
		}

		$this->assert_margins( $pdf );
		$images = $this->needs( PdfText::images( $pdf ), 'pdfimages' );
		// A PNG with transparency comes with its alpha channel as a soft mask: part of the logo, not another image.
		$drawn = array_values( array_filter( $images, static fn( $image ) => 'smask' !== $image['type'] ) );
		$this->assertCount( 1, $drawn, 'The logo must be the only image: ' . wp_json_encode( $images ) );
		$this->assertSame( 'image', $drawn[0]['type'] );
		$this->assertSame( 1, $drawn[0]['page'], 'The logo is in the header, on the first page.' );
	}

	/**
	 * The invoices with a logo, in Arabic and in Chinese (#128): what pdftotext reads, in order.
	 *
	 * @return array<string, array{string, string[]}>
	 */
	public static function reading_cases(): array {
		return array(
			'logo'    => array( 'invoice-logo', array( 'Fixture Coffee Roasters', 'Invoice', 'INV-0011', 'Zoë Müller', 'Zoë Müller, Αθήνα, Москва', 'Product 010', '65,00 €', 'Thank you for your order.' ) ),
			'Arabic'  => array( 'invoice-rtl', array( 'INV-0012', 'محمصة القهوة', 'فاطمة الزهراء', '001 قهوة عربية', '010 قهوة عربية', '65,00 €' ) ),
			'Chinese' => array( 'invoice-cjk', array( '北京咖啡烘焙', 'INV-0013', '王小明', '咖啡豆 001', '咖啡豆 010', '65,00 €' ) ),
		);
	}

	/**
	 * The text reads back in order (decision 3a) and every font is embedded (3b).
	 *
	 * @dataProvider reading_cases
	 *
	 * @param string   $fixture Fixture name.
	 * @param string[] $parts   Expected strings, in order.
	 */
	public function test_the_text_reads_in_order_with_embedded_fonts( string $fixture, array $parts ) {
		if ( 'invoice-logo' !== $fixture && ! self::fonts_and_layout_for_every_script() ) {
			$this->markTestIncomplete( 'Needs #29 (RTL layout and the CJK font); #128 measures these once it lands.' );
		}
		$doc = self::fixture( $fixture );
		if ( is_string( $doc['shop']['logo'] ) ) {
			$doc['shop']['logo'] = self::factory()->attachment->create_upload_object( dirname( __DIR__ ) . '/fixtures/documents/' . $doc['shop']['logo'] );
		}
		try {
			$pdf = Pdf::render( Template::html( $doc ) );
		} finally {
			if ( $doc['shop']['logo'] > 0 ) {
				wp_delete_attachment( $doc['shop']['logo'], true );
			}
		}

		$text = PdfText::extract( $pdf );
		if ( null === $text ) {
			$this->markTestSkipped( 'pdftotext is not in this dev image.' );
		}
		// Right-to-left words come back in drawing order and Arabic letters as the joined forms the PDF draws (#29's Rtl).
		$text   = (string) \Normalizer::normalize( RtlTest::logical( $text ), \Normalizer::FORM_KC );
		$offset = 0;
		foreach ( $parts as $part ) {
			$at = strpos( $text, $part, $offset );
			$this->assertNotFalse( $at, "\"$part\" is missing or out of order in the text:\n$text" );
			$offset = $at + strlen( $part );
		}
		$fonts = $this->needs( PdfText::fonts( $pdf ), 'pdffonts' );
		$this->assertNotEmpty( $fonts );
		foreach ( $fonts as $font ) {
			$this->assertTrue( $font['embedded'], $font['name'] . ' is not embedded.' );
		}
	}

	/**
	 * Whether the fonts print Arabic and Chinese, which #29 brings.
	 */
	private static function fonts_and_layout_for_every_script(): bool {
		$coverage = Fonts::coverage( array_intersect_key( Fonts::SAMPLES, array_flip( array( 'arabic', 'chinese' ) ) ) );
		return 0 === $coverage['arabic']['missing'] + $coverage['chinese']['missing'];
	}

	/**
	 * Every page is the paper asked for, portrait.
	 *
	 * @param string $pdf   The PDF's bytes.
	 * @param string $paper A4 or letter.
	 */
	private function assert_page_size( string $pdf, string $paper ): void {
		$pages = $this->needs( PdfText::pages( $pdf ), 'pdfinfo' );

		$this->assertNotEmpty( $pages );
		foreach ( $pages as $i => $page ) {
			$size = array( (int) round( $page['width'] ), (int) round( $page['height'] ) );
			$this->assertSame( self::PAPER[ $paper ], $size, 'Page ' . ( $i + 1 ) . " is not $paper." );
			$this->assertSame( 0, $page['rotation'], 'Page ' . ( $i + 1 ) . ' is rotated.' );
		}
	}

	/**
	 * Every text line on every page keeps the template's margins.
	 *
	 * @param string $pdf The PDF's bytes.
	 */
	private function assert_margins( string $pdf ): void {
		$pages = $this->needs( PdfText::bbox( $pdf ), 'pdftotext' );
		$tb    = self::MIN_TOP_BOTTOM * 72 / 25.4;
		$lr    = self::MIN_LEFT_RIGHT * 72 / 25.4;

		$this->assertNotEmpty( $pages );
		foreach ( $pages as $i => $page ) {
			$this->assertNotEmpty( $page['lines'], 'Page ' . ( $i + 1 ) . ' has no text.' );
			foreach ( $page['lines'] as $line ) {
				$where = sprintf( 'Page %d, "%s" at [%.1f %.1f %.1f %.1f] pt', $i + 1, $line['text'], $line['x_min'], $line['y_min'], $line['x_max'], $line['y_max'] );
				$this->assertGreaterThanOrEqual( $lr, $line['x_min'], "$where: inside the left margin." );
				$this->assertLessThanOrEqual( $page['width'] - $lr, $line['x_max'], "$where: inside the right margin." );
				$this->assertGreaterThanOrEqual( $tb, $line['y_min'], "$where: inside the top margin." );
				$this->assertLessThanOrEqual( $page['height'] - $tb, $line['y_max'], "$where: inside the bottom margin." );
			}
		}
	}
}
