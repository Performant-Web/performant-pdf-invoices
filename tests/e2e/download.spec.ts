import { execFileSync } from 'node:child_process';
import type { APIResponse, Browser, Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// WP-CLI on the site under test: directly when the tests run in the site's container (bin/check), else wp-env.
function wp( ...args: string[] ): string {
	if ( process.env.PERFPDF_WP_ROOT ) {
		return execFileSync( 'wp', args, { cwd: process.env.PERFPDF_WP_ROOT, encoding: 'utf8' } );
	}
	return execFileSync( 'npx', [ 'wp-env', 'run', 'tests-cli', 'wp', ...args ], { encoding: 'utf8' } );
}

// A test site only: start the invoice numbers again and use the default settings, so the first invoice is 1.
function resetNumbering(): void {
	wp(
		'eval',
		'global $wpdb; $wpdb->suppress_errors( true ); $wpdb->query( "DELETE FROM " . Performant\\PdfInvoices\\Sequence::table() ); delete_option( "perfpdf_settings" );'
	);
}

// Log in through the form's POST (as status.spec.ts), in a context of its own.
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

// The PDF's text through pdftotext when the image has poppler; else null, and the headers carry the number.
function pdfText( pdf: Buffer ): string | null {
	try {
		return execFileSync( 'pdftotext', [ '-raw', '-', '-' ], { input: pdf, encoding: 'utf8' } );
	} catch {
		return null;
	}
}

async function expectInvoicePdf( response: APIResponse ): Promise< void > {
	expect( response.status() ).toBe( 200 );
	expect( response.headers()[ 'content-type' ] ).toBe( 'application/pdf' );
	expect( response.headers()[ 'content-disposition' ] ).toBe( 'inline; filename="invoice-1.pdf"' );
	const body = await response.body();
	expect( body.subarray( 0, 5 ).toString() ).toBe( '%PDF-' );
	const text = pdfText( body );
	if ( text !== null ) {
		expect( text ).toMatch( /Invoice number\s+1\b/ );
	}
}

test.describe( 'Invoice downloads', () => {
	const password = `Pw-${ Date.now() }-perfpdf!`;
	const users: Record< string, { id: number; username: string } > = {};
	let orderId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'PUT',
			path: '/wp/v2/plugins/performant-pdf-invoices/performant-pdf-invoices',
			data: { status: 'active' },
		} );
		for ( const key of [ 'customer', 'other' ] ) {
			const username = `perfpdf-download-${ key }-${ Date.now() }`;
			const user = ( await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/users',
				data: { username, password, email: `${ username }@example.com`, roles: [ 'customer' ] },
			} ) ) as { id: number };
			users[ key ] = { id: user.id, username };
		}
		resetNumbering();
		const order = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/orders',
			data: {
				status: 'processing',
				customer_id: users.customer.id,
				billing: { first_name: 'Erika', last_name: 'Mustermann', country: 'DE', email: 'erika@example.com' },
				line_items: [ { name: 'Notebook', quantity: 2, total: '20.00' } ],
				fee_lines: [ { name: 'Consulting', total: '10.00' } ],
			},
		} ) ) as { id: number };
		orderId = order.id;
		wp( 'eval', `Performant\\PdfInvoices\\Documents::issue( wc_get_order( ${ orderId } ) );` );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( orderId ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/orders/${ orderId }`, params: { force: true } } );
		}
		for ( const { id } of Object.values( users ) ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ id }`, params: { force: true, reassign: 1 } } );
		}
		resetNumbering();
	} );

	test( 'an administrator downloads the invoice from the order screen (HPOS)', async ( { admin, page } ) => {
		expect( wp( 'option', 'get', 'woocommerce_custom_orders_table_enabled' ).trim() ).toBe( 'yes' );
		await admin.visitAdminPage( 'admin.php', `page=wc-orders&action=edit&id=${ orderId }` );

		const box = page.locator( '#perfpdf_documents' );
		await expect( box.getByRole( 'heading', { name: 'PDF documents' } ) ).toBeVisible();
		await expect( box ).toContainText( 'Invoice 1, ' );
		const link = box.getByRole( 'link', { name: 'Download invoice (PDF)' } );
		await expect( link ).toHaveAttribute( 'target', '_blank' );
		await box.screenshot( { path: test.info().outputPath( 'order-box.png' ) } );

		await expectInvoicePdf( await page.request.get( ( await link.getAttribute( 'href' ) )! ) );
	} );

	test( 'an administrator downloads the e-invoice from the order screen', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', `page=wc-orders&action=edit&id=${ orderId }` );
		const link = page.locator( '#perfpdf_documents' ).getByRole( 'link', { name: 'Download e-invoice (XML)' } );

		const response = await page.request.get( ( await link.getAttribute( 'href' ) )! );

		expect( response.status() ).toBe( 200 );
		expect( response.headers()[ 'content-type' ] ).toBe( 'application/xml; charset=utf-8' );
		expect( response.headers()[ 'content-disposition' ] ).toBe( 'attachment; filename="invoice-1.xml"' );
		expect( await response.text() ).toMatch( /<cbc:ID>1<\/cbc:ID>/ );
	} );

	test( 'the customer downloads it from My Account; another customer is refused', async ( { browser, baseURL } ) => {
		const orders = wp( 'eval', 'echo wc_get_account_endpoint_url( "orders" );' ).trim();
		const page = await logInAs( browser, baseURL!, users.customer.username, password );
		await page.goto( orders );
		const button = page.locator( 'a.perfpdf-invoice' );
		await expect( button ).toHaveCount( 1 );
		await page.screenshot( { path: test.info().outputPath( 'my-account-orders.png' ), fullPage: true } );
		const href = ( await button.getAttribute( 'href' ) )!;
		await expectInvoicePdf( await page.request.get( href ) );

		await page.goto( wp( 'eval', `echo wc_get_endpoint_url( "view-order", ${ orderId }, wc_get_page_permalink( "myaccount" ) );` ).trim() );
		await expect( page.getByRole( 'link', { name: 'Download invoice (PDF)' } ) ).toHaveAttribute( 'href', href );
		await page.context().close();

		const other = await logInAs( browser, baseURL!, users.other.username, password );
		const refused = await other.request.get( href );
		expect( refused.status() ).toBe( 403 );
		expect( await refused.text() ).toContain( 'You are not allowed to download this document.' );
		await other.context().close();
	} );

	test( 'a logged-out request is sent to the login screen', async ( { browser, baseURL } ) => {
		const context = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const response = await context.request.get( `/wp-admin/admin-post.php?action=perfpdf_download&order=${ orderId }&type=invoice&_wpnonce=x`, { maxRedirects: 0 } );
		expect( response.status() ).toBe( 302 );
		expect( new URL( response.headers().location ).pathname ).toBe( '/wp-login.php' );
		await context.close();
	} );
} );
