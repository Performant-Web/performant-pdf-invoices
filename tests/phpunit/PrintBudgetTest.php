<?php
/**
 * The print budget (SPEC §8): time and peak memory per document, on the invoices real stores send (#128).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Einvoice\CiiInvoice;
use Performant\PdfInvoices\Pdf;
use Performant\PdfInvoices\Template;
use WP_UnitTestCase;

require_once __DIR__ . '/CiiInvoiceTest.php';

/**
 * Each case prints once to warm up (the libraries and font metrics load on the first call), then RUNS times. Time is
 * held to the median, because shared runners jitter (#88); peak memory to the highest, because it does not.
 *
 * @group budget
 */
class PrintBudgetTest extends WP_UnitTestCase {

	private const RUNS = 5;

	/**
	 * Case => fixture, time limit in ms, memory limit in MB (null: reported, not asserted).
	 *
	 * @return array<string, array{string, int, int|null, 4?: bool}>
	 */
	public static function cases(): array {
		return array(
			'10-line invoice'       => array( 'invoice-10-lines', 300, 32 ),
			'10-line invoice, logo' => array( 'invoice-logo', 300, 32 ),
			'10-line invoice, RTL'  => array( 'invoice-rtl', 300, 32 ),
			'10-line invoice, CJK'  => array( 'invoice-cjk', 600, 48 ),
			'packing slip'          => array( 'packing-slip', 300, 32 ),
			'50-line invoice'       => array( 'invoice-50-lines', 3000, null ),
			'200-line invoice'      => array( 'invoice-200-lines', 3000, null ),
			'Factur-X 10-line'      => array( 'invoice-10-lines', 300, 32, true ),
			'Factur-X 200-line'     => array( 'invoice-200-lines', 3000, null, true ),
			'Factur-X CJK'          => array( 'invoice-cjk', 600, 48, true ),
		);
	}

	/**
	 * The case's median time and highest peak memory are within its limits.
	 *
	 * @dataProvider cases
	 *
	 * @param string   $fixture Fixture name.
	 * @param int      $max_ms  Limit on the median time, in ms.
	 * @param int|null $max_mb  Limit on the highest peak memory, in MB; null when SPEC §8 sets none.
	 * @param bool     $facturx Whether the PDF is a Factur-X invoice (PDF/A-3b with the CII XML).
	 */
	public function test_the_case_is_within_its_budget( string $fixture, int $max_ms, ?int $max_mb, bool $facturx = false ) {
		$doc = $this->document( $fixture );
		try {
			$stats = self::measure( $doc, $facturx );
		} finally {
			if ( $doc['shop']['logo'] > 0 ) {
				wp_delete_attachment( $doc['shop']['logo'], true );
			}
		}

		fwrite( STDERR, sprintf( "\n%s: median %d ms, peak %.1f MB\n", $this->dataName(), $stats['ms'], $stats['peak_bytes'] / MB_IN_BYTES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the measured numbers, for the PR.
		$this->assertLessThan( $max_ms, $stats['ms'], 'Median print time over SPEC §8\'s budget.' );
		if ( null !== $max_mb ) {
			$this->assertLessThan( $max_mb * MB_IN_BYTES, $stats['peak_bytes'], 'Peak memory over SPEC §8\'s budget.' );
		}
	}

	/**
	 * The median time and the highest peak memory of RUNS prints, after one to warm up.
	 *
	 * @param array<string, mixed> $doc     The document data.
	 * @param bool                 $facturx Embed the CII XML.
	 * @return array{ms: int, peak_bytes: int}
	 */
	private static function measure( array $doc, bool $facturx = false ): array {
		$html = Template::html( $doc );
		$xml  = $facturx ? CiiInvoice::xml( CiiInvoiceTest::record() ) : '';
		Pdf::render( $html, 'A4', 0, $xml );

		$times = array();
		$peak  = 0;
		for ( $i = 0; $i < self::RUNS; $i++ ) {
			Pdf::render( $html, 'A4', 0, $xml );
			$stats   = Pdf::last_stats();
			$times[] = $stats['ms'];
			$peak    = max( $peak, $stats['peak_bytes'] );
		}
		sort( $times );

		return array(
			'ms'         => $times[ intdiv( self::RUNS, 2 ) ],
			'peak_bytes' => $peak,
		);
	}

	/**
	 * A fixture document; a logo named in the fixture is uploaded and set as the shop's logo.
	 *
	 * @param string $name File name without .json.
	 * @return array<string, mixed>
	 */
	private function document( string $name ): array {
		$dir  = dirname( __DIR__ ) . '/fixtures/documents/';
		$json = file_get_contents( $dir . $name . '.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$doc  = json_decode( (string) $json, true );

		if ( is_string( $doc['shop']['logo'] ) ) {
			$doc['shop']['logo'] = self::factory()->attachment->create_upload_object( $dir . $doc['shop']['logo'] );
		}
		return $doc;
	}
}
