import { execFileSync } from 'node:child_process';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// WP-CLI on the site under test: directly when the tests run in the site's container (bin/check), else wp-env.
function wp( ...args: string[] ): string {
	if ( process.env.PERFPDF_WP_ROOT ) {
		return execFileSync( 'wp', args, { cwd: process.env.PERFPDF_WP_ROOT, encoding: 'utf8' } );
	}
	return execFileSync( 'npx', [ 'wp-env', 'run', 'tests-cli', 'wp', ...args ], { encoding: 'utf8' } );
}

// The PDF's text through pdftotext when the image has poppler; else null.
function pdfText( pdf: Buffer ): string | null {
	try {
		return execFileSync( 'pdftotext', [ '-raw', '-', '-' ], { input: pdf, encoding: 'utf8' } );
	} catch {
		return null;
	}
}

test.describe( 'Order screen: packing slip', () => {
	let orderId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'PUT',
			path: '/wp/v2/plugins/performant-pdf-invoices/performant-pdf-invoices',
			data: { status: 'active' },
		} );
		// On hold, so no status the default settings name has created the slip already.
		const order = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/orders',
			data: {
				status: 'on-hold',
				shipping: { first_name: 'Erika', last_name: 'Mustermann', address_1: 'Hauptstraße 1', city: 'Berlin', postcode: '10115', country: 'DE' },
				fee_lines: [ { name: 'Gift wrap', total: '3.00' } ],
			},
		} ) ) as { id: number };
		orderId = order.id;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( orderId ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/orders/${ orderId }`, params: { force: true } } );
		}
	} );

	test( 'Create packing slip, then Download packing slip (PDF) returns a PDF (HPOS)', async ( { admin, page } ) => {
		expect( wp( 'option', 'get', 'woocommerce_custom_orders_table_enabled' ).trim() ).toBe( 'yes' );
		await admin.visitAdminPage( 'admin.php', `page=wc-orders&action=edit&id=${ orderId }` );
		const box = page.locator( '#perfpdf_documents' );
		await expect( box ).toContainText( 'No packing slip yet.' );

		const actions = page.locator( 'select[name="wc_order_action"]' );
		await expect( actions.locator( 'option[value="perfpdf_create_packing_slip"]' ) ).toHaveText( 'Create packing slip' );
		await actions.selectOption( 'perfpdf_create_packing_slip' );
		await page.locator( '#woocommerce-order-actions' ).getByRole( 'button', { name: 'Update' } ).click();

		await expect( page.locator( '#woocommerce-order-notes' ).getByText( 'Packing slip created.' ) ).toBeVisible();
		await expect( actions.locator( 'option[value="perfpdf_update_packing_slip"]' ) ).toHaveText( 'Update packing slip' );
		await expect( actions.locator( 'option[value="perfpdf_create_packing_slip"]' ) ).toHaveCount( 0 );
		await expect( box ).toContainText( 'Packing slip, ' );
		await box.screenshot( { path: test.info().outputPath( 'order-box-packing-slip.png' ) } );

		const link = box.getByRole( 'link', { name: 'Download packing slip (PDF)' } );
		await expect( link ).toHaveAttribute( 'target', '_blank' );
		const response = await page.request.get( ( await link.getAttribute( 'href' ) )! );
		expect( response.status() ).toBe( 200 );
		expect( response.headers()[ 'content-type' ] ).toBe( 'application/pdf' );
		expect( response.headers()[ 'content-disposition' ] ).toBe( `inline; filename="packing-slip-${ orderId }.pdf"` );
		const body = await response.body();
		expect( body.subarray( 0, 5 ).toString() ).toBe( '%PDF-' );
		const text = pdfText( body );
		if ( text !== null ) {
			expect( text ).toContain( 'Packing slip' );
			expect( text ).toContain( 'Erika Mustermann' );
		}
	} );
} );
