<?php
/**
 * Plugin Name:       Performant PDF Invoices for WooCommerce
 * Description:       PDF invoices and packing slips for WooCommerce that don't break on update: issued invoices never change and a failed PDF never delays an order email.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-pdf-invoices
 * Requires Plugins:  woocommerce
 * WC requires at least: 11.2
 * WC tested up to:   11.3
 *
 * @package Performant\PdfInvoices
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFPDF_VERSION', '0.1.0' );
define( 'PERFPDF_FILE', __FILE__ );
define( 'PERFPDF_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\PdfInvoices\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\PdfInvoices\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\PdfInvoices\Autoloader::register( __DIR__ . '/src' );

register_activation_hook( __FILE__, array( Performant\PdfInvoices\Plugin::class, 'activate' ) );
// A new site of a network gets its sequence table here, after core's own tables (priority 10). Hooked at load,
// not in Plugin::boot(), so it holds without WooCommerce too; the class loads only when a site is made.
add_action( 'wp_initialize_site', array( Performant\PdfInvoices\Plugin::class, 'initialize_site' ), 11 );
register_deactivation_hook( __FILE__, array( Performant\PdfInvoices\Plugin::class, 'deactivate' ) );

// WooCommerce reads these before it initialises, so they can't wait for Plugin::boot(). We add nothing to
// checkout (SPEC Must never 6), so block checkout is compatible by construction; order data goes through the
// CRUD API, so HPOS is too.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PERFPDF_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PERFPDF_FILE, true );
		}
	}
);

// Boots only when WooCommerce is active at the minimum version; WC_VERSION is defined by plugins_loaded.
add_action( 'plugins_loaded', array( Performant\PdfInvoices\Requirements::class, 'boot' ) );
