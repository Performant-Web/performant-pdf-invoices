<?php
/**
 * Renders a document's HTML from its data snapshot.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Turns the document data array (DocumentData, version 1) into a complete HTML document, from the
 * plugin's default template or a theme's override in woocommerce/pdf/<type>.php (SPEC F3, Must never 3).
 */
final class Template {

	/**
	 * Document types that have a template.
	 */
	private const TYPES = array( 'invoice', 'packing-slip' );

	/**
	 * The template file being rendered; a property so the template's scope holds only $doc.
	 *
	 * @var string
	 */
	private static string $file = '';

	/**
	 * The HTML for a document.
	 *
	 * @param array<string, mixed> $data The document data (DocumentData shape, version 1).
	 * @return string A complete HTML document.
	 */
	public static function html( array $data ): string {
		$type = in_array( $data['type'] ?? '', self::TYPES, true ) ? $data['type'] : 'invoice';
		$path = self::path( $type, $data );

		return self::render( $path, self::prepare( $data ) );
	}

	/**
	 * The template file for a type: child theme, parent theme, then the plugin, through perfpdf_template_path.
	 *
	 * @param string               $type invoice or packing-slip.
	 * @param array<string, mixed> $data The document data.
	 */
	public static function path( string $type, array $data ): string {
		$path = locate_template( 'woocommerce/pdf/' . $type . '.php' );
		if ( '' === $path ) {
			$path = PERFPDF_DIR . '/templates/' . $type . '.php';
		}

		/**
		 * Filters the template file a document is rendered from.
		 *
		 * @param string               $path Absolute path to the template file.
		 * @param string               $type Document type: invoice or packing-slip.
		 * @param array<string, mixed> $data The document data.
		 */
		return (string) apply_filters( 'perfpdf_template_path', $path, $type, $data );
	}

	/**
	 * The @version a template file declares in its header, or 0 when it declares none.
	 *
	 * @param string $path Absolute path to the template file.
	 */
	public static function version( string $path ): int {
		if ( ! is_readable( $path ) ) {
			return 0;
		}
		$head = (string) file_get_contents( $path, false, null, 0, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local template file.

		return preg_match( '/@version\s+(\d+)/', $head, $matches ) ? (int) $matches[1] : 0;
	}

	/**
	 * Adds what a template can't look up itself, so the template never touches the database.
	 *
	 * The logo is stored as an attachment ID; the PDF engine reads it from disk, never over HTTP.
	 *
	 * @param array<string, mixed> $data The document data.
	 * @return array<string, mixed>
	 */
	private static function prepare( array $data ): array {
		$logo = (int) ( $data['shop']['logo'] ?? 0 );
		$file = $logo > 0 ? get_attached_file( $logo ) : false;

		$data['shop']['logo_path'] = ( is_string( $file ) && is_readable( $file ) ) ? $file : '';

		return $data;
	}

	/**
	 * Includes the template with $doc as its only variable and returns the output.
	 *
	 * @param string               $path Template file.
	 * @param array<string, mixed> $doc  The document data.
	 */
	private static function render( string $path, array $doc ): string {
		if ( ! is_readable( $path ) ) {
			return '';
		}

		self::$file = $path;
		$include    = static function ( array $doc ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The template reads $doc.
			include self::$file;
		};

		ob_start();
		try {
			$include( $doc );
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}
}
