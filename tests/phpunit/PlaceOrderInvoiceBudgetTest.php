<?php
/**
 * The place-order budget with the invoice (SPEC §8; #153): what issuing and attaching a typical invoice adds to the
 * request that places an order, through WooCommerce's checkout path, held to 300 ms.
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
 * Places a ten-line order the way WC_Checkout::process_checkout() does (create_order(), the checkout action, then the
 * gateway's payment_complete()), once with the invoice (statuses: processing) and once without (statuses: none).
 *
 * Each case warms up once (the libraries load on the first print), then RUNS times; the added time is the median
 * with the invoice less the median without, because shared runners jitter (#88). The "on" runs must attach the invoice.
 *
 * @group budget
 */
class PlaceOrderInvoiceBudgetTest extends WP_UnitTestCase {

	private const RUNS     = 5;
	private const LIMIT_MS = 300;
	private const LINES    = 10;

	/**
	 * Products in the cart, by ID.
	 *
	 * @var int[]
	 */
	private array $product_ids = array();

	/**
	 * Orders made by the test, by ID.
	 *
	 * @var int[]
	 */
	private array $order_ids = array();

	/**
	 * The customer emails caught while the order was placed: each attachment's name and size.
	 *
	 * @var array<int, array<string, int>>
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
		// Real prints are recorded; a slow runner must not make the "on" runs defer (the deferral is #130's test).
		add_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10, 2 );
		// Last, so the test site's own completing of paid orders (PlaceOrderBudgetTest) does not win.
		add_filter( 'woocommerce_payment_complete_order_status', array( $this, 'processing' ), 999 );
		// The suite restores the hooks of before the first test, so WooCommerce's emails must hook themselves again.
		foreach ( WC()->mailer()->get_emails() as $email ) {
			$email->__construct();
		}
		set_current_screen( 'edit-post' );
		wc_load_cart();
		for ( $i = 1; $i <= self::LINES; $i++ ) {
			$product = new \WC_Product_Simple();
			$product->set_name( 'Notebook ' . $i );
			$product->set_sku( 'NB-BUDGET-' . $i );
			$product->set_regular_price( '12.50' );
			$product->save();
			$this->product_ids[] = $product->get_id();
		}
	}

	public function tear_down() {
		global $wpdb;
		remove_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10 );
		remove_filter( 'woocommerce_payment_complete_order_status', array( $this, 'processing' ), 999 );
		if ( class_exists( 'WooCommerce' ) ) {
			WC()->cart->empty_cart();
			as_unschedule_all_actions( Automation::PRINT_ACTION );
			as_unschedule_all_actions( Automation::RETRY_ACTION );
			foreach ( $this->order_ids as $id ) {
				$order = wc_get_order( $id );
				if ( $order ) {
					$order->delete( true );
				}
			}
			foreach ( $this->product_ids as $id ) {
				$product = wc_get_product( $id );
				if ( $product ) {
					$product->delete( true );
				}
			}
			delete_option( Settings::OPTION );
			delete_option( PrintTimes::OPTION );
			$wpdb->query( 'DELETE FROM ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Automation::clean_up();
		}
		unset( $GLOBALS['wp_actions']['woocommerce_checkout_order_processed'] );
		set_current_screen( 'front' );
		$this->order_ids   = array();
		$this->product_ids = array();
		parent::tear_down();
	}

	/**
	 * The status a paid order that still has to be shipped gets; the test site may complete orders on payment.
	 */
	public function processing(): string {
		return 'processing';
	}

	/**
	 * Record the customer's email (name and size of each attachment) and send nothing.
	 *
	 * @param mixed                $result Null to send.
	 * @param array<string, mixed> $atts   wp_mail()'s arguments.
	 * @return mixed
	 */
	public function catch_mail( $result, $atts ) {
		if ( 'erika@example.com' !== $atts['to'] ) {
			return true; // The shop's own emails, such as New order: caught, not sent.
		}
		$files = array();
		foreach ( (array) $atts['attachments'] as $file ) {
			$files[ basename( (string) $file ) ] = (int) filesize( $file );
		}
		$this->mails[] = $files;
		return true;
	}

	/**
	 * The median time with the invoice, less the median without, after one warm-up with the invoice.
	 */
	public function test_placing_a_ten_line_order_with_its_invoice_adds_at_most_the_budget() {
		$this->place( true );

		$on  = array();
		$off = array();
		for ( $i = 0; $i < self::RUNS; $i++ ) {
			$on[] = $this->place( true );
		}
		for ( $i = 0; $i < self::RUNS; $i++ ) {
			$off[] = $this->place( false );
		}

		$on_ms  = self::median( $on );
		$off_ms = self::median( $off );
		$added  = $on_ms - $off_ms;
		fwrite( STDERR, sprintf( "\nplace-order: on %d ms, off %d ms, added %d ms\n", $on_ms, $off_ms, $added ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the measured numbers, for the PR.

		$this->assertLessThanOrEqual( self::LIMIT_MS, $added, 'Placing an order with its invoice adds more than SPEC §8\'s 300 ms.' );
	}

	/**
	 * Place one order and return how long it took, in ms: the order, the checkout action and the processing email
	 * (which is where the invoice is printed and attached). Each "on" run must attach the invoice.
	 *
	 * @param bool $invoice Whether the order's status issues an invoice.
	 * @return int
	 */
	private function place( bool $invoice ): int {
		update_option(
			Settings::OPTION,
			array(
				'invoice_statuses'    => $invoice ? array( 'processing' ) : array(),
				'background_invoices' => false,
			),
			false
		);
		delete_option( PrintTimes::OPTION );
		WC()->cart->empty_cart();
		foreach ( $this->product_ids as $id ) {
			WC()->cart->add_to_cart( $id, 1 );
		}
		WC()->cart->calculate_totals();
		$this->mails = array();

		$start    = hrtime( true );
		$posted   = $this->posted();
		$order_id = WC()->checkout()->create_order( $posted );
		$this->assertIsInt( $order_id, 'WooCommerce could not create the order.' );
		$this->order_ids[] = $order_id;
		$order             = wc_get_order( $order_id );
		$this->assertInstanceOf( \WC_Order::class, $order );
		$this->assertCount( self::LINES, $order->get_items(), 'The cart lines did not reach the order.' );
		do_action( 'woocommerce_checkout_order_processed', $order_id, $posted, $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's checkout action, fired as process_checkout() fires it.
		$order->payment_complete( 'TXN-' . $order_id );
		$ms = (int) round( ( hrtime( true ) - $start ) / 1e6 );

		$this->assert_mail( $order, $invoice );
		return $ms;
	}

	/**
	 * The confirmation email has the invoice when the status issues one, and only then.
	 *
	 * @param \WC_Order $order   The order.
	 * @param bool      $invoice Whether the invoice was expected.
	 */
	private function assert_mail( \WC_Order $order, bool $invoice ): void {
		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status(), 'The order did not reach Processing.' );
		$this->assertCount( 1, $this->mails, 'The customer got no order email.' );
		$attached = $this->mails[0];
		if ( ! $invoice ) {
			$this->assertSame( array(), $attached, 'An order without an invoice status got an attachment.' );
			return;
		}
		wp_cache_flush();
		$fresh  = wc_get_order( $order->get_id() );
		$record = Documents::get( $fresh );
		$notes  = array_map( static fn( $note ) => (string) $note->content, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
		$this->assertIsArray( $record, "The order was not issued an invoice. Notes:\n" . implode( "\n", $notes ) );
		$this->assertSame(
			array( 'invoice-' . $record['formatted'] . '.pdf' ),
			array_keys( $attached ),
			'The confirmation email did not attach the invoice.'
		);
		$this->assertGreaterThan( 0, reset( $attached ), 'The attached invoice is empty.' );
	}

	/**
	 * The median of an odd number of values.
	 *
	 * @param int[] $values The values.
	 * @return int
	 */
	private static function median( array $values ): int {
		sort( $values );
		return $values[ intdiv( count( $values ), 2 ) ];
	}

	/**
	 * The checkout form, as WC_Checkout::get_posted_data() would give it.
	 *
	 * @return array<string, mixed>
	 */
	private function posted(): array {
		$address = array(
			'first_name' => 'Erika',
			'last_name'  => 'Mustermann',
			'address_1'  => 'Hauptstraße 1',
			'city'       => 'Berlin',
			'postcode'   => '10115',
			'country'    => 'DE',
		);
		$posted  = array(
			'payment_method'            => 'cod',
			'billing_email'             => 'erika@example.com',
			'ship_to_different_address' => false,
		);
		foreach ( $address as $key => $value ) {
			$posted[ 'billing_' . $key ]  = $value;
			$posted[ 'shipping_' . $key ] = $value;
		}
		return $posted;
	}
}
