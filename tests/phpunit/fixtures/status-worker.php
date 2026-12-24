<?php
/**
 * Worker for StatusScreenTest: a fresh PHP process that renders the Status tab (or, with `settings`, the
 * Settings tab, or with `slips` the packing slip list alone, or with `failures` the Failures section alone) and prints `ROWS <n>` and `VENDOR <yes|no>` (whether vendor-prefixed/autoload.php was loaded),
 * so no other test's loading counts.
 *
 * With `queue-absent` the worker loads no WooCommerce, so the Status queue section runs without Action Scheduler (#166).
 *
 * Usage: php status-worker.php <wp-tests-config.php> <table prefix> [status|settings|slips|failures|queue-absent]
 *
 * @package Performant\PdfInvoices
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress reads $table_prefix and $wp_filter by these names.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output read by the test.

if ( 'cli' !== PHP_SAPI || $argc < 3 ) {
	exit( 2 );
}

list( , $perfpdf_config, $perfpdf_prefix ) = $argv;
$perfpdf_tab                               = $argv[3] ?? 'status';

require $perfpdf_config;
$table_prefix = $perfpdf_prefix;

// What the WordPress test suite sets for a CLI request.
$_SERVER['HTTP_HOST']       = WP_TESTS_DOMAIN;
$_SERVER['SERVER_NAME']     = WP_TESTS_DOMAIN;
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['PHP_SELF']        = '/index.php';

// Load WooCommerce and this plugin as the test bootstrap does: the test database activates no plugin. The
// queue-absent tab loads no WooCommerce, so Action Scheduler is not there either.
$wp_filter['muplugins_loaded'][10][] = array(
	'function'      => static function () use ( $perfpdf_tab ) {
		if ( 'queue-absent' !== $perfpdf_tab ) {
			require WP_PLUGIN_DIR . '/woocommerce/woocommerce.php';
		}
		require dirname( __DIR__, 3 ) . '/performant-pdf-invoices.php';
	},
	'accepted_args' => 0,
);

require ABSPATH . 'wp-settings.php';

ob_start();
if ( 'settings' === $perfpdf_tab ) {
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	$users = get_users(
		array(
			'role'   => 'administrator',
			'number' => 1,
		)
	);
	wp_set_current_user( $users ? $users[0]->ID : 1 );
	$GLOBALS['title'] = 'PDF Invoices';
	$perfpdf_screen   = new Performant\PdfInvoices\Admin\SettingsScreen();
	$perfpdf_screen->register_setting();
	$perfpdf_screen->render();
} elseif ( 'failures' === $perfpdf_tab ) {
	Performant\PdfInvoices\Admin\StatusFailures::render( 1 );
} elseif ( 'slips' === $perfpdf_tab ) {
	( new Performant\PdfInvoices\Admin\StatusScreen() )->packing_slips( 1, 1 );
} elseif ( 'queue-absent' === $perfpdf_tab ) {
	Performant\PdfInvoices\Admin\StatusQueue::render();
	echo "RETURNED\n";
} else {
	( new Performant\PdfInvoices\Admin\StatusScreen() )->render( 1 );
}
$perfpdf_html = (string) ob_get_clean();

$perfpdf_vendor = in_array( realpath( dirname( __DIR__, 3 ) . '/vendor-prefixed/autoload.php' ), array_map( 'realpath', get_included_files() ), true );
echo 'ROWS ', substr_count( $perfpdf_html, '<tr><td>' ), "\n";
echo 'FORM ', substr_count( $perfpdf_html, 'action="options.php"' ), "\n";
echo 'VENDOR ', $perfpdf_vendor ? 'yes' : 'no', "\n";
if ( 'queue-absent' === $perfpdf_tab ) {
	echo 'HTML ', wp_json_encode( $perfpdf_html ), "\n";
}
