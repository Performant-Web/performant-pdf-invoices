<?php
/**
 * WooCommerce compatibility: HPOS and block checkout declarations, and a clean disable without WooCommerce
 * (SPEC §9, STANDARDS §7.1 and §7.3, CORE C1).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Performant\PdfInvoices\Plugin;
use Performant\PdfInvoices\Requirements;
use ReflectionProperty;
use WP_UnitTestCase;

/**
 * Covers the before_woocommerce_init declarations and Requirements::boot_if_met().
 */
class CompatibilityTest extends WP_UnitTestCase {

	/**
	 * Data provider: the WooCommerce features the plugin declares.
	 *
	 * @return array<string, array{string}>
	 */
	public function features(): array {
		return array(
			'HPOS'           => array( 'custom_order_tables' ),
			'block checkout' => array( 'cart_checkout_blocks' ),
		);
	}

	/**
	 * The plugin is listed as compatible with each feature once WooCommerce has initialised.
	 *
	 * @dataProvider features
	 *
	 * @param string $feature WooCommerce feature id.
	 */
	public function test_feature_compatibility_is_declared( string $feature ) {
		if ( ! class_exists( FeaturesUtil::class ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed in this stack.' );
		}
		$this->assertGreaterThan( 0, did_action( 'before_woocommerce_init' ) );

		$plugins = FeaturesUtil::get_compatible_plugins_for_feature( $feature, false );
		$this->assertContains( plugin_basename( PERFPDF_FILE ), $plugins['compatible'] );
		$this->assertNotContains( plugin_basename( PERFPDF_FILE ), $plugins['incompatible'] );
	}

	/**
	 * WooCommerce reads the declarations in admin, AJAX, cron, WP-CLI and REST requests. On a front-end page load it
	 * never does, and from 11.4 a declaration costs a query there (the wc_installing transient), so none is made
	 * (SPEC §8, +0 queries). The web server's SAPI is passed in: these tests run under the CLI, which always declares.
	 */
	public function test_compatibility_is_declared_where_woocommerce_reads_it_and_not_on_a_page_load() {
		// Kept as it was, to be put back after the test; never used as input.
		$uri = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		try {
			set_current_screen( 'front' );
			$_SERVER['REQUEST_URI'] = '/';
			$this->assertFalse( Plugin::declares_compatibility( 'fpm-fcgi' ), 'a front-end page load' );

			$_SERVER['REQUEST_URI'] = '/wp-json/wc/v3/orders';
			$this->assertTrue( Plugin::declares_compatibility( 'fpm-fcgi' ), 'a REST request' );

			$_SERVER['REQUEST_URI'] = '/';
			add_filter( 'wp_doing_cron', '__return_true' );
			$this->assertTrue( Plugin::declares_compatibility( 'fpm-fcgi' ), 'a cron request' );
			remove_filter( 'wp_doing_cron', '__return_true' );

			add_filter( 'wp_doing_ajax', '__return_true' );
			$this->assertTrue( Plugin::declares_compatibility( 'fpm-fcgi' ), 'an AJAX request' );
			remove_filter( 'wp_doing_ajax', '__return_true' );

			set_current_screen( 'edit-post' );
			$this->assertTrue( Plugin::declares_compatibility( 'fpm-fcgi' ), 'an admin request' );

			set_current_screen( 'front' );
			$this->assertTrue( Plugin::declares_compatibility( 'cli' ), 'WP-CLI, or any PHP run from the command line' );
		} finally {
			remove_filter( 'wp_doing_cron', '__return_true' );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			set_current_screen( 'front' );
			if ( null === $uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $uri;
			}
		}
	}

	/**
	 * Without WooCommerce (or below the floor) the plugin doesn't boot, and the notice is its only hook.
	 *
	 * @testWith [null]
	 *           ["11.1.9"]
	 *
	 * @param string|null $wc_version Running WooCommerce version; null when it isn't active.
	 */
	public function test_without_woocommerce_the_plugin_does_not_boot( $wc_version ) {
		$booted = new ReflectionProperty( Plugin::class, 'booted' );
		$booted->setAccessible( true );
		$booted->setValue( null, false );
		remove_action( 'admin_notices', array( Requirements::class, 'render_notice' ) );
		$loaded = did_action( 'perfpdf_loaded' );
		$before = $this->our_hooks();

		try {
			Requirements::boot_if_met( $wc_version );
			$this->assertSame( $loaded, did_action( 'perfpdf_loaded' ), 'Plugin::boot() ran.' );
			$this->assertFalse( $booted->getValue() );
			$this->assertSame( array( 'admin_notices' => 1 ), $this->added( $before, $this->our_hooks() ) );
			$this->assertSame( 10, has_action( 'admin_notices', array( Requirements::class, 'render_notice' ) ) );
		} finally {
			remove_action( 'admin_notices', array( Requirements::class, 'render_notice' ) );
			$booted->setValue( null, true );
		}
	}

	/**
	 * At the floor, the plugin boots and shows no notice.
	 */
	public function test_with_woocommerce_at_the_floor_the_plugin_boots() {
		$booted = new ReflectionProperty( Plugin::class, 'booted' );
		$booted->setAccessible( true );
		$this->assertTrue( $booted->getValue(), 'The test stack booted the plugin.' );

		Requirements::boot_if_met( Requirements::MIN_WC );
		$this->assertFalse( has_action( 'admin_notices', array( Requirements::class, 'render_notice' ) ) );
	}

	/**
	 * Hook names with a callback from this plugin's namespace, one entry per callback.
	 *
	 * @return string[]
	 */
	private function our_hooks(): array {
		$hooks = array();
		foreach ( $GLOBALS['wp_filter'] as $hook => $filter ) {
			foreach ( $filter->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					$owner    = is_array( $function ) ? $function[0] : $function;
					$class    = is_object( $owner ) ? get_class( $owner ) : (string) ( is_string( $owner ) ? $owner : '' );
					if ( 0 === strpos( $class, 'Performant\\PdfInvoices\\' ) ) {
						$hooks[] = (string) $hook;
					}
				}
			}
		}
		return $hooks;
	}

	/**
	 * How many callbacks each hook gained between two our_hooks() snapshots.
	 *
	 * @param string[] $before Hook names before.
	 * @param string[] $after  Hook names after.
	 * @return array<string, int>
	 */
	private function added( array $before, array $after ): array {
		$before = array_count_values( $before );
		$added  = array();
		foreach ( array_count_values( $after ) as $hook => $count ) {
			$gained = $count - ( $before[ $hook ] ?? 0 );
			if ( $gained > 0 ) {
				$added[ $hook ] = $gained;
			}
		}
		return $added;
	}
}
