<?php
/**
 * Worker for EinvoiceAttachmentTest: a fresh PHP process that boots WordPress with the plugin and WooCommerce,
 * moves an order to processing with attach_einvoice off (mail caught by pre_wp_mail), and prints the attachment
 * names and the src/Einvoice/ files loaded (SPEC §5.6, F11). Cleans up what it made.
 *
 * Usage: php einvoice-email-worker.php <wp-tests-config.php> <table prefix> <multisite: 0|1>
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

define( 'WP_USE_THEMES', false );
require ABSPATH . 'wp-settings.php';

if ( ! class_exists( 'WooCommerce' ) || ! did_action( 'perfpdf_loaded' ) ) {
	echo "NOBOOT\n";
	exit( 0 );
}

$perfpdf_names = array();
add_filter(
	'pre_wp_mail',
	static function ( $result, $atts ) use ( &$perfpdf_names ) {
		if ( 'erika@example.com' === $atts['to'] ) {
			$perfpdf_names = array_map( 'basename', array_map( 'strval', (array) $atts['attachments'] ) );
		}
		return true;
	},
	10,
	2
);
WC()->mailer();

$perfpdf_country = get_option( 'woocommerce_default_country' );
update_option( 'woocommerce_default_country', 'DE:BE' ); // Factur-X needs the seller's country.
$perfpdf_order = wc_create_order();
$perfpdf_order->set_address(
	array(
		'first_name' => 'Erika',
		'last_name'  => 'Mustermann',
		'address_1'  => 'Hafenstr. 9',
		'postcode'   => '20457',
		'city'       => 'Hamburg',
		'country'    => 'DE',
		'email'      => 'erika@example.com',
	),
	'billing'
);
$perfpdf_item = new WC_Order_Item_Product();
$perfpdf_item->set_props(
	array(
		'name'     => 'Notebook',
		'quantity' => 2,
		'subtotal' => 20,
		'total'    => 20,
	)
);
$perfpdf_order->add_item( $perfpdf_item );
$perfpdf_order->calculate_totals( false );
$perfpdf_order->save();
do_action( 'woocommerce_checkout_order_processed', $perfpdf_order->get_id(), array(), $perfpdf_order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's checkout action. The request that places an order may print its invoice.
$perfpdf_order->update_status( 'processing' );

$perfpdf_loaded = array();
foreach ( get_included_files() as $perfpdf_file ) {
	if ( str_contains( $perfpdf_file, '/src/Einvoice/' ) ) {
		$perfpdf_loaded[] = basename( $perfpdf_file );
	}
}
sort( $perfpdf_loaded );
echo 'MAIL ', implode( ',', $perfpdf_names ), "\n";
echo 'EINVOICE ', implode( ',', $perfpdf_loaded ), "\n";

$perfpdf_order->delete( true );
$wpdb->query( 'DELETE FROM ' . Performant\PdfInvoices\Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
Performant\PdfInvoices\Automation::clean_up();
update_option( 'woocommerce_default_country', $perfpdf_country );
