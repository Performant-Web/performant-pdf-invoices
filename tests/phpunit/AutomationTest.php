<?php
/**
 * Automation: issue on the configured statuses and attach to the customer emails, never delaying them (#23; SPEC F1,
 * decision 4, Must never 2 and 6).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Automation;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\PrintTimes;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use WP_UnitTestCase;

require_once __DIR__ . '/PdfText.php';

/**
 * Drives real status changes and WooCommerce's real emails; wp_mail is caught with pre_wp_mail.
 *
 * Documents::issue() commits the suite's transaction (see DocumentsTest), so tear_down() deletes what it made.
 */
class AutomationTest extends WP_UnitTestCase {

	/**
	 * Orders made by the current test.
	 *
	 * @var int[]
	 */
	private array $order_ids = array();

	/**
	 * Every wp_mail() call: recipient, subject, body and each attachment's name and bytes, read while it was sent.
	 *
	 * @var array<int, array{to: mixed, subject: string, message: string, attachments: array<string, string>}>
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
		// Real prints are recorded; a slow test machine must not make other tests defer.
		delete_option( PrintTimes::OPTION );
		add_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10, 2 );
		// The suite restores the hooks of before the first test, so WooCommerce's emails must hook themselves again.
		foreach ( WC()->mailer()->get_emails() as $email ) {
			$email->__construct();
		}
		// An admin request: the order screen, outside checkout.
		set_current_screen( 'edit-post' );
	}

	public function tear_down() {
		global $wpdb;
		if ( class_exists( 'WooCommerce' ) ) {
			as_unschedule_all_actions( Automation::PRINT_ACTION );
			as_unschedule_all_actions( Automation::RETRY_ACTION );
			foreach ( $this->order_ids as $id ) {
				$order = wc_get_order( $id );
				if ( $order ) {
					$order->delete( true );
				}
			}
			delete_option( Settings::OPTION );
			delete_option( PrintTimes::OPTION );
			$wpdb->query( 'DELETE FROM ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Automation::clean_up();
		}
		unset( $GLOBALS['wp_actions']['woocommerce_checkout_order_processed'], $GLOBALS['wp_actions']['woocommerce_store_api_checkout_order_processed'] );
		set_current_screen( 'front' );
		$this->order_ids = array();
		parent::tear_down();
	}

	/**
	 * Record the mail instead of sending it.
	 *
	 * @param mixed                $result Null to send.
	 * @param array<string, mixed> $atts   wp_mail()'s arguments.
	 */
	public function catch_mail( $result, $atts ) {
		$files = array();
		foreach ( (array) $atts['attachments'] as $file ) {
			$files[ basename( (string) $file ) ] = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local temporary file.
		}
		if ( 'erika@example.com' !== $atts['to'] ) {
			return true; // The shop's own emails, such as New order.
		}
		$this->mails[] = array(
			'to'          => $atts['to'],
			'subject'     => (string) $atts['subject'],
			'message'     => (string) $atts['message'],
			'attachments' => $files,
		);
		return true;
	}

	public function test_an_automatically_issued_invoice_is_noted_once_and_a_later_status_adds_no_note() {
		$order = $this->order();

		$order->update_status( 'processing' );

		$this->assertCount( 1, $this->issued_notes( $this->fresh( $order ) ), 'The processing status issues and notes it.' );
		$this->fresh( $order )->update_status( 'completed' );
		$this->assertCount( 1, $this->issued_notes( $this->fresh( $order ) ), 'Completed finds the invoice and adds no second note.' );
	}

	public function test_an_invoice_that_cannot_be_numbered_is_not_noted_as_issued() {
		global $wpdb;
		$order = $this->order();
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		$wpdb->query( 'DROP TABLE ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		add_filter( 'dbdelta_create_queries', '__return_empty_array' );

		try {
			$order->update_status( 'processing' );
		} finally {
			remove_filter( 'dbdelta_create_queries', '__return_empty_array' );
			Sequence::install();
		}

		$notes = $this->notes( $this->fresh( $order ) );
		$this->assertEmpty( $this->issued_notes( $this->fresh( $order ) ) );
		$this->assertNotEmpty( preg_grep( '/^PDF invoice not created: /', $notes ) );
	}

	public function test_processing_then_completed_attach_the_same_invoice() {
		$order = $this->order();

		$order->update_status( 'processing' );

		$record = Documents::get( $this->fresh( $order ) );
		$this->assertIsArray( $record );
		$this->assertSame( 1, $record['number'] );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( array( 'invoice-1.pdf' ), array_keys( $this->mails[0]['attachments'] ) );
		$this->assert_invoice_text( $this->mails[0]['attachments']['invoice-1.pdf'], '1' );

		$this->fresh( $order )->update_status( 'completed' );

		$this->assertCount( 2, $this->mails );
		$this->assertSame( array( 'invoice-1.pdf' ), array_keys( $this->mails[1]['attachments'] ) );
		$this->assertSame( 1, Sequence::peek( 'invoice' ), 'The sequence moved once.' );
	}

	/**
	 * The two checkout routes.
	 *
	 * @return array<string, array{string}>
	 */
	public static function checkouts(): array {
		return array(
			'classic'   => array( 'woocommerce_checkout_order_processed' ),
			'store api' => array( 'woocommerce_store_api_checkout_order_processed' ),
		);
	}

	/**
	 * The order placed at checkout gets its invoice on the confirmation email, printed in that request.
	 *
	 * @dataProvider checkouts
	 * @param string $hook The checkout's action.
	 */
	public function test_the_order_placed_at_checkout_gets_the_invoice_on_its_confirmation_email( string $hook ) {
		$order = $this->order();
		$this->placing_order( $hook );

		$order->update_status( 'processing' );

		$this->assertCount( 1, $this->mails );
		$this->assertSame( array( 'invoice-1.pdf' ), array_keys( $this->mails[0]['attachments'] ) );
		$this->assert_invoice_text( $this->mails[0]['attachments']['invoice-1.pdf'], '1' );
		$this->assertStringNotContainsString( 'separate email', $this->mails[0]['message'] );
		$this->assertCount( 0, $this->pending( Automation::PRINT_ACTION ), 'Nothing is left for the background.' );
	}

	/**
	 * A deferred invoice: the email says it follows, the print is queued and sends it once.
	 *
	 * @dataProvider checkouts
	 * @param string $hook The checkout's action.
	 */
	public function test_a_deferred_invoice_follows_in_a_separate_email_once( string $hook ) {
		add_filter( 'perfpdf_defer_invoice', '__return_true' );
		$order  = $this->order();
		$prints = $this->count_prints();
		$this->placing_order( $hook );

		$order->update_status( 'processing' );

		$this->assertIsArray( Documents::get( $this->fresh( $order ) ) );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( array(), $this->mails[0]['attachments'] );
		$this->assertStringContainsString( 'Your PDF invoice will be sent in a separate email.', $this->mails[0]['message'] );
		$this->assertSame( 0, $prints->count, 'No PDF was printed in the request.' );
		$this->assertCount( 1, $this->pending( Automation::PRINT_ACTION ) );

		unset( $GLOBALS['wp_actions'][ $hook ] );
		do_action( 'perfpdf_print_invoice', $order->get_id() );
		do_action( 'perfpdf_print_invoice', $order->get_id() );

		$this->assertContains( 'PDF invoice 1 printed.', $this->notes( $order ) );
		$this->assertCount( 2, $this->mails, 'The follow-up email is sent once.' );
		$this->assertSame( array( 'invoice-1.pdf' ), array_keys( $this->mails[1]['attachments'] ) );
	}

	public function test_the_deferred_follow_up_carries_the_xml_after_the_pdf_when_the_setting_is_on() {
		update_option( Settings::OPTION, array( 'attach_einvoice' => true ) );
		add_filter( 'perfpdf_defer_invoice', '__return_true' );
		$order = $this->order();
		$this->placing_order( 'woocommerce_checkout_order_processed' );

		$order->update_status( 'processing' );
		unset( $GLOBALS['wp_actions']['woocommerce_checkout_order_processed'] );
		do_action( 'perfpdf_print_invoice', $order->get_id() );

		$this->assertSame( array(), $this->mails[0]['attachments'] );
		$this->assertSame( array( 'invoice-1.pdf', 'invoice-1.xml' ), array_keys( $this->mails[1]['attachments'] ) );
	}

	public function test_a_huge_invoices_follow_up_carries_the_xml_after_the_pdf_when_the_setting_is_on() {
		update_option( Settings::OPTION, array( 'attach_einvoice' => true ) );
		add_filter( 'perfpdf_background_line_threshold', static fn() => 1 );
		$order = $this->ten_line_order();
		$order->update_status( 'processing' );
		$this->assertSame( array(), $this->mails[0]['attachments'] );

		do_action( 'perfpdf_print_in_background', $order->get_id() );

		$this->assertCount( 2, $this->mails );
		$this->assertSame( array( 'invoice-1.pdf', 'invoice-1.xml' ), array_keys( $this->mails[1]['attachments'] ) );
	}

	public function test_the_background_setting_defers_the_checkout_invoice_only() {
		update_option( Settings::OPTION, array( 'background_invoices' => true ) );
		$order = $this->order();
		$this->placing_order( 'woocommerce_checkout_order_processed' );

		$order->update_status( 'processing' );

		$this->assertCount( 1, $this->mails );
		$this->assertSame( array(), $this->mails[0]['attachments'] );
		$this->assertStringContainsString( 'Your PDF invoice will be sent in a separate email.', $this->mails[0]['message'] );
		$this->assertCount( 1, $this->pending( Automation::PRINT_ACTION ) );

		// Outside checkout (here, completed from the admin) the setting changes nothing: the email attaches it.
		unset( $GLOBALS['wp_actions']['woocommerce_checkout_order_processed'] );
		$order->update_status( 'completed' );
		$this->assertSame( array( 'invoice-1.pdf' ), array_keys( end( $this->mails )['attachments'] ) );
	}

	/**
	 * Recent prints over budget defer the checkout invoice, as the setting does; within budget it is attached.
	 *
	 * @dataProvider recent_prints
	 * @param int  $ms       Each of the three recorded print times.
	 * @param bool $deferred Whether the invoice is deferred.
	 */
	public function test_recent_prints_over_budget_defer_the_checkout_invoice( int $ms, bool $deferred ) {
		$order = $this->ten_line_order();
		foreach ( array( $ms, $ms, $ms ) as $time ) {
			PrintTimes::record( $time );
		}
		$this->placing_order( 'woocommerce_checkout_order_processed' );

		$order->update_status( 'processing' );

		$this->assertCount( 1, $this->mails );
		if ( $deferred ) {
			$this->assertSame( array(), $this->mails[0]['attachments'] );
			$this->assertStringContainsString( 'Your PDF invoice will be sent in a separate email.', $this->mails[0]['message'] );
			$this->assertCount( 1, $this->pending( Automation::PRINT_ACTION ) );
			return;
		}
		$this->assertSame( array( 'invoice-1.pdf' ), array_keys( $this->mails[0]['attachments'] ) );
		$this->assertCount( 0, $this->pending( Automation::PRINT_ACTION ) );
	}

	/**
	 * Recorded print times and whether they defer.
	 *
	 * @return array<string, array{int, bool}>
	 */
	public static function recent_prints(): array {
		return array(
			'three of 500 ms' => array( 500, true ),
			'three of 100 ms' => array( 100, false ),
		);
	}

	public function test_the_background_setting_defers_a_ten_line_checkout_order() {
		update_option( Settings::OPTION, array( 'background_invoices' => true ) );
		$order = $this->ten_line_order();
		$this->placing_order( 'woocommerce_store_api_checkout_order_processed' );

		$order->update_status( 'processing' );

		$this->assertSame( array(), $this->mails[0]['attachments'] );
		$this->assertCount( 1, $this->pending( Automation::PRINT_ACTION ) );
	}

	public function test_each_real_print_is_recorded_and_a_kept_file_read_is_not() {
		$order = $this->order();

		$order->update_status( 'processing' );
		$this->assertCount( 1, PrintTimes::all(), 'The print for the email was recorded.' );

		$this->fresh( $order )->update_status( 'completed' );
		$this->assertCount( 1, PrintTimes::all(), 'Reading the kept file is not a print.' );

		do_action( 'perfpdf_print_invoice', $order->get_id() );
		$this->assertCount( 1, PrintTimes::all() );
	}

	public function test_no_pdf_code_on_a_page_load_but_the_order_placing_request_is_not_one() {
		set_current_screen( 'front' );
		$this->assertTrue( Automation::on_page_load() );

		$this->placing_order( 'woocommerce_checkout_order_processed' );
		$this->assertFalse( Automation::on_page_load() );
	}

	public function test_the_order_details_email_attaches_the_invoice_and_refund_cancel_failed_never_do() {
		$order = $this->order();
		$order->update_status( 'processing' );
		$order       = $this->fresh( $order );
		$this->mails = array();

		WC()->mailer()->emails['WC_Email_Customer_Invoice']->trigger( $order->get_id(), $order );
		$this->assertSame( array( 'invoice-1.pdf' ), array_keys( $this->mails[0]['attachments'] ) );

		foreach ( array( 'customer_refunded_order', 'customer_cancelled_order', 'customer_failed_order', 'new_order' ) as $id ) {
			$this->assertSame( array(), Automation::attach( array(), $id, $order, null ), $id );
		}
	}

	public function test_the_order_details_email_without_an_invoice_attaches_nothing() {
		$order = $this->order();

		$this->assertSame( array(), Automation::attach( array(), 'customer_invoice', $order, null ) );
		$this->assertNull( Documents::get( $this->fresh( $order ) ) );
	}

	public function test_with_only_completed_ticked_processing_issues_and_attaches_nothing() {
		update_option( Settings::OPTION, array( 'invoice_statuses' => array( 'completed' ) ) );
		$order = $this->order();

		$order->update_status( 'processing' );

		$this->assertNull( Documents::get( $this->fresh( $order ) ) );
		$this->assertSame( array(), $this->mails[0]['attachments'] );
	}

	public function test_a_failed_pdf_still_sends_the_email_and_records_the_failure() {
		add_filter( 'perfpdf_template_path', array( $this, 'broken_template' ), 20 );
		$order = $this->order();

		$order->update_status( 'processing' );

		$this->assertCount( 1, $this->mails, 'The email is sent once.' );
		$this->assertSame( array(), $this->mails[0]['attachments'] );
		$failure = $this->fresh( $order )->get_meta( Automation::FAILURE_META );
		$this->assertIsArray( $failure );
		$this->assertSame( 0, $failure['attempts'] );
		$this->assertNotEmpty( $failure['cause'] );
		$this->assertNotEmpty( preg_grep( '/^PDF invoice could not be attached: /', $this->notes( $order ) ) );
		$this->assertCount( 1, $this->pending( Automation::RETRY_ACTION ) );
	}

	public function test_a_thrown_error_still_sends_the_email() {
		add_filter(
			'perfpdf_template_path',
			static function () {
				throw new \Error( 'Boom' );
			},
			20
		);
		$order = $this->order();

		$order->update_status( 'processing' );

		$this->assertCount( 1, $this->mails );
		$this->assertSame( array(), $this->mails[0]['attachments'] );
		$this->assertSame( 'Boom', $this->fresh( $order )->get_meta( Automation::FAILURE_META )['cause'] );
	}

	public function test_a_successful_retry_clears_the_failure_and_sends_the_invoice_once() {
		add_filter( 'perfpdf_template_path', array( $this, 'broken_template' ), 20 );
		$order = $this->order();
		$order->update_status( 'processing' );
		remove_filter( 'perfpdf_template_path', array( $this, 'broken_template' ), 20 );
		$this->mails = array();

		do_action( 'perfpdf_retry_invoice', $order->get_id(), 1 );
		do_action( 'perfpdf_retry_invoice', $order->get_id(), 1 );

		$this->assertSame( '', $this->fresh( $order )->get_meta( Automation::FAILURE_META ) );
		$this->assertContains( 'PDF invoice 1 printed on retry.', $this->notes( $order ) );
		$this->assertCount( 1, $this->mails, 'The follow-up email is sent once.' );
		$this->assertSame( array( 'invoice-1.pdf' ), array_keys( $this->mails[0]['attachments'] ) );
	}

	public function test_after_three_failed_retries_none_is_scheduled() {
		add_filter( 'perfpdf_template_path', array( $this, 'broken_template' ), 20 );
		$order = $this->order();
		$order->update_status( 'processing' );

		foreach ( array( 1, 2, 3 ) as $attempt ) {
			as_unschedule_all_actions( Automation::RETRY_ACTION );
			do_action( 'perfpdf_retry_invoice', $order->get_id(), $attempt );
			$this->assertSame( $attempt, $this->fresh( $order )->get_meta( Automation::FAILURE_META )['attempts'] );
			$this->assertCount( $attempt < 3 ? 1 : 0, $this->pending( Automation::RETRY_ACTION ), 'After attempt ' . $attempt );
		}
	}

	public function test_snapshot_mode_leaves_no_file_after_the_email() {
		update_option( Settings::OPTION, array( 'storage' => 'snapshot' ) );
		$paths = array();
		add_filter(
			'pre_wp_mail',
			static function ( $result, $atts ) use ( &$paths ) {
				$paths = array_merge( $paths, (array) $atts['attachments'] );
				return $result;
			},
			5,
			2
		);
		$order = $this->order();

		$order->update_status( 'processing' );
		Automation::clean_up(); // What wp_mail_succeeded or shutdown does.

		$this->assertCount( 1, $paths );
		$this->assertFileDoesNotExist( $paths[0] );
		$this->assertFileDoesNotExist( dirname( $paths[0] ) );
	}

	/**
	 * A template Dompdf can't print.
	 */
	public function broken_template(): string {
		return __DIR__ . '/fixtures/broken-template.php';
	}

	/**
	 * Assert the PDF reads "Invoice" and the number.
	 *
	 * @param string $pdf    The PDF.
	 * @param string $number The number as printed.
	 */
	private function assert_invoice_text( string $pdf, string $number ): void {
		$this->assertStringStartsWith( '%PDF-', $pdf );
		$text = PdfText::extract( $pdf );
		if ( null === $text ) {
			$this->markTestSkipped( 'pdftotext is not in this dev image.' );
		}
		$this->assertStringContainsString( 'Invoice', $text );
		$this->assertMatchesRegularExpression( '/\b' . preg_quote( $number, '/' ) . '\b/', $text );
	}

	/**
	 * Make this request the one that placed the order, as the given checkout's action does.
	 *
	 * @param string $hook The checkout's action.
	 */
	private function placing_order( string $hook ): void {
		$GLOBALS['wp_actions'][ $hook ] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- this request ran the checkout.
	}

	/**
	 * Count the prints (one template lookup each).
	 *
	 * @return object{count: int}
	 */
	private function count_prints(): object {
		$prints = (object) array( 'count' => 0 );
		add_filter(
			'perfpdf_template_path',
			static function ( $path ) use ( $prints ) {
				++$prints->count;
				return $path;
			}
		);
		return $prints;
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
	 * The notes that say an invoice was issued.
	 *
	 * @param \WC_Order $order The order.
	 * @return string[]
	 */
	private function issued_notes( \WC_Order $order ): array {
		return array_values( preg_grep( '/^PDF invoice \d+ issued\.$/', $this->notes( $order ) ) );
	}

	/**
	 * A pending order with ten lines, SPEC §8's typical invoice.
	 */
	private function ten_line_order(): \WC_Order {
		$order = $this->order();
		for ( $i = 2; $i <= 10; $i++ ) {
			$item = new \WC_Order_Item_Product();
			$item->set_props(
				array(
					'name'     => 'Pencil ' . $i,
					'quantity' => 1,
					'subtotal' => 2,
					'total'    => 2,
				)
			);
			$order->add_item( $item );
		}
		$order->calculate_totals( false );
		$order->save();
		return $order;
	}

	/**
	 * A pending order billed to Erika Mustermann for two notebooks.
	 */
	private function order(): \WC_Order {
		$order = wc_create_order();
		$order->set_address(
			array(
				'first_name' => 'Erika',
				'last_name'  => 'Mustermann',
				'address_1'  => 'Hafenstr. 9',
				'postcode'   => '20457',
				'city'       => 'Hamburg',
				'country'    => 'DE',
				'email'      => 'erika@example.com',
			),
			'billing'
		);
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
