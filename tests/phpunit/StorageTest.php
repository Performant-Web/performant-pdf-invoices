<?php
/**
 * Storage: the issued invoice's PDF, kept as a file or printed from its snapshot (#21; SPEC F7, decision 5, §7, §10).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use Performant\PdfInvoices\Storage;
use WP_UnitTestCase;

require_once __DIR__ . '/PdfText.php';

/**
 * Covers Storage::invoice_pdf() in both storage modes, its failures and the paper size.
 *
 * Documents::issue() commits the suite's transaction (see DocumentsTest), so tear_down() deletes the orders, the
 * sequences and the PDF folder itself.
 */
class StorageTest extends WP_UnitTestCase {

	/**
	 * Orders made by the current test, deleted in tear_down().
	 *
	 * @var int[]
	 */
	private array $order_ids = array();

	/**
	 * How many times a template was rendered, which is once per print.
	 *
	 * @var int
	 */
	private int $prints = 0;

	/**
	 * The store's base country before the test, restored in tear_down() (an issue commits the option).
	 *
	 * @var mixed
	 */
	private $base_country;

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
		$this->remove_dir( Storage::base_dir() );
		$this->prints       = 0;
		$this->base_country = get_option( 'woocommerce_default_country' );
		update_option( 'woocommerce_default_country', 'DE:BE' ); // Factur-X needs the seller's country.
		add_filter(
			'perfpdf_template_path',
			function ( $path ) {
				++$this->prints;
				return $path;
			}
		);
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
			update_option( 'woocommerce_default_country', $this->base_country );
			$wpdb->query( 'DELETE FROM ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->remove_dir( Storage::base_dir() );
		}
		$this->order_ids = array();
		parent::tear_down();
	}

	public function test_files_the_first_call_keeps_one_file_and_the_second_serves_it() {
		$order = $this->issued_order();
		$file  = Storage::invoice_file( $order, Documents::get( $order ) );

		$pdf = Storage::invoice_pdf( $order );

		$this->assertIsString( $pdf );
		$this->assertStringStartsWith( '%PDF-', $pdf );
		$this->assertSame( 1, $this->prints );
		$year = substr( Documents::get( $order )['date'], 0, 4 );
		$this->assertSame( array( $file ), glob( Storage::base_dir() . '/' . $year . '/*.pdf' ) );
		$this->assertMatchesRegularExpression( '#/' . $year . '/[0-9a-f]{64}\.pdf$#', $file );
		$this->assertSame( $pdf, file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$this->assertSame( $pdf, Storage::invoice_pdf( $this->fresh( $order ) ) );
		$this->assertSame( 1, $this->prints, 'The second call must not print again.' );
		$this->assertSame( array(), glob( Storage::base_dir() . '/*/.*.tmp' ), 'No temporary file is left behind.' );
	}

	public function test_files_a_new_invoice_prints_as_factur_x_and_the_kept_file_never_changes() {
		$order  = $this->issued_order();
		$record = Documents::get( $order );
		$this->assertSame( 'MINIMUM', $record['data']['document']['facturx'] );

		$pdf = Storage::invoice_pdf( $order );

		$this->assert_factur_x( $pdf, $record );
		$this->assertSame( $pdf, Storage::invoice_pdf( $this->fresh( $order ) ) );
	}

	public function test_snapshot_a_new_invoice_prints_as_factur_x() {
		update_option( Settings::OPTION, array( 'storage' => 'snapshot' ) );
		$order  = $this->issued_order();
		$record = Documents::get( $order );

		$this->assert_factur_x( Storage::invoice_pdf( $order ), $record );
	}

	public function test_an_invoice_without_the_marker_prints_plain() {
		$order  = $this->issued_order();
		$record = Documents::get( $order );
		unset( $record['data']['document']['facturx'] );
		$record['hash'] = hash( 'sha256', wp_json_encode( $record['data'] ) );
		$order->update_meta_data( Documents::META, $record );
		$order->save();

		$pdf = Storage::invoice_pdf( $this->fresh( $order ) );

		$this->assertIsString( $pdf );
		$names = PdfText::attachments( $pdf );
		if ( null === $names ) {
			$this->markTestSkipped( 'pdfdetach is not installed.' );
		}
		$this->assertSame( array(), $names );
	}

	public function test_a_failing_factur_x_xml_prints_plain_logs_and_notes_once() {
		$logger = $this->capture_log();
		update_option( 'woocommerce_default_country', '' );
		update_option( Settings::OPTION, array( 'storage' => 'snapshot' ) );
		$order = $this->issued_order();

		$first  = Storage::invoice_pdf( $order );
		$second = Storage::invoice_pdf( $this->fresh( $order ) );

		$this->assertStringStartsWith( '%PDF-', $first );
		$this->assertStringStartsWith( '%PDF-', $second );
		$names = PdfText::attachments( $first );
		if ( null !== $names ) {
			$this->assertSame( array(), $names );
		}
		$lines = array_filter( array_column( $logger->logged, 'message' ), static fn( $m ) => str_contains( $m, 'Factur-X data not embedded' ) );
		$this->assertNotEmpty( $lines );
		$this->assertStringStartsWith( 'Order ' . $order->get_id() . ': Factur-X data not embedded: ', reset( $lines ) );
		$notes = array_filter( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), static fn( $n ) => str_contains( $n->content, 'Factur-X data not embedded in invoice' ) );
		$this->assertCount( 1, $notes );
	}

	public function test_the_file_name_is_the_hmac_of_the_record() {
		$order  = $this->issued_order();
		$record = Documents::get( $order );
		$name   = hash_hmac( 'sha256', get_current_blog_id() . ':' . $order->get_id() . ':invoice:' . $record['hash'], wp_salt( 'auth' ) );

		$this->assertSame( Storage::base_dir() . '/' . substr( $record['date'], 0, 4 ) . '/' . $name . '.pdf', Storage::invoice_file( $order, $record ) );
	}

	public function test_files_the_pdf_keeps_the_issued_values_after_the_order_changes() {
		$order = $this->issued_order();
		$this->change_order( $order );

		$this->assert_original_text( Storage::invoice_pdf( $this->fresh( $order ) ) );

		wp_delete_file( Storage::invoice_file( $order, Documents::get( $order ) ) );
		$this->assert_original_text( Storage::invoice_pdf( $this->fresh( $order ) ) );
		$this->assertSame( 2, $this->prints, 'The deleted file is printed again, from the snapshot.' );
	}

	public function test_snapshot_writes_nothing_and_prints_from_the_snapshot() {
		update_option( Settings::OPTION, array( 'storage' => 'snapshot' ) );
		$order = $this->issued_order();
		$this->change_order( $order );

		$this->assert_original_text( Storage::invoice_pdf( $this->fresh( $order ) ) );
		Storage::invoice_pdf( $this->fresh( $order ) );

		$this->assertSame( 2, $this->prints, 'Every call prints.' );
		$this->assertFileDoesNotExist( Storage::base_dir() );
	}

	public function test_an_order_without_an_invoice_has_no_pdf() {
		$result = Storage::invoice_pdf( $this->order() );

		$this->assertWPError( $result );
		$this->assertSame( 'perfpdf_no_invoice', $result->get_error_code() );
	}

	public function test_a_record_edited_in_the_database_gives_no_pdf() {
		$order  = $this->issued_order();
		$record = Documents::get( $order );

		$record['data']['billing']['name'] = 'Someone Else';
		$order->update_meta_data( Documents::META, $record );
		$order->save();

		$result = Storage::invoice_pdf( $this->fresh( $order ) );

		$this->assertWPError( $result );
		$this->assertSame( 'perfpdf_record_changed', $result->get_error_code() );
		$this->assertSame( 0, $this->prints );
		$this->assertFileDoesNotExist( Storage::base_dir() );
	}

	public function test_the_folder_has_no_public_listing() {
		$order = $this->issued_order();
		Storage::invoice_pdf( $order );
		$base = Storage::base_dir();

		$this->assertFileExists( $base . '/index.php' );
		$htaccess = (string) file_get_contents( $base . '/.htaccess' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( 'Require all denied', $htaccess );
		$this->assertStringContainsString( 'Deny from all', $htaccess );
	}

	public function test_a_folder_that_cannot_be_written_still_gives_the_pdf_and_logs_why() {
		$order = $this->issued_order();
		$file  = Storage::invoice_file( $order, Documents::get( $order ) );
		// A file where the year folder should be: no folder can be made there, even when the tests run as root.
		wp_mkdir_p( Storage::base_dir() );
		file_put_contents( dirname( $file ), 'not a folder' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$logger = $this->capture_log();
		$pdf    = Storage::invoice_pdf( $order );

		$this->assertIsString( $pdf );
		$this->assertStringStartsWith( '%PDF-', $pdf );
		$this->assertFileDoesNotExist( $file );
		$this->assertCount( 1, $logger->logged );
		$this->assertSame( 'error', $logger->logged[0]['level'] );
		$this->assertStringStartsWith( 'Could not save the PDF for order ' . $order->get_id() . ': ', $logger->logged[0]['message'] );
		$this->assertSame( 'performant-pdf-invoices', $logger->logged[0]['context']['source'] );
	}

	public function test_a_print_failure_becomes_a_wp_error_and_is_logged() {
		$order = $this->issued_order();
		add_filter( 'perfpdf_template_path', static fn() => __DIR__ . '/fixtures/broken-template.php', 20 );
		$logger = $this->capture_log();

		$result = Storage::invoice_pdf( $order );

		$this->assertWPError( $result );
		$this->assertSame( 'perfpdf_print_failed', $result->get_error_code() );
		$this->assertFileDoesNotExist( Storage::invoice_file( $order, Documents::get( $order ) ) );
		$this->assertCount( 1, $logger->logged );
		$this->assertStringContainsString( (string) $order->get_id(), $logger->logged[0]['message'] );
	}

	/**
	 * Base countries and the paper they print on.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function countries(): array {
		return array(
			'US' => array( 'US:CA', 'letter' ),
			'CA' => array( 'CA:ON', 'letter' ),
			'MX' => array( 'MX', 'letter' ),
			'PH' => array( 'PH', 'letter' ),
			'GB' => array( 'GB', 'A4' ),
			'DE' => array( 'DE', 'A4' ),
		);
	}

	/**
	 * The paper follows the store's base country.
	 *
	 * @dataProvider countries
	 * @param string $base  The woocommerce_default_country value.
	 * @param string $paper The expected paper.
	 */
	public function test_the_paper_follows_the_base_country( string $base, string $paper ) {
		update_option( 'woocommerce_default_country', $base );

		$this->assertSame( $paper, Storage::paper( array() ) );
	}

	public function test_the_paper_setting_overrides_the_base_country() {
		update_option( 'woocommerce_default_country', 'US' );
		update_option( Settings::OPTION, array( 'paper' => 'auto' ) );
		$this->assertSame( 'letter', Storage::paper( array() ) );

		update_option( Settings::OPTION, array( 'paper' => 'A4' ) );
		$this->assertSame( 'A4', Storage::paper( array() ) );

		update_option( 'woocommerce_default_country', 'DE' );
		update_option( Settings::OPTION, array( 'paper' => 'letter' ) );
		$this->assertSame( 'letter', Storage::paper( array() ) );
	}

	public function test_the_paper_filter_wins_over_the_setting() {
		update_option( 'woocommerce_default_country', 'DE' );
		update_option( Settings::OPTION, array( 'paper' => 'letter' ) );
		add_filter( 'perfpdf_paper_size', static fn() => 'A4' );

		$this->assertSame( 'A4', Storage::paper( array() ) );
	}

	public function test_a_kept_file_keeps_its_paper_when_the_setting_changes() {
		update_option( 'woocommerce_default_country', 'DE' );
		$order = $this->issued_order();
		$first = Storage::invoice_pdf( $order );
		$this->assertIsString( $first );

		update_option( Settings::OPTION, array( 'paper' => 'letter' ) );

		$this->assertSame( $first, Storage::invoice_pdf( $this->fresh( $order ) ) );
	}

	public function test_snapshot_reprints_on_the_chosen_paper() {
		update_option( 'woocommerce_default_country', 'DE' );
		update_option(
			Settings::OPTION,
			array(
				'storage' => 'snapshot',
				'paper'   => 'letter',
			)
		);
		$order = $this->issued_order();

		$pdf = Storage::invoice_pdf( $order );

		$this->assertSame( 1, preg_match( '#/MediaBox\s*\[\s*[\d.]+\s+[\d.]+\s+([\d.]+)\s+([\d.]+)#', (string) $pdf, $m ) );
		$this->assertSame( array( 612, 792 ), array( (int) round( (float) $m[1] ), (int) round( (float) $m[2] ) ) );
	}

	public function test_the_paper_filter_overrides_it_and_the_pdf_uses_it() {
		update_option( 'woocommerce_default_country', 'GB' );
		$seen = null;
		add_filter(
			'perfpdf_paper_size',
			static function ( $paper, $data ) use ( &$seen ) {
				$seen = $data;
				return 'letter';
			},
			10,
			2
		);
		$order = $this->issued_order();

		$pdf = Storage::invoice_pdf( $order );

		$this->assertSame( Documents::get( $order )['data'], $seen );
		$this->assertSame( 1, preg_match( '#/MediaBox\s*\[\s*[\d.]+\s+[\d.]+\s+([\d.]+)\s+([\d.]+)#', $pdf, $m ) );
		$this->assertSame( array( 612, 792 ), array( (int) round( (float) $m[1] ), (int) round( (float) $m[2] ) ) );
	}

	/**
	 * Assert the PDF has the values the order had when it was issued, not the changed ones.
	 *
	 * @param mixed $pdf What Storage::invoice_pdf() returned.
	 */
	private function assert_original_text( $pdf ): void {
		$this->assertIsString( $pdf );
		$text = PdfText::extract( $pdf );
		if ( null === $text ) {
			$this->markTestSkipped( 'pdftotext is not in this dev image.' );
		}
		$this->assertStringContainsString( 'Erika Mustermann', $text );
		$this->assertStringContainsString( 'Notebook', $text );
		$this->assertStringNotContainsString( 'Max Power', $text );
		$this->assertStringNotContainsString( 'Pencil sharpener', $text );
	}

	/**
	 * Change the billing name and the line item after the invoice was issued.
	 *
	 * @param \WC_Order $order The order.
	 */
	private function change_order( \WC_Order $order ): void {
		$order = $this->fresh( $order );
		$order->set_billing_first_name( 'Max' );
		$order->set_billing_last_name( 'Power' );
		foreach ( $order->get_items() as $item ) {
			$item->set_name( 'Pencil sharpener' );
			$item->save();
		}
		$order->save();
		$this->assertSame( 'Max Power', $this->fresh( $order )->get_formatted_billing_full_name() );
	}

	/**
	 * The PDF carries factur-x.xml, whose invoice number and grand total are the record's.
	 *
	 * @param mixed                $pdf    The PDF.
	 * @param array<string, mixed> $record The invoice record.
	 */
	private function assert_factur_x( $pdf, array $record ): void {
		$this->assertIsString( $pdf );
		$names = PdfText::attachments( $pdf );
		if ( null === $names ) {
			$this->markTestSkipped( 'pdfdetach is not installed.' );
		}
		$this->assertSame( array( 'factur-x.xml' ), $names );
		$xml = (string) PdfText::attachment( $pdf, 'factur-x.xml' );
		$this->assertStringContainsString( '<ram:ID>' . $record['formatted'] . '</ram:ID>', $xml );
		$this->assertStringContainsString( '>' . $record['data']['amounts']['total']['amount'] . '</ram:GrandTotalAmount>', $xml );
	}

	/**
	 * Route WooCommerce's log to a logger the test can read.
	 *
	 * @return \WC_Logger A logger with a public `logged` list.
	 */
	private function capture_log(): \WC_Logger {
		$logger = new class() extends \WC_Logger {
			/**
			 * What was logged.
			 *
			 * @var array<int, array{level: string, message: string, context: array<string, mixed>}>
			 */
			public array $logged = array();

			/**
			 * Keep the entry instead of writing it.
			 *
			 * @param string               $level   Level.
			 * @param string               $message Message.
			 * @param array<string, mixed> $context Context.
			 */
			public function log( $level, $message, $context = array() ) {
				$this->logged[] = compact( 'level', 'message', 'context' );
			}
		};
		add_filter( 'woocommerce_logging_class', static fn() => $logger );
		return $logger;
	}

	/**
	 * An order with its invoice issued.
	 */
	private function issued_order(): \WC_Order {
		$order = $this->order();
		$this->assertIsArray( Documents::issue( $order ) );
		return $this->fresh( $order );
	}

	/**
	 * An order billed to Erika Mustermann for two notebooks.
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
	 * Delete a folder and everything in it.
	 *
	 * @param string $dir The folder.
	 */
	private function remove_dir( string $dir ): void {
		if ( is_file( $dir ) ) {
			wp_delete_file( $dir );
			return;
		}
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$this->remove_dir( $dir . '/' . $entry );
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
