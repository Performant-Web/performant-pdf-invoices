<?php
/**
 * Test-only must-use plugin: right-to-left admin without a language pack (performant-pdf-invoices#93).
 * Copied into the tests site's wp-content/mu-plugins by tests/e2e/admin-visual.spec.ts, and removed by it
 * afterwards. Does nothing unless the option perfpdf_e2e_rtl is 1, which the spec sets around its RTL shots.
 *
 * @package Performant\PdfInvoices
 */

add_action(
	'init',
	static function (): void {
		if ( '1' !== (string) get_option( 'perfpdf_e2e_rtl', '0' ) ) {
			return;
		}
		// is_rtl() and <html dir> read the locale; the admin's stylesheets (load-styles.php?dir=rtl) read wp_styles().
		$GLOBALS['wp_locale']->text_direction = 'rtl';
		wp_styles()->text_direction           = 'rtl';
	}
);
