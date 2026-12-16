import { execFileSync } from 'node:child_process';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// WP-CLI on the site under test: directly when the tests run in the site's container (bin/check), else wp-env.
function wp( ...args: string[] ): void {
	const options = { stdio: 'ignore', cwd: process.env.PERFPDF_WP_ROOT } as const;
	if ( process.env.PERFPDF_WP_ROOT ) {
		execFileSync( 'wp', args, options );
	} else {
		execFileSync( 'npx', [ 'wp-env', 'run', 'tests-cli', 'wp', ...args ], { stdio: 'ignore' } );
	}
}

// A test site only: start the invoice numbers again and use the default settings, so the first invoice is 1.
function resetNumbering(): void {
	wp(
		'eval',
		'global $wpdb; $wpdb->suppress_errors( true ); $wpdb->query( "DELETE FROM " . Performant\\PdfInvoices\\Sequence::table() ); delete_option( "perfpdf_settings" );'
	);
}

test.describe( 'Order screen: Create PDF invoice', () => {
	let orderId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'PUT',
			path: '/wp/v2/plugins/performant-pdf-invoices/performant-pdf-invoices',
			data: { status: 'active' },
		} );
		resetNumbering();
		const order = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/orders',
			data: {
				// On hold: not an invoice status by default, so the invoice is not issued automatically (Automation).
				status: 'on-hold',
				billing: { first_name: 'Erika', last_name: 'Mustermann', country: 'DE', email: 'erika@example.com' },
				fee_lines: [ { name: 'Consulting', total: '10.00' } ],
			},
		} ) ) as { id: number };
		orderId = order.id;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( orderId ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/orders/${ orderId }`, params: { force: true } } );
		}
		resetNumbering();
	} );

	test( 'issues invoice 1, notes it, and stops offering the action', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', `page=wc-orders&action=edit&id=${ orderId }` );
		const actions = page.locator( 'select[name="wc_order_action"]' );
		await expect( actions.locator( 'option[value="perfpdf_create_invoice"]' ) ).toHaveText( 'Create PDF invoice' );

		await actions.selectOption( 'perfpdf_create_invoice' );
		await page.locator( '#woocommerce-order-actions' ).getByRole( 'button', { name: 'Update' } ).click();

		await expect( page.locator( '#woocommerce-order-notes' ).getByText( 'PDF invoice 1 issued.' ) ).toBeVisible();
		await expect( actions.locator( 'option[value="perfpdf_create_invoice"]' ) ).toHaveCount( 0 );
	} );
} );
