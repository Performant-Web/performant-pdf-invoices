<?php
/**
 * Tests for Template: the default invoice and packing slip, and theme overrides.
 *
 * @package Performant\PdfInvoices
 */

use Performant\PdfInvoices\Template;

/**
 * Template::html() builds a complete HTML document only from the document data array.
 */
class TemplateTest extends WP_UnitTestCase {

	/**
	 * The theme active before a test switched it.
	 *
	 * @var string
	 */
	private string $original_theme = '';

	/**
	 * Remember the active theme.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->original_theme = get_stylesheet();
	}

	/**
	 * Restore the theme.
	 */
	public function tear_down(): void {
		if ( get_stylesheet() !== $this->original_theme ) {
			switch_theme( $this->original_theme );
		}
		parent::tear_down();
	}

	/**
	 * A fixture document from tests/fixtures/documents/.
	 *
	 * @param string $type invoice or packing-slip.
	 * @return array<string, mixed>
	 */
	private function fixture( string $type ): array {
		$json = file_get_contents( dirname( __DIR__ ) . '/fixtures/documents/' . $type . '.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return json_decode( (string) $json, true );
	}

	/**
	 * The visible text of an HTML document, whitespace collapsed.
	 *
	 * @param string $html HTML.
	 */
	private function text( string $html ): string {
		$html = preg_replace( '#<(style|head)\b.*?</\1>#s', ' ', $html );
		return (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Assert the needles appear in the haystack in this order.
	 *
	 * @param string   $haystack Text.
	 * @param string[] $needles  Expected strings, in order.
	 */
	private function assert_in_order( string $haystack, array $needles ): void {
		$offset = 0;
		foreach ( $needles as $needle ) {
			$found = strpos( $haystack, $needle, $offset );
			$this->assertNotFalse( $found, "\"$needle\" not found after offset $offset in: $haystack" );
			$offset = $found + strlen( $needle );
		}
	}

	/**
	 * Header, parties, line items, totals and footer read in that order.
	 */
	public function test_invoice_reads_in_order(): void {
		$doc  = $this->fixture( 'invoice' );
		$text = $this->text( Template::html( $doc ) );

		$this->assert_in_order(
			$text,
			array(
				'Fixture Coffee Roasters',
				'Invoice',
				'INV-0042',
				'Ada Lovelace',
				'Espresso beans',
				'Filter grinder',
				'Colour',
				'Black',
				'119,00 €',
				'Thank you for your order.',
			)
		);
		$this->assert_in_order( $text, array( 'Bill to', 'Ship to', 'Product', 'Quantity', 'Price', 'Total' ) );
	}

	/**
	 * The packing slip prints no money.
	 */
	public function test_packing_slip_has_no_prices_or_totals(): void {
		$doc  = $this->fixture( 'packing-slip' );
		$html = Template::html( $doc );
		$text = $this->text( $html );

		$this->assert_in_order( $text, array( 'Fixture Coffee Roasters', 'Packing slip', 'Ada Lovelace', 'Espresso beans', 'ESP-1KG', 'Filter grinder' ) );
		$this->assertStringNotContainsString( '€', $html );
		$this->assertStringNotContainsString( 'Price', $text );
		$this->assertStringNotContainsString( 'Total', $text );
		$this->assertStringNotContainsString( 'Invoice number', $text );
	}

	/**
	 * The default templates come from the plugin and declare version 1.
	 */
	public function test_default_path_and_version(): void {
		$doc  = $this->fixture( 'invoice' );
		$path = Template::path( 'invoice', $doc );

		$this->assertSame( PERFPDF_DIR . '/templates/invoice.php', $path );
		$this->assertSame( 1, Template::version( $path ) );
		$this->assertSame( 1, Template::version( PERFPDF_DIR . '/templates/packing-slip.php' ) );
	}

	/**
	 * A theme's woocommerce/pdf/invoice.php wins; the filter wins over both.
	 */
	public function test_theme_override_and_filter(): void {
		register_theme_directory( dirname( __DIR__ ) . '/fixtures/themes' );
		search_theme_directories( true );
		switch_theme( 'perfpdf-test-theme' );
		$doc = $this->fixture( 'invoice' );

		$this->assertStringContainsString( 'THEME OVERRIDE INV-0042', Template::html( $doc ) );
		$this->assertStringContainsString( 'Ship to', Template::html( $this->fixture( 'packing-slip' ) ), 'No override for the packing slip: the plugin file is used.' );

		$plugin_file = PERFPDF_DIR . '/templates/invoice.php';
		$filter      = static function ( string $path, string $type, array $data ) use ( $plugin_file ): string {
			return ( 'invoice' === $type && 'INV-0042' === $data['document']['number'] ) ? $plugin_file : $path;
		};
		add_filter( 'perfpdf_template_path', $filter, 10, 3 );
		$html = Template::html( $doc );
		remove_filter( 'perfpdf_template_path', $filter, 10 );

		$this->assertStringNotContainsString( 'THEME OVERRIDE', $html );
		$this->assertStringContainsString( 'Bill to', $html );
	}

	/**
	 * Direction and language come from the snapshot; values are escaped.
	 */
	public function test_rtl_and_escaping(): void {
		$doc                     = $this->fixture( 'invoice' );
		$doc['rtl']              = true;
		$doc['locale']           = 'ar';
		$doc['lines'][0]['name'] = '<script>alert(1)</script>';

		$html = Template::html( $doc );

		$this->assertMatchesRegularExpression( '/<html[^>]*\bdir="rtl"/', $html );
		$this->assertMatchesRegularExpression( '/<html[^>]*\blang="ar"/', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertMatchesRegularExpression( '/<html[^>]*\bdir="ltr"/', Template::html( $this->fixture( 'invoice' ) ) );
	}

	/**
	 * Both documents are well-formed HTML with no remote URL.
	 */
	public function test_output_parses_and_has_no_urls(): void {
		foreach ( array( 'invoice', 'packing-slip' ) as $type ) {
			$html = Template::html( $this->fixture( $type ) );

			$dom      = new DOMDocument();
			$previous = libxml_use_internal_errors( true );
			$loaded   = $dom->loadHTML( $html );
			$errors   = libxml_get_errors();
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );

			$this->assertTrue( $loaded, $type );
			$this->assertSame( array(), $errors, $type . ': ' . wp_json_encode( $errors ) );
			$this->assertDoesNotMatchRegularExpression( '#https?://#i', $html, $type );
			$this->assertSame( 1, $dom->getElementsByTagName( 'table' )->length > 0 ? 1 : 0, $type );
			$this->assertGreaterThan( 0, $dom->getElementsByTagName( 'thead' )->length, $type );
		}
	}

	/**
	 * The logo prints as a local file path, never a URL.
	 */
	public function test_logo_is_a_local_path(): void {
		$file          = DIR_TESTDATA . '/images/canola.jpg';
		$attachment_id = self::factory()->attachment->create_upload_object( $file );
		$doc           = $this->fixture( 'invoice' );

		$doc['shop']['logo'] = $attachment_id;
		$html                = Template::html( $doc );

		$this->assertStringContainsString( '<img', $html );
		$this->assertStringContainsString( 'src="' . esc_attr( (string) get_attached_file( $attachment_id ) ) . '"', $html );
		$this->assertDoesNotMatchRegularExpression( '#https?://#i', $html );
	}
}
