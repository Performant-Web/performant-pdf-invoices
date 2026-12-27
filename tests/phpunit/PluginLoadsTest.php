<?php
/**
 * Smoke test: the plugin bootstraps inside WordPress.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Plugin;
use Performant\PdfInvoices\Requirements;
use Performant\PdfInvoices\Settings;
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

	/**
	 * SPEC §8, Must never 6 (#112): on a front-end request (not admin, not cron), booting the plugin from its
	 * plugins_loaded callback runs no query.
	 */
	public function test_boot_on_a_front_end_request_runs_no_query() {
		global $wpdb;
		$this->assertFalse( is_admin() );
		$this->assertFalse( wp_doing_cron() );
		$booted = new \ReflectionProperty( Plugin::class, 'booted' );
		$booted->setAccessible( true );
		$booted->setValue( null, false );

		$before = $wpdb->num_queries;
		Requirements::boot();
		$after = $wpdb->num_queries;

		$this->assertTrue( $booted->getValue() );
		$this->assertSame( 0, $after - $before );
	}

	/**
	 * F10: a front-end page load includes nothing under src/Einvoice/.
	 */
	public function test_a_front_end_request_includes_no_einvoice_file() {
		$files = get_included_files();
		Requirements::boot();
		$loaded = array_filter( array_diff( get_included_files(), $files ), static fn( $file ) => str_contains( str_replace( '\\', '/', $file ), '/src/Einvoice/' ) );
		$this->assertSame( array(), array_values( $loaded ) );
	}

	/**
	 * #108: WordPress runs wp_default_autoload_value for any option added without an explicit autoload, so
	 * another plugin's add_option() on a front-end request must not load Settings.php to answer it.
	 */
	public function test_another_plugins_option_does_not_load_settings() {
		$this->assertFalse( is_admin() );
		$this->assertFalse( PERFPDF_TESTS_SETTINGS_AT_BOOT, 'Booting (and WooCommerce adding its options) loaded Settings.php' );
		$loaded_before = class_exists( Settings::class, false );

		add_option( 'some_other_option', 'x' );

		if ( ! $loaded_before ) {
			$this->assertFalse( class_exists( Settings::class, false ) );
		}
		// The other option keeps the autoload value WordPress would give it without our filter.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the autoload column has no API.
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'some_other_option' ) );
		remove_filter( 'wp_default_autoload_value', array( Plugin::class, 'settings_autoload' ) );
		$this->assertSame( wp_determine_option_autoload_value( 'some_other_option', 'x', 'x', null ), $autoload );
		$this->assertSame( 'x', Plugin::settings_autoload( 'x', 'some_other_option' ) );
		$this->assertNull( Plugin::settings_autoload( null, 'some_other_option' ) );
		$this->assertFalse( Plugin::settings_autoload( null, Plugin::SETTINGS_OPTION ) );
	}

	public function test_the_autoload_filter_names_no_class_but_plugin() {
		global $wp_filter;
		foreach ( $wp_filter['wp_default_autoload_value']->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];
				if ( is_array( $function ) && is_string( $function[0] ) && str_starts_with( $function[0], 'Performant\\PdfInvoices\\' ) ) {
					$this->assertSame( array( Plugin::class, 'settings_autoload' ), $function );
				}
			}
		}
	}
}
