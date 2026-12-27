<?php
/**
 * The UBL 2.1 e-invoice of an issued invoice.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Einvoice;

/**
 * Builds a UBL 2.1 `Invoice` from an invoice record's snapshot alone (SPEC §12 F10): never the live order, never
 * Settings. Static, no hooks, no PDF code, no query. The same record gives the same bytes every time. Amounts are
 * the snapshot's strings; only the totals the snapshot has no key for (line sum, tax-exclusive and tax-inclusive
 * amounts) and a line's unit price are computed. The elements follow the schema's sequence order.
 */
final class UblInvoice {

	public const NS_INVOICE = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';
	public const NS_CAC     = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';
	public const NS_CBC     = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

	/**
	 * The XML.
	 *
	 * @param array<string, mixed> $record The `_perfpdf_invoice` record.
	 * @return string
	 * @throws EinvoiceUnavailable When the record is from before version 0.2.
	 */
	public static function xml( array $record ): string {
		$data = self::data( $record );

		$doc               = new \DOMDocument( '1.0', 'UTF-8' );
		$doc->formatOutput = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- DOM property.
		$root              = $doc->createElementNS( self::NS_INVOICE, 'Invoice' );
		$root->setAttributeNS( 'http://www.w3.org/2000/xmlns/', 'xmlns:cac', self::NS_CAC );
		$root->setAttributeNS( 'http://www.w3.org/2000/xmlns/', 'xmlns:cbc', self::NS_CBC );
		$doc->appendChild( $root );

		$currency = (string) ( $data['order']['currency'] ?? '' );
		$b        = new UblBuilder( $doc, $currency );
		$b->add( $root, 'cbc:UBLVersionID', '2.1' );
		$b->add( $root, 'cbc:ID', (string) ( $record['formatted'] ?? '' ) );
		$b->add( $root, 'cbc:IssueDate', substr( (string) ( $data['document']['date'] ?? '' ), 0, 10 ) );
		$b->add( $root, 'cbc:InvoiceTypeCode', '380' );
		$b->add( $root, 'cbc:DocumentCurrencyCode', $currency );
		$b->add( $b->add( $root, 'cac:OrderReference' ), 'cbc:ID', (string) ( $data['order']['number'] ?? '' ) );

		self::seller( $b, $root, (array) ( $data['shop'] ?? array() ) );
		self::buyer( $b, $root, (array) ( $data['billing'] ?? array() ) );
		$totals = self::totals( $data );
		self::allowance_charges( $b, $root, $data['amounts'] );
		self::tax_total( $b, $root, $data );
		self::monetary_total( $b, $root, $totals, $data['amounts'] );
		foreach ( array_values( $data['lines'] ) as $index => $line ) {
			self::line( $b, $root, $index + 1, (array) $line );
		}

		return (string) $doc->saveXML();
	}

	/**
	 * The snapshot, checked for the keys an e-invoice needs.
	 *
	 * @param array<string, mixed> $record The record.
	 * @return array<string, mixed>
	 * @throws EinvoiceUnavailable When a key is missing.
	 */
	private static function data( array $record ): array {
		$data = $record['data'] ?? null;
		$ok   = is_array( $data ) && array_key_exists( 'tax_summary', $data ) && is_array( $data['amounts'] ?? null ) && is_array( $data['lines'] ?? null );
		if ( $ok ) {
			foreach ( $data['lines'] as $line ) {
				$ok = $ok && is_array( $line ) && isset( $line['net']['amount'] );
			}
		}
		if ( ! $ok ) {
			throw new EinvoiceUnavailable( 'This invoice was issued before version 0.2.' );
		}
		return $data;
	}

	/**
	 * The seller.
	 *
	 * @param UblBuilder           $b    Builder.
	 * @param \DOMElement          $root Invoice.
	 * @param array<string, mixed> $shop The snapshot's shop block.
	 */
	private static function seller( UblBuilder $b, \DOMElement $root, array $shop ): void {
		$party = $b->add( $b->add( $root, 'cac:AccountingSupplierParty' ), 'cac:Party' );
		$b->add( $b->add( $party, 'cac:PartyName' ), 'cbc:Name', (string) ( $shop['name'] ?? '' ) );
		self::address( $b, $party, (array) ( $shop['address'] ?? array() ) );
		$tax_id = (string) ( $shop['tax_id'] ?? '' );
		if ( '' !== $tax_id ) {
			$scheme = $b->add( $party, 'cac:PartyTaxScheme' );
			$b->add( $scheme, 'cbc:CompanyID', $tax_id );
			$b->add( $b->add( $scheme, 'cac:TaxScheme' ), 'cbc:ID', 'VAT' );
		}
	}

	/**
	 * The buyer: billing company or name and address; no email or phone.
	 *
	 * @param UblBuilder           $b       Builder.
	 * @param \DOMElement          $root    Invoice.
	 * @param array<string, mixed> $billing The snapshot's billing block.
	 */
	private static function buyer( UblBuilder $b, \DOMElement $root, array $billing ): void {
		$name  = (string) ( $billing['name'] ?? '' );
		$party = $b->add( $b->add( $root, 'cac:AccountingCustomerParty' ), 'cac:Party' );
		$b->add( $b->add( $party, 'cac:PartyName' ), 'cbc:Name', '' !== (string) ( $billing['company'] ?? '' ) ? (string) $billing['company'] : $name );
		self::address( $b, $party, (array) ( $billing['address'] ?? array() ) );
		$b->add( $b->add( $party, 'cac:Contact' ), 'cbc:Name', $name );
	}

	/**
	 * A postal address with one line per address line.
	 *
	 * @param UblBuilder   $b      Builder.
	 * @param \DOMElement  $party  Party.
	 * @param array<mixed> $lines  Address lines.
	 */
	private static function address( UblBuilder $b, \DOMElement $party, array $lines ): void {
		$address = $b->add( $party, 'cac:PostalAddress' );
		foreach ( $lines as $line ) {
			$b->add( $b->add( $address, 'cac:AddressLine' ), 'cbc:Line', (string) $line );
		}
	}

	/**
	 * The discount, shipping and fees as document-level allowances and charges.
	 *
	 * @param UblBuilder           $b       Builder.
	 * @param \DOMElement          $root    Invoice.
	 * @param array<string, mixed> $amounts The snapshot's amounts.
	 */
	private static function allowance_charges( UblBuilder $b, \DOMElement $root, array $amounts ): void {
		foreach ( array(
			array( 'discount', 'false', 'Discount' ),
			array( 'shipping', 'true', 'Shipping' ),
			array( 'fees', 'true', 'Fees' ),
		) as $spec ) {
			$amount = self::amount( $amounts, $spec[0] );
			if ( (float) $amount > 0 ) {
				$node = $b->add( $root, 'cac:AllowanceCharge' );
				$b->add( $node, 'cbc:ChargeIndicator', $spec[1] );
				$b->add( $node, 'cbc:AllowanceChargeReason', $spec[2] );
				$b->money( $node, 'cbc:Amount', $amount );
			}
		}
	}

	/**
	 * The tax total and one subtotal per tax summary row.
	 *
	 * @param UblBuilder           $b    Builder.
	 * @param \DOMElement          $root Invoice.
	 * @param array<string, mixed> $data The snapshot.
	 */
	private static function tax_total( UblBuilder $b, \DOMElement $root, array $data ): void {
		$total = $b->add( $root, 'cac:TaxTotal' );
		$b->money( $total, 'cbc:TaxAmount', self::amount( $data['amounts'], 'tax' ) );
		foreach ( (array) $data['tax_summary'] as $row ) {
			$row      = (array) $row;
			$subtotal = $b->add( $total, 'cac:TaxSubtotal' );
			$b->money( $subtotal, 'cbc:TaxableAmount', self::amount( $row, 'base' ) );
			$b->money( $subtotal, 'cbc:TaxAmount', self::amount( $row, 'tax' ) );
			$category = $b->add( $subtotal, 'cac:TaxCategory' );
			$b->add( $category, 'cbc:Name', (string) ( $row['label'] ?? '' ) );
			$b->add( $category, 'cbc:Percent', (string) ( $row['rate'] ?? '0' ) );
			$b->add( $b->add( $category, 'cac:TaxScheme' ), 'cbc:ID', 'VAT' );
		}
	}

	/**
	 * The totals the snapshot has no key for: the line sum, the tax-exclusive and tax-inclusive amounts.
	 *
	 * @param array<string, mixed> $data The snapshot.
	 * @return array{lines: string, exclusive: string, inclusive: string}
	 */
	private static function totals( array $data ): array {
		$amounts  = $data['amounts'];
		$decimals = self::decimals( self::amount( $amounts, 'total' ) );
		$lines    = 0.0;
		foreach ( $data['lines'] as $line ) {
			$lines += (float) $line['net']['amount'];
		}
		$exclusive = $lines - (float) self::amount( $amounts, 'discount' ) + (float) self::amount( $amounts, 'shipping' ) + (float) self::amount( $amounts, 'fees' );
		return array(
			'lines'     => number_format( $lines, $decimals, '.', '' ),
			'exclusive' => number_format( $exclusive, $decimals, '.', '' ),
			'inclusive' => number_format( $exclusive + (float) self::amount( $amounts, 'tax' ), $decimals, '.', '' ),
		);
	}

	/**
	 * The legal monetary total.
	 *
	 * @param UblBuilder                                                 $b       Builder.
	 * @param \DOMElement                                                $root    Invoice.
	 * @param array{lines: string, exclusive: string, inclusive: string} $totals  Computed totals.
	 * @param array<string, mixed>                                       $amounts The snapshot's amounts.
	 */
	private static function monetary_total( UblBuilder $b, \DOMElement $root, array $totals, array $amounts ): void {
		$node     = $b->add( $root, 'cac:LegalMonetaryTotal' );
		$decimals = self::decimals( $totals['lines'] );
		$zero     = number_format( 0, $decimals, '.', '' );
		$b->money( $node, 'cbc:LineExtensionAmount', $totals['lines'] );
		$b->money( $node, 'cbc:TaxExclusiveAmount', $totals['exclusive'] );
		$b->money( $node, 'cbc:TaxInclusiveAmount', $totals['inclusive'] );
		$b->money( $node, 'cbc:AllowanceTotalAmount', self::amount( $amounts, 'discount', $zero ) );
		$b->money( $node, 'cbc:ChargeTotalAmount', number_format( (float) self::amount( $amounts, 'shipping' ) + (float) self::amount( $amounts, 'fees' ), $decimals, '.', '' ) );
		$b->money( $node, 'cbc:PayableAmount', self::amount( $amounts, 'total' ) );
	}

	/**
	 * One invoice line.
	 *
	 * @param UblBuilder           $b     Builder.
	 * @param \DOMElement          $root  Invoice.
	 * @param int                  $index 1-based position.
	 * @param array<string, mixed> $line  The snapshot's line.
	 */
	private static function line( UblBuilder $b, \DOMElement $root, int $index, array $line ): void {
		$node     = $b->add( $root, 'cac:InvoiceLine' );
		$net      = (string) $line['net']['amount'];
		$quantity = (int) ( $line['quantity'] ?? 0 );
		$b->add( $node, 'cbc:ID', (string) $index );
		$b->add( $node, 'cbc:InvoicedQuantity', (string) $quantity, array( 'unitCode' => 'C62' ) );
		$b->money( $node, 'cbc:LineExtensionAmount', $net );

		$item = $b->add( $node, 'cac:Item' );
		$b->add( $item, 'cbc:Name', (string) ( $line['name'] ?? '' ) );
		if ( '' !== (string) ( $line['sku'] ?? '' ) ) {
			$b->add( $b->add( $item, 'cac:SellersItemIdentification' ), 'cbc:ID', (string) $line['sku'] );
		}
		foreach ( (array) ( $line['tax_rates'] ?? array() ) as $rate ) {
			$category = $b->add( $item, 'cac:ClassifiedTaxCategory' );
			$b->add( $category, 'cbc:Percent', (string) $rate );
			$b->add( $b->add( $category, 'cac:TaxScheme' ), 'cbc:ID', 'VAT' );
		}

		$price = $quantity > 0 ? (float) $net / $quantity : (float) $net;
		$b->money( $b->add( $node, 'cac:Price' ), 'cbc:PriceAmount', number_format( $price, self::decimals( $net ), '.', '' ) );
	}

	/**
	 * A money value's decimal string from a block.
	 *
	 * @param array<mixed> $block   An amounts block or a tax row.
	 * @param string       $key     Key.
	 * @param string       $fallback Used when the key is missing.
	 */
	private static function amount( array $block, string $key, string $fallback = '0.00' ): string {
		return (string) ( $block[ $key ]['amount'] ?? $fallback );
	}

	/**
	 * The number of decimals in an amount string.
	 *
	 * @param string $amount Amount.
	 */
	private static function decimals( string $amount ): int {
		$dot = strpos( $amount, '.' );
		return false === $dot ? 0 : strlen( $amount ) - $dot - 1;
	}
}
