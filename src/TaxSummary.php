<?php
/**
 * The tax rows of an invoice, per rate.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Builds the tax summary of an order as issued (SPEC §12 F9): per tax rate, its label and rate, the amount
 * the rate applies to and the tax. Static, no hooks, no PDF code. Refunds are not subtracted: the record is
 * the order as issued (SPEC §7).
 */
final class TaxSummary {

	/**
	 * Test seam: when set, from_order() throws it, so the error path of DocumentData can be tested.
	 *
	 * @internal
	 * @var \Throwable|null
	 */
	public static ?\Throwable $fail_with = null;

	/**
	 * The rows, sorted by rate (numeric), then label.
	 *
	 * @param \WC_Order $order The order.
	 * @return list<array{label: string, rate: string, base: array{amount: string, text: string}, tax: array{amount: string, text: string}}>
	 * @throws \Throwable The test seam's exception.
	 */
	public static function from_order( \WC_Order $order ): array {
		if ( null !== self::$fail_with ) {
			throw self::$fail_with;
		}
		$currency = $order->get_currency();
		/**
		 * Per rate id: label, rate, the base so far and the tax.
		 *
		 * @var array<int, array{label: string, rate: string, base: float, tax: float}> $rows
		 */
		$rows = array();
		foreach ( $order->get_items( 'tax' ) as $tax_item ) {
			if ( $tax_item instanceof \WC_Order_Item_Tax ) {
				$rows[ $tax_item->get_rate_id() ] = array(
					'label' => $tax_item->get_label(),
					'rate'  => self::percent( (float) $tax_item->get_rate_percent() ),
					'base'  => 0.0,
					'tax'   => (float) $tax_item->get_tax_total() + (float) $tax_item->get_shipping_tax_total(),
				);
			}
		}
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			foreach ( self::rate_ids( $item, 'total' ) as $rate_id ) {
				if ( isset( $rows[ $rate_id ] ) ) {
					$rows[ $rate_id ]['base'] += (float) $item->get_total();
				}
			}
		}

		$rows = array_values( $rows );
		usort(
			$rows,
			static fn( array $a, array $b ): int => array( (float) $a['rate'], $a['label'] ) <=> array( (float) $b['rate'], $b['label'] )
		);
		return array_map(
			static fn( array $row ): array => array(
				'label' => $row['label'],
				'rate'  => $row['rate'],
				'base'  => DocumentData::money( $row['base'], $currency ),
				'tax'   => DocumentData::money( $row['tax'], $currency ),
			),
			$rows
		);
	}

	/**
	 * A line's rate percentages, in rate order; empty when untaxed.
	 *
	 * @param \WC_Order      $order The order.
	 * @param \WC_Order_Item $item  The line.
	 * @return list<string>
	 */
	public static function line_rates( \WC_Order $order, \WC_Order_Item $item ): array {
		$percents = array();
		foreach ( $order->get_items( 'tax' ) as $tax_item ) {
			if ( $tax_item instanceof \WC_Order_Item_Tax ) {
				$percents[ $tax_item->get_rate_id() ] = (float) $tax_item->get_rate_percent();
			}
		}
		$rates = array();
		foreach ( self::rate_ids( $item, 'subtotal' ) as $rate_id ) {
			if ( isset( $percents[ $rate_id ] ) ) {
				$rates[] = $percents[ $rate_id ];
			}
		}
		sort( $rates );
		return array_map( array( self::class, 'percent' ), $rates );
	}

	/**
	 * The rate ids a line has tax under, from its 'total' or 'subtotal' taxes.
	 *
	 * @param \WC_Order_Item $item The line.
	 * @param string         $part 'total' or 'subtotal'.
	 * @return list<int>
	 */
	private static function rate_ids( \WC_Order_Item $item, string $part ): array {
		$taxes = $item->get_taxes();
		$ids   = array();
		foreach ( (array) ( $taxes[ $part ] ?? array() ) as $rate_id => $amount ) {
			if ( '' !== (string) $amount ) {
				$ids[] = (int) $rate_id;
			}
		}
		return $ids;
	}

	/**
	 * A percentage as a decimal string without trailing zeros: "13", "7.5".
	 *
	 * @param float $rate The percentage.
	 */
	private static function percent( float $rate ): string {
		$text = number_format( $rate, 4, '.', '' );
		return rtrim( rtrim( $text, '0' ), '.' );
	}
}
