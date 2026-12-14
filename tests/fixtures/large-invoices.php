<?php
/**
 * Issues invoices on the large fixture, for tests/e2e/large.spec.ts (performant-pdf-invoices#52, QUALITY §4).
 *
 * Run with WP-CLI: wp eval-file tests/fixtures/large-invoices.php
 * Needs a site with at least 10,000 orders. Takes the 2,000 newest orders and issues an invoice, through
 * Documents::issue(), for each one that has none, so a second run issues nothing. Prints the counts.
 *
 * Marking 20 orders with a failed PDF waits for #23's key format to reach main; until then it is skipped.
 *
 * @package Performant\PdfInvoices
 */

use Performant\PdfInvoices\Documents;

const PERFPDF_LARGE_MIN_ORDERS = 10000;
const PERFPDF_LARGE_INVOICES   = 2000;

// The admin request's memory limit: WP-CLI starts close to the default 128 MB on a large site.
wp_raise_memory_limit( 'admin' );

// No customer email while issuing on a test site: this is a fixture, not an order flow.
add_filter( 'pre_wp_mail', '__return_false' );

$perfpdf_total = (int) wc_get_orders(
	array(
		'type'     => 'shop_order',
		'limit'    => 1,
		'paginate' => true,
		'return'   => 'ids',
	)
)->total;
if ( $perfpdf_total < PERFPDF_LARGE_MIN_ORDERS ) {
	WP_CLI::error( sprintf( 'Needs the large fixture: %d orders, %d or more expected.', $perfpdf_total, PERFPDF_LARGE_MIN_ORDERS ) );
}

$perfpdf_ids = wc_get_orders(
	array(
		'type'    => 'shop_order',
		'limit'   => PERFPDF_LARGE_INVOICES,
		'orderby' => 'date',
		'order'   => 'DESC',
		'return'  => 'ids',
	)
);

$perfpdf_counts = array(
	'issued'  => 0,
	'had one' => 0,
	'failed'  => 0,
);
foreach ( $perfpdf_ids as $perfpdf_i => $perfpdf_id ) {
	$perfpdf_order = wc_get_order( $perfpdf_id );
	if ( ! $perfpdf_order instanceof WC_Order ) {
		++$perfpdf_counts['failed'];
		continue;
	}
	if ( null !== Documents::get( $perfpdf_order ) ) {
		++$perfpdf_counts['had one'];
		continue;
	}
	$perfpdf_record = Documents::issue( $perfpdf_order );
	if ( is_wp_error( $perfpdf_record ) ) {
		++$perfpdf_counts['failed'];
		WP_CLI::warning( sprintf( 'Order %d: %s', $perfpdf_id, $perfpdf_record->get_error_message() ) );
		continue;
	}
	++$perfpdf_counts['issued'];
	// Keeps the run's memory flat across 2,000 orders.
	if ( 0 === $perfpdf_i % 100 ) {
		wp_cache_flush_runtime();
	}
}

WP_CLI::log( sprintf( 'orders: %d', $perfpdf_total ) );
foreach ( $perfpdf_counts as $perfpdf_label => $perfpdf_count ) {
	WP_CLI::log( sprintf( '%s: %d', $perfpdf_label, $perfpdf_count ) );
}
WP_CLI::log( 'failure marks: skipped (#23 not on main)' );
if ( $perfpdf_counts['failed'] > 0 ) {
	WP_CLI::error( sprintf( '%d orders could not be issued.', $perfpdf_counts['failed'] ) );
}
