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
		$checks['einvoice_ready'] = array( self::class, 'einvoice_ready' );
		$checks['records_intact'] = array( self::class, 'records_intact' );
		foreach ( array( DocumentData::INVOICE, DocumentData::PACKING_SLIP ) as $type ) {
			$checks[ 'template_' . str_replace( '-', '_', $type ) ] = static fn(): array => self::template( $type );
		}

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
	 * The DOM extension the e-invoice XML needs (SPEC §12). A warning, not a failure: PDFs and the XML-free emails
	 * still work without it, and php_extensions already fails for dom.
	 *
	 * @param callable(string): bool|null $loaded Whether an extension is loaded; extension_loaded() by default.
	 * @return array{id: string, label: string, status: string, cause: string, fix: string}
	 */
	public static function einvoice_ready( ?callable $loaded = null ): array {
		$loaded = $loaded ?? 'extension_loaded';
		$label  = self::label( 'einvoice_ready' );
		if ( $loaded( 'dom' ) ) {
			return self::result( 'einvoice_ready', $label );
		}
		return self::result(
			'einvoice_ready',
			$label,
			self::WARN,
			__( 'The PHP dom extension is missing, and e-invoices (XML) need it.', 'performant-pdf-invoices' ),
			__( 'Ask your host to enable PHP’s dom extension.', 'performant-pdf-invoices' )
		);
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
	 * A theme's override declares the plugin's template version, or a newer one (Must never 3). The file is named
	 * relative to the theme folder, never as a full path.
	 *
	 * @param string $type invoice or packing-slip.
	 * @return array{id: string, label: string, status: string, cause: string, fix: string}
	 */
	private static function template( string $type ): array {
		// No document here: filter callbacks get the version and type only.
		$data = array(
			'version' => DocumentData::VERSION,
			'type'    => $type,
		);

		$id        = 'template_' . str_replace( '-', '_', $type );
		$plugin    = 'templates/' . $type . '.php';
		$path      = Template::path( $type, $data );
		$is_plugin = PERFPDF_DIR . '/' . $plugin === $path;
		$current   = Template::version( PERFPDF_DIR . '/' . $plugin );
		$version   = Template::version( $path );
		$file      = self::theme_relative( $path );
		$label     = self::label( $id ) . ': ' . self::template_source( $is_plugin, $file, $version );
		if ( $is_plugin || $version >= $current ) {
			return self::result( $id, $label );
		}
		if ( 0 === $version ) {
			/* translators: %s: a file, such as woocommerce/pdf/invoice.php. */
			$cause = sprintf( __( 'Your theme’s %s declares no @version, so the plugin can’t tell which variables it was written for.', 'performant-pdf-invoices' ), $file );
			/* translators: 1: the template version, 2: the plugin's template file, such as templates/invoice.php. */
			$fix = sprintf( __( 'Add @version %1$d to its header after checking it against the plugin’s %2$s.', 'performant-pdf-invoices' ), $current, $plugin );
			return self::result( $id, $label, self::WARN, $cause, $fix );
		}
		/* translators: 1: a file, such as woocommerce/pdf/invoice.php; 2: its template version; 3: the plugin's. */
		$cause = sprintf( __( 'Your theme’s %1$s was written for template version %2$d; the plugin now uses %3$d.', 'performant-pdf-invoices' ), $file, $version, $current );
		// Must never 3: a deprecated variable keeps working for two majors.
		/* translators: 1: the plugin's template file, such as templates/invoice.php; 2: a major version, such as 3. */
		$fix = sprintf( __( 'Compare it with the plugin’s %1$s; deprecated variables keep working until %2$d.0.', 'performant-pdf-invoices' ), $plugin, $current + 2 );
		return self::result( $id, $label, self::WARN, $cause, $fix );
	}

	/**
	 * Where a template comes from, for the check's label.
	 *
	 * @param bool   $is_plugin Whether it is the plugin's own file.
	 * @param string $file      The file relative to the theme folder.
	 * @param int    $version   Its @version, 0 for none.
	 */
	private static function template_source( bool $is_plugin, string $file, int $version ): string {
		if ( $is_plugin ) {
			/* translators: %d: the template version. */
			return sprintf( __( 'plugin, version %d', 'performant-pdf-invoices' ), $version );
		}
		return $version > 0
			/* translators: 1: a file, such as woocommerce/pdf/invoice.php; 2: the template version. */
			? sprintf( __( 'theme, %1$s, version %2$d', 'performant-pdf-invoices' ), $file, $version )
			/* translators: %s: a file, such as woocommerce/pdf/invoice.php. */
			: sprintf( __( 'theme, %s, no version', 'performant-pdf-invoices' ), $file );
	}

	/**
	 * A template file relative to the child or parent theme's folder; just its name when it is elsewhere.
	 *
	 * @param string $path Absolute path to the file.
	 */
	private static function theme_relative( string $path ): string {
		foreach ( array( get_stylesheet_directory(), get_template_directory() ) as $dir ) {
			$dir = trailingslashit( wp_normalize_path( $dir ) );
			if ( str_starts_with( wp_normalize_path( $path ), $dir ) ) {
				return substr( wp_normalize_path( $path ), strlen( $dir ) );
			}
		}
		return wp_basename( $path );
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
			'sequence_table'        => __( 'Invoice numbering table', 'performant-pdf-invoices' ),
			'documents_folder'      => __( 'Folder for issued PDFs', 'performant-pdf-invoices' ),
			'folder_protected'      => __( 'Folder protection', 'performant-pdf-invoices' ),
			'php_extensions'        => __( 'PHP extensions', 'performant-pdf-invoices' ),
			'einvoice_ready'        => __( 'E-invoices', 'performant-pdf-invoices' ),
			'records_intact'        => __( 'Invoice records', 'performant-pdf-invoices' ),
			'template_invoice'      => __( 'Invoice template', 'performant-pdf-invoices' ),
			'template_packing_slip' => __( 'Packing slip template', 'performant-pdf-invoices' ),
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
