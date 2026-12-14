import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from '../utils/debug-log';
import { createFixtures, deleteFixtures, resetPluginData, runFlows, setPluginActive, wp, type Fixtures, type FlowContext } from '../utils/org-flows';

// No outside connections (SPEC §10, STANDARDS §9.1, QUALITY §3): no server-side HTTP request
// and no third-party browser request, over every flow on main (performant-pdf-invoices#42).
//
// tests/e2e/fixtures/outbound-logger.php logs every server-side request without blocking it.
// The flows run with our plugin inactive first: what WordPress core and WooCommerce call on their
// own is not ours. Anything else to another host fails, whoever made it, and so does any request
// made from our plugin's code, baseline or not. Loopbacks to the site itself (WP-Cron's spawn) are allowed.

const LOG = 'wp-content/uploads/perfpdf-outbound.log';
const MU_PLUGIN = 'wp-content/mu-plugins/perfpdf-outbound-logger.php';

interface Outbound {
	url: string;
	ours: boolean;
	from: string;
}

function readOutbound(): Outbound[] {
	return testsCli( `cat ${ LOG } 2>/dev/null || true` )
		.split( '\n' )
		.filter( Boolean )
		.map( ( line ) => JSON.parse( line ) as Outbound );
}

function clearOutbound(): void {
	testsCli( `mkdir -p wp-content/uploads && : > ${ LOG }` );
}

// Host and path: query strings carry timestamps and versions that change between the two runs.
function endpoint( url: string ): string {
	const { host, pathname } = new URL( url );
	return host + pathname;
}

test.describe( 'Org pain suite: no outbound requests', () => {
	let fixtures: Fixtures | undefined;

	test.beforeAll( async ( { requestUtils } ) => {
		testsCli(
			`mkdir -p wp-content/mu-plugins wp-content/uploads && cp wp-content/plugins/performant-pdf-invoices/tests/e2e/fixtures/outbound-logger-loader.php ${ MU_PLUGIN }`
		);
		await setPluginActive( requestUtils, true );
		resetPluginData();
		fixtures = await createFixtures( requestUtils );
	} );

	// Always, even when the test fails: the logger must not stay on the tests site.
	test.afterAll( async ( { requestUtils } ) => {
		testsCli( `rm -f ${ MU_PLUGIN } ${ LOG }` );
		await setPluginActive( requestUtils, true );
		await deleteFixtures( requestUtils, fixtures );
		resetPluginData();
	} );

	test( 'activation, settings, an invoice, the Status tab, cron and the front end call no other host', async ( { admin, page, browser, baseURL, requestUtils } ) => {
		test.setTimeout( 480_000 );
		const siteHosts = new Set( [ new URL( baseURL! ).hostname, new URL( wp( 'option', 'get', 'home' ).trim() ).hostname ] );
		const offSite = ( url: string ) => /^https?:/.test( url ) && ! siteHosts.has( new URL( url ).hostname );
		const context = ( browserRequests: string[] ): FlowContext => ( { admin, page, browser, baseURL: baseURL!, requestUtils, fixtures: fixtures!, browserRequests } );

		clearOutbound();
		await runFlows( context( [] ), false );
		const baseline = new Set( readOutbound().filter( ( r ) => ! r.ours ).map( ( r ) => endpoint( r.url ) ) );

		clearOutbound();
		resetPluginData();
		const browserRequests: string[] = [];
		// Checked even when a flow fails: a request that hangs (the tests site may have no network)
		// can be what made it fail, and the report must name it.
		try {
			await runFlows( context( browserRequests ), true );
		} finally {
			const active = readOutbound();
			const loopbacks = active.filter( ( r ) => ! offSite( r.url ) );
			if ( loopbacks.length ) {
				test.info().annotations.push( { type: 'loopback (allowed)', description: [ ...new Set( loopbacks.map( ( r ) => r.url ) ) ].join( '\n' ) } );
			}
			const ours = active
				.filter( ( r ) => offSite( r.url ) && ( r.ours || ! baseline.has( endpoint( r.url ) ) ) )
				.map( ( r ) => `${ r.url } (from ${ r.from }${ r.ours ? ', our code on the stack' : '' })` );
			expect.soft( ours, 'server-side requests to another host that happen only with our plugin active' ).toEqual( [] );

			const thirdParty = [ ...new Set( browserRequests.filter( offSite ) ) ];
			expect.soft( thirdParty, 'browser requests to another host on the shop, product, cart and checkout pages' ).toEqual( [] );
		}
		expect( browserRequests.length, 'the front-end pages were visited' ).toBeGreaterThan( 0 );
	} );
} );
