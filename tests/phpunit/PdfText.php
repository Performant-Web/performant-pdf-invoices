<?php
/**
 * Reads a PDF back with poppler (pdftotext, pdffonts, pdfimages, pdfinfo), for the reading-order, font and print-quality
 * tests (SPEC §9, decisions 3a and 3b).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

/**
 * A thin wrapper around the command-line tools in the dev image. Every method returns null when the tool is not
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
	 * Each page's size and every text line's box on it, from `pdftotext -bbox-layout`. Coordinates are in points,
	 * from the page's top-left corner.
	 *
	 * @param string $pdf The PDF's bytes.
	 * @return array<int, array{width: float, height: float, lines: array<int, array{text: string, x_min: float, y_min: float, x_max: float, y_max: float}>}>|null
	 *         One entry per page, or null without pdftotext.
	 */
	public static function bbox( string $pdf ): ?array {
		$lines = self::run( 'pdftotext -bbox-layout -enc UTF-8', $pdf, ' -' );
		if ( null === $lines ) {
			return null;
		}
		$pages = array();
		$parts = preg_split( '/<page\s/', implode( "\n", $lines ) );
		foreach ( array_slice( (array) $parts, 1 ) as $page ) {
			preg_match( '/^width="([\d.]+)"\s+height="([\d.]+)"/', $page, $size );
			preg_match_all( '#<line xMin="([\d.-]+)" yMin="([\d.-]+)" xMax="([\d.-]+)" yMax="([\d.-]+)">(.*?)</line>#s', $page, $found, PREG_SET_ORDER );
			$boxes = array();
			foreach ( $found as $m ) {
				$boxes[] = array(
					'text'  => trim( html_entity_decode( wp_strip_all_tags( str_replace( '</word>', ' </word>', $m[5] ) ), ENT_QUOTES | ENT_XML1, 'UTF-8' ) ),
					'x_min' => (float) $m[1],
					'y_min' => (float) $m[2],
					'x_max' => (float) $m[3],
					'y_max' => (float) $m[4],
				);
			}
			$pages[] = array(
				'width'  => (float) ( $size[1] ?? 0 ),
				'height' => (float) ( $size[2] ?? 0 ),
				'lines'  => $boxes,
			);
		}
		return $pages;
	}

	/**
	 * The images the document draws, one row of `pdfimages -list` each.
	 *
	 * @param string $pdf The PDF's bytes.
	 * @return array<int, array{page: int, type: string, width: int, height: int}>|null The images, or null without pdfimages.
	 */
	public static function images( string $pdf ): ?array {
		$lines = self::run( 'pdfimages -list', $pdf );
		if ( null === $lines ) {
			return null;
		}
		$images = array();
		// Two header lines, then: page, num, type (image, mask, smask, stencil), width, height, ...
		foreach ( array_slice( $lines, 2 ) as $line ) {
			if ( preg_match( '/^\s*(\d+)\s+\d+\s+(\w+)\s+(\d+)\s+(\d+)\s/', $line, $m ) ) {
				$images[] = array(
					'page'   => (int) $m[1],
					'type'   => $m[2],
					'width'  => (int) $m[3],
					'height' => (int) $m[4],
				);
			}
		}
		return $images;
	}

	/**
	 * Each page's size and rotation, from `pdfinfo` over every page.
	 *
	 * @param string $pdf The PDF's bytes.
	 * @return array<int, array{width: float, height: float, rotation: int}>|null One entry per page, or null without pdfinfo.
	 */
	public static function pages( string $pdf ): ?array {
		// -l past the last page is clamped to it, so this covers every page.
		$lines = self::run( 'pdfinfo -f 1 -l 100000', $pdf );
		if ( null === $lines ) {
			return null;
		}
		$pages = array();
		foreach ( $lines as $line ) {
			if ( preg_match( '/^Page\s+(\d+)\s+size:\s+([\d.]+) x ([\d.]+) pts/', $line, $m ) ) {
				$pages[ (int) $m[1] ] = array(
					'width'    => (float) $m[2],
					'height'   => (float) $m[3],
					'rotation' => 0,
				);
			} elseif ( preg_match( '/^Page\s+(\d+)\s+rot:\s+(\d+)/', $line, $m ) && isset( $pages[ (int) $m[1] ] ) ) {
				$pages[ (int) $m[1] ]['rotation'] = (int) $m[2];
			}
		}
		return array_values( $pages );
	}

	/**
	 * The document's information fields and properties, as `pdfinfo` prints them (Title, Author, Subject, Tagged, ...).
	 * A field the PDF does not have is not in the array.
	 *
	 * @param string $pdf The PDF's bytes.
	 * @return array<string, string>|null Field name => value, or null without pdfinfo.
	 */
	public static function info( string $pdf ): ?array {
		$lines = self::run( 'pdfinfo -enc UTF-8', $pdf );
		if ( null === $lines ) {
			return null;
		}
		$info = array();
		foreach ( $lines as $line ) {
			if ( preg_match( '/^([^:]+):\s*(.*)$/u', $line, $m ) ) {
				$info[ $m[1] ] = rtrim( $m[2] );
			}
		}
		return $info;
	}

	/**
	 * The names of the files embedded in the PDF, from `pdfdetach -list`.
	 *
	 * @param string $pdf The PDF's bytes.
	 * @return string[]|null The file names, or null without pdfdetach.
	 */
	public static function attachments( string $pdf ): ?array {
		$lines = self::run( 'pdfdetach -list', $pdf );
		if ( null === $lines ) {
			return null;
		}
		$names = array();
		foreach ( $lines as $line ) {
			if ( preg_match( '/^\d+:\s(.*)$/', $line, $m ) ) {
				$names[] = $m[1];
			}
		}
		return $names;
	}

	/**
	 * The bytes of one embedded file, from `pdfdetach -savefile`.
	 *
	 * @param string $pdf  The PDF's bytes.
	 * @param string $name The embedded file's name.
	 * @return string|null The file's bytes, or null without pdfdetach.
	 * @throws \RuntimeException When the file is not there.
	 */
	public static function attachment( string $pdf, string $name ): ?string {
		$out = get_temp_dir() . 'perfpdf-' . wp_generate_password( 12, false ) . '.bin';
		if ( null === self::run( 'pdfdetach -savefile ' . escapeshellarg( $name ) . ' -o ' . escapeshellarg( $out ), $pdf ) ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a temporary local file from a command-line tool.
		$bytes = file_exists( $out ) ? file_get_contents( $out ) : false;
		wp_delete_file( $out );
		if ( false === $bytes ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a test failure message.
			throw new \RuntimeException( 'pdfdetach did not write ' . $name );
		}
		return $bytes;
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
