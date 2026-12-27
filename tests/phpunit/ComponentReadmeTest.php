<?php
/**
 * Each component folder's README names every class in it (factory STANDARDS §10.7, #95).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use WP_UnitTestCase;

/**
 * Covers src/README.md, src/Admin/README.md, src/Diagnostics/README.md and src/Emails/README.md.
 */
class ComponentReadmeTest extends WP_UnitTestCase {

	/**
	 * The documented folders, relative to src/.
	 *
	 * @return array<string, array{string}>
	 */
	public static function folders(): array {
		return array(
			'src'             => array( '' ),
			'src/Admin'       => array( 'Admin' ),
			'src/Diagnostics' => array( 'Diagnostics' ),
			'src/Emails'      => array( 'Emails' ),
			'src/Einvoice'    => array( 'Einvoice' ),
		);
	}

	/**
	 * Every PHP file in the folder has its class named in backticks in the folder's README.
	 *
	 * @dataProvider folders
	 *
	 * @param string $folder The folder, relative to src/.
	 */
	public function test_the_readme_names_every_class_in_its_folder( string $folder ): void {
		$dir    = rtrim( PERFPDF_DIR . '/src/' . $folder, '/' );
		$readme = $dir . '/README.md';
		$this->assertFileExists( $readme );

		$text  = (string) file_get_contents( $readme ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
		$files = glob( $dir . '/*.php' );
		$this->assertNotEmpty( $files, "No PHP files in src/$folder." );

		$missing = array();
		foreach ( $files as $file ) {
			$class = basename( $file, '.php' );
			if ( ! str_contains( $text, '`' . $class . '`' ) ) {
				$missing[] = substr( $file, strlen( PERFPDF_DIR ) + 1 );
			}
		}

		$this->assertSame( array(), $missing, 'Not named in ' . substr( $readme, strlen( PERFPDF_DIR ) + 1 ) . ': ' . implode( ', ', $missing ) );
	}

	/**
	 * Each README stays short and points to SPEC §7 instead of restating it.
	 *
	 * @dataProvider folders
	 *
	 * @param string $folder The folder, relative to src/.
	 */
	public function test_the_readme_is_short_and_links_to_the_spec( string $folder ): void {
		$readme = rtrim( PERFPDF_DIR . '/src/' . $folder, '/' ) . '/README.md';
		$this->assertFileExists( $readme );

		$text = (string) file_get_contents( $readme ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
		$this->assertLessThan( 60, substr_count( $text, "\n" ), "$readme is 60 lines or more." );
		$this->assertStringContainsString( 'SPEC.md#7-design', $text );
	}
}
