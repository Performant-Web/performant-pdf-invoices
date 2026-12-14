import type { APIRequestContext } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog, testsCli } from './utils/debug-log';
import { wp } from './utils/org-flows';

// The Status tab and WooCommerce's orders list on the large fixture (performant-pdf-invoices#52, SPEC §8,
// factory QUALITY §4): bounded work whatever the number of orders and invoices. It needs 10,000+ orders,
// so it runs on the nightly's large-fixture leg and skips everywhere else.

const MIN_ORDERS = 10_000;
const STATUS = '/wp-admin/admin.php?page=perfpdf&tab=status';
const ORDERS = '/wp-admin/admin.php?page=wc-orders';
const LOADS = 10;
// SPEC §8: the orders list with bulk actions, +2 queries or fewer.
const ORDERS_BUDGET = 2;
// Status tab page 1, all of the page's queries, on the dev stack with 21 invoices (a full page with pagination):
// 115, of which StatusScreen::render() makes 14 with 21 invoices and 14 with 2,021 (measured for #52). The large
// site may make at most 2 more: the list must not grow with the invoices. Raise it only with the reason.
// +13 for the Checks section (#61): one wc_get_orders() for the newest 1,000 records, 13 queries with 21, 100 or
// 220 invoices (measured with WP-CLI on the dev stack, HPOS on).
const STATUS_SMALL_QUERIES = 128;
const PLUGIN = 'performant-pdf-invoices';
const MU = 'wp-content/mu-plugins/perfpdf-query-count.php';

function orderCount(): number {
	return Number(
		wp( 'eval', "echo ! function_exists( 'wc_get_orders' ) ? 0 : (int) wc_get_orders( array( 'type' => 'shop_order', 'limit' => 1, 'paginate' => true, 'return' => 'ids' ) )->total;" ).trim()
	);
}

// The page's query count, from tests/e2e/fixtures/query-count.php, and how long it took.
async function load( request: APIRequestContext, url: string ): Promise< { html: string; queries: number; ms: number } > {
	const started = Date.now();
	const response = await request.get( url );
	const ms = Date.now() - started;
	expect( response.status(), url ).toBe( 200 );
	const html = await response.text();
	const match = html.match( /<!-- perfpdf-queries: (\d+) -->/ );
	expect( match, `query count on ${ url }` ).not.toBeNull();
	return { html, queries: Number( match![ 1 ] ), ms };
}

async function median( request: APIRequestContext, url: string ): Promise< { queries: number; ms: number } > {
	await load( request, url ); // Warm-up: caches and transients a first load fills.
	const runs = [];
	for ( let i = 0; i < LOADS; i++ ) {
		runs.push( await load( request, url ) );
	}
	const mid = ( values: number[] ) => [ ...values ].sort( ( a, b ) => a - b )[ Math.floor( values.length / 2 ) ];
	return { queries: mid( runs.map( ( r ) => r.queries ) ), ms: mid( runs.map( ( r ) => r.ms ) ) };
}

function rows( html: string ): number {
	const body = html.match( /<table class="[^"]*perfpdf-status[^"]*">[\s\S]*?<tbody>([\s\S]*?)<\/tbody>/ );
	return body ? ( body[ 1 ].match( /<tr>/g ) ?? [] ).length : 0;
}

test.describe( 'Large fixture', () => {
	let orders = 0;

	test.beforeAll( () => {
		orders = orderCount();
	} );

	test.beforeEach( () => {
		test.skip( orders < MIN_ORDERS, `Needs the large fixture (10,000+ orders); this site has ${ orders }` );
	} );

	test.beforeAll( () => {
		if ( orders < MIN_ORDERS ) {
			return;
		}
		testsCli( `mkdir -p wp-content/mu-plugins && cp wp-content/plugins/${ PLUGIN }/tests/e2e/fixtures/query-count-loader.php ${ MU }` );
		// Idempotent: invoices for the 2,000 newest orders the first time, none after that.
		test.info().annotations.push( { type: 'fixture', description: wp( 'eval-file', `wp-content/plugins/${ PLUGIN }/tests/fixtures/large-invoices.php` ).trim() } );
		clearDebugLog();
	} );

	test.afterAll( () => {
		if ( orders < MIN_ORDERS ) {
			return;
		}
		testsCli( `rm -f ${ MU }` );
		wp( 'plugin', 'activate', PLUGIN, '--quiet' );
	} );

	test( 'the Status tab shows 20 rows a page, page 1 and page 50, with a bounded query count', async ( { page } ) => {
		const first = await load( page.request, STATUS );
		expect( rows( first.html ), 'page 1 rows' ).toBe( 20 );
		expect( first.html ).toContain( 'aria-label="Issued invoices, pages"' );

		const fiftieth = await load( page.request, `${ STATUS }&paged=50` );
		expect( rows( fiftieth.html ), 'page 50 rows' ).toBe( 20 );
		expect( fiftieth.html ).toContain( 'aria-label="Issued invoices, pages"' );

		const measured = await median( page.request, STATUS );
		const deep = await median( page.request, `${ STATUS }&paged=50` );
		console.log( `Status tab: page 1 ${ measured.queries } queries, ${ measured.ms } ms; page 50 ${ deep.queries } queries, ${ deep.ms } ms` );
		expect( deep.queries, 'page 50 makes no more queries than page 1' ).toBeLessThanOrEqual( measured.queries + 2 );
		if ( STATUS_SMALL_QUERIES > 0 ) {
			expect( measured.queries, 'page 1 on the large site vs the small one' ).toBeLessThanOrEqual( STATUS_SMALL_QUERIES + 2 );
		}

		await page.goto( STATUS );
		await expect( page.getByRole( 'table', { name: 'Issued invoices' } ).locator( 'tbody tr' ) ).toHaveCount( 20 );
		await page.screenshot( { path: test.info().outputPath( 'status-large.png' ), fullPage: true } );
	} );

	test( 'the orders list makes at most 2 more queries with the plugin active (SPEC §8)', async ( { page } ) => {
		const active = await median( page.request, ORDERS );
		wp( 'plugin', 'deactivate', PLUGIN, '--quiet' );
		let inactive;
		try {
			inactive = await median( page.request, ORDERS );
		} finally {
			wp( 'plugin', 'activate', PLUGIN, '--quiet' );
		}
		console.log( `Orders list: active ${ active.queries } queries, ${ active.ms } ms; inactive ${ inactive.queries } queries, ${ inactive.ms } ms` );
		expect( active.queries - inactive.queries ).toBeLessThanOrEqual( ORDERS_BUDGET );
	} );

	test( 'neither page logs a notice from our files', () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );
} );
