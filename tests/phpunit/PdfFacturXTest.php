<?php
/**
 * Pdf::render() with a CII XML: a PDF/A-3b with factur-x.xml attached (the spike's #260 checks, through the real code).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Sample;
use Performant\PdfInvoices\Template;
use Performant\PdfInvoices\Pdf;
use WP_UnitTestCase;

require_once __DIR__ . '/PdfText.php';

/**
 * Tests the container only: PDF/A-3b, the attachment, the XMP extension schema. Not validated with veraPDF, and the
 * fixture is not schematron-validated.
 */
class PdfFacturXTest extends WP_UnitTestCase {

	private const FIXTURE = __DIR__ . '/fixtures/factur-x-minimum.xml';

	/**
	 * The PDFs, made once each.
	 *
	 * @var array<string, string>
	 */
	private static $pdfs = array();

	/**
	 * The PDF of the sample document with the fixture XML attached, or a plain one; made once per variant.
	 *
	 * @param string $variant facturx, plain or logo.
	 * @return string The PDF.
	 */
	private static function pdf( string $variant = 'facturx' ): string {
		if ( ! isset( self::$pdfs[ $variant ] ) ) {
			$doc = Sample::document();
			if ( 'logo' === $variant ) {
				$doc['shop']['logo'] = self::logo_with_alpha();
			}
			$xml                    = 'plain' === $variant ? '' : (string) file_get_contents( self::FIXTURE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local fixture.
			self::$pdfs[ $variant ] = Pdf::render( Template::html( $doc ), 'A4', 0, $xml );
		}
		return self::$pdfs[ $variant ];
	}

	/**
	 * Uploads a PNG with an alpha channel, made here with GD, and returns its attachment ID.
	 *
	 * @return int The attachment ID.
	 */
	private static function logo_with_alpha(): int {
		$image = imagecreatetruecolor( 120, 60 );
		imagealphablending( $image, false );
		imagesavealpha( $image, true );
		imagefill( $image, 0, 0, (int) imagecolorallocatealpha( $image, 0, 0, 0, 127 ) );
		imagefilledellipse( $image, 60, 30, 100, 40, (int) imagecolorallocatealpha( $image, 200, 30, 30, 40 ) );
		$file = get_temp_dir() . 'perfpdf-logo-' . wp_generate_password( 8, false ) . '.png';
		imagepng( $image, $file );
		$id = self::factory()->attachment->create_upload_object( $file );
		wp_delete_file( $file );
		return $id;
	}

	/**
	 * The PDF with every deflated stream appended, inflated, so the XMP can be read as text although the PDF is compressed.
	 *
	 * @param string $pdf The PDF.
	 * @return string
	 */
	private static function readable( string $pdf ): string {
		preg_match_all( '#stream\r?\n(.*?)\r?\nendstream#s', $pdf, $streams );
		foreach ( $streams[1] as $stream ) {
			$text = @gzuncompress( $stream ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- not every stream is deflated.
			if ( is_string( $text ) && str_contains( $text, '<?xpacket' ) ) {
				$pdf .= "\n" . $text;
			}
		}
		return $pdf;
	}

	/**
	 * A helper's result, failing with the tool's name when the tool is missing (the dev image has poppler).
	 *
	 * @param mixed  $result The PdfText result.
	 * @param string $tool   The tool's name.
	 * @return mixed
	 */
	private function need( $result, string $tool ) {
		$this->assertNotNull( $result, $tool . ' is missing from this image; the dev image has poppler-utils.' );
		return $result;
	}

	/**
	 * Checks 1 to 4 as booleans, so the negative control can show each one fails on a plain PDF.
	 *
	 * @param string $pdf The PDF.
	 * @return array<string, bool>
	 */
	private function checks_1_to_4( string $pdf ): array {
		return array(
			'attachment' => array( 'factur-x.xml' ) === $this->need( PdfText::attachments( $pdf ), 'pdfdetach' ),
			'pdfaid'     => 1 === preg_match( '#<pdfaid:part>3</pdfaid:part>\s*<pdfaid:conformance>B</pdfaid:conformance>#', self::readable( $pdf ) ),
			'af'         => 1 === preg_match( '#/Type /Catalog.*?/AF \[\s*\d+ 0 R\s*\]#s', $pdf ),
			'intent'     => 1 === preg_match( '#/OutputIntents \[.*?/S /GTS_PDFA1.*?/DestOutputProfile \d+ 0 R#s', $pdf ),
		);
	}

	public function test_a_plain_pdf_fails_checks_1_to_4() {
		$this->assertSame(
			array(
				'attachment' => false,
				'pdfaid'     => false,
				'af'         => false,
				'intent'     => false,
			),
			$this->checks_1_to_4( self::pdf( 'plain' ) ),
			'A plain PDF has no attachment, no pdfaid, no /AF and no output intent.'
		);
		$this->assertSame( array( 'attachment' => true, 'pdfaid' => true, 'af' => true, 'intent' => true ), $this->checks_1_to_4( self::pdf() ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
	}

	public function test_no_temporary_file_is_left() {
		$before = (array) glob( get_temp_dir() . '{perfpdf,wp}*', GLOB_BRACE );
		Pdf::render( Template::html( Sample::document() ), 'A4', 0, (string) file_get_contents( self::FIXTURE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$after = (array) glob( get_temp_dir() . '{perfpdf,wp}*', GLOB_BRACE );
		$this->assertSame( array(), array_values( array_diff( $after, $before ) ), 'The render left a temporary file.' );
	}

	public function test_a_transparent_logo_keeps_checks_1_to_6() {
		$pdf = self::pdf( 'logo' );
		$this->assertSame( array( 'attachment' => true, 'pdfaid' => true, 'af' => true, 'intent' => true ), $this->checks_1_to_4( $pdf ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		$this->assertNotEmpty( $this->need( PdfText::images( $pdf ), 'pdfimages' ), 'The logo is in the PDF.' );
		$this->assertStringContainsString( '<fx:ConformanceLevel>MINIMUM</fx:ConformanceLevel>', self::readable( $pdf ) );
		foreach ( $this->need( PdfText::fonts( $pdf ), 'pdffonts' ) as $font ) {
			$this->assertTrue( $font['embedded'], $font['name'] . ' is embedded.' );
		}
		$this->assertStringContainsString( Sample::NUMBER, $this->need( PdfText::extract( $pdf ), 'pdftotext' ) );
	}

	public function test_a_factur_x_print_stays_within_the_budget() {
		$html = Template::html( Sample::document() );
		$xml  = (string) file_get_contents( self::FIXTURE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		Pdf::render( $html, 'A4', 0, $xml );
		$times = array();
		$peak  = 0;
		for ( $i = 0; $i < 5; $i++ ) {
			Pdf::render( $html, 'A4', 0, $xml );
			$stats   = Pdf::last_stats();
			$times[] = $stats['ms'];
			$peak    = max( $peak, $stats['peak_bytes'] );
		}
		sort( $times );
		$this->assertLessThan( 300, $times[2], 'Median print time over SPEC §8.' );
		$this->assertLessThan( 32 * MB_IN_BYTES, $peak, 'Peak memory over SPEC §8.' );
	}

	public function test_check_1_one_attachment_with_the_fixtures_bytes() {
		$names = $this->need( PdfText::attachments( self::pdf() ), 'pdfdetach' );
		$this->assertSame( array( 'factur-x.xml' ), $names, 'Check 1: exactly one attached file, factur-x.xml.' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local fixture.
		$this->assertSame( file_get_contents( self::FIXTURE ), PdfText::attachment( self::pdf(), 'factur-x.xml' ), 'Check 1: the saved bytes equal the fixture.' );
	}

	public function test_check_2_xmp_declares_pdfa_3b_and_the_factur_x_properties() {
		$pdf = self::readable( self::pdf() );
		$this->assertMatchesRegularExpression( '#<pdfaid:part>3</pdfaid:part>\s*<pdfaid:conformance>B</pdfaid:conformance>#', $pdf, 'Check 2: pdfaid part 3, conformance B.' );
		foreach ( array(
			'fx:DocumentType'     => 'INVOICE',
			'fx:DocumentFileName' => 'factur-x.xml',
			'fx:Version'          => '1.0',
			'fx:ConformanceLevel' => 'MINIMUM',
		) as $name => $value ) {
			$this->assertStringContainsString( "<$name>$value</$name>", $pdf, "Check 2: $name is $value in the XMP." );
		}
		$this->assertStringContainsString( '<pdfaSchema:prefix>fx</pdfaSchema:prefix>', $pdf, 'Check 2: the fx extension schema is described.' );
	}

	public function test_check_3_catalog_af_points_at_a_file_specification_with_relationship_data() {
		$pdf = self::pdf();
		$this->assertSame( 1, preg_match( '#/Type /Catalog.*?/AF \[\s*(\d+) 0 R\s*\]#s', $pdf, $af ), 'Check 3: the catalog has /AF.' );
		$this->assertSame(
			1,
			preg_match( '#\n' . $af[1] . ' 0 obj\s*<</Type /Filespec.*?/AFRelationship /Data\b#s', $pdf ),
			'Check 3: the /AF target is a file specification with /AFRelationship /Data.'
		);
	}

	public function test_check_4_output_intent_with_an_embedded_icc_profile() {
		$pdf = self::pdf();
		$this->assertSame( 1, preg_match( '#/OutputIntents \[.*?/S /GTS_PDFA1.*?/DestOutputProfile (\d+) 0 R#s', $pdf, $m ), 'Check 4: the catalog has a GTS_PDFA1 output intent.' );
		$this->assertSame( 1, preg_match( '#\n' . $m[1] . ' 0 obj\s*<<[^>]*?/N 3#s', $pdf ), 'Check 4: the destination profile is an embedded ICC stream (/N 3).' );
	}

	public function test_check_5_every_font_is_embedded() {
		$fonts = $this->need( PdfText::fonts( self::pdf() ), 'pdffonts' );
		$this->assertNotEmpty( $fonts, 'Check 5: the PDF has fonts.' );
		foreach ( $fonts as $font ) {
			$this->assertTrue( $font['embedded'], 'Check 5: ' . $font['name'] . ' is embedded.' );
		}
	}

	public function test_check_6_text_is_in_reading_order() {
		$text = $this->need( PdfText::extract( self::pdf() ), 'pdftotext' );
		$last = -1;
		foreach ( array( Sample::NUMBER, Sample::CUSTOMER, 'Café crème mug', 'Χάρτης Αθήνα', 'Открытка Москва' ) as $part ) {
			$at = strpos( $text, $part );
			$this->assertNotFalse( $at, "Check 6: \"$part\" is missing from the text." );
			$this->assertGreaterThan( $last, $at, "Check 6: \"$part\" is out of order." );
			$last = $at;
		}
	}
}
