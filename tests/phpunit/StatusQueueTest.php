<?php
/**
 * The Status tab's "Waiting to be made in the background" section: pending jobs, and the late ones (#127; F5, P2, P8).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Admin\StatusQueue;
use Performant\PdfInvoices\Automation;
use Performant\PdfInvoices\Background;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use WP_UnitTestCase;

/**
 * Covers src/Admin/StatusQueue.php. Action Scheduler's actions are real rows, so each test schedules what it needs
 * and unschedules every perfpdf action in tear_down().
 */
class StatusQueueTest extends WP_UnitTestCase {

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
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			$this->markTestSkipped( 'WooCommerce (and its Action Scheduler) is not installed in this test environment.' );
		}
	}

	public function tear_down() {
		global $wpdb;
		if ( class_exists( 'WooCommerce' ) ) {
			$this->unschedule_all();
			foreach ( $this->order_ids as $id ) {
				$order = wc_get_order( $id );
				if ( $order ) {
					$order->delete( true );
				}
			}
			$this->order_ids = array();
			delete_option( Settings::OPTION );
			$wpdb->query( 'DELETE FROM ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_says_nothing_is_waiting_when_no_perfpdf_action_is_pending() {
		$html = $this->render();

		$this->assertStringContainsString( '<h2>Waiting to be made in the background</h2>', $html );
		$this->assertStringContainsString( 'Nothing is waiting.', $html );
		$this->assertStringNotContainsString( 'notice-warning', $html );
	}

	public function test_lists_a_recent_wait_without_the_late_flag_or_warning() {
		$order = $this->order( 'Anna Alt' );
		$this->schedule( $order, time() - 2 * MINUTE_IN_SECONDS );

		$html = $this->render();

		$this->assertStringContainsString( esc_url( $order->get_edit_order_url() ), $html );
		$this->assertStringNotContainsString( '<strong>Late</strong>', $html );
		$this->assertStringNotContainsString( 'notice-warning', $html );
	}

	public function test_flags_a_wait_over_ten_minutes_and_shows_the_warning_with_the_plugin_and_guide() {
		$this->act_as( 'administrator' );
		$order = $this->order( 'Bernd Mittel' );
		$this->schedule( $order, time() - 11 * MINUTE_IN_SECONDS );

		$html = $this->render();

		$this->assertStringContainsString( '<strong>Late</strong>', $html );
		$this->assertStringContainsString( 'notice-warning inline', $html );
		$this->assertStringContainsString( '1 invoice has waited more than 10 minutes.', $html );
		$this->assertStringContainsString( 'Performant Cron Manager', $html );
		$this->assertStringContainsString( 'plugin-install.php?s=performant-cron-manager', $html );
		$this->assertStringContainsString( 'href="' . StatusQueue::GUIDE_URL . '"', $html );
		$this->assertStringContainsString( 'Learn more', $html );
	}

	public function test_a_user_without_install_plugins_sees_the_plugin_name_without_a_link() {
		$this->act_as( 'shop_manager' );
		$order = $this->order( 'Carla Neu' );
		$this->schedule( $order, time() - 11 * MINUTE_IN_SECONDS );

		$html = $this->render();

		$this->assertStringContainsString( 'Performant Cron Manager', $html );
		$this->assertStringNotContainsString( 'plugin-install.php?s=performant-cron-manager', $html );
	}

	public function test_leaves_out_actions_in_other_groups() {
		$order = $this->order( 'Dora Fremd' );
		as_schedule_single_action( time() - 11 * MINUTE_IN_SECONDS, Automation::PRINT_ACTION, array( $order->get_id() ), 'some-other-group' );

		$html = $this->render();

		$this->assertStringContainsString( 'Nothing is waiting.', $html );
		$this->assertStringNotContainsString( esc_url( $order->get_edit_order_url() ), $html );
	}

	public function test_lists_the_background_jobs_and_the_retries_of_automation() {
		$first  = $this->order( 'Erika Eins' );
		$second = $this->order( 'Fritz Zwei' );
		$this->schedule( $first, time() - 2 * MINUTE_IN_SECONDS, Background::ACTION );
		$this->schedule( $second, time() - 2 * MINUTE_IN_SECONDS, Automation::RETRY_ACTION );

		$html = $this->render();

		$this->assertStringContainsString( esc_url( $first->get_edit_order_url() ), $html );
		$this->assertStringContainsString( esc_url( $second->get_edit_order_url() ), $html );
	}

	/**
	 * The section as the Status tab prints it.
	 */
	private function render(): string {
		ob_start();
		StatusQueue::render();
		return (string) ob_get_clean();
	}

	/**
	 * Schedule the order's background job to run at a time.
	 *
	 * @param \WC_Order $order The order.
	 * @param int       $when  When it is due (UTC timestamp).
	 * @param string    $hook  The action's hook.
	 */
	private function schedule( \WC_Order $order, int $when, string $hook = Automation::PRINT_ACTION ): void {
		as_schedule_single_action( $when, $hook, array( $order->get_id() ), Automation::GROUP );
	}

	/**
	 * Become a user with the role, for the capability checks.
	 *
	 * @param string $role The role.
	 */
	private function act_as( string $role ): void {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		// On multisite only a super admin may install plugins, so the administrator here is one.
		if ( 'administrator' === $role && is_multisite() ) {
			grant_super_admin( $id );
		}
		wp_set_current_user( $id );
	}

	/**
	 * A saved order with an invoice number, so the row shows a number.
	 *
	 * @param string $name Billing name.
	 */
	private function order( string $name ): \WC_Order {
		list( $first, $last ) = explode( ' ', $name, 2 );
		$order                = wc_create_order();
		$order->set_billing_first_name( $first );
		$order->set_billing_last_name( $last );
		$order->set_billing_country( 'DE' );
		$order->save();
		$this->order_ids[] = $order->get_id();
		$this->assertIsArray( Documents::issue( $order ) );
		return $order;
	}

	/**
	 * Remove every pending action in the perfpdf group, for each hook this plugin uses.
	 */
	private function unschedule_all(): void {
		foreach ( array( Background::ACTION, Automation::PRINT_ACTION, Automation::RETRY_ACTION ) as $hook ) {
			as_unschedule_all_actions( $hook, null, Automation::GROUP );
		}
	}
}
