<?php
/**
 * Spike (#260): can the bundled Dompdf, unchanged, write a PDF/A-3b with a Factur-X CII XML attached?
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Sample;
use Performant\PdfInvoices\Template;
use Performant\PdfInvoices\Vendor\Dompdf\Dompdf;
use Performant\PdfInvoices\Vendor\Dompdf\Options;
use WP_UnitTestCase;

require_once __DIR__ . '/PdfText.php';

/**
 * Tests the container only: PDF/A-3b, the attachment, the XMP extension schema. Not validated with veraPDF, and the
 * fixture is not schematron-validated.
 */
class FacturXContainerTest extends WP_UnitTestCase {

	private const FIXTURE = __DIR__ . '/fixtures/factur-x-minimum.xml';

	/**
	 * The PDF, made once, with uncompressed objects so the catalog can be read as text.
	 *
	 * @var string
	 */
	private static $pdf = '';

	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once PERFPDF_DIR . '/vendor-prefixed/autoload.php';
	}

	/**
	 * The XMP extension schema for the fx namespace (Factur-X 1.0 specification, PDF/A-3 extension).
	 *
	 * @return string The RDF.
	 */
	private static function xmp(): string {
		$property = static function ( string $name, string $description ): string {
			return '<rdf:li rdf:parseType="Resource"><pdfaProperty:name>' . $name . '</pdfaProperty:name>'
				. '<pdfaProperty:valueType>Text</pdfaProperty:valueType><pdfaProperty:category>external</pdfaProperty:category>'
				. '<pdfaProperty:description>' . $description . '</pdfaProperty:description></rdf:li>';
		};
		return '<rdf:Description rdf:about="" xmlns:pdfaExtension="http://www.aiim.org/pdfa/ns/extension/"'
			. ' xmlns:pdfaSchema="http://www.aiim.org/pdfa/ns/schema#" xmlns:pdfaProperty="http://www.aiim.org/pdfa/ns/property#">'
			. '<pdfaExtension:schemas><rdf:Bag><rdf:li rdf:parseType="Resource">'
			. '<pdfaSchema:schema>Factur-X PDFA Extension Schema</pdfaSchema:schema>'
			. '<pdfaSchema:namespaceURI>urn:factur-x:pdfa:CrossIndustryDocument:invoice:1p0#</pdfaSchema:namespaceURI>'
			. '<pdfaSchema:prefix>fx</pdfaSchema:prefix>'
			. '<pdfaSchema:property><rdf:Seq>'
			. $property( 'DocumentFileName', 'The name of the embedded XML document' )
			. $property( 'DocumentType', 'The type of the hybrid document in capital letters, e.g. INVOICE or ORDER' )
			. $property( 'Version', 'The actual version of the standard applying to the embedded XML document' )
			. $property( 'ConformanceLevel', 'The conformance level of the embedded XML document' )
			. '</rdf:Seq></pdfaSchema:property></rdf:li></rdf:Bag></pdfaExtension:schemas></rdf:Description>'
			. '<rdf:Description rdf:about="" xmlns:fx="urn:factur-x:pdfa:CrossIndustryDocument:invoice:1p0#">'
			. '<fx:DocumentType>INVOICE</fx:DocumentType><fx:DocumentFileName>factur-x.xml</fx:DocumentFileName>'
			. '<fx:Version>1.0</fx:Version><fx:ConformanceLevel>MINIMUM</fx:ConformanceLevel></rdf:Description>';
	}

	private static function pdf(): string {
		if ( '' === self::$pdf ) {
			$options = new Options();
			$options->setIsRemoteEnabled( false );
			$options->setIsPhpEnabled( false );
			$options->setIsJavascriptEnabled( false );
			$options->setDefaultFont( 'DejaVu Sans' );
			$options->setTempDir( get_temp_dir() );
			$options->setFontCache( get_temp_dir() );
			$options->setFontDir( \Performant\PdfInvoices\Fonts::dir() );
			$options->setChroot( array( PERFPDF_DIR, wp_get_upload_dir()['basedir'] ) );
			$options->setIsPdfAEnabled( true );

			$dompdf = new Dompdf( $options );
			$dompdf->loadHtml( Template::html( Sample::document() ), 'UTF-8' );
			$dompdf->setPaper( 'A4', 'portrait' );
			$dompdf->render();

			$cpdf = $dompdf->getCanvas()->get_cpdf();
			$cpdf->setAdditionalXmpRdf( self::xmp() );
			// The file specification is the next object Cpdf hands out; the catalog is the related object.
			$cpdf->addEmbeddedFile( self::FIXTURE, 'factur-x.xml', 'Factur-X invoice', 'text/xml', array( $cpdf->{'catalogId'} => 'Data' ) );

			self::$pdf = (string) $dompdf->output( array( 'compress' => 0 ) );
		}
		return self::$pdf;
	}

	private function skip_without( $result, string $tool ) {
		if ( null === $result ) {
			$this->markTestSkipped( $tool . ' is not in this dev image.' );
		}
		return $result;
	}

	public function test_check_1_one_attachment_with_the_fixtures_bytes() {
		$names = $this->skip_without( PdfText::attachments( self::pdf() ), 'pdfdetach' );
		$this->assertSame( array( 'factur-x.xml' ), $names, 'Check 1: exactly one attached file, factur-x.xml.' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local fixture.
		$this->assertSame( file_get_contents( self::FIXTURE ), PdfText::attachment( self::pdf(), 'factur-x.xml' ), 'Check 1: the saved bytes equal the fixture.' );
	}

	public function test_check_2_xmp_declares_pdfa_3b_and_the_factur_x_properties() {
		$pdf = self::pdf();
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
		$fonts = $this->skip_without( PdfText::fonts( self::pdf() ), 'pdffonts' );
		$this->assertNotEmpty( $fonts, 'Check 5: the PDF has fonts.' );
		foreach ( $fonts as $font ) {
			$this->assertTrue( $font['embedded'], 'Check 5: ' . $font['name'] . ' is embedded.' );
		}
	}

	public function test_check_6_text_is_in_reading_order() {
		$text = $this->skip_without( PdfText::extract( self::pdf() ), 'pdftotext' );
		$last = -1;
		foreach ( array( Sample::NUMBER, Sample::CUSTOMER, 'Café crème mug', 'Χάρτης Αθήνα', 'Открытка Москва' ) as $part ) {
			$at = strpos( $text, $part );
			$this->assertNotFalse( $at, "Check 6: \"$part\" is missing from the text." );
			$this->assertGreaterThan( $last, $at, "Check 6: \"$part\" is out of order." );
			$last = $at;
		}
	}
}
