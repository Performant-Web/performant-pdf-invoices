<?php
/**
 * Copy diagnostics, part 1: the plain-text block (#48; CORE C8).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Checks;
use Performant\PdfInvoices\Diagnostics;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\PrintTimes;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use WP_UnitTestCase;

/**
 * Covers src/Diagnostics.php and src/Diagnostics/DiagnosticsBlock.php.
 *
 * Documents::issue() commits the suite's open transaction (see DocumentsTest), so tear_down() deletes the orders.
 */
class DiagnosticsTest extends WP_UnitTestCase {

	/**
	 * Orders made by the current test, deleted in tear_down().
	 *
	 * @var int[]
	 */
	private array $order_ids = array();

	/**
	 * The theme active before a test switched it.
	 *
	 * @var string
	 */
	private string $original_theme = '';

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
		$this->original_theme = get_stylesheet();
	}

	public function tear_down() {
		global $wpdb;
		if ( get_stylesheet() !== $this->original_theme ) {
			switch_theme( $this->original_theme );
		}
		if ( class_exists( 'WooCommerce' ) ) {
			foreach ( $this->order_ids as $id ) {
				$order = wc_get_order( $id );
				if ( $order ) {
					$order->delete( true );
				}
			}
			$wpdb->query( 'DELETE FROM ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		delete_option( Settings::OPTION );
		delete_option( PrintTimes::OPTION );
		$this->order_ids = array();
		parent::tear_down();
	}

	public function test_the_shared_sections_come_first_then_the_plugins_in_order() {
		$text = Diagnostics::text();

		$this->assertStringStartsWith( "=== Performant PDF Invoices diagnostics ===\nGenerated: ", $text );
		$this->assertStringEndsWith( "\n=== End of diagnostics ===\n", $text );
		$this->assertStringContainsString( 'Plugin version: ' . PERFPDF_VERSION, $text );
		$headings = array( 'Environment', 'Active plugins', 'Theme', 'Settings', 'Documents', 'PDF engine', 'Template overrides', 'Problems' );
		preg_match_all( '/^-- (.+) --$/m', $text, $found );
		$this->assertSame( $headings, $found[1] );

		$this->assertStringContainsString( 'Storage: files', $text );
		$this->assertStringContainsString( 'Sequence table: present', $text );
		$this->assertStringContainsString( 'Dompdf: ' . trim( (string) file_get_contents( PERFPDF_DIR . '/vendor-prefixed/dompdf/dompdf/VERSION' ) ), $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( 'PHP memory limit: ' . ini_get( 'memory_limit' ), $text );
		$this->assertMatchesRegularExpression( '/^mbstring: (yes|no)$/m', $text );
		$this->assertStringContainsString( "invoice: plugin, version 1\npacking-slip: plugin, version 1", $text );
	}

	public function test_shop_details_and_customer_data_stay_out() {
		$this->requires_woocommerce();
		update_option(
			Settings::OPTION,
			array(
				'shop_name' => 'Zoe Zimmermann Handmade',
				'tax_id'    => 'DE123456789',
			)
		);
		$order = $this->order( 'zoe@example.com' );
		$this->assertIsArray( Documents::issue( $order ) );
		Sequence::raise_to( 'invoice', 41 );

		$text = Diagnostics::text();

		$this->assertStringContainsString( 'Shop name: set', $text );
		$this->assertStringContainsString( 'Tax ID: set', $text );
		$this->assertStringContainsString( 'Logo: not set', $text );
		$this->assertStringNotContainsString( 'Zimmermann', $text );
		$this->assertStringNotContainsString( 'Zoe', $text );
		$this->assertStringNotContainsString( 'DE123456789', $text );
		$this->assertStringNotContainsString( '@', $text );
		$this->assertStringContainsString( 'Orders with an invoice: 1', $text );
		$this->assertStringContainsString( 'Orders with a failed PDF: 0', $text );
		$this->assertStringContainsString( 'Next number, invoice: 42', $text );
		$this->assertStringEndsWith( "-- Problems --\nNone\n\n=== End of diagnostics ===\n", $text );
	}

	public function test_the_paper_setting_and_what_auto_resolves_to() {
		update_option( 'woocommerce_default_country', 'DE' );
		update_option( Settings::OPTION, array( 'paper' => 'auto' ) );
		$this->assertStringContainsString( 'Paper: auto (A4)', Diagnostics::text() );

		update_option( Settings::OPTION, array( 'paper' => 'letter' ) );
		$this->assertStringContainsString( 'Paper: letter', Diagnostics::text() );
		$this->assertStringNotContainsString( 'Paper: auto', Diagnostics::text() );
	}

	public function test_background_pdfs_and_the_recent_print_median() {
		delete_option( PrintTimes::OPTION );
		$text = Diagnostics::text();
		$this->assertStringContainsString( 'Background PDFs: off', $text );
		$this->assertStringContainsString( 'Recent print median: no prints yet', $text );

		update_option( Settings::OPTION, array( 'background_invoices' => true ) );
		foreach ( array( 120, 480, 210 ) as $ms ) {
			PrintTimes::record( $ms );
		}
		$text = Diagnostics::text();
		$this->assertStringContainsString( 'Background PDFs: on', $text );
		$this->assertStringContainsString( 'Recent print median: 210 ms', $text );
	}

	public function test_the_e_invoice_attachment_line_follows_background_pdfs() {
		update_option(
			Settings::OPTION,
			array(
				'background_invoices' => false,
				'attach_einvoice'     => false,
			)
		);
		$this->assertStringContainsString( "Background PDFs: off\nE-invoice attachment: off", Diagnostics::text() );

		update_option(
			Settings::OPTION,
			array(
				'background_invoices' => false,
				'attach_einvoice'     => true,
			)
		);
		$this->assertStringContainsString( "Background PDFs: off\nE-invoice attachment: on", Diagnostics::text() );
	}

	public function test_problems_are_exactly_the_causes_of_the_checks_that_did_not_pass() {
		$this->requires_woocommerce();
		$order  = $this->order( 'anna@example.com' );
		$record = Documents::issue( $order );
		$this->assertIsArray( $record );
		$record['data']['billing']['name'] = 'Someone Else';
		$order->update_meta_data( Documents::META, $record );
		$order->update_meta_data( Diagnostics::FAILURE_META, array( 'time' => time() ) );
		$order->save();

		$text = Diagnostics::text();

		$causes = array_column( Checks::problems(), 'cause' );
		$this->assertSame( array( '1 invoice record was changed outside the plugin, so no PDF is made from it.' ), $causes );
		$this->assertStringContainsString( 'Orders with a failed PDF: 1', $text );
		// Failed PDFs get their own check with Retry (#38); until then the count above is all the block says.
		$this->assertStringEndsWith( "-- Problems --\n" . implode( "\n", $causes ) . "\n\n=== End of diagnostics ===\n", $text );
		$this->assertStringNotContainsString( 'Someone Else', $text );
	}

	public function test_without_the_sequence_table_it_still_returns_and_names_the_problem() {
		global $wpdb;
		// Drop the real table, not the test suite's temporary stand-in.
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		$wpdb->query( 'DROP TABLE ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		try {
			$text = Diagnostics::text();
		} finally {
			Sequence::install();
		}

		$this->assertStringContainsString( "-- Documents --\nSequence table: missing\n", $text );
		$this->assertStringContainsString( "-- Problems --\nThe invoice numbering table is missing, so no invoice can be issued.\n", $text );
	}

	public function test_a_theme_override_is_named_with_its_version() {
		register_theme_directory( dirname( __DIR__ ) . '/fixtures/themes' );
		search_theme_directories( true );
		switch_theme( 'perfpdf-test-theme' );

		$text = Diagnostics::text();

		$this->assertStringContainsString( "invoice: theme, woocommerce/pdf/invoice.php, version 1\npacking-slip: theme, woocommerce/pdf/packing-slip.php, version 0", $text );
	}

	public function test_building_the_block_loads_no_pdf_code() {
		$files = get_included_files();
		Diagnostics::text();

		$loaded = array_filter( array_diff( get_included_files(), $files ), static fn( $file ) => str_contains( $file, '/vendor-prefixed/' ) );
		$this->assertSame( array(), array_values( $loaded ) );
		if ( ! PERFPDF_TESTS_LIBRARIES_AT_BOOT && ! class_exists( 'Performant\\PdfInvoices\\Vendor\\Dompdf\\Dompdf', false ) ) {
			// Nothing else in this run has made a PDF yet, so the autoloader must still be out.
			$this->assertNotContains( PERFPDF_DIR . '/vendor-prefixed/autoload.php', get_included_files() );
		}
	}

	/**
	 * Skip without WooCommerce.
	 */
	private function requires_woocommerce(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed in this test environment.' );
		}
	}

	/**
	 * A saved order with one line, billed to the given address.
	 *
	 * @param string $email Billing email.
	 */
	private function order( string $email ): \WC_Order {
		$order = wc_create_order();
		$order->set_billing_first_name( 'Zoe' );
		$order->set_billing_last_name( 'Zimmermann' );
		$order->set_billing_email( $email );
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
}
