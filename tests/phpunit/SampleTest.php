<?php
/**
 * The sample invoice the test PDF prints (#28; F5).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Sample;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use WP_UnitTestCase;

/**
 * Covers src/Sample.php.
 */
class SampleTest extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( Settings::OPTION );
		parent::tear_down();
	}

	public function test_it_has_every_version_1_key_the_template_reads() {
		$doc       = Sample::document();
		$contract  = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/template-contract-v1.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local fixture.
		$doc_paths = $this->paths( $doc );

		foreach ( $contract['invoice'] as $path ) {
			if ( 'shop.logo_path' === $path ) {
				continue; // Template adds it.
			}
			$this->assertContains( $path, $doc_paths, "$path is missing from the sample." );
		}
		$this->assertSame( 1, $doc['version'] );
		$this->assertSame( 'invoice', $doc['type'] );
		$this->assertSame( 'TEST', $doc['document']['number'] );
		$this->assertSame( gmdate( 'Y-m-d' ), substr( $doc['document']['date'], 0, 10 ) );
		$this->assertSame( 'Zoë Müller', $doc['billing']['name'] );
		$this->assertSame( 'Zoë Müller', $doc['shipping']['name'] );
		$this->assertCount( 3, $doc['lines'] );
		$names = implode( ' ', array_column( $doc['lines'], 'name' ) );
		$this->assertStringContainsString( 'Αθήνα', $names );
		$this->assertStringContainsString( 'Москва', $names );
		if ( function_exists( 'get_woocommerce_currency' ) ) {
			$this->assertSame( get_woocommerce_currency(), $doc['order']['currency'] );
		}
	}

	public function test_it_carries_the_shop_settings() {
		update_option(
			Settings::OPTION,
			array(
				'shop_name' => 'Kaffee & Co',
				'address'   => "Marktplatz 3\n80331 München",
				'tax_id'    => 'DE123456789',
				'accent'    => '#336699',
				'footer'    => 'Danke!',
			)
		);

		$this->assertSame( Settings::shop(), Sample::document()['shop'] );
		$this->assertSame( 'Kaffee & Co', Sample::document()['shop']['name'] );
	}

	public function test_it_takes_no_number_and_writes_nothing() {
		Sequence::install();
		$before  = Sequence::all();
		$options = wp_load_alloptions();

		Sample::document();

		$this->assertSame( $before, Sequence::all() );
		$this->assertSame( $options, wp_load_alloptions() );
	}

	/**
	 * Dotted paths of every leaf and list, with `*` for list items, as the contract writes them.
	 *
	 * @param array<mixed> $data   The array.
	 * @param string       $prefix The path so far.
	 * @return list<string>
	 */
	private function paths( array $data, string $prefix = '' ): array {
		$paths = array();
		foreach ( $data as $key => $value ) {
			$path    = $prefix . ( array_keys( $data ) === range( 0, count( $data ) - 1 ) ? '*' : $key );
			$paths[] = $path;
			if ( is_array( $value ) ) {
				$paths = array_merge( $paths, $this->paths( $value, $path . '.' ) );
			}
		}
		return $paths;
	}
}
