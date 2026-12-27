<?php
/**
 * Copy diagnostics: the plain-text block a store owner pastes into a support request (factory CORE C8, SPEC §7).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\PdfInvoices\Diagnostics\DiagnosticsBlock;

/**
 * The shared block plus this plugin's sections: Settings, Documents, PDF engine, Template overrides and Problems
 * (the causes of the checks that did not pass, from Checks, so the block and the Status tab say the same).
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

	private const UNAVAILABLE = 'unavailable';

	/**
	 * How many sections this plugin adds after the shared ones (the last ones in the block).
	 */
	private const OWN_SECTIONS = 5;

	/**
	 * The whole block.
	 */
	public static function text(): string {
		return ( new self() )->build();
	}

	/**
	 * This plugin's sections as the block prints them, already sanitised: each a title and its lines, a line being
	 * `[ label, value ]`, or `[ null, line ]` for a plain line (Problems, or a section that can't be read).
	 * Site Health → Info shows these, so its values are the block's.
	 *
	 * @return array<int, array{title: string, lines: array<int, array{0: string|null, 1: string}>}>
	 */
	public static function sections(): array {
		$sections = array();
		$parts    = preg_split( '/^-- (.+) --$/m', self::text(), -1, PREG_SPLIT_DELIM_CAPTURE );
		$parts    = is_array( $parts ) ? $parts : array();
		$count    = count( $parts );
		for ( $i = 1; $i + 1 < $count; $i += 2 ) {
			$sections[] = array(
				'title' => $parts[ $i ],
				'lines' => self::lines( $parts[ $i + 1 ], __( 'Problems', 'performant-pdf-invoices' ) === $parts[ $i ] ),
			);
		}
		return array_slice( $sections, -self::OWN_SECTIONS );
	}

	/**
	 * One section's printed lines, split into label and value at the first `: `.
	 *
	 * @param string $text  The section's text, up to the next heading or the end line.
	 * @param bool   $plain Whether every line is a plain line (Problems: a cause may hold `: `).
	 * @return array<int, array{0: string|null, 1: string}>
	 */
	private static function lines( string $text, bool $plain ): array {
		$lines = array();
		foreach ( explode( "\n", $text ) as $line ) {
			if ( '' === $line || str_starts_with( $line, '=== ' ) ) {
				continue;
			}
			$pair    = $plain ? array() : explode( ': ', $line, 2 );
			$lines[] = 2 === count( $pair ) ? array( $pair[0], $pair[1] ) : array( null, $line );
		}
		return $lines;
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
		$block->add_section( __( 'Problems', 'performant-pdf-invoices' ), $this->problems() );

		return $block->text();
	}

	/**
	 * The cause of each check that did not pass, or `None`.
	 *
	 * @return string[]
	 */
	private function problems(): array {
		$causes = array_column( Checks::problems(), 'cause' );
		return $causes ? $causes : array( __( 'None', 'performant-pdf-invoices' ) );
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
			__( 'Paper', 'performant-pdf-invoices' )     => 'auto' === $s['paper'] ? 'auto (' . Storage::automatic_paper() . ')' : (string) $s['paper'],
			__( 'Background PDFs', 'performant-pdf-invoices' ) => $s['background_invoices'] ? 'on' : 'off',
			__( 'E-invoice attachment', 'performant-pdf-invoices' ) => $s['attach_einvoice'] ? 'on' : 'off',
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
			// Checks puts the cause under Problems.
			$lines = array( __( 'Sequence table', 'performant-pdf-invoices' ) => 'missing' );
		}

		$lines[ __( 'Documents folder', 'performant-pdf-invoices' ) ]         = $this->folder();
		$lines[ __( 'Orders with an invoice', 'performant-pdf-invoices' ) ]   = $this->invoices();
		$lines[ __( 'Orders with a failed PDF', 'performant-pdf-invoices' ) ] = $this->failures();
		$median = PrintTimes::median();
		$lines[ __( 'Recent print median', 'performant-pdf-invoices' ) ] = null === $median ? 'no prints yet' : $median . ' ms';
		return $lines;
	}

	/**
	 * The documents folder in uploads: present and writable, present, or missing (it is made with the first kept PDF).
	 */
	private function folder(): string {
		$dir = Storage::base_dir();
		if ( ! is_dir( $dir ) ) {
			return 'missing';
		}
		return wp_is_writable( $dir ) ? 'present, writable' : 'present';
	}

	/**
	 * How many orders have an invoice record.
	 *
	 * @return int|string
	 */
	private function invoices() {
		$result = $this->orders( Documents::META, 1 );
		return null === $result ? self::UNAVAILABLE : (int) $result->total;
	}

	/**
	 * How many orders have a failed PDF.
	 *
	 * @return int|string
	 */
	private function failures() {
		$result = $this->orders( self::FAILURE_META, 1 );
		return null === $result ? self::UNAVAILABLE : (int) $result->total;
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
