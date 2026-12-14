<?php
/**
 * Reads a PDF back with poppler's pdftotext and pdffonts, for the reading-order and font tests (SPEC §9, decisions 3a and 3b).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

/**
 * A thin wrapper around the two command-line tools in the dev image. Every method returns null when the tool is not
 * installed, so a test can skip instead of fail on an image that does not have it yet.
 */
final class PdfText {

	/**
	 * The document's text, in the order a reader (or a program) meets it: the content stream's order (`-raw`), which
	 * is what screen readers and text extraction follow. Plain pdftotext guesses columns from the layout and
	 * interleaves side-by-side blocks, so it is not the reading order decision 3a means (decided on #20).
	 *
	 * @param string $pdf The PDF's bytes.
	 * @return string|null The text, or null without pdftotext.
	 */
	public static function extract( string $pdf ): ?string {
		$lines = self::run( 'pdftotext -raw -enc UTF-8', $pdf, ' -' );
		return null === $lines ? null : implode( "\n", $lines );
	}

	/**
	 * The fonts the document uses.
	 *
	 * @param string $pdf The PDF's bytes.
	 * @return array<int, array{name: string, embedded: bool}>|null The fonts, or null without pdffonts.
	 */
	public static function fonts( string $pdf ): ?array {
		$lines = self::run( 'pdffonts', $pdf );
		if ( null === $lines ) {
			return null;
		}
		$fonts = array();
		// Two header lines, then one line per font: name, type (one or two words), encoding, emb, sub, uni, object ID.
		foreach ( array_slice( $lines, 2 ) as $line ) {
			if ( preg_match( '/^(\S+)\s+.*?\s+(yes|no)\s+(yes|no)\s+(yes|no)\s+\d+\s+\d+\s*$/', $line, $m ) ) {
				$fonts[] = array(
					'name'     => $m[1],
					'embedded' => 'yes' === $m[2],
				);
			}
		}
		return $fonts;
	}

	/**
	 * Runs a poppler tool on the PDF.
	 *
	 * @param string $command The tool and its options.
	 * @param string $pdf     The PDF's bytes.
	 * @param string $after   Arguments after the file name.
	 * @return string[]|null The output lines, or null when the tool is missing.
	 * @throws \RuntimeException When the tool is there but fails.
	 */
	private static function run( string $command, string $pdf, string $after = '' ): ?array {
		$tool = strtok( $command, ' ' );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- a test helper calling a fixed command.
		exec( 'command -v ' . escapeshellarg( $tool ), $found, $status );
		if ( 0 !== $status ) {
			return null;
		}

		$file = get_temp_dir() . 'perfpdf-' . wp_generate_password( 12, false ) . '.pdf';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a temporary file for a command-line tool.
		file_put_contents( $file, $pdf );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- a test helper calling a fixed command.
		exec( $command . ' ' . escapeshellarg( $file ) . $after . ' 2>&1', $lines, $status );
		wp_delete_file( $file );

		if ( 0 !== $status ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a test failure message, never sent to a browser.
			throw new \RuntimeException( $tool . ' failed: ' . implode( "\n", $lines ) );
		}
		return $lines;
	}
}
