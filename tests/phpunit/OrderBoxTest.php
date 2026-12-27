<?php
/**
 * The order screen's "PDF documents" box: the invoice and its link, or why there is no link (#65; SPEC §7).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\PdfInvoices\Admin\OrderBox;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Download;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use WP_UnitTestCase;

/**
 * Covers src/Admin/OrderBox.php::render(), with HPOS on and off.
 *
 * Documents::issue() commits the suite's open transaction (see DocumentsTest), so tear_down() deletes the orders.
 */
class OrderBoxTest extends WP_UnitTestCase {

	private const WARNING = '<p class="notice notice-warning inline">Record changed outside the plugin, so no PDF can be made from it. Restore this order&#039;s record from a backup.</p>';

	private const NO_SLIP = '<p>No packing slip yet.</p>';

	/**
	 * Orders made by the current test, deleted in tear_down().
	 *
	 * @var int[]
	 */
	private array $order_ids = array();

	public static function set_up_before_class() {
		parent::set_up_before_class();
		Sequence::install();
	}

	public static function tear_down_after_class() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		parent::tear_down_after_class();
	}

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed in this test environment.' );
		}
		$this->empty_sequences();
		update_option( 'date_format', 'Y-m-d' );
	}

	public function tear_down() {
		global $wpdb;
		if ( class_exists( 'WooCommerce' ) ) {
			$this->delete_orders();
			delete_option( Settings::OPTION );
			$this->empty_sequences();
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		parent::tear_down();
	}

	public function test_with_hpos_on() {
		$this->assertTrue( OrderUtil::custom_orders_table_usage_is_enabled() );
		$this->assert_the_three_cases();
	}

	public function test_with_hpos_off() {
		update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
		try {
			$this->assertFalse( OrderUtil::custom_orders_table_usage_is_enabled() );
			$this->assert_the_three_cases();
		} finally {
			// Delete while their data store is still the one in use.
			$this->delete_orders();
			update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		}
	}

	public function test_rendering_the_box_loads_no_pdf_code() {
		$order   = $this->fresh( $this->issued() );
		$changed = $this->fresh( $this->changed( $this->issued() ) );
		$this->render( $order ); // Warm what any admin page has loaded anyway.

		$files = get_included_files();
		$this->render( $order );
		$this->render( $changed );
		$loaded = array_filter( array_diff( get_included_files(), $files ), static fn( $file ) => str_contains( $file, '/vendor-prefixed/' ) );
		$this->assertSame( array(), array_values( $loaded ) );
	}

	/**
	 * Intact record, changed record, no record, in the data store in use.
	 */
	private function assert_the_three_cases(): void {
		$intact  = $this->fresh( $this->issued() );
		$changed = $this->fresh( $this->changed( $this->issued() ) );
		$none    = $this->order();

		$record = Documents::get( $intact );
		$label  = sprintf( '<p>Invoice %s, %s</p>', $record['formatted'], wp_date( 'Y-m-d', (int) strtotime( $record['date'] ) ) );
		$html   = $this->render( $intact );
		$this->assertStringContainsString( $label, $html );
		$this->assertStringContainsString( sprintf( '<a href="%s" target="_blank" rel="noopener">Download invoice (PDF)</a>', esc_url( Download::url( $intact, 'invoice' ) ) ), $html );
		$this->assertStringNotContainsString( 'Record changed', $html );
		$this->assertStringContainsString( sprintf( '<a href="%s">Download e-invoice (XML)</a>', esc_url( Download::url( $intact, 'e-invoice' ) ) ), $html );

		$old    = $this->issued();
		$record = Documents::get( $old );
		unset( $record['data']['tax_summary'] );
		$record['hash'] = hash( 'sha256', (string) wp_json_encode( $record['data'] ) );
		$old->update_meta_data( Documents::META, $record );
		$old->save();
		$html = $this->render( $this->fresh( $old ) );
		$this->assertStringContainsString( '<p>No e-invoice for invoices issued before version 0.2.</p>', $html );
		$this->assertStringNotContainsString( 'e-invoice (XML)', $html );

		$record = Documents::get( $changed );
		$label  = sprintf( '<p>Invoice %s, %s</p>', $record['formatted'], wp_date( 'Y-m-d', (int) strtotime( $record['date'] ) ) );
		$html   = $this->render( $changed );
		$this->assertSame( $label . self::WARNING . self::NO_SLIP, $html );
		$this->assertStringNotContainsString( '<a ', $html );
		$this->assertStringNotContainsString( 'e-invoice', $html );

		$this->assertSame( '<p>No invoice yet.</p>' . self::NO_SLIP, $this->render( $none ) );
	}

	/**
	 * The box's HTML.
	 *
	 * @param \WC_Order $order The order.
	 */
	private function render( \WC_Order $order ): string {
		ob_start();
		( new OrderBox() )->render( $order );
		return (string) ob_get_clean();
	}

	/**
	 * Edit the order's record in the database, as someone outside the plugin would, leaving its hash.
	 *
	 * @param \WC_Order $order An issued order.
	 */
	private function changed( \WC_Order $order ): \WC_Order {
		global $wpdb;
		$record = Documents::get( $this->fresh( $order ) );
		$this->assertIsArray( $record );
		$record['data']['billing']['name'] = 'Someone Else';

		$where = array(
			OrderUtil::custom_orders_table_usage_is_enabled() ? 'order_id' : 'post_id' => $order->get_id(),
			'meta_key' => Documents::META, // phpcs:ignore WordPress.DB.SlowDBQuery
		);
		$this->assertSame( 1, $wpdb->update( OrderUtil::get_table_for_order_meta(), array( 'meta_value' => maybe_serialize( $record ) ), $where ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		wp_cache_flush();
		return $order;
	}

	/**
	 * An order with its invoice issued.
	 */
	private function issued(): \WC_Order {
		$order = $this->order();
		$this->assertIsArray( Documents::issue( $order ) );
		return $order;
	}

	/**
	 * A saved order with one line.
	 */
	private function order(): \WC_Order {
		$order = wc_create_order();
		$order->set_billing_first_name( 'Erika' );
		$order->set_billing_last_name( 'Mustermann' );
		$order->set_billing_country( 'DE' );
		$item = new \WC_Order_Item_Product();
		$item->set_props(
			array(
				'name'     => 'Notebook',
				'quantity' => 2,
				'subtotal' => 20,
				'total'    => 20,
			)
		);
		$order->add_item( $item );
		$order->calculate_totals( false );
		$order->save();
		$this->order_ids[] = $order->get_id();
		return $order;
	}

	/**
	 * The order as the database has it now, not a cached copy.
	 *
	 * @param \WC_Order $order The order.
	 */
	private function fresh( \WC_Order $order ): \WC_Order {
		wp_cache_flush();
		$fresh = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $fresh );
		return $fresh;
	}

	/**
	 * Delete this test's orders.
	 */
	private function delete_orders(): void {
		foreach ( $this->order_ids as $id ) {
			$order = wc_get_order( $id );
			if ( $order ) {
				$order->delete( true );
			}
		}
		$this->order_ids = array();
	}

	/**
	 * Remove every sequence row.
	 */
	private function empty_sequences(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
