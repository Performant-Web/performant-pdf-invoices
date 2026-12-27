<?php
/**
 * The checks for what stops PDF invoices, with cause and fix (#61; F5).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Admin\StatusChecks;
use Performant\PdfInvoices\Checks;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use Performant\PdfInvoices\Storage;
use WP_UnitTestCase;

/**
 * Covers src/Checks.php and src/Admin/StatusChecks.php.
 *
 * Documents::issue() commits the suite's open transaction (see DocumentsTest), so tear_down() deletes the orders.
 */
class ChecksTest extends WP_UnitTestCase {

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
		$this->protect_folder();
	}

	public function tear_down() {
		global $wpdb;
		// Before the COMMIT below, like the settings: a test's switch_theme() is committed with its orders.
		if ( get_stylesheet() !== $this->original_theme ) {
			switch_theme( $this->original_theme );
		}
		// Before the COMMIT below, which would otherwise keep a test's settings for the tests after it.
		delete_option( Settings::OPTION );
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
		$this->protect_folder();
		$this->order_ids = array();
		parent::tear_down();
	}

	public function test_on_a_healthy_site_every_check_passes_in_order() {
		$results = Checks::run();

		$this->assertSame( array( 'sequence_table', 'documents_folder', 'folder_protected', 'php_extensions', 'einvoice_ready', 'records_intact', 'template_invoice', 'template_packing_slip' ), array_column( $results, 'id' ) );
		foreach ( $results as $result ) {
			$this->assertSame( Checks::PASS, $result['status'], $result['id'] . ': ' . $result['cause'] );
			$this->assertSame( '', $result['cause'] );
			$this->assertSame( '', $result['fix'] );
			$this->assertNotSame( '', $result['label'] );
		}
		$this->assertSame( array(), Checks::problems() );
	}

	public function test_without_the_sequence_table_the_check_fails_with_cause_and_fix() {
		global $wpdb;
		// Drop the real table, not the test suite's temporary stand-in.
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		$wpdb->query( 'DROP TABLE ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		try {
			$result = $this->check( 'sequence_table' );
		} finally {
			Sequence::install();
		}

		$this->assertSame( Checks::FAIL, $result['status'] );
		$this->assertSame( 'The invoice numbering table is missing, so no invoice can be issued.', $result['cause'] );
		$this->assertSame( 'Deactivate and activate PDF Invoices to create it. If it is still missing, your database user may not be allowed to create tables: ask your host.', $result['fix'] );
	}

	public function test_keeping_no_files_leaves_out_the_folder_checks() {
		update_option( Settings::OPTION, array( 'storage' => 'snapshot' ) );

		$ids = array_column( Checks::run(), 'id' );

		$this->assertSame( array( 'sequence_table', 'php_extensions', 'einvoice_ready', 'records_intact', 'template_invoice', 'template_packing_slip' ), $ids );
	}

	public function test_a_lost_htaccess_is_a_warning() {
		wp_delete_file( Storage::base_dir() . '/.htaccess' );

		$result = $this->check( 'folder_protected' );

		$this->assertSame( Checks::WARN, $result['status'] );
		$this->assertSame( 'The folder for issued PDFs has lost its index.php or .htaccess file.', $result['cause'] );
		$this->assertSame( 'Download any invoice once to have them written again.', $result['fix'] );
	}

	public function test_a_changed_record_is_counted() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed in this test environment.' );
		}
		$changed = $this->issued();
		$this->issued();
		$record                            = Documents::get( $changed );
		$record['data']['billing']['name'] = 'Someone Else';
		$changed->update_meta_data( Documents::META, $record );
		$changed->save();

		$result = $this->check( 'records_intact' );

		$this->assertSame( Checks::WARN, $result['status'] );
		$this->assertSame( 'Invoice records', $result['label'] );
		$this->assertSame( '1 invoice record was changed outside the plugin, so no PDF is made from it.', $result['cause'] );
		$this->assertStringStartsWith( 'Restore those orders’ records from a backup', $result['fix'] );
	}

	public function test_missing_php_extensions_fail_or_warn() {
		$without = static fn( string ...$missing ): callable => static fn( string $name ): bool => ! in_array( $name, $missing, true );

		$dom = Checks::php_extensions( $without( 'dom', 'gd' ) );
		$this->assertSame( Checks::FAIL, $dom['status'] );
		$this->assertSame( 'PHP’s dom extension is missing, so PDFs can’t be printed.', $dom['cause'] );
		$this->assertSame( 'Ask your host to enable the PHP dom extension.', $dom['fix'] );

		$gd = Checks::php_extensions( $without( 'gd' ) );
		$this->assertSame( Checks::WARN, $gd['status'] );
		$this->assertStringContainsString( 'the store logo is left out of PDFs', $gd['cause'] );
		$this->assertSame( 'Ask your host to enable the PHP gd extension.', $gd['fix'] );

		$this->assertSame( Checks::PASS, Checks::php_extensions( $without() )['status'] );
	}

	public function test_einvoice_ready_warns_without_the_dom_extension_and_passes_with_it() {
		$without = static fn( string ...$missing ): callable => static fn( string $name ): bool => ! in_array( $name, $missing, true );

		$this->assertSame( Checks::PASS, Checks::einvoice_ready( $without() )['status'] );
		$this->assertSame( '', Checks::einvoice_ready( $without() )['cause'] );

		$dom = Checks::einvoice_ready( $without( 'dom' ) );
		$this->assertSame( Checks::WARN, $dom['status'] );
		$this->assertSame( 'The PHP dom extension is missing, and e-invoices (XML) need it.', $dom['cause'] );
		$this->assertSame( 'Ask your host to enable PHP’s dom extension.', $dom['fix'] );
		$this->assertSame( Checks::FAIL, Checks::php_extensions( $without( 'dom' ) )['status'] );
	}

	public function test_without_an_override_the_plugin_templates_pass() {
		$this->assertSame( Checks::PASS, $this->check( 'template_invoice' )['status'] );
		$this->assertSame( 'Invoice template: plugin, version 1', $this->check( 'template_invoice' )['label'] );
		$this->assertSame( Checks::PASS, $this->check( 'template_packing_slip' )['status'] );
		$this->assertSame( 'Packing slip template: plugin, version 1', $this->check( 'template_packing_slip' )['label'] );
	}

	public function test_a_theme_override_passes_with_the_current_version_and_warns_without_one() {
		register_theme_directory( dirname( __DIR__ ) . '/fixtures/themes' );
		search_theme_directories( true );
		switch_theme( 'perfpdf-test-theme' );

		$invoice = $this->check( 'template_invoice' );
		$this->assertSame( Checks::PASS, $invoice['status'] );
		$this->assertSame( 'Invoice template: theme, woocommerce/pdf/invoice.php, version 1', $invoice['label'] );

		$slip = $this->check( 'template_packing_slip' );
		$this->assertSame( Checks::WARN, $slip['status'] );
		$this->assertSame( 'Packing slip template: theme, woocommerce/pdf/packing-slip.php, no version', $slip['label'] );
		$this->assertSame( 'Your theme’s woocommerce/pdf/packing-slip.php declares no @version, so the plugin can’t tell which variables it was written for.', $slip['cause'] );
		$this->assertSame( 'Add @version 1 to its header after checking it against the plugin’s templates/packing-slip.php.', $slip['fix'] );
		$this->assertStringNotContainsString( WP_CONTENT_DIR, $slip['label'] . $slip['cause'] . $slip['fix'] );
	}

	public function test_a_version_1_invoice_override_without_the_tax_summary_still_passes() {
		register_theme_directory( dirname( __DIR__ ) . '/fixtures/themes' );
		search_theme_directories( true );
		switch_theme( 'perfpdf-test-theme' );

		$override = (string) file_get_contents( get_stylesheet_directory() . '/woocommerce/pdf/invoice.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringNotContainsString( 'tax_summary', $override );

		$invoice = $this->check( 'template_invoice' );
		$this->assertSame( Checks::PASS, $invoice['status'] );
		$this->assertSame( '', $invoice['cause'] );
	}

	public function test_an_override_for_an_older_version_warns_and_a_newer_one_passes() {
		$file = get_temp_dir() . 'perfpdf-old-invoice.php';
		file_put_contents( $file, "<?php\n/**\n * An old override.\n *\n * @version 0\n */\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$filter = static fn( string $path, string $type ): string => 'invoice' === $type ? $file : $path;
		add_filter( 'perfpdf_template_path', $filter, 10, 2 );

		try {
			$old = $this->check( 'template_invoice' );
			file_put_contents( $file, "<?php\n/**\n * A newer override.\n *\n * @version 2\n */\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$newer = $this->check( 'template_invoice' );
		} finally {
			remove_filter( 'perfpdf_template_path', $filter, 10 );
			wp_delete_file( $file );
		}

		$this->assertSame( Checks::WARN, $old['status'] );
		// Template::version() reads @version 0 as none: no plugin template ever declared it.
		$this->assertSame( 'Your theme’s perfpdf-old-invoice.php declares no @version, so the plugin can’t tell which variables it was written for.', $old['cause'] );
		$this->assertSame( 'Add @version 1 to its header after checking it against the plugin’s templates/invoice.php.', $old['fix'] );
		$this->assertSame( Checks::PASS, $newer['status'] );
		$this->assertSame( Checks::PASS, $this->check( 'template_packing_slip' )['status'] );
	}

	public function test_warnings_and_failures_always_have_a_cause_and_a_fix() {
		wp_delete_file( Storage::base_dir() . '/index.php' );
		$problems   = Checks::problems();
		$problems[] = Checks::php_extensions( static fn(): bool => false );

		$this->assertNotEmpty( $problems );
		foreach ( $problems as $result ) {
			$this->assertContains( $result['status'], array( Checks::WARN, Checks::FAIL ) );
			$this->assertNotSame( '', $result['cause'], $result['id'] );
			$this->assertNotSame( '', $result['fix'], $result['id'] );
		}
	}

	public function test_the_section_says_all_passed_or_lists_every_check() {
		$this->assertStringContainsString( 'All checks passed.', $this->render() );

		wp_delete_file( Storage::base_dir() . '/.htaccess' );
		$html = $this->render();

		$this->assertStringNotContainsString( 'All checks passed.', $html );
		$this->assertStringContainsString( '<table class="widefat striped perfpdf-checks">', $html );
		$this->assertSame( 8, substr_count( $html, '<th scope="row">' ) );
		$this->assertStringContainsString( '<span class="dashicons dashicons-warning" aria-hidden="true"></span> Warning', $html );
		$this->assertStringContainsString( '<p>Fix: Download any invoice once to have them written again.</p>', $html );
	}

	public function test_rendering_the_section_loads_no_pdf_code() {
		$files = get_included_files();
		$this->render();

		$loaded = array_filter( array_diff( get_included_files(), $files ), static fn( $file ) => str_contains( $file, '/vendor-prefixed/' ) );
		$this->assertSame( array(), array_values( $loaded ) );
	}

	/**
	 * One check's result from Checks::run().
	 *
	 * @param string $id The check's ID.
	 * @return array<string, string>
	 */
	private function check( string $id ): array {
		$results = array_column( Checks::run(), null, 'id' );
		$this->assertArrayHasKey( $id, $results );
		return $results[ $id ];
	}

	/**
	 * The section's markup.
	 */
	private function render(): string {
		ob_start();
		( new StatusChecks() )->render();
		return (string) ob_get_clean();
	}

	/**
	 * The documents folder with the index.php and .htaccess Storage writes, as after the first kept PDF.
	 */
	private function protect_folder(): void {
		$dir = Storage::base_dir();
		wp_mkdir_p( $dir );
		foreach ( array( 'index.php', '.htaccess' ) as $file ) {
			if ( ! file_exists( $dir . '/' . $file ) ) {
				file_put_contents( $dir . '/' . $file, 'index.php' === $file ? "<?php\n// Silence is golden.\n" : "Require all denied\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
	}

	/**
	 * An order with an issued invoice.
	 */
	private function issued(): \WC_Order {
		$order = wc_create_order();
		$order->set_billing_first_name( 'Ida' );
		$order->set_billing_last_name( 'Intakt' );
		$order->set_billing_country( 'DE' );
		$order->save();
		$this->order_ids[] = $order->get_id();
		$this->assertIsArray( Documents::issue( $order ) );
		return $order;
	}
}
