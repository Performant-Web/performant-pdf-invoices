import path from 'node:path';
import { execFileSync } from 'node:child_process';
import type { Browser, Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

const SCREEN = 'admin.php?page=perfpdf';
const OUR_ASSETS = '[src*="/plugins/performant-pdf-invoices/"], link[href*="/plugins/performant-pdf-invoices/"]';
const LOGO = path.join( __dirname, 'fixtures/perfpdf-logo.png' );

// WP-CLI on the site under test: directly when the tests run in the site's container (bin/check), else wp-env.
function wp( ...args: string[] ): void {
	const options = { stdio: 'ignore', cwd: process.env.PERFPDF_WP_ROOT } as const;
	if ( process.env.PERFPDF_WP_ROOT ) {
		execFileSync( 'wp', args, options );
	} else {
		execFileSync( 'npx', [ 'wp-env', 'run', 'tests-cli', 'wp', ...args ], { stdio: 'ignore' } );
	}
}

function resetSettings(): void {
	try {
		wp( 'option', 'delete', 'perfpdf_settings' );
	} catch {
		// Nothing saved yet.
	}
}

// Log in through the form's POST, without loading the dashboard it redirects to (slow with WooCommerce).
async function logInAs( browser: Browser, baseURL: string, username: string, password: string ): Promise< Page > {
	const context = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
	await context.request.get( '/wp-login.php' ); // Sets WordPress's test cookie.
	const response = await context.request.post( '/wp-login.php', {
		form: { log: username, pwd: password, testcookie: '1', 'wp-submit': 'Log In', redirect_to: `${ baseURL }/wp-admin/profile.php` },
		maxRedirects: 0,
	} );
	expect( response.status(), `log in as ${ username }` ).toBe( 302 );
	return context.newPage();
}

async function saveAndReload( page: Page ): Promise< void > {
	await page.getByRole( 'button', { name: 'Save Changes' } ).click();
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
	await page.reload();
}

test.describe( 'Settings screen', () => {
	const password = `Pw-${ Date.now() }-perfpdf!`;
	const users: Record< string, { id: number; username: string } > = {};
	let logo = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		// As smoke.spec.ts: WordPress keys the plugin by its file, not its name.
		await requestUtils.rest( {
			method: 'PUT',
			path: '/wp/v2/plugins/performant-pdf-invoices/performant-pdf-invoices',
			data: { status: 'active' },
		} );
		for ( const role of [ 'shop_manager', 'customer', 'editor' ] ) {
			const username = `perfpdf-${ role }-${ Date.now() }`;
			const user = ( await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/users',
				data: { username, password, email: `${ username }@example.com`, roles: [ role ] },
			} ) ) as { id: number };
			users[ role ] = { id: user.id, username };
		}
		logo = ( ( await requestUtils.uploadMedia( LOGO ) ) as { id: number } ).id;
		resetSettings();
	} );

	test.afterAll( async ( { requestUtils } ) => {
		for ( const { id } of Object.values( users ) ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ id }`, params: { force: true, reassign: 1 } } );
		}
		if ( logo ) {
			await requestUtils.deleteMedia( logo );
		}
		resetSettings();
	} );

	test( 'an administrator changes every field, saves, and the values are kept', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'index.php' );
		await expect( page.locator( '#adminmenu a[href="admin.php?page=perfpdf"]' ) ).toHaveText( 'PDF Invoices' );
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'heading', { name: 'PDF Invoices', level: 1 } ) ).toBeVisible();
		await expect( page.getByLabel( 'Accent colour' ) ).toHaveValue( '#1a1a1a' );
		await expect( page.getByRole( 'group', { name: 'Create the invoice when an order becomes' } ).getByLabel( 'Completed' ) ).toBeChecked();

		await page.getByLabel( 'Shop name' ).fill( 'Corner Shop' );
		await page.getByLabel( 'Address' ).fill( '1 High Street\nLeeds' );
		await page.getByLabel( 'Tax ID' ).fill( 'GB123456789' );
		await page.getByLabel( 'Accent colour' ).fill( '#336699' );
		await page.getByLabel( 'Footer text' ).fill( 'Thank you for shopping with us.' );

		await page.getByRole( 'button', { name: 'Choose logo' } ).click();
		const modal = page.locator( '.media-modal' );
		await modal.getByRole( 'tab', { name: 'Media Library' } ).click();
		await modal.locator( `li.attachment[data-id="${ logo }"]` ).click();
		await modal.getByRole( 'button', { name: 'Use this logo' } ).click();
		await expect( page.locator( '#perfpdf-logo-preview img' ) ).toBeVisible();

		const invoice = page.getByRole( 'group', { name: 'Create the invoice when an order becomes' } );
		const slip = page.getByRole( 'group', { name: 'Create the packing slip when an order becomes' } );
		await invoice.getByLabel( 'Processing' ).uncheck();
		await invoice.getByLabel( 'On hold' ).check();
		await slip.getByLabel( 'Completed' ).check();

		await page.getByLabel( 'Prefix' ).fill( 'INV-{year}-' );
		await page.getByLabel( 'Suffix' ).fill( '-A' );
		await page.getByLabel( 'Digits' ).fill( '6' );
		await page.getByLabel( 'Start again at 1 each year' ).check();
		await page.getByLabel( 'Start numbering at' ).fill( '1000' );
		await page.getByLabel( /Keep no files/ ).check();

		await saveAndReload( page );

		await expect( page.getByLabel( 'Shop name' ) ).toHaveValue( 'Corner Shop' );
		await expect( page.getByLabel( 'Address' ) ).toHaveValue( '1 High Street\nLeeds' );
		await expect( page.getByLabel( 'Tax ID' ) ).toHaveValue( 'GB123456789' );
		await expect( page.getByLabel( 'Accent colour' ) ).toHaveValue( '#336699' );
		await expect( page.getByLabel( 'Footer text' ) ).toHaveValue( 'Thank you for shopping with us.' );
		await expect( page.locator( '#perfpdf-logo' ) ).toHaveValue( String( logo ) );
		await expect( page.locator( '#perfpdf-logo-preview img' ) ).toBeVisible();
		await expect( invoice.getByLabel( 'Processing' ) ).not.toBeChecked();
		await expect( invoice.getByLabel( 'Completed' ) ).toBeChecked();
		await expect( invoice.getByLabel( 'On hold' ) ).toBeChecked();
		await expect( slip.getByLabel( 'Processing' ) ).toBeChecked();
		await expect( slip.getByLabel( 'Completed' ) ).toBeChecked();
		await expect( page.getByLabel( 'Prefix' ) ).toHaveValue( 'INV-{year}-' );
		await expect( page.getByLabel( 'Suffix' ) ).toHaveValue( '-A' );
		await expect( page.getByLabel( 'Digits' ) ).toHaveValue( '6' );
		await expect( page.getByLabel( 'Start again at 1 each year' ) ).toBeChecked();
		await expect( page.getByLabel( 'Start numbering at' ) ).toHaveValue( '1000' );
		await expect( page.getByLabel( /Keep no files/ ) ).toBeChecked();

		// Removing the logo is kept too.
		await page.getByRole( 'button', { name: 'Remove logo' } ).click();
		await expect( page.getByRole( 'button', { name: 'Remove logo' } ) ).toBeHidden();
		await saveAndReload( page );
		await expect( page.locator( '#perfpdf-logo' ) ).toHaveValue( '0' );
		await expect( page.locator( '#perfpdf-logo-preview img' ) ).toHaveCount( 0 );
	} );

	test( 'every field has a visible label', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const fields = page.locator( 'form[action="options.php"] :is(input, textarea, select):not([type="hidden"]):not([type="submit"])' );
		expect( await fields.count() ).toBeGreaterThan( 20 );
		for ( const field of await fields.all() ) {
			const label = await field.evaluate( ( el ) => {
				const labels = ( el as HTMLInputElement ).labels;
				return labels && labels.length && labels[ 0 ].checkVisibility() ? labels[ 0 ].textContent?.trim() : '';
			} );
			expect( label, await field.getAttribute( 'id' ) ?? '' ).toBeTruthy();
		}
	} );

	test( 'the form works with the keyboard only', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const reset = page.getByLabel( 'Start again at 1 each year' );
		const wasChecked = await reset.isChecked();

		await page.getByLabel( 'Shop name' ).focus();
		await page.keyboard.press( 'ControlOrMeta+a' );
		await page.keyboard.type( 'Keyboard Shop' );

		const visited: string[] = [];
		for ( let i = 0; i < 80; i++ ) {
			await page.keyboard.press( 'Tab' );
			const id = await page.evaluate( () => document.activeElement?.id ?? '' );
			visited.push( id );
			if ( id === 'perfpdf-yearly_reset' ) {
				await page.keyboard.press( 'Space' );
			}
			if ( id === 'submit' ) {
				break;
			}
		}
		for ( const id of [ 'perfpdf-address', 'perfpdf-tax_id', 'perfpdf-logo-choose', 'perfpdf-accent', 'perfpdf-footer', 'perfpdf-invoice_statuses-processing', 'perfpdf-packing_slip_statuses-processing', 'perfpdf-prefix', 'perfpdf-suffix', 'perfpdf-padding', 'perfpdf-yearly_reset', 'perfpdf-start_number', 'submit' ] ) {
			expect( visited ).toContain( id );
		}
		expect( visited.some( ( id ) => id.startsWith( 'perfpdf-storage-' ) ) ).toBe( true );

		await page.keyboard.press( 'Enter' );
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
		await expect( page.getByLabel( 'Shop name' ) ).toHaveValue( 'Keyboard Shop' );
		await expect( reset ).toBeChecked( { checked: ! wasChecked } );
	} );

	test( 'a shop manager can open and save the screen', async ( { browser, baseURL } ) => {
		const page = await logInAs( browser, baseURL!, users.shop_manager.username, password );
		await page.goto( `/wp-admin/${ SCREEN }` );
		await page.getByLabel( 'Tax ID' ).fill( 'SM-42' );
		await saveAndReload( page );
		await expect( page.getByLabel( 'Tax ID' ) ).toHaveValue( 'SM-42' );
		await page.context().close();
	} );

	test( 'a customer and an editor cannot open the screen', async ( { browser, baseURL } ) => {
		// WordPress's "not allowed" page for anyone without manage_woocommerce who can use wp-admin.
		const editor = await logInAs( browser, baseURL!, users.editor.username, password );
		await editor.goto( `/wp-admin/${ SCREEN }` );
		await expect( editor.getByText( 'Sorry, you are not allowed to access this page.' ) ).toBeVisible();
		await expect( editor.locator( '#perfpdf-shop_name' ) ).toHaveCount( 0 );
		await editor.context().close();

		// WooCommerce sends customers from wp-admin to My account before WordPress checks the page;
		// if it lets them through, they get the same "not allowed" page.
		const customer = await logInAs( browser, baseURL!, users.customer.username, password );
		await customer.goto( `/wp-admin/${ SCREEN }` );
		await expect( customer.locator( '#perfpdf-shop_name' ) ).toHaveCount( 0 );
		if ( new URL( customer.url() ).pathname.startsWith( '/wp-admin/' ) ) {
			await expect( customer.getByText( 'Sorry, you are not allowed to access this page.' ) ).toBeVisible();
		}
		await customer.context().close();
	} );

	test( 'no asset of ours loads on other screens or the front end', async ( { admin, page } ) => {
		for ( const screen of [ 'index.php', 'plugins.php', 'options-general.php', 'upload.php' ] ) {
			await admin.visitAdminPage( screen );
			await expect( page.locator( OUR_ASSETS ), screen ).toHaveCount( 0 );
		}
		await page.goto( '/' );
		await expect( page.locator( OUR_ASSETS ) ).toHaveCount( 0 );

		await admin.visitAdminPage( SCREEN );
		await expect( page.locator( 'script[src*="/plugins/performant-pdf-invoices/assets/admin/settings.js"]' ) ).toHaveCount( 1 );
	} );
} );
