<?php
/**
 * Huge orders: the email goes on time without the PDF, Action Scheduler prints it and our "invoice ready" email sends
 * it (#36; SPEC §7 PDF engine and Automation, §8, Must never 2).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Automation;
use Performant\PdfInvoices\Background;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Emails\InvoiceReady;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use Performant\PdfInvoices\Storage;
use WP_UnitTestCase;

/**
 * Drives real status changes and WooCommerce's real emails; wp_mail is caught with pre_wp_mail.
 *
 * Documents::issue() commits the suite's transaction (see DocumentsTest), so tear_down() deletes what it made.
 */
class BackgroundTest extends WP_UnitTestCase {

	/**
	 * Orders made by the current test.
	 *
	 * @var int[]
	 */
	private array $order_ids = array();

	/**
	 * Every wp_mail() call to the customer: subject and each attachment's name and bytes, read while it was sent.
	 *
	 * @var array<int, array{subject: string, message: string, attachments: array<string, string>}>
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
		// The suite restores the hooks of before the first test, so WooCommerce's emails must hook themselves again.
		foreach ( WC()->mailer()->get_emails() as $email ) {
			$email->__construct();
		}
		// A small threshold keeps the orders quick to build; the default is tested on its own.
		add_filter( 'perfpdf_background_line_threshold', array( $this, 'threshold' ) );
		set_current_screen( 'edit-post' );
	}

	public function tear_down() {
		global $wpdb;
		if ( class_exists( 'WooCommerce' ) ) {
			foreach ( array( Background::ACTION, Automation::PRINT_ACTION, Automation::RETRY_ACTION ) as $hook ) {
				as_unschedule_all_actions( $hook );
			}
			foreach ( $this->order_ids as $id ) {
				$order = wc_get_order( $id );
				if ( $order ) {
					$order->delete( true );
				}
			}
			delete_option( Settings::OPTION );
			delete_option( 'woocommerce_perfpdf_invoice_ready_settings' );
			$wpdb->query( 'DELETE FROM ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Automation::clean_up();
		}
		unset( $GLOBALS['wp_actions']['woocommerce_checkout_order_processed'] );
		set_current_screen( 'front' );
		$this->order_ids = array();
		parent::tear_down();
	}

	/**
	 * The test threshold: more than 20 lines is huge.
	 */
	public function threshold(): int {
		return 20;
	}

	/**
	 * Record the mail instead of sending it.
	 *
	 * @param mixed                $result Null to send.
	 * @param array<string, mixed> $atts   wp_mail()'s arguments.
	 */
	public function catch_mail( $result, $atts ) {
		if ( 'erika@example.com' !== $atts['to'] ) {
			return true;
		}
		$files = array();
		foreach ( (array) $atts['attachments'] as $file ) {
			$files[ basename( (string) $file ) ] = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local temporary file.
		}
		$this->mails[] = array(
			'subject'     => (string) $atts['subject'],
			'message'     => (string) $atts['message'],
			'attachments' => $files,
		);
		return true;
	}

	public function test_the_default_threshold_is_200_lines() {
		remove_filter( 'perfpdf_background_line_threshold', array( $this, 'threshold' ) );

		$this->assertFalse( Background::too_large( array( 'data' => array( 'lines' => array_fill( 0, 200, array() ) ) ) ) );
		$this->assertTrue( Background::too_large( array( 'data' => array( 'lines' => array_fill( 0, 201, array() ) ) ) ) );
	}

	public function test_a_huge_order_placed_at_checkout_is_sent_on_time_then_its_invoice_follows_once() {
		$order = $this->order( 21 );
		$GLOBALS['wp_actions']['woocommerce_checkout_order_processed'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- this request ran the checkout.

		$order->update_status( 'processing' );

		$this->assertCount( 1, $this->mails );
		$this->assertSame( array(), $this->mails[0]['attachments'] );
		$this->assertCount( 1, $this->pending( Background::ACTION ) );

		unset( $GLOBALS['wp_actions']['woocommerce_checkout_order_processed'] );
		do_action( 'perfpdf_print_in_background', $order->get_id() );
		do_action( 'perfpdf_print_in_background', $order->get_id() );

		$this->assertCount( 2, $this->mails, 'The invoice-ready email is sent once.' );
		$this->assertStringContainsString( 'Your invoice for order #' . $order->get_order_number(), $this->mails[1]['subject'] );
		$this->assertSame( array( 'invoice-1.pdf' ), array_keys( $this->mails[1]['attachments'] ) );
		$this->assertStringStartsWith( '%PDF-', $this->mails[1]['attachments']['invoice-1.pdf'] );
	}

	public function test_a_huge_order_completed_outside_checkout_is_noted_and_scheduled_once() {
		$order = $this->order( 21 );

		$order->update_status( 'completed' );
		WC()->mailer()->emails['WC_Email_Customer_Invoice']->trigger( $order->get_id(), $this->fresh( $order ) );

		$this->assertCount( 2, $this->mails );
		$this->assertSame( array(), $this->mails[0]['attachments'] );
		$this->assertSame( array(), $this->mails[1]['attachments'] );
		$this->assertCount( 1, $this->pending( Background::ACTION ) );
		$this->assertCount( 0, $this->pending( Automation::PRINT_ACTION ) );
		$notes = $this->notes( $order );
		$this->assertCount( 1, array_keys( $notes, 'The PDF invoice is large and is being prepared in the background.', true ) );
	}

	public function test_a_small_order_attaches_and_schedules_nothing() {
		$order = $this->order( 10 );

		$order->update_status( 'completed' );

		$this->assertSame( array( 'invoice-1.pdf' ), array_keys( $this->mails[0]['attachments'] ) );
		$this->assertCount( 0, $this->pending( Background::ACTION ) );
	}

	public function test_the_job_keeps_the_file_in_files_mode_and_a_second_run_sends_nothing() {
		update_option( Settings::OPTION, array( 'storage' => 'files' ) );
		$order = $this->order( 21 );
		$order->update_status( 'completed' );
		$this->mails = array();

		do_action( 'perfpdf_print_in_background', $order->get_id() );
		do_action( 'perfpdf_print_in_background', $order->get_id() );

		$this->assertCount( 1, $this->mails );
		$this->assertSame( array( 'invoice-1.pdf' ), array_keys( $this->mails[0]['attachments'] ) );
		$order = $this->fresh( $order );
		$this->assertFileExists( Storage::invoice_file( $order, Documents::get( $order ) ) );
		$this->assertNotSame( '', $order->get_meta( Background::READY_META ) );
	}

	public function test_the_email_is_listed_in_woocommerce_and_disabled_is_not_sent() {
		// What WooCommerce's Settings → Emails lists, with the filter Plugin::boot() adds in the admin.
		$emails = Background::email_classes( WC()->mailer()->get_emails() );
		$this->assertArrayHasKey( 'perfpdf_invoice_ready', $emails );
		$this->assertInstanceOf( InvoiceReady::class, $emails['perfpdf_invoice_ready'] );
		$this->assertArrayHasKey( 'WC_Email_Customer_Invoice', $emails, "WooCommerce's own stay listed." );
		$this->assertTrue( $emails['perfpdf_invoice_ready']->is_enabled(), 'Enabled by default.' );
		$this->assertSame( 'Your invoice for order #{order_number}', $emails['perfpdf_invoice_ready']->get_default_subject() );

		update_option( 'woocommerce_perfpdf_invoice_ready_settings', array( 'enabled' => 'no' ) );
		$order = $this->order( 21 );
		$order->update_status( 'completed' );
		$this->mails = array();

		do_action( 'perfpdf_print_in_background', $order->get_id() );

		$this->assertSame( array(), $this->mails );
		$this->assertSame( '', $this->fresh( $order )->get_meta( Background::READY_META ), 'Not marked sent.' );
	}

	public function test_a_failing_print_follows_the_failure_path_and_sends_nothing() {
		$order = $this->order( 21 );
		$order->update_status( 'completed' );
		$this->mails = array();
		add_filter( 'perfpdf_template_path', array( $this, 'broken_template' ), 20 );
		as_unschedule_all_actions( Background::ACTION ); // Action Scheduler has claimed it.

		do_action( 'perfpdf_print_in_background', $order->get_id() );

		$this->assertSame( array(), $this->mails );
		$this->assertIsArray( $this->fresh( $order )->get_meta( Automation::FAILURE_META ) );
		$this->assertNotEmpty( preg_grep( '/^PDF invoice could not be printed: /', $this->notes( $order ) ) );
		$this->assertCount( 1, $this->pending( Automation::RETRY_ACTION ) );

		foreach ( array( 1, 2, 3 ) as $attempt ) {
			as_unschedule_all_actions( Automation::RETRY_ACTION );
			do_action( 'perfpdf_retry_invoice', $order->get_id(), $attempt );
		}
		$this->assertCount( 0, $this->pending( Automation::RETRY_ACTION ), 'Nothing more after the third failure.' );
		$this->assertCount( 0, $this->pending( Background::ACTION ) );
		$this->assertSame( array(), $this->mails );
	}

	public function test_a_successful_retry_sends_the_invoice_ready_email() {
		$order = $this->order( 21 );
		$order->update_status( 'completed' );
		add_filter( 'perfpdf_template_path', array( $this, 'broken_template' ), 20 );
		do_action( 'perfpdf_print_in_background', $order->get_id() );
		remove_filter( 'perfpdf_template_path', array( $this, 'broken_template' ), 20 );
		$this->mails = array();

		do_action( 'perfpdf_retry_invoice', $order->get_id(), 1 );

		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'Your invoice for order #', $this->mails[0]['subject'] );
	}

	/**
	 * A template Dompdf can't print.
	 */
	public function broken_template(): string {
		return __DIR__ . '/fixtures/broken-template.php';
	}

	/**
	 * The pending actions for a hook.
	 *
	 * @param string $hook The hook.
	 * @return int[]
	 */
	private function pending( string $hook ): array {
		return as_get_scheduled_actions(
			array(
				'hook'   => $hook,
				'group'  => Automation::GROUP,
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
	}

	/**
	 * The order's notes' text.
	 *
	 * @param \WC_Order $order The order.
	 * @return string[]
	 */
	private function notes( \WC_Order $order ): array {
		return array_map( static fn( $note ) => (string) $note->content, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
	}

	/**
	 * A pending order billed to Erika Mustermann with the given number of lines.
	 *
	 * @param int $lines How many line items.
	 */
	private function order( int $lines ): \WC_Order {
		$order = wc_create_order();
		$order->set_address(
			array(
				'first_name' => 'Erika',
				'last_name'  => 'Mustermann',
				'country'    => 'DE',
				'email'      => 'erika@example.com',
			),
			'billing'
		);
		for ( $i = 1; $i <= $lines; $i++ ) {
			$item = new \WC_Order_Item_Product();
			$item->set_props(
				array(
					'name'     => 'Notebook ' . $i,
					'quantity' => 1,
					'subtotal' => 10,
					'total'    => 10,
				)
			);
			$order->add_item( $item );
		}
		$order->calculate_totals( false );
		$order->save();
		$this->order_ids[] = $order->get_id();
		return $order;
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
}
