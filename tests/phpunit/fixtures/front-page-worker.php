<?php
/**
 * Worker for PdfTest's front-page test: a fresh PHP process that boots WordPress with the plugin, serves the
 * front page, and says whether the PDF libraries were loaded (SPEC Must never 6).
 *
 * Usage: php front-page-worker.php <wp-tests-config.php> <table prefix> <multisite: 0|1>
 *
 * @package Performant\PdfInvoices
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound, WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress reads these globals and constants by name.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output read by the test.

if ( 'cli' !== PHP_SAPI || 4 !== $argc ) {
	exit( 2 );
}

list( , $perfpdf_config, $perfpdf_prefix, $perfpdf_multisite ) = $argv;

require $perfpdf_config;
$table_prefix = $perfpdf_prefix;

$_SERVER['HTTP_HOST']       = WP_TESTS_DOMAIN;
$_SERVER['SERVER_NAME']     = WP_TESTS_DOMAIN;
$_SERVER['SERVER_PORT']     = '80';
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['REQUEST_URI']     = '/';
$_SERVER['SCRIPT_NAME']     = '/index.php';
$_SERVER['PHP_SELF']        = '/index.php';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';

if ( '1' === $perfpdf_multisite ) {
	// As the WordPress test suite's bootstrap sets up its multisite run.
	define( 'MULTISITE', true );
	define( 'SUBDOMAIN_INSTALL', false );
	define( 'DOMAIN_CURRENT_SITE', WP_TESTS_DOMAIN );
	define( 'PATH_CURRENT_SITE', '/' );
	define( 'SITE_ID_CURRENT_SITE', 1 );
	define( 'BLOG_ID_CURRENT_SITE', 1 );
	$base = '/';
}

// Load the plugin as the tests' bootstrap does: on muplugins_loaded, before any other plugin code runs, after
// WooCommerce when the stack has it (the plugin boots only with WooCommerce).
$wp_filter = array(
	'muplugins_loaded' => array(
		10 => array(
			'perfpdf' => array(
				'function'      => static function () {
					$woocommerce = WP_PLUGIN_DIR . '/woocommerce/woocommerce.php';
					if ( file_exists( $woocommerce ) ) {
						require $woocommerce;
					}
					require dirname( __DIR__, 3 ) . '/performant-pdf-invoices.php';
				},
				'accepted_args' => 1,
			),
		),
	),
);

define( 'WP_USE_THEMES', true );
require ABSPATH . 'wp-settings.php';
echo 'booted: ', did_action( 'perfpdf_loaded' ) ? 'yes' : 'no', "\n";

// The request as index.php serves it; the test install may have no theme to print, so the output is not checked.
ob_start();
wp();
require ABSPATH . WPINC . '/template-loader.php';
ob_end_clean();

echo 'front page: ', ( did_action( 'template_redirect' ) && is_front_page() ) ? 'yes' : 'no', "\n";
echo 'einvoice: ', implode( ',', array_map( 'basename', array_filter( get_included_files(), static fn( $f ) => str_contains( $f, '/src/Einvoice/' ) ) ) ), "\n";
echo 'libraries: ', in_array( realpath( dirname( __DIR__, 3 ) . '/vendor-prefixed/autoload.php' ), array_map( 'realpath', get_included_files() ), true ) ? 'yes' : 'no', "\n";
