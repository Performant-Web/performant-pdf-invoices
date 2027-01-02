<?php
/**
 * PHPUnit bootstrap: loads the WordPress test suite (wp-env tests-cli sets WP_TESTS_DIR) and the plugin.
 *
 * @package Performant\PdfInvoices
 */

$perfpdf_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $perfpdf_tests_dir ) {
	$perfpdf_tests_dir = '/wordpress-phpunit';
}

if ( ! file_exists( $perfpdf_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WordPress test suite not found in {$perfpdf_tests_dir}. Run the tests inside wp-env (see CLAUDE.md).\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

// The WordPress test suite reads this exact name.
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

require_once $perfpdf_tests_dir . '/includes/functions.php';
require_once __DIR__ . '/accessible.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		// WooCommerce, when the stack has it (bin/dev's WOOCOMMERCE=on); tests that need it skip without it.
		$woocommerce = WP_PLUGIN_DIR . '/woocommerce/woocommerce.php';
		if ( file_exists( $woocommerce ) ) {
			require $woocommerce;
		}
		require dirname( __DIR__, 2 ) . '/performant-pdf-invoices.php';
	}
);

// WooCommerce's tables in the test database, as its own test suite installs them.
tests_add_filter(
	'setup_theme',
	static function () {
		if ( ! class_exists( 'WC_Install' ) ) {
			return;
		}
		WC_Install::install();
		// HPOS on and the posts sync off, as on a new store: orders live only in WooCommerce's tables.
		wc_get_container()->get( Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
		update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		// Pick up the roles and capabilities WooCommerce just added.
		$GLOBALS['wp_roles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_roles();
	}
);

require $perfpdf_tests_dir . '/includes/bootstrap.php';

// Whether booting loaded the PDF libraries (SPEC Must never 6), recorded before any test makes a PDF.
define( 'PERFPDF_TESTS_LIBRARIES_AT_BOOT', class_exists( 'Performant\\PdfInvoices\\Vendor\\Dompdf\\Dompdf', false ) || in_array( PERFPDF_DIR . '/vendor-prefixed/autoload.php', get_included_files(), true ) );

// Whether booting loaded Settings.php: WooCommerce adds options during setup, so #108 shows here (SPEC §7).
define( 'PERFPDF_TESTS_SETTINGS_AT_BOOT', class_exists( 'Performant\\PdfInvoices\\Settings', false ) );

// get_plugin_data() for the header tests.
require_once ABSPATH . 'wp-admin/includes/plugin.php';
