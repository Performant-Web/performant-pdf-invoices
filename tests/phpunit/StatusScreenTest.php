<?php
/**
 * The Status tab: every issued invoice and packing slip, newest first, from its record (#27, #39; F5, P5).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\PdfInvoices\Admin\SettingsScreen;
use Performant\PdfInvoices\Admin\StatusScreen;
use Performant\PdfInvoices\Automation;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\PackingSlips;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use Performant\PdfInvoices\Storage;
use WP_UnitTestCase;

/**
 * Covers src/Admin/StatusScreen.php and the tabs in src/Admin/SettingsScreen.php.
 *
 * Documents::issue() commits the suite's open transaction (see DocumentsTest), so tear_down() deletes the orders.
 */
class StatusScreenTest extends WP_UnitTestCase {

	private const TIMEZONE = 'Pacific/Kiritimati';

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
		$this->empty_sequences();
		update_option( 'timezone_string', self::TIMEZONE );
		update_option( 'date_format', 'Y-m-d H:i' );
	}

	public function tear_down() {
		global $wpdb;
		unset( $_GET['tab'], $_GET['paged'], $_GET['paged_slips'], $_GET['paged_failures'], $GLOBALS['title'] );
		if ( class_exists( 'WooCommerce' ) ) {
			$this->delete_orders();
			delete_option( Settings::OPTION );
			$this->empty_sequences();
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		parent::tear_down();
	}

	public function test_lists_issued_invoices_newest_first_from_the_record() {
		$oldest = $this->issued( 'Anna Alt', '-3 days' );
		$middle = $this->issued( 'Bernd Mittel', '-2 days' );
		$newest = $this->issued( 'Carla Neu', '-1 day' );
		$this->order( 'Not Issued', '-1 hour' );

		$html = $this->render();

		$this->assertStringContainsString( '<caption class="screen-reader-text">Issued invoices</caption>', $html );
		$this->assertSame( 1, preg_match( '#<table class="widefat[^"]*perfpdf-status">.*?</table>#s', $html, $list ) );
		$this->assertSame( 5, substr_count( $list[0], '<th scope="col">' ) );
		$rows = $this->rows( $html );
		$this->assertCount( 3, $rows );
		foreach ( array( $newest, $middle, $oldest ) as $i => $order ) {
			$record = Documents::get( $this->fresh( $order ) );
			$this->assertStringStartsWith( '<tr><td>' . $record['formatted'] . '</td>', $rows[ $i ] );
			$this->assertStringContainsString( sprintf( '<a href="%s">#%s</a>', esc_url( $order->get_edit_order_url() ), $order->get_order_number() ), $rows[ $i ] );
			$local = ( new \DateTimeImmutable( $record['date'] ) )->setTimezone( new \DateTimeZone( self::TIMEZONE ) );
			$utc   = ( new \DateTimeImmutable( $record['date'] ) )->format( 'Y-m-d\TH:i:s\Z' );
			$this->assertStringContainsString( sprintf( '<time datetime="%s">%s</time>', $utc, $local->format( 'Y-m-d H:i' ) ), $rows[ $i ] );
			$this->assertStringContainsString( '<td>' . $record['data']['billing']['name'] . '</td>', $rows[ $i ] );
			$this->assertStringContainsString( '<td>' . esc_html( $this->snapshot_total( $record ) ) . '</td>', $rows[ $i ] );
			$this->assertStringNotContainsString( 'Record changed', $rows[ $i ] );
		}
		$this->assertSame( array( '3', '2', '1' ), array_map( array( $this, 'invoice_number' ), $rows ) );
		$this->assertStringContainsString( 'Carla Neu', $rows[0] );
	}

	public function test_the_customer_is_the_snapshots_not_the_live_orders() {
		$order = $this->issued( 'Erika Mustermann', '-1 day' );
		$order = $this->fresh( $order );
		$order->set_billing_first_name( 'Renamed' );
		$order->set_billing_last_name( 'Later' );
		$order->save();

		$html = $this->render();
		$this->assertStringContainsString( '<td>Erika Mustermann</td>', $html );
		$this->assertStringNotContainsString( 'Renamed', $html );
	}

	public function test_a_record_edited_in_the_database_is_flagged() {
		global $wpdb;
		$order = $this->issued( 'Erika Mustermann', '-1 day' );
		$this->issued( 'Untouched Person', '-2 days' );

		$record = Documents::get( $this->fresh( $order ) );

		$record['data']['billing']['name'] = 'Someone Else';

		$where = array(
			OrderUtil::custom_orders_table_usage_is_enabled() ? 'order_id' : 'post_id' => $order->get_id(),
			'meta_key' => Documents::META, // phpcs:ignore WordPress.DB.SlowDBQuery
		);
		$wpdb->update( OrderUtil::get_table_for_order_meta(), array( 'meta_value' => maybe_serialize( $record ) ), $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		wp_cache_flush();

		$rows = $this->rows( $this->render() );
		$this->assertCount( 2, $rows );
		$this->assertStringContainsString( 'Record changed outside the plugin', $rows[0] );
		$this->assertStringContainsString( 'color:#d63638', $rows[0] );
		$this->assertStringNotContainsString( 'Download', $rows[0] );
		$this->assertStringNotContainsString( 'Record changed', $rows[1] );
	}

	public function test_a_refunded_invoice_shows_its_marker() {
		$full    = $this->issued( 'Voll Erstattet', '-3 days' );
		$partial = $this->issued( 'Teil Erstattet', '-2 days' );
		$this->issued( 'Nicht Erstattet', '-1 day' );
		foreach ( array( array( $full, '20.00' ), array( $partial, '5.00' ) ) as list( $order, $amount ) ) {
			$this->assertInstanceOf(
				\WC_Order_Refund::class,
				wc_create_refund(
					array(
						'amount'   => $amount,
						'order_id' => $order->get_id(),
					)
				)
			);
		}
		wp_cache_flush();

		$rows = $this->rows( $this->render() );
		$this->assertCount( 3, $rows );
		$this->assertStringNotContainsString( 'perfpdf-refunded', $rows[0] );
		$this->assertStringContainsString( ' <strong class="perfpdf-refunded">Partly refunded</strong></td>', $rows[1] );
		$this->assertStringContainsString( ' <strong class="perfpdf-refunded">Refunded</strong></td>', $rows[2] );
		$this->assertStringNotContainsString( 'Record changed', $rows[2] );
	}

	public function test_lists_packing_slips_newest_first_from_the_snapshot() {
		$older = $this->with_slip( 'Anna Alt', '-2 days', 'Lager Annahme' );
		$newer = $this->with_slip( 'Bernd Mittel', '-1 day' );
		$this->order( 'No Slip', '-1 hour' );
		$this->issued( 'Invoice Only', '-3 hours' );

		$fresh = $this->fresh( $older );
		$fresh->set_shipping_first_name( 'Renamed' );
		$fresh->set_billing_first_name( 'Renamed' );
		$fresh->save();

		$html = $this->render();
		$this->assertStringContainsString( '<h2>Packing slips</h2>', $html );
		$this->assertStringContainsString( '<caption class="screen-reader-text">Packing slips</caption>', $html );
		$slips = $this->table( $html, 'perfpdf-packing-slips' );
		$this->assertSame( 4, substr_count( $slips, '<th scope="col">' ) );
		$rows = $this->rows( $slips );
		$this->assertCount( 2, $rows );
		foreach ( array( $newer, $older ) as $i => $order ) {
			$record = PackingSlips::get( $this->fresh( $order ) );
			$this->assertIsArray( $record );
			$this->assertStringStartsWith( sprintf( '<tr><td><a href="%s">#%s</a>', esc_url( $order->get_edit_order_url() ), $order->get_order_number() ), $rows[ $i ] );
			$local = ( new \DateTimeImmutable( $record['date'] ) )->setTimezone( new \DateTimeZone( self::TIMEZONE ) );
			$utc   = ( new \DateTimeImmutable( $record['date'] ) )->format( 'Y-m-d\TH:i:s\Z' );
			$this->assertStringContainsString( sprintf( '<td><time datetime="%s">%s</time></td>', $utc, $local->format( 'Y-m-d H:i' ) ), $rows[ $i ] );
			$this->assertStringEndsWith( '<td>1</td></tr>', $rows[ $i ] );
			$this->assertStringNotContainsString( 'Record changed', $rows[ $i ] );
		}
		// The shipping name when the snapshot has one, else the billing name; never the live order's.
		$this->assertStringContainsString( '<td>Lager Annahme</td>', $rows[1] );
		$this->assertStringContainsString( '<td>Bernd Mittel</td>', $rows[0] );
		$this->assertStringNotContainsString( 'Renamed', $html );
		// The invoice table lists the invoice only.
		$this->assertCount( 1, $this->rows( $this->table( $html, 'perfpdf-status' ) ) );
	}

	public function test_an_edited_packing_slip_record_is_flagged() {
		global $wpdb;
		$order = $this->with_slip( 'Erika Mustermann', '-1 day' );
		$this->with_slip( 'Untouched Person', '-2 days' );

		$record = PackingSlips::get( $this->fresh( $order ) );

		$record['data']['billing']['name'] = 'Someone Else';

		$where = array(
			OrderUtil::custom_orders_table_usage_is_enabled() ? 'order_id' : 'post_id' => $order->get_id(),
			'meta_key' => PackingSlips::META, // phpcs:ignore WordPress.DB.SlowDBQuery
		);
		$wpdb->update( OrderUtil::get_table_for_order_meta(), array( 'meta_value' => maybe_serialize( $record ) ), $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		wp_cache_flush();

		$rows = $this->rows( $this->table( $this->render(), 'perfpdf-packing-slips' ) );
		$this->assertCount( 2, $rows );
		$this->assertStringContainsString( ' <strong class="perfpdf-changed" style="color:#d63638">Record changed outside the plugin</strong></td>', $rows[0] );
		$this->assertStringNotContainsString( 'Record changed', $rows[1] );
	}

	public function test_with_no_packing_slips_the_empty_state_shows_and_the_invoices_are_listed() {
		$this->issued( 'Invoice Only', '-1 day' );
		$html = $this->render();
		$this->assertStringContainsString( '<p>No packing slips yet. A packing slip is created when an order reaches a status you chose in Settings.</p>', $html );
		$this->assertStringNotContainsString( 'perfpdf-packing-slips', $html );
		$this->assertCount( 1, $this->rows( $this->table( $html, 'perfpdf-status' ) ) );
	}

	public function test_the_two_tables_page_independently() {
		for ( $i = 21; $i > 0; $i-- ) {
			$this->issued( "Invoice {$i}", "-{$i} hours" );
			$this->with_slip( "Slip {$i}", "-{$i} days" );
		}

		$html = $this->render( 2, 1 );
		$this->assertCount( 1, $this->rows( $this->table( $html, 'perfpdf-status' ) ) );
		$this->assertCount( 20, $this->rows( $this->table( $html, 'perfpdf-packing-slips' ) ) );
		// Each table's links change its own page and keep the other's.
		$this->assertMatchesRegularExpression( '#href="[^"]*tab=status&\#0?38;paged=1"#', $html );
		$this->assertMatchesRegularExpression( '#href="[^"]*tab=status&\#0?38;paged=2&\#0?38;paged_slips=2"#', $html );
		$this->assertStringContainsString( 'aria-label="Packing slips, pages"', $html );

		$html = $this->render( 1, 2 );
		$this->assertCount( 20, $this->rows( $this->table( $html, 'perfpdf-status' ) ) );
		$this->assertCount( 1, $this->rows( $this->table( $html, 'perfpdf-packing-slips' ) ) );
	}

	public function test_the_settings_screen_passes_both_pages() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		for ( $i = 21; $i > 0; $i-- ) {
			$this->with_slip( "Slip {$i}", "-{$i} days" );
		}
		$_GET['tab']         = 'status';
		$_GET['paged_slips'] = '2';
		$GLOBALS['title']    = 'PDF Invoices'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- what admin-header.php sets.
		ob_start();
		( new SettingsScreen() )->render();
		$html = (string) ob_get_clean();
		$this->assertCount( 1, $this->rows( $this->table( $html, 'perfpdf-packing-slips' ) ) );
	}

	public function test_the_packing_slip_list_loads_no_pdf_code() {
		global $wpdb;
		$this->with_slip( 'Erika Mustermann', '-1 day' );
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the worker has its own connection.

		// SPEC Must never 6: only the Fonts table on this tab loads the libraries, not the lists.
		$out = $this->worker( 'slips' );
		$this->assertStringContainsString( "ROWS 1\n", $out );
		$this->assertStringContainsString( "VENDOR no\n", $out );
	}

	public function test_failures_list_newest_first_with_cause_and_attempts() {
		$older  = $this->with_failure( 'Older Failure', 'The template threw an error.', 2, '-2 hours' );
		$newer  = $this->with_failure( 'Newer Failure', 'Dompdf ran out of memory.', 0, '-5 minutes' );
		$number = (string) Documents::get( $newer )['formatted'];

		$html = $this->render();
		$rows = $this->rows( $this->table( $html, 'perfpdf-failures' ) );

		$this->assertCount( 2, $rows );
		$this->assertStringContainsString( esc_url( $newer->get_edit_order_url() ), $rows[0] );
		$this->assertStringContainsString( '<td>' . $number . '</td>', $rows[0] );
		$this->assertStringContainsString( '<td>Dompdf ran out of memory.</td>', $rows[0] );
		$this->assertStringContainsString( '<td>0</td>', $rows[0] );
		$this->assertStringContainsString( esc_url( $older->get_edit_order_url() ), $rows[1] );
		$this->assertStringContainsString( '<td>The template threw an error.</td>', $rows[1] );
		$this->assertStringContainsString( '<td>2</td>', $rows[1] );
		$this->assertStringContainsString( 'action=perfpdf_retry&#038;order=' . $newer->get_id(), $rows[0] );
		$this->assertStringContainsString( 'value="' . wp_create_nonce( 'perfpdf_retry_' . $newer->get_id() ) . '"', $rows[0] );
		$this->assertStringContainsString( 'Retry<span class="screen-reader-text"> order #' . $newer->get_order_number() . '</span>', $rows[0] );
		// The time, in the site's timezone.
		$time = strtotime( '-5 minutes' );
		$this->assertStringContainsString( (string) wp_date( 'Y-m-d H:i', $time ), $rows[0] );
		// The section sits between the Checks and the issued invoices.
		$this->assertLessThan( strpos( $html, '<h2>Issued invoices</h2>' ), strpos( $html, '<h2>Failures</h2>' ) );
	}

	public function test_a_failure_without_an_invoice_shows_none() {
		$order = $this->order( 'No Invoice', '-1 day' );
		$order->update_meta_data(
			Automation::FAILURE_META,
			array(
				'cause'    => 'This order has no invoice yet.',
				'time'     => time(),
				'attempts' => 1,
			)
		);
		$order->save();

		$rows = $this->rows( $this->table( $this->render(), 'perfpdf-failures' ) );
		$this->assertCount( 1, $rows );
		$this->assertStringContainsString( '<td>None</td>', $rows[0] );
	}

	public function test_with_no_failures_the_empty_state_shows() {
		$this->issued( 'All Good', '-1 day' );
		$html = $this->render();
		$this->assertStringContainsString( '<h2>Failures</h2><p>No failed PDFs.</p>', $html );
		$this->assertStringNotContainsString( 'perfpdf-failures', $html );
	}

	public function test_failures_work_with_hpos_off() {
		update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
		try {
			$this->assertFalse( OrderUtil::custom_orders_table_usage_is_enabled() );
			$this->with_failure( 'Posts Failure', 'Posts cause.', 1, '-1 hour' );
			$rows = $this->rows( $this->table( $this->render(), 'perfpdf-failures' ) );
			$this->assertCount( 1, $rows );
			$this->assertStringContainsString( 'Posts cause.', $rows[0] );
		} finally {
			$this->delete_orders();
			update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		}
	}

	public function test_the_failures_list_loads_no_pdf_code() {
		global $wpdb;
		$this->with_failure( 'Erika Mustermann', 'Cause.', 1, '-1 hour' );
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the worker has its own connection.

		$out = $this->worker( 'failures' );
		$this->assertStringContainsString( "ROWS 1\n", $out );
		$this->assertStringContainsString( "VENDOR no\n", $out );
	}

	public function test_twenty_rows_a_page() {
		for ( $i = 25; $i > 0; $i-- ) {
			$this->issued( "Customer {$i}", "-{$i} hours" );
		}

		$first = $this->render( 1 );
		$this->assertCount( 20, $this->rows( $first ) );
		$this->assertStringContainsString( 'class="page-numbers current"', $first );
		$this->assertMatchesRegularExpression( '#href="[^"]*page=perfpdf&\#0?38;tab=status&\#0?38;paged=2"#', $first );
		$this->assertCount( 5, $this->rows( $this->render( 2 ) ) );
	}

	public function test_with_no_invoices_the_empty_state_shows() {
		$this->order( 'Not Issued', '-1 day' );
		$html = $this->render();
		$this->assertStringContainsString( 'No invoices yet. An invoice is created when an order reaches a status you chose in Settings', $html );
		$this->assertStringNotContainsString( 'perfpdf-status', $html );
	}

	public function test_works_with_hpos_off() {
		$this->assertTrue( OrderUtil::custom_orders_table_usage_is_enabled() );
		update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
		try {
			$this->assertFalse( OrderUtil::custom_orders_table_usage_is_enabled() );
			$this->issued( 'Posts Person', '-2 days' );
			$newer = $this->issued( 'Newer Posts Person', '-1 day' );
			$this->assertNotEmpty( get_post_meta( $newer->get_id(), Documents::META, true ), 'The order is stored as a post.' );

			$this->with_slip( 'Slip Posts Person', '-3 days' );

			$html = $this->render();
			$rows = $this->rows( $this->table( $html, 'perfpdf-status' ) );
			$this->assertCount( 2, $rows );
			$this->assertStringContainsString( 'Newer Posts Person', $rows[0] );
			$this->assertStringContainsString( esc_url( $newer->get_edit_order_url() ), $rows[0] );
			$slips = $this->rows( $this->table( $html, 'perfpdf-packing-slips' ) );
			$this->assertCount( 1, $slips );
			$this->assertStringContainsString( 'Slip Posts Person', $slips[0] );
		} finally {
			// Delete while their data store is still the one in use.
			$this->delete_orders();
			update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		}
	}

	public function test_the_status_tab_lists_its_rows_in_a_fresh_process() {
		global $wpdb;
		$this->issued( 'Erika Mustermann', '-1 day' );
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the worker has its own connection.

		// The Fonts table may load the bundled font library here: this tab only (#28).
		$out = $this->worker( 'status' );
		$this->assertStringContainsString( "ROWS 1\n", $out );
	}

	public function test_the_settings_tab_loads_no_pdf_code() {
		// SPEC Must never 6: only the Status tab (the Fonts table) and a print load the libraries.
		$out = $this->worker( 'settings' );
		$this->assertStringContainsString( "FORM 1\n", $out );
		$this->assertStringContainsString( "VENDOR no\n", $out );
	}

	/**
	 * Render a tab in a fresh PHP process, since other tests in this run load the PDF libraries.
	 *
	 * @param string $tab status or settings.
	 * @return string The worker's output.
	 */
	private function worker( string $tab ): string {
		global $wpdb;
		$config = ( getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : '/wordpress-phpunit' ) . '/wp-tests-config.php';
		$cmd    = array( PHP_BINARY, __DIR__ . '/fixtures/status-worker.php', $config, $wpdb->prefix, $tab );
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

	public function test_the_tab_shows_the_test_pdf_button_and_the_fonts_table() {
		$html = $this->render();

		$this->assertMatchesRegularExpression( '#<form method="post" action="[^"]*admin-post\.php" target="_blank">#', $html );
		$this->assertStringContainsString( 'name="action" value="perfpdf_test_pdf"', $html );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
		$this->assertStringContainsString( '<button type="submit" class="button" id="perfpdf-test-pdf">Print a test PDF</button>', $html );
		$this->assertSame( 1, preg_match( '#<table class="widefat striped perfpdf-fonts">.*?</table>#s', $html, $table ) );
		foreach ( array( 'Latin', 'Greek', 'Cyrillic', 'Hebrew', 'Arabic', 'Chinese', 'Japanese', 'Korean' ) as $script ) {
			$this->assertMatchesRegularExpression( '#<tr><th scope="row">' . $script . '</th><td>[^<]+</td><td>(Covered|Missing \d+ of \d+ characters)</td></tr>#', $table[0] );
		}
		$this->assertStringContainsString( '北京 (U+5317 U+4EAC)', $html );
		$this->assertStringContainsString( 'Covered means the PDF fonts have these characters', $html );
	}

	public function test_a_check_that_does_not_pass_points_to_copy_diagnostics() {
		$dir      = Storage::base_dir();
		$htaccess = $dir . '/.htaccess';
		wp_mkdir_p( $dir );
		$files = array(
			'index.php' => "<?php\n// Silence is golden.\n",
			'.htaccess' => "Require all denied\n",
		);
		foreach ( $files as $file => $contents ) {
			if ( ! file_exists( $dir . '/' . $file ) ) {
				file_put_contents( $dir . '/' . $file, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
		$saved = (string) file_get_contents( $htaccess ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$passed = $this->render();
		$this->assertStringContainsString( 'All checks passed.', $passed );
		$this->assertStringNotContainsString( 'perfpdf-checks-help', $passed );
		$this->assertStringNotContainsString( 'tab=support', $passed );

		wp_delete_file( $htaccess );
		try {
			$html = $this->render();
		} finally {
			file_put_contents( $htaccess, $saved ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		$link = esc_url(
			add_query_arg(
				array(
					'page' => 'perfpdf',
					'tab'  => 'support',
				),
				admin_url( 'admin.php' )
			)
		);
		$this->assertStringContainsString( '</table><p class="perfpdf-checks-help">Need help? <a href="' . $link . '">Copy diagnostics</a> and paste them into a support request.</p>', $html );
	}

	public function test_the_tabs_mark_the_open_one() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['tab']      = 'status';
		$GLOBALS['title'] = 'PDF Invoices'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- what admin-header.php sets.
		ob_start();
		( new SettingsScreen() )->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<nav class="nav-tab-wrapper', $html );
		$this->assertMatchesRegularExpression( '#<a href="[^"]*page=perfpdf" class="nav-tab">Settings</a>#', $html );
		$this->assertMatchesRegularExpression( '#<a href="[^"]*page=perfpdf&\#038;tab=status" class="nav-tab nav-tab-active" aria-current="page">Status</a>#', $html );
		$this->assertStringNotContainsString( 'options.php', $html );

		$_GET['tab'] = 'anything';
		$this->assertSame( '', SettingsScreen::current_tab() );
	}

	/**
	 * The tab, as HTML.
	 *
	 * @param int $page       The invoices' page.
	 * @param int $slips_page The packing slips' page.
	 */
	private function render( int $page = 1, int $slips_page = 1 ): string {
		ob_start();
		( new StatusScreen() )->render( $page, $slips_page );
		return (string) ob_get_clean();
	}

	/**
	 * One table of the tab, by its class.
	 *
	 * @param string $html The tab.
	 * @param string $name perfpdf-status (invoices) or perfpdf-packing-slips.
	 */
	private function table( string $html, string $name ): string {
		$this->assertSame( 1, preg_match( '#<table class="widefat[^"]*' . $name . '">.*?</table>#s', $html, $table ), "No {$name} table." );
		return $table[0];
	}

	/**
	 * The table's body rows.
	 *
	 * @param string $html The list.
	 * @return list<string>
	 */
	private function rows( string $html ): array {
		preg_match_all( '#<tr><td>.*?</tr>#s', $html, $matches );
		return $matches[0];
	}

	/**
	 * The Invoice column's text.
	 *
	 * @param string $row A row.
	 */
	private function invoice_number( string $row ): string {
		preg_match( '#^<tr><td>([^<]*)#', $row, $match );
		return trim( $match[1] );
	}

	/**
	 * The snapshot's order total.
	 *
	 * @param array<string, mixed> $record The record.
	 */
	private function snapshot_total( array $record ): string {
		$rows = wp_list_pluck( $record['data']['totals'], 'value', 'key' );
		$this->assertArrayHasKey( 'order_total', $rows );
		return $rows['order_total'];
	}

	/**
	 * An order with its invoice issued.
	 *
	 * @param string $name    Billing name.
	 * @param string $created When the order was created, relative to now.
	 */
	private function issued( string $name, string $created ): \WC_Order {
		$order = $this->order( $name, $created );
		$this->assertIsArray( Documents::issue( $order ) );
		return $order;
	}

	/**
	 * An issued order with a saved failure, as Automation leaves it; the order was last saved when it failed.
	 *
	 * @param string $name     Billing name.
	 * @param string $cause    The cause.
	 * @param int    $attempts Retries made so far.
	 * @param string $when     When it failed, relative to now.
	 */
	private function with_failure( string $name, string $cause, int $attempts, string $when ): \WC_Order {
		$order = $this->issued( $name, '-1 day' );
		$time  = (int) strtotime( $when );
		$order->update_meta_data(
			Automation::FAILURE_META,
			array(
				'cause'    => $cause,
				'time'     => $time,
				'attempts' => $attempts,
			)
		);
		$order->set_date_modified( $time );
		$order->save();
		return $order;
	}

	/**
	 * An order with its packing slip created.
	 *
	 * @param string $name     Billing name.
	 * @param string $created  When the order was created, relative to now.
	 * @param string $shipping Shipping name, or '' for no shipping address.
	 */
	private function with_slip( string $name, string $created, string $shipping = '' ): \WC_Order {
		$order = $this->order( $name, $created );
		if ( '' !== $shipping ) {
			list( $first, $last ) = explode( ' ', $shipping, 2 );
			$order->set_shipping_first_name( $first );
			$order->set_shipping_last_name( $last );
			$order->set_shipping_address_1( 'Lagerstraße 1' );
			$order->set_shipping_country( 'DE' );
			$order->save();
		}
		$this->assertIsArray( PackingSlips::create( $order ) );
		return $order;
	}

	/**
	 * A saved order with one line.
	 *
	 * @param string $name    Billing name.
	 * @param string $created When the order was created, relative to now.
	 */
	private function order( string $name, string $created ): \WC_Order {
		list( $first, $last ) = explode( ' ', $name, 2 );
		$order                = wc_create_order();
		$order->set_billing_first_name( $first );
		$order->set_billing_last_name( $last );
		$order->set_billing_country( 'DE' );
		$order->set_date_created( strtotime( $created ) );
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
	 * Remove every sequence row.
	 */
	private function empty_sequences(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
