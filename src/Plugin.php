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
	 * The settings option, as Settings::OPTION. Named here so the autoload filter, which WordPress runs for every
	 * option another plugin adds, never loads Settings.php on a front-end request (#108, SPEC §7).
	 */
	public const SETTINGS_OPTION = 'perfpdf_settings';

	/**
	 * Our Action Scheduler group.
	 */
	public const GROUP = 'perfpdf';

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

		// On every request, since the option may first be added from WP-CLI, REST or activation. WordPress runs it
		// for every option added without an explicit autoload, so the callback lives on this class (#108).
		add_filter( 'wp_default_autoload_value', array( self::class, 'settings_autoload' ), 10, 2 );

		// On every request, since a gateway may refund from a webhook. Hooked by class name, so Refunds.php is
		// loaded only when a refund is made, never on a front-end page load (SPEC §5.6).
		add_action( 'woocommerce_order_refunded', array( Refunds::class, 'mark' ), 10, 2 );
		add_action( 'woocommerce_refund_deleted', array( Refunds::class, 'unmark' ), 10, 2 );

		// Orders are deleted from the admin screens and by WooCommerce's cron, never on a front-end page load (#66).
		if ( is_admin() || wp_doing_cron() ) {
			Retention::register();
		}

		// Every request: orders change status and emails go out from the admin, checkout, webhooks and cron. Hooked
		// by class name, so Automation loads only when one of these runs; no PDF code loads until an email needs one,
		// and never on a page load (Must never 6).
		add_action( 'woocommerce_order_status_changed', array( Automation::class, 'status_changed' ), 10, 4 );
		add_filter( 'woocommerce_email_attachments', array( Automation::class, 'attach' ), 10, 4 );
		add_filter( 'woocommerce_email_attachments', array( Einvoice\EinvoiceAttachment::class, 'attach' ), 11, 4 );
		add_action( 'woocommerce_email_order_details', array( Automation::class, 'deferred_notice' ), 5, 4 );
		add_action( 'perfpdf_print_invoice', array( Automation::class, 'print_invoice' ) );
		add_action( 'perfpdf_retry_invoice', array( Automation::class, 'retry' ), 10, 2 );
		// Huge orders (#36): Action Scheduler runs the job from cron or an async request; PDF code loads only then.
		add_action( 'perfpdf_print_in_background', array( Background::class, 'run' ) );

		// Status changes happen in admin, cron, REST and payment requests alike. The class name is a string here,
		// so PackingSlips loads only when an order's status changes, and it loads no PDF code then.
		add_action( 'woocommerce_order_status_changed', array( PackingSlips::class, 'status_changed' ), 10, 4 );

		if ( is_admin() ) {
			( new Admin\SettingsScreen() )->register();
			( new Admin\OrderActions() )->register();
			( new Admin\OrderBox() )->register();
			( new Admin\BulkActions() )->register();
			( new Admin\TestPdf() )->register();
			// By class name, so RetryAction loads only when a Retry is posted from the Status tab's Failures.
			add_action( 'admin_post_perfpdf_retry', array( Admin\RetryAction::class, 'handle' ) );
			// Listed under WooCommerce → Settings → Emails. Admin only: building the email reads its settings, a query
			// a front-end load must not make (§8); Background::send_ready() builds it when it sends.
			add_filter( 'woocommerce_email_classes', array( Background::class, 'email_classes' ) );
			// Core applies debug_information only on Site Health → Info and its copy.
			Admin\SiteHealthInfo::register();
			// admin-post.php is an admin request, so the route is never hooked on a front-end page load.
			( new Download() )->register();
			// Tools → Export Personal Data runs through admin-ajax.php, which is an admin request; the policy text is for
			// Settings → Privacy. Both by class name, so PrivacyExporter loads only when one of them runs (#44).
			add_filter( 'woocommerce_privacy_export_order_personal_data', array( PrivacyExporter::class, 'add_to_order' ), 10, 2 );
			add_action( 'admin_init', array( PrivacyExporter::class, 'suggest_policy' ) );
			// Tools → Erase Personal Data, and "Remove personal data" on the orders list, the same way (#45). Priority 20:
			// after WooCommerce lists its erasers, so ours can go just before its order eraser.
			add_filter( 'wp_privacy_personal_data_erasers', array( PrivacyEraser::class, 'register' ), 20 );
			add_action( 'woocommerce_privacy_remove_order_personal_data', array( PrivacyEraser::class, 'order_data_removed' ) );
		} else {
			( new Account() )->register();
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfpdf_loaded' );
	}

	/**
	 * Keep our settings option out of autoload when it is first added (`wp_default_autoload_value`, WordPress 6.6+).
	 *
	 * @param bool|null $autoload The autoload value WordPress would use.
	 * @param string    $option   The option being added.
	 * @return bool|null
	 */
	public static function settings_autoload( $autoload, $option ) {
		return self::SETTINGS_OPTION === $option ? false : $autoload;
	}

	/**
	 * Declare the WooCommerce features we're compatible with, on before_woocommerce_init. We add nothing to checkout
	 * (SPEC Must never 6), so block checkout is compatible by construction; order data goes through the CRUD API, so
	 * HPOS is too.
	 */
	public static function declare_compatibility(): void {
		if ( ! self::declares_compatibility() || ! class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
			return;
		}
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PERFPDF_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PERFPDF_FILE, true );
	}

	/**
	 * Whether this request declares them. WooCommerce reads the declarations in admin (Features settings, the Plugins
	 * screen, the block editor), AJAX, cron (its tracker), WP-CLI (`wc hpos`) and REST requests; on a front-end page
	 * load it reads them only to list declared-incompatible plugins to an admin, and we're never one. From WooCommerce
	 * 11.4 a declaration there builds its feature list, a query for the wc_installing transient (SPEC §8, +0 queries).
	 * REST_REQUEST isn't defined this early, so WooCommerce's own check of the URL tells a REST request.
	 *
	 * @param string $sapi PHP's server API, PHP_SAPI: anything run from the command line declares.
	 */
	public static function declares_compatibility( string $sapi = PHP_SAPI ): bool {
		if ( 'cli' === $sapi || is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return true;
		}
		return function_exists( 'WC' ) && WC()->is_rest_api_request();
	}

	/**
	 * Sites per get_sites() call when a network activation installs on every site (STANDARDS N8).
	 */
	private const SITE_BATCH = 100;

	/**
	 * The activation hook. A network activation is an activation of every site, so each gets its table
	 * (SPEC §7 Numbering). Above core's large-network threshold, sites get theirs on the issue path instead.
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 */
	public static function activate( $network_wide = false ): void {
		Sequence::install();
		if ( ! $network_wide || ! is_multisite() || wp_is_large_network( 'sites' ) ) {
			return;
		}
		$current = get_current_blog_id();
		for ( $offset = 0; ; $offset += self::SITE_BATCH ) {
			$ids = get_sites(
				array(
					'fields'                 => 'ids',
					'number'                 => self::SITE_BATCH,
					'offset'                 => $offset,
					'update_site_meta_cache' => false,
				)
			);
			foreach ( $ids as $id ) {
				if ( $current !== (int) $id ) {
					self::install_on( (int) $id );
				}
			}
			if ( count( $ids ) < self::SITE_BATCH ) {
				return;
			}
		}
	}

	/**
	 * On wp_initialize_site: a new site gets its table when the plugin is network-active.
	 *
	 * @param \WP_Site $site The new site.
	 */
	public static function initialize_site( $site ): void {
		$network = (array) get_site_option( 'active_sitewide_plugins', array() );
		if ( isset( $network[ plugin_basename( PERFPDF_FILE ) ] ) ) {
			self::install_on( (int) $site->blog_id );
		}
	}

	/**
	 * Install the sequence table on one site, then switch back whatever happens.
	 *
	 * @param int $blog_id Site ID.
	 */
	private static function install_on( int $blog_id ): void {
		switch_to_blog( $blog_id );
		try {
			Sequence::install();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Deactivation: unschedule our Action Scheduler actions (group `perfpdf`) and change nothing else; settings,
	 * the sequence and documents stay for reactivation (STANDARDS §5.3).
	 */
	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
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
