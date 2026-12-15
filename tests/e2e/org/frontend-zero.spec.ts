import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { APIRequestContext } from '@playwright/test';
import { testsCli } from '../utils/debug-log';

// SPEC §8, front end: 0 bytes of our code and +0 queries; Must never 6, no PDF code on a front-end page
// load; §7 Account, My Account's invoice button and link read only loaded order meta (#63, QUALITY §3, §5).
// Ported from performant-3d-viewer's frontend-zero.spec (one way across plugins, design-guidance #16).
// A must-use harness (tests/e2e/fixtures/perf-harness.php) logs each front-end request's query count,
// times and the PHP files of ours it included; the spec compares the medians with our plugin active and
// inactive. Checkout is #35's; outbound requests and autoload are #42's.
type Name = 'home' | 'shop' | 'product' | 'cart' | 'orders' | 'view-order';
type Sample = { url: string; tag: string; queries: number; query_ms: number; peak_bytes: number; request_ms: number; files: string[] };
type Setup = { urls: Record< Name, string >; addToCart: string; invoice: string; cookie: { name: string; value: string } };

const NAMES: Name[] = [ 'home', 'shop', 'product', 'cart', 'orders', 'view-order' ];
// My Account → Orders and View order, as the invoiced order's customer: where our button and link appear.
const AS_CUSTOMER: Name[] = [ 'orders', 'view-order' ];

// The only classes of ours a front-end request may load (SPEC §7), as main loads them: the bootstrap's
// (Requirements, Autoloader, Plugin), Account, which Plugin::boot() registers on every front-end request, and on
// My Account the two it reads through: Documents::get() for the invoice record, Download::url() and
// may_download() for the link. One list, so an addition is a visible change. Nothing in vendor-prefixed/
// (Dompdf) is ever allowed (Must never 6).
const FRONT_END_CLASSES = [ 'src/Requirements.php', 'src/Autoloader.php', 'src/Plugin.php', 'src/Account.php', 'src/Documents.php', 'src/Download.php' ];

const OURS = '/performant-pdf-invoices/';
// Our folder in a URL, JSON-escaped (\/performant-pdf-invoices\/) or not.
const OURS_IN_HTML = /[^"'\s]*\\?\/performant-pdf-invoices\\?\/[^"'\s]*/g;
const RUNS = 5;
const PLUGIN = 'wp-content/plugins/performant-pdf-invoices/tests/e2e/fixtures';
const MU_PLUGIN = 'wp-content/mu-plugins/perfpdf-perf-harness.php';
const RESULTS = 'wp-content/uploads/perfpdf-e2e';
const TAG = 'X-Perfpdf-Tag';

const wp = ( args: string ) => testsCli( `wp ${ args }` ).trim();
const fixture = ( action: 'setup' | 'teardown' ) => testsCli( `wp eval-file ${ PLUGIN }/frontend-zero.php ${ action }` );
const harness = ( on: boolean ) =>
	testsCli(
		on
			? `mkdir -p wp-content/mu-plugins && cp ${ PLUGIN }/perf-harness-loader.php ${ MU_PLUGIN } && rm -rf ${ RESULTS }`
			: `rm -f ${ MU_PLUGIN } && rm -rf ${ RESULTS }`
	);
const samples = (): Sample[] =>
	testsCli( `cat ${ RESULTS }/requests.jsonl 2>/dev/null || true` )
		.split( '\n' )
		.filter( ( line ) => line.startsWith( '{' ) )
		.map( ( line ) => JSON.parse( line ) as Sample );

const path = ( url: string ) => {
	const { pathname, search } = new URL( url );
	return pathname + search;
};
const median = ( values: number[] ) => {
	const sorted = [ ...values ].sort( ( a, b ) => a - b );
	return sorted[ Math.floor( sorted.length / 2 ) ];
};

let setup: Setup;

test.describe( 'Org pain suite: front end, +0 queries and 0 bytes (SPEC §8)', () => {
	// As a shopper sees it: logged out. The customer's pages add the customer's cookie.
	test.use( { storageState: { cookies: [], origins: [] } } );

	test.beforeAll( () => {
		wp( 'plugin is-active performant-pdf-invoices' ); // Throws when it isn't: setup issues the invoice.
		harness( true );
		const out = fixture( 'setup' );
		setup = JSON.parse( out.slice( out.indexOf( '{' ) ) );
	} );

	// The harness and the fixture leave the tests site whether the spec passed or failed.
	test.afterAll( () => {
		harness( false );
		fixture( 'teardown' );
	} );

	const cookieFor = ( name: Name, baseURL: string ) =>
		AS_CUSTOMER.includes( name )
			? [ { ...setup.cookie, domain: new URL( baseURL ).hostname, path: '/', expires: -1, httpOnly: true, secure: false, sameSite: 'Lax' as const } ]
			: [];

	test( '+0 queries and no PDF code: medians equal with the plugin active and inactive', async ( { playwright, baseURL }, testInfo ) => {
		test.setTimeout( 300_000 );

		// One fresh cookie jar per request, so every run starts the same: logged out, or the customer's cookie only.
		const load = async ( name: Name, tag: string ) => {
			const context: APIRequestContext = await playwright.request.newContext( {
				baseURL,
				storageState: { cookies: cookieFor( name, baseURL! ), origins: [] },
			} );
			try {
				if ( 'cart' === name ) {
					// An untagged request that puts the product in this jar's cart; only the cart page is measured.
					expect( ( await context.get( path( setup.addToCart ) ) ).ok(), 'add to cart' ).toBe( true );
				}
				const response = await context.get( path( setup.urls[ name ] ), { headers: { [ TAG ]: tag } } );
				expect( response.ok(), `${ setup.urls[ name ] } answered ${ response.status() }` ).toBe( true );
			} finally {
				await context.dispose();
			}
		};
		const measure = async ( state: 'active' | 'inactive' ) => {
			for ( const name of NAMES ) {
				await load( name, 'warm-up' );
				for ( let run = 0; run < RUNS; run++ ) {
					await load( name, `${ state }:${ name }:${ run }` );
				}
			}
		};

		// Any change to the active plugins makes WooCommerce's bundled libraries do extra work on the
		// next requests (Action Scheduler re-checks its migration, Jetpack's connection package refreshes
		// a flag), whichever plugin changed. So both states are measured right after one toggle, and
		// Jetpack's flag, which activating sets and deactivating clears, is cleared both times.
		// Action Scheduler deletes its migration flag on any plugin's deactivation, and until its migration
		// action runs again (from WP-Cron, at no set time) every front-end request makes ~8 more queries; so
		// a state measured before or after that run differed by 8 on every page, at random (#88). The flag is
		// put back to complete after each toggle, as the migration would set it, so both states run without it.
		const net = wp( 'eval "echo is_multisite() ? \'--network\' : \'\';"' );
		const toggle = ( action: 'activate' | 'deactivate' ) => {
			wp( `plugin ${ action } performant-pdf-invoices ${ net }` );
			testsCli( 'wp transient delete jetpack_connection_active_plugins_refresh >/dev/null 2>&1 || true' );
			wp( 'option update action_scheduler_migration_status complete' );
		};
		// WP-Cron is off in the harness for both states (#88); events that fell due run here, before each
		// state, so neither state's requests find work left over from before. A failed run fails the spec rather
		// than measuring with events still pending; with nothing due, WP-CLI runs 0 events and exits 0.
		const runDueCron = () => wp( 'cron event run --due-now' );
		try {
			toggle( 'deactivate' );
			toggle( 'activate' );
			runDueCron();
			await measure( 'active' );
			toggle( 'deactivate' );
			runDueCron();
			await measure( 'inactive' );
		} finally {
			wp( `plugin activate performant-pdf-invoices ${ net }` );
		}

		const all = samples();
		// The raw log goes with the report, so a failure can be read without the check-logs artifact (#88).
		await testInfo.attach( 'requests.jsonl', { body: all.map( ( s ) => JSON.stringify( s ) ).join( '\n' ), contentType: 'text/plain' } );
		const of = ( state: string, name: Name ) => {
			// The last line for a tag is the page itself, after any redirect.
			const byTag = new Map( all.filter( ( s ) => s.tag.startsWith( `${ state }:${ name }:` ) ).map( ( s ) => [ s.tag, s ] ) );
			const runs = [ ...byTag.values() ];
			expect( runs, `the harness logged ${ RUNS } ${ state } requests for ${ setup.urls[ name ] }` ).toHaveLength( RUNS );
			return {
				samples: runs.map( ( s ) => s.queries ),
				queries: median( runs.map( ( s ) => s.queries ) ),
				queryMs: median( runs.map( ( s ) => s.query_ms ) ),
				requestMs: median( runs.map( ( s ) => s.request_ms ) ),
				peakKb: Math.round( median( runs.map( ( s ) => s.peak_bytes ) ) / 1024 ),
				files: [ ...new Set( runs.flatMap( ( s ) => s.files ) ) ].sort(),
			};
		};

		const table = [
			'| Page | Queries active / inactive | Query time ms active / inactive | Request time ms active / inactive | Peak memory KB active / inactive | Our classes loaded (active) |',
			'| --- | --- | --- | --- | --- | --- |',
		];
		const results = NAMES.map( ( name ) => ( { name, on: of( 'active', name ), off: of( 'inactive', name ) } ) );
		for ( const { name, on, off } of results ) {
			const classes = on.files.filter( ( file ) => file.startsWith( 'src/' ) ).map( ( file ) => file.slice( 4, -4 ) );
			table.push(
				`| ${ name } | ${ on.queries } / ${ off.queries } | ${ on.queryMs } / ${ off.queryMs } | ${ on.requestMs } / ${ off.requestMs } | ${ on.peakKb } / ${ off.peakKb } | ${ classes.join( ', ' ) || '–' } |`
			);
		}
		// Times are reported, not enforced: SPEC §8 sets no front-end time number, only 0 bytes and +0 queries.
		console.log( `Medians of ${ RUNS } runs each:\n${ table.join( '\n' ) }` );
		await testInfo.attach( 'frontend-zero.md', { body: table.join( '\n' ), contentType: 'text/markdown' } );

		// Every page's medians and samples in the message, so one failure shows what moved and where (#88).
		const perPage = results
			.map( ( { name, on, off } ) => `${ name }: active ${ on.queries } [${ on.samples.join( ', ' ) }], inactive ${ off.queries } [${ off.samples.join( ', ' ) }]` )
			.join( '\n' );
		for ( const { name, on, off } of results ) {
			expect
				.soft( on.queries, `SPEC §8, +0 queries on ${ setup.urls[ name ] }: ${ on.queries } active, ${ off.queries } inactive. Query counts, median [samples]:\n${ perPage }\n` )
				.toBe( off.queries );
			expect.soft( on.files.filter( ( file ) => file.startsWith( 'vendor-prefixed/' ) ), `Must never 6, PDF code on ${ setup.urls[ name ] }` ).toEqual( [] );
			expect
				.soft(
					on.files.filter( ( file ) => file.startsWith( 'src/' ) && ! FRONT_END_CLASSES.includes( file ) ),
					`SPEC §7, a class not allowed on the front end loaded on ${ setup.urls[ name ] }`
				)
				.toEqual( [] );
			expect.soft( off.files, `nothing of ours loads with the plugin inactive on ${ setup.urls[ name ] }` ).toEqual( [] );
		}
	} );

	for ( const name of NAMES ) {
		test( `0 bytes of ours on the ${ name } page`, async ( { page, context, baseURL } ) => {
			await context.addCookies( cookieFor( name, baseURL! ) );
			if ( 'cart' === name ) {
				await page.goto( path( setup.addToCart ) );
			}
			const requests: string[] = [];
			page.on( 'request', ( request ) => requests.push( request.url() ) );

			const response = await page.goto( path( setup.urls[ name ] ) );
			expect( response!.ok(), `${ setup.urls[ name ] } answered ${ response!.status() }` ).toBe( true );
			const html = await response!.text();
			await page.waitForLoadState( 'networkidle' );

			// The pages are what the spec says they are: a product in the cart, and our button or link as the customer.
			if ( 'cart' === name ) {
				await expect( page.getByText( 'perfpdf e2e frontend-zero product' ).first() ).toBeVisible();
			} else if ( 'orders' === name ) {
				// WooCommerce labels each action with the order number: "Invoice order number 16".
				await expect( page.getByRole( 'link', { name: /^Invoice order number \d+$/ } ) ).toBeVisible();
			} else if ( 'view-order' === name ) {
				await expect( page.getByRole( 'link', { name: 'Download invoice (PDF)' } ) ).toBeVisible();
			}

			const inHtml = html.match( OURS_IN_HTML ) ?? [];
			expect.soft( inHtml, `SPEC §8, 0 bytes: our URLs in the HTML of ${ setup.urls[ name ] }` ).toEqual( [] );
			expect
				.soft(
					requests.filter( ( url ) => new URL( url ).pathname.includes( OURS ) ),
					`SPEC §8, 0 bytes: requests for our files on ${ setup.urls[ name ] }`
				)
				.toEqual( [] );
		} );
	}
} );
