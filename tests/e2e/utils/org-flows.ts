import path from 'node:path';
import type { Browser, Page } from '@playwright/test';
import { test, expect, type Admin, type RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './debug-log';

// The flows on main today that the org pain suite's no-outbound and autoload specs walk through
// (performant-pdf-invoices#42). Each runs once with our plugin inactive, then once active: what
// core and WooCommerce do on their own is the baseline, so only what we add is ours.
// PDF printing and downloads add themselves here when they land.

const PLUGIN = 'performant-pdf-invoices/performant-pdf-invoices';
const SETTINGS = '/wp-admin/admin.php?page=perfpdf';
const LOGO = path.join( __dirname, '../fixtures/perfpdf-logo.png' );

/** WP-CLI on the site under test (in its container for bin/check, else through wp-env), with its output. */
export function wp( ...args: string[] ): string {
	return testsCli( [ 'wp', ...args.map( ( arg ) => `'${ arg.replace( /'/g, `'\\''` ) }'` ) ].join( ' ' ) );
}

export interface FlowContext {
	admin: Admin;
	page: Page;
	browser: Browser;
	baseURL: string;
	requestUtils: RequestUtils;
	fixtures: Fixtures;
	/** Every URL the customer's browser asked for on the front end. */
	browserRequests: string[];
}

export interface Fixtures {
	logo: number;
	product: number;
	productUrl: string;
	orders: number[];
}

export async function setPluginActive( requestUtils: RequestUtils, active: boolean ): Promise< void > {
	await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: active ? 'active' : 'inactive' } } );
}

/** A test site only: start the invoice numbers again and forget our settings. Works with the plugin inactive too. */
export function resetPluginData(): void {
	wp(
		'eval',
		'global $wpdb; $wpdb->suppress_errors( true ); $wpdb->query( "DELETE FROM {$wpdb->prefix}perfpdf_sequences" ); delete_option( "perfpdf_settings" );'
	);
}

export async function createFixtures( requestUtils: RequestUtils ): Promise< Fixtures > {
	const logo = ( ( await requestUtils.uploadMedia( LOGO ) ) as { id: number } ).id;
	const product = ( await requestUtils.rest( {
		method: 'POST',
		path: '/wc/v3/products',
		data: { name: `Outbound test mug ${ Date.now() }`, regular_price: '12.00', status: 'publish' },
	} ) ) as { id: number; permalink: string };
	return { logo, product: product.id, productUrl: product.permalink, orders: [] };
}

export async function deleteFixtures( requestUtils: RequestUtils, fixtures: Fixtures | undefined ): Promise< void > {
	if ( ! fixtures ) {
		return;
	}
	for ( const id of fixtures.orders ) {
		await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/orders/${ id }`, params: { force: true } } );
	}
	await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/products/${ fixtures.product }`, params: { force: true } } );
	await requestUtils.deleteMedia( fixtures.logo );
}

/** Activation through the Plugins screen; inactive, the same screen without the click. */
async function activation( { page }: FlowContext, active: boolean ): Promise< void > {
	await page.goto( '/wp-admin/plugins.php' );
	if ( active ) {
		await page.locator( `tr[data-plugin="${ PLUGIN }.php"] .activate a` ).click();
		await page.waitForLoadState();
		wp( 'plugin', 'is-active', 'performant-pdf-invoices' ); // Throws when activation failed.
	}
}

/** The Settings tab opened and saved with every field changed, logo included. */
async function settings( { page, fixtures }: FlowContext, active: boolean ): Promise< void > {
	await page.goto( SETTINGS );
	if ( ! active ) {
		return;
	}
	await page.getByLabel( 'Shop name' ).fill( 'Outbound Shop' );
	await page.getByLabel( 'Address' ).fill( '1 High Street\nLeeds' );
	await page.getByLabel( 'Tax ID' ).fill( 'GB123456789' );
	await page.getByLabel( 'Accent colour' ).fill( '#336699' );
	await page.getByLabel( 'Footer text' ).fill( 'Thank you for shopping with us.' );

	await page.getByRole( 'button', { name: 'Choose logo' } ).click();
	const modal = page.locator( '.media-modal' );
	await modal.getByRole( 'tab', { name: 'Media Library' } ).click();
	await modal.locator( `li.attachment[data-id="${ fixtures.logo }"]` ).click();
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

	await page.getByRole( 'button', { name: 'Save Changes' } ).click();
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
}

/** "Create PDF invoice" on a new order; inactive, the same order saved with no action. */
async function createInvoice( { page, requestUtils, fixtures }: FlowContext, active: boolean ): Promise< void > {
	const order = ( await requestUtils.rest( {
		method: 'POST',
		path: '/wc/v3/orders',
		data: {
			status: 'processing',
			billing: { first_name: 'Otto', last_name: 'Outbound', country: 'DE', email: 'otto@example.com' },
			fee_lines: [ { name: 'Consulting', total: '10.00' } ],
		},
	} ) ) as { id: number };
	fixtures.orders.push( order.id );

	await page.goto( `/wp-admin/admin.php?page=wc-orders&action=edit&id=${ order.id }` );
	if ( active ) {
		await page.locator( 'select[name="wc_order_action"]' ).selectOption( 'perfpdf_create_invoice' );
	}
	await page.locator( '#woocommerce-order-actions' ).getByRole( 'button', { name: 'Update' } ).click();
	await page.waitForLoadState();
	if ( active ) {
		await expect( page.locator( '#woocommerce-order-notes' ).getByText( /PDF invoice \S+ issued\./ ) ).toBeVisible();
	}
}

async function statusTab( { page }: FlowContext ): Promise< void > {
	await page.goto( `${ SETTINGS }&tab=status` );
}

async function dueCron(): Promise< void > {
	wp( 'cron', 'event', 'run', '--due-now' );
}

/** The shop, a product page, the cart and the checkout, as a customer who isn't logged in. */
async function frontEnd( { browser, baseURL, fixtures, browserRequests }: FlowContext ): Promise< void > {
	const pages = JSON.parse(
		wp( 'eval', 'echo wp_json_encode( array( wc_get_page_permalink( "shop" ), wc_get_page_permalink( "cart" ), wc_get_page_permalink( "checkout" ) ) );' )
	) as string[];
	const context = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
	context.on( 'request', ( request ) => browserRequests.push( request.url() ) );
	const page = await context.newPage();
	try {
		await page.goto( pages[ 0 ] );
		await page.goto( fixtures.productUrl );
		await page.goto( `/?add-to-cart=${ fixtures.product }` );
		await page.goto( pages[ 1 ] );
		await page.goto( pages[ 2 ] );
		await page.waitForLoadState( 'networkidle' );
	} finally {
		await context.close();
	}
}

export const FLOWS: [ string, ( ctx: FlowContext, active: boolean ) => Promise< void > ][] = [
	[ 'activation', activation ],
	[ 'settings saved', settings ],
	[ 'Create PDF invoice', createInvoice ],
	[ 'Status tab', statusTab ],
	[ 'due cron run', dueCron ],
	[ 'front end', frontEnd ],
];

/** Every flow in turn. Inactive, the plugin is deactivated first; active, the activation flow turns it on. */
export async function runFlows( ctx: FlowContext, active: boolean ): Promise< void > {
	if ( ! active ) {
		await setPluginActive( ctx.requestUtils, false );
	}
	for ( const [ name, flow ] of FLOWS ) {
		await test.step( `${ name } (${ active ? 'active' : 'inactive' })`, () => flow( ctx, active ) );
	}
}
