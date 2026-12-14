<?php
/**
 * The Support tab: the Copy diagnostics block in a read-only textarea, and its button (#49; CORE C8).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Admin\SettingsScreen;
use Performant\PdfInvoices\Admin\SupportScreen;
use Performant\PdfInvoices\Diagnostics;
use WP_UnitTestCase;

/**
 * Covers src/Admin/SupportScreen.php and its tab in src/Admin/SettingsScreen.php.
 */
class SupportScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		$GLOBALS['title'] = 'PDF Invoices'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- what admin-header.php sets.
	}

	public function tear_down() {
		unset( $_GET['tab'], $GLOBALS['title'] );
		wp_dequeue_script( SupportScreen::SCRIPT );
		wp_dequeue_script( 'perfpdf-settings' );
		parent::tear_down();
	}

	public function test_the_tab_holds_the_diagnostics_block_in_a_textarea() {
		$this->as_role( 'administrator' );
		$_GET['tab'] = SupportScreen::TAB;
		$html        = $this->screen();
		$text        = Diagnostics::text();

		$this->assertStringContainsString( '<h2>Copy diagnostics</h2>', $html );
		$this->assertStringContainsString( '<label for="perfpdf-diagnostics">Diagnostics</label>', $html );
		$this->assertSame( 1, preg_match( '#<textarea id="perfpdf-diagnostics" readonly rows="20" class="large-text code">(.*?)</textarea>#s', $html, $match ) );
		// The block's Generated line holds the time it was built, to the second.
		$this->assertSame( $this->undated( esc_textarea( $text ) ), $this->undated( $match[1] ) );
		$this->assertStringContainsString( '=== Performant PDF Invoices diagnostics ===', $match[1] );
		$this->assertMatchesRegularExpression( '#<p id="perfpdf-copy-wrap" hidden><button type="button" class="button button-primary" id="perfpdf-copy-diagnostics"[^>]* hidden>Copy diagnostics</button>#', $html );
		$this->assertStringContainsString( 'role="status" aria-live="polite"', $html );
		$this->assertStringNotContainsString( 'options.php', $html );
	}

	public function test_the_block_is_escaped() {
		ob_start();
		( new SupportScreen() )->render( 'a </textarea><script>alert(1)</script> & b' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'a &lt;/textarea&gt;&lt;script&gt;alert(1)&lt;/script&gt; &amp; b</textarea>', $html );
		$this->assertStringNotContainsString( '<script>', $html );
	}

	public function test_the_tab_bar_lists_settings_status_support() {
		$this->as_role( 'administrator' );
		$_GET['tab'] = SupportScreen::TAB;
		$html        = $this->screen();

		preg_match_all( '#<a href="[^"]*" class="nav-tab[^"]*"[^>]*>([^<]+)</a>#', $html, $tabs );
		$this->assertSame( array( 'Settings', 'Status', 'Support' ), $tabs[1] );
		$this->assertMatchesRegularExpression( '#<a href="[^"]*page=perfpdf&\#038;tab=support" class="nav-tab nav-tab-active" aria-current="page">Support</a>#', $html );
		$this->assertSame( SupportScreen::TAB, SettingsScreen::current_tab() );
	}

	public function test_a_user_without_manage_woocommerce_gets_nothing() {
		$this->as_role( 'editor' );
		$_GET['tab'] = SupportScreen::TAB;

		$this->assertSame( '', $this->screen() );
	}

	public function test_the_script_loads_on_this_tab_only() {
		$this->as_role( 'administrator' );
		add_menu_page( 'WooCommerce', 'WooCommerce', 'manage_woocommerce', 'woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		$screen = new SettingsScreen();
		$screen->add_page();

		foreach ( array( '', 'status' ) as $tab ) {
			$_GET['tab'] = $tab;
			$screen->enqueue( 'woocommerce_page_perfpdf' );
			$this->assertFalse( wp_script_is( SupportScreen::SCRIPT, 'enqueued' ), $tab );
		}

		$_GET['tab'] = SupportScreen::TAB;
		$screen->enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( SupportScreen::SCRIPT, 'enqueued' ) );

		wp_dequeue_script( 'perfpdf-settings' );
		$screen->enqueue( 'woocommerce_page_perfpdf' );
		$this->assertTrue( wp_script_is( SupportScreen::SCRIPT, 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'perfpdf-settings', 'enqueued' ), 'The logo picker stays on the Settings tab.' );
	}

	/**
	 * The whole screen, as HTML.
	 */
	private function screen(): string {
		ob_start();
		( new SettingsScreen() )->render();
		return (string) ob_get_clean();
	}

	/**
	 * Log in a new user with a role.
	 *
	 * @param string $role The role.
	 */
	private function as_role( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	/**
	 * The block without its Generated line.
	 *
	 * @param string $text The block.
	 */
	private function undated( string $text ): string {
		return (string) preg_replace( '/^Generated: .*$/m', '', $text );
	}
}
