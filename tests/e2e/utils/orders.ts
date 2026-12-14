import { execFileSync } from 'node:child_process';
import type { Page } from '@playwright/test';
import type { Admin } from '@wordpress/e2e-test-utils-playwright';
import { expect } from '@wordpress/e2e-test-utils-playwright';

// Orders, settings and themes for the org pain suite (tests/e2e/org/pain-*.spec.ts), set up through WP-CLI on the
// site under test: directly when the tests run in the site's container (bin/check sets PERFPDF_WP_ROOT), else wp-env.

export function wp( ...args: string[] ): string {
	if ( process.env.PERFPDF_WP_ROOT ) {
		return execFileSync( 'wp', args, { cwd: process.env.PERFPDF_WP_ROOT, encoding: 'utf8' } );
	}
	return execFileSync( 'npx', [ 'wp-env', 'run', 'tests-cli', 'wp', ...args ], { encoding: 'utf8' } );
}

/** A shell command in the WordPress folder of the site under test. */
export function siteShell( script: string ): string {
	if ( process.env.PERFPDF_WP_ROOT ) {
		return execFileSync( 'sh', [ '-c', script ], { cwd: process.env.PERFPDF_WP_ROOT, encoding: 'utf8' } );
	}
	return execFileSync( 'npx', [ 'wp-env', 'run', 'tests-cli', 'sh', '-c', script ], { encoding: 'utf8' } );
}

// PHP run by `wp eval` with a value passed in as base64 JSON ($in), so names in any script reach it unchanged.
function php( code: string, input: unknown ): string {
	const encoded = Buffer.from( JSON.stringify( input ), 'utf8' ).toString( 'base64' );
	return wp( 'eval', `$in = json_decode( base64_decode( '${ encoded }' ), true ); ${ code }` );
}

/** Sets options and returns their previous values (null: the option did not exist), for restoreOptions(). */
export function setOptions( values: Record< string, string > ): Record< string, string | null > {
	return JSON.parse(
		php(
			'$old = array(); foreach ( $in as $k => $v ) { $old[ $k ] = get_option( $k, null ); update_option( $k, $v ); } echo wp_json_encode( $old );',
			values
		)
	);
}

export function restoreOptions( previous: Record< string, string | null > ): void {
	php( 'foreach ( $in as $k => $v ) { null === $v ? delete_option( $k ) : update_option( $k, $v ); }', previous );
}

// A test site only: start the invoice numbers again and use the default settings, so the first invoice is 1.
export function resetNumbering(): void {
	wp(
		'eval',
		'global $wpdb; $wpdb->suppress_errors( true ); $wpdb->query( "DELETE FROM " . Performant\\PdfInvoices\\Sequence::table() ); delete_option( "perfpdf_settings" );'
	);
}

export type OrderSpec = {
	currency: string;
	billing: { first_name: string; last_name: string; country: string };
	lines: Array< { name: string; total: string } >;
};

/**
 * A processing order with product lines that need no product (the name is what the invoice prints), and its invoice
 * issued as the "Create PDF invoice" action does. Returns the order ID.
 */
export function orderWithInvoice( spec: OrderSpec ): number {
	const id = Number(
		php(
			// The admin request's memory limit: the dev site's WP-CLI starts at ~110 MB of its 128 MB.
			`wp_raise_memory_limit( 'admin' );
			$order = new WC_Order();
			$order->set_currency( $in['currency'] );
			$order->set_billing_first_name( $in['billing']['first_name'] );
			$order->set_billing_last_name( $in['billing']['last_name'] );
			$order->set_billing_country( $in['billing']['country'] );
			$order->set_billing_email( 'pain-suite@example.com' );
			foreach ( $in['lines'] as $line ) {
				$item = new WC_Order_Item_Product();
				$item->set_props( array( 'name' => $line['name'], 'quantity' => 1, 'subtotal' => $line['total'], 'total' => $line['total'] ) );
				$order->add_item( $item );
			}
			$order->calculate_totals( false );
			$order->set_status( 'processing' );
			$order->save();
			$issued = Performant\\PdfInvoices\\Documents::issue( $order );
			if ( is_wp_error( $issued ) ) { WP_CLI::error( $issued->get_error_message() ); }
			echo $order->get_id();`,
			spec
		).trim()
	);
	expect( id, 'order created' ).toBeGreaterThan( 0 );
	return id;
}

export function deleteOrders( ids: number[] ): void {
	php( 'foreach ( $in as $id ) { $o = wc_get_order( $id ); if ( $o ) { $o->delete( true ); } }', ids );
}

/**
 * Opens the order screen (HPOS) as the administrator and follows its "Download invoice (PDF)" link, the path a store
 * uses. Returns the PDF's bytes and how long the download took, in milliseconds.
 */
export async function downloadFromOrderScreen( admin: Admin, page: Page, orderId: number ): Promise< { pdf: Buffer; ms: number } > {
	await admin.visitAdminPage( 'admin.php', `page=wc-orders&action=edit&id=${ orderId }` );
	const href = await page.locator( '#perfpdf_documents' ).getByRole( 'link', { name: 'Download invoice (PDF)' } ).getAttribute( 'href' );
	expect( href, 'the order screen links to the invoice' ).toBeTruthy();

	const started = Date.now();
	const response = await page.request.get( href! );
	const ms = Date.now() - started;

	expect( response.status() ).toBe( 200 );
	expect( response.headers()[ 'content-type' ] ).toBe( 'application/pdf' );
	const pdf = await response.body();
	expect( pdf.subarray( 0, 5 ).toString() ).toBe( '%PDF-' );
	return { pdf, ms };
}
