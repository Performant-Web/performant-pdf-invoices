import type { Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginActive } from '../utils/org-flows';

// Only the admin menu entry SPEC §7 declares: WooCommerce → PDF Invoices (page=perfpdf), and nothing
// else (PRINCIPLES P7, QUALITY §3, performant-pdf-invoices#43). The menu is read as the administrator
// sees it, rendered from $menu and $submenu, with the plugin inactive and then active.

const DECLARED = [ 'admin.php?page=wc-admin → admin.php?page=perfpdf' ];

/** Every admin menu entry, as "top-level link" for a menu and "top-level link → link" for a submenu entry. */
async function menuEntries( page: Page ): Promise< string[] > {
	return page.locator( '#adminmenu > li.menu-top' ).evaluateAll( ( items ) => {
		const link = ( a: Element | null ) => ( a?.getAttribute( 'href' ) ?? '' ).replace( /^.*\/wp-admin\//, '' );
		return items.flatMap( ( item ) => {
			const top = link( item.querySelector( ':scope > a' ) );
			return [ top, ...Array.from( item.querySelectorAll( '.wp-submenu a' ) ).map( ( a ) => `${ top } → ${ link( a ) }` ) ];
		} );
	} );
}

test.describe( 'Org pain suite: menus', () => {
	test.afterAll( async ( { requestUtils } ) => {
		await setPluginActive( requestUtils, true );
	} );

	test( 'activating adds only WooCommerce → PDF Invoices', async ( { admin, page, requestUtils } ) => {
		await setPluginActive( requestUtils, false );
		await admin.visitAdminPage( 'index.php' );
		const inactive = await menuEntries( page );

		await setPluginActive( requestUtils, true );
		await admin.visitAdminPage( 'index.php' );
		const active = await menuEntries( page );

		expect( active.filter( ( entry ) => ! inactive.includes( entry ) ), 'entries added' ).toEqual( DECLARED );
		expect( inactive.filter( ( entry ) => ! active.includes( entry ) ), 'entries removed' ).toEqual( [] );
		await expect( page.locator( '#adminmenu a[href$="admin.php?page=perfpdf"]' ) ).toHaveText( 'PDF Invoices' );
	} );
} );
