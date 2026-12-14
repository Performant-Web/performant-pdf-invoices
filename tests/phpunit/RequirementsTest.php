<?php
/**
 * Requirement checks: PHP 8.0+ and WordPress 6.8+ (DECISIONS.md row 29), WooCommerce one release line back (SPEC §9).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Requirements;
use WP_UnitTestCase;

/**
 * Covers Requirements::unmet().
 */
class RequirementsTest extends WP_UnitTestCase {

	public function test_minimums_match_the_spec() {
		$this->assertSame( '8.0', Requirements::MIN_PHP );
		$this->assertSame( '6.8', Requirements::MIN_WP );
		// One release line back from the 11.3.x the dev stack installs (SPEC §9).
		$this->assertSame( '11.2', Requirements::MIN_WC );
	}

	public function test_supported_versions_have_no_unmet_requirements() {
		$this->assertSame( array(), Requirements::unmet( '8.0.0', '6.8', Requirements::MIN_WC ) );
		$this->assertSame( array(), Requirements::unmet( '8.5.1', '7.2-alpha-61000', '11.4.0-beta.1' ) );
	}

	public function test_old_php_is_reported() {
		$unmet = Requirements::unmet( '7.4.33', '6.8', Requirements::MIN_WC );
		$this->assertCount( 1, $unmet );
		$this->assertStringContainsString( '8.0', $unmet[0] );
	}

	public function test_old_wordpress_is_reported() {
		$unmet = Requirements::unmet( '8.3.0', '6.7.2', Requirements::MIN_WC );
		$this->assertCount( 1, $unmet );
		$this->assertStringContainsString( '6.8', $unmet[0] );
	}

	public function test_both_old_are_both_reported() {
		$this->assertCount( 2, Requirements::unmet( '7.4.0', '6.5', Requirements::MIN_WC ) );
	}

	public function test_are_met_agrees_with_unmet() {
		$this->assertTrue( Requirements::are_met( '8.0.0', '6.8-RC1' ) );
		$this->assertFalse( Requirements::are_met( '7.4.33', '6.8' ) );
		$this->assertFalse( Requirements::are_met( '8.3.0', '6.7.2' ) );
	}

	public function test_plugin_header_matches_the_minimums() {
		$data = get_plugin_data( PERFPDF_FILE, false, false );
		$this->assertSame( Requirements::MIN_PHP, $data['RequiresPHP'] );
		$this->assertSame( Requirements::MIN_WP, $data['RequiresWP'] );
	}

	public function test_missing_woocommerce_is_reported() {
		$unmet = Requirements::unmet( '8.3.0', '6.8', null );
		$this->assertSame( array( 'Performant PDF Invoices for WooCommerce needs WooCommerce 11.2 or newer.' ), $unmet );
	}

	public function test_old_woocommerce_is_reported() {
		$unmet = Requirements::unmet( '8.3.0', '6.8', '11.1.9' );
		$this->assertSame( array( 'Performant PDF Invoices for WooCommerce needs WooCommerce 11.2 or newer.' ), $unmet );
	}

	public function test_woocommerce_at_the_floor_is_met() {
		$this->assertSame( array(), Requirements::unmet( '8.3.0', '6.8', '11.2' ) );
		$this->assertSame( array(), Requirements::unmet( '8.3.0', '6.8', '11.2.0-rc.1' ) );
		$this->assertTrue( Requirements::woocommerce_is_met( '11.2.0' ) );
		$this->assertFalse( Requirements::woocommerce_is_met( null ) );
		$this->assertFalse( Requirements::woocommerce_is_met( '11.1.9' ) );
	}

	public function test_plugin_header_requires_woocommerce_at_the_floor() {
		$headers = get_file_data(
			PERFPDF_FILE,
			array(
				'requires_plugins' => 'Requires Plugins',
				'wc_requires'      => 'WC requires at least',
				'wc_tested'        => 'WC tested up to',
			)
		);
		$this->assertSame( 'woocommerce', $headers['requires_plugins'] );
		$this->assertSame( Requirements::MIN_WC, $headers['wc_requires'] );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+$/', $headers['wc_tested'] );
		$this->assertTrue( version_compare( $headers['wc_tested'], Requirements::MIN_WC, '>' ) );
	}
}
