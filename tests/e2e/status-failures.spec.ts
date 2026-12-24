import type { Browser, Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { seriousViolations } from './utils/axe';
import { deleteOrders, orderWithInvoice, wp } from './utils/orders';

const SCREEN = 'admin.php?page=perfpdf&tab=status';

// Log in through the form's POST, without loading the dashboard it redirects to (as status-test-pdf.spec.ts).
async function logInAs( browser: Browser, baseURL: string, username: string, password: string ): Promise< Page > {
	const context = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
	await context.request.get( '/wp-login.php' );
	const response = await context.request.post( '/wp-login.php', {
		form: { log: username, pwd: password, testcookie: '1', 'wp-submit': 'Log In', redirect_to: `${ baseURL }/wp-admin/profile.php` },
		maxRedirects: 0,
	} );
	expect( response.status(), `log in as ${ username }` ).toBe( 302 );
	return context.newPage();
}

// What Automation saves when the invoice PDF can't be made (#23).
function fail( orderId: number, cause: string ): void {
	wp(
		'eval',
		`$o = wc_get_order( ${ orderId } ); $o->update_meta_data( '_perfpdf_failure', array( 'cause' => base64_decode( '${ Buffer.from( cause ).toString( 'base64' ) }' ), 'time' => time(), 'attempts' => 3 ) ); $o->save();`
	);
}

test.describe( 'Status tab: failed PDFs', () => {
	const password = `Pw-${ Date.now() }-perfpdf!`;
	let manager = { id: 0, username: '' };
	let orderId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'PUT',
			path: '/wp/v2/plugins/performant-pdf-invoices/performant-pdf-invoices',
			data: { status: 'active' },
		} );
		const username = `perfpdf-failures-${ Date.now() }`;
		const user = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/users',
			data: { username, password, email: `${ username }@example.com`, roles: [ 'shop_manager' ] },
		} ) ) as { id: number };
		manager = { id: user.id, username };
		orderId = orderWithInvoice( {
			currency: 'EUR',
			billing: { first_name: 'Erika', last_name: 'Mustermann', country: 'DE' },
			lines: [ { name: 'Notebook', total: '12.00' } ],
		} );
		fail( orderId, 'Dompdf ran out of memory.' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( orderId ) {
			deleteOrders( [ orderId ] );
		}
		if ( manager.id ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ manager.id }`, params: { force: true, reassign: 1 } } );
		}
	} );

	test( 'a shop manager retries a failed PDF from the keyboard and the row goes', async ( { browser, baseURL } ) => {
		const page = await logInAs( browser, baseURL!, manager.username, password );
		await page.goto( `/wp-admin/${ SCREEN }` );

		const table = page.getByRole( 'table', { name: 'Failed PDFs' } );
		const row = table.getByRole( 'row' ).filter( { has: page.getByRole( 'link', { name: `#${ orderId }`, exact: true } ) } );
		await expect( row ).toHaveCount( 1 );
		// Order, invoice, cause, time, attempts, Retry.
		await expect( row.locator( 'td' ).nth( 2 ) ).toHaveText( 'Dompdf ran out of memory.' );
		await expect( row.locator( 'td' ).nth( 4 ) ).toHaveText( '3' );
		expect( await seriousViolations( page ) ).toEqual( [] );
		await table.screenshot( { path: test.info().outputPath( 'status-failures-with-a-failure.png' ) } );

		// From the open tab, Tab reaches this order's Retry button.
		const button = `Retry order #${ orderId }`;
		await page.locator( '.nav-tab-active' ).focus();
		let reached = false;
		for ( let i = 0; i < 60 && ! reached; i++ ) {
			await page.keyboard.press( 'Tab' );
			reached = await page.evaluate( ( name ) => document.activeElement?.textContent?.replace( /\s+/g, ' ' ).trim() === name, button );
		}
		expect( reached, `Tab reaches "${ button }"` ).toBe( true );

		await Promise.all( [ page.waitForURL( /tab=status.*retry=success/ ), page.keyboard.press( 'Enter' ) ] );

		await expect( page.locator( '.notice-success' ) ).toContainText( 'printed. It is ready on the order screen and in the customer’s account; no email was sent.' );
		await expect( page.getByRole( 'link', { name: `#${ orderId }`, exact: true } ).locator( 'xpath=ancestor::table[contains(@class,"perfpdf-failures")]' ) ).toHaveCount( 0 );
		expect( wp( 'eval', `echo wp_json_encode( wc_get_order( ${ orderId } )->get_meta( '_perfpdf_failure' ) );` ) ).toBe( '""' );
		expect( await seriousViolations( page ) ).toEqual( [] );
		await page.locator( '.wrap' ).screenshot( { path: test.info().outputPath( 'status-failures-after-retry.png' ) } );

		// The section with nothing to retry: only this spec saves a failure on the tests site (#160).
		const heading = page.getByRole( 'heading', { name: 'Failures', exact: true } );
		const empty = page.getByText( 'No failed PDFs.', { exact: true } );
		await expect( empty ).toBeVisible();
		const top = ( await heading.boundingBox() )!;
		const bottom = ( await empty.boundingBox() )!;
		await page.screenshot( {
			path: test.info().outputPath( 'status-failures-empty.png' ),
			clip: { x: top.x, y: top.y, width: Math.max( top.width, bottom.width ), height: bottom.y + bottom.height - top.y },
		} );

		// A reload shows no stale notice.
		await page.reload();
		await expect( page.locator( '.notice-success' ) ).toHaveCount( 0 );
		await page.context().close();
	} );
} );
