import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { pdfText } from '../utils/pdf-text';
import { deleteOrders, downloadFromOrderScreen, orderWithInvoice, resetNumbering, restoreOptions, setOptions, wp } from '../utils/orders';

// Pain P1 (SPEC §3, F3): competitors print the currency as a code ("1234.50 EUR") in their free tier. Ours prints
// what WooCommerce prints: the symbol, and the store's separators.

const BILLING = { first_name: 'Erika', last_name: 'Mustermann', country: 'DE' };

test.describe( 'Pain P1: currency symbols and the store number format', () => {
	const orders: number[] = [];
	let previous: Record< string, string | null > = {};

	test.beforeAll( () => {
		wp( 'plugin', 'activate', 'performant-pdf-invoices' );
		resetNumbering();
	} );

	test.afterAll( () => {
		deleteOrders( orders );
		restoreOptions( previous );
		resetNumbering();
	} );

	test( 'EUR with a comma decimal: 1.234,50 and €, never the code', async ( { admin, page } ) => {
		previous = setOptions( {
			woocommerce_currency: 'EUR',
			woocommerce_price_decimal_sep: ',',
			woocommerce_price_thousand_sep: '.',
			woocommerce_price_num_decimals: '2',
		} );
		const id = orderWithInvoice( { currency: 'EUR', billing: BILLING, lines: [ { name: 'Espresso machine', total: '1234.50' } ] } );
		orders.push( id );

		const text = pdfText( ( await downloadFromOrderScreen( admin, page, id ) ).pdf );
		expect( text ).toContain( 'Espresso machine' );
		expect( text ).toContain( '1.234,50' );
		expect( text ).toContain( '€' );
		expect( text ).not.toMatch( /\bEUR\b/ );
	} );

	test( 'USD on a default store: $', async ( { admin, page } ) => {
		const before = setOptions( {
			woocommerce_currency: 'USD',
			woocommerce_price_decimal_sep: '.',
			woocommerce_price_thousand_sep: ',',
			woocommerce_price_num_decimals: '2',
		} );
		previous = { ...before, ...previous }; // The first test's values, when it ran, are the site's own.
		const id = orderWithInvoice( { currency: 'USD', billing: BILLING, lines: [ { name: 'Coffee grinder', total: '1234.50' } ] } );
		orders.push( id );

		const text = pdfText( ( await downloadFromOrderScreen( admin, page, id ) ).pdf );
		expect( text ).toContain( '1,234.50' );
		expect( text ).toContain( '$' );
		expect( text ).not.toMatch( /\bUSD\b/ );
	} );
} );
