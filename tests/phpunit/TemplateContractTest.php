<?php
/**
 * The version-1 template contract: every key of $doc a theme override may read (#62; SPEC Must never 3, §7).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\DocumentData;
use Performant\PdfInvoices\Template;
use WP_UnitTestCase;

/**
 * Compares $doc's keys, flattened to dotted paths, with tests/fixtures/template-contract-v1.json. A removed or
 * renamed key fails: a theme's override would break on the customer's site. An added key passes and is printed so
 * the PR adds it to the file.
 */
class TemplateContractTest extends WP_UnitTestCase {

	private const CONTRACT = __DIR__ . '/../fixtures/template-contract-v1.json';

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed in this test environment.' );
		}
	}

	public function test_every_version_1_key_is_still_there() {
		$contract = $this->contract();
		$order    = $this->order();

		foreach ( array( DocumentData::INVOICE, DocumentData::PACKING_SLIP ) as $type ) {
			$this->assertArrayHasKey( $type, $contract );
			$keys = self::paths( $this->doc( $order, $type ) );

			$added = array_diff( $keys, $contract[ $type ] );
			if ( $added ) {
				// Not a failure: the PR adds these to the contract file. STDERR, as the suite fails on test output.
				fwrite( STDERR, "\nNew {$type} template keys, add them to tests/fixtures/template-contract-v1.json: " . implode( ', ', $added ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			}
			$this->assertSame( array(), self::removed( $contract[ $type ], $keys ), $type );
		}
	}

	public function test_a_removed_key_is_reported() {
		$doc = $this->doc( $this->order(), DocumentData::INVOICE );
		unset( $doc['billing'] );

		$removed = self::removed( $this->contract()[ DocumentData::INVOICE ], self::paths( $doc ) );

		$this->assertContains( 'Version-1 template key removed: billing.name. Keep it (Must never 3) or deprecate it for two majors.', $removed );
		$this->assertCount( 5, $removed, implode( "\n", $removed ) );
	}

	public function test_a_removed_tax_summary_key_is_reported() {
		$doc = $this->doc( $this->order(), DocumentData::INVOICE );
		unset( $doc['tax_summary'][0]['rate'] );

		$removed = self::removed( $this->contract()[ DocumentData::INVOICE ], self::paths( $doc ) );

		$this->assertSame( array( 'Version-1 template key removed: tax_summary.*.rate. Keep it (Must never 3) or deprecate it for two majors.' ), $removed );
	}

	public function test_an_added_key_passes() {
		$doc                    = $this->doc( $this->order(), DocumentData::INVOICE );
		$doc['shop']['website'] = 'example.com';

		$this->assertSame( array(), self::removed( $this->contract()[ DocumentData::INVOICE ], self::paths( $doc ) ) );
	}

	public function test_paths_flatten_lists_to_a_star() {
		$doc = array(
			'shop'   => array(
				'name'    => 'Acme',
				'address' => array( 'a', 'b' ),
			),
			'lines'  => array(
				array( 'name' => 'x' ),
				array(
					'name' => 'y',
					'sku'  => 'S',
				),
			),
			'totals' => array(),
		);

		$this->assertSame( array( 'lines.*.name', 'lines.*.sku', 'shop.address.*', 'shop.name', 'totals' ), self::paths( $doc ) );
	}

	/**
	 * One message per contract key missing from $keys.
	 *
	 * @param string[] $contract The committed keys.
	 * @param string[] $keys     The keys $doc has now.
	 * @return string[]
	 */
	private static function removed( array $contract, array $keys ): array {
		return array_values(
			array_map(
				static fn( string $path ): string => "Version-1 template key removed: {$path}. Keep it (Must never 3) or deprecate it for two majors.",
				array_diff( $contract, $keys )
			)
		);
	}

	/**
	 * Every leaf of an array as a dotted path, sorted; a list's items share `*`, an empty array is a leaf.
	 *
	 * @param array<mixed> $data   The array.
	 * @param string       $prefix The path so far.
	 * @return string[]
	 */
	private static function paths( array $data, string $prefix = '' ): array {
		$paths = array();
		$list  = array_keys( $data ) === range( 0, count( $data ) - 1 );
		foreach ( $data as $key => $value ) {
			$path = $prefix . ( $list ? '*' : (string) $key );
			if ( is_array( $value ) && array() !== $value ) {
				$paths = array_merge( $paths, self::paths( $value, $path . '.' ) );
			} else {
				$paths[] = $path;
			}
		}
		$paths = array_values( array_unique( $paths ) );
		sort( $paths );
		return $paths;
	}

	/**
	 * The $doc a template receives: DocumentData::from_order() plus Template's derived keys.
	 *
	 * @param \WC_Order $order The order.
	 * @param string    $type  The document type.
	 * @return array<string, mixed>
	 */
	private function doc( \WC_Order $order, string $type ): array {
		$data = DocumentData::from_order(
			$order,
			$type,
			array(
				'name'        => 'Acme GmbH',
				'address'     => array( 'Hafenstr. 9', '20457 Hamburg' ),
				'tax_id'      => 'DE123456789',
				'logo'        => 0,
				'accent'      => '#1a73e8',
				'footer'      => 'Thank you for your order.',
				'tax_display' => 'excl',
			)
		);

		$prepare = new \ReflectionMethod( Template::class, 'prepare' );
		$prepare->setAccessible( true );
		return $prepare->invoke( null, $data );
	}

	/**
	 * The committed contract.
	 *
	 * @return array<string, string[]>
	 */
	private function contract(): array {
		$contract = json_decode( (string) file_get_contents( self::CONTRACT ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertIsArray( $contract );
		return $contract;
	}

	/**
	 * An order that fills every list: a line with a SKU and item meta, a shipping address and method, totals.
	 */
	private function order(): \WC_Order {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		\WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'DE',
				'tax_rate'          => '19.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => '',
			)
		);
		$mug = new \WC_Product_Simple();
		$mug->set_props(
			array(
				'name'          => 'Mug',
				'sku'           => 'MUG-' . wp_generate_password( 6, false ),
				'regular_price' => '10',
			)
		);
		$mug->save();

		$address = array(
			'first_name' => 'Erika',
			'last_name'  => 'Mustermann',
			'company'    => 'Beispiel AG',
			'address_1'  => 'Hauptstr. 1',
			'city'       => 'Berlin',
			'postcode'   => '10115',
			'country'    => 'DE',
		);

		$order = new \WC_Order();
		$order->set_billing_address( $address );
		$order->set_shipping_address( $address );
		$order->set_currency( 'EUR' );
		$order->set_payment_method_title( 'Direct bank transfer' );
		$item_id = $order->add_product( $mug, 2 );
		$item    = $order->get_item( $item_id );
		$this->assertInstanceOf( \WC_Order_Item_Product::class, $item );
		$item->add_meta_data( 'Colour', 'Blue' );
		$item->save();

		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_props(
			array(
				'method_title' => 'Flat rate',
				'method_id'    => 'flat_rate',
				'total'        => '5',
			)
		);
		$order->add_item( $shipping );
		$order->calculate_totals();
		$order->save();
		return $order;
	}
}
