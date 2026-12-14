<?php
/**
 * Copy diagnostics: the plain-text block a store owner pastes into a support request (factory CORE C8, SPEC §7).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\PdfInvoices\Admin\StatusScreen;
use Performant\PdfInvoices\Diagnostics\DiagnosticsBlock;

/**
 * The shared block plus this plugin's sections: Settings, Documents, PDF engine, Template overrides and Problems.
 *
 * Built only when called; no hooks. It prints counts and states, never a shop detail, customer, order number or
 * path, and every value passes DiagnosticsBlock's sanitising. It reads the Dompdf version from a file and loads
 * no PDF code. A section that can't be read says so; text() never throws.
 */
final class Diagnostics {

	/**
	 * The order meta a failed PDF leaves (#23).
	 */
	public const FAILURE_META = '_perfpdf_failure';

	/**
	 * How many of the newest invoice records are checked against their hash: the Status tab's page.
	 */
	private const CHECKED = 20;

	private const UNAVAILABLE = 'unavailable';

	/**
	 * Problems found while building the sections, one line each.
	 *
	 * @var string[]
	 */
	private array $problems = array();

	/**
	 * The whole block.
	 */
	public static function text(): string {
		return ( new self() )->build();
	}

	/**
	 * Build the block, section by section.
	 */
	private function build(): string {
		$block    = new DiagnosticsBlock( 'Performant PDF Invoices', PERFPDF_VERSION );
		$sections = array(
			__( 'Settings', 'performant-pdf-invoices' )   => array( $this, 'settings' ),
			__( 'Documents', 'performant-pdf-invoices' )  => array( $this, 'documents' ),
			__( 'PDF engine', 'performant-pdf-invoices' ) => array( $this, 'engine' ),
			__( 'Template overrides', 'performant-pdf-invoices' ) => array( $this, 'templates' ),
		);
		foreach ( $sections as $title => $build ) {
			try {
				$lines = $build();
			} catch ( \Throwable $e ) {
				$lines = array( self::UNAVAILABLE );
			}
			$block->add_section( $title, $lines );
		}
		$block->add_section( __( 'Problems', 'performant-pdf-invoices' ), $this->problems ? $this->problems : array( __( 'None', 'performant-pdf-invoices' ) ) );

		return $block->text();
	}

	/**
	 * The settings, with the shop details only as set or not set: they can identify a person.
	 *
	 * @return array<string, string|int|bool>
	 */
	private function settings(): array {
		$s   = Settings::get();
		$set = static fn( $value ): string => ( '' !== trim( (string) $value ) && '0' !== (string) $value ) ? 'set' : 'not set';

		return array(
			__( 'Invoice statuses', 'performant-pdf-invoices' ) => self::listed( $s['invoice_statuses'] ),
			__( 'Packing-slip statuses', 'performant-pdf-invoices' ) => self::listed( $s['packing_slip_statuses'] ),
			__( 'Prefix', 'performant-pdf-invoices' )    => self::listed( $s['prefix'] ),
			__( 'Suffix', 'performant-pdf-invoices' )    => self::listed( $s['suffix'] ),
			__( 'Padding', 'performant-pdf-invoices' )   => (int) $s['padding'],
			__( 'Yearly reset', 'performant-pdf-invoices' ) => (bool) $s['yearly_reset'],
			__( 'Starting number', 'performant-pdf-invoices' ) => (int) $s['start_number'],
			__( 'Storage', 'performant-pdf-invoices' )   => (string) $s['storage'],
			__( 'Shop name', 'performant-pdf-invoices' ) => $set( $s['shop_name'] ),
			__( 'Tax ID', 'performant-pdf-invoices' )    => $set( $s['tax_id'] ),
			__( 'Logo', 'performant-pdf-invoices' )      => $set( $s['logo'] ),
		);
	}

	/**
	 * The sequences, the documents folder and the order counts.
	 *
	 * @return array<string, string|int>
	 */
	private function documents(): array {
		$lines = array( __( 'Sequence table', 'performant-pdf-invoices' ) => 'missing' );
		try {
			$sequences = Sequence::all();
			$lines     = array( __( 'Sequence table', 'performant-pdf-invoices' ) => 'present' );
			foreach ( $sequences as $name => $last ) {
				/* translators: %s: a sequence name, such as invoice or invoice:2026. */
				$lines[ sprintf( __( 'Next number, %s', 'performant-pdf-invoices' ), $name ) ] = $last + 1;
			}
			if ( ! $sequences ) {
				$lines[ __( 'Sequences', 'performant-pdf-invoices' ) ] = 'none yet';
			}
		} catch ( SequenceUnavailable $e ) {
			/* translators: %s: the database table's name. */
			$this->problems[] = sprintf( __( 'Sequence table %s is missing: no invoice can be numbered, so none is issued.', 'performant-pdf-invoices' ), Sequence::table() );
		}

		$lines[ __( 'Documents folder', 'performant-pdf-invoices' ) ]         = $this->folder();
		$lines[ __( 'Orders with an invoice', 'performant-pdf-invoices' ) ]   = $this->invoices();
		$lines[ __( 'Orders with a failed PDF', 'performant-pdf-invoices' ) ] = $this->failures();
		return $lines;
	}

	/**
	 * The documents folder in uploads: present and writable, present, or missing (it is made with the first kept PDF).
	 */
	private function folder(): string {
		$dir = Storage::base_dir();
		if ( ! is_dir( $dir ) ) {
			if ( 'files' === Settings::get()['storage'] && ! wp_is_writable( dirname( $dir ) ) ) {
				$this->problems[] = __( 'The documents folder is missing and the uploads folder is not writable: PDFs are printed each time instead of kept.', 'performant-pdf-invoices' );
			}
			return 'missing';
		}
		if ( wp_is_writable( $dir ) ) {
			return 'present, writable';
		}
		if ( 'files' === Settings::get()['storage'] ) {
			$this->problems[] = __( 'The documents folder is not writable: PDFs are printed each time instead of kept.', 'performant-pdf-invoices' );
		}
		return 'present';
	}

	/**
	 * How many orders have an invoice record; the newest are checked against their hash on the way.
	 *
	 * @return int|string
	 */
	private function invoices() {
		$result = $this->orders( Documents::META, self::CHECKED );
		if ( null === $result ) {
			return self::UNAVAILABLE;
		}
		$changed = 0;
		foreach ( $result->orders as $order ) {
			$record   = Documents::get( $order );
			$changed += ( null !== $record && ! StatusScreen::intact( $record ) ) ? 1 : 0;
		}
		if ( $changed > 0 ) {
			$this->problems[] = sprintf(
				/* translators: 1: how many records, 2: how many were checked. */
				__( '%1$d of the newest %2$d invoice records changed outside the plugin: their PDFs are refused.', 'performant-pdf-invoices' ),
				$changed,
				count( $result->orders )
			);
		}
		return (int) $result->total;
	}

	/**
	 * How many orders have a failed PDF.
	 *
	 * @return int|string
	 */
	private function failures() {
		$result = $this->orders( self::FAILURE_META, 1 );
		if ( null === $result ) {
			return self::UNAVAILABLE;
		}
		if ( $result->total > 0 ) {
			/* translators: %d: how many orders. */
			$this->problems[] = sprintf( _n( '%d order has a failed PDF.', '%d orders have a failed PDF.', (int) $result->total, 'performant-pdf-invoices' ), (int) $result->total );
		}
		return (int) $result->total;
	}

	/**
	 * One paginated order query for the orders that have a meta key, newest first; null without WooCommerce.
	 * HPOS reads the condition from meta_query only; the posts store takes meta_key and meta_compare.
	 *
	 * @param string $key   The meta key.
	 * @param int    $limit How many orders to load with the count.
	 * @return object{orders: array<\WC_Order>, total: int, max_num_pages: int}|null
	 */
	private function orders( string $key, int $limit ): ?object {
		if ( ! function_exists( 'wc_get_orders' ) || ! class_exists( OrderUtil::class ) ) {
			return null;
		}
		$args = array(
			'type'     => 'shop_order',
			'limit'    => $limit,
			'paginate' => true,
			'orderby'  => 'date',
			'order'    => 'DESC',
		);
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one count, built on request only.
			$args['meta_query'] = array(
				array(
					'key'     => $key,
					'compare' => 'EXISTS',
				),
			);
		} else {
			$args['meta_key']     = $key; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- as above.
			$args['meta_compare'] = 'EXISTS';
		}
		return wc_get_orders( $args );
	}

	/**
	 * The bundled Dompdf's version, read from its VERSION file so the library is not loaded, and what it needs from PHP.
	 *
	 * @return array<string, string|bool>
	 */
	private function engine(): array {
		$file    = PERFPDF_DIR . '/vendor-prefixed/dompdf/dompdf/VERSION';
		$version = is_readable( $file ) ? trim( (string) file_get_contents( $file ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.

		return array(
			'Dompdf'   => '' === $version ? 'missing' : $version,
			__( 'PHP memory limit', 'performant-pdf-invoices' ) => (string) ini_get( 'memory_limit' ),
			'mbstring' => extension_loaded( 'mbstring' ),
			'gd'       => extension_loaded( 'gd' ),
		);
	}

	/**
	 * Where each document's template comes from, and its version. The theme's file is named relative to the theme
	 * folder; `@` is left out so the block holds none.
	 *
	 * @return array<string, string>
	 */
	private function templates(): array {
		$lines = array();
		foreach ( array( 'invoice', 'packing-slip' ) as $type ) {
			$relative = 'woocommerce/pdf/' . $type . '.php';
			$theme    = locate_template( $relative );
			$path     = '' === $theme ? PERFPDF_DIR . '/templates/' . $type . '.php' : $theme;
			$source   = '' === $theme ? 'plugin' : 'theme, ' . $relative;

			$lines[ $type ] = sprintf( '%s, version %d', $source, Template::version( $path ) );
		}
		return $lines;
	}

	/**
	 * A setting's value for the block: a list joined with commas, or `none` when empty.
	 *
	 * @param mixed $value A string or a list of strings.
	 */
	private static function listed( $value ): string {
		$text = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
		return '' === $text ? 'none' : $text;
	}
}
