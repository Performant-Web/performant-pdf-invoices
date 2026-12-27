<?php
/**
 * Copy diagnostics, part 3: PDF Invoices' facts in Site Health → Info (#50; CORE C8).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Admin\SiteHealthInfo;
use Performant\PdfInvoices\Diagnostics;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Plugin;
use Performant\PdfInvoices\Sequence;
use Performant\PdfInvoices\Settings;
use ReflectionProperty;
use WP_UnitTestCase;

/**
 * Covers src/Admin/SiteHealthInfo.php and its hook in src/Plugin.php.
 *
 * Documents::issue() commits the suite's open transaction (see DocumentsTest), so tear_down() deletes the orders.
 */
class SiteHealthInfoTest extends WP_UnitTestCase {

	private const SECTIONS = array( 'settings', 'documents', 'pdf_engine', 'template_overrides', 'problems' );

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

	public function tear_down() {
		global $wpdb;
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
		$this->order_ids = array();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_the_section_has_one_field_per_line_of_the_plugins_five_sections() {
		$info    = SiteHealthInfo::add( array( 'wp-core' => array( 'fields' => array() ) ) );
		$section = $info[ SiteHealthInfo::KEY ];

		$this->assertArrayHasKey( 'wp-core', $info, 'Core sections are kept.' );
		$this->assertSame( 'Performant PDF Invoices', $section['label'] );
		$this->assertStringContainsString( 'copy the full diagnostics from', $section['description'] );
		$this->assertStringContainsString( 'href="' . esc_url( admin_url( 'admin.php?page=perfpdf&tab=support' ) ) . '"', $section['description'] );

		// The same lines as the block's last five sections, in order.
		$expected = array();
		foreach ( $this->block_sections( Diagnostics::text() ) as $lines ) {
			foreach ( $lines as $line ) {
				$expected[] = $line;
			}
		}
		$values = array();
		foreach ( $section['fields'] as $key => $field ) {
			$this->assertMatchesRegularExpression( '/^(' . implode( '|', self::SECTIONS ) . ')_[a-z0-9_]+$/', $key );
			$this->assertSame( $field['value'], $field['debug'], 'English values in an English site.' );
			$values[] = str_starts_with( $key, 'problems_' ) ? $field['value'] : $field['label'] . ': ' . $field['value'];
		}
		$this->assertSame( $expected, $values );

		$this->assertSame( 'files', $section['fields']['settings_storage']['value'] );
		$this->assertSame( 'Storage', $section['fields']['settings_storage']['label'] );
		$this->assertSame( 'present', $section['fields']['documents_sequence_table']['value'] );
		$this->assertSame( 'off', $section['fields']['settings_background_pdfs']['value'] );
		$this->assertSame( 'off', $section['fields']['settings_e_invoice_attachment']['value'] );
		$this->assertSame( 'off', $section['fields']['settings_e_invoice_attachment']['debug'] );
		$this->assertArrayHasKey( 'documents_recent_print_median', $section['fields'] );
		$this->assertArrayHasKey( 'pdf_engine_dompdf', $section['fields'] );
		$this->assertArrayHasKey( 'template_overrides_invoice', $section['fields'] );
	}

	public function test_no_value_holds_an_email_or_a_url() {
		$this->requires_woocommerce();
		update_option(
			Settings::OPTION,
			array(
				'shop_name' => 'Zoe Zimmermann Handmade https://zoe.example.org/shop',
				'tax_id'    => 'DE123456789',
				'prefix'    => 'zoe@example.com-',
			)
		);
		$order = wc_create_order();
		$order->set_billing_email( 'zoe@example.com' );
		$order->save();
		$this->order_ids[] = $order->get_id();
		$this->assertIsArray( Documents::issue( $order ) );

		$section = SiteHealthInfo::add( array() )[ SiteHealthInfo::KEY ];

		foreach ( $section['fields'] as $key => $field ) {
			foreach ( array( 'label', 'value', 'debug' ) as $part ) {
				$text = (string) $field[ $part ];
				$this->assertStringNotContainsString( '@', $text, $key );
				$this->assertStringNotContainsString( 'Zimmermann', $text, $key );
				$this->assertStringNotContainsString( 'DE123456789', $text, $key );
				$this->assertDoesNotMatchRegularExpression( '#https?://#i', $text, $key );
			}
		}
		$this->assertSame( 'set', $section['fields']['settings_shop_name']['value'] );
		$this->assertSame( 'set', $section['fields']['settings_tax_id']['value'] );
		$this->assertSame( 1, $section['fields']['documents_orders_with_an_invoice']['value'] + 0 );
	}

	public function test_without_the_sequence_table_the_section_still_builds_and_says_missing() {
		global $wpdb;
		// Drop the real table, not the test suite's temporary stand-in.
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		$wpdb->query( 'DROP TABLE ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		try {
			$section = SiteHealthInfo::add( array() )[ SiteHealthInfo::KEY ];
		} finally {
			Sequence::install();
		}

		$this->assertSame( 'missing', $section['fields']['documents_sequence_table']['value'] );
		$this->assertNotSame( 'None', $section['fields']['problems_1']['value'] );
	}

	public function test_the_filter_is_not_added_on_a_front_end_request() {
		// The test stack boots the plugin as a front-end request.
		$this->assertFalse( is_admin() );
		$this->assertFalse( has_filter( 'debug_information', array( SiteHealthInfo::class, 'add' ) ) );
	}

	public function test_the_filter_is_added_in_the_admin() {
		$booted = new ReflectionProperty( Plugin::class, 'booted' );
		$booted->setAccessible( true );
		set_current_screen( 'dashboard' );
		$booted->setValue( null, false );
		try {
			Plugin::boot();
		} finally {
			$booted->setValue( null, true );
		}

		$this->assertSame( 10, has_filter( 'debug_information', array( SiteHealthInfo::class, 'add' ) ) );
	}

	/**
	 * The lines of the block's last five sections (the plugin's own), by section.
	 *
	 * @param string $text The block.
	 * @return array<int, string[]>
	 */
	private function block_sections( string $text ): array {
		$sections = array();
		foreach ( preg_split( '/^-- .+ --$/m', $text ) as $part ) {
			$lines      = array_values( array_filter( explode( "\n", trim( $part ) ), static fn( $l ) => '' !== $l && ! str_starts_with( $l, '=== ' ) ) );
			$sections[] = $lines;
		}
		return array_slice( $sections, -5 );
	}

	/**
	 * Skip a test that needs orders when the stack has no WooCommerce.
	 */
	private function requires_woocommerce(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed in this stack.' );
		}
	}
}
