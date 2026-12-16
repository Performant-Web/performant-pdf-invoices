<?php
/**
 * The developer FAQ entry in readme.txt documents the template contract and every filter (SPEC §5.3, #100).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use WP_UnitTestCase;

/**
 * Keeps readme.txt's template FAQ entry in step with tests/fixtures/template-contract-v1.json and src/.
 */
class TemplateDocsTest extends WP_UnitTestCase {

	/**
	 * The FAQ entry's heading, without the `=` markers.
	 */
	private const HEADING = 'For developers: how do I change the invoice or packing slip template?';

	/**
	 * Every version-1 key path of both document types is named, in backticks, in the entry.
	 */
	public function test_the_entry_names_every_version_1_key(): void {
		$entry    = self::entry();
		$contract = json_decode( (string) file_get_contents( PERFPDF_DIR . '/tests/fixtures/template-contract-v1.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
		$this->assertIsArray( $contract );

		$missing = array();
		foreach ( $contract as $type => $keys ) {
			foreach ( $keys as $key ) {
				if ( ! str_contains( $entry, '`' . $key . '`' ) ) {
					$missing[] = $type . ': ' . $key;
				}
			}
		}

		$this->assertSame( array(), $missing, 'Version-1 keys missing from the readme.txt FAQ entry: ' . implode( ', ', $missing ) );
	}

	/**
	 * Every perfpdf_ filter applied in src/ is named in the entry, so a new filter fails until it is documented.
	 */
	public function test_the_entry_names_every_filter(): void {
		$filters = self::filters();
		$this->assertNotEmpty( $filters, 'No perfpdf_ filters found in src/.' );

		$entry   = self::entry();
		$missing = array_values( array_filter( $filters, static fn ( string $name ): bool => ! str_contains( $entry, '`' . $name ) ) );

		$this->assertSame( array(), $missing, 'Filters missing from the readme.txt FAQ entry: ' . implode( ', ', $missing ) );
	}

	/**
	 * The entry tells developers where the override goes and what it may read.
	 */
	public function test_the_entry_names_the_override_paths(): void {
		$entry = self::entry();

		foreach ( array( 'woocommerce/pdf/invoice.php', 'woocommerce/pdf/packing-slip.php', '`$doc`', '@version 1' ) as $needle ) {
			$this->assertStringContainsString( $needle, $entry );
		}
	}

	/**
	 * The text of the FAQ entry, from its heading to the next heading.
	 */
	private static function entry(): string {
		$readme = (string) file_get_contents( PERFPDF_DIR . '/readme.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
		$start  = strpos( $readme, '= ' . self::HEADING . ' =' );
		if ( false === $start ) {
			self::fail( 'readme.txt has no "' . self::HEADING . '" FAQ entry.' );
		}

		$body = substr( $readme, $start + strlen( self::HEADING ) + 4 );
		$end  = preg_match( '/^=+ .+ =+$/m', $body, $match, PREG_OFFSET_CAPTURE ) ? $match[0][1] : strlen( $body );

		return substr( $body, 0, $end );
	}

	/**
	 * The names of the perfpdf_ filters applied anywhere in src/.
	 *
	 * @return list<string>
	 */
	private static function filters(): array {
		$names = array();
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( PERFPDF_DIR . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$code = (string) file_get_contents( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
			if ( preg_match_all( '/apply_filters(?:_ref_array)?\(\s*[\'"](perfpdf_\w+)[\'"]/', $code, $matches ) ) {
				$names = array_merge( $names, $matches[1] );
			}
		}

		$names = array_values( array_unique( $names ) );
		sort( $names );
		return $names;
	}
}
