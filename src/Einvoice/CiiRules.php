<?php
/**
 * The checks a built Factur-X (CII) invoice must pass.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Einvoice;

/**
 * `CiiRules::check( $xml )` lists what is wrong with a MINIMUM-profile CII invoice (SPEC §13 F12): required parts
 * missing or empty, the wrong guideline ID, amounts without two decimals, totals that do not add up (to 0.01) and a
 * currencyID that differs from the invoice currency. An empty list passes. Static, no hooks.
 */
final class CiiRules {

	private const TRADE = '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/';
	private const AGREE = self::TRADE . 'ram:ApplicableHeaderTradeAgreement/';
	private const SETTL = self::TRADE . 'ram:ApplicableHeaderTradeSettlement/';
	private const SUM   = self::SETTL . 'ram:SpecifiedTradeSettlementHeaderMonetarySummation/';
	private const GUIDE = '/rsm:CrossIndustryInvoice/rsm:ExchangedDocumentContext/ram:GuidelineSpecifiedDocumentContextParameter/ram:ID';

	private const REQUIRED = array(
		'guideline ID'    => self::GUIDE,
		'invoice number'  => '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:ID',
		'type code'       => '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:TypeCode',
		'issue date'      => '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:IssueDateTime/udt:DateTimeString',
		'seller name'     => self::AGREE . 'ram:SellerTradeParty/ram:Name',
		'seller country'  => self::AGREE . 'ram:SellerTradeParty/ram:PostalTradeAddress/ram:CountryID',
		'buyer name'      => self::AGREE . 'ram:BuyerTradeParty/ram:Name',
		'currency'        => self::SETTL . 'ram:InvoiceCurrencyCode',
		'tax basis total' => self::SUM . 'ram:TaxBasisTotalAmount',
		'tax total'       => self::SUM . 'ram:TaxTotalAmount',
		'grand total'     => self::SUM . 'ram:GrandTotalAmount',
		'amount due'      => self::SUM . 'ram:DuePayableAmount',
	);

	private const AMOUNTS = array( 'TaxBasisTotalAmount', 'TaxTotalAmount', 'GrandTotalAmount', 'DuePayableAmount' );

	/**
	 * The problems, each naming its rule; empty when the XML passes.
	 *
	 * @param string $xml The CII invoice.
	 * @return list<string>
	 */
	public static function check( string $xml ): array {
		$doc  = new \DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$ok   = '' !== $xml && $doc->loadXML( $xml, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( ! $ok ) {
			return array( 'Not well-formed: the XML cannot be read.' );
		}

		$xpath = new \DOMXPath( $doc );
		$xpath->registerNamespace( 'rsm', CiiInvoice::NS_RSM );
		$xpath->registerNamespace( 'ram', CiiInvoice::NS_RAM );
		$xpath->registerNamespace( 'udt', CiiInvoice::NS_UDT );

		$problems = array();
		foreach ( self::REQUIRED as $name => $path ) {
			if ( '' === self::text( $xpath, $path ) ) {
				$problems[] = "Missing: {$name}";
			}
		}
		$guideline = self::text( $xpath, self::GUIDE );
		if ( '' !== $guideline && CiiInvoice::GUIDELINE_ID !== $guideline ) {
			$problems[] = 'Wrong guideline ID: ' . $guideline . ' (expected ' . CiiInvoice::GUIDELINE_ID . ')';
		}
		return array_merge( $problems, self::amounts( $xpath ), self::currency( $xpath ) );
	}

	/**
	 * Two decimals each, and basis plus tax equals the grand total.
	 *
	 * @param \DOMXPath $xpath The document.
	 * @return list<string>
	 */
	private static function amounts( \DOMXPath $xpath ): array {
		$problems = array();
		foreach ( self::AMOUNTS as $name ) {
			$value = self::text( $xpath, self::SUM . 'ram:' . $name );
			if ( '' !== $value && 1 !== preg_match( '/^-?\d+\.\d{2}$/', $value ) ) {
				$problems[] = "Amount without two decimals: {$name} ({$value})";
			}
		}
		$basis = (float) self::text( $xpath, self::SUM . 'ram:TaxBasisTotalAmount' );
		$tax   = (float) self::text( $xpath, self::SUM . 'ram:TaxTotalAmount' );
		$grand = (float) self::text( $xpath, self::SUM . 'ram:GrandTotalAmount' );
		if ( abs( round( $basis + $tax, 2 ) - round( $grand, 2 ) ) > 0.005 ) {
			$problems[] = "Totals do not add up: TaxBasisTotalAmount {$basis} + TaxTotalAmount {$tax} is not GrandTotalAmount {$grand}";
		}
		return $problems;
	}

	/**
	 * The TaxTotalAmount's currencyID equals the invoice currency.
	 *
	 * @param \DOMXPath $xpath The document.
	 * @return list<string>
	 */
	private static function currency( \DOMXPath $xpath ): array {
		$code = self::text( $xpath, self::SETTL . 'ram:InvoiceCurrencyCode' );
		$id   = self::text( $xpath, self::SUM . 'ram:TaxTotalAmount/@currencyID' );
		if ( '' !== $code && $id !== $code ) {
			return array( "Currency mismatch: currencyID {$id} is not {$code}" );
		}
		return array();
	}

	/**
	 * The trimmed text of the first node a path selects.
	 *
	 * @param \DOMXPath $xpath The document.
	 * @param string    $path  Path.
	 */
	private static function text( \DOMXPath $xpath, string $path ): string {
		return trim( (string) $xpath->evaluate( "string({$path})" ) );
	}
}
