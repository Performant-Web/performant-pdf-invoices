<?php
/**
 * The issued invoice's PDF, kept as a file or printed from its snapshot (SPEC F7, decision 5, §7, §10).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Gives the bytes of an order's issued invoice. Every PDF is printed from the record's snapshot, never from the live
 * order, and only after the snapshot is checked against the record's hash. With the `files` setting the first PDF
 * is kept in uploads under an unguessable name and served from then on; it is never overwritten or deleted here
 * (Must never 1). With `snapshot` nothing is written and the PDF is printed every time.
 */
final class Storage {

	/**
	 * The folder in uploads, and the log source.
	 */
	public const DIR = 'performant-pdf-invoices';

	/**
	 * Order meta set once the Factur-X data could not be embedded, so a reprint adds no second note.
	 */
	public const FACTURX_FAILED = '_perfpdf_facturx_failed';

	/**
	 * Base countries that print on Letter; every other country prints on A4 (decided by Mike on #21).
	 */
	private const LETTER_COUNTRIES = array( 'US', 'CA', 'MX', 'PH' );

	/**
	 * How long the last print took, in milliseconds, until take_print_ms() reads it.
	 *
	 * @var int|null
	 */
	private static ?int $last_print_ms = null;

	/**
	 * The PDF of the order's invoice.
	 *
	 * @param \WC_Order $order The order.
	 * @return string|\WP_Error The PDF's bytes, or why there are none.
	 */
	public static function invoice_pdf( \WC_Order $order ) {
		$record = Documents::get( $order );
		if ( null === $record ) {
			return new \WP_Error( 'perfpdf_no_invoice', __( 'this order has no invoice yet.', 'performant-pdf-invoices' ) );
		}
		if ( ! self::intact( $record ) ) {
			return new \WP_Error( 'perfpdf_record_changed', __( 'the invoice record no longer matches its hash, so no PDF was made from it.', 'performant-pdf-invoices' ) );
		}

		if ( 'snapshot' === Settings::get()['storage'] ) {
			return self::print( $order, $record['data'] );
		}
		return self::from_file( $order, $record );
	}

	/**
	 * Make sure the order's issued invoice is kept as a file, whatever the storage setting, so it outlives its
	 * order (#66). A kept file is left as it is; otherwise the PDF is printed once from the snapshot and kept
	 * where `files` mode keeps it.
	 *
	 * @param \WC_Order $order The order.
	 * @return string|\WP_Error The kept file's path, or why it could not be kept.
	 */
	public static function keep_invoice( \WC_Order $order ) {
		$record = Documents::get( $order );
		if ( null === $record ) {
			return new \WP_Error( 'perfpdf_no_invoice', __( 'this order has no invoice yet.', 'performant-pdf-invoices' ) );
		}
		if ( ! self::intact( $record ) ) {
			return new \WP_Error( 'perfpdf_record_changed', __( 'the invoice record no longer matches its hash, so no PDF was made from it.', 'performant-pdf-invoices' ) );
		}

		$file = self::invoice_file( $order, $record );
		if ( is_file( $file ) ) {
			return $file;
		}
		$pdf = self::print( $order, $record['data'] );
		if ( is_wp_error( $pdf ) ) {
			return $pdf;
		}
		$cause = self::keep( $file, $pdf );
		return null === $cause ? $file : new \WP_Error( 'perfpdf_not_kept', $cause );
	}

	/**
	 * The paper a document prints on: the Paper size setting, or with `auto` the store's country (see
	 * automatic_paper()), through perfpdf_paper_size. A print property, not part of the snapshot.
	 *
	 * @param array<string, mixed> $data The document data.
	 * @return string A4 or letter.
	 */
	public static function paper( array $data ): string {
		$chosen = Settings::get()['paper'];
		$paper  = in_array( $chosen, array( 'A4', 'letter' ), true ) ? (string) $chosen : self::automatic_paper();

		/**
		 * Filters the paper a document is printed on.
		 *
		 * @param string               $paper A4 or letter.
		 * @param array<string, mixed> $data  The document data.
		 */
		return (string) apply_filters( 'perfpdf_paper_size', $paper, $data );
	}

	/**
	 * The paper `auto` resolves to: Letter in the US, Canada, Mexico and the Philippines, A4 elsewhere.
	 *
	 * @return string A4 or letter.
	 */
	public static function automatic_paper(): string {
		return in_array( WC()->countries->get_base_country(), self::LETTER_COUNTRIES, true ) ? 'letter' : 'A4';
	}

	/**
	 * Where the invoice's file is kept: uploads/performant-pdf-invoices/<year of issue>/<HMAC of the record>.pdf.
	 * The same record always gives the same name; without the site's salt nobody can work it out.
	 *
	 * @param \WC_Order            $order  The order.
	 * @param array<string, mixed> $record The invoice record (Documents::get()).
	 */
	public static function invoice_file( \WC_Order $order, array $record ): string {
		$date = (string) ( $record['data']['document']['date'] ?? $record['date'] );
		$year = preg_match( '/^(\d{4})-/', $date, $m ) ? $m[1] : gmdate( 'Y' );
		$name = hash_hmac( 'sha256', get_current_blog_id() . ':' . $order->get_id() . ':invoice:' . $record['hash'], wp_salt( 'auth' ) );

		return self::base_dir() . '/' . $year . '/' . $name . '.pdf';
	}

	/**
	 * The folder every kept PDF is in.
	 */
	public static function base_dir(): string {
		return wp_upload_dir( null, false )['basedir'] . '/' . self::DIR;
	}

	/**
	 * Whether the snapshot is still the one the hash was taken of. PackingSlips checks its records with it too.
	 *
	 * @param array<string, mixed> $record An invoice or packing slip record.
	 */
	public static function intact( array $record ): bool {
		$json = is_array( $record['data'] ) ? wp_json_encode( $record['data'] ) : false;

		return false !== $json && is_string( $record['hash'] ?? null ) && hash_equals( $record['hash'], hash( 'sha256', $json ) );
	}

	/**
	 * The kept file's bytes; the first time, print it and keep it.
	 *
	 * @param \WC_Order            $order  The order.
	 * @param array<string, mixed> $record The invoice record.
	 * @return string|\WP_Error
	 */
	private static function from_file( \WC_Order $order, array $record ) {
		$file = self::invoice_file( $order, $record );
		if ( is_file( $file ) ) {
			$pdf = self::read( $file );
			if ( null !== $pdf ) {
				return $pdf;
			}
			// The file is there but can't be read: serve a fresh print and leave the file alone.
			self::log( $order, 'the file ' . $file . ' could not be read.' );
			return self::print( $order, $record['data'] );
		}

		$pdf = self::print( $order, $record['data'] );
		if ( is_wp_error( $pdf ) ) {
			return $pdf;
		}

		$cause = self::keep( $file, $pdf );
		if ( null !== $cause ) {
			self::log( $order, $cause );
			return $pdf;
		}
		// Another request may have kept its own print first; serve the kept one, so every download is the same file.
		$kept = self::read( $file );
		return null === $kept ? $pdf : $kept;
	}

	/**
	 * Print a document from its snapshot, without keeping it. PackingSlips prints with it too.
	 *
	 * @param \WC_Order            $order The order, for the log.
	 * @param array<string, mixed> $data  The snapshot.
	 * @return string|\WP_Error
	 */
	public static function print( \WC_Order $order, array $data ) {
		$start = hrtime( true );
		try {
			return Pdf::render( Template::html( $data ), self::paper( $data ), (int) ( $data['order']['id'] ?? 0 ), self::facturx( $order, $data ) );
		} catch ( PdfFailed $e ) {
			self::log( $order, $e->getMessage(), 'Could not print the PDF for order %d: %s' );
			/* translators: %s: the PDF engine's message. */
			return new \WP_Error( 'perfpdf_print_failed', sprintf( __( 'the PDF could not be printed (%s).', 'performant-pdf-invoices' ), $e->getMessage() ) );
		} finally {
			self::$last_print_ms = (int) round( ( hrtime( true ) - $start ) / 1e6 );
		}
	}

	/**
	 * The CII XML to embed, or '' when the document is not a Factur-X invoice or its XML can't be made (F12). A failure
	 * never stops the print (Must never 2): the PDF is plain, and the log and one order note say why.
	 *
	 * @param \WC_Order            $order The order.
	 * @param array<string, mixed> $data  The snapshot.
	 */
	private static function facturx( \WC_Order $order, array $data ): string {
		if ( ! isset( $data['document']['facturx'] ) ) {
			return '';
		}
		try {
			$xml      = Einvoice\CiiInvoice::xml(
				array(
					'formatted' => (string) ( $data['document']['number'] ?? '' ),
					'data'      => $data,
				)
			);
			$problems = Einvoice\CiiRules::check( $xml );
			if ( array() === $problems ) {
				return $xml;
			}
			$cause = implode( '; ', $problems );
		} catch ( \Throwable $e ) {
			$cause = $e->getMessage();
		}
		self::log( $order, $cause, 'Order %d: Factur-X data not embedded: %s' );
		if ( '' === (string) $order->get_meta( self::FACTURX_FAILED ) ) {
			$order->update_meta_data( self::FACTURX_FAILED, '1' );
			/* translators: 1: invoice number, 2: the cause. */
			$order->add_order_note( sprintf( __( 'Factur-X data not embedded in invoice %1$s: %2$s', 'performant-pdf-invoices' ), (string) ( $data['document']['number'] ?? '' ), rtrim( $cause, '.' ) ) );
			$order->save();
		}
		return '';
	}

	/**
	 * How long the last print took, in milliseconds, or null when nothing was printed since the last call: reading a
	 * kept file is not a print, so Automation records only real print times (PrintTimes).
	 */
	public static function take_print_ms(): ?int {
		$ms                  = self::$last_print_ms;
		self::$last_print_ms = null;
		return $ms;
	}

	/**
	 * Write the PDF to a temporary name beside the file, then move it into place, so a half-written file is never
	 * served. An existing file is never replaced.
	 *
	 * @param string $file The kept file's path.
	 * @param string $pdf  The PDF's bytes.
	 * @return string|null Why it could not be kept, or null when it is.
	 */
	private static function keep( string $file, string $pdf ): ?string {
		$dir = dirname( $file );
		if ( ! wp_mkdir_p( $dir ) || ! is_dir( $dir ) ) {
			return 'the folder ' . $dir . ' could not be created.';
		}
		self::protect( $dir );
		error_clear_last();

		$tmp = $dir . '/.' . wp_generate_password( 12, false ) . '.tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- a local file; the failure is logged, not shown.
		if ( strlen( $pdf ) !== @file_put_contents( $tmp, $pdf ) ) {
			wp_delete_file( $tmp );
			return self::last_error( 'the file could not be written in ' . $dir . '.' );
		}

		// link() refuses an existing target, so two requests printing at once never replace each other's file.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a filesystem without hard links falls back below.
		$placed = @link( $tmp, $file ) || is_file( $file ) || self::move( $tmp, $file );
		$cause  = $placed ? null : self::last_error( 'the file could not be moved into place.' );
		wp_delete_file( $tmp );

		return $cause;
	}

	/**
	 * Rename the temporary file into place, for filesystems without hard links.
	 *
	 * @param string $tmp  The temporary file.
	 * @param string $file The kept file's path.
	 */
	private static function move( string $tmp, string $file ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- an atomic move in one folder; the failure is logged.
		return @rename( $tmp, $file );
	}

	/**
	 * No public listing (SPEC §10): an empty index.php in each folder, and on Apache a .htaccess that denies every
	 * request. On nginx the hashed name is the protection.
	 *
	 * @param string $dir The year folder.
	 */
	private static function protect( string $dir ): void {
		$base  = self::base_dir();
		$files = array(
			$base . '/index.php' => "<?php\n// Silence is golden.\n",
			$dir . '/index.php'  => "<?php\n// Silence is golden.\n",
			$base . '/.htaccess' => "# Performant PDF Invoices: the PDFs are served by the plugin, never directly.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
		);
		foreach ( $files as $path => $contents ) {
			if ( ! file_exists( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- a local file; the PDF itself is still kept or logged.
				@file_put_contents( $path, $contents );
			}
		}
	}

	/**
	 * A file's bytes, or null when it can't be read.
	 *
	 * @param string $file The path.
	 */
	private static function read( string $file ): ?string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- a local file; the failure is handled.
		$bytes = @file_get_contents( $file );
		return is_string( $bytes ) && str_starts_with( $bytes, '%PDF-' ) ? $bytes : null;
	}

	/**
	 * PHP's last error message, or a fallback.
	 *
	 * @param string $fallback What to say when PHP said nothing.
	 */
	private static function last_error( string $fallback ): string {
		$error = error_get_last();
		return is_array( $error ) ? $error['message'] : $fallback;
	}

	/**
	 * Log a failure to WooCommerce's log.
	 *
	 * @param \WC_Order $order  The order.
	 * @param string    $cause  What went wrong.
	 * @param string    $format The message, with the order ID and the cause.
	 */
	private static function log( \WC_Order $order, string $cause, string $format = 'Could not save the PDF for order %d: %s' ): void {
		wc_get_logger()->error( sprintf( $format, $order->get_id(), $cause ), array( 'source' => self::DIR ) );
	}
}
