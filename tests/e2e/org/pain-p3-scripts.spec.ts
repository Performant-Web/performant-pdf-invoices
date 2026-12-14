import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { pdfText } from '../utils/pdf-text';
import { deleteOrders, downloadFromOrderScreen, orderWithInvoice, resetNumbering, wp } from '../utils/orders';

// Pain P3 (SPEC §3, Must never 3): competitors print accented, Greek and Cyrillic text as boxes or question marks.
// Ours embeds a font that has them, so the text comes back out of the PDF unchanged. RTL and CJK: tests/e2e/rtl.spec.ts (#29).

test.describe( 'Pain P3: non-Latin text', () => {
	let orderId = 0;

	test.beforeAll( () => {
		wp( 'plugin', 'activate', 'performant-pdf-invoices' );
		resetNumbering();
	} );

	test.afterAll( () => {
		if ( orderId ) {
			deleteOrders( [ orderId ] );
		}
		resetNumbering();
	} );

	test( 'Zoë Müller, Αθήνα and Москва print as they were typed', async ( { admin, page } ) => {
		orderId = orderWithInvoice( {
			currency: 'EUR',
			billing: { first_name: 'Zoë', last_name: 'Müller', country: 'DE' },
			lines: [
				{ name: 'Αθήνα', total: '12.00' },
				{ name: 'Москва', total: '15.00' },
			],
		} );

		const text = pdfText( ( await downloadFromOrderScreen( admin, page, orderId ) ).pdf );
		for ( const typed of [ 'Zoë Müller', 'Αθήνα', 'Москва' ] ) {
			expect( text ).toContain( typed );
		}
		expect( text ).not.toMatch( /[?�]{2,}/ );
	} );
} );
