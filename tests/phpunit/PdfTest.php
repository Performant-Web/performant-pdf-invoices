<?php
/**
 * Tests for Pdf: a document's HTML printed as a PDF with the bundled Dompdf.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Pdf;
use Performant\PdfInvoices\PdfFailed;
use Performant\PdfInvoices\Template;
use WP_UnitTestCase;

require_once __DIR__ . '/PdfText.php';

/**
 * Covers reading order (decision 3a), embedded fonts (3b), paper sizes, no remote fetch, failures and the §8 budget.
 */
class PdfTest extends WP_UnitTestCase {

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
	 * The text pdftotext reads from a fixture's PDF, or a skip without pdftotext.
	 *
	 * @param string $name Fixture name.
	 */
	private function text_of( string $name ): string {
		$text = PdfText::extract( Pdf::render( Template::html( self::fixture( $name ) ) ) );
		if ( null === $text ) {
			$this->markTestSkipped( 'pdftotext is not in this dev image.' );
		}
		return $text;
	}

	/**
	 * Assert the parts appear in the text in this order.
	 *
	 * @param string   $text  Text.
	 * @param string[] $parts Expected strings, in order.
	 */
	private function assert_in_order( string $text, array $parts ): void {
		$offset = 0;
		foreach ( $parts as $part ) {
			$at = strpos( $text, $part, $offset );
			$this->assertNotFalse( $at, "\"$part\" is missing or out of order in the text:\n$text" );
			$offset = $at + strlen( $part );
		}
	}

	/**
	 * The PDF's first MediaBox, width and height in points, rounded.
	 *
	 * @param string $pdf The PDF's bytes.
	 * @return int[]
	 */
	private function media_box( string $pdf ): array {
		$this->assertSame( 1, preg_match( '#/MediaBox\s*\[\s*([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)\s*\]#', $pdf, $m ), 'No MediaBox in the PDF.' );
		return array( (int) round( (float) $m[3] - (float) $m[1] ), (int) round( (float) $m[4] - (float) $m[2] ) );
	}

	public function test_the_invoice_reads_in_order() {
		$doc   = self::fixture( 'invoice-10-lines' );
		$parts = array( 'Fixture Coffee Roasters', 'Invoice', 'INV-0010', 'Zoë Müller' );
		foreach ( $doc['lines'] as $line ) {
			$parts[] = $line['name'];
		}
		$parts[] = '65,00 €';
		$parts[] = 'Thank you for your order.';

		$this->assert_in_order( $this->text_of( 'invoice-10-lines' ), $parts );
	}

	public function test_the_packing_slip_reads_in_order_with_its_columns() {
		$text = $this->text_of( 'packing-slip' );

		$this->assert_in_order( $text, array( 'Fixture Coffee Roasters', 'Packing slip', 'Ada Lovelace', 'Product', 'SKU', 'Quantity', 'Espresso beans', 'ESP-1KG', '2', 'Filter grinder', 'GRD-01', '1', 'Thank you for your order.' ) );
	}

	public function test_latin_greek_and_cyrillic_come_back_unchanged() {
		$this->assertStringContainsString( 'Zoë Müller, Αθήνα, Москва', $this->text_of( 'invoice-10-lines' ) );
	}

	public function test_every_font_is_embedded() {
		$fonts = PdfText::fonts( Pdf::render( Template::html( self::fixture( 'invoice-10-lines' ) ) ) );
		if ( null === $fonts ) {
			$this->markTestSkipped( 'pdffonts is not in this dev image.' );
		}

		$this->assertNotEmpty( $fonts );
		foreach ( $fonts as $font ) {
			$this->assertTrue( $font['embedded'], $font['name'] . ' is not embedded.' );
		}
	}

	public function test_paper_sizes() {
		$html = Template::html( self::fixture( 'invoice' ) );

		$this->assertSame( array( 595, 842 ), $this->media_box( Pdf::render( $html ) ) );
		$this->assertSame( array( 595, 842 ), $this->media_box( Pdf::render( $html, 'A4' ) ) );
		$this->assertSame( array( 612, 792 ), $this->media_box( Pdf::render( $html, 'letter' ) ) );
	}

	public function test_an_unknown_paper_is_refused() {
		$this->expectException( \InvalidArgumentException::class );
		Pdf::render( '<p>x</p>', 'legal' );
	}

	public function test_a_remote_image_is_never_fetched() {
		$requests = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$requests ) {
				$requests[] = $url;
				return $pre;
			},
			10,
			3
		);

		$pdf = Pdf::render( '<html><body><p>Before</p><img src="https://example.com/x.png"><p>After</p></body></html>' );

		$this->assertStringStartsWith( '%PDF-', $pdf );
		$this->assertSame( array(), $requests );
		$this->assertStringNotContainsString( '/Subtype /Image', $pdf, 'The remote image must not be in the PDF.' );
	}

	public function test_an_engine_error_becomes_pdf_failed() {
		try {
			// Dompdf throws on a table cell styled as a row ("Min/max width is undefined for table rows").
			Pdf::render( '<table><tr><td style="display: table-row">x</td></tr></table>' );
			$this->fail( 'The engine error must not be swallowed.' );
		} catch ( PdfFailed $e ) {
			$this->assertNotSame( '', $e->getMessage() );
			$this->assertInstanceOf( \Throwable::class, $e->getPrevious() );
			$this->assertSame( $e->getPrevious()->getMessage(), $e->getMessage() );
		}
	}

	public function test_a_10_line_invoice_is_within_the_budget() {
		$html = Template::html( self::fixture( 'invoice-10-lines' ) );
		Pdf::render( $html ); // Warm up: the first call loads the libraries and the font metrics.
		Pdf::render( $html );
		$stats = Pdf::last_stats();

		fwrite( STDERR, sprintf( "\n10-line invoice: %d ms, %.1f MB peak\n", $stats['ms'], $stats['peak_bytes'] / MB_IN_BYTES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the measured numbers, for the PR.
		$this->assertLessThan( 300, $stats['ms'] );
		$this->assertLessThan( 32 * MB_IN_BYTES, $stats['peak_bytes'] );
	}

	public function test_a_200_line_invoice_is_within_the_budget() {
		Pdf::render( Template::html( self::fixture( 'invoice-200-lines' ) ) );
		$stats = Pdf::last_stats();

		fwrite( STDERR, sprintf( "\n200-line invoice: %d ms, %.1f MB peak\n", $stats['ms'], $stats['peak_bytes'] / MB_IN_BYTES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the measured numbers, for the PR.
		$this->assertLessThan( 3000, $stats['ms'] );
	}

	/**
	 * Huge invoices (#36) are printed in the background; their time and peak memory are reported, not budgeted.
	 */
	public function test_huge_invoices_report_their_time_and_memory() {
		$fixture = self::fixture( 'invoice-200-lines' );
		$base    = $fixture['lines'];
		foreach ( array( 201, 1000 ) as $count ) {
			$fixture['lines'] = array_slice( array_merge( ...array_fill( 0, (int) ceil( $count / count( $base ) ), $base ) ), 0, $count );
			$pdf              = Pdf::render( Template::html( $fixture ) );
			$stats            = Pdf::last_stats();

			fwrite( STDERR, sprintf( "\n%d-line invoice: %d ms, %.1f MB peak\n", $count, $stats['ms'], $stats['peak_bytes'] / MB_IN_BYTES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the measured numbers, for the PR.
			$this->assertStringStartsWith( '%PDF-', $pdf );
		}
	}

	public function test_the_memory_limit_is_raised_through_its_filter() {
		// A starting limit above what the suite already uses, and a raised one the filter picks, so the test does not
		// depend on WP_MAX_MEMORY_LIMIT or on how much memory the tests before it took.
		$start  = (int) ceil( memory_get_usage() / MB_IN_BYTES ) + 64;
		$wanted = ( $start + 64 ) . 'M';
		$seen   = array();
		add_filter(
			'perfpdf_memory_limit',
			static function ( $limit ) use ( &$seen, $wanted ) {
				$seen[] = $limit;
				return $wanted;
			}
		);

		// Core raises nothing when the limit is already unlimited, as it often is on the command line.
		$limit = (string) ini_get( 'memory_limit' );
		ini_set( 'memory_limit', $start . 'M' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- the starting point the test needs.
		try {
			Pdf::render( '<p>x</p>' );
			$raised = (string) ini_get( 'memory_limit' );
		} finally {
			ini_set( 'memory_limit', $limit ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- restore.
		}

		$this->assertCount( 1, $seen );
		$this->assertSame( $wanted, $raised, 'The limit was not raised through perfpdf_memory_limit.' );
	}

	public function test_a_front_page_load_does_not_load_the_libraries() {
		// A separate process, because this one may already have made a PDF (SPEC Must never 6).
		global $wpdb;
		$config = ( getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : '/wordpress-phpunit' ) . '/wp-tests-config.php';
		$cmd    = array( PHP_BINARY, __DIR__ . '/fixtures/front-page-worker.php', $config, $wpdb->prefix, is_multisite() ? '1' : '0' );
		$io     = array(
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		$pipes  = array();
		$proc   = proc_open( $cmd, $io, $pipes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- a fresh request needs a fresh process.
		$this->assertIsResource( $proc );
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		$this->assertSame( 0, proc_close( $proc ), $err . $out );

		$this->assertSame( "booted: yes\nfront page: yes\nlibraries: no", trim( $out ), $err );
	}
}
