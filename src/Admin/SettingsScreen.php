<?php
/**
 * WooCommerce → PDF Invoices: the settings screen.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Admin;

use Performant\PdfInvoices\Diagnostics;
use Performant\PdfInvoices\Settings;

/**
 * Builds the screen with the Settings API, with Status (StatusScreen) and Support (SupportScreen) tabs beside it. Hooked from
 * Plugin::boot() in admin requests only.
 */
final class SettingsScreen {

	public const SLUG = 'perfpdf';

	private const CAPABILITY = 'manage_woocommerce';

	/**
	 * The page's hook suffix, so our script loads on this screen only.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Hook the menu, the setting and the script.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ), 60 );
		add_action( 'admin_init', array( $this, 'register_setting' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		// options.php asks for manage_options by default; shop managers save this screen too.
		add_filter( 'option_page_capability_' . self::SLUG, static fn(): string => self::CAPABILITY );
	}

	/**
	 * The submenu under WooCommerce.
	 */
	public function add_page(): void {
		$title             = __( 'PDF Invoices', 'performant-pdf-invoices' );
		$this->hook_suffix = (string) add_submenu_page( 'woocommerce', $title, $title, self::CAPABILITY, self::SLUG, array( $this, 'render' ) );
	}

	/**
	 * The option, its sections and its fields.
	 */
	public function register_setting(): void {
		register_setting(
			self::SLUG,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Settings::class, 'sanitize' ),
				'show_in_rest'      => false,
			)
		);
		foreach ( $this->sections() as $section => $section_title ) {
			add_settings_section( 'perfpdf_' . $section, $section_title, '__return_null', self::SLUG );
		}
		foreach ( ( new SettingsFields() )->all() as $key => $field ) {
			add_settings_field(
				'perfpdf_' . $key,
				$field['label'],
				array( SettingsFields::class, 'render' ),
				self::SLUG,
				'perfpdf_' . $field['section'],
				$field + array(
					'key'       => $key,
					'label_for' => $field['group'] ? '' : 'perfpdf-' . $key,
				)
			);
		}
	}

	/**
	 * The media library and our logo picker on the Settings tab; the copy button's script on Support.
	 *
	 * @param string $hook_suffix The current screen's hook suffix.
	 */
	public function enqueue( $hook_suffix ): void {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}
		$tab = self::current_tab();
		if ( SupportScreen::TAB === $tab ) {
			SupportScreen::enqueue();
		}
		if ( '' !== $tab ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_script(
			'perfpdf-settings',
			plugins_url( 'assets/admin/settings.js', PERFPDF_FILE ),
			array(),
			PERFPDF_VERSION,
			array( 'in_footer' => true )
		);
	}

	/**
	 * The page.
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$tab = self::current_tab();
		echo '<div class="wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1>';
		$this->print_tabs( $tab );
		if ( StatusScreen::TAB === $tab ) {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- page numbers for read-only lists.
			( new StatusScreen() )->render(
				isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1,
				isset( $_GET['paged_slips'] ) ? absint( $_GET['paged_slips'] ) : 1,
				isset( $_GET['paged_failures'] ) ? absint( $_GET['paged_failures'] ) : 1
			);
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			echo '</div>';
			return;
		}
		if ( SupportScreen::TAB === $tab ) {
			// Built here only, when the tab is open.
			( new SupportScreen() )->render( Diagnostics::text() );
			echo '</div>';
			return;
		}
		// WordPress prints "Settings saved." itself only under Settings; this screen is under WooCommerce.
		settings_errors();
		echo '<form method="post" action="options.php">';
		settings_fields( self::SLUG );
		do_settings_sections( self::SLUG );
		submit_button();
		echo '</form></div>';
	}

	/**
	 * The screen's URL, on a tab ('' for Settings).
	 *
	 * @param string $tab The tab.
	 */
	public static function url( string $tab = '' ): string {
		$args = array( 'page' => self::SLUG );
		if ( '' !== $tab ) {
			$args['tab'] = $tab;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * The open tab: '' for Settings, StatusScreen::TAB or SupportScreen::TAB.
	 */
	public static function current_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which tab to show; changes nothing.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		return in_array( $tab, array( StatusScreen::TAB, SupportScreen::TAB ), true ) ? $tab : '';
	}

	/**
	 * WordPress's tab bar: Settings, Status and Support.
	 *
	 * @param string $current The open tab.
	 */
	private function print_tabs( string $current ): void {
		$tabs = array(
			''                 => __( 'Settings', 'performant-pdf-invoices' ),
			StatusScreen::TAB  => __( 'Status', 'performant-pdf-invoices' ),
			SupportScreen::TAB => __( 'Support', 'performant-pdf-invoices' ),
		);
		printf( '<nav class="nav-tab-wrapper wp-clearfix" aria-label="%s">', esc_attr__( 'PDF Invoices screens', 'performant-pdf-invoices' ) );
		foreach ( $tabs as $tab => $label ) {
			$open = $tab === $current;
			printf(
				'<a href="%s" class="nav-tab%s"%s>%s</a>',
				esc_url( self::url( $tab ) ),
				$open ? ' nav-tab-active' : '',
				$open ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * Section titles, in screen order.
	 *
	 * @return array<string, string>
	 */
	private function sections(): array {
		return array(
			'shop'      => __( 'Your shop', 'performant-pdf-invoices' ),
			'documents' => __( 'Documents', 'performant-pdf-invoices' ),
			'numbers'   => __( 'Invoice numbers', 'performant-pdf-invoices' ),
			'storage'   => __( 'Storage', 'performant-pdf-invoices' ),
		);
	}
}
