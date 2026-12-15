<?php
/**
 * Plugin entry point.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §7, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		self::maybe_upgrade();

		// Applies only when our option is first added; it reads nothing.
		add_filter( 'wp_default_autoload_value', array( Settings::class, 'autoload' ), 10, 2 );

		// On every request, since a gateway may refund from a webhook. Hooked by class name, so Refunds.php is
		// loaded only when a refund is made, never on a front-end page load (SPEC §5.6).
		add_action( 'woocommerce_order_refunded', array( Refunds::class, 'mark' ), 10, 2 );

		if ( is_admin() ) {
			( new Admin\SettingsScreen() )->register();
			( new Admin\OrderActions() )->register();
			( new Admin\OrderBox() )->register();
			( new Admin\TestPdf() )->register();
			// Core applies debug_information only on Site Health → Info and its copy.
			Admin\SiteHealthInfo::register();
			// admin-post.php is an admin request, so the route is never hooked on a front-end page load.
			( new Download() )->register();
		} else {
			( new Account() )->register();
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfpdf_loaded' );
	}

	/**
	 * Bring the database schema up to date, in admin and cron requests only: a front-end request runs no
	 * version check and no query (SPEC §5.6, §8).
	 */
	public static function maybe_upgrade(): void {
		if ( ! is_admin() && ! wp_doing_cron() ) {
			return;
		}
		Sequence::maybe_install();
	}
}
