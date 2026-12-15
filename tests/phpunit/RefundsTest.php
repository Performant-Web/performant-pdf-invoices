<?php
/**
 * Refunds: the invoice is marked refunded beside the record, never in it (#37; SPEC decision 2, Must never 1).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\PdfInvoices\Admin\OrderBox;
use Performant\PdfInvoices\Admin\StatusScreen;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Refunds;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use Performant\PdfInvoices\Storage;
use WP_UnitTestCase;

/**
 * Covers src/Refunds.php and its marker in src/Admin/OrderBox.php.
 *
 * Documents::issue() commits the suite's open transaction (see DocumentsTest), so tear_down() deletes the orders.
 */
class RefundsTest extends WP_UnitTestCase {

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
	}

	public function tear_down() {
		global $wpdb;
		if ( class_exists( 'WooCommerce' ) ) {
			$this->delete_orders();
			delete_option( Settings::OPTION );
			$wpdb->query( 'DELETE FROM ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->remove_dir( Storage::base_dir() );
		}
		parent::tear_down();
	}

	public function test_the_refund_hook_is_registered_by_class_name() {
		$this->assertSame( 10, has_action( 'woocommerce_order_refunded', array( Refunds::class, 'mark' ) ) );
	}

	public function test_a_full_refund_marks_the_invoice_and_leaves_the_record_as_issued() {
		$order  = $this->issued();
		$before = $this->raw_record( $order );

		$refund = $this->refund( $order, '20.00' );

		$order = $this->fresh( $order );
		$marks = Refunds::marks( $order );
		$this->assertCount( 1, $marks );
		$this->assertSame( $refund->get_id(), $marks[0]['refund_id'] );
		$this->assertSame( '20.00', $marks[0]['amount'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', $marks[0]['date'] );
		$this->assertSame( 'Refunded', Refunds::label( $order ) );

		$this->assertSame( $before, $this->raw_record( $order ), 'The invoice meta is byte-for-byte unchanged.' );
		$record = Documents::get( $order );
		$this->assertSame( 'issued', $record['status'] );
		$this->assertTrue( StatusScreen::intact( $record ), 'Its hash still matches.' );
		$this->assertContains( 'Invoice ' . $record['formatted'] . ' marked as refunded.', $this->notes( $order ) );
	}

	public function test_a_partial_refund_then_the_rest() {
		$order = $this->issued();
		$this->refund( $order, '5.00' );

		$order = $this->fresh( $order );
		$this->assertSame( 'Partly refunded', Refunds::label( $order ) );
		$formatted = Documents::get( $order )['formatted'];
		$this->assertContains( 'Invoice ' . $formatted . ' marked as partly refunded.', $this->notes( $order ) );

		$this->refund( $order, '15.00' );

		$order = $this->fresh( $order );
		$this->assertCount( 2, Refunds::marks( $order ) );
		$this->assertSame( array( '5.00', '15.00' ), array_column( Refunds::marks( $order ), 'amount' ) );
		$this->assertSame( 'Refunded', Refunds::label( $order ) );
		$this->assertContains( 'Invoice ' . $formatted . ' marked as refunded.', $this->notes( $order ) );
	}

	public function test_the_same_refund_is_marked_once() {
		$order  = $this->issued();
		$refund = $this->refund( $order, '5.00' );

		Refunds::mark( $order->get_id(), $refund->get_id() );

		$this->assertCount( 1, Refunds::marks( $this->fresh( $order ) ) );
	}

	public function test_a_refund_on_an_order_without_an_invoice_writes_nothing() {
		$order = $this->order();
		$this->refund( $order, '20.00' );

		$order = $this->fresh( $order );
		$this->assertSame( '', $order->get_meta( Refunds::META, true, 'edit' ) );
		$this->assertNull( Documents::get( $order ) );
		$this->assertSame( '', Refunds::label( $order ) );
		foreach ( $this->notes( $order ) as $note ) {
			$this->assertStringNotContainsString( 'Invoice', $note );
		}
	}

	public function test_in_files_mode_the_stored_pdf_is_unchanged() {
		$order = $this->issued();
		$pdf   = Storage::invoice_pdf( $order );
		$this->assertIsString( $pdf );
		$file = Storage::invoice_file( $order, Documents::get( $order ) );
		$this->assertFileExists( $file );

		$this->refund( $order, '20.00' );

		$order = $this->fresh( $order );
		$this->assertSame( $file, Storage::invoice_file( $order, Documents::get( $order ) ) );
		$this->assertSame( $pdf, file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
		$this->assertSame( $pdf, Storage::invoice_pdf( $order ) );
	}

	public function test_in_snapshot_mode_the_reprint_is_unchanged() {
		update_option( Settings::OPTION, array_merge( Settings::get(), array( 'storage' => 'snapshot' ) ) );
		$order  = $this->issued();
		$before = PdfText::extract( $this->pdf( $order ) );
		if ( null === $before ) {
			$this->markTestSkipped( 'pdftotext is not installed.' );
		}

		$this->refund( $order, '20.00' );

		$after = PdfText::extract( $this->pdf( $this->fresh( $order ) ) );
		$this->assertSame( $before, $after );
		$this->assertStringNotContainsStringIgnoringCase( 'refund', (string) $after );
	}

	public function test_the_order_box_shows_the_marker() {
		$order = $this->issued();
		$this->assertStringNotContainsString( 'perfpdf-refunded', $this->box( $order ) );

		$this->refund( $order, '5.00' );
		$this->assertStringContainsString( '<strong class="perfpdf-refunded">Partly refunded</strong>', $this->box( $this->fresh( $order ) ) );

		$this->refund( $order, '15.00' );
		$this->assertStringContainsString( '<strong class="perfpdf-refunded">Refunded</strong>', $this->box( $this->fresh( $order ) ) );
	}

	public function test_the_refund_deleted_hook_is_registered_by_class_name() {
		$this->assertSame( 10, has_action( 'woocommerce_refund_deleted', array( Refunds::class, 'unmark' ) ) );
	}

	public function test_deleting_the_only_refund_removes_the_mark() {
		$order  = $this->issued();
		$before = $this->raw_record( $order );
		$refund = $this->refund( $order, '5.00' );

		$this->delete_refund( $refund );

		$order = $this->fresh( $order );
		$this->assertSame( '', $order->get_meta( Refunds::META, true, 'edit' ) );
		$this->assertSame( '', Refunds::label( $order ) );
		$formatted = Documents::get( $order )['formatted'];
		$this->assertSame( 'Refund removed; invoice ' . $formatted . ' no longer marked as refunded.', $this->newest_note( $order ) );
		$this->assertSame( $before, $this->raw_record( $order ), 'The invoice meta is byte-for-byte unchanged.' );
		$this->assertTrue( StatusScreen::intact( Documents::get( $order ) ) );
	}

	public function test_deleting_the_second_of_two_partial_refunds_keeps_the_first() {
		$order  = $this->issued();
		$before = $this->raw_record( $order );
		$first  = $this->refund( $order, '5.00' );
		$second = $this->refund( $this->fresh( $order ), '6.00' );

		$this->delete_refund( $second );

		$order = $this->fresh( $order );
		$this->assertSame( array( $first->get_id() ), array_column( Refunds::marks( $order ), 'refund_id' ) );
		$this->assertSame( 'Partly refunded', Refunds::label( $order ) );
		$formatted = Documents::get( $order )['formatted'];
		$this->assertSame( 'Refund removed; invoice ' . $formatted . ' marked as partly refunded.', $this->newest_note( $order ) );
		$this->assertSame( $before, $this->raw_record( $order ) );
	}

	public function test_deleting_a_partial_refund_beside_a_full_one_stays_refunded() {
		$order  = $this->issued();
		$before = $this->raw_record( $order );
		$this->refund( $order, '20.00' );
		// WooCommerce refuses money beyond the order total, so the partial refund beside a full one is a zero-amount
		// refund (items returned to stock, no money back).
		$partial = $this->refund( $this->fresh( $order ), '0.00' );
		$this->assertCount( 2, Refunds::marks( $this->fresh( $order ) ) );

		$this->delete_refund( $partial );

		$order = $this->fresh( $order );
		$this->assertSame( 'Refunded', Refunds::label( $order ) );
		$formatted = Documents::get( $order )['formatted'];
		$this->assertSame( 'Refund removed; invoice ' . $formatted . ' marked as refunded.', $this->newest_note( $order ) );
		$this->assertSame( $before, $this->raw_record( $order ) );
	}

	public function test_deleting_a_refund_on_an_order_without_an_invoice_writes_nothing() {
		$order  = $this->order();
		$refund = $this->refund( $order, '5.00' );
		$notes  = $this->notes( $this->fresh( $order ) );

		$this->delete_refund( $refund );

		$order = $this->fresh( $order );
		$this->assertSame( '', $order->get_meta( Refunds::META, true, 'edit' ) );
		$this->assertSame( $notes, $this->notes( $order ) );
	}

	public function test_deleting_a_refund_that_was_never_marked_writes_nothing() {
		$order  = $this->order();
		$refund = $this->refund( $order, '5.00' );
		$this->assertIsArray( Documents::issue( $this->fresh( $order ) ) );
		$order  = $this->fresh( $order );
		$before = $this->raw_record( $order );
		$notes  = $this->notes( $order );

		$this->delete_refund( $refund );

		$order = $this->fresh( $order );
		$this->assertSame( '', $order->get_meta( Refunds::META, true, 'edit' ) );
		$this->assertSame( $notes, $this->notes( $order ) );
		$this->assertSame( $before, $this->raw_record( $order ) );
	}

	public function test_works_with_hpos_off() {
		update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
		try {
			$this->assertFalse( OrderUtil::custom_orders_table_usage_is_enabled() );
			$order  = $this->issued();
			$before = $this->raw_record( $order );
			$this->refund( $order, '20.00' );

			$this->assertNotEmpty( get_post_meta( $order->get_id(), Refunds::META, true ), 'The mark is stored on the order post.' );
			$order = $this->fresh( $order );
			$this->assertSame( 'Refunded', Refunds::label( $order ) );
			$this->assertSame( $before, $this->raw_record( $order ) );
		} finally {
			$this->delete_orders();
			update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		}
	}

	/**
	 * Refund part of the order through WooCommerce, as the order screen does.
	 *
	 * @param \WC_Order $order  The order.
	 * @param string    $amount The amount.
	 */
	private function refund( \WC_Order $order, string $amount ): \WC_Order_Refund {
		$refund = wc_create_refund(
			array(
				'amount'   => $amount,
				'order_id' => $order->get_id(),
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund, is_wp_error( $refund ) ? $refund->get_error_message() : '' );
		return $refund;
	}

	/**
	 * Delete a refund as the order screen's "Delete refund" does (WC_AJAX::delete_refund()).
	 *
	 * @param \WC_Order_Refund $refund The refund.
	 */
	private function delete_refund( \WC_Order_Refund $refund ): void {
		$refund_id = $refund->get_id();
		$order_id  = $refund->get_parent_id();
		$refund->delete( true );
		do_action( 'woocommerce_refund_deleted', $refund_id, $order_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
	}

	/**
	 * The order's newest note: the highest ID, since notes added in the same second share a date.
	 *
	 * @param \WC_Order $order The order.
	 */
	private function newest_note( \WC_Order $order ): string {
		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
		usort( $notes, static fn( $a, $b ) => $b->id <=> $a->id );
		$this->assertNotEmpty( $notes );
		return (string) $notes[0]->content;
	}

	/**
	 * The invoice meta's stored value, as the database holds it.
	 *
	 * @param \WC_Order $order The order.
	 */
	private function raw_record( \WC_Order $order ): string {
		global $wpdb;
		$table  = OrderUtil::get_table_for_order_meta();
		$column = OrderUtil::custom_orders_table_usage_is_enabled() ? 'order_id' : 'post_id';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$table} WHERE {$column} = %d AND meta_key = %s", $order->get_id(), Documents::META ) );
		$this->assertIsString( $value );
		return $value;
	}

	/**
	 * The order's notes.
	 *
	 * @param \WC_Order $order The order.
	 * @return list<string>
	 */
	private function notes( \WC_Order $order ): array {
		return array_values( wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) );
	}

	/**
	 * The order's invoice PDF.
	 *
	 * @param \WC_Order $order The order.
	 */
	private function pdf( \WC_Order $order ): string {
		$pdf = Storage::invoice_pdf( $order );
		$this->assertIsString( $pdf );
		return $pdf;
	}

	/**
	 * The order box's HTML.
	 *
	 * @param \WC_Order $order The order.
	 */
	private function box( \WC_Order $order ): string {
		ob_start();
		( new OrderBox() )->render( $order );
		return (string) ob_get_clean();
	}

	/**
	 * An order with its invoice issued, as read back from the database.
	 */
	private function issued(): \WC_Order {
		$order = $this->order();
		$this->assertIsArray( Documents::issue( $order ) );
		return $this->fresh( $order );
	}

	/**
	 * A saved order for two notebooks, 20.00 in all.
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
	 * Delete a folder and everything in it.
	 *
	 * @param string $dir The folder.
	 */
	private function remove_dir( string $dir ): void {
		if ( is_file( $dir ) ) {
			wp_delete_file( $dir );
			return;
		}
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$this->remove_dir( $dir . '/' . $entry );
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
