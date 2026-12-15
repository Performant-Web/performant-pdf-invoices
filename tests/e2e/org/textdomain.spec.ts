import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, readDebugLog, testsCli } from '../utils/debug-log';
import { setPluginActive, wp } from '../utils/org-flows';

// No early text-domain loading, and our strings are translatable (STANDARDS §7.5, QUALITY §3,
// performant-pdf-invoices#43). WordPress 6.7+ logs "_load_textdomain_just_in_time was called
// incorrectly" when a translated string of ours is looked up before init, but only when a translation
// for the site's language exists. The site has no network, so a test-only German .mo for our text
// domain (fixtures/languages/) is copied into wp-content/languages/plugins for the run.

const MO = 'wp-content/languages/plugins/performant-pdf-invoices-de_DE.mo';

function setLanguage( site: string, user: string ): void {
	const login = JSON.stringify( process.env.WP_USERNAME ?? 'admin' );
	wp( 'eval', `update_option( 'WPLANG', ${ JSON.stringify( site ) } ); update_user_meta( get_user_by( 'login', ${ login } )->ID, 'locale', ${ JSON.stringify( user ) } );` );
}

test.describe( 'Org pain suite: text domain', () => {
	// The site's language and the administrator's own (a user's locale wins over the site's in wp-admin).
	const adminLogin = process.env.WP_USERNAME ?? 'admin';
	let saved = { site: '', user: '' };

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginActive( requestUtils, true );
		saved = JSON.parse( wp( 'eval', `echo wp_json_encode( array( 'site' => get_option( 'WPLANG', '' ), 'user' => get_user_meta( get_user_by( 'login', ${ JSON.stringify( adminLogin ) } )->ID, 'locale', true ) ) );` ) );
		testsCli( `mkdir -p wp-content/languages/plugins && cp wp-content/plugins/performant-pdf-invoices/tests/e2e/fixtures/languages/performant-pdf-invoices-de_DE.mo ${ MO }` );
		setLanguage( 'de_DE', 'de_DE' );
	} );

	test.afterAll( () => {
		setLanguage( saved.site, saved.user );
		testsCli( `rm -f ${ MO }` );
	} );

	test( 'German: no early loading notice for our domain on our tabs and the front page', async ( { admin, page } ) => {
		clearDebugLog();

		await admin.visitAdminPage( 'admin.php', 'page=perfpdf' );
		// The translation is in use, so the check below would see early loading if there were any.
		await expect( page.getByRole( 'navigation', { name: 'PDF-Rechnungen-Ansichten' } ) ).toBeVisible();
		await admin.visitAdminPage( 'admin.php', 'page=perfpdf&tab=status' );
		await expect( page.getByRole( 'navigation', { name: 'PDF-Rechnungen-Ansichten' } ) ).toBeVisible();
		await page.goto( '/' );

		const early = readDebugLog()
			.split( '\n' )
			.filter( ( line ) => line.includes( '_load_textdomain_just_in_time' ) && line.includes( 'performant-pdf-invoices' ) );
		expect( early, 'early text-domain loading notices for performant-pdf-invoices' ).toEqual( [] );
	} );
} );
