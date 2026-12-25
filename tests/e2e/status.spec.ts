import { execFileSync } from 'node:child_process';
import type { Browser, Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { seriousViolations } from './utils/axe';
import { deleteOrders, orderWithInvoice } from './utils/orders';

const SCREEN = 'admin.php?page=perfpdf&tab=status';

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

// Log in through the form's POST, without loading the dashboard it redirects to (as settings.spec.ts).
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

test.describe( 'Status tab', () => {
	const password = `Pw-${ Date.now() }-perfpdf!`;
	const users: Record< string, { id: number; username: string } > = {};
	let orderId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'PUT',
			path: '/wp/v2/plugins/performant-pdf-invoices/performant-pdf-invoices',
			data: { status: 'active' },
		} );
		for ( const role of [ 'shop_manager', 'customer' ] ) {
			const username = `perfpdf-status-${ role }-${ Date.now() }`;
			const user = ( await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/users',
				data: { username, password, email: `${ username }@example.com`, roles: [ role ] },
			} ) ) as { id: number };
			users[ role ] = { id: user.id, username };
		}
		resetNumbering();
		const order = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/orders',
			data: {
				status: 'processing',
				billing: { first_name: 'Erika', last_name: 'Statusfrau', country: 'DE', email: 'erika@example.com' },
				shipping: { first_name: 'Lager', last_name: 'Statusfrau', address_1: 'Lagerweg 1', country: 'DE' },
				fee_lines: [ { name: 'Consulting', total: '10.00' } ],
			},
		} ) ) as { id: number };
		orderId = order.id;
		wp( 'eval', `Performant\\PdfInvoices\\Documents::issue( wc_get_order( ${ orderId } ) );` );
		wp( 'eval', `Performant\\PdfInvoices\\PackingSlips::create( wc_get_order( ${ orderId } ) );` );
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

	test( 'a shop manager sees the issued invoice', async ( { browser, baseURL } ) => {
		const page = await logInAs( browser, baseURL!, users.shop_manager.username, password );
		await page.goto( `/wp-admin/${ SCREEN }` );
		await expect( page.getByRole( 'navigation', { name: 'PDF Invoices screens' } ).getByRole( 'link', { name: 'Status' } ) ).toHaveAttribute( 'aria-current', 'page' );
		const table = page.getByRole( 'table', { name: 'Issued invoices' } );
		const row = table.getByRole( 'row' ).filter( { hasText: 'Erika Statusfrau' } );
		await expect( row ).toHaveCount( 1 );
		await expect( row.getByRole( 'cell' ).first() ).toHaveText( '1' );
		await expect( row.getByRole( 'link' ) ).toHaveAttribute( 'href', new RegExp( `id=${ orderId }|post=${ orderId }` ) );
		await page.screenshot( { path: test.info().outputPath( 'status-tab.png' ), fullPage: true } );
		await page.context().close();
	} );

	test( 'a shop manager sees the packing slip', async ( { browser, baseURL } ) => {
		const page = await logInAs( browser, baseURL!, users.shop_manager.username, password );
		await page.goto( `/wp-admin/${ SCREEN }` );
		const table = page.getByRole( 'table', { name: 'Packing slips' } );
		await expect( page.getByRole( 'heading', { name: 'Packing slips' } ) ).toBeVisible();
		const row = table.getByRole( 'row' ).filter( { hasText: 'Lager Statusfrau' } );
		await expect( row ).toHaveCount( 1 );
		await expect( row.getByRole( 'link' ) ).toHaveAttribute( 'href', new RegExp( `id=${ orderId }|post=${ orderId }` ) );
		// The order has one fee and no products: a fee is not a line the packing slip ships.
		await expect( row.getByRole( 'cell' ).last() ).toHaveText( '0' );
		await expect( row.locator( 'time' ) ).toHaveAttribute( 'datetime', /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/ );
		await page.locator( 'table.perfpdf-packing-slips' ).screenshot( { path: test.info().outputPath( 'status-packing-slips.png' ) } );
		await page.context().close();
	} );

	test( 'the checks say all passed on a healthy site', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=perfpdf&tab=status' );
		await expect( page.getByRole( 'heading', { name: 'Checks' } ) ).toBeVisible();
		await expect( page.getByText( 'All checks passed.' ) ).toBeVisible();
		await expect( page.getByRole( 'table', { name: 'Checks' } ) ).toHaveCount( 0 );
		await expect( page.locator( '.perfpdf-checks-help' ) ).toHaveCount( 0 );
	} );

	test( 'a missing numbering table shows as a failed check with its cause and fix', async ( { admin, page } ) => {
		wp( 'eval', 'global $wpdb; $wpdb->query( "DROP TABLE IF EXISTS " . Performant\\PdfInvoices\\Sequence::table() );' );
		try {
			await admin.visitAdminPage( 'admin.php', 'page=perfpdf&tab=status' );
			const row = page.getByRole( 'table', { name: 'Checks' } ).getByRole( 'row', { name: /Invoice numbering table/ } );
			await expect( row ).toContainText( 'Failed' );
			await expect( row ).toContainText( 'The invoice numbering table is missing, so no invoice can be issued.' );
			await expect( row ).toContainText( 'Fix: Deactivate and activate PDF Invoices to create it.' );
			await expect( page.getByText( 'All checks passed.' ) ).toHaveCount( 0 );
			await expect( page.locator( '.perfpdf-checks-help' ) ).toHaveText( 'Need help? Copy diagnostics and paste them into a support request.' );
			await page.screenshot( { path: test.info().outputPath( 'status-checks-failed.png' ), fullPage: true } );
			expect( await seriousViolations( page ) ).toEqual( [] );

			await page.locator( '.perfpdf-checks-help' ).getByRole( 'link', { name: 'Copy diagnostics' } ).click();
			await expect( page ).toHaveURL( /page=perfpdf&tab=support/ );
			await expect( page.getByRole( 'textbox', { name: 'Diagnostics' } ) ).toBeVisible();
		} finally {
			wp( 'eval', 'Performant\\PdfInvoices\\Sequence::install();' );
		}
	} );

	test( 'a customer cannot open the tab', async ( { browser, baseURL } ) => {
		// As settings.spec.ts: WooCommerce may send customers to My account before WordPress checks the page.
		const page = await logInAs( browser, baseURL!, users.customer.username, password );
		await page.goto( `/wp-admin/${ SCREEN }` );
		await expect( page.getByRole( 'table', { name: 'Issued invoices' } ) ).toHaveCount( 0 );
		if ( new URL( page.url() ).pathname.startsWith( '/wp-admin/' ) ) {
			await expect( page.getByText( 'Sorry, you are not allowed to access this page.' ) ).toBeVisible();
		}
		await page.context().close();
	} );

	test( 'the tabs and the table work from the keyboard', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=perfpdf' );
		await expect( page.getByRole( 'navigation', { name: 'PDF Invoices screens' } ).getByRole( 'link', { name: 'Settings' } ) ).toHaveAttribute( 'aria-current', 'page' );

		await page.locator( '.nav-tab-wrapper a' ).first().focus();
		await page.keyboard.press( 'Tab' );
		await expect( page.locator( ':focus' ) ).toHaveText( 'Status' );
		await page.keyboard.press( 'Enter' );
		await expect( page ).toHaveURL( /tab=status/ );
		await expect( page.locator( '.nav-tab-active' ) ).toHaveText( 'Status' );

		// From the open tab, Tab reaches the order links.
		await page.locator( '.nav-tab-active' ).focus();
		let reached = '';
		for ( let i = 0; i < 10 && ! reached; i++ ) {
			await page.keyboard.press( 'Tab' );
			const href = await page.evaluate( () => ( document.activeElement as HTMLAnchorElement | null )?.closest( 'table' ) ? ( document.activeElement as HTMLAnchorElement ).href : '' );
			reached = href;
		}
		expect( reached ).toMatch( new RegExp( `id=${ orderId }|post=${ orderId }` ) );

		// Tab goes on past the invoices to the packing slip's order link.
		let slip = '';
		for ( let i = 0; i < 60 && ! slip.match( new RegExp( `id=${ orderId }|post=${ orderId }` ) ); i++ ) {
			await page.keyboard.press( 'Tab' );
			slip = await page.evaluate( () => ( document.activeElement?.closest( 'table.perfpdf-packing-slips' ) ? ( document.activeElement as HTMLAnchorElement ).href : '' ) );
		}
		expect( slip ).toMatch( new RegExp( `id=${ orderId }|post=${ orderId }` ) );
		await page.keyboard.press( 'Enter' );
		await expect( page ).toHaveURL( new RegExp( `id=${ orderId }|post=${ orderId }` ) );
	} );

	test( 'axe-core finds no serious or critical violation', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=perfpdf&tab=status' );
		await expect( page.getByRole( 'table', { name: 'Issued invoices' } ) ).toBeVisible();
		await expect( page.getByRole( 'table', { name: 'Packing slips' } ) ).toBeVisible();
		expect( await seriousViolations( page ) ).toEqual( [] );
	} );
} );

test.describe( 'Status tab: waiting to be made in the background', () => {
	const JOB = 'perfpdf_print_invoice';
	let orderId = 0;

	test.beforeAll( () => {
		orderId = orderWithInvoice( {
			currency: 'EUR',
			billing: { first_name: 'Greta', last_name: 'Wartend', country: 'DE' },
			lines: [ { name: 'Notebook', total: '12.00' } ],
		} );
		// Due eleven minutes ago: late. Automation schedules this job in the same group (#23).
		wp( 'eval', `as_schedule_single_action( time() - 11 * MINUTE_IN_SECONDS, '${ JOB }', array( ${ orderId } ), 'perfpdf' );` );
	} );

	test.afterAll( () => {
		wp( 'eval', `as_unschedule_all_actions( '${ JOB }', null, 'perfpdf' );` );
		deleteOrders( [ orderId ] );
	} );

	test( 'a late job is flagged, with its cause, a fix and a Learn more link', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=perfpdf&tab=status' );
		await expect( page.getByRole( 'heading', { name: 'Waiting to be made in the background' } ) ).toBeVisible();
		const row = page
			.getByRole( 'table', { name: 'Waiting to be made in the background' } )
			.getByRole( 'row' )
			.filter( { has: page.getByRole( 'link', { name: `#${ orderId }`, exact: true } ) } );
		await expect( row ).toHaveCount( 1 );
		await expect( row.locator( 'td' ).last() ).toHaveText( 'Late' );
		const warning = page.locator( '.notice-warning' ).filter( { hasText: 'waited more than 10 minutes' } );
		await expect( warning ).toContainText( 'Cause: background jobs run through WordPress' );
		await expect( warning.getByRole( 'link', { name: 'Learn more' } ) ).toHaveAttribute( 'href', /developer\.wordpress\.org/ );
		expect( await seriousViolations( page ) ).toEqual( [] );
	} );

	test( 'the warning is not shown on the Dashboard or the Plugins screen', async ( { admin, page } ) => {
		for ( const screen of [ 'index.php', 'plugins.php' ] ) {
			await admin.visitAdminPage( screen );
			await expect( page.locator( '.notice-warning' ).filter( { hasText: 'waited more than 10 minutes' } ) ).toHaveCount( 0 );
		}
	} );
} );

test.describe( 'Status tables at phone width', () => {
	const JOB = 'perfpdf_print_invoice';
	// The caption and the file name for each table's screenshot.
	const TABLES = [
		{ caption: 'Issued invoices', slug: 'issued' },
		{ caption: 'Packing slips', slug: 'packing-slips' },
		{ caption: 'Waiting to be made in the background', slug: 'queue' },
	];
	let orderId = 0;

	test.beforeAll( () => {
		orderId = orderWithInvoice( {
			currency: 'EUR',
			billing: { first_name: 'Maximiliane Erika', last_name: 'Langnachnamefrau-Statusweg', country: 'DE' },
			lines: [ { name: 'Notebook', total: '12.00' } ],
		} );
		wp( 'eval', `Performant\\PdfInvoices\\PackingSlips::create( wc_get_order( ${ orderId } ) );` );
		// Due eleven minutes ago, so the queue table has a row.
		wp( 'eval', `as_schedule_single_action( time() - 11 * MINUTE_IN_SECONDS, '${ JOB }', array( ${ orderId } ), 'perfpdf' );` );
	} );

	test.afterAll( () => {
		wp( 'eval', `as_unschedule_all_actions( '${ JOB }', null, 'perfpdf' );` );
		deleteOrders( [ orderId ] );
	} );

	for ( const width of [ 390, 1280 ] ) {
		test( `the three tables read at ${ width } px, with a hidden caption each`, async ( { admin, page } ) => {
			await page.setViewportSize( { width, height: 900 } );
			await admin.visitAdminPage( 'admin.php', 'page=perfpdf&tab=status' );
			for ( const { caption, slug } of TABLES ) {
				const table = page.getByRole( 'table', { name: caption } );
				await expect( table ).toBeVisible();
				await expect( table.locator( 'caption' ) ).toHaveClass( /screen-reader-text/ );
				const box = page.locator( '.perfpdf-table-scroll' ).filter( { has: table } );
				await expect( box ).toHaveAttribute( 'role', 'region' );
				await expect( box ).toHaveAttribute( 'aria-label', caption );
				await expect( box ).toHaveAttribute( 'tabindex', '0' );
				if ( width === 390 ) {
					// Each table fits its box, or the box scrolls on the x axis. The long surname in the fixture overflows the Issued invoices table.
					const { fits, scrolls } = await box.evaluate( ( el ) => ( {
						fits: el.scrollWidth <= el.clientWidth,
						scrolls: getComputedStyle( el ).overflowX === 'auto',
					} ) );
					expect( fits || scrolls, `${ caption } fits or scrolls at 390 px` ).toBe( true );
				}
				await table.screenshot( { path: test.info().outputPath( `status-${ slug }-${ width }.png` ) } );
			}
		} );
	}
} );
