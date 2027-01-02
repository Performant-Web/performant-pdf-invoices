<?php
/**
 * EinvoiceAttachment: the XML after the PDF on the invoice email (#219; SPEC F11).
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

/**
 * Drives WooCommerce's real emails; wp_mail is caught with pre_wp_mail. Documents::issue() commits the suite's
 * transaction (see DocumentsTest), so tear_down() deletes what it made.
 */
class EinvoiceAttachmentTest extends WP_UnitTestCase {

	/**
	 * Orders made by the current test.
	 *
	 * @var int[]
	 */
	private array $order_ids = array();

	/**
	 * Each customer email: attachment names, and the paths as they were when sent.
	 *
	 * @var array<int, array{names: string[], paths: string[], xml: string}>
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
		delete_option( PrintTimes::OPTION );
		add_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10, 2 );
		foreach ( WC()->mailer()->get_emails() as $email ) {
			$email->__construct();
		}
		set_current_screen( 'edit-post' );
	}

	public function tear_down() {
		global $wpdb;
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
			Automation::clean_up();
		}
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
		if ( 'erika@example.com' !== $atts['to'] ) {
			return true;
		}
		$paths = array_map( 'strval', (array) $atts['attachments'] );
		$xml   = '';
		foreach ( $paths as $path ) {
			if ( str_ends_with( $path, '.xml' ) ) {
				$xml = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local temporary file.
			}
		}
		$this->mails[] = array(
			'names' => array_map( 'basename', $paths ),
			'paths' => $paths,
			'xml'   => $xml,
		);
		return true;
	}

	public function test_the_processing_email_carries_the_pdf_then_the_xml() {
		update_option( Settings::OPTION, array( 'attach_einvoice' => true ) );
		$order = $this->order();

		$order->update_status( 'processing' );

		$this->assertCount( 1, $this->mails );
		$this->assertSame( array( 'invoice-1.pdf', 'invoice-1.xml' ), $this->mails[0]['names'] );
		$this->assertStringContainsString( '<Invoice', $this->mails[0]['xml'] );
	}

	/**
	 * Both temporary files go on wp_mail_succeeded and wp_mail_failed; shutdown is hooked as the last resort.
	 *
	 * @dataProvider cleaners
	 * @param string $hook The action.
	 */
	public function test_the_temporary_files_are_removed( string $hook ) {
		update_option( Settings::OPTION, array( 'attach_einvoice' => true ) );
		$this->order()->update_status( 'processing' );
		$paths = $this->mails[0]['paths'];
		$this->assertCount( 2, $paths );
		$this->assertFileExists( $paths[1] );
		$this->assertNotFalse( has_action( 'shutdown', array( Automation::class, 'clean_up' ) ) );

		if ( 'shutdown' === $hook ) {
			Automation::clean_up();
		} elseif ( 'wp_mail_failed' === $hook ) {
			do_action( 'wp_mail_failed', new \WP_Error( 'x', 'x' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's hook.
		} else {
			do_action( 'wp_mail_succeeded', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's hook.
		}

		foreach ( $paths as $path ) {
			$this->assertFileDoesNotExist( $path );
			$this->assertFileDoesNotExist( dirname( $path ) );
		}
	}

	/**
	 * The three moments.
	 *
	 * @return array<string, array{string}>
	 */
	public static function cleaners(): array {
		return array(
			'succeeded' => array( 'wp_mail_succeeded' ),
			'failed'    => array( 'wp_mail_failed' ),
			'shutdown'  => array( 'shutdown' ),
		);
	}

	public function test_with_the_setting_off_the_email_carries_the_pdf_only() {
		$this->order()->update_status( 'processing' );

		$this->assertSame( array( 'invoice-1.pdf' ), $this->mails[0]['names'] );
	}

	public function test_with_the_setting_off_the_processing_email_loads_no_other_einvoice_file() {
		// A fresh process, because this one has loaded Einvoice files already. set_up()'s option delete holds a row
		// lock the worker would wait on, so the suite's transaction is restarted first.
		global $wpdb;
		$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$config = ( getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : '/wordpress-phpunit' ) . '/wp-tests-config.php';
		$cmd    = array( PHP_BINARY, __DIR__ . '/fixtures/einvoice-email-worker.php', $config, $wpdb->prefix, is_multisite() ? '1' : '0' );
		$io     = array(
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		$pipes  = array();
		$proc   = proc_open( $cmd, $io, $pipes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- a fresh process is the point.
		$this->assertIsResource( $proc );
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		$this->assertSame( 0, proc_close( $proc ), $err . $out );

		// The print of an invoice issued now embeds its Factur-X XML (F12), which loads the CII builder and the shared
		// UBL figures; the UBL attachment itself is not built with the setting off.
		$this->assertSame( "MAIL invoice-1.pdf\nEINVOICE CiiInvoice.php,CiiRules.php,EinvoiceAttachment.php,UblInvoice.php", trim( $out ), $err );
	}

	public function test_a_failing_build_sends_the_pdf_only_logs_once_and_notes_the_cause() {
		update_option( Settings::OPTION, array( 'attach_einvoice' => true ) );
		$order = $this->order();
		$order->update_status( 'processing' );
		$order       = $this->fresh( $order );
		$this->mails = array();
		$this->store( $order, array( 'lines', 0, 'net', 'amount' ), array( 'broken' ) );

		$logged = array();
		add_filter(
			'woocommerce_logger_log_message',
			static function ( $message, $level, $context ) use ( &$logged ) {
				if ( 'performant-pdf-invoices' === ( $context['source'] ?? '' ) && 'error' === $level && str_contains( (string) $message, 'e-invoice' ) ) {
					$logged[] = $message;
				}
				return $message;
			},
			10,
			3
		);
		$this->fresh( $order )->update_status( 'completed' );

		$this->assertCount( 1, $this->mails );
		$this->assertSame( array( 'invoice-1.pdf' ), $this->mails[0]['names'] );
		// WC_Logger::log() applies woocommerce_logger_log_message once per handler (class-wc-logger.php, the foreach over get_handlers() before apply_filters), and this stack has two: one error() call gives two filter calls with the same text.
		$this->assertCount( 1, array_unique( $logged ) );
		$this->assertNotEmpty( preg_grep( '/^E-invoice not attached: /', $this->notes( $order ) ) );
	}

	public function test_a_pre_v02_invoice_is_sent_with_the_pdf_only_and_noted_once() {
		update_option( Settings::OPTION, array( 'attach_einvoice' => true ) );
		$order = $this->order();
		$order->update_status( 'processing' );
		$order = $this->fresh( $order );
		$this->store( $order, array( 'tax_summary' ), null );
		$this->mails = array();

		$this->fresh( $order )->update_status( 'completed' );
		WC()->mailer()->customer_invoice( $this->fresh( $order ) );

		$this->assertCount( 2, $this->mails );
		foreach ( $this->mails as $mail ) {
			$this->assertSame( array( 'invoice-1.pdf' ), $mail['names'] );
		}
		$this->assertSame( 1, count( preg_grep( '/^E-invoice not attached: this invoice was issued before version 0\.2\.$/', $this->notes( $order ) ) ) );
	}

	/**
	 * Save a record with its hash taken again, so the invoice still prints.
	 *
	 * @param \WC_Order         $order The order.
	 * @param array<int, mixed> $path  Keys into the record's data.
	 * @param mixed             $value The new value; null removes the key.
	 */
	private function store( \WC_Order $order, array $path, $value ): void {
		$record = (array) Documents::get( $order );
		$node   = &$record['data'];
		$last   = array_pop( $path );
		foreach ( $path as $key ) {
			$node = &$node[ $key ];
		}
		if ( null === $value ) {
			unset( $node[ $last ] );
		} else {
			$node[ $last ] = $value;
		}
		unset( $node );
		$record['hash'] = hash( 'sha256', (string) wp_json_encode( $record['data'] ) );
		$order->update_meta_data( Documents::META, $record );
		$order->save();
	}

	/**
	 * Send the processing email for an order.
	 *
	 * @param \WC_Order $order The order.
	 */
	private function fresh_email( \WC_Order $order ): void {
		$order->update_status( 'processing' );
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
}
