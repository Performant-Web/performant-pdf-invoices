<?php
/**
 * CiiRules: the checks a built Factur-X MINIMUM invoice must pass (F12).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Einvoice\CiiInvoice;
use Performant\PdfInvoices\Einvoice\CiiRules;
use WP_UnitTestCase;

/**
 * Breaks a built invoice one way at a time.
 */
class CiiRulesTest extends WP_UnitTestCase {

	public function test_a_built_invoice_passes() {
		$this->assertSame( array(), CiiRules::check( CiiInvoice::xml( CiiInvoiceTest::record() ) ) );
	}

	public function test_each_rule_fails_on_its_own() {
		$cases = array(
			'Missing: seller country'     => array( '<ram:CountryID>DE</ram:CountryID>', '<ram:CountryID/>' ),
			'Missing: buyer name'         => array( '<ram:Name>Ada</ram:Name>', '<ram:Name/>' ),
			'Wrong guideline ID'          => array( CiiInvoice::GUIDELINE_ID, 'urn:factur-x.eu:1p0:basic' ),
			'Totals do not add up'        => array( '>38.00<', '>38.01<' ),
			'Currency mismatch'           => array( 'currencyID="EUR"', 'currencyID="USD"' ),
			'Amount without two decimals' => array( '>38.00<', '>38<' ),
		);
		foreach ( $cases as $message => $change ) {
			$xml = str_replace( $change[0], $change[1], CiiInvoice::xml( CiiInvoiceTest::record() ) );
			$this->assertNotSame( CiiInvoice::xml( CiiInvoiceTest::record() ), $xml, $message );
			$found = implode( "\n", CiiRules::check( $xml ) );
			$this->assertStringContainsString( $message, $found );
		}
	}

	public function test_unreadable_xml_fails() {
		$this->assertNotSame( array(), CiiRules::check( '<a>' ) );
	}
}
