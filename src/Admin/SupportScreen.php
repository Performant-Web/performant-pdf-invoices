<?php
/**
 * WooCommerce → PDF Invoices → Support: the Copy diagnostics block (factory CORE C8, STANDARDS §8).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Admin;

/**
 * Prints the block in a read-only textarea, so it can be selected and copied without JavaScript, and a
 * "Copy diagnostics" button that assets/admin/support.js shows and wires up. Rendered by SettingsScreen, which
 * checks the capability and builds the block (Diagnostics::text()) only when this tab is open.
 */
final class SupportScreen {

	public const TAB = 'support';

	public const SCRIPT = 'perfpdf-support';

	/**
	 * Print the tab.
	 *
	 * @param string $diagnostics The block, from Diagnostics::text().
	 */
	public function render( string $diagnostics ): void {
		echo '<h2>' . esc_html__( 'Copy diagnostics', 'performant-pdf-invoices' ) . '</h2>';
		echo '<p>' . esc_html__( 'Paste this into a support request. It has no email addresses, no customer details and no addresses beyond your site’s domain.', 'performant-pdf-invoices' ) . '</p>';
		echo '<p><label for="perfpdf-diagnostics">' . esc_html__( 'Diagnostics', 'performant-pdf-invoices' ) . '</label></p>';
		echo '<textarea id="perfpdf-diagnostics" readonly rows="20" class="large-text code">' . esc_textarea( $diagnostics ) . '</textarea>';
		// Hidden until support.js runs: without JavaScript, the textarea is the way to copy. The paragraph is hidden
		// too, because the admin's .button rule (display: inline-block) wins over the button's own hidden attribute.
		printf(
			'<p id="perfpdf-copy-wrap" hidden><button type="button" class="button button-primary" id="perfpdf-copy-diagnostics" data-copied="%s" data-fallback="%s" hidden>%s</button></p>',
			esc_attr__( 'Diagnostics copied.', 'performant-pdf-invoices' ),
			esc_attr__( 'Press Ctrl+C (Cmd+C on a Mac) to copy.', 'performant-pdf-invoices' ),
			esc_html__( 'Copy diagnostics', 'performant-pdf-invoices' )
		);
		echo '<p id="perfpdf-copy-status" role="status" aria-live="polite"></p>';
	}

	/**
	 * The tab's script.
	 */
	public static function enqueue(): void {
		wp_enqueue_script(
			self::SCRIPT,
			plugins_url( 'assets/admin/support.js', PERFPDF_FILE ),
			array( 'wp-a11y' ),
			PERFPDF_VERSION,
			array( 'in_footer' => true )
		);
	}
}
