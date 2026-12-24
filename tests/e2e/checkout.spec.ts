import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Browser, Page } from '@playwright/test';
import { clearDebugLog, ourLogLines, readDebugLog, testsCli } from './utils/debug-log';
import { resetNumbering } from './utils/orders';

// SPEC §9 (block and classic checkout; "order → invoice attached"), F1, Must never 2 and 6, §8 (#35, #156). A logged-in
// customer buys through each checkout, once with bank transfer (the order waits on hold; the administrator marks it
// Processing, which issues invoice 1 and attaches it to the processing email, #23) and once with Cash on delivery (the
// order is Processing as it is placed, so the request that places it issues the invoice and attaches it to the
// confirmation email). The customer's pages load none of our PDF code, and the request that places the order is the
// only one that may load it. A must-use observer (tests/e2e/fixtures/checkout-observer.php) logs each request's files
// of ours and each email.
type Kind = 'block' | 'classic';
type Gateway = 'bacs' | 'cod';
type Flow = { kind: Kind; gateway: Gateway };
type Setup = { email: string; addToCart: string; cart: string; checkout: Record< Kind, string >; cookie: { name: string; value: string } };
type Request = { method: string; url: string; tag: string; files: string[] };
type Mail = { email: string; to: string; subject: string; attachments: { name: string; pdf: boolean }[] };

const FLOWS: Flow[] = [
	{ kind: 'block', gateway: 'bacs' },
	{ kind: 'classic', gateway: 'bacs' },
	{ kind: 'block', gateway: 'cod' },
	{ kind: 'classic', gateway: 'cod' },
];
const FIXTURES = 'wp-content/plugins/performant-pdf-invoices/tests/e2e/fixtures';
const MU_PLUGIN = 'wp-content/mu-plugins/perfpdf-checkout-observer.php';
const LOGS = 'wp-content/uploads/perfpdf-e2e';
const TAG = 'customer';
const PRODUCT = 'perfpdf e2e checkout product';
const OURS = '/performant-pdf-invoices/';
// Our folder in a URL, JSON-escaped (\/performant-pdf-invoices\/) or not.
const OURS_IN_HTML = /[^"'\s]*\\?\/performant-pdf-invoices\\?\/[^"'\s]*/g;
// The request that places the order: the Store API's for the block checkout, wc-ajax=checkout for the classic one.
const PLACES_ORDER = /wc\/store\/v1\/checkout|wc-ajax=checkout/;
const CHECKOUT_FORM: Record< Kind, string > = { block: '.wp-block-woocommerce-checkout', classic: 'form.woocommerce-checkout' };
// The order-received page: the classic thank-you line, or the block's order confirmation.
const CONFIRMATION = '.woocommerce-thankyou-order-received, .wp-block-woocommerce-order-confirmation-status, .wc-block-order-confirmation-status';

const fixture = ( action: 'setup' | 'teardown' | Kind | Gateway ) => testsCli( `wp eval-file ${ FIXTURES }/checkout.php ${ action }` );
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
const loadsPdfCode = ( r: Request ): boolean => r.files.some( ( f ) => f.startsWith( 'vendor-prefixed/' ) );
const placesOrder = ( r: Request ): boolean => PLACES_ORDER.test( r.url ) && 'POST' === r.method;

let setup: Setup;

/**
 * Load a page of the customer's and check it carries 0 bytes of ours: no URL of ours in its HTML, no request for our
 * files. `ready` waits, web-first, for what the page shows, so the requests it makes are collected before the check.
 */
async function zeroBytes( page: Page, load: () => Promise< unknown >, ready: () => Promise< unknown >, what: string ): Promise< void > {
	const requests: string[] = [];
	const listener = ( request: { url: () => string } ) => requests.push( request.url() );
	page.on( 'request', listener );
	await load();
	await ready();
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

/** The customer buys one product through the checkout of `kind` and returns the order's ID from the received page. */
async function buyAsCustomer( browser: Browser, baseURL: string, kind: Kind ): Promise< number > {
	const context = await browser.newContext( {
		baseURL,
		// Tags each of the customer's requests in the observer's log.
		extraHTTPHeaders: { 'X-Perfpdf-Tag': TAG },
		storageState: {
			cookies: [ { ...setup.cookie, domain: new URL( baseURL ).hostname, path: '/', expires: -1, httpOnly: true, secure: false, sameSite: 'Lax' } ],
			origins: [],
		},
	} );
	const page = await context.newPage();
	try {
		await page.goto( setup.addToCart );
		await zeroBytes(
			page,
			() => page.goto( setup.cart ),
			() => expect( page.getByText( PRODUCT ).first() ).toBeVisible(),
			`${ kind } flow's cart page`
		);
		await zeroBytes(
			page,
			() => page.goto( setup.checkout[ kind ] ),
			() => expect( page.locator( CHECKOUT_FORM[ kind ] ) ).toBeVisible(),
			`${ kind } checkout page`
		);
		await zeroBytes(
			page,
			async () => {
				await placeOrder( page, kind );
				await page.waitForURL( /order-received/, { timeout: 60_000 } );
			},
			() => expect( page.locator( CONFIRMATION ).first() ).toBeVisible(),
			`${ kind } order-received page`
		);
		return Number( new URL( page.url() ).pathname.match( /order-received\/(\d+)/ )?.[ 1 ] ?? 0 );
	} finally {
		await context.close();
	}
}

/** Checks the order's status and invoice, the emails it sent and which requests loaded PDF code. */
function assertInvoiceAndEmails( flow: Flow, orderId: number, status: string ): void {
	expect( status, `order ${ orderId } status after placing it` ).toBe( 'bacs' === flow.gateway ? 'on-hold' : 'processing' );
	const invoice = testsCli(
		`wp eval 'echo wp_json_encode( Performant\\PdfInvoices\\Documents::get( wc_get_order( ${ orderId } ) )["formatted"] ?? null );'`
	).trim();
	expect( invoice, 'the order\'s invoice number' ).toBe( '"1"' );

	const mails = lines< Mail >( 'mail.jsonl' ).filter( ( m ) => m.to.includes( setup.email ) );
	const attached = mails.filter( ( m ) => m.attachments.some( ( a ) => 'invoice-1.pdf' === a.name && a.pdf ) );
	expect( attached, `an email to the customer with invoice-1.pdf; emails: ${ JSON.stringify( mails ) }` ).toHaveLength( 1 );
	expect( attached[ 0 ].email ).toBe( 'customer_processing_order' );
	const onHold = mails.filter( ( m ) => 'customer_on_hold_order' === m.email );
	if ( 'bacs' === flow.gateway ) {
		// The email sent while the order was placed (on hold, not an invoice status) has no invoice to carry.
		expect( onHold, `the on-hold email; emails: ${ JSON.stringify( mails ) }` ).toHaveLength( 1 );
		expect( onHold[ 0 ].attachments ).toEqual( [] );
	} else {
		expect( onHold, 'no on-hold email for a Processing order' ).toHaveLength( 0 );
	}
}

/** Must never 6: only the order-placing request may load PDF code; with COD it does, as it issues the invoice. */
function assertRequests( flow: Flow ): void {
	const requests = lines< Request >( 'requests.jsonl' );
	const customer = requests.filter( ( r ) => TAG === r.tag );
	expect( customer.filter( placesOrder ), 'the observer logged the order being placed' ).not.toEqual( [] );
	const loaded = customer.filter( loadsPdfCode );
	expect(
		loaded.filter( ( r ) => ! placesOrder( r ) ).map( ( r ) => `${ r.method } ${ r.url }` ),
		'Must never 6: a customer request other than the order-placing one loaded vendor-prefixed/'
	).toEqual( [] );
	if ( 'cod' === flow.gateway ) {
		expect( loaded.length, 'the order-placing request loaded the PDF library (COD issues the invoice there)' ).toBeGreaterThan( 0 );
	} else {
		expect( loaded, 'a customer request loaded PDF code before the order was processed' ).toEqual( [] );
		// The observer does see PDF code where it runs: the administrator's change that made the invoice.
		expect(
			requests.filter( ( r ) => TAG !== r.tag && loadsPdfCode( r ) ),
			'the request that marked the order Processing loaded the PDF library'
		).not.toEqual( [] );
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

	for ( const flow of FLOWS ) {
		test( `${ flow.kind } checkout, ${ flow.gateway }: the processing email carries invoice 1; only the order-placing request loads PDF code`, async ( { browser, baseURL, requestUtils } ) => {
			test.setTimeout( 180_000 );
			fixture( flow.kind );
			fixture( flow.gateway );
			resetNumbering();
			testsCli( `rm -rf ${ LOGS }` );

			const orderId = await buyAsCustomer( browser, baseURL!, flow.kind );
			expect( orderId, 'the order ID on the received page' ).toBeGreaterThan( 0 );

			const placed = ( await requestUtils.rest( { path: `/wc/v3/orders/${ orderId }` } ) ) as { status: string };
			if ( 'bacs' === flow.gateway ) {
				// The administrator marks it Processing: the invoice is issued and attached to the processing email.
				await requestUtils.rest( { method: 'PUT', path: `/wc/v3/orders/${ orderId }`, data: { status: 'processing' } } );
			}
			assertInvoiceAndEmails( flow, orderId, placed.status );
			assertRequests( flow );
		} );
	}

	test( 'debug.log has no notice from our files after all checkouts', () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );
} );
