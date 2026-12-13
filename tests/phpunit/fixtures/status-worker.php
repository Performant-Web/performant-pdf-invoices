<?php
/**
 * Worker for StatusScreenTest: a fresh PHP process that renders the Status tab and prints `ROWS <n>` and
 * `VENDOR <yes|no>` (whether vendor-prefixed/autoload.php was loaded), so no other test's loading counts.
 *
 * Usage: php status-worker.php <wp-tests-config.php> <table prefix>
 *
 * @package Performant\PdfInvoices
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress reads $table_prefix and $wp_filter by these names.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output read by the test.

if ( 'cli' !== PHP_SAPI || 3 !== $argc ) {
	exit( 2 );
}

list( , $perfpdf_config, $perfpdf_prefix ) = $argv;

require $perfpdf_config;
$table_prefix = $perfpdf_prefix;

// What the WordPress test suite sets for a CLI request.
$_SERVER['HTTP_HOST']       = WP_TESTS_DOMAIN;
$_SERVER['SERVER_NAME']     = WP_TESTS_DOMAIN;
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['PHP_SELF']        = '/index.php';

// Load WooCommerce and this plugin as the test bootstrap does: the test database activates no plugin.
$wp_filter['muplugins_loaded'][10][] = array(
	'function'      => static function () {
		require WP_PLUGIN_DIR . '/woocommerce/woocommerce.php';
		require dirname( __DIR__, 3 ) . '/performant-pdf-invoices.php';
	},
	'accepted_args' => 0,
);

require ABSPATH . 'wp-settings.php';

ob_start();
( new Performant\PdfInvoices\Admin\StatusScreen() )->render( 1 );
$perfpdf_html = (string) ob_get_clean();

$perfpdf_vendor = in_array( realpath( dirname( __DIR__, 3 ) . '/vendor-prefixed/autoload.php' ), array_map( 'realpath', get_included_files() ), true );
echo 'ROWS ', substr_count( $perfpdf_html, '<tr><td>' ), "\n";
echo 'VENDOR ', $perfpdf_vendor ? 'yes' : 'no', "\n";
