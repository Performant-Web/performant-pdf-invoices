<?php
/**
 * Prints the visual-regression fixtures as PDFs (tests/e2e/visual.spec.ts, SPEC §9, Must never 3).
 *
 * Run with WP-CLI: wp eval-file tests/fixtures/render-documents.php <folder>
 * The folder is absolute, or relative to the plugin. Each fixture in tests/fixtures/documents/ gets the test logo
 * and one accent colour, so the free styling (SPEC F3) is in every image; everything else comes from the fixture's
 * JSON, never from the site, so the output does not depend on the site's settings or the date.
 *
 * @package Performant\PdfInvoices
 */

use Performant\PdfInvoices\Pdf;
use Performant\PdfInvoices\Template;

// phpcs:disable WordPress.WP.AlternativeFunctions -- A test script writing to a temporary folder.

$perfpdf_out = (string) ( $args[0] ?? '' );
if ( '' === $perfpdf_out ) {
	WP_CLI::error( 'Usage: wp eval-file tests/fixtures/render-documents.php <folder>' );
}
if ( ! str_starts_with( $perfpdf_out, '/' ) ) {
	$perfpdf_out = PERFPDF_DIR . '/' . $perfpdf_out;
}
wp_mkdir_p( $perfpdf_out );

/**
 * The test logo as an attachment, imported on the first run and found again after that.
 */
function perfpdf_visual_logo(): int {
	$found = get_posts(
		array(
			'post_type'   => 'attachment',
			'post_status' => 'inherit',
			'meta_key'    => '_perfpdf_visual_logo', // phpcs:ignore WordPress.DB.SlowDBQuery -- One test lookup.
			'fields'      => 'ids',
			'numberposts' => 1,
		)
	);
	if ( $found && is_readable( (string) get_attached_file( (int) $found[0] ) ) ) {
		return (int) $found[0];
	}

	$upload = wp_upload_bits( 'perfpdf-logo.png', null, file_get_contents( PERFPDF_DIR . '/tests/e2e/fixtures/perfpdf-logo.png' ) );
	if ( $upload['error'] ) {
		WP_CLI::error( 'Could not import the logo: ' . $upload['error'] );
	}
	$id = wp_insert_attachment(
		array(
			'post_mime_type' => 'image/png',
			'post_title'     => 'Performant PDF visual-regression logo',
			'post_status'    => 'inherit',
		),
		$upload['file']
	);
	update_post_meta( $id, '_perfpdf_visual_logo', 1 );

	return (int) $id;
}

$perfpdf_logo = perfpdf_visual_logo();

// Output name => [fixture, paper].
$perfpdf_set = array(
	'invoice-a4'        => array( 'invoice', 'A4' ),
	'invoice-letter'    => array( 'invoice', 'letter' ),
	'packing-slip-a4'   => array( 'packing-slip', 'A4' ),
	'invoice-10-lines'  => array( 'invoice-10-lines', 'A4' ),
	'invoice-200-lines' => array( 'invoice-200-lines', 'A4' ),
	'invoice-tax-summary' => array( 'invoice-tax-summary', 'A4' ),
	'invoice-hebrew'    => array( 'invoice-hebrew', 'A4' ),
	'invoice-arabic'    => array( 'invoice-arabic', 'A4' ),
	'invoice-cjk-fonts' => array( 'invoice-cjk-fonts', 'A4' ),
);

foreach ( $perfpdf_set as $perfpdf_name => list( $perfpdf_fixture, $perfpdf_paper ) ) {
	$perfpdf_data = json_decode( (string) file_get_contents( PERFPDF_DIR . '/tests/fixtures/documents/' . $perfpdf_fixture . '.json' ), true );

	$perfpdf_data['shop']['logo']   = $perfpdf_logo;
	$perfpdf_data['shop']['accent'] = '#1e6091';

	file_put_contents( $perfpdf_out . '/' . $perfpdf_name . '.pdf', Pdf::render( Template::html( $perfpdf_data ), $perfpdf_paper ) );
}

WP_CLI::success( count( $perfpdf_set ) . ' PDFs in ' . $perfpdf_out );
