<?php
/**
 * The checks a built UBL invoice must pass.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Einvoice;

/**
 * `UblRules::check( $xml )` lists what is wrong with a UBL invoice (SPEC §12 F10): required parts missing, totals
 * that do not add up (to 0.01), more than one currency. An empty list means it passes; callers treat anything else as
 * a build failure. Static, no hooks.
 */
final class UblRules {

	private const TOLERANCE = 0.01;

	private const REQUIRED = array(
		'UBLVersionID'                     => '/i:Invoice/cbc:UBLVersionID',
		'ID'                               => '/i:Invoice/cbc:ID',
		'IssueDate'                        => '/i:Invoice/cbc:IssueDate',
		'DocumentCurrencyCode'             => '/i:Invoice/cbc:DocumentCurrencyCode',
		'seller name'                      => '/i:Invoice/cac:AccountingSupplierParty/cac:Party/cac:PartyName/cbc:Name',
		'buyer name'                       => '/i:Invoice/cac:AccountingCustomerParty/cac:Party/cac:PartyName/cbc:Name',
		'InvoiceLine'                      => '/i:Invoice/cac:InvoiceLine',
		'TaxTotal'                         => '/i:Invoice/cac:TaxTotal',
		'LegalMonetaryTotal/PayableAmount' => '/i:Invoice/cac:LegalMonetaryTotal/cbc:PayableAmount',
	);

	/**
	 * The failures, each naming its rule; empty when the XML passes.
	 *
	 * @param string $xml The UBL invoice.
	 * @return list<string>
	 */
	public static function check( string $xml ): array {
		$doc  = new \DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$ok   = '' !== $xml && $doc->loadXML( $xml, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( ! $ok ) {
			return array( 'well-formed: the XML cannot be read.' );
		}

		$xpath = new \DOMXPath( $doc );
		$xpath->registerNamespace( 'i', UblInvoice::NS_INVOICE );
		$xpath->registerNamespace( 'cac', UblInvoice::NS_CAC );
		$xpath->registerNamespace( 'cbc', UblInvoice::NS_CBC );

		$failures = array();
		foreach ( self::REQUIRED as $name => $path ) {
			if ( array() === self::texts( $xpath, $path ) ) {
				$failures[] = "required: {$name} is missing.";
			}
		}
		return array_merge( $failures, self::totals( $xpath ), self::currencies( $xpath ) );
	}

	/**
	 * The sums.
	 *
	 * @param \DOMXPath $xpath The document.
	 * @return list<string>
	 */
	private static function totals( \DOMXPath $xpath ): array {
		$m        = '/i:Invoice/cac:LegalMonetaryTotal/';
		$lines    = self::sum( $xpath, '/i:Invoice/cac:InvoiceLine/cbc:LineExtensionAmount' );
		$subtotal = self::sum( $xpath, '/i:Invoice/cac:TaxTotal/cac:TaxSubtotal/cbc:TaxAmount' );
		$tax      = self::sum( $xpath, '/i:Invoice/cac:TaxTotal/cbc:TaxAmount' );
		$line_ext = self::sum( $xpath, $m . 'cbc:LineExtensionAmount' );
		$excl     = self::sum( $xpath, $m . 'cbc:TaxExclusiveAmount' );
		$incl     = self::sum( $xpath, $m . 'cbc:TaxInclusiveAmount' );
		$payable  = self::sum( $xpath, $m . 'cbc:PayableAmount' );
		$allow    = self::sum( $xpath, $m . 'cbc:AllowanceTotalAmount' );
		$charge   = self::sum( $xpath, $m . 'cbc:ChargeTotalAmount' );

		$rules    = array(
			'LineExtensionAmount equals the sum of the invoice lines' => array( $line_ext, $lines ),
			'TaxExclusiveAmount equals LineExtensionAmount minus AllowanceTotalAmount plus ChargeTotalAmount' => array( $excl, $line_ext - $allow + $charge ),
			'TaxInclusiveAmount equals TaxExclusiveAmount plus the TaxTotal TaxAmount' => array( $incl, $excl + $tax ),
			'PayableAmount equals TaxInclusiveAmount' => array( $payable, $incl ),
			'TaxTotal TaxAmount equals the sum of the TaxSubtotal amounts' => array( $tax, $subtotal ),
		);
		$failures = array();
		foreach ( $rules as $rule => $pair ) {
			if ( abs( $pair[0] - $pair[1] ) > self::TOLERANCE + 1e-9 ) {
				$failures[] = "totals: {$rule} ({$pair[0]} against {$pair[1]}).";
			}
		}
		return $failures;
	}

	/**
	 * One currency throughout: every currencyID equals DocumentCurrencyCode.
	 *
	 * @param \DOMXPath $xpath The document.
	 * @return list<string>
	 */
	private static function currencies( \DOMXPath $xpath ): array {
		$code = trim( (string) $xpath->evaluate( 'string(/i:Invoice/cbc:DocumentCurrencyCode)' ) );
		$seen = array();
		foreach ( self::texts( $xpath, '//@currencyID' ) as $currency ) {
			if ( $currency !== $code ) {
				$seen[ $currency ] = true;
			}
		}
		if ( array() === $seen ) {
			return array();
		}
		return array( "currency: amounts use {$code} and also " . implode( ', ', array_keys( $seen ) ) . '.' );
	}

	/**
	 * The sum of the numbers a path selects.
	 *
	 * @param \DOMXPath $xpath The document.
	 * @param string    $path  Path.
	 */
	private static function sum( \DOMXPath $xpath, string $path ): float {
		return array_sum( array_map( 'floatval', self::texts( $xpath, $path ) ) );
	}

	/**
	 * The text of every node a path selects, in document order.
	 *
	 * @param \DOMXPath $xpath The document.
	 * @param string    $path  Path.
	 * @return list<string>
	 */
	private static function texts( \DOMXPath $xpath, string $path ): array {
		$count = (int) $xpath->evaluate( "count({$path})" );
		$texts = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$texts[] = trim( (string) $xpath->evaluate( "string(({$path})[{$i}])" ) );
		}
		return $texts;
	}
}
