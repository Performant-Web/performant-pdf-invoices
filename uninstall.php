<?php
/**
 * Uninstall (SPEC §10, STANDARDS §5.3): removes the settings, the schema version, the recent print times, the
 * sequence table, our transients, `_perfpdf_failure`, `_perfpdf_facturx_failed` and our scheduled actions on every site. Keeps the `_perfpdf_invoice` and
 * `_perfpdf_packing_slip` order meta (accounting records; Sequence::install() continues the numbering from them
 * after a reinstall), and the stored PDFs unless the store ticked "Delete stored PDF files when the plugin is
 * deleted". Also keeps one option, `perfpdf_high_water`: the highest number each sequence issued, so a number of
 * a deleted order is not issued again after a reinstall. Ticking "Delete stored PDF files" deletes it too.
 *
 * Closures, not functions, so the file can run more than once in one process (the tests do).
 *
 * @package Performant\PdfInvoices
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$perfpdf_delete_everything = static function (): bool {
	$settings = get_option( 'perfpdf_settings', array() );
	return is_array( $settings ) && ! empty( $settings['delete_files_on_uninstall'] );
};

$perfpdf_delete_folder = static function (): void {
	$folder = wp_upload_dir( null, false )['basedir'] . '/performant-pdf-invoices';
	// The direct method: uploads is the site's own folder, and uninstall can't ask for FTP credentials.
	require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
	if ( is_dir( $folder ) ) {
		( new WP_Filesystem_Direct( null ) )->rmdir( $folder, true );
	}
};

// Keeps the highest number of each sequence (never lowers an earlier kept value). Runs before the table is dropped.
$perfpdf_keep_high_water = static function (): void {
	global $wpdb;
	$table = $wpdb->prefix . 'perfpdf_sequences';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a schema check: no table, no numbers to keep.
	if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
		return;
	}
	$kept = get_option( 'perfpdf_high_water', array() ); // Sequence::HIGH_WATER_OPTION.
	$kept = is_array( $kept ) ? $kept : array();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one read of our own table, before it is dropped.
	foreach ( (array) $wpdb->get_results( "SELECT name, n FROM {$wpdb->prefix}perfpdf_sequences", ARRAY_A ) as $row ) {
		$kept[ $row['name'] ] = max( (int) ( $kept[ $row['name'] ] ?? 0 ), (int) $row['n'] );
	}
	// Not autoloaded: it is read on install, never on a front-end page load.
	update_option( 'perfpdf_high_water', $kept, false );
};

$perfpdf_clean_site = static function () use ( $perfpdf_delete_everything, $perfpdf_delete_folder, $perfpdf_keep_high_water ): void {
	global $wpdb;

	if ( $perfpdf_delete_everything() ) {
		$perfpdf_delete_folder();
		delete_option( 'perfpdf_high_water' );
	} else {
		$perfpdf_keep_high_water();
	}

	delete_option( 'perfpdf_settings' );
	delete_option( 'perfpdf_db_version' );
	delete_option( 'perfpdf_print_times' ); // PrintTimes::OPTION.

	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- uninstall: one-off cleanup of our own rows and table.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}perfpdf_sequences" );
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_perfpdf_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_perfpdf_' ) . '%'
		)
	);
	$meta_tables = array( $wpdb->postmeta, $wpdb->prefix . 'wc_orders_meta' );
	foreach ( $meta_tables as $table ) {
		if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE meta_key IN (%s, %s)", '_perfpdf_failure', '_perfpdf_facturx_failed' ) );
		}
	}
	// phpcs:enable

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), 'perfpdf' );
	}
};

if ( ! is_multisite() ) {
	$perfpdf_clean_site();
	return;
}

// Every site, 100 at a time (STANDARDS N8).
for ( $perfpdf_offset = 0; ; $perfpdf_offset += 100 ) {
	$perfpdf_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 100,
			'offset' => $perfpdf_offset,
		)
	);
	foreach ( $perfpdf_sites as $perfpdf_site ) {
		switch_to_blog( (int) $perfpdf_site );
		$perfpdf_clean_site();
		restore_current_blog();
	}
	if ( count( $perfpdf_sites ) < 100 ) {
		break;
	}
}
