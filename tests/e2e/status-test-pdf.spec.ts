import { execFileSync } from 'node:child_process';
import type { Browser, Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

const SCREEN = 'admin.php?page=perfpdf&tab=status';
const SCRIPTS = [ 'Latin', 'Greek', 'Cyrillic', 'Hebrew', 'Arabic', 'Chinese', 'Japanese', 'Korean' ];

// WP-CLI on the site under test: directly when the tests run in the site's container (bin/check), else wp-env.
function wp( ...args: string[] ): string {
	if ( process.env.PERFPDF_WP_ROOT ) {
		return execFileSync( 'wp', args, { cwd: process.env.PERFPDF_WP_ROOT, encoding: 'utf8' } );
	}
	return execFileSync( 'npx', [ 'wp-env', 'run', 'tests-cli', 'wp', ...args ], { encoding: 'utf8' } );
}

// The invoice sequences, to show that a test print takes no number.
function sequences(): string {
	return wp( 'eval', 'echo wp_json_encode( Performant\\PdfInvoices\\Sequence::all() );' );
}

// Log in through the form's POST, without loading the dashboard it redirects to (as status.spec.ts).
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

// axe-core comes with @wordpress/scripts (through eslint-plugin-jsx-a11y): no dependency of our own.
async function seriousViolations( page: Page ): Promise< string[] > {
	await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
	const results = await page.evaluate( () =>
		( window as unknown as { axe: { run: ( context: unknown, options: unknown ) => Promise< { violations: { id: string; impact: string | null; nodes: unknown[] }[] } > } } ).axe.run(
			{ include: [ '#wpbody-content .wrap' ] },
			{ runOnly: [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice' ] }
		)
	);
	return results.violations
		.filter( ( v ) => v.impact === 'serious' || v.impact === 'critical' )
		.map( ( v ) => `${ v.id } (${ v.impact }, ${ v.nodes.length } nodes)` );
}

test.describe( 'Status tab: test PDF and fonts', () => {
	const password = `Pw-${ Date.now() }-perfpdf!`;
	let manager = { id: 0, username: '' };

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'PUT',
			path: '/wp/v2/plugins/performant-pdf-invoices/performant-pdf-invoices',
			data: { status: 'active' },
		} );
		const username = `perfpdf-testpdf-${ Date.now() }`;
		const user = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/users',
			data: { username, password, email: `${ username }@example.com`, roles: [ 'shop_manager' ] },
		} ) ) as { id: number };
		manager = { id: user.id, username };
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( manager.id ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ manager.id }`, params: { force: true, reassign: 1 } } );
		}
	} );

	test( 'a shop manager prints a test PDF from the keyboard, in a new tab', async ( { browser, baseURL } ) => {
		const page = await logInAs( browser, baseURL!, manager.username, password );
		await page.goto( `/wp-admin/${ SCREEN }` );
		const before = sequences();

		// From the open tab, Tab reaches the button.
		await page.locator( '.nav-tab-active' ).focus();
		let reached = false;
		for ( let i = 0; i < 10 && ! reached; i++ ) {
			await page.keyboard.press( 'Tab' );
			reached = await page.evaluate( () => document.activeElement?.id === 'perfpdf-test-pdf' );
		}
		expect( reached, 'Tab reaches "Print a test PDF"' ).toBe( true );
		await expect( page.locator( ':focus' ) ).toHaveText( 'Print a test PDF' );
		await page.screenshot( { path: test.info().outputPath( 'status-test-pdf-tab.png' ), fullPage: true } );

		const response = page.context().waitForEvent( 'response', ( r ) => r.url().includes( '/wp-admin/admin-post.php' ) && r.request().method() === 'POST' );
		const popup = page.waitForEvent( 'popup' );
		await page.keyboard.press( 'Enter' );
		await popup;
		const pdf = await response;

		expect( pdf.status() ).toBe( 200 );
		expect( pdf.headers()[ 'content-type' ] ).toBe( 'application/pdf' );
		expect( pdf.headers()[ 'content-disposition' ] ).toBe( 'inline; filename="pdf-invoices-test.pdf"' );
		expect( sequences(), 'a test print takes no invoice number' ).toBe( before );
		await page.context().close();
	} );

	test( 'the Fonts table has a result for each of the eight scripts', async ( { browser, baseURL } ) => {
		const page = await logInAs( browser, baseURL!, manager.username, password );
		await page.goto( `/wp-admin/${ SCREEN }` );
		const table = page.getByRole( 'table', { name: 'Fonts' } );
		await expect( table.getByRole( 'row' ) ).toHaveCount( SCRIPTS.length + 1 );
		for ( const script of SCRIPTS ) {
			const row = table.getByRole( 'row', { name: new RegExp( `^${ script }\\b` ) } );
			await expect( row.getByRole( 'cell' ).last() ).toHaveText( /^(Covered|Missing \d+ of \d+ characters)$/ );
		}
		for ( const script of [ 'Latin', 'Greek', 'Cyrillic' ] ) {
			await expect( table.getByRole( 'row', { name: new RegExp( `^${ script }\\b` ) } ).getByRole( 'cell' ).last() ).toHaveText( 'Covered' );
		}
		await expect( page.getByText( 'Covered means the PDF fonts have these characters' ) ).toBeVisible();
		expect( await seriousViolations( page ) ).toEqual( [] );
		await page.context().close();
	} );
} );
