import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginActive } from '../utils/org-flows';

// No notices from us outside our own screens (PRINCIPLES P7, STANDARDS §1, QUALITY §3,
// performant-pdf-invoices#43). Our own tabs (page=perfpdf) may show notices; no other screen.

const SCREENS: [ string, string, string? ][] = [
	[ 'Dashboard', 'index.php' ],
	[ 'Posts', 'edit.php' ],
	[ 'Pages', 'edit.php', 'post_type=page' ],
	[ 'Media', 'upload.php' ],
	[ 'Users', 'users.php' ],
	[ 'Plugins', 'plugins.php' ],
	[ 'Settings → General', 'options-general.php' ],
	[ 'WooCommerce → Home', 'admin.php', 'page=wc-admin' ],
	[ 'WooCommerce → Orders', 'admin.php', 'page=wc-orders' ],
	[ 'WooCommerce → Settings', 'admin.php', 'page=wc-settings' ],
];

// A notice is ours when its text names the plugin, or a perfpdf class or attribute is on it or inside it.
const NOTICES = '.notice, .error, .updated, .update-nag, .notice-warning, .notice-info, .notice-error, .notice-success';

test.describe( 'Org pain suite: no nags', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		// Deactivate first, so the activation itself happens here (activation-time notices count too).
		await setPluginActive( requestUtils, false );
		await setPluginActive( requestUtils, true );
	} );

	for ( const [ name, path, query ] of SCREENS ) {
		test( `no notice of ours on ${ name }`, async ( { admin, page } ) => {
			await admin.visitAdminPage( path, query );
			await page.waitForLoadState( 'load' );
			const ours = await page.locator( NOTICES ).evaluateAll( ( notices ) =>
				notices
					.filter( ( notice ) => /PDF Invoices/i.test( notice.textContent ?? '' ) || /perfpdf/i.test( notice.outerHTML ) )
					.map( ( notice ) => ( notice.textContent ?? '' ).replace( /\s+/g, ' ' ).trim().slice( 0, 200 ) || notice.outerHTML.slice( 0, 200 ) )
			);
			expect( ours, `notices of ours on ${ name }` ).toEqual( [] );
		} );
	}
} );
