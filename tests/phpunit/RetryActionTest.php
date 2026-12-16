<?php
/**
 * The Status tab's Retry for a failed invoice PDF (#38; F5, Must never 2, P4).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Admin\RetryAction;
use Performant\PdfInvoices\Automation;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use WP_UnitTestCase;

/**
 * Covers src/Admin/RetryAction.php (its route is exercised end to end by tests/e2e/status-failures.spec.ts).
 *
 * Documents::issue() commits the suite's open transaction (see DocumentsTest), so tear_down() deletes the orders.
 */
class RetryActionTest extends WP_UnitTestCase {

	/**
	 * Orders made by the current test.
	 *
	 * @var int[]
	 */
	private array $order_ids = array();

	/**
	 * Emails wp_mail() was asked to send.
	 *
	 * @var array<int, mixed>
	 */
	private array $mails = array();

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
		$this->mails = array();
		add_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10, 2 );
	}

	public function tear_down() {
		global $wpdb;
		unset( $_GET['retry'] );
		if ( class_exists( 'WooCommerce' ) ) {
			foreach ( $this->order_ids as $id ) {
				$order = wc_get_order( $id );
				if ( $order ) {
					$order->delete( true );
				}
			}
			delete_option( Settings::OPTION );
			$wpdb->query( 'DELETE FROM ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		parent::tear_down();
	}

	/**
	 * Catch an email instead of sending it.
	 *
	 * @param mixed $result The short-circuit value.
	 * @param mixed $atts   The email.
	 * @return bool
	 */
	public function catch_mail( $result, $atts ): bool {
		unset( $result );
		$this->mails[] = $atts;
		return true;
	}

	public function test_a_retry_that_prints_clears_the_failure_notes_the_order_and_sends_no_email() {
		$this->as_role( 'shop_manager' );
		$order  = $this->failed( 'Dompdf ran out of memory.', 3 );
		$number = (string) Documents::get( $order )['formatted'];

		$response = RetryAction::response( $order->get_id(), wp_create_nonce( 'perfpdf_retry_' . $order->get_id() ) );

		$this->assertSame( 303, $response['status'] );
		$this->assertStringContainsString( 'tab=status', $response['location'] );
		$this->assertStringContainsString( 'retry=success', $response['location'] );
		$fresh = $this->fresh( $order );
		$this->assertSame( '', $fresh->get_meta( Automation::FAILURE_META ) );
		$this->assertContains( "PDF invoice {$number} printed on retry.", $this->notes( $order ) );
		$this->assertSame( array(), $this->mails, 'A retry emails no one.' );
		$this->assertStringContainsString( "PDF invoice {$number} printed.", $this->notice( 'success' ) );
	}

	public function test_a_retry_that_fails_again_counts_the_attempt_and_shows_the_cause() {
		$this->as_role( 'shop_manager' );
		$order = $this->failed( 'Old cause.', 3 );
		add_filter( 'perfpdf_template_path', static fn() => __DIR__ . '/fixtures/broken-template.php', 20 );
		update_option( Settings::OPTION, array( 'storage' => 'snapshot' ) );

		$response = RetryAction::response( $order->get_id(), wp_create_nonce( 'perfpdf_retry_' . $order->get_id() ) );

		$this->assertSame( 303, $response['status'] );
		$this->assertStringContainsString( 'retry=error', $response['location'] );
		$failure = $this->fresh( $order )->get_meta( Automation::FAILURE_META );
		$this->assertSame( 4, $failure['attempts'] );
		$this->assertNotSame( 'Old cause.', $failure['cause'] );
		$this->assertNotSame( '', $failure['cause'] );
		$this->assertStringContainsString( 'The PDF could not be made: ' . rtrim( esc_html( $failure['cause'] ), '.' ) . '.', $this->notice( 'error' ) );
		$this->assertSame( array(), $this->mails );
	}

	public function test_a_bad_nonce_is_403() {
		$this->as_role( 'shop_manager' );
		$order = $this->failed( 'Cause.', 1 );

		$response = RetryAction::response( $order->get_id(), 'not-a-nonce' );

		$this->assertSame( 403, $response['status'] );
		$this->assertSame( 'You are not allowed to do this.', $response['location'] );
		$this->assertIsArray( $this->fresh( $order )->get_meta( Automation::FAILURE_META ) );
	}

	public function test_another_orders_nonce_is_403() {
		$this->as_role( 'shop_manager' );
		$order = $this->failed( 'Cause.', 1 );

		$this->assertSame( 403, RetryAction::response( $order->get_id(), wp_create_nonce( 'perfpdf_retry_' . ( $order->get_id() + 1 ) ) )['status'] );
	}

	/**
	 * Roles without manage_woocommerce.
	 *
	 * @return array<string, array{string}>
	 */
	public static function roles_without_access(): array {
		return array(
			'shop customer' => array( 'customer' ),
			'subscriber'    => array( 'subscriber' ),
		);
	}

	/**
	 * A user without manage_woocommerce is turned away, even with a valid nonce of their own.
	 *
	 * @dataProvider roles_without_access
	 *
	 * @param string $role The role.
	 */
	public function test_a_user_without_manage_woocommerce_is_403( string $role ) {
		$order = $this->failed( 'Cause.', 1 );
		$this->as_role( $role );

		$this->assertSame( 403, RetryAction::response( $order->get_id(), wp_create_nonce( 'perfpdf_retry_' . $order->get_id() ) )['status'] );
		$this->assertIsArray( $this->fresh( $order )->get_meta( Automation::FAILURE_META ) );
	}

	public function test_an_order_without_a_failure_has_nothing_to_retry() {
		$this->as_role( 'shop_manager' );
		$order = $this->order();
		$this->assertIsArray( Documents::issue( $order ) );

		$response = RetryAction::response( $order->get_id(), wp_create_nonce( 'perfpdf_retry_' . $order->get_id() ) );

		$this->assertSame( 303, $response['status'] );
		$this->assertStringContainsString( 'Nothing to retry for this order.', $this->notice( 'info' ) );
		$this->assertSame( array(), $this->notes( $order ) );
	}

	public function test_an_unknown_order_has_nothing_to_retry() {
		$this->as_role( 'shop_manager' );

		RetryAction::response( 999999, wp_create_nonce( 'perfpdf_retry_999999' ) );

		$this->assertStringContainsString( 'Nothing to retry for this order.', $this->notice( 'info' ) );
	}

	public function test_the_notice_shows_once() {
		$this->as_role( 'shop_manager' );
		RetryAction::response( 999999, wp_create_nonce( 'perfpdf_retry_999999' ) );

		$this->assertNotSame( '', $this->notice( 'info' ) );
		$this->assertSame( '', $this->notice( 'info' ), 'A reload shows no stale notice.' );
	}

	/**
	 * The notice the Status tab prints after the redirect.
	 *
	 * @param string $type The `retry` query value.
	 */
	private function notice( string $type ): string {
		$_GET['retry'] = $type;
		ob_start();
		RetryAction::notice();
		$html = (string) ob_get_clean();
		if ( '' !== $html ) {
			$this->assertStringContainsString( 'class="notice notice-' . $type . '"', $html );
		}
		return $html;
	}

	/**
	 * An order with an invoice and a saved failure, as Automation leaves it.
	 *
	 * @param string $cause    The cause.
	 * @param int    $attempts Retries made so far.
	 */
	private function failed( string $cause, int $attempts ): \WC_Order {
		$order = $this->order();
		$this->assertIsArray( Documents::issue( $order ) );
		$order->update_meta_data(
			Automation::FAILURE_META,
			array(
				'cause'    => $cause,
				'time'     => time() - HOUR_IN_SECONDS,
				'attempts' => $attempts,
			)
		);
		$order->save();
		return $order;
	}

	/**
	 * A saved order with one line.
	 */
	private function order(): \WC_Order {
		$order = wc_create_order();
		$order->set_billing_first_name( 'Erika' );
		$order->set_billing_last_name( 'Mustermann' );
		$order->set_billing_email( 'erika@example.com' );
		$order->set_billing_country( 'DE' );
		$item = new \WC_Order_Item_Product();
		$item->set_props(
			array(
				'name'     => 'Notebook',
				'quantity' => 1,
				'subtotal' => 10,
				'total'    => 10,
			)
		);
		$order->add_item( $item );
		$order->calculate_totals( false );
		$order->save();
		$this->order_ids[] = $order->get_id();
		return $order;
	}

	/**
	 * The order's notes, as text.
	 *
	 * @param \WC_Order $order The order.
	 * @return string[]
	 */
	private function notes( \WC_Order $order ): array {
		return array_map(
			static fn( $note ) => (string) $note->content,
			wc_get_order_notes( array( 'order_id' => $order->get_id() ) )
		);
	}

	/**
	 * The order as the database has it now.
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
	 * Log in as a new user with this role.
	 *
	 * @param string $role The role.
	 */
	private function as_role( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}
}
