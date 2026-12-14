import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { pdfText } from '../utils/pdf-text';
import { deleteOrders, downloadFromOrderScreen, orderWithInvoice, resetNumbering, siteShell, wp } from '../utils/orders';

// Pain P2 (SPEC §3, F3, Must never 4): competitors' theme overrides stop working after an update, and their PDF engine
// runs out of memory on large orders. Ours reads yourtheme/woocommerce/pdf/invoice.php, and prints 200 lines in budget.

const PLUGIN = 'wp-content/plugins/performant-pdf-invoices';
const THEME = 'perfpdf-test-theme';
const BILLING = { first_name: 'Erika', last_name: 'Mustermann', country: 'DE' };
const PRINT_BUDGET_MS = 3000; // SPEC §8: a 200-line order under 3 s.

test.describe( 'Pain P2: template overrides and large orders', () => {
	const orders: number[] = [];
	let previousTheme = '';

	test.beforeAll( () => {
		wp( 'plugin', 'activate', 'performant-pdf-invoices' );
		resetNumbering();
		previousTheme = wp( 'option', 'get', 'stylesheet' ).trim();
		// The fixture theme, copied where WordPress looks for themes; removed again afterwards.
		siteShell( `rm -rf wp-content/themes/${ THEME } && cp -R ${ PLUGIN }/tests/fixtures/themes/${ THEME } wp-content/themes/${ THEME }` );
	} );

	test.afterAll( () => {
		if ( previousTheme ) {
			wp( 'theme', 'activate', previousTheme );
		}
		siteShell( `rm -rf wp-content/themes/${ THEME }` );
		deleteOrders( orders );
		resetNumbering();
	} );

	test( "a theme's woocommerce/pdf/invoice.php is used; without it, the plugin's template", async ( { admin, page } ) => {
		// The override and the plugin template declare the same template version: an override written for it still applies.
		const versions = wp(
			'eval',
			`$t = 'Performant\\\\PdfInvoices\\\\Template'; echo $t::version( PERFPDF_DIR . '/templates/invoice.php' ) . ',' . $t::version( WP_CONTENT_DIR . '/themes/${ THEME }/woocommerce/pdf/invoice.php' );`
		);
		expect( versions ).toBe( '1,1' );

		// One order per template: a stored invoice file keeps the template it was first printed with (SPEC §7, Storage).
		wp( 'theme', 'activate', THEME );
		const overridden = orderWithInvoice( { currency: 'EUR', billing: BILLING, lines: [ { name: 'Espresso beans', total: '10.00' } ] } );
		orders.push( overridden );
		const withOverride = pdfText( ( await downloadFromOrderScreen( admin, page, overridden ) ).pdf );
		expect( withOverride ).toContain( 'THEME OVERRIDE' );
		expect( withOverride ).not.toMatch( /bill to/i ); // The plugin template's heading (uppercased by its CSS).

		wp( 'theme', 'activate', previousTheme );
		const plain = orderWithInvoice( { currency: 'EUR', billing: BILLING, lines: [ { name: 'Espresso beans', total: '10.00' } ] } );
		orders.push( plain );
		const withPlugin = pdfText( ( await downloadFromOrderScreen( admin, page, plain ) ).pdf );
		expect( withPlugin ).toMatch( /bill to/i );
		expect( withPlugin ).toContain( 'Espresso beans' );
		expect( withPlugin ).not.toContain( 'THEME OVERRIDE' );
	} );

	test( 'a 200-line order prints, first line to last, within the budget', async ( { admin, page } ) => {
		const lines = Array.from( { length: 200 }, ( _, i ) => ( { name: `Pain suite line ${ String( i + 1 ).padStart( 3, '0' ) }`, total: '1.00' } ) );
		const id = orderWithInvoice( { currency: 'EUR', billing: BILLING, lines } );
		orders.push( id );

		const { pdf, ms } = await downloadFromOrderScreen( admin, page, id );
		const text = pdfText( pdf );
		expect( text ).toContain( 'Pain suite line 001' );
		expect( text ).toContain( 'Pain suite line 200' );
		expect( ms, `the 200-line print took ${ ms } ms` ).toBeLessThan( PRINT_BUDGET_MS );
	} );
} );
