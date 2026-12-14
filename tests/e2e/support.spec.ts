import type { Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

const SCREEN = '/wp-admin/admin.php?page=perfpdf&tab=support';

// axe-core comes with @wordpress/scripts (through eslint-plugin-jsx-a11y): no dependency of our own (as status.spec.ts).
async function seriousViolations( page: Page ): Promise< string[] > {
	await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
	const results = await page.evaluate( () =>
		( window as unknown as { axe: { run: ( context: unknown, options: unknown ) => Promise< { violations: { id: string; impact: string | null; nodes: unknown[] }[] } > } } ).axe.run(
			{ include: [ '#wpbody-content .wrap' ] },
			{ runOnly: [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice' ] }
		)
	);
	return results.violations
		.filter( ( v ) => v.impact === 'serious' || v.impact === 'critical' )
		.map( ( v ) => `${ v.id } (${ v.impact }, ${ v.nodes.length } nodes)` );
}

test.describe( 'Support tab', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'PUT',
			path: '/wp/v2/plugins/performant-pdf-invoices/performant-pdf-invoices',
			data: { status: 'active' },
		} );
	} );

	test.describe( 'with the clipboard allowed', () => {
		test.use( { permissions: [ 'clipboard-read', 'clipboard-write' ] } );

		test( 'Copy diagnostics puts the textarea’s text on the clipboard', async ( { page } ) => {
			await page.goto( SCREEN );
			await expect( page.getByRole( 'navigation', { name: 'PDF Invoices screens' } ).getByRole( 'link', { name: 'Support' } ) ).toHaveAttribute( 'aria-current', 'page' );
			const textarea = page.getByRole( 'textbox', { name: 'Diagnostics' } );
			const expected = await textarea.inputValue();
			expect( expected ).toContain( '=== Performant PDF Invoices diagnostics ===' );

			await page.getByRole( 'button', { name: 'Copy diagnostics' } ).click();
			await expect( page.locator( '#perfpdf-copy-status' ) ).toHaveText( 'Diagnostics copied.' );
			expect( await page.evaluate( () => navigator.clipboard.readText() ) ).toBe( expected );
			await page.screenshot( { path: test.info().outputPath( 'support-tab.png' ), fullPage: true } );
		} );
	} );

	test( 'with the clipboard denied, the text is selected and the shortcut shown', async ( { page } ) => {
		await page.addInitScript( () => {
			Object.defineProperty( navigator, 'clipboard', {
				value: { writeText: () => Promise.reject( new DOMException( 'Denied', 'NotAllowedError' ) ) },
			} );
		} );
		await page.goto( SCREEN );
		await page.getByRole( 'button', { name: 'Copy diagnostics' } ).click();
		await expect( page.locator( '#perfpdf-copy-status' ) ).toHaveText( 'Press Ctrl+C (Cmd+C on a Mac) to copy.' );
		await expect( page.getByRole( 'textbox', { name: 'Diagnostics' } ) ).toBeFocused();
		const selected = await page.evaluate( () => {
			const el = document.getElementById( 'perfpdf-diagnostics' ) as HTMLTextAreaElement;
			return el.selectionEnd - el.selectionStart === el.value.length;
		} );
		expect( selected ).toBe( true );
	} );

	test.describe( 'without JavaScript', () => {
		test.use( { javaScriptEnabled: false } );

		test( 'the textarea is there and the button is not', async ( { page } ) => {
			await page.goto( SCREEN );
			await expect( page.getByRole( 'textbox', { name: 'Diagnostics' } ) ).toBeVisible();
			await expect( page.getByRole( 'textbox', { name: 'Diagnostics' } ) ).toHaveAttribute( 'readonly', '' );
			await expect( page.locator( '#perfpdf-copy-diagnostics' ) ).toBeHidden();
		} );
	} );

	test( 'Tab reaches the textarea, then the button', async ( { page } ) => {
		await page.goto( SCREEN );
		await expect( page.getByRole( 'button', { name: 'Copy diagnostics' } ) ).toBeVisible();
		await page.locator( '.nav-tab-active' ).focus();
		await page.keyboard.press( 'Tab' );
		await expect( page.getByRole( 'textbox', { name: 'Diagnostics' } ) ).toBeFocused();
		await page.keyboard.press( 'Tab' );
		await expect( page.getByRole( 'button', { name: 'Copy diagnostics' } ) ).toBeFocused();
	} );

	test( 'axe-core finds no serious or critical violation', async ( { page } ) => {
		await page.goto( SCREEN );
		await expect( page.getByRole( 'button', { name: 'Copy diagnostics' } ) ).toBeVisible();
		expect( await seriousViolations( page ) ).toEqual( [] );
	} );
} );
