<?php
/**
 * Small helper that writes UBL elements.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Einvoice;

/**
 * Adds `cac:` and `cbc:` elements to a DOMDocument for `UblInvoice`, escaping text and stripping characters XML 1.0
 * cannot hold. Internal to `UblInvoice`.
 */
final class UblBuilder {

	/**
	 * Constructor.
	 *
	 * @param \DOMDocument $doc      The document.
	 * @param string       $currency Currency code for every amount.
	 */
	public function __construct( private \DOMDocument $doc, private string $currency ) {}

	/**
	 * Append an element, with text when given.
	 *
	 * @param \DOMElement           $to     Element to add to.
	 * @param string                $name   Prefixed name: `cac:…` or `cbc:…`.
	 * @param string|null           $text   Text, or null for a container.
	 * @param array<string, string> $attrs  Attributes.
	 */
	public function add( \DOMElement $to, string $name, ?string $text = null, array $attrs = array() ): \DOMElement {
		$ns   = str_starts_with( $name, 'cac:' ) ? UblInvoice::NS_CAC : UblInvoice::NS_CBC;
		$node = $this->doc->createElementNS( $ns, $name );
		if ( null !== $text ) {
			$clean = (string) preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text );
			$node->appendChild( $this->doc->createTextNode( $clean ) );
		}
		foreach ( $attrs as $key => $value ) {
			$node->setAttribute( $key, $value );
		}
		$to->appendChild( $node );
		return $node;
	}

	/**
	 * Append an amount with its currency.
	 *
	 * @param \DOMElement $to     Element to add to.
	 * @param string      $name   Prefixed name.
	 * @param string      $amount Decimal string.
	 */
	public function money( \DOMElement $to, string $name, string $amount ): \DOMElement {
		return $this->add( $to, $name, $amount, array( 'currencyID' => $this->currency ) );
	}
}
