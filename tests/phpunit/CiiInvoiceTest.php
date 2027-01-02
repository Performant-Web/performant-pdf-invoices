<?php
/**
 * CiiInvoice: the Factur-X MINIMUM XML built from a record's snapshot (F12).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Einvoice\CiiInvoice;
use Performant\PdfInvoices\Einvoice\CiiRules;
use Performant\PdfInvoices\Einvoice\EinvoiceUnavailable;
use Performant\PdfInvoices\Einvoice\UblInvoice;
use Performant\PdfInvoices\Settings;
use WP_UnitTestCase;

/**
 * Hand-made records (no WooCommerce needed), compared with the UBL file of the same record by XPath.
 */
class CiiInvoiceTest extends WP_UnitTestCase {

	/**
	 * A valid record with a seller country and a buyer email and phone.
	 *
	 * @return array<string, mixed>
	 */
	public static function record(): array {
		$record                             = UblRulesTest::record();
		$record['data']['shop']['country']  = 'DE';
		$record['data']['shop']['tax_id']   = 'DE123456789';
		$record['data']['billing']['email'] = 'ada@example.com';
		$record['data']['billing']['phone'] = '+49 555 0100';
		return $record;
	}

	public function test_the_figures_equal_the_snapshot_and_the_ubl_file() {
		foreach ( $this->variants() as $record ) {
			$cii = $this->cii( CiiInvoice::xml( $record ) );
			$ubl = $this->ubl( UblInvoice::xml( $record ) );

			$this->assertSame( $ubl->evaluate( 'string(/i:Invoice/cbc:ID)' ), $cii->evaluate( 'string(//rsm:ExchangedDocument/ram:ID)' ) );
			$this->assertSame( str_replace( '-', '', $ubl->evaluate( 'string(/i:Invoice/cbc:IssueDate)' ) ), $cii->evaluate( 'string(//udt:DateTimeString)' ) );
			$this->assertSame( $ubl->evaluate( 'string(/i:Invoice/cbc:DocumentCurrencyCode)' ), $cii->evaluate( 'string(//ram:InvoiceCurrencyCode)' ) );
			$this->assertSame( $ubl->evaluate( 'string(//cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount)' ), $cii->evaluate( 'string(//ram:TaxBasisTotalAmount)' ) );
			$this->assertSame( $ubl->evaluate( 'string(/i:Invoice/cac:TaxTotal/cbc:TaxAmount)' ), $cii->evaluate( 'string(//ram:TaxTotalAmount)' ) );
			$this->assertSame( $ubl->evaluate( 'string(//cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount)' ), $cii->evaluate( 'string(//ram:GrandTotalAmount)' ) );
			$this->assertSame( $ubl->evaluate( 'string(//cac:LegalMonetaryTotal/cbc:PayableAmount)' ), $cii->evaluate( 'string(//ram:DuePayableAmount)' ) );
			$this->assertSame( array(), CiiRules::check( CiiInvoice::xml( $record ) ) );
		}
	}

	public function test_the_parties_and_reference() {
		$x = $this->cii( CiiInvoice::xml( self::record() ) );
		$this->assertSame( CiiInvoice::GUIDELINE_ID, $x->evaluate( 'string(//ram:GuidelineSpecifiedDocumentContextParameter/ram:ID)' ) );
		$this->assertSame( '380', $x->evaluate( 'string(//ram:TypeCode)' ) );
		$this->assertSame( 'Shop', $x->evaluate( 'string(//ram:SellerTradeParty/ram:Name)' ) );
		$this->assertSame( 'DE', $x->evaluate( 'string(//ram:SellerTradeParty//ram:CountryID)' ) );
		$this->assertSame( 'VA', $x->evaluate( 'string(//ram:SpecifiedTaxRegistration/ram:ID/@schemeID)' ) );
		$this->assertSame( 'Ada', $x->evaluate( 'string(//ram:BuyerTradeParty/ram:Name)' ) );
		$this->assertSame( '7', $x->evaluate( 'string(//ram:BuyerOrderReferencedDocument/ram:IssuerAssignedID)' ) );

		$record                               = self::record();
		$record['data']['shop']['tax_id']     = '';
		$record['data']['billing']['company'] = 'Analytical Co';
		$x                                    = $this->cii( CiiInvoice::xml( $record ) );
		$this->assertSame( 0, (int) $x->evaluate( 'count(//ram:SpecifiedTaxRegistration)' ) );
		$this->assertSame( 'Analytical Co', $x->evaluate( 'string(//ram:BuyerTradeParty/ram:Name)' ) );
	}

	public function test_same_bytes_every_time_and_settings_do_not_matter() {
		$record = self::record();
		$first  = CiiInvoice::xml( $record );
		update_option( Settings::OPTION, array( 'shop_name' => 'Somebody Else' ) );
		$this->assertSame( $first, CiiInvoice::xml( $record ) );
		$this->assertStringNotContainsString( 'Somebody Else', $first );
		delete_option( Settings::OPTION );
	}

	public function test_the_buyers_email_and_phone_are_nowhere() {
		$xml = CiiInvoice::xml( self::record() );
		$this->assertStringNotContainsString( 'ada@example.com', $xml );
		$this->assertStringNotContainsString( '555 0100', $xml );
	}

	public function test_an_old_record_is_unavailable() {
		$record = self::record();
		unset( $record['data']['tax_summary'] );
		$this->expectException( EinvoiceUnavailable::class );
		$this->expectExceptionMessage( 'This invoice was issued before version 0.2.' );
		CiiInvoice::xml( $record );
	}

	public function test_a_record_without_a_shop_country_is_unavailable() {
		$record = self::record();
		unset( $record['data']['shop']['country'] );
		$this->expectException( EinvoiceUnavailable::class );
		$this->expectExceptionMessage( 'This invoice was issued before Factur-X.' );
		CiiInvoice::xml( $record );
	}

	/**
	 * A two-rate taxed, a tax-free and a discount-and-shipping record.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function variants(): array {
		$taxed                                   = self::record();
		$taxed['data']['tax_summary'][]          = UblRulesTest::tax_row( '0.00', '0.00' );
		$free                                    = self::record();
		$free['data']['tax_summary']             = array();
		$free['data']['amounts']                 = UblRulesTest::amounts( '30.00', '0.00', '0.00', '30.00' );
		$discount                                = self::record();
		$discount['data']['amounts']['discount'] = UblRulesTest::money( '3.00' );
		$discount['data']['amounts']['total']    = UblRulesTest::money( '35.00' );
		return array( self::record(), $taxed, $free, $discount );
	}

	/**
	 * XPath over a CII file.
	 *
	 * @param string $xml XML.
	 */
	private function cii( string $xml ): \DOMXPath {
		$doc = new \DOMDocument();
		$this->assertTrue( $doc->loadXML( $xml ) );
		$x = new \DOMXPath( $doc );
		$x->registerNamespace( 'rsm', CiiInvoice::NS_RSM );
		$x->registerNamespace( 'ram', CiiInvoice::NS_RAM );
		$x->registerNamespace( 'udt', CiiInvoice::NS_UDT );
		return $x;
	}

	/**
	 * XPath over a UBL file.
	 *
	 * @param string $xml XML.
	 */
	private function ubl( string $xml ): \DOMXPath {
		$doc = new \DOMDocument();
		$this->assertTrue( $doc->loadXML( $xml ) );
		$x = new \DOMXPath( $doc );
		$x->registerNamespace( 'i', UblInvoice::NS_INVOICE );
		$x->registerNamespace( 'cac', UblInvoice::NS_CAC );
		$x->registerNamespace( 'cbc', UblInvoice::NS_CBC );
		return $x;
	}
}
