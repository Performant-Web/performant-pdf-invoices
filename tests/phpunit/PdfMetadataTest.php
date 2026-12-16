<?php
/**
 * Tests for the PDF's document information (decision 3a: structured output where the engine allows).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Pdf;
use Performant\PdfInvoices\Template;
use WP_UnitTestCase;

require_once __DIR__ . '/PdfText.php';

/**
 * Title, Author and Subject on every document, read back with pdfinfo; and whether the PDF is tagged.
 */
class PdfMetadataTest extends WP_UnitTestCase {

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
	 * What pdfinfo prints for a document, or a skip without pdfinfo.
	 *
	 * @param array<string, mixed> $doc The document data.
	 * @return array<string, string>
	 */
	private function info_of( array $doc ): array {
		$info = PdfText::info( Pdf::render( Template::html( $doc ) ) );
		if ( null === $info ) {
			$this->markTestSkipped( 'pdfinfo is not in this dev image.' );
		}
		return $info;
	}

	public function test_the_invoice_has_a_title_author_and_subject() {
		$doc  = self::fixture( 'invoice' );
		$info = $this->info_of( $doc );

		$this->assertSame( 'Invoice ' . $doc['document']['number'], $info['Title'] ?? null );
		$this->assertSame( 'Fixture Coffee Roasters', $info['Author'] ?? null );
		$this->assertSame( 'Invoice', $info['Subject'] ?? null );
	}

	public function test_the_packing_slip_has_a_title_author_and_subject() {
		$doc  = self::fixture( 'packing-slip' );
		$info = $this->info_of( $doc );

		$this->assertSame( 'Packing slip ' . $doc['order']['number'], $info['Title'] ?? null );
		$this->assertSame( 'Fixture Coffee Roasters', $info['Author'] ?? null );
		$this->assertSame( 'Packing slip', $info['Subject'] ?? null );
	}

	public function test_a_shop_name_with_markup_characters_and_arabic_comes_back_unchanged() {
		$name = 'Café & <Co> متجر';
		foreach ( array( 'invoice', 'packing-slip' ) as $fixture ) {
			$doc                 = self::fixture( $fixture );
			$doc['shop']['name'] = $name;

			$this->assertSame( $name, $this->info_of( $doc )['Author'] ?? null, $fixture );
		}
	}

	public function test_an_empty_shop_name_gives_no_author() {
		foreach ( array( 'invoice', 'packing-slip' ) as $fixture ) {
			$doc                 = self::fixture( $fixture );
			$doc['shop']['name'] = '';

			$this->assertArrayNotHasKey( 'Author', $this->info_of( $doc ), $fixture );
		}
	}

	public function test_no_customer_details_go_into_the_info_fields() {
		$doc    = self::fixture( 'invoice' );
		$fields = implode( "\n", array_intersect_key( $this->info_of( $doc ), array_flip( array( 'Title', 'Author', 'Subject', 'Keywords' ) ) ) );

		foreach ( array( 'Ada', 'Lovelace', 'ada@example.test', 'Babbage' ) as $customer ) {
			$this->assertStringNotContainsString( $customer, $fields );
		}
	}

	/**
	 * The bundled Dompdf 3.1.6 writes no structure tree: its CPDF catalogue (lib/Cpdf.php, o_catalog) has no
	 * /StructTreeRoot or /MarkInfo. So v0.1 ships untagged; this fails when an engine update adds tagging, which is
	 * the moment to revisit decision 3a.
	 */
	public function test_the_engine_still_writes_an_untagged_pdf() {
		$info = $this->info_of( self::fixture( 'invoice' ) );

		$this->assertSame( 'no', $info['Tagged'] ?? null );
	}
}
