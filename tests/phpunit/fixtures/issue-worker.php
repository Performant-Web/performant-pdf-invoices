<?php
/**
 * Worker for DocumentsTest's two-process test: a separate PHP process, with its own database connection,
 * that issues the invoice for one order and prints `RESULT <number>`, or `ERROR <code>`.
 *
 * Usage: php issue-worker.php <wp-tests-config.php> <table prefix> <order id> <start at (unix time)>
 *
 * @package Performant\PdfInvoices
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress reads $table_prefix and $wp_filter by these names.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output read by the test.

if ( 'cli' !== PHP_SAPI || 5 !== $argc ) {
	exit( 2 );
}

list( , $perfpdf_config, $perfpdf_prefix, $perfpdf_order_id, $perfpdf_start_at ) = $argv;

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

$perfpdf_order = wc_get_order( (int) $perfpdf_order_id );
if ( ! $perfpdf_order instanceof WC_Order ) {
	echo "ERROR no_order\n";
	exit( 1 );
}

// Start together, so the workers really overlap.
while ( microtime( true ) < (float) $perfpdf_start_at ) {
	usleep( 1000 );
}

$perfpdf_result = Performant\PdfInvoices\Documents::issue( $perfpdf_order );
if ( is_wp_error( $perfpdf_result ) ) {
	echo 'ERROR ', $perfpdf_result->get_error_code(), ': ', $perfpdf_result->get_error_message(), "\n";
	exit( 1 );
}
echo 'RESULT ', $perfpdf_result['number'], "\n";
