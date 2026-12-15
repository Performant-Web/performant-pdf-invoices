import type { Locator, Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { wp } from './utils/org-flows';

// Visual regression of our admin tabs, left-to-right and right-to-left (QUALITY §2, STANDARDS §7.5 and §8.2,
// performant-pdf-invoices#93). Element shots, so a change to WordPress's own admin around them doesn't move them.
// A change to how a tab looks fails here until the references in admin-visual.spec.ts-snapshots/ are regenerated on
// purpose, in the dev image, with `--update-snapshots`, in a PR that shows before and after.
//
// Right-to-left without a language pack: fixtures/rtl.php, copied into mu-plugins for this spec only, switches the
// text direction while the option perfpdf_e2e_rtl is 1. Both are removed afterwards, so the other specs never see them.

const SCREEN = '/wp-admin/admin.php?page=perfpdf';
const MU_PLUGIN = 'wp-content/mu-plugins/perfpdf-e2e-rtl.php';
const RTL_OPTION = 'perfpdf_e2e_rtl';

// As visual.spec.ts, with the options its issue chose for screens.
const SHOT = { maxDiffPixelRatio: 0.01, threshold: 0.05, animations: 'disabled' } as const;

// Notices from WordPress or other plugins, which common.js moves into .wrap, aren't ours to compare; nor is the admin
// bar, whose menus (Query Monitor's in the middle) can open under the mouse and over the shot.
const HIDE_NOTICES =
	'#wpadminbar, #wpbody-content .notice, #wpbody-content .update-nag, #wpbody-content .error, #wpbody-content .updated { display: none !important; }';

// Fixed values, so the Settings form shows the same text on every site.
const SETTINGS = {
	shop_name: 'Example Shop',
	address: 'Main Street 1\n1000 Example City',
	tax_id: 'EX123456789',
	logo: 0,
	accent: '#1d2327',
	footer: '',
	invoice_statuses: [ 'processing', 'completed' ],
	packing_slip_statuses: [ 'processing' ],
	prefix: '',
	suffix: '',
	padding: 0,
	yearly_reset: false,
	start_number: 1,
	storage: 'files',
};

function setRtl( on: boolean ): void {
	if ( on ) {
		wp( 'option', 'update', RTL_OPTION, '1', '--autoload=no' );
	} else {
		removeRtlOption();
	}
}

function removeRtlOption(): void {
	try {
		wp( 'option', 'delete', RTL_OPTION );
	} catch {
		// Not set.
	}
}

function rtlOptionExists(): boolean {
	try {
		wp( 'option', 'get', RTL_OPTION );
		return true;
	} catch {
		return false;
	}
}

// Open a tab in a direction, check the direction took, and move the mouse to the bottom corner on the content side: the
// .wrap's outer margin, where nothing has a hover state or opens a menu (the admin bar's menus did, over the shots).
async function open( page: Page, tab: string, rtl: boolean ): Promise< void > {
	setRtl( rtl );
	await page.goto( tab ? `${ SCREEN }&tab=${ tab }` : SCREEN );
	// WordPress prints dir only for right-to-left.
	const html = page.locator( 'html' );
	await ( rtl ? expect( html ).toHaveAttribute( 'dir', 'rtl' ) : expect( html ).not.toHaveAttribute( 'dir', 'rtl' ) );
	const { width, height } = page.viewportSize() ?? { width: 1280, height: 720 };
	await page.mouse.move( rtl ? 2 : width - 2, height - 2 );
}

async function shot( target: Locator, name: string, mask: Locator[] = [] ): Promise< void > {
	await expect( target ).toHaveScreenshot( name, { ...SHOT, mask, style: HIDE_NOTICES } );
}

test.describe( 'Admin tabs look the same', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'PUT',
			path: '/wp/v2/plugins/performant-pdf-invoices/performant-pdf-invoices',
			data: { status: 'active' },
		} );
		wp( 'option', 'update', 'perfpdf_settings', JSON.stringify( SETTINGS ), '--format=json', '--autoload=no' );
		removeRtlOption();
		testsCli( `mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-pdf-invoices/tests/e2e/fixtures/rtl.php ${ MU_PLUGIN }` );
	} );

	test.afterAll( () => {
		testsCli( `rm -f ${ MU_PLUGIN }` );
		removeRtlOption();
		wp( 'option', 'delete', 'perfpdf_settings' );
		// Nothing of this spec is left for autoload.spec or the leftover scan.
		expect( testsCli( `test -e ${ MU_PLUGIN } && echo left || echo gone` ).trim() ).toBe( 'gone' );
		expect( rtlOptionExists() ).toBe( false );
	} );

	for ( const rtl of [ false, true ] ) {
		const dir = rtl ? 'rtl' : 'ltr';

		test( `Settings, ${ dir }: the settings form`, async ( { page } ) => {
			await open( page, '', rtl );
			const form = page.locator( '#wpbody-content form[action="options.php"]' );
			await expect( form.getByRole( 'textbox', { name: 'Shop name' } ) ).toHaveValue( SETTINGS.shop_name );
			await shot( form, `settings-${ dir }.png` );
		} );

		test( `Status, ${ dir }: the Checks section`, async ( { page } ) => {
			await open( page, 'status', rtl );
			const heading = page.getByRole( 'heading', { name: 'Checks', exact: true } );
			await expect( heading ).toBeVisible();
			// The section is the heading and what follows it: "All checks passed." or the table.
			await shot( heading.locator( 'xpath=following-sibling::*[1]' ), `status-checks-${ dir }.png` );
		} );

		test( `Support, ${ dir }: the heading, sentence and button`, async ( { page } ) => {
			await open( page, 'support', rtl );
			await expect( page.getByRole( 'button', { name: 'Copy diagnostics' } ) ).toBeVisible();
			// The diagnostics text has versions in it: masked.
			await shot( page.locator( '#wpbody-content .wrap' ), `support-${ dir }.png`, [ page.getByRole( 'textbox', { name: 'Diagnostics' } ) ] );
		} );
	}
} );
