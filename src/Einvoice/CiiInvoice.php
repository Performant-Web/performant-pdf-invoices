<?php
/**
 * The Factur-X (CII) XML of an issued invoice.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Einvoice;

/**
 * Builds the Factur-X MINIMUM profile's CII XML from an invoice record's snapshot alone (SPEC §13 F12): never the
 * live order, never Settings. Static, no hooks, no PDF code, no query. The same record gives the same bytes. The
 * figures are the ones `UblInvoice` writes, so the two files never disagree.
 */
final class CiiInvoice {

	public const PROFILE      = 'MINIMUM';
	public const GUIDELINE_ID = 'urn:factur-x.eu:1p0:minimum';
	public const NS_RSM       = 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100';
	public const NS_RAM       = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';
	public const NS_UDT       = 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100';

	/**
	 * The XML.
	 *
	 * @param array<string, mixed> $record The `_perfpdf_invoice` record.
	 * @return string
	 * @throws EinvoiceUnavailable When the record is from before version 0.2 or before Factur-X.
	 */
	public static function xml( array $record ): string {
		$data = UblInvoice::data( $record );
		if ( ! is_array( $data['shop'] ?? null ) || ! array_key_exists( 'country', $data['shop'] ) ) {
			throw new EinvoiceUnavailable( 'This invoice was issued before Factur-X.' );
		}
		$currency = (string) ( $data['order']['currency'] ?? '' );
		$totals   = UblInvoice::totals( $data );

		$doc               = new \DOMDocument( '1.0', 'UTF-8' );
		$doc->formatOutput = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- DOM property.
		$root              = $doc->createElementNS( self::NS_RSM, 'rsm:CrossIndustryInvoice' );
		$root->setAttributeNS( 'http://www.w3.org/2000/xmlns/', 'xmlns:ram', self::NS_RAM );
		$root->setAttributeNS( 'http://www.w3.org/2000/xmlns/', 'xmlns:udt', self::NS_UDT );
		$doc->appendChild( $root );

		$context = self::add( $doc, $root, 'rsm:ExchangedDocumentContext' );
		self::add( $doc, self::add( $doc, $context, 'ram:GuidelineSpecifiedDocumentContextParameter' ), 'ram:ID', self::GUIDELINE_ID );

		$head = self::add( $doc, $root, 'rsm:ExchangedDocument' );
		self::add( $doc, $head, 'ram:ID', (string) ( $record['formatted'] ?? '' ) );
		self::add( $doc, $head, 'ram:TypeCode', '380' );
		$date = str_replace( '-', '', substr( (string) ( $data['document']['date'] ?? '' ), 0, 10 ) );
		self::add( $doc, self::add( $doc, $head, 'ram:IssueDateTime' ), 'udt:DateTimeString', $date, array( 'format' => '102' ) );

		$trade = self::add( $doc, $root, 'rsm:SupplyChainTradeTransaction' );
		self::agreement( $doc, $trade, $data );
		self::add( $doc, $trade, 'ram:ApplicableHeaderTradeDelivery' );
		self::settlement( $doc, $trade, $currency, $totals, $data['amounts'] );

		return (string) $doc->saveXML();
	}

	/**
	 * Seller, buyer and the order reference.
	 *
	 * @param \DOMDocument         $doc   Document.
	 * @param \DOMElement          $trade Transaction.
	 * @param array<string, mixed> $data  The snapshot.
	 */
	private static function agreement( \DOMDocument $doc, \DOMElement $trade, array $data ): void {
		$shop      = (array) $data['shop'];
		$billing   = (array) ( $data['billing'] ?? array() );
		$agreement = self::add( $doc, $trade, 'ram:ApplicableHeaderTradeAgreement' );

		$seller = self::add( $doc, $agreement, 'ram:SellerTradeParty' );
		self::add( $doc, $seller, 'ram:Name', (string) ( $shop['name'] ?? '' ) );
		self::add( $doc, self::add( $doc, $seller, 'ram:PostalTradeAddress' ), 'ram:CountryID', (string) $shop['country'] );
		$tax_id = (string) ( $shop['tax_id'] ?? '' );
		if ( '' !== $tax_id ) {
			self::add( $doc, self::add( $doc, $seller, 'ram:SpecifiedTaxRegistration' ), 'ram:ID', $tax_id, array( 'schemeID' => 'VA' ) );
		}

		$company = (string) ( $billing['company'] ?? '' );
		$buyer   = self::add( $doc, $agreement, 'ram:BuyerTradeParty' );
		self::add( $doc, $buyer, 'ram:Name', '' !== $company ? $company : (string) ( $billing['name'] ?? '' ) );
		self::add( $doc, self::add( $doc, $agreement, 'ram:BuyerOrderReferencedDocument' ), 'ram:IssuerAssignedID', (string) ( $data['order']['number'] ?? '' ) );
	}

	/**
	 * The currency and the four amounts.
	 *
	 * @param \DOMDocument                                               $doc      Document.
	 * @param \DOMElement                                                $trade    Transaction.
	 * @param string                                                     $currency Currency code.
	 * @param array{lines: string, exclusive: string, inclusive: string} $totals   Computed totals.
	 * @param array<string, mixed>                                       $amounts  The snapshot's amounts.
	 */
	private static function settlement( \DOMDocument $doc, \DOMElement $trade, string $currency, array $totals, array $amounts ): void {
		$settlement = self::add( $doc, $trade, 'ram:ApplicableHeaderTradeSettlement' );
		self::add( $doc, $settlement, 'ram:InvoiceCurrencyCode', $currency );
		$sum = self::add( $doc, $settlement, 'ram:SpecifiedTradeSettlementHeaderMonetarySummation' );
		self::add( $doc, $sum, 'ram:TaxBasisTotalAmount', $totals['exclusive'] );
		self::add( $doc, $sum, 'ram:TaxTotalAmount', (string) ( $amounts['tax']['amount'] ?? '0.00' ), array( 'currencyID' => $currency ) );
		self::add( $doc, $sum, 'ram:GrandTotalAmount', $totals['inclusive'] );
		self::add( $doc, $sum, 'ram:DuePayableAmount', (string) ( $amounts['total']['amount'] ?? '0.00' ) );
	}

	/**
	 * Append an element, with text when given; characters XML 1.0 cannot hold are dropped.
	 *
	 * @param \DOMDocument          $doc   Document.
	 * @param \DOMElement           $to    Parent.
	 * @param string                $name  Prefixed name.
	 * @param string|null           $text  Text, or null for a container.
	 * @param array<string, string> $attrs Attributes.
	 */
	private static function add( \DOMDocument $doc, \DOMElement $to, string $name, ?string $text = null, array $attrs = array() ): \DOMElement {
		$ns = match ( strstr( $name, ':', true ) ) {
			'rsm' => self::NS_RSM,
			'udt' => self::NS_UDT,
			default => self::NS_RAM,
		};
		$node = $doc->createElementNS( $ns, $name );
		if ( null !== $text ) {
			$clean = (string) preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text );
			$node->appendChild( $doc->createTextNode( $clean ) );
		}
		foreach ( $attrs as $key => $value ) {
			$node->setAttribute( $key, $value );
		}
		$to->appendChild( $node );
		return $node;
	}
}
