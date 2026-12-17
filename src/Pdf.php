<?php
/**
 * Prints a document's HTML as a PDF.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

use Performant\PdfInvoices\Vendor\Dompdf\Dompdf;
use Performant\PdfInvoices\Vendor\Dompdf\Options;

/**
 * The PDF engine: the bundled, prefixed Dompdf (SPEC §7, decision 3). Nothing here runs until a caller asks for a
 * PDF, and only then are the libraries loaded, so no front-end request carries them (Must never 6).
 */
final class Pdf {

	/**
	 * The paper sizes a document can be printed on, all portrait.
	 */
	private const PAPERS = array( 'A4', 'letter' );

	/**
	 * Time and peak memory of the last render().
	 *
	 * @var array{ms: int, peak_bytes: int}
	 */
	private static array $stats = array(
		'ms'         => 0,
		'peak_bytes' => 0,
	);

	/**
	 * The PDF's bytes for a complete HTML document.
	 *
	 * @param string $html     The document's HTML (Template::html()).
	 * @param string $paper    A4 or letter.
	 * @param int    $order_id The order the document is for, named in the log when characters have no font.
	 * @return string The PDF.
	 * @throws \InvalidArgumentException For any other paper.
	 * @throws PdfFailed When the engine fails or makes something that is not a PDF.
	 */
	public static function render( string $html, string $paper = 'A4', int $order_id = 0 ): string {
		if ( ! in_array( $paper, self::PAPERS, true ) ) {
			throw new \InvalidArgumentException( esc_html( 'Unknown paper: ' . $paper ) );
		}

		// A long order needs more than a front-end request's limit; core's filterable admin limit, per request.
		wp_raise_memory_limit( 'perfpdf' );

		$start = hrtime( true );
		$base  = memory_get_usage();
		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage();
		}

		try {
			self::log_missing( $html, $order_id );
			$rtl = (bool) preg_match( '/<html[^>]*\sdir="rtl"/i', $html );
			$pdf = self::print_html( Rtl::html( $html, $rtl ), $paper );
		} catch ( \Throwable $e ) {
			throw new PdfFailed( $e->getMessage(), 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the engine's own message, for the log; escaped where it is shown.
		} finally {
			self::$stats = array(
				'ms'         => (int) round( ( hrtime( true ) - $start ) / 1e6 ),
				'peak_bytes' => max( 0, memory_get_peak_usage() - $base ),
			);
		}

		if ( ! str_starts_with( $pdf, '%PDF-' ) ) {
			throw new PdfFailed( 'The PDF engine returned something that is not a PDF.' );
		}

		return $pdf;
	}

	/**
	 * Time in milliseconds and peak memory in bytes (above what was in use before) of the last render(), for the
	 * status screen and the budget tests (SPEC §8).
	 *
	 * @return array{ms: int, peak_bytes: int}
	 */
	public static function last_stats(): array {
		return self::$stats;
	}

	/**
	 * Logs, once per document, the characters no bundled font has (Must never 4). The PDF is printed all the same.
	 *
	 * @param string $html     The document's HTML.
	 * @param int    $order_id The order, for the log line.
	 */
	private static function log_missing( string $html, int $order_id ): void {
		$text    = html_entity_decode( wp_strip_all_tags( (string) preg_replace( '#<head.*?</head>#si', '', $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$missing = Fonts::missing( $text );
		if ( array() === $missing || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		$points = array_map( static fn( int $point ): string => sprintf( 'U+%04X', $point ), $missing );
		wc_get_logger()->warning(
			sprintf( 'Order %d: %d characters have no font: %s', $order_id, count( $missing ), implode( ' ', $points ) ),
			array( 'source' => 'performant-pdf-invoices' )
		);
	}

	/**
	 * Runs Dompdf with remote loading, PHP and JavaScript off, and file access limited to the plugin and uploads.
	 *
	 * @param string $html  The document's HTML.
	 * @param string $paper A4 or letter.
	 */
	private static function print_html( string $html, string $paper ): string {
		require_once PERFPDF_DIR . '/vendor-prefixed/autoload.php';

		$options = new Options();
		$options->setIsRemoteEnabled( false );
		$options->setIsPhpEnabled( false );
		$options->setIsJavascriptEnabled( false );
		$options->setDefaultFont( 'DejaVu Sans' );
		$options->setTempDir( get_temp_dir() );
		$options->setFontCache( get_temp_dir() );
		// Dompdf's own fonts come from its folder; the fallback family from ours, through installed-fonts.json there.
		$options->setFontDir( Fonts::dir() );
		// The logo is a local file in uploads (Template adds shop.logo_path); nothing else may be read.
		$options->setChroot( array( PERFPDF_DIR, wp_get_upload_dir()['basedir'] ) );

		$dompdf = new Dompdf( $options );
		$dompdf->loadHtml( $html, 'UTF-8' );
		$dompdf->setPaper( $paper, 'portrait' );
		$dompdf->render();

		return (string) $dompdf->output();
	}
}
