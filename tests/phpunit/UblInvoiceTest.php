<?php
/**
 * UblInvoice: the UBL 2.1 e-invoice built from a record's snapshot (#216; F10).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Einvoice\EinvoiceUnavailable;
use Performant\PdfInvoices\Einvoice\UblInvoice;
use Performant\PdfInvoices\Einvoice\UblRules;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use WP_UnitTestCase;

/**
 * Issues real invoices (which commits, as in DocumentsTest) and reads the XML back with DOMXPath.
 */
class UblInvoiceTest extends WP_UnitTestCase {

	/**
	 * Orders made by the test.
	 *
	 * @var int[]
	 */
	private array $order_ids = array();

	public static function set_up_before_class() {
		parent::set_up_before_class();
		Sequence::install();
	}

	public static function tear_down_after_class() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		parent::tear_down_after_class();
	}

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed in this test environment.' );
		}
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		\WC_Cache_Helper::invalidate_cache_group( 'taxes' );
		update_option( Settings::OPTION, array( 'invoice_statuses' => array() ) );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_default_country', 'CA:ON' );
		update_option( 'woocommerce_price_num_decimals', '2' );
	}

	public function tear_down() {
		global $wpdb;
		if ( class_exists( 'WooCommerce' ) ) {
			foreach ( $this->order_ids as $id ) {
				$order = wc_get_order( $id );
				if ( $order ) {
					$order->delete( true );
				}
			}
			delete_option( Settings::OPTION );
			$wpdb->query( 'DELETE FROM ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$this->order_ids = array();
		parent::tear_down();
	}

	public function test_the_xml_equals_the_snapshot_and_two_calls_give_the_same_bytes() {
		$record = $this->issued_record( true );
		$data   = $record['data'];

		$xml = UblInvoice::xml( $record );
		$x   = $this->xpath( $xml );

		$this->assertSame( $record['formatted'], $x->evaluate( 'string(/i:Invoice/cbc:ID)' ) );
		$this->assertSame( substr( $data['document']['date'], 0, 10 ), $x->evaluate( 'string(/i:Invoice/cbc:IssueDate)' ) );
		$this->assertSame( 'CAD', $x->evaluate( 'string(/i:Invoice/cbc:DocumentCurrencyCode)' ) );
		$this->assertSame( '2.1', $x->evaluate( 'string(/i:Invoice/cbc:UBLVersionID)' ) );
		$this->assertSame( '380', $x->evaluate( 'string(/i:Invoice/cbc:InvoiceTypeCode)' ) );
		$this->assertSame( $data['order']['number'], $x->evaluate( 'string(/i:Invoice/cac:OrderReference/cbc:ID)' ) );
		$this->assertSame( $data['amounts']['total']['amount'], $x->evaluate( 'string(//cac:LegalMonetaryTotal/cbc:PayableAmount)' ) );
		$this->assertSame( $data['amounts']['tax']['amount'], $x->evaluate( 'string(/i:Invoice/cac:TaxTotal/cbc:TaxAmount)' ) );

		$lines = $x->query( '/i:Invoice/cac:InvoiceLine' );
		$this->assertCount( count( $data['lines'] ), $lines );
		foreach ( $data['lines'] as $i => $line ) {
			$path = '/i:Invoice/cac:InvoiceLine[' . ( $i + 1 ) . ']';
			$this->assertSame( (string) ( $i + 1 ), $x->evaluate( "string($path/cbc:ID)" ) );
			$this->assertSame( (string) $line['quantity'], $x->evaluate( "string($path/cbc:InvoicedQuantity)" ) );
			$this->assertSame( 'C62', $x->evaluate( "string($path/cbc:InvoicedQuantity/@unitCode)" ) );
			$this->assertSame( $line['net']['amount'], $x->evaluate( "string($path/cbc:LineExtensionAmount)" ) );
			$this->assertSame( 'CAD', $x->evaluate( "string($path/cbc:LineExtensionAmount/@currencyID)" ) );
		}

		$rows = $x->query( '/i:Invoice/cac:TaxTotal/cac:TaxSubtotal' );
		$this->assertCount( 2, $rows );
		foreach ( $data['tax_summary'] as $i => $row ) {
			$path = '/i:Invoice/cac:TaxTotal/cac:TaxSubtotal[' . ( $i + 1 ) . ']';
			$this->assertSame( $row['base']['amount'], $x->evaluate( "string($path/cbc:TaxableAmount)" ) );
			$this->assertSame( $row['tax']['amount'], $x->evaluate( "string($path/cbc:TaxAmount)" ) );
			$this->assertSame( $row['rate'], $x->evaluate( "string($path/cac:TaxCategory/cbc:Percent)" ) );
		}
		$this->assertSame( array( '5', '13' ), array_column( $data['tax_summary'], 'rate' ) );
		$this->assertSame( 1, (int) $x->evaluate( 'count(/i:Invoice/cac:AllowanceCharge[cbc:ChargeIndicator="false"])' ), 'The coupon is a discount.' );
		$this->assertSame( 1, (int) $x->evaluate( 'count(/i:Invoice/cac:AllowanceCharge[cbc:ChargeIndicator="true"])' ), 'Shipping is a charge.' );

		$this->assertSame( array(), UblRules::check( $xml ) );
		$this->assertSame( $xml, UblInvoice::xml( $record ) );
	}

	public function test_changing_the_shop_after_issue_does_not_change_the_seller() {
		$record = $this->issued_record( false );
		$before = UblInvoice::xml( $record );

		update_option(
			Settings::OPTION,
			array_merge(
				(array) get_option( Settings::OPTION ),
				array(
					'shop_name' => 'Somebody Else',
					'tax_id'    => 'XX999',
				)
			)
		);

		$this->assertSame( $before, UblInvoice::xml( $record ) );
		$this->assertStringNotContainsString( 'Somebody Else', $before );
	}

	public function test_a_record_without_a_tax_summary_is_unavailable() {
		$record = $this->issued_record( false );
		unset( $record['data']['tax_summary'] );

		$this->expectException( EinvoiceUnavailable::class );
		$this->expectExceptionMessage( 'This invoice was issued before version 0.2.' );
		UblInvoice::xml( $record );
	}

	public function test_a_tax_free_record_has_an_empty_tax_total_and_passes_the_rules() {
		$record = $this->issued_record( false, false );

		$xml = UblInvoice::xml( $record );
		$x   = $this->xpath( $xml );

		$this->assertSame( '0.00', $x->evaluate( 'string(/i:Invoice/cac:TaxTotal/cbc:TaxAmount)' ) );
		$this->assertSame( 0, (int) $x->evaluate( 'count(/i:Invoice/cac:TaxTotal/cac:TaxSubtotal)' ) );
		$this->assertSame( array(), UblRules::check( $xml ) );
	}

	public function test_the_party_tax_scheme_is_there_only_with_a_tax_id() {
		$record                           = $this->issued_record( false );
		$record['data']['shop']['tax_id'] = '';
		$without                          = $this->xpath( UblInvoice::xml( $record ) );
		$this->assertSame( 0, (int) $without->evaluate( 'count(//cac:AccountingSupplierParty//cac:PartyTaxScheme)' ) );

		$record['data']['shop']['tax_id'] = 'CA 123';
		$with                             = $this->xpath( UblInvoice::xml( $record ) );
		$this->assertSame( 'CA 123', $with->evaluate( 'string(//cac:AccountingSupplierParty//cac:PartyTaxScheme/cbc:CompanyID)' ) );
		$this->assertSame( 'VAT', $with->evaluate( 'string(//cac:AccountingSupplierParty//cac:PartyTaxScheme/cac:TaxScheme/cbc:ID)' ) );
	}

	public function test_the_buyer_is_the_company_else_the_name_and_has_no_email_or_phone() {
		$record = $this->issued_record( false );
		$xml    = UblInvoice::xml( $record );
		$x      = $this->xpath( $xml );
		$this->assertSame( 'Ada Lovelace', $x->evaluate( 'string(//cac:AccountingCustomerParty//cac:PartyName/cbc:Name)' ) );
		$this->assertStringNotContainsString( 'ada@example.com', $xml );

		$record['data']['billing']['company'] = 'Analytical & Co';
		$x                                    = $this->xpath( UblInvoice::xml( $record ) );
		$this->assertSame( 'Analytical & Co', $x->evaluate( 'string(//cac:AccountingCustomerParty//cac:PartyName/cbc:Name)' ) );
		$this->assertSame( 'Ada Lovelace', $x->evaluate( 'string(//cac:AccountingCustomerParty//cac:Contact/cbc:Name)' ) );
	}

	/**
	 * DOMXPath over the XML with the UBL prefixes registered (i = the Invoice namespace).
	 *
	 * @param string $xml XML.
	 */
	private function xpath( string $xml ): \DOMXPath {
		$doc = new \DOMDocument();
		$this->assertTrue( $doc->loadXML( $xml ) );
		$x = new \DOMXPath( $doc );
		$x->registerNamespace( 'i', UblInvoice::NS_INVOICE );
		$x->registerNamespace( 'cac', UblInvoice::NS_CAC );
		$x->registerNamespace( 'cbc', UblInvoice::NS_CBC );
		return $x;
	}

	/**
	 * An invoice record issued through Documents::issue().
	 *
	 * @param bool $rich   Two rates, shipping and a coupon (else one line, one rate).
	 * @param bool $taxed  Whether the rates exist.
	 * @return array<string, mixed>
	 */
	private function issued_record( bool $rich, bool $taxed = true ): array {
		update_option(
			Settings::OPTION,
			array(
				'invoice_statuses' => array(),
				'shop_name'        => 'Fixture Coffee',
				'tax_id'           => 'CA 123',
				'address'          => "1 Bean St\nToronto",
			)
		);
		if ( $taxed ) {
			$this->rate( 'GST', '5', 'reduced-rate' );
			$this->rate( 'HST', '13', 'standard' );
		}
		$order = new \WC_Order();
		$order->set_currency( 'CAD' );
		$address = array(
			'first_name' => 'Ada',
			'last_name'  => 'Lovelace',
			'email'      => 'ada@example.com',
			'address_1'  => '5 Main St',
			'city'       => 'Toronto',
			'country'    => 'CA',
			'state'      => 'ON',
		);
		$order->set_address( $address, 'billing' );
		$order->set_address( $address, 'shipping' );
		$specs = $rich ? array( array( '10', 2, '' ), array( '20', 1, 'reduced-rate' ) ) : array( array( '10', 1, '' ) );
		foreach ( $specs as $spec ) {
			$product = new \WC_Product_Simple();
			$product->set_props(
				array(
					'name'          => 'Item',
					'regular_price' => $spec[0],
					'sku'           => 'SKU-' . $spec[0],
					'tax_class'     => $spec[2],
				)
			);
			$product->save();
			$order->add_product( $product, $spec[1] );
		}
		if ( $rich ) {
			$ship = new \WC_Order_Item_Shipping();
			$ship->set_props(
				array(
					'method_title' => 'Flat rate',
					'method_id'    => 'flat_rate',
					'total'        => '5',
				)
			);
			$order->add_item( $ship );
		}
		if ( $rich ) {
			$coupon = new \WC_Coupon();
			$coupon->set_props(
				array(
					'code'          => 'save3',
					'discount_type' => 'fixed_cart',
					'amount'        => '3',
				)
			);
			$coupon->save();
			$order->apply_coupon( $coupon );
		}
		$order->calculate_totals();
		$order->save();
		$this->order_ids[] = $order->get_id();

		$record = Documents::issue( $order );
		$this->assertIsArray( $record );
		return $record;
	}

	/**
	 * A tax rate for Ontario.
	 *
	 * @param string $name      Label.
	 * @param string $percent   Rate.
	 * @param string $tax_class Slug, 'standard' for the default.
	 */
	private function rate( string $name, string $percent, string $tax_class ): void {
		if ( 'reduced-rate' === $tax_class ) {
			\WC_Tax::create_tax_class( 'Reduced rate' );
		}
		\WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'CA',
				'tax_rate_state'    => 'ON',
				'tax_rate'          => $percent,
				'tax_rate_name'     => $name,
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 0,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => 'standard' === $tax_class ? '' : $tax_class,
			)
		);
	}
}
