<?php
/**
 * The settings screen: who may use it, where its script loads, and that saving goes through the sanitiser.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Admin\SettingsScreen;
use Performant\PdfInvoices\Settings;
use WP_UnitTestCase;

/**
 * Covers src/Admin/SettingsScreen.php and src/Admin/SettingsFields.php.
 */
class SettingsScreenTest extends WP_UnitTestCase {

	/**
	 * The screen under test.
	 *
	 * @var SettingsScreen
	 */
	private SettingsScreen $screen;

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->screen = new SettingsScreen();
		$this->screen->register();
	}

	public function tear_down(): void {
		wp_dequeue_script( 'perfpdf-settings' );
		parent::tear_down();
	}

	public function test_shop_managers_may_save_the_screen() {
		$this->assertSame( 'manage_woocommerce', apply_filters( 'option_page_capability_perfpdf', 'manage_options' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook for our page.
	}

	public function test_the_script_loads_on_this_screen_only() {
		// The parent menu, as WooCommerce adds it, so the page gets WooCommerce's hook name.
		add_menu_page( 'WooCommerce', 'WooCommerce', 'manage_woocommerce', 'woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		$this->screen->add_page();

		$this->screen->enqueue( 'index.php' );
		$this->screen->enqueue( 'woocommerce_page_wc-settings' );
		$this->assertFalse( wp_script_is( 'perfpdf-settings', 'enqueued' ) );

		$this->screen->enqueue( 'woocommerce_page_perfpdf' );
		$this->assertTrue( wp_script_is( 'perfpdf-settings', 'enqueued' ) );
	}

	public function test_saving_goes_through_the_sanitiser() {
		$this->screen->register_setting();

		update_option(
			Settings::OPTION,
			array(
				'accent'       => 'red',
				'padding'      => '99',
				'start_number' => '0',
				'storage'      => 'cloud',
			)
		);

		$saved = get_option( Settings::OPTION );
		$this->assertSame( '#1a1a1a', $saved['accent'] );
		$this->assertSame( 10, $saved['padding'] );
		$this->assertSame( 1, $saved['start_number'] );
		$this->assertSame( 'files', $saved['storage'] );
	}

	public function test_the_paper_size_is_three_radios_with_the_current_one_checked() {
		update_option( Settings::OPTION, array( 'paper' => 'letter' ) );
		$this->screen->register_setting();
		ob_start();
		do_settings_sections( SettingsScreen::SLUG );
		$html = (string) ob_get_clean();

		$this->assertSame( 3, substr_count( $html, 'name="perfpdf_settings[paper]"' ) );
		$this->assertStringContainsString( 'value="letter" aria-describedby="perfpdf-paper-help" checked', $html );
		$this->assertStringNotContainsString( 'value="auto" aria-describedby="perfpdf-paper-help" checked', $html );
	}

	public function test_saving_a_paper_size_stores_it() {
		$this->screen->register_setting();
		update_option( Settings::OPTION, array( 'paper' => 'letter' ) );

		$this->assertSame( 'letter', get_option( Settings::OPTION )['paper'] );
	}

	public function test_the_einvoice_checkbox_follows_the_background_one_and_is_unchecked_by_default() {
		$this->screen->register_setting();
		ob_start();
		do_settings_sections( SettingsScreen::SLUG );
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '/name="perfpdf_settings\[background_invoices\]".*name="perfpdf_settings\[attach_einvoice\]"/s', $html );
		$this->assertStringContainsString( 'Attach the e-invoice (XML) to the invoice email', $html );
		$this->assertDoesNotMatchRegularExpression( '/name="perfpdf_settings\[attach_einvoice\]"[^>]*checked/', $html );

		update_option( Settings::OPTION, array( 'attach_einvoice' => '1' ) );
		$this->assertTrue( get_option( Settings::OPTION )['attach_einvoice'] );
	}

	public function test_every_field_has_a_label_and_a_name() {
		$this->screen->register_setting();
		ob_start();
		do_settings_sections( SettingsScreen::SLUG );
		$html = (string) ob_get_clean();

		foreach ( array( 'shop_name', 'address', 'tax_id', 'accent', 'footer', 'prefix', 'suffix', 'padding', 'yearly_reset', 'start_number' ) as $key ) {
			$this->assertStringContainsString( sprintf( '<label for="perfpdf-%s">', $key ), $html, $key );
			$this->assertStringContainsString( sprintf( 'name="perfpdf_settings[%s]"', $key ), $html, $key );
		}
		foreach ( array( 'logo', 'invoice_statuses', 'packing_slip_statuses', 'storage' ) as $key ) {
			$this->assertStringContainsString( sprintf( 'name="perfpdf_settings[%s]', $key ), $html, $key );
		}
		$this->assertSame( 5, substr_count( $html, '<fieldset><legend' ) );
	}
}
