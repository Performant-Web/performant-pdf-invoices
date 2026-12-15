import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { seriousViolations } from '../utils/axe';
import { resetPluginData, setPluginActive, wp } from '../utils/org-flows';

// axe-core on our screens: no serious or critical violation (STANDARDS §8.5, QUALITY §3,
// performant-pdf-invoices#43). Later screens add themselves to SCREENS.

const SCREENS: [ string, string ][] = [
	[ 'Settings tab', 'page=perfpdf' ],
	[ 'Status tab', 'page=perfpdf&tab=status' ],
];

test.describe( 'Org pain suite: accessibility', () => {
	let orderId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginActive( requestUtils, true );
		resetPluginData();
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( orderId ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/orders/${ orderId }`, params: { force: true } } );
		}
		resetPluginData();
	} );

	for ( const [ name, query ] of SCREENS ) {
		test( `${ name } with no invoice yet`, async ( { admin, page } ) => {
			await admin.visitAdminPage( 'admin.php', query );
			await expect( page.locator( '#wpbody-content .wrap' ) ).toBeVisible();
			expect( await seriousViolations( page ) ).toEqual( [] );
		} );
	}

	test( 'Status tab with an issued invoice', async ( { admin, page, requestUtils } ) => {
		const order = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/orders',
			data: {
				status: 'processing',
				billing: { first_name: 'Ada', last_name: 'Axe', country: 'DE', email: 'ada@example.com' },
				fee_lines: [ { name: 'Consulting', total: '10.00' } ],
			},
		} ) ) as { id: number };
		orderId = order.id;
		wp( 'eval', `Performant\\PdfInvoices\\Documents::issue( wc_get_order( ${ orderId } ) );` );

		await admin.visitAdminPage( 'admin.php', 'page=perfpdf&tab=status' );
		await expect( page.getByRole( 'table', { name: 'Issued invoices' } ).getByRole( 'row' ).filter( { hasText: 'Ada Axe' } ) ).toHaveCount( 1 );
		expect( await seriousViolations( page ) ).toEqual( [] );
	} );
} );
