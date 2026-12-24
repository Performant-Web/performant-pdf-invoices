<?php
/**
 * Right-to-left text and Arabic joining (#29; F6, Must never 4, decision 3a).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Pdf;
use Performant\PdfInvoices\Rtl;
use Performant\PdfInvoices\Rtl\Order;
use Performant\PdfInvoices\Rtl\Shaping;
use Performant\PdfInvoices\Template;
use WP_UnitTestCase;

/**
 * Covers src/Rtl.php with its src/Rtl/Order.php and src/Rtl/Shaping.php, and the Hebrew and Arabic fixtures printed through it.
 */
class RtlTest extends WP_UnitTestCase {

	/**
	 * A fixture document from tests/fixtures/documents/.
	 *
	 * @param string $name File name without .json.
	 * @return array<string, mixed>
	 */
	public static function fixture( string $name ): array {
		$json = file_get_contents( dirname( __DIR__ ) . '/fixtures/documents/' . $name . '.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return json_decode( (string) $json, true );
	}

	/**
	 * A fixture's expected text lines, in logical order.
	 *
	 * @param string $name File name without .txt.
	 * @return list<string>
	 */
	public static function expected( string $name ): array {
		$text = file_get_contents( dirname( __DIR__ ) . '/fixtures/documents/' . $name . '.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return array_values( array_filter( explode( "\n", (string) $text ), 'strlen' ) );
	}

	/**
	 * The text a reader reads. pdftotext -raw gives each right-to-left word's letters in logical order, wrapped in
	 * U+202B and U+202C, but leaves the words of a line in drawing order; so a run of such words (with the numbers
	 * between them) is read right to left, and the marks are dropped.
	 *
	 * @param string $raw The pdftotext -raw output.
	 */
	public static function logical( string $raw ): string {
		$lines = array();
		foreach ( explode( "\n", $raw ) as $line ) {
			$out = array();
			$run = array();
			foreach ( explode( ' ', $line ) as $word ) {
				if ( str_contains( $word, "\u{202B}" ) || ( array() !== $run && preg_match( '/^[\d.,]+$/', $word ) ) ) {
					$run[] = $word;
					continue;
				}
				array_push( $out, ...array_reverse( $run ), ...array( $word ) );
				$run = array();
			}
			array_push( $out, ...array_reverse( $run ) );
			$lines[] = implode( ' ', $out );
		}
		return (string) preg_replace( '/[\x{202A}-\x{202E}]/u', '', implode( "\n", $lines ) );
	}

	/**
	 * The text pdftotext -raw reads from a document, in logical order, or a skip without pdftotext.
	 *
	 * @param array<string, mixed> $doc The document data.
	 */
	private function text_of( array $doc ): string {
		$text = PdfText::extract( Pdf::render( Template::html( $doc ) ) );
		if ( null === $text ) {
			$this->markTestSkipped( 'pdftotext is not in this dev image.' );
		}
		return self::logical( $text );
	}

	/**
	 * Assert each expected line is in the text, in order.
	 *
	 * @param string   $text  Text.
	 * @param string[] $lines Expected lines.
	 */
	private function assert_in_order( string $text, array $lines ): void {
		$offset = 0;
		foreach ( $lines as $line ) {
			$at = mb_strpos( $text, $line, $offset );
			$this->assertNotFalse( $at, "\"$line\" is missing or out of order in the text:\n$text" );
			$offset = $at + mb_strlen( $line );
		}
	}

	public function test_hebrew_is_drawn_right_to_left() {
		$this->assertSame( 'םולש', Order::line( 'שלום', true ) );
	}

	public function test_numbers_and_skus_stay_left_to_right() {
		$this->assertSame( 'MOKA-3 ₪ 89.00 תוסוכ', Order::line( 'כוסות 89.00 ₪ MOKA-3', true ) );
	}

	public function test_a_hebrew_run_in_left_to_right_text_is_reversed_in_place() {
		$this->assertSame( 'Order 123 םולש', Order::line( 'Order שלום 123', false ) );
	}

	public function test_brackets_are_mirrored_in_right_to_left_text() {
		$this->assertSame( '(םולש)', Order::line( '(שלום)', true ) );
	}

	public function test_arabic_letters_are_joined() {
		// Each letter in the form its neighbours give it: isolated, initial, medial, final, initial, final, isolated.
		$this->assertSame( "\u{FE8D}\u{FEDF}\u{FED8}\u{FE8E}\u{FEEB}\u{FEAE}\u{FE93}", Shaping::shape( 'القاهرة' ) );
	}

	public function test_lam_alef_becomes_one_ligature() {
		$this->assertSame( "\u{FEFB} \u{FEB3}\u{FEFC}\u{FEE1}", Shaping::shape( 'لا سلام' ) );
	}

	public function test_html_outside_right_to_left_text_is_unchanged() {
		$html = '<html><head><title>שלום</title></head><body><p>Tom &amp; Jerry</p><p>דני &amp; בנו</p></body></html>';

		$this->assertSame( '<html><head><title>שלום</title></head><body><p>Tom &amp; Jerry</p><p>ונב &amp; ינד</p></body></html>', Rtl::html( $html, false ) );
	}

	public function test_table_columns_are_mirrored_in_a_right_to_left_document_only() {
		$html = '<html><head><title>t</title></head><body><table><tr><th>a</th><td>b</td></tr></table></body></html>';

		$this->assertStringContainsString( '<tr><td>b</td><th>a</th></tr>', Rtl::html( $html, true ) );
		$this->assertSame( $html, Rtl::html( $html, false ) );
	}

	public function test_a_hebrew_invoice_reads_in_logical_order() {
		$this->assert_in_order( $this->text_of( self::fixture( 'invoice-hebrew' ) ), self::expected( 'invoice-hebrew' ) );
	}

	public function test_an_arabic_invoice_reads_in_logical_order_with_joined_letters() {
		$text = $this->text_of( self::fixture( 'invoice-arabic' ) );

		// pdftotext gives back the joined forms the PDF draws; compatibility normalisation maps them to the letters.
		$this->assertStringContainsString( "\u{FED8}\u{FEEC}\u{FEEE}\u{FE93}", $text, 'القهوة is not joined.' );
		$this->assert_in_order( (string) \Normalizer::normalize( $text, \Normalizer::FORM_KC ), self::expected( 'invoice-arabic' ) );
	}

	public function test_a_hebrew_packing_slip_reads_like_its_invoice() {
		$doc         = self::fixture( 'invoice-hebrew' );
		$doc['type'] = 'packing-slip';

		$this->assert_in_order( $this->text_of( $doc ), self::expected( 'invoice-hebrew' ) );
	}

	public function test_the_budget_with_the_arabic_fixture() {
		Pdf::render( Template::html( self::fixture( 'invoice-arabic' ) ) );
		$stats = Pdf::last_stats();
		fwrite( STDERR, sprintf( "\nArabic fixture: %d ms, %.1f MB peak\n", $stats['ms'], $stats['peak_bytes'] / MB_IN_BYTES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		$this->assertLessThan( 32 * MB_IN_BYTES, $stats['peak_bytes'] );
	}
}
