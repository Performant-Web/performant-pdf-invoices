import type { Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { deleteOrders, orderWithInvoice, wp } from './utils/orders';
import { pdfText } from './utils/pdf-text';

// The orders list's bulk actions (performant-pdf-invoices#25, SPEC F4): select two orders, apply "PDF invoices" or
// "PDF packing slips", and one PDF opens with both documents. HPOS on, then off (the legacy edit.php list).

const LISTS = [
	{ hpos: 'yes', path: 'admin.php', query: 'page=wc-orders', checkbox: 'id[]' },
	{ hpos: 'no', path: 'edit.php', query: 'post_type=shop_order', checkbox: 'post[]' },
];

// Apply a bulk action to the orders and return the PDF it answers with, and its Content-Disposition.
async function applyBulk( page: Page, checkbox: string, ids: number[], action: string ): Promise< { pdf: Buffer; disposition: string } > {
	for ( const id of ids ) {
		await page.locator( `input[name="${ checkbox }"][value="${ id }"]` ).check();
	}
	await page.locator( '#bulk-action-selector-top' ).selectOption( action );
	const isPdf = ( r: { headers(): Record< string, string > } ) => r.headers()[ 'content-type' ] === 'application/pdf';
	const responded = page.waitForResponse( isPdf );
	await page.locator( '#doaction' ).click();
	const response = await responded;
	// The bulk form is a GET, so the URL carries the action, the orders and the nonce. Chromium shows the PDF in its
	// viewer, whose page (not the PDF) response.body() returns; ask the same URL again for the bytes.
	expect( response.request().method() ).toBe( 'GET' );
	const again = await page.request.get( response.url() );
	expect( again.status() ).toBe( 200 );
	return { pdf: await again.body(), disposition: response.headers()[ 'content-disposition' ] };
}

for ( const list of LISTS ) {
	test.describe( `Orders list bulk actions (HPOS ${ list.hpos })`, () => {
		let previous = '';
		let ids: number[] = [];

		test.beforeAll( () => {
			previous = wp( 'option', 'get', 'woocommerce_custom_orders_table_enabled' ).trim();
			wp( 'option', 'update', 'woocommerce_custom_orders_table_enabled', list.hpos );
			ids = [ 'Ada', 'Grace' ].map( ( name ) =>
				orderWithInvoice( {
					currency: 'EUR',
					billing: { first_name: name, last_name: 'Bulk', country: 'DE' },
					lines: [ { name: 'Notebook', total: '10.00' } ],
				} )
			);
		} );

		test.afterAll( () => {
			deleteOrders( ids );
			wp( 'option', 'update', 'woocommerce_custom_orders_table_enabled', previous );
		} );

		test( 'PDF invoices and PDF packing slips open one PDF with both orders', async ( { admin, page } ) => {
			for ( const [ action, filename, title ] of [
				[ 'perfpdf_bulk_invoices', 'invoices-', 'Invoice' ],
				[ 'perfpdf_bulk_packing_slips', 'packing-slips-', 'Packing slip' ],
			] ) {
				await admin.visitAdminPage( list.path, list.query );
				await expect( page.locator( `#bulk-action-selector-top option[value="${ action }"]` ) ).toHaveCount( 1 );

				const { pdf, disposition } = await applyBulk( page, list.checkbox, ids, action );

				expect( disposition ).toMatch( new RegExp( `^inline; filename="${ filename }\\d{4}-\\d\\d-\\d\\d\\.pdf"$` ) );
				expect( pdf.subarray( 0, 5 ).toString() ).toBe( '%PDF-' );
				const pages = pdfText( pdf ).split( '\f' ).filter( ( p ) => p.trim() !== '' );
				expect( pages ).toHaveLength( 2 );
				expect( pages[ 0 ] ).toContain( title );
				expect( pdfText( pdf ) ).toContain( 'Ada Bulk' );
				expect( pdfText( pdf ) ).toContain( 'Grace Bulk' );
			}
		} );
	} );
}
