<?php
/**
 * The conditions that stop or degrade PDF invoices, each with its cause and fix (SPEC F5, §5.2, §5.5, §7).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\PdfInvoices\Admin\StatusScreen;

/**
 * One list for the Status tab's Checks section (Admin\StatusChecks) and Copy diagnostics' Problems (Diagnostics), so
 * both say the same thing. Static, no hooks; runs only when called. It loads no PDF code and never throws: a check
 * that can't run is a warning that says why. Each result is `id`, `label`, `status` (pass, warn or fail), `cause`
 * and `fix`; a pass has an empty cause and fix, a warning or a failure always has both.
 */
final class Checks {

	public const PASS = 'pass';
	public const WARN = 'warn';
	public const FAIL = 'fail';

	/**
	 * How many of the newest invoice records are checked against their hash (STANDARDS N8: bounded work).
	 */
	public const RECORDS_CHECKED = 1000;

	/**
	 * Every check that applies to this site, in order.
	 *
	 * @return list<array{id: string, label: string, status: string, cause: string, fix: string}>
	 */
	public static function run(): array {
		$checks = array(
			'sequence_table' => array( self::class, 'sequence_table' ),
		);
		if ( 'files' === Settings::get()['storage'] ) {
			$checks['documents_folder'] = array( self::class, 'documents_folder' );
			if ( is_dir( Storage::base_dir() ) ) {
				$checks['folder_protected'] = array( self::class, 'folder_protected' );
			}
		}
		$checks['php_extensions'] = array( self::class, 'php_extensions' );
		$checks['records_intact'] = array( self::class, 'records_intact' );

		$results = array();
		foreach ( $checks as $id => $check ) {
			$results[] = self::safely( $id, $check );
		}
		return $results;
	}

	/**
	 * The results that are not a pass.
	 *
	 * @return list<array{id: string, label: string, status: string, cause: string, fix: string}>
	 */
	public static function problems(): array {
		return array_values( array_filter( self::run(), static fn( array $result ): bool => self::PASS !== $result['status'] ) );
	}

	/**
	 * The PHP extensions Dompdf needs (mbstring, dom) and the one the logo needs (gd).
	 *
	 * @param callable(string): bool|null $loaded Whether an extension is loaded; extension_loaded() by default.
	 * @return array{id: string, label: string, status: string, cause: string, fix: string}
	 */
	public static function php_extensions( ?callable $loaded = null ): array {
		$loaded = $loaded ?? 'extension_loaded';
		$label  = self::label( 'php_extensions' );
		foreach ( array( 'mbstring', 'dom' ) as $name ) {
			if ( ! $loaded( $name ) ) {
				return self::result(
					'php_extensions',
					$label,
					self::FAIL,
					/* translators: %s: a PHP extension's name. */
					sprintf( __( 'PHP’s %s extension is missing, so PDFs can’t be printed.', 'performant-pdf-invoices' ), $name ),
					/* translators: %s: a PHP extension's name. */
					sprintf( __( 'Ask your host to enable the PHP %s extension.', 'performant-pdf-invoices' ), $name )
				);
			}
		}
		if ( ! $loaded( 'gd' ) ) {
			return self::result(
				'php_extensions',
				$label,
				self::WARN,
				__( 'PHP’s gd extension is missing, so the store logo is left out of PDFs.', 'performant-pdf-invoices' ),
				/* translators: %s: a PHP extension's name. */
				sprintf( __( 'Ask your host to enable the PHP %s extension.', 'performant-pdf-invoices' ), 'gd' )
			);
		}
		return self::result( 'php_extensions', $label );
	}

	/**
	 * The numbering table exists.
	 *
	 * @return array{id: string, label: string, status: string, cause: string, fix: string}
	 */
	private static function sequence_table(): array {
		global $wpdb;
		$table = Sequence::table();
		$label = self::label( 'sequence_table' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a schema check, not cacheable.
		if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return self::result( 'sequence_table', $label );
		}
		return self::result(
			'sequence_table',
			$label,
			self::FAIL,
			__( 'The invoice numbering table is missing, so no invoice can be issued.', 'performant-pdf-invoices' ),
			__( 'Deactivate and activate PDF Invoices to create it. If it is still missing, your database user may not be allowed to create tables: ask your host.', 'performant-pdf-invoices' )
		);
	}

	/**
	 * The folder for kept PDFs is writable, or can be made in a writable uploads folder. No path is shown.
	 *
	 * @return array{id: string, label: string, status: string, cause: string, fix: string}
	 */
	private static function documents_folder(): array {
		$dir      = Storage::base_dir();
		$label    = self::label( 'documents_folder' );
		$writable = is_dir( $dir ) ? wp_is_writable( $dir ) : wp_is_writable( dirname( $dir ) );
		if ( $writable ) {
			return self::result( 'documents_folder', $label );
		}
		return self::result(
			'documents_folder',
			$label,
			self::WARN,
			__( 'The folder for issued PDFs is not writable, so PDFs are printed each time instead of kept.', 'performant-pdf-invoices' ),
			__( 'Make wp-content/uploads/performant-pdf-invoices writable by the web server, or choose “Keep no files” in Settings.', 'performant-pdf-invoices' )
		);
	}

	/**
	 * The folder still has the index.php and .htaccess Storage::protect() writes. The file names are hashed too,
	 * so a missing one is a warning.
	 *
	 * @return array{id: string, label: string, status: string, cause: string, fix: string}
	 */
	private static function folder_protected(): array {
		$dir   = Storage::base_dir();
		$label = self::label( 'folder_protected' );
		if ( file_exists( $dir . '/index.php' ) && file_exists( $dir . '/.htaccess' ) ) {
			return self::result( 'folder_protected', $label );
		}
		return self::result(
			'folder_protected',
			$label,
			self::WARN,
			__( 'The folder for issued PDFs has lost its index.php or .htaccess file.', 'performant-pdf-invoices' ),
			__( 'Download any invoice once to have them written again.', 'performant-pdf-invoices' )
		);
	}

	/**
	 * The newest invoice records still match their hash: one order query, at most RECORDS_CHECKED records.
	 *
	 * @return array{id: string, label: string, status: string, cause: string, fix: string}
	 * @throws \RuntimeException Without WooCommerce.
	 */
	private static function records_intact(): array {
		if ( ! function_exists( 'wc_get_orders' ) || ! class_exists( OrderUtil::class ) ) {
			throw new \RuntimeException( __( 'WooCommerce is not active.', 'performant-pdf-invoices' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}
		$result  = wc_get_orders( self::invoiced_orders() );
		$changed = 0;
		foreach ( $result->orders as $order ) {
			$record   = Documents::get( $order );
			$changed += ( null !== $record && ! StatusScreen::intact( $record ) ) ? 1 : 0;
		}

		$label = (int) $result->total > self::RECORDS_CHECKED
			/* translators: %s: how many records are checked, such as 1,000. */
			? sprintf( __( 'Invoice records, of the newest %s', 'performant-pdf-invoices' ), number_format_i18n( self::RECORDS_CHECKED ) )
			: self::label( 'records_intact' );
		if ( 0 === $changed ) {
			return self::result( 'records_intact', $label );
		}
		return self::result(
			'records_intact',
			$label,
			self::WARN,
			/* translators: %d: how many invoice records. */
			sprintf( _n( '%d invoice record was changed outside the plugin, so no PDF is made from it.', '%d invoice records were changed outside the plugin, so no PDF is made from them.', $changed, 'performant-pdf-invoices' ), $changed ),
			__( 'Restore those orders’ records from a backup; the Status list below marks them.', 'performant-pdf-invoices' )
		);
	}

	/**
	 * The query for the newest orders with an invoice record. HPOS reads the condition from meta_query only; the
	 * posts store takes meta_key and meta_compare.
	 *
	 * @return array<string, mixed>
	 */
	private static function invoiced_orders(): array {
		$args = array(
			'type'     => 'shop_order',
			'limit'    => self::RECORDS_CHECKED,
			'paginate' => true,
			'orderby'  => 'date',
			'order'    => 'DESC',
		);
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the Status tab only, bounded.
			$args['meta_query'] = array(
				array(
					'key'     => Documents::META,
					'compare' => 'EXISTS',
				),
			);
			return $args;
		}
		$args['meta_key']     = Documents::META; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- as above.
		$args['meta_compare'] = 'EXISTS';
		return $args;
	}

	/**
	 * Run one check; one that throws is a warning with the reason.
	 *
	 * @param string   $id    The check's ID.
	 * @param callable $check The check.
	 * @return array{id: string, label: string, status: string, cause: string, fix: string}
	 */
	private static function safely( string $id, callable $check ): array {
		try {
			return $check();
		} catch ( \Throwable $e ) {
			return self::result(
				$id,
				self::label( $id ),
				self::WARN,
				/* translators: %s: the error message. */
				sprintf( __( 'Could not check: %s', 'performant-pdf-invoices' ), $e->getMessage() ),
				__( 'Reload this page. If it says the same, send this message to support.', 'performant-pdf-invoices' )
			);
		}
	}

	/**
	 * What a check looks at, for people.
	 *
	 * @param string $id The check's ID.
	 */
	private static function label( string $id ): string {
		$labels = array(
			'sequence_table'   => __( 'Invoice numbering table', 'performant-pdf-invoices' ),
			'documents_folder' => __( 'Folder for issued PDFs', 'performant-pdf-invoices' ),
			'folder_protected' => __( 'Folder protection', 'performant-pdf-invoices' ),
			'php_extensions'   => __( 'PHP extensions', 'performant-pdf-invoices' ),
			'records_intact'   => __( 'Invoice records', 'performant-pdf-invoices' ),
		);
		return $labels[ $id ] ?? $id;
	}

	/**
	 * One result.
	 *
	 * @param string $id     The check's ID.
	 * @param string $label  What is checked, for people.
	 * @param string $status pass, warn or fail.
	 * @param string $cause  What is wrong and what it stops; empty for a pass.
	 * @param string $fix    What to do; empty for a pass.
	 * @return array{id: string, label: string, status: string, cause: string, fix: string}
	 */
	private static function result( string $id, string $label, string $status = self::PASS, string $cause = '', string $fix = '' ): array {
		return array(
			'id'     => $id,
			'label'  => $label,
			'status' => $status,
			'cause'  => $cause,
			'fix'    => $fix,
		);
	}
}
