<?php
/**
 * Test-only content for tests/e2e/checkout.spec.ts (performant-pdf-invoices#35), run with
 * `wp eval-file … setup|teardown|classic|block|bacs|cod`.
 *
 * Setup makes a customer with a billing address, a virtual product, a page with the classic [woocommerce_checkout]
 * shortcode, and enables the bank transfer gateway (an offline one: the order waits on hold). It prints JSON: the
 * product's add-to-cart URL, the cart and the two checkout pages, and the customer's logged-in cookie.
 * `classic` and `block` make that page or WooCommerce's own (block) checkout page the store's checkout page.
 * `bacs` and `cod` make bank transfer or Cash on delivery the only enabled gateway (COD leaves the order Processing).
 * Teardown removes what setup made and puts every option it changed back.
 *
 * @package Performant\PdfInvoices
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- runs in wp eval-file's scope, test-only.

$perfpdf_made    = 'perfpdf_e2e_checkout';
$perfpdf_mode    = $args[0] ?? '';
$perfpdf_options = array( 'woocommerce_coming_soon', 'woocommerce_bacs_settings', 'woocommerce_cod_settings', 'woocommerce_checkout_page_id' );
$perfpdf_state   = get_option( $perfpdf_made );

if ( 'classic' === $perfpdf_mode || 'block' === $perfpdf_mode ) {
	if ( ! is_array( $perfpdf_state ) ) {
		WP_CLI::error( 'Run setup first.' );
	}
	$perfpdf_page = 'classic' === $perfpdf_mode ? $perfpdf_state['page'] : $perfpdf_state['options']['woocommerce_checkout_page_id'];
	update_option( 'woocommerce_checkout_page_id', (int) $perfpdf_page );
	return;
}

if ( 'bacs' === $perfpdf_mode || 'cod' === $perfpdf_mode ) {
	if ( ! is_array( $perfpdf_state ) ) {
		WP_CLI::error( 'Run setup first.' );
	}
	// Only the chosen gateway is enabled, so the checkout selects it without the customer choosing.
	foreach ( array( 'bacs', 'cod' ) as $perfpdf_gateway ) {
		$perfpdf_option = "woocommerce_{$perfpdf_gateway}_settings";
		update_option( $perfpdf_option, array( 'enabled' => $perfpdf_gateway === $perfpdf_mode ? 'yes' : 'no' ) + (array) get_option( $perfpdf_option, array() ) );
	}
	return;
}

// Whatever an earlier run made goes first, so setup never leaves two sets behind.
if ( is_array( $perfpdf_state ) ) {
	// The orders the spec placed are the customer's.
	if ( ! empty( $perfpdf_state['customer'] ) ) {
		foreach ( wc_get_orders( array( 'customer_id' => (int) $perfpdf_state['customer'], 'limit' => -1 ) ) as $perfpdf_old ) {
			$perfpdf_old->delete( true );
		}
	}
	if ( ! empty( $perfpdf_state['product'] ) ) {
		$perfpdf_old = wc_get_product( (int) $perfpdf_state['product'] );
		if ( $perfpdf_old ) {
			$perfpdf_old->delete( true );
		}
	}
	if ( ! empty( $perfpdf_state['page'] ) ) {
		wp_delete_post( (int) $perfpdf_state['page'], true );
	}
	if ( ! empty( $perfpdf_state['customer'] ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( (int) $perfpdf_state['customer'] );
	}
	foreach ( (array) ( $perfpdf_state['options'] ?? array() ) as $perfpdf_key => $perfpdf_value ) {
		null === $perfpdf_value ? delete_option( $perfpdf_key ) : update_option( $perfpdf_key, $perfpdf_value );
	}
	delete_option( $perfpdf_made );
}

if ( 'setup' !== $perfpdf_mode ) {
	return;
}

// The admin request's memory limit: the dev site's WP-CLI starts at ~110 MB of its 128 MB.
wp_raise_memory_limit( 'admin' );

// Each thing is recorded as soon as it exists, so a setup that fails halfway still leaves teardown all it made.
$perfpdf_state  = array( 'options' => array() );
$perfpdf_record = static function ( string $key, $value ) use ( $perfpdf_made, &$perfpdf_state ): void {
	$perfpdf_state[ $key ] = $value;
	update_option( $perfpdf_made, $perfpdf_state, false );
};

foreach ( $perfpdf_options as $perfpdf_key ) {
	$perfpdf_state['options'][ $perfpdf_key ] = get_option( $perfpdf_key, null );
}
$perfpdf_record( 'options', $perfpdf_state['options'] );

// The store is open to customers, and pays by bank transfer: offline, so the order waits on hold.
update_option( 'woocommerce_coming_soon', 'no' );
update_option( 'woocommerce_bacs_settings', array( 'enabled' => 'yes' ) + (array) get_option( 'woocommerce_bacs_settings', array() ) );

$perfpdf_email       = 'perfpdf-checkout-' . time() . '@example.com';
$perfpdf_customer_id = wc_create_new_customer( $perfpdf_email, '', wp_generate_password( 24 ) );
if ( is_wp_error( $perfpdf_customer_id ) ) {
	WP_CLI::error( $perfpdf_customer_id->get_error_message() );
}
$perfpdf_record( 'customer', $perfpdf_customer_id );
$perfpdf_customer = new WC_Customer( $perfpdf_customer_id );
$perfpdf_customer->set_props(
	array(
		'first_name'         => 'Erika',
		'last_name'          => 'Mustermann',
		'billing_first_name' => 'Erika',
		'billing_last_name'  => 'Mustermann',
		'billing_address_1'  => 'Hauptstraße 1',
		'billing_city'       => 'Berlin',
		'billing_postcode'   => '10115',
		'billing_country'    => 'DE',
		'billing_phone'      => '030123456',
		'billing_email'      => $perfpdf_email,
	)
);
$perfpdf_customer->save();

$perfpdf_product = new WC_Product_Simple();
$perfpdf_product->set_name( 'perfpdf e2e checkout product' );
$perfpdf_product->set_status( 'publish' );
$perfpdf_product->set_virtual( true );
$perfpdf_product->set_regular_price( '10' );
$perfpdf_record( 'product', $perfpdf_product->save() );

$perfpdf_page = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'perfpdf e2e classic checkout',
		'post_content' => '[woocommerce_checkout]',
	)
);
$perfpdf_record( 'page', $perfpdf_page );

// The customer's logged-in cookie, as wp_set_auth_cookie() would set it; WP-CLI can't send headers.
$perfpdf_expires = time() + DAY_IN_SECONDS;
$perfpdf_token   = WP_Session_Tokens::get_instance( $perfpdf_customer_id )->create( $perfpdf_expires );

echo wp_json_encode(
	array(
		'email'     => $perfpdf_email,
		'addToCart' => add_query_arg( 'add-to-cart', $perfpdf_state['product'], home_url( '/' ) ),
		'cart'      => wc_get_cart_url(),
		'checkout'  => array(
			'block'   => get_permalink( (int) $perfpdf_state['options']['woocommerce_checkout_page_id'] ),
			'classic' => get_permalink( $perfpdf_page ),
		),
		'cookie'    => array(
			'name'  => LOGGED_IN_COOKIE,
			'value' => wp_generate_auth_cookie( $perfpdf_customer_id, $perfpdf_expires, 'logged_in', $perfpdf_token ),
		),
	)
);
