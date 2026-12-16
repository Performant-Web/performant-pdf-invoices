import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import type { Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wp } from './utils/orders';

// The wordpress.org screenshots (#55), remade from the real screens with one command, on the dev stack:
//
//     npx playwright test --grep @screenshots
//
// It writes .wordpress-org/screenshot-1.png … screenshot-4.png at 1280 × 800 (the folder the release job copies to
// SVN assets/; .distignore keeps it out of the zip). Normal runs skip it: playwright.config.ts sets
// PERFPDF_SCREENSHOTS only when the command line asks for @screenshots.
//
// Fixture data only: "Example Store", example.com, customer "Alex Example" (NAMING.md rule 4, nothing real).

const OUT = path.join( process.cwd(), '.wordpress-org' );
const SIZE = { width: 1280, height: 800 };
const LOGO = path.join( __dirname, 'fixtures/perfpdf-logo.png' );
const FROZEN = new Date( '2026-12-01T10:00:00Z' );

// Other plugins' notices, Query Monitor's admin bar item and WooCommerce's "coming soon" badge aren't ours to show.
const HIDE =
	'#wpbody-content .notice, #wpbody-content .update-nag, #wpbody-content .error, #wpbody-content .updated, #wp-admin-bar-query-monitor, #wp-admin-bar-woocommerce-site-visibility-badge { display: none !important; }';

// On the order screen, the side boxes between Order actions and ours: the notes (the dev site can't send mail, so they
// say "failed to send"), the attribution and the customer history (in the store's currency, not the order's).
const HIDE_SIDE_BOXES = '#woocommerce-order-notes, #woocommerce-order-source-data, #woocommerce-customer-history { display: none !important; }';

const SETTINGS = {
	shop_name: 'Example Store',
	address: '12 Market Street\nExample City 10115\nsupport@example.com',
	tax_id: 'EX 123 456 789',
	logo: 0,
	accent: '#0a6e5c',
	footer: 'Thank you for your order. example.com',
	invoice_statuses: [ 'processing', 'completed' ],
	packing_slip_statuses: [ 'processing' ],
	prefix: 'INV-',
	suffix: '',
	padding: 5,
	yearly_reset: false,
	start_number: 1,
	storage: 'files',
};

type Line = { name: string; quantity: number; total: string };

// One Greek and one Cyrillic product name: DejaVu Sans covers both (#20).
const ORDERS: Array< { first: string; last: string; lines: Line[]; slip: boolean } > = [
	{ first: 'Sam', last: 'Example', lines: [ { name: 'Linen tea towel', quantity: 2, total: '24.00' } ], slip: false },
	{ first: 'Jordan', last: 'Example', lines: [ { name: 'Stoneware bowl', quantity: 1, total: '32.00' } ], slip: true },
	{
		first: 'Alex',
		last: 'Example',
		lines: [
			{ name: 'Ceramic mug, sand', quantity: 2, total: '36.00' },
			{ name: 'Κεραμική κούπα (Greek edition)', quantity: 1, total: '19.50' },
			{ name: 'Льняная скатерть (linen tablecloth)', quantity: 1, total: '64.00' },
		],
		slip: true,
	},
];

// PHP through `wp eval`, its input as base64 JSON ($in) so the Greek and Cyrillic names reach it unchanged.
function php( code: string, input: unknown ): string {
	const encoded = Buffer.from( JSON.stringify( input ), 'utf8' ).toString( 'base64' );
	return wp( 'eval', `$in = json_decode( base64_decode( '${ encoded }' ), true ); ${ code }` );
}

// A processing order in euros with its invoice issued, and its packing slip when asked. Returns the order ID.
function seedOrder( order: ( typeof ORDERS )[ number ] ): number {
	return Number(
		php(
			`wp_raise_memory_limit( 'admin' );
			$order = new WC_Order();
			$order->set_currency( 'EUR' );
			$order->set_billing_first_name( $in['first'] );
			$order->set_billing_last_name( $in['last'] );
			$order->set_billing_address_1( '1 Example Road' );
			$order->set_billing_city( 'Example City' );
			$order->set_billing_postcode( '10115' );
			$order->set_billing_country( 'DE' );
			$order->set_billing_email( strtolower( $in['first'] ) . '@example.com' );
			foreach ( array( 'first_name', 'last_name' ) as $k ) { $order->{ "set_shipping_$k" }( $order->{ "get_billing_$k" }() ); }
			$order->set_shipping_address_1( '1 Example Road' );
			$order->set_shipping_city( 'Example City' );
			$order->set_shipping_postcode( '10115' );
			$order->set_shipping_country( 'DE' );
			foreach ( $in['lines'] as $line ) {
				$item = new WC_Order_Item_Product();
				$item->set_props( array( 'name' => $line['name'], 'quantity' => $line['quantity'], 'subtotal' => $line['total'], 'total' => $line['total'] ) );
				$order->add_item( $item );
			}
			$order->set_payment_method_title( 'Bank transfer' );
			$order->calculate_totals( false );
			$order->set_status( 'processing' );
			$order->save();
			$issued = Performant\\PdfInvoices\\Documents::issue( $order );
			if ( is_wp_error( $issued ) ) { WP_CLI::error( $issued->get_error_message() ); }
			if ( $in['slip'] ) {
				$slip = Performant\\PdfInvoices\\PackingSlips::create( $order );
				if ( is_wp_error( $slip ) ) { WP_CLI::error( $slip->get_error_message() ); }
			}
			echo $order->get_id();`,
			order
		).trim()
	);
}

async function save( page: Page, n: number, extra = '' ): Promise< void > {
	await page.mouse.move( SIZE.width - 2, SIZE.height - 2 );
	await page.screenshot( { path: path.join( OUT, `screenshot-${ n }.png` ), style: HIDE + extra, animations: 'disabled' } );
}

// The heading near the top of the window, with a little room above it.
async function scrollTo( page: Page, heading: string ): Promise< void > {
	const target = page.getByRole( 'heading', { name: heading, exact: true } );
	await expect( target ).toBeVisible();
	await target.evaluate( ( el ) => window.scrollTo( 0, el.getBoundingClientRect().top + window.scrollY - 60 ) );
}

test.describe( 'wordpress.org screenshots', { tag: '@screenshots' }, () => {
	test.skip( ! process.env.PERFPDF_SCREENSHOTS, 'Only with --grep @screenshots.' );
	test.use( { viewport: SIZE } );

	const ids: number[] = [];
	let logo = 0;
	let blogname = '';

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'PUT',
			path: '/wp/v2/plugins/performant-pdf-invoices/performant-pdf-invoices',
			data: { status: 'active' },
		} );
		// A test site only, as status.spec.ts: numbers from 1, so every run prints INV-00001 … INV-00003.
		wp( 'eval', 'global $wpdb; $wpdb->suppress_errors( true ); $wpdb->query( "DELETE FROM " . Performant\\PdfInvoices\\Sequence::table() );' );
		blogname = wp( 'option', 'get', 'blogname' ).trim();
		wp( 'option', 'update', 'blogname', SETTINGS.shop_name );
		logo = ( ( await requestUtils.uploadMedia( LOGO ) ) as { id: number } ).id;
		wp( 'option', 'update', 'perfpdf_settings', JSON.stringify( { ...SETTINGS, logo } ), '--format=json', '--autoload=no' );
		for ( const order of ORDERS ) {
			ids.push( seedOrder( order ) );
		}
		fs.mkdirSync( OUT, { recursive: true } );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		php( 'foreach ( $in as $id ) { $o = wc_get_order( $id ); if ( $o ) { $o->delete( true ); } }', ids );
		wp( 'option', 'delete', 'perfpdf_settings' );
		wp( 'option', 'update', 'blogname', blogname );
		if ( logo ) {
			await requestUtils.deleteMedia( logo );
		}
	} );

	test.beforeEach( async ( { page } ) => {
		await page.clock.setFixedTime( FROZEN );
	} );

	test( '1: the first page of a printed invoice', async ( { admin, page } ) => {
		const id = ids[ ids.length - 1 ];
		await admin.visitAdminPage( 'admin.php', `page=wc-orders&action=edit&id=${ id }` );
		const href = await page.locator( '#perfpdf_documents' ).getByRole( 'link', { name: 'Download invoice (PDF)' } ).getAttribute( 'href' );
		const response = await page.request.get( href! );
		expect( response.headers()[ 'content-type' ] ).toBe( 'application/pdf' );

		const dir = fs.mkdtempSync( path.join( os.tmpdir(), 'perfpdf-shot-' ) );
		try {
			fs.writeFileSync( path.join( dir, 'invoice.pdf' ), await response.body() );
			execFileSync( 'pdftoppm', [ '-png', '-r', '110', '-f', '1', '-l', '1', '-singlefile', 'invoice.pdf', 'invoice' ], { cwd: dir } );
			const png = fs.readFileSync( path.join( dir, 'invoice.png' ) ).toString( 'base64' );
			// The page, fitted to the frame's height, on a neutral background.
			await page.setContent(
				`<style>html,body{margin:0;height:100%;background:#e8eaed;display:flex;align-items:center;justify-content:center}
				img{height:760px;box-shadow:0 2px 12px rgba(0,0,0,.18);background:#fff}</style>
				<img alt="" src="data:image/png;base64,${ png }">`
			);
			await expect( page.locator( 'img' ) ).toHaveJSProperty( 'complete', true );
			await save( page, 1 );
		} finally {
			fs.rmSync( dir, { recursive: true, force: true } );
		}
	} );

	test( '2: the order screen\'s PDF documents box', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', `page=wc-orders&action=edit&id=${ ids[ ids.length - 1 ] }` );
		const box = page.locator( '#perfpdf_documents' );
		await expect( box.getByRole( 'link', { name: 'Download invoice (PDF)' } ) ).toBeVisible();
		await expect( box.getByRole( 'link', { name: 'Download packing slip (PDF)' } ) ).toBeVisible();
		// Without those boxes, ours is in the first screenful, below Order actions.
		await save( page, 2, HIDE_SIDE_BOXES );
	} );

	test( '3: the Settings tab', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=perfpdf' );
		await expect( page.getByRole( 'textbox', { name: 'Shop name' } ) ).toHaveValue( SETTINGS.shop_name );
		await expect( page.locator( '#perfpdf-logo-preview img' ) ).toBeVisible();
		// The top of the tab, the shop details: the number format is two sections further down and doesn't fit with them.
		await save( page, 3 );
	} );

	test( '4: the Status tab with issued invoices', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=perfpdf&tab=status' );
		await expect( page.locator( 'table.perfpdf-status' ) ).toContainText( 'INV-00003' );
		await scrollTo( page, 'Issued invoices' );
		await save( page, 4 );
	} );
} );
