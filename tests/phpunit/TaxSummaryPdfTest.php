<?php
/**
 * The tax summary in the printed invoice (#215; F9, decision 3a).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Pdf;
use Performant\PdfInvoices\Template;
use WP_UnitTestCase;

/**
 * Reads the default invoice back from the PDF with pdftotext -raw.
 */
class TaxSummaryPdfTest extends WP_UnitTestCase {

	/**
	 * The text pdftotext -raw reads from a fixture's PDF, lower-cased, or a skip without pdftotext. Lower-cased because
	 * the headings' CSS uppercase is applied in a test run alone and not after some other tests in the full suite; the
	 * words and their order are what these tests are about.
	 *
	 * @param string $name Fixture file name without .json.
	 */
	private function text_of( string $name ): string {
		$text = PdfText::extract( Pdf::render( Template::html( RtlTest::fixture( $name ) ) ) );
		if ( null === $text ) {
			$this->markTestSkipped( 'pdftotext is not in this dev image.' );
		}
		return mb_strtolower( $text );
	}

	public function test_the_tax_summary_reads_after_the_totals_and_before_the_footer() {
		$text = $this->text_of( 'invoice-tax-summary' );

		$offset = 0;
		foreach ( array( 'Fixture Coffee Roasters', 'INV-0042', 'BILL TO', 'Ada Lovelace', 'Espresso beans', 'Filter grinder', 'Subtotal 114,00 €', 'Total 119,00 €', 'Tax summary', 'Tax Rate Taxable amount Tax amount', 'GST 5% 25,00 € 1,25 €', 'HST 13% 94,00 € 12,22 €', 'Thank you for your order.' ) as $line ) {
			$at = mb_strpos( $text, mb_strtolower( $line ), $offset );
			$this->assertNotFalse( $at, "\"$line\" is missing or out of order in the text:\n$text" );
			$offset = $at + mb_strlen( $line );
		}
	}

	public function test_an_invoice_issued_before_the_tax_summary_prints_as_before() {
		$lines = array_values( array_filter( array_map( static fn( string $line ): string => trim( $line, " \t\n\r\0\x0B\f" ), explode( "\n", $this->text_of( 'invoice' ) ) ), 'strlen' ) );

		$this->assertSame( array_map( 'mb_strtolower', RtlTest::expected( 'invoice' ) ), $lines );
	}
}
