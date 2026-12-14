<?php
/**
 * Minimum PHP, WordPress and WooCommerce versions.
 *
 * Loaded before the version check, so it must parse on old PHP: no PHP 8 syntax.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Checks the running PHP, WordPress and WooCommerce against the minimums (80% rule, factory DECISIONS.md row 29;
 * WooCommerce one release line back from the one tested, SPEC §9).
 */
final class Requirements {

	const MIN_PHP = '8.0';
	const MIN_WP  = '6.8';
	const MIN_WC  = '11.2';

	/**
	 * Whether the running versions meet the minimums. No translation calls, so it is safe while plugins load.
	 *
	 * @param string $php_version Running PHP version.
	 * @param string $wp_version  Running WordPress version (pre-release suffixes allowed).
	 * @return bool
	 */
	public static function are_met( $php_version, $wp_version ) {
		return version_compare( $php_version, self::MIN_PHP, '>=' )
			&& version_compare( self::release( $wp_version ), self::MIN_WP, '>=' );
	}

	/**
	 * Whether WooCommerce is active at the minimum version. No translation calls.
	 *
	 * @param string|null $wc_version Running WooCommerce version; null when it isn't active.
	 * @return bool
	 */
	public static function woocommerce_is_met( $wc_version ) {
		return is_string( $wc_version ) && version_compare( self::release( $wc_version ), self::MIN_WC, '>=' );
	}

	/**
	 * On plugins_loaded, when WooCommerce has defined WC_VERSION: boot the plugin, or, when WooCommerce is missing
	 * or too old (deactivated or downgraded after activation), only show the notice.
	 *
	 * @return void
	 */
	public static function boot() {
		self::boot_if_met( self::woocommerce_version() );
	}

	/**
	 * Boot the plugin when WooCommerce meets the minimum; otherwise hook the notice and nothing else.
	 *
	 * @param string|null $wc_version Running WooCommerce version; null when it isn't active.
	 * @return void
	 */
	public static function boot_if_met( $wc_version ) {
		if ( self::woocommerce_is_met( $wc_version ) ) {
			Plugin::boot();
			return;
		}
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
	}

	/**
	 * Unmet requirements as human-readable messages; empty when all are met.
	 *
	 * @param string      $php_version Running PHP version.
	 * @param string      $wp_version  Running WordPress version (pre-release suffixes allowed).
	 * @param string|null $wc_version  Running WooCommerce version; null when it isn't active.
	 * @return string[]
	 */
	public static function unmet( $php_version, $wp_version, $wc_version ) {
		$unmet = array();
		if ( version_compare( $php_version, self::MIN_PHP, '<' ) ) {
			/* translators: 1: required PHP version, 2: running PHP version. */
			$unmet[] = sprintf( __( 'Performant PDF Invoices for WooCommerce needs PHP %1$s or newer; this site runs %2$s.', 'performant-pdf-invoices' ), self::MIN_PHP, $php_version );
		}
		if ( version_compare( self::release( $wp_version ), self::MIN_WP, '<' ) ) {
			/* translators: 1: required WordPress version, 2: running WordPress version. */
			$unmet[] = sprintf( __( 'Performant PDF Invoices for WooCommerce needs WordPress %1$s or newer; this site runs %2$s.', 'performant-pdf-invoices' ), self::MIN_WP, $wp_version );
		}
		if ( ! self::woocommerce_is_met( $wc_version ) ) {
			/* translators: %s: required WooCommerce version. */
			$unmet[] = sprintf( __( 'Performant PDF Invoices for WooCommerce needs WooCommerce %s or newer.', 'performant-pdf-invoices' ), self::MIN_WC );
		}
		return $unmet;
	}

	/**
	 * Show the unmet requirements on the Plugins screen only.
	 *
	 * @return void
	 */
	public static function render_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id ) {
			return;
		}
		foreach ( self::unmet( PHP_VERSION, get_bloginfo( 'version' ), self::woocommerce_version() ) as $message ) {
			printf( '<div class="notice notice-error" data-perfpdf-notice><p>%s</p></div>', esc_html( $message ) );
		}
	}

	/**
	 * The running WooCommerce version, or null when WooCommerce isn't active (WC_VERSION is set by plugins_loaded).
	 *
	 * @return string|null
	 */
	private static function woocommerce_version() {
		return defined( 'WC_VERSION' ) ? (string) constant( 'WC_VERSION' ) : null;
	}

	/**
	 * The release number without a pre-release suffix, so 6.8-RC1 counts as 6.8 and 11.2.0-rc.1 as 11.2.0.
	 *
	 * @param string $version WordPress or WooCommerce version.
	 * @return string
	 */
	private static function release( $version ) {
		return (string) preg_replace( '/-.*$/', '', $version );
	}
}
