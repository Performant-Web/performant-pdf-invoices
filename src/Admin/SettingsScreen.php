<?php
/**
 * WooCommerce → PDF Invoices: the settings screen.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Admin;

use Performant\PdfInvoices\Settings;

/**
 * Builds the screen with the Settings API. Hooked from Plugin::boot() in admin requests only.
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
	 * The media library and our logo picker, on this screen only.
	 *
	 * @param string $hook_suffix The current screen's hook suffix.
	 */
	public function enqueue( $hook_suffix ): void {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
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
		echo '<div class="wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1>';
		// WordPress prints "Settings saved." itself only under Settings; this screen is under WooCommerce.
		settings_errors();
		echo '<form method="post" action="options.php">';
		settings_fields( self::SLUG );
		do_settings_sections( self::SLUG );
		submit_button();
		echo '</form></div>';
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
