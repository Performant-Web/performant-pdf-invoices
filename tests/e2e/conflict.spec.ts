import path from 'node:path';
import type { Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog, testsCli } from './utils/debug-log';
import { downloadFromOrderScreen } from './utils/orders';
import { pdfText } from './utils/pdf-text';

// Conflict suite (STANDARDS §7.4, QUALITY §2, performant-pdf-invoices#94): the main PDF flows with the
// plugins stores most often run next to ours active, the same set as performant-cron-manager's (its SPEC §11).
// WooCommerce is already in the stack. Each plugin is installed (latest stable) and activated in beforeAll,
// and afterAll puts every one back as it was, however the spec ends: deleted if the spec installed it,
// left installed, active or not as before, if it was already there (the dev image ships Query Monitor).
//
// The install is WP-CLI's download from downloads.wordpress.org, not ours; org/no-outbound.spec.ts runs after
// this file and its afterAll. A stack without network (the agent's) can put <slug>.zip files in
// tests/e2e/.conflict-plugins/ (gitignored); WP-CLI installs from those instead.
//
// Another plugin's own notices don't fail us: only lines from our files, and fatal errors, do (ourLogLines).
// A check that fails because of our code gets its own issue and test.fixme with that issue's number.

const PLUGINS = [ 'query-monitor', 'litespeed-cache', 'wp-mail-smtp', 'wordfence', 'jetpack', 'elementor', 'wordpress-seo' ];
const OURS = '/plugins/performant-pdf-invoices/';
const SCREEN = '/wp-admin/admin.php?page=perfpdf';
const LOGO = path.join( __dirname, 'fixtures/perfpdf-logo.png' );
const ZIPS = 'wp-content/plugins/performant-pdf-invoices/tests/e2e/.conflict-plugins';
const HARNESS = 'wp-content/plugins/performant-pdf-invoices/tests/e2e/fixtures/perf-harness-loader.php';
const MU_PLUGIN = 'wp-content/mu-plugins/perfpdf-perf-harness.php';
const RESULTS = 'wp-content/uploads/perfpdf-e2e';
// Classes of ours a front-end request may load (SPEC §7), as org/frontend-zero.spec.ts lists them.
const FRONT_END_CLASSES = [ 'src/Requirements.php', 'src/Autoloader.php', 'src/Plugin.php', 'src/Account.php', 'src/Documents.php', 'src/Download.php' ];

type Listed = { name: string; status: string; version: string };

const quote = ( arg: string ) => `'${ arg.replace( /'/g, `'\\''` ) }'`;
// WP-CLI with room for all seven: PHP's default 128 MB runs out loading them. The image's wp is a phar, which
// ignores WP_CLI_PHP_ARGS, so the limit goes to php directly (as bin/check's budget step does).
const WP = 'php -d memory_limit=512M "$(command -v wp)"';
const wp = ( ...args: string[] ) => testsCli( [ WP, ...args.map( quote ) ].join( ' ' ) ).trim();
// Without loading any plugin's code, so a plugin that breaks can't stop the clean-up or the check after it.
const bare = ( ...args: string[] ) => wp( ...args, '--skip-plugins', '--skip-themes' );
const pluginList = (): Listed[] => JSON.parse( bare( 'plugin', 'list', '--fields=name,status,version', '--format=json' ) );

/** The plugin's local zip when there is one (an offline stack), else its slug: WP-CLI downloads the latest stable. */
const source = ( slug: string ) => testsCli( `test -f ${ ZIPS }/${ slug }.zip && echo ${ ZIPS }/${ slug }.zip || echo ${ slug }` ).trim();

/** Our screen, again if a plugin's first-run redirect (a setup wizard) took the browser elsewhere. */
async function openScreen( page: Page, url: string ): Promise< void > {
	for ( let i = 0; i < 3 && ! page.url().endsWith( url ); i++ ) {
		// Not "load": a plugin's third-party assets (Jetpack's, Elementor's) may never finish on an offline stack.
		await page.goto( url, { waitUntil: 'domcontentloaded' } );
	}
	expect( page.url(), 'a first-run redirect kept us from the screen' ).toContain( url );
}

/** Browser console errors and uncaught exceptions that come from our files. */
function ourConsoleErrors( page: Page ): string[] {
	const errors: string[] = [];
	page.on( 'console', ( message ) => {
		if ( message.type() === 'error' && message.location().url.includes( OURS ) ) {
			errors.push( `${ message.location().url }: ${ message.text() }` );
		}
	} );
	page.on( 'pageerror', ( error ) => {
		if ( ( error.stack ?? '' ).includes( OURS ) ) {
			errors.push( error.stack! );
		}
	} );
	return errors;
}

// In every bin/check --full while it adds under 3 minutes (#94); it reports its own time.
test.describe( 'Conflict suite: the common plugins active alongside ours', () => {
	// One install for all the checks: Playwright starts a new worker, and runs beforeAll again, after a failure.
	test.describe.configure( { mode: 'serial', timeout: 180_000 } );
	const before = new Map< string, Listed >();
	const installed: string[] = [];
	let net = '';
	let started = 0;
	let product = 0;
	let order = 0;
	let logo = 0;

	// Other hosts are refused in the browser: the plugins' web fonts, avatars and CDN scripts can hang a page's
	// parsing on a stack without network, and the checks are about this site only. Requests are still seen.
	test.beforeEach( async ( { context, baseURL } ) => {
		const site = new URL( baseURL! ).host;
		await context.route( ( url ) => url.host !== site, ( route ) => route.abort() );
	} );

	test.beforeAll( async ( { requestUtils } ) => {
		test.setTimeout( 300_000 );
		started = Date.now();
		net = wp( 'eval', 'echo is_multisite() ? "--network" : "";' );
		const flags = net ? [ net ] : [];
		wp( 'plugin', 'activate', 'performant-pdf-invoices', ...flags );
		for ( const plugin of pluginList() ) {
			if ( PLUGINS.includes( plugin.name ) ) {
				before.set( plugin.name, plugin );
			}
		}
		// Installed with no plugin loaded: on a fresh site, the WP-CLI run after a plugin's first activation can end
		// early with exit 0 and no output (a first-run redirect), and the install in it never happened (#94).
		const missing = PLUGINS.filter( ( slug ) => ! before.has( slug ) );
		installed.push( ...missing ); // Before the install, so afterAll deletes a half-finished one too.
		if ( missing.length ) {
			bare( 'plugin', 'install', ...missing.map( source ) );
		}
		// Activated with the others loaded, so their hooks run next to each other. The same early end can cut an
		// activation run short, so the ones still inactive get another run; the check below fails if one stays so.
		for ( let attempt = 1; attempt <= 3; attempt++ ) {
			const inactive = pluginList().filter( ( p ) => PLUGINS.includes( p.name ) && ! p.status.startsWith( 'active' ) ).map( ( p ) => p.name );
			if ( ! inactive.length ) {
				break;
			}
			if ( attempt > 1 ) {
				console.log( `Conflict suite: activating again (run ${ attempt }): ${ inactive.join( ' ' ) }` );
			}
			wp( 'plugin', 'activate', ...inactive, ...flags );
		}
		const now = pluginList();
		const versions = PLUGINS.map( ( slug ) => now.find( ( p ) => p.name === slug ) );
		console.log( `Conflict suite, active alongside ours:\n${ versions.map( ( p ) => `  ${ p?.name } ${ p?.version } (${ p?.status })` ).join( '\n' ) }` );
		for ( const plugin of versions ) {
			expect( plugin?.status, `${ plugin?.name } is active` ).toMatch( /^active/ );
		}

		wp( 'eval', 'global $wpdb; $wpdb->suppress_errors( true ); $wpdb->query( "DELETE FROM " . Performant\\PdfInvoices\\Sequence::table() ); delete_option( "perfpdf_settings" );' );
		logo = ( ( await requestUtils.uploadMedia( LOGO ) ) as { id: number } ).id;
		product = ( ( await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/products',
			data: { name: 'Conflict suite mug', regular_price: '12.00', status: 'publish' },
		} ) ) as { id: number } ).id;
		order = ( ( await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/orders',
			data: {
				// On hold: not an invoice status by default, so the invoice is not issued automatically (#148) and
				// "Create PDF invoice" is still offered.
				status: 'on-hold',
				billing: { first_name: 'Connie', last_name: 'Conflict', country: 'DE', email: 'connie@example.com' },
				line_items: [ { product_id: product, quantity: 1 } ],
			},
		} ) ) as { id: number } ).id;
		console.log( `Conflict suite: plugins and fixtures ready in ${ Math.round( ( Date.now() - started ) / 1000 ) } s` );
	} );

	// Always, even when a test failed: the seven don't stay on the tests site.
	test.afterAll( async ( { requestUtils } ) => {
		test.setTimeout( 120_000 );
		const flags = net ? [ net ] : [];
		try {
			if ( order ) {
				await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/orders/${ order }`, params: { force: true } } );
			}
			if ( product ) {
				await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/products/${ product }`, params: { force: true } } );
			}
			if ( logo ) {
				await requestUtils.deleteMedia( logo );
			}
		} finally {
			testsCli( `rm -f ${ MU_PLUGIN } && rm -rf ${ RESULTS }` );
			testsCli( `${ WP } plugin deactivate ${ PLUGINS.join( ' ' ) } ${ net } --skip-plugins --skip-themes --quiet 2>/dev/null || true` );
			if ( installed.length ) {
				testsCli( `${ WP } plugin delete ${ installed.join( ' ' ) } --skip-plugins --skip-themes --quiet 2>/dev/null || true` );
			}
			for ( const plugin of before.values() ) {
				if ( plugin.status.startsWith( 'active' ) ) {
					wp( 'plugin', 'activate', plugin.name, ...flags );
				}
			}
			wp( 'eval', 'global $wpdb; $wpdb->suppress_errors( true ); $wpdb->query( "DELETE FROM " . Performant\\PdfInvoices\\Sequence::table() ); delete_option( "perfpdf_settings" );' );
		}

		// None of the seven is left as the spec made it: the ones it installed are gone, the others as they were.
		const after = pluginList();
		for ( const slug of PLUGINS ) {
			const now = after.find( ( p ) => p.name === slug );
			const was = before.get( slug );
			expect( now?.status, `${ slug } is back as it was before the conflict suite` ).toBe( was?.status );
		}
		console.log( `Conflict suite: ${ Math.round( ( Date.now() - started ) / 1000 ) } s in all, install to clean-up` );
	} );

	test( 'the Settings, Status and Support tabs load with no notice or console error of ours', async ( { page } ) => {
		const errors = ourConsoleErrors( page );
		clearDebugLog();
		for ( const [ tab, url ] of [ [ 'Settings', SCREEN ], [ 'Status', `${ SCREEN }&tab=status` ], [ 'Support', `${ SCREEN }&tab=support` ] ] ) {
			await openScreen( page, url );
			await expect( page.getByRole( 'heading', { name: 'PDF Invoices', level: 1 } ), tab ).toBeVisible();
			await expect( page.getByRole( 'navigation', { name: 'PDF Invoices screens' } ).getByRole( 'link', { name: tab } ) ).toHaveAttribute( 'aria-current', 'page' );
		}
		expect( ourLogLines( readDebugLog() ), 'debug.log lines from our files, or fatal errors' ).toEqual( [] );
		expect( errors, 'browser console errors from our scripts' ).toEqual( [] );
	} );

	test( '"Create PDF invoice" issues the invoice and its download is a valid PDF', async ( { admin, page } ) => {
		const errors = ourConsoleErrors( page );
		clearDebugLog();
		await openScreen( page, `/wp-admin/admin.php?page=wc-orders&action=edit&id=${ order }` );
		await page.locator( 'select[name="wc_order_action"]' ).selectOption( 'perfpdf_create_invoice' );
		await page.locator( '#woocommerce-order-actions' ).getByRole( 'button', { name: 'Update' } ).click();
		await expect( page.locator( '#woocommerce-order-notes' ).getByText( 'PDF invoice 1 issued.' ) ).toBeVisible();

		const { pdf } = await downloadFromOrderScreen( admin, page, order );
		expect( pdfText( pdf ) ).toContain( 'Conflict suite mug' );
		expect( ourLogLines( readDebugLog() ), 'debug.log lines from our files, or fatal errors' ).toEqual( [] );
		expect( errors, 'browser console errors from our scripts' ).toEqual( [] );
	} );

	test( 'saving the Settings tab keeps every value, logo included', async ( { page } ) => {
		const errors = ourConsoleErrors( page );
		await openScreen( page, SCREEN );
		await page.getByLabel( 'Shop name' ).fill( 'Conflict Shop' );
		await page.getByLabel( 'Address' ).fill( '1 High Street\nLeeds' );
		await page.getByLabel( 'Tax ID' ).fill( 'GB123456789' );
		await page.getByLabel( 'Accent colour' ).fill( '#336699' );
		await page.getByLabel( 'Footer text' ).fill( 'Thank you for shopping with us.' );

		// The logo picker: our script and the media modal, next to Elementor's and Jetpack's admin scripts.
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

		// Admin pages take seconds with all seven active: wait for the redirect back, not the default 5 s.
		await page.getByRole( 'button', { name: 'Save Changes' } ).click();
		// "commit", not a load state: a plugin's web font request can hold DOMContentLoaded on an offline stack.
		await page.waitForURL( /settings-updated=true/, { waitUntil: 'commit', timeout: 60_000 } );
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible( { timeout: 30_000 } );
		await page.reload( { waitUntil: 'commit' } );

		await expect( page.getByLabel( 'Shop name' ) ).toHaveValue( 'Conflict Shop', { timeout: 30_000 } );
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
		expect( errors, 'browser console errors from our scripts' ).toEqual( [] );
	} );

	test.describe( 'front end, logged out (Must never 6)', () => {
		test.use( { storageState: { cookies: [], origins: [] } } );
		// The PHP files of ours each front-end request included, from the harness (as org/frontend-zero.spec.ts).
		let files: string[] = [];

		test( 'the home and shop pages include no PDF code and no file of ours', async ( { page } ) => {
			testsCli( `mkdir -p wp-content/mu-plugins && cp ${ HARNESS } ${ MU_PLUGIN } && rm -rf ${ RESULTS }` );
			const shop = wp( 'eval', 'echo wc_get_page_permalink( "shop" );' );
			const requests: string[] = [];
			page.on( 'request', ( request ) => requests.push( request.url() ) );

			for ( const [ name, url ] of [ [ 'home', '/' ], [ 'shop', new URL( shop ).pathname ] ] ) {
				const response = await page.goto( url, { waitUntil: 'domcontentloaded' } );
				expect( response!.ok(), `${ name } answered ${ response!.status() }` ).toBe( true );
				// Bounded: another plugin's third-party assets may never finish on an offline stack.
				await page.waitForLoadState( 'load', { timeout: 15_000 } ).catch( () => undefined );
				const html = await response!.text();
				expect.soft( html.match( /[^"'\s]*\\?\/performant-pdf-invoices\\?\/[^"'\s]*/g ) ?? [], `our URLs in the ${ name } page's HTML` ).toEqual( [] );
			}
			expect.soft( requests.filter( ( url ) => new URL( url ).pathname.includes( OURS ) ), 'requests for our files' ).toEqual( [] );

			const logged = testsCli( `cat ${ RESULTS }/requests.jsonl 2>/dev/null || true` )
				.split( '\n' )
				.filter( ( line ) => line.startsWith( '{' ) )
				.map( ( line ) => JSON.parse( line ) as { files: string[] } );
			expect( logged.length, 'the harness logged the front-end requests' ).toBeGreaterThan( 0 );
			files = [ ...new Set( logged.flatMap( ( request ) => request.files ) ) ];
			expect( files.filter( ( file ) => file.startsWith( 'vendor-prefixed/' ) ), 'Must never 6, PDF code on the front end' ).toEqual( [] );
		} );

		// #108: another plugin's add_option() on the front end runs our wp_default_autoload_value filter, which must
		// not load src/Settings.php (SPEC §7's front-end list).
		test( 'only the allowed classes of ours load', () => {
			expect( files.length, 'the test above read the harness' ).toBeGreaterThan( 0 );
			expect( files.filter( ( file ) => file.startsWith( 'src/' ) && ! FRONT_END_CLASSES.includes( file ) ), 'SPEC §7, a class not allowed on the front end' ).toEqual( [] );
		} );
	} );
} );
