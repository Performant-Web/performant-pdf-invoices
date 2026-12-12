<?php
/**
 * Smoke test: the plugin bootstraps inside WordPress.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Plugin;
use WP_UnitTestCase;

/**
 * Covers the bootstrap file.
 */
class PluginLoadsTest extends WP_UnitTestCase {

	public function test_constants_are_defined() {
		$this->assertTrue( defined( 'PERFPDF_VERSION' ) );
		$this->assertTrue( defined( 'PERFPDF_FILE' ) );
		$this->assertTrue( defined( 'PERFPDF_DIR' ) );
		$this->assertFileExists( PERFPDF_FILE );
	}

	public function test_version_constant_matches_the_header() {
		$data = get_plugin_data( PERFPDF_FILE, false, false );
		$this->assertSame( $data['Version'], PERFPDF_VERSION );
	}

	public function test_classes_autoload() {
		$this->assertTrue( class_exists( Plugin::class ) );
	}

	public function test_boot_runs_once() {
		Plugin::boot();
		$this->assertSame( 1, did_action( 'perfpdf_loaded' ) );
	}
}
