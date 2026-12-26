<?php
/**
 * The Status tab's "Waiting to be made in the background" section: pending jobs, and the late ones (#127; F5, P2, P8).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Admin\StatusQueue;
use Performant\PdfInvoices\Admin\StatusScreen;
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

	public function test_prints_no_section_without_action_scheduler_and_returns_in_a_fresh_process() {
		// Its own process: this one has WooCommerce, and so Action Scheduler, loaded.
		$out = $this->worker_without_action_scheduler();

		$this->assertStringContainsString( "HTML \"RETURNED\\n\"", $out );
		$this->assertStringNotContainsString( 'Waiting to be made in the background', $out );
	}

	public function test_a_failed_queue_read_prints_its_cause_and_the_tab_carries_on() {
		global $wpdb;
		$this->act_as( 'administrator' );
		$this->order( 'Gina Graf' );
		$saved = $wpdb;
		// Every read of the actions table throws, as a broken queue would: Action Scheduler's real query path runs.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the queue reads through this global; it is put back in finally.
		$wpdb = new class( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST ) extends \wpdb {
			public function get_col( ...$args ) {
				$this->refuse_queue_read( $args );
				return parent::get_col( ...$args );
			}

			public function get_results( ...$args ) {
				$this->refuse_queue_read( $args );
				return parent::get_results( ...$args );
			}

			public function get_var( ...$args ) {
				$this->refuse_queue_read( $args );
				return parent::get_var( ...$args );
			}

			public function get_row( ...$args ) {
				$this->refuse_queue_read( $args );
				return parent::get_row( ...$args );
			}

			public function query( ...$args ) {
				$this->refuse_queue_read( $args );
				return parent::query( ...$args );
			}

			private function refuse_queue_read( array $args ): void {
				if ( is_string( $args[0] ?? null ) && str_contains( $args[0], 'actionscheduler_actions' ) ) {
					throw new \RuntimeException( 'Simulated queue failure' );
				}
			}
		};
		try {
			// The table names (wpdb's public properties) are set on the real instance only, so copy them across.
			foreach ( get_object_vars( $saved ) as $name => $value ) {
				$wpdb->$name = $value;
			}
			$html = $this->render_tab();
		} finally {
			$wpdb = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restores the global swapped above.
		}

		$queue = $this->section( $html, '<h2>Waiting to be made in the background</h2>' );
		$this->assertStringContainsString( 'Could not read the background queue: Simulated queue failure.', $queue );
		$this->assertStringNotContainsString( '<table', $queue );
		$this->assertStringNotContainsString( 'Nothing is waiting.', $queue );
		// The tab goes on past the failed section: the Packing slips list prints after the error line.
		$this->assertStringContainsString( '<h2>Packing slips</h2>', $html );
		$this->assertGreaterThan(
			strpos( $html, 'Could not read the background queue' ),
			strpos( $html, '<h2>Packing slips</h2>' )
		);
	}

	/**
	 * Render the section in a fresh PHP process that has no WooCommerce, so no Action Scheduler.
	 *
	 * @return string The worker's output.
	 */
	private function worker_without_action_scheduler(): string {
		global $wpdb;
		$config = ( getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : '/wordpress-phpunit' ) . '/wp-tests-config.php';
		$cmd    = array( PHP_BINARY, __DIR__ . '/fixtures/status-worker.php', $config, $wpdb->prefix, 'queue-absent' );
		$pipes  = array();
		$io     = array(
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		$proc   = proc_open( $cmd, $io, $pipes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- a clean process is the point.
		$this->assertIsResource( $proc );
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		$this->assertSame( 0, proc_close( $proc ), $err . $out );
		return $out . $err;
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
	 * The whole Status tab, as its page prints it: the queue section is one part of it.
	 */
	private function render_tab(): string {
		ob_start();
		( new StatusScreen() )->render( 1 );
		return (string) ob_get_clean();
	}

	/**
	 * The text from a heading up to the next h2 (or the end of the page).
	 *
	 * @param string $html    The page.
	 * @param string $heading The heading's HTML, as printed.
	 */
	private function section( string $html, string $heading ): string {
		$start = strpos( $html, $heading );
		if ( false === $start ) {
			return '';
		}
		$rest = substr( $html, $start + strlen( $heading ) );
		$end  = strpos( $rest, '<h2>' );
		return false === $end ? $rest : substr( $rest, 0, $end );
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
