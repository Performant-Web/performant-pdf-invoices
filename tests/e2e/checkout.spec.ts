import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { clearDebugLog, ourLogLines, readDebugLog, testsCli } from './utils/debug-log';
import { resetNumbering } from './utils/orders';

// SPEC §9 (block and classic checkout; "order → invoice attached"), F1, Must never 2 and 6, §8 (#35). A logged-in
// customer buys through each checkout and pays by bank transfer, so the order waits on hold; the administrator marks
// it Processing, which issues invoice 1 and attaches it to the processing email (#23). The customer's pages and the
// request that places the order load none of our PDF code, and the pages carry 0 bytes of ours.
// A must-use observer (tests/e2e/fixtures/checkout-observer.php) logs each request's files of ours and each email.
type Kind = 'block' | 'classic';
type Setup = { email: string; addToCart: string; cart: string; checkout: Record< Kind, string >; cookie: { name: string; value: string } };
type Request = { method: string; url: string; tag: string; files: string[] };
type Mail = { email: string; to: string; subject: string; attachments: { name: string; pdf: boolean }[] };

const FIXTURES = 'wp-content/plugins/performant-pdf-invoices/tests/e2e/fixtures';
const MU_PLUGIN = 'wp-content/mu-plugins/perfpdf-checkout-observer.php';
const LOGS = 'wp-content/uploads/perfpdf-e2e';
const TAG = 'customer';
const OURS = '/performant-pdf-invoices/';
// Our folder in a URL, JSON-escaped (\/performant-pdf-invoices\/) or not.
const OURS_IN_HTML = /[^"'\s]*\\?\/performant-pdf-invoices\\?\/[^"'\s]*/g;
// The request that places the order: the Store API's for the block checkout, wc-ajax=checkout for the classic one.
const PLACES_ORDER = /wc\/store\/v1\/checkout|wc-ajax=checkout/;

const fixture = ( action: 'setup' | 'teardown' | Kind ) => testsCli( `wp eval-file ${ FIXTURES }/checkout.php ${ action }` );
const observer = ( on: boolean ) =>
	testsCli(
		on
			? `mkdir -p wp-content/mu-plugins && cp ${ FIXTURES }/checkout-observer-loader.php ${ MU_PLUGIN } && rm -rf ${ LOGS }`
			: `rm -f ${ MU_PLUGIN } && rm -rf ${ LOGS }`
	);
const lines = < T >( file: string ): T[] =>
	testsCli( `cat ${ LOGS }/${ file } 2>/dev/null || true` )
		.split( '\n' )
		.filter( ( line ) => line.startsWith( '{' ) )
		.map( ( line ) => JSON.parse( line ) as T );

let setup: Setup;

/** Load a page of the customer's and check it carries 0 bytes of ours: no URL of ours in its HTML, no request for our files. */
async function zeroBytes( page: Page, load: () => Promise< unknown >, what: string ): Promise< void > {
	const requests: string[] = [];
	const listener = ( request: { url: () => string } ) => requests.push( request.url() );
	page.on( 'request', listener );
	await load();
	await page.waitForLoadState( 'networkidle' );
	page.off( 'request', listener );
	const html = await page.content();
	expect.soft( html.match( OURS_IN_HTML ) ?? [], `SPEC §8, 0 bytes: our URLs in the HTML of the ${ what }` ).toEqual( [] );
	expect
		.soft(
			requests.filter( ( url ) => new URL( url ).pathname.includes( OURS ) ),
			`SPEC §8, 0 bytes: requests for our files on the ${ what }`
		)
		.toEqual( [] );
}

async function placeOrder( page: Page, kind: Kind ): Promise< void > {
	if ( 'block' === kind ) {
		await page.getByRole( 'button', { name: /place order/i } ).click();
	} else {
		await page.locator( '#place_order' ).click();
	}
}

test.describe( 'Checkout: block and classic orders get their invoice, with none of our code on checkout', () => {
	test.describe.configure( { mode: 'serial' } );

	test.beforeAll( () => {
		testsCli( 'wp plugin is-active performant-pdf-invoices' ); // Throws when it isn't.
		observer( true );
		const out = fixture( 'setup' );
		setup = JSON.parse( out.slice( out.indexOf( '{' ) ) );
		clearDebugLog();
	} );

	// The observer, the fixture and the numbering leave the tests site whether the spec passed or failed.
	test.afterAll( () => {
		observer( false );
		fixture( 'teardown' );
		resetNumbering();
	} );

	for ( const kind of [ 'block', 'classic' ] as Kind[] ) {
		test( `${ kind } checkout: the processing email carries invoice 1; the checkout loads no PDF code`, async ( { browser, baseURL, requestUtils } ) => {
			test.setTimeout( 180_000 );
			fixture( kind );
			resetNumbering();
			testsCli( `rm -rf ${ LOGS }` );

			// The customer's browser: their logged-in cookie, and a header that tags each of their requests in the log.
			const context = await browser.newContext( {
				baseURL,
				extraHTTPHeaders: { 'X-Perfpdf-Tag': TAG },
				storageState: {
					cookies: [ { ...setup.cookie, domain: new URL( baseURL! ).hostname, path: '/', expires: -1, httpOnly: true, secure: false, sameSite: 'Lax' } ],
					origins: [],
				},
			} );
			const page = await context.newPage();
			let orderId = 0;
			try {
				await page.goto( setup.addToCart );
				await zeroBytes( page, () => page.goto( setup.cart ), `${ kind } flow's cart page` );
				await expect( page.getByText( 'perfpdf e2e checkout product' ).first() ).toBeVisible();

				await zeroBytes( page, () => page.goto( setup.checkout[ kind ] ), `${ kind } checkout page` );
				if ( 'block' === kind ) {
					await expect( page.locator( '.wp-block-woocommerce-checkout' ) ).toBeVisible();
				} else {
					await expect( page.locator( 'form.woocommerce-checkout' ) ).toBeVisible();
				}
				await zeroBytes(
					page,
					async () => {
						await placeOrder( page, kind );
						await page.waitForURL( /order-received/, { timeout: 60_000 } );
					},
					`${ kind } order-received page`
				);
				orderId = Number( new URL( page.url() ).pathname.match( /order-received\/(\d+)/ )?.[ 1 ] ?? 0 );
				expect( orderId, `the order ID in ${ page.url() }` ).toBeGreaterThan( 0 );
			} finally {
				await context.close();
			}

			// Bank transfer leaves the order on hold, which is not an invoice status: no invoice yet.
			const placed = ( await requestUtils.rest( { path: `/wc/v3/orders/${ orderId }` } ) ) as { status: string };
			expect( placed.status ).toBe( 'on-hold' );

			// The administrator marks it Processing: the invoice is issued and attached to the processing email.
			await requestUtils.rest( { method: 'PUT', path: `/wc/v3/orders/${ orderId }`, data: { status: 'processing' } } );
			// Automatic issuing adds no order note (only the manual "Create PDF invoice" action does): read the record.
			const invoice = testsCli(
				`wp eval 'echo wp_json_encode( Performant\\PdfInvoices\\Documents::get( wc_get_order( ${ orderId } ) )["formatted"] ?? null );'`
			).trim();
			expect( invoice, 'the order\'s invoice number' ).toBe( '"1"' );

			const mails = lines< Mail >( 'mail.jsonl' ).filter( ( m ) => m.to.includes( setup.email ) );
			const attached = mails.filter( ( m ) => m.attachments.some( ( a ) => 'invoice-1.pdf' === a.name && a.pdf ) );
			expect( attached, `an email to the customer with invoice-1.pdf; emails: ${ JSON.stringify( mails ) }` ).toHaveLength( 1 );
			expect( attached[ 0 ].email ).toBe( 'customer_processing_order' );
			// The email sent while the order was placed (on hold, not an invoice status) has no invoice to carry.
			const onHold = mails.filter( ( m ) => 'customer_on_hold_order' === m.email );
			expect( onHold, `the on-hold email; emails: ${ JSON.stringify( mails ) }` ).toHaveLength( 1 );
			expect( onHold[ 0 ].attachments ).toEqual( [] );

			// Must never 6: none of the customer's requests, placing the order included, loaded PDF code.
			const requests = lines< Request >( 'requests.jsonl' );
			const customer = requests.filter( ( r ) => TAG === r.tag );
			expect( customer.filter( ( r ) => PLACES_ORDER.test( r.url ) && 'POST' === r.method ), 'the observer logged the order being placed' ).not.toEqual(
				[]
			);
			expect(
				customer.filter( ( r ) => r.files.some( ( f ) => f.startsWith( 'vendor-prefixed/' ) ) ).map( ( r ) => `${ r.method } ${ r.url }` ),
				'Must never 6: a customer request loaded vendor-prefixed/'
			).toEqual( [] );
			// The observer does see PDF code where it runs: the administrator's change that made the invoice.
			expect(
				requests.filter( ( r ) => TAG !== r.tag && r.files.some( ( f ) => f.startsWith( 'vendor-prefixed/' ) ) ),
				'the request that marked the order Processing loaded the PDF library'
			).not.toEqual( [] );
		} );
	}

	test( 'debug.log has no notice from our files after both checkouts', () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );
} );
