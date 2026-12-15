import type { APIRequestContext, APIResponse } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from '../utils/debug-log';
import { setPluginActive, wp } from '../utils/org-flows';

// Every admin-post, AJAX and REST entry point of ours refuses logged-out visitors, subscribers and
// requests without a nonce, and changes nothing when it does (STANDARDS §3, QUALITY §3, SPEC §10,
// performant-pdf-invoices#43). The entry points are listed at run time (fixtures/entry-points.php),
// so routes added later are covered as they land.

// The one nopriv hook SPEC F1 needs: a customer's signed download link, opened logged out, goes to
// the login screen and back (Download::register). Any other nopriv hook of ours fails the spec.
const NOPRIV_TO_LOGIN = [ 'admin_post_nopriv_perfpdf_download' ];

interface EntryPoints {
	hooks: string[];
	routes: Record< string, string[] >;
}

type Caller = { name: string; request: APIRequestContext };

const LOADER = 'wp-content/mu-plugins/perfpdf-e2e-entry-points.php';

/** Everything of ours a refused call must leave as it was: settings, the sequence table, order meta. */
function state(): string {
	return wp(
		'eval',
		'global $wpdb; $wpdb->suppress_errors( true ); echo wp_json_encode( array(' +
			' get_option( "perfpdf_settings" ),' +
			' $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}perfpdf_sequences" ),' +
			' $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE \'\\\\_perfpdf\\\\_%\' ORDER BY meta_id" ),' +
			' $wpdb->get_results( "SELECT order_id, meta_key, meta_value FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key LIKE \'\\\\_perfpdf\\\\_%\' ORDER BY id" ),' +
			' ) );'
	);
}

/** Refused: 401 or 403, a wp_die() screen, AJAX's -1 or 0, or a redirect to the login screen. */
async function refused( response: APIResponse ): Promise< string | null > {
	const status = response.status();
	const location = response.headers().location ?? '';
	const body = status >= 300 && status < 400 ? '' : await response.text();
	if ( status === 401 || status === 403 ) {
		return null;
	}
	if ( status >= 300 && status < 400 && location.includes( 'wp-login.php' ) ) {
		return null;
	}
	if ( body.includes( 'id="error-page"' ) || [ '-1', '0' ].includes( body.trim() ) ) {
		return null;
	}
	return `answered ${ status }${ location ? ` → ${ location }` : '' }: ${ body.slice( 0, 120 ) }`;
}

async function logIn( playwright: { request: { newContext: ( o: object ) => Promise< APIRequestContext > } }, baseURL: string, username?: string, password?: string ): Promise< APIRequestContext > {
	const request = await playwright.request.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
	if ( username ) {
		await request.get( '/wp-login.php' );
		const response = await request.post( '/wp-login.php', {
			form: { log: username, pwd: password!, testcookie: '1', 'wp-submit': 'Log In', redirect_to: `${ baseURL }/wp-admin/profile.php` },
			maxRedirects: 0,
		} );
		expect( response.status(), `log in as ${ username }` ).toBe( 302 );
	}
	return request;
}

test.describe( 'Org pain suite: security', () => {
	const password = `Pw-${ Date.now() }-perfpdf!`;
	const userIds: number[] = [];
	const callers: Caller[] = [];
	let orderId = 0;
	let entryPoints: EntryPoints = { hooks: [], routes: {} };

	test.beforeAll( async ( { requestUtils, playwright, baseURL } ) => {
		await setPluginActive( requestUtils, true );
		testsCli( `mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-pdf-invoices/tests/e2e/fixtures/entry-points-loader.php ${ LOADER }` );

		const order = ( await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/orders',
			data: { status: 'on-hold', billing: { first_name: 'Sam', last_name: 'Secure', email: 'sam@example.com' }, fee_lines: [ { name: 'Fee', total: '5.00' } ] },
		} ) ) as { id: number };
		orderId = order.id;

		const asAdmin = await playwright.request.newContext( { baseURL, storageState: process.env.STORAGE_STATE_PATH } );
		const listed = await asAdmin.get( '/wp-admin/admin-post.php?perfpdf-e2e-entry-points=1' );
		expect( listed.status(), 'the entry-points fixture answers' ).toBe( 200 );
		entryPoints = ( await listed.json() ) as EntryPoints;
		await asAdmin.dispose();

		callers.push( { name: 'logged-out visitor', request: await logIn( playwright, baseURL! ) } );
		for ( const role of [ 'subscriber', 'shop_manager' ] ) {
			const username = `perfpdf-security-${ role }-${ Date.now() }`;
			const user = ( await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/users',
				data: { username, password, email: `${ username }@example.com`, roles: [ role ] },
			} ) ) as { id: number };
			userIds.push( user.id );
			callers.push( { name: `${ role } without a nonce`, request: await logIn( playwright, baseURL!, username, password ) } );
		}
	} );

	test.afterAll( async ( { requestUtils } ) => {
		testsCli( `rm -f ${ LOADER }` );
		for ( const { request } of callers ) {
			await request.dispose();
		}
		if ( orderId ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wc/v3/orders/${ orderId }`, params: { force: true } } );
		}
		for ( const id of userIds ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ id }`, params: { force: true, reassign: 1 } } );
		}
	} );

	test( 'no nopriv hook of ours beyond the download link', () => {
		test.info().annotations.push( { type: 'entry points', description: JSON.stringify( entryPoints ) } );

		const nopriv = entryPoints.hooks.filter( ( hook ) => hook.includes( '_nopriv_' ) && ! NOPRIV_TO_LOGIN.includes( hook ) );
		expect( nopriv, 'nopriv hooks of ours (SPEC §10: documents go only to the order\'s customer or staff)' ).toEqual( [] );
	} );

	test( 'every entry point refuses each caller and changes nothing', async () => {
		const before = state();
		const params = { order: String( orderId ), type: 'invoice' };
		const failures: string[] = [];
		const calls: [ string, ( request: APIRequestContext ) => Promise< APIResponse > ][] = [];

		for ( const hook of entryPoints.hooks ) {
			const [ , endpoint, action ] = /^(wp_ajax|admin_post)_(?:nopriv_)?(.+)$/.exec( hook )!;
			const url = endpoint === 'wp_ajax' ? '/wp-admin/admin-ajax.php' : '/wp-admin/admin-post.php';
			calls.push( [ `GET ${ url } action=${ action }`, ( r ) => r.get( url, { params: { action, ...params }, maxRedirects: 0 } ) ] );
			calls.push( [ `POST ${ url } action=${ action }`, ( r ) => r.post( url, { form: { action, ...params }, maxRedirects: 0 } ) ] );
		}
		for ( const [ route, methods ] of Object.entries( entryPoints.routes ) ) {
			const path = route.replace( /\(\?P<[^>]+>[^)]+\)/g, String( orderId ) );
			for ( const method of methods ) {
				calls.push( [ `${ method } /wp-json${ path }`, ( r ) => r.fetch( `/?rest_route=${ encodeURIComponent( path ) }`, { method, data: params, maxRedirects: 0 } ) ] );
			}
		}

		for ( const caller of callers ) {
			for ( const [ name, call ] of calls ) {
				const problem = await refused( await call( caller.request ) );
				if ( problem ) {
					failures.push( `${ name } as ${ caller.name }: ${ problem }` );
				}
			}
		}
		test.info().annotations.push( { type: 'calls', description: `${ calls.length } entry point calls × ${ callers.length } callers` } );
		expect( failures, 'calls that were not refused' ).toEqual( [] );
		expect( state(), 'settings, the sequence table and _perfpdf_* order meta after the calls' ).toBe( before );
	} );

	test( 'a logged-out download link goes to the login screen', async () => {
		const visitor = callers[ 0 ].request;
		for ( const hook of NOPRIV_TO_LOGIN.filter( ( h ) => entryPoints.hooks.includes( h ) ) ) {
			const action = hook.replace( 'admin_post_nopriv_', '' );
			const response = await visitor.get( '/wp-admin/admin-post.php', { params: { action, order: String( orderId ), type: 'invoice' }, maxRedirects: 0 } );
			expect( response.status(), hook ).toBe( 302 );
			expect( response.headers().location, hook ).toContain( 'wp-login.php' );
		}
	} );
} );
