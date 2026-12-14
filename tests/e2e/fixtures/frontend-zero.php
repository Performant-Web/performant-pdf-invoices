<?php
/**
 * Test-only content for tests/e2e/org/frontend-zero.spec.ts (performant-pdf-invoices#63), run with
 * `wp eval-file … setup|teardown` while our plugin is active.
 *
 * Setup makes a customer, a simple product and a completed order of that product for that customer, and
 * issues the order's invoice through Documents::issue(). It prints JSON: the logged-out URLs (home, shop,
 * the product, the cart), the customer's URLs (My Account → Orders, View order), the URL that puts the
 * product in a cart, and the customer's logged-in cookie, so the spec can browse as that customer.
 * Teardown removes what setup made, and puts WooCommerce's "coming soon" mode back as it was.
 *
 * @package Performant\PdfInvoices
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- runs in wp eval-file's scope, test-only.

$perfpdf_made = 'perfpdf_e2e_frontend_zero';
$perfpdf_soon = 'perfpdf_e2e_frontend_zero_coming_soon';
$perfpdf_mode = $args[0] ?? '';

// WooCommerce's "coming soon" mode hides the store from logged-out visitors; the spec shops logged out.
if ( 'setup' === $perfpdf_mode && false === get_option( $perfpdf_soon ) ) {
	update_option( $perfpdf_soon, get_option( 'woocommerce_coming_soon', 'no' ) );
	update_option( 'woocommerce_coming_soon', 'no' );
} elseif ( 'teardown' === $perfpdf_mode && false !== get_option( $perfpdf_soon ) ) {
	update_option( 'woocommerce_coming_soon', get_option( $perfpdf_soon ) );
	delete_option( $perfpdf_soon );
}

// Whatever an earlier run made goes first, so setup never leaves two sets behind.
$perfpdf_old = get_option( $perfpdf_made );
if ( is_array( $perfpdf_old ) ) {
	$perfpdf_old_order = wc_get_order( (int) ( $perfpdf_old['order'] ?? 0 ) );
	if ( $perfpdf_old_order ) {
		$perfpdf_old_order->delete( true );
	}
	$perfpdf_old_product = wc_get_product( (int) ( $perfpdf_old['product'] ?? 0 ) );
	if ( $perfpdf_old_product ) {
		$perfpdf_old_product->delete( true );
	}
	if ( ! empty( $perfpdf_old['customer'] ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( (int) $perfpdf_old['customer'] );
	}
	delete_option( $perfpdf_made );
}

if ( 'setup' !== $perfpdf_mode ) {
	return;
}

// The admin request's memory limit: the dev site's WP-CLI starts at ~110 MB of its 128 MB, and the
// customer's emails (new account, order completed) inline their CSS (as tests/e2e/utils/orders.ts does).
wp_raise_memory_limit( 'admin' );

// Each ID is recorded as soon as it exists, so a setup that fails halfway still leaves teardown all it made.
$perfpdf_record_made = static function ( string $key, int $id ) use ( $perfpdf_made ): void {
	update_option( $perfpdf_made, array( $key => $id ) + (array) get_option( $perfpdf_made, array() ), false );
};

$perfpdf_customer_id = wc_create_new_customer( 'perfpdf-frontend-zero-' . time() . '@example.com', '', wp_generate_password( 24 ) );
if ( is_wp_error( $perfpdf_customer_id ) ) {
	WP_CLI::error( $perfpdf_customer_id->get_error_message() );
}
$perfpdf_record_made( 'customer', $perfpdf_customer_id );

$perfpdf_product = new WC_Product_Simple();
$perfpdf_product->set_name( 'perfpdf e2e frontend-zero product' );
$perfpdf_product->set_status( 'publish' );
$perfpdf_product->set_regular_price( '10' );
$perfpdf_product_id = $perfpdf_product->save();
$perfpdf_record_made( 'product', $perfpdf_product_id );

$perfpdf_order = wc_create_order( array( 'customer_id' => $perfpdf_customer_id ) );
$perfpdf_record_made( 'order', $perfpdf_order->get_id() );
$perfpdf_order->add_product( wc_get_product( $perfpdf_product_id ), 1 );
$perfpdf_order->set_billing_first_name( 'Frontend' );
$perfpdf_order->set_billing_last_name( 'Zero' );
$perfpdf_order->set_billing_email( 'perfpdf-frontend-zero@example.com' );
$perfpdf_order->calculate_totals();
$perfpdf_order->set_status( 'completed' );
$perfpdf_order->save();

$perfpdf_record = Performant\PdfInvoices\Documents::issue( wc_get_order( $perfpdf_order->get_id() ) );
if ( is_wp_error( $perfpdf_record ) ) {
	WP_CLI::error( 'Documents::issue(): ' . $perfpdf_record->get_error_message() );
}

// The customer's logged-in cookie, as wp_set_auth_cookie() would set it; WP-CLI can't send headers.
$perfpdf_expires = time() + DAY_IN_SECONDS;
$perfpdf_token   = WP_Session_Tokens::get_instance( $perfpdf_customer_id )->create( $perfpdf_expires );

echo wp_json_encode(
	array(
		'urls'      => array(
			'home'       => home_url( '/' ),
			'shop'       => wc_get_page_permalink( 'shop' ),
			'product'    => get_permalink( $perfpdf_product_id ),
			'cart'       => wc_get_cart_url(),
			'orders'     => wc_get_account_endpoint_url( 'orders' ),
			'view-order' => wc_get_endpoint_url( 'view-order', (string) $perfpdf_order->get_id(), wc_get_page_permalink( 'myaccount' ) ),
		),
		'addToCart' => add_query_arg( 'add-to-cart', $perfpdf_product_id, home_url( '/' ) ),
		'invoice'   => (string) $perfpdf_record['formatted'],
		'cookie'    => array(
			'name'  => LOGGED_IN_COOKIE,
			'value' => wp_generate_auth_cookie( $perfpdf_customer_id, $perfpdf_expires, 'logged_in', $perfpdf_token ),
		),
	)
);
