<?php
/**
 * Right-to-left text for the PDF engine (SPEC F6, Must never 4).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

use Performant\PdfInvoices\Rtl\Order;

/**
 * Dompdf lays every text run out left to right and draws one glyph per character, so Hebrew and Arabic come out
 * mirrored and Arabic letters unjoined. This class runs on the document's HTML before Dompdf, and is the only entry
 * point: each text run with right-to-left letters goes through Order::line() (joined letters from Rtl\Shaping, then
 * visual order), and in a right-to-left document table cells are mirrored here.
 */
final class Rtl {

	/**
	 * The HTML with every text run that holds right-to-left letters shaped and put in visual order, and, in a
	 * right-to-left document, table columns mirrored. The style sheet and the title are left alone.
	 *
	 * @param string $html The document's HTML.
	 * @param bool   $rtl  Whether the document's direction is right to left (the paragraphs' base direction).
	 */
	public static function html( string $html, bool $rtl ): string {
		if ( $rtl ) {
			$html = self::mirror_columns( $html );
		}
		if ( ! Order::has_rtl_letters( $html ) ) {
			return $html;
		}
		$body = strpos( $html, '<body' );
		$head = false === $body ? '' : substr( $html, 0, $body );
		$rest = false === $body ? $html : substr( $html, $body );

		return $head . (string) preg_replace_callback(
			'/>([^<]+)</u',
			static function ( array $m ) use ( $rtl ): string {
				if ( ! Order::has_rtl_letters( $m[1] ) ) {
					return $m[0];
				}
				$text = html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				return '>' . htmlspecialchars( Order::line( $text, $rtl ), ENT_NOQUOTES, 'UTF-8' ) . '<';
			},
			$rest
		);
	}

	/**
	 * Every table row's cells in reverse order: Dompdf lays table columns out left to right whatever the direction.
	 *
	 * @param string $html The document's HTML.
	 */
	private static function mirror_columns( string $html ): string {
		$dom = new \DOMDocument();
		// The XML declaration makes libxml read the HTML as UTF-8 whatever its meta tags say.
		if ( ! @$dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- HTML5 tags libxml does not know are fine here.
			return $html;
		}
		foreach ( iterator_to_array( $dom->getElementsByTagName( 'tr' ) ) as $row ) {
			$cells = array();
			foreach ( iterator_to_array( $row->childNodes ) as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM's own property.
				if ( $child instanceof \DOMElement && in_array( strtolower( $child->nodeName ), array( 'td', 'th' ), true ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM's own property.
					$cells[] = $row->removeChild( $child );
				}
			}
			foreach ( array_reverse( $cells ) as $cell ) {
				$row->appendChild( $cell );
			}
		}
		return "<!DOCTYPE html>\n" . $dom->saveHTML( $dom->documentElement ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM's own property.
	}
}
