import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog } from '../utils/debug-log';
import { resetPluginData, wp } from '../utils/org-flows';

// QUALITY §3 lifecycle and §3.1 leftover scan (performant-pdf-invoices#46): activate, visit every tab, issue an
// invoice, deactivate, uninstall. debug.log stays clean, and afterwards nothing of ours is left on the site but the
// kept order meta (`_perfpdf_invoice`, `_perfpdf_packing_slip`) and, with the box unticked, the PDF folder (SPEC §10).
//
// The plugin folder is the developer's checkout (a bind mount), so uninstall runs through WP-CLI with --skip-delete:
// the same uninstall.php the Plugins screen's "Delete" runs, without removing the files.

const PLUGIN = 'performant-pdf-invoices/performant-pdf-invoices';
const SETTINGS = '/wp-admin/admin.php?page=perfpdf';
const KEPT_META = [ '_perfpdf_invoice', '_perfpdf_packing_slip' ];

// Everything named `perfpdf` on the site: options, user meta, order meta (posts and HPOS), cron, Action Scheduler,
// tables, and the uploads folder.
const SCAN = `
global $wpdb;
$like = '%' . $wpdb->esc_like( 'perfpdf' ) . '%';
$meta = array();
foreach ( array( $wpdb->postmeta, $wpdb->prefix . 'wc_orders_meta' ) as $t ) {
	if ( $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) ) {
		$meta = array_merge( $meta, $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$t} WHERE meta_key LIKE %s", $like ) ) );
	}
}
$actions = array();
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'actionscheduler_actions' ) ) ) {
	$actions = $wpdb->get_col( $wpdb->prepare( "SELECT a.hook FROM {$wpdb->prefix}actionscheduler_actions a LEFT JOIN {$wpdb->prefix}actionscheduler_groups g ON g.group_id = a.group_id WHERE a.status = 'pending' AND ( a.hook LIKE %s OR g.slug LIKE %s )", $like, $like ) );
}
echo wp_json_encode( array(
	'options'  => $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ),
	'usermeta' => $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $like ) ),
	'meta'     => array_values( array_unique( $meta ) ),
	'cron'     => str_contains( wp_json_encode( _get_cron_array() ), 'perfpdf' ),
	'actions'  => $actions,
	'tables'   => $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) ),
	'uploads'  => array_map( 'basename', glob( wp_upload_dir( null, false )['basedir'] . '/*perfpdf*' ) ?: array() ),
	'folder'   => is_dir( wp_upload_dir( null, false )['basedir'] . '/performant-pdf-invoices' ),
) );`;

type Scan = {
	options: string[];
	usermeta: string[];
	meta: string[];
	cron: boolean;
	actions: string[];
	tables: string[];
	uploads: string[];
	folder: boolean;
};

test.describe( 'Org pain suite: lifecycle', () => {
	let orderId = 0;

	test.beforeAll( () => {
		wp( 'plugin', 'deactivate', 'performant-pdf-invoices' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( ! wp( 'plugin', 'list', '--status=active', '--field=name' ).includes( 'performant-pdf-invoices' ) ) {
			wp( 'plugin', 'activate', 'performant-pdf-invoices' );
		}
		if ( orderId ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/orders/${ orderId }`, params: { force: true } } );
		}
		resetPluginData();
	} );

	test( 'activate, use, deactivate and uninstall leave a clean log and only the kept records', async ( { page, requestUtils } ) => {
		test.setTimeout( 180_000 );
		clearDebugLog();

		await page.goto( '/wp-admin/plugins.php' );
		await page.locator( `tr[data-plugin="${ PLUGIN }.php"] .activate a` ).click();
		await page.waitForLoadState();
		wp( 'plugin', 'is-active', 'performant-pdf-invoices' ); // Throws when activation failed.
		resetPluginData();

		await page.goto( SETTINGS );
		await expect( page.getByLabel( 'Delete stored PDF files when the plugin is deleted' ) ).not.toBeChecked();
		await page.goto( `${ SETTINGS }&tab=status` );
		await page.goto( `${ SETTINGS }&tab=support` );

		const order = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/orders',
			data: {
				status: 'processing',
				billing: { first_name: 'Lena', last_name: 'Lifecycle', country: 'DE', email: 'lena@example.com' },
				fee_lines: [ { name: 'Consulting', total: '10.00' } ],
			},
		} ) ) as { id: number };
		orderId = order.id;
		await page.goto( `/wp-admin/admin.php?page=wc-orders&action=edit&id=${ orderId }` );
		await page.locator( 'select[name="wc_order_action"]' ).selectOption( 'perfpdf_create_invoice' );
		await page.locator( '#woocommerce-order-actions' ).getByRole( 'button', { name: 'Update' } ).click();
		await page.waitForLoadState();
		await expect( page.locator( '#woocommerce-order-notes' ).getByText( /PDF invoice \S+ issued\./ ) ).toBeVisible();

		await page.goto( '/wp-admin/plugins.php' );
		await page.locator( `tr[data-plugin="${ PLUGIN }.php"] .deactivate a` ).click();
		await page.waitForLoadState();
		wp( 'plugin', 'uninstall', 'performant-pdf-invoices', '--skip-delete' );

		const scan = JSON.parse( wp( 'eval', SCAN ) ) as Scan;
		// The pain suite's fixture theme (tests/fixtures/themes/perfpdf-test-theme) is the tests', not the plugin's.
		expect( scan.options.filter( ( name ) => ! name.startsWith( 'theme_mods_perfpdf-test-theme' ) ) ).toEqual( [] );
		expect( scan.usermeta ).toEqual( [] );
		expect( scan.meta.filter( ( key ) => ! KEPT_META.includes( key ) ) ).toEqual( [] );
		expect( scan.meta ).toContain( '_perfpdf_invoice' );
		expect( scan.cron ).toBe( false );
		expect( scan.actions ).toEqual( [] );
		expect( scan.tables ).toEqual( [] );
		expect( scan.uploads ).toEqual( [] );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );
} );
