<?php
/**
 * The snapshot of an order that a document is built from.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Turns an order into one plain array holding everything an invoice or packing slip prints (SPEC §7, F7).
 *
 * An issued invoice never changes, so templates read only this array, never the live order, and the
 * issuer stores it. Every value is a string, integer, boolean or array, so it survives a JSON round trip.
 * Money is formatted here, at issue time, so later changes to the store's currency settings don't
 * change an issued document. Reads the order only through its CRUD getters, so it works with HPOS on
 * or off; shop settings come in through $shop rather than being read here.
 */
final class DocumentData {

	public const VERSION      = 1;
	public const INVOICE      = 'invoice';
	public const PACKING_SLIP = 'packing-slip';

	/**
	 * Build the snapshot.
	 *
	 * @param \WC_Order            $order The order.
	 * @param string               $type  DocumentData::INVOICE or DocumentData::PACKING_SLIP.
	 * @param array<string, mixed> $shop  Shop details: name, address (lines), tax_id, logo, accent, footer,
	 *                                    and tax_display ('incl' or 'excl': how line prices and totals show tax).
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException For an unknown document type.
	 */
	public static function from_order( \WC_Order $order, string $type, array $shop ): array {
		if ( ! in_array( $type, array( self::INVOICE, self::PACKING_SLIP ), true ) ) {
			throw new \InvalidArgumentException( esc_html( "Unknown document type: {$type}" ) );
		}
		$amounts     = self::INVOICE === $type;
		$tax_display = self::tax_display( $order, $shop );

		$data = array(
			'version'  => self::VERSION,
			'type'     => $type,
			'document' => array(
				'number' => '',
				'date'   => '',
			),
			'shop'     => self::shop( $shop ),
			'order'    => self::order( $order ),
			'billing'  => self::billing( $order ),
			'shipping' => self::shipping( $order ),
			'lines'    => self::lines( $order, $amounts, $tax_display ),
			'totals'   => $amounts ? self::totals( $order, $tax_display ) : array(),
			'locale'   => get_locale(),
			'rtl'      => self::site_is_rtl(),
		);
		if ( self::INVOICE === $type ) {
			// Part of the hashed snapshot once issued: this invoice prints as Factur-X, forever (SPEC F12).
			$data['document']['facturx'] = Einvoice\CiiInvoice::PROFILE;
		}
		if ( $amounts ) {
			$data['amounts'] = self::amounts( $order );
			$summary         = self::tax_summary( $order );
			if ( null !== $summary ) {
				$data['tax_summary'] = $summary;
			}
		}

		/**
		 * Filters the snapshot a document is built from, before it is stored.
		 *
		 * @param array<string, mixed> $data  The snapshot.
		 * @param \WC_Order            $order The order.
		 * @param string               $type  'invoice' or 'packing-slip'.
		 */
		$filtered = apply_filters( 'perfpdf_document_data', $data, $order, $type );
		// A callback can return anything; a broken one must not break the document.
		return is_array( $filtered ) ? $filtered : $data; // @phpstan-ignore function.alreadyNarrowedType
	}

	/**
	 * The shop block, copied from the settings passed in.
	 *
	 * @param array<string, mixed> $shop Shop details.
	 * @return array<string, mixed>
	 */
	private static function shop( array $shop ): array {
		return array(
			'name'    => (string) ( $shop['name'] ?? '' ),
			'address' => array_values( array_map( 'strval', (array) ( $shop['address'] ?? array() ) ) ),
			'country' => (string) ( $shop['country'] ?? '' ),
			'tax_id'  => (string) ( $shop['tax_id'] ?? '' ),
			'logo'    => (int) ( $shop['logo'] ?? 0 ),
			'accent'  => (string) ( $shop['accent'] ?? '' ),
			'footer'  => (string) ( $shop['footer'] ?? '' ),
		);
	}

	/**
	 * The order block.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string, mixed>
	 */
	private static function order( \WC_Order $order ): array {
		$created = $order->get_date_created();
		return array(
			'id'             => $order->get_id(),
			'number'         => (string) $order->get_order_number(),
			'date'           => $created ? gmdate( 'c', $created->getTimestamp() ) : '',
			'status'         => $order->get_status(),
			'currency'       => $order->get_currency(),
			'payment_method' => $order->get_payment_method_title(),
			'customer_note'  => $order->get_customer_note(),
		);
	}

	/**
	 * The billing block.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string, mixed>
	 */
	private static function billing( \WC_Order $order ): array {
		return array(
			'name'    => trim( $order->get_formatted_billing_full_name() ),
			'company' => $order->get_billing_company(),
			'address' => self::address_lines( $order->get_address( 'billing' ) ),
			'email'   => $order->get_billing_email(),
			'phone'   => $order->get_billing_phone(),
		);
	}

	/**
	 * The shipping block; name, company and address are empty when the order has no shipping address.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string, mixed>
	 */
	private static function shipping( \WC_Order $order ): array {
		$has_address = $order->has_shipping_address();
		return array(
			'name'    => $has_address ? trim( $order->get_formatted_shipping_full_name() ) : '',
			'company' => $has_address ? $order->get_shipping_company() : '',
			'address' => $has_address ? self::address_lines( $order->get_address( 'shipping' ) ) : array(),
			'method'  => $order->get_shipping_method(),
		);
	}

	/**
	 * Address lines in the country's format, without the name and company (they have their own keys).
	 *
	 * @param array<string, string> $address An order address.
	 * @return list<string>
	 */
	private static function address_lines( array $address ): array {
		unset( $address['first_name'], $address['last_name'], $address['company'] );
		$formatted = WC()->countries->get_formatted_address( $address, "\n" );
		$lines     = array_map( array( self::class, 'plain' ), explode( "\n", $formatted ) );
		return array_values( array_filter( $lines, static fn( string $line ): bool => '' !== $line ) );
	}

	/**
	 * The product lines; a packing slip's have no price or total.
	 *
	 * @param \WC_Order $order       The order.
	 * @param bool      $amounts     Whether to include amounts.
	 * @param string    $tax_display 'incl' or 'excl'.
	 * @return list<array<string, mixed>>
	 */
	private static function lines( \WC_Order $order, bool $amounts, string $tax_display ): array {
		$currency = $order->get_currency();
		$incl     = 'incl' === $tax_display;
		$lines    = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			$line    = array(
				'name'     => self::plain( $item->get_name() ),
				'sku'      => $product ? (string) $product->get_sku() : '',
				'meta'     => self::item_meta( $item ),
				'quantity' => (int) $item->get_quantity(),
			);
			if ( $amounts ) {
				$line['price'] = self::money( (float) $order->get_item_subtotal( $item, $incl, false ), $currency );
				$line['total'] = self::money( (float) $order->get_line_subtotal( $item, $incl, false ), $currency );
				$line['net']   = self::money( (float) $order->get_line_subtotal( $item, false, false ), $currency );
				$line['tax']   = self::money( (float) $item->get_subtotal_tax(), $currency );

				$line['tax_rates'] = TaxSummary::line_rates( $order, $item );
			}
			$lines[] = $line;
		}
		return $lines;
	}

	/**
	 * The item meta a customer sees (variation attributes, add-on choices), as label and value pairs.
	 *
	 * @param \WC_Order_Item_Product $item The line.
	 * @return list<array{label: string, value: string}>
	 */
	private static function item_meta( \WC_Order_Item_Product $item ): array {
		$meta = array();
		foreach ( $item->get_formatted_meta_data() as $entry ) {
			$meta[] = array(
				'label' => self::plain( (string) $entry->display_key ),
				'value' => self::plain( (string) $entry->display_value ),
			);
		}
		return $meta;
	}

	/**
	 * WooCommerce's totals rows, in its order, as plain text: the same rows as in the order emails.
	 *
	 * @param \WC_Order $order       The order.
	 * @param string    $tax_display 'incl' or 'excl'.
	 * @return list<array{key: string, label: string, value: string}>
	 */
	private static function totals( \WC_Order $order, string $tax_display ): array {
		$rows = array();
		foreach ( $order->get_order_item_totals( $tax_display ) as $key => $row ) {
			$rows[] = array(
				'key'   => (string) $key,
				'label' => self::plain( (string) $row['label'] ),
				'value' => self::plain( (string) $row['value'] ),
			);
		}
		return $rows;
	}

	/**
	 * The amounts as decimals, net figures first, for e-invoices (F10).
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string, array{amount: string, text: string}>
	 */
	private static function amounts( \WC_Order $order ): array {
		$currency = $order->get_currency();
		return array(
			'subtotal' => self::money( (float) $order->get_subtotal(), $currency ),
			'discount' => self::money( (float) $order->get_discount_total(), $currency ),
			'shipping' => self::money( (float) $order->get_shipping_total(), $currency ),
			'fees'     => self::money( (float) $order->get_total_fees(), $currency ),
			'tax'      => self::money( (float) $order->get_total_tax(), $currency ),
			'total'    => self::money( (float) $order->get_total(), $currency ),
		);
	}

	/**
	 * The tax summary, or null (and one log line) when it could not be built: issuing goes on (SPEC §5.2, §5.5).
	 *
	 * @param \WC_Order $order The order.
	 * @return list<array<string, mixed>>|null
	 */
	private static function tax_summary( \WC_Order $order ): ?array {
		try {
			return TaxSummary::from_order( $order );
		} catch ( \Throwable $e ) {
			wc_get_logger()->error(
				sprintf( 'Order %d: tax summary not built: %s', $order->get_id(), $e->getMessage() ),
				array( 'source' => 'performant-pdf-invoices' )
			);
			return null;
		}
	}

	/**
	 * A money value: the raw decimal string, and the text WooCommerce formats for the currency.
	 *
	 * @param float  $amount   The amount.
	 * @param string $currency Currency code.
	 * @return array{amount: string, text: string}
	 */
	public static function money( float $amount, string $currency ): array {
		return array(
			'amount' => (string) wc_format_decimal( $amount, wc_get_price_decimals() ),
			'text'   => self::plain( wc_price( $amount, array( 'currency' => $currency ) ) ),
		);
	}

	/**
	 * How tax shows: the shop's setting when passed in, otherwise how the order's prices were entered.
	 *
	 * @param \WC_Order            $order The order.
	 * @param array<string, mixed> $shop  Shop details.
	 */
	private static function tax_display( \WC_Order $order, array $shop ): string {
		$display = $shop['tax_display'] ?? '';
		if ( in_array( $display, array( 'incl', 'excl' ), true ) ) {
			return $display;
		}
		return $order->get_prices_include_tax() ? 'incl' : 'excl';
	}

	/**
	 * Whether the site's language (not the current user's) is written right to left.
	 */
	private static function site_is_rtl(): bool {
		$switched = switch_to_locale( get_locale() );
		$rtl      = is_rtl();
		if ( $switched ) {
			restore_previous_locale();
		}
		return $rtl;
	}

	/**
	 * Markup to plain text: tags stripped, entities decoded, outer white space trimmed.
	 *
	 * @param string $html Markup.
	 */
	private static function plain( string $html ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
