<?php
/**
 * Test-only (performant-pdf-invoices#43): lists this plugin's request entry points as JSON, for
 * tests/e2e/org/security.spec.ts. Our admin-post and AJAX hooks are added only in admin requests, so
 * WP-CLI cannot see them; this answers an administrator's admin-post.php request carrying
 * ?perfpdf-e2e-entry-points, after every plugin has added its hooks. tests/ never ships (.distignore).
 *
 * The spec copies entry-points-loader.php into the tests site's mu-plugins and removes it after the run.
 *
 * @package Performant\PdfInvoices
 */

add_action(
	'admin_init',
	static function () {
		if ( ! isset( $_GET['perfpdf-e2e-entry-points'] ) || ! current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		global $wp_filter;
		$hooks = array_values(
			array_filter(
				array_keys( $wp_filter ),
				static function ( $hook ) {
					return (bool) preg_match( '/^(wp_ajax_|wp_ajax_nopriv_|admin_post_|admin_post_nopriv_)perfpdf/', (string) $hook ) && has_action( $hook );
				}
			)
		);
		$routes = array();
		foreach ( rest_get_server()->get_routes( 'performant-pdf/v1' ) as $route => $endpoints ) {
			$methods = array();
			foreach ( $endpoints as $endpoint ) {
				$methods = array_merge( $methods, array_keys( (array) $endpoint['methods'] ) );
			}
			$routes[ $route ] = array_values( array_unique( $methods ) );
		}
		wp_send_json(
			array(
				'hooks'  => $hooks,
				'routes' => $routes,
			)
		);
	},
	PHP_INT_MAX
);
