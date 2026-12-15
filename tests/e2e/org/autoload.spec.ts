import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { createFixtures, deleteFixtures, resetPluginData, runFlows, setPluginActive, wp, type Fixtures, type FlowContext } from '../utils/org-flows';

// Autoloaded options grow by at most 2 KB (STANDARDS §4.3, QUALITY §3), and perfpdf_settings is
// never autoloaded (SPEC §7 Settings), over every flow on main (performant-pdf-invoices#42).
//
// The flows run once with our plugin inactive first, so WooCommerce's and core's own first-visit
// options are already there when "before" is measured. Then our options are removed, as on a site
// that never had the plugin, the plugin is activated and the flows run again.

const BUDGET = 2 * 1024;

/** The length of every autoloaded option's value, by name. */
function autoloaded(): Record< string, number > {
	return JSON.parse( wp( 'eval', 'echo wp_json_encode( array_map( "strlen", wp_load_alloptions( true ) ) );' ) ) as Record< string, number >;
}

function total( options: Record< string, number > ): number {
	return Object.values( options ).reduce( ( sum, length ) => sum + length, 0 );
}

test.describe( 'Org pain suite: autoload', () => {
	let fixtures: Fixtures | undefined;

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginActive( requestUtils, true );
		resetPluginData();
		fixtures = await createFixtures( requestUtils );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await setPluginActive( requestUtils, true );
		await deleteFixtures( requestUtils, fixtures );
		resetPluginData();
	} );

	test( 'the flows add at most 2 KB of autoloaded options and perfpdf_settings is not autoloaded', async ( { admin, page, browser, baseURL, requestUtils } ) => {
		test.setTimeout( 480_000 );
		const context: FlowContext = { admin, page, browser, baseURL: baseURL!, requestUtils, fixtures: fixtures!, browserRequests: [] };

		await runFlows( context, false );
		resetPluginData();
		wp( 'eval', 'foreach ( wp_load_alloptions( true ) as $name => $value ) { if ( str_starts_with( $name, "perfpdf_" ) ) { delete_option( $name ); } }' );
		const before = autoloaded();

		await runFlows( context, true );
		const after = autoloaded();

		const grown = Object.entries( after )
			.filter( ( [ name, length ] ) => length !== ( before[ name ] ?? 0 ) )
			.map( ( [ name, length ] ) => `${ name }: ${ before[ name ] ?? 'new' } → ${ length }` );
		expect( total( after ) - total( before ), `autoloaded bytes added; changed options:\n${ grown.join( '\n' ) }` ).toBeLessThanOrEqual( BUDGET );

		// "off" or "no" when saved with autoload off, "auto-off" when WordPress 6.6+ chose it through
		// wp_default_autoload_value (Plugin::settings_autoload): none of them is in wp_autoload_values_to_autoload().
		const [ autoload, loads ] = JSON.parse(
			wp( 'eval', 'global $wpdb; $value = $wpdb->get_var( "SELECT autoload FROM {$wpdb->options} WHERE option_name = \'perfpdf_settings\'" ); echo wp_json_encode( array( $value, in_array( $value, wp_autoload_values_to_autoload(), true ) ) );' )
		) as [ string | null, boolean ];
		expect( autoload, 'perfpdf_settings is in the options table' ).not.toBeNull();
		expect( loads, `perfpdf_settings autoload is "${ autoload }"` ).toBe( false );
	} );
} );
