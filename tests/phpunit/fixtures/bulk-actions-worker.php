<?php
/**
 * Worker for BulkActionsTest: a fresh PHP process that registers the bulk actions, renders the notice on the orders
 * list, and prints `NOTICE <text>` and `VENDOR <yes|no>` (whether vendor-prefixed/autoload.php was loaded), so no
 * other test's loading counts.
 *
 * Usage: php bulk-actions-worker.php <wp-tests-config.php> <table prefix>
 *
 * @package Performant\PdfInvoices
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress reads $table_prefix and $wp_filter by these names.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output read by the test.

if ( 'cli' !== PHP_SAPI || $argc < 3 ) {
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

// Load WooCommerce and this plugin as the test bootstrap does.
$wp_filter['muplugins_loaded'][10][] = array(
	'function'      => static function () {
		require WP_PLUGIN_DIR . '/woocommerce/woocommerce.php';
		require dirname( __DIR__, 3 ) . '/performant-pdf-invoices.php';
	},
	'accepted_args' => 0,
);

require ABSPATH . 'wp-settings.php';

// The notice is read for the current user; this process has its own connection, so it stores and removes its own.
const PERFPDF_WORKER_USER = 1;

require_once ABSPATH . 'wp-admin/includes/admin.php';
wp_set_current_user( PERFPDF_WORKER_USER );
update_user_meta( PERFPDF_WORKER_USER, Performant\PdfInvoices\Admin\BulkActions::NOTICE, 'Saved for the list.' );
set_current_screen( 'edit-shop_order' );

ob_start();
( new Performant\PdfInvoices\Admin\BulkActions() )->register();
apply_filters( 'bulk_actions-edit-shop_order', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- core's hook.
do_action( 'admin_notices' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
$perfpdf_html = (string) ob_get_clean();

delete_user_meta( PERFPDF_WORKER_USER, Performant\PdfInvoices\Admin\BulkActions::NOTICE );

$perfpdf_vendor = in_array( realpath( dirname( __DIR__, 3 ) . '/vendor-prefixed/autoload.php' ), array_map( 'realpath', get_included_files() ), true );
echo 'NOTICE ', wp_strip_all_tags( $perfpdf_html ), "\n";
echo 'VENDOR ', $perfpdf_vendor ? 'yes' : 'no', "\n";
