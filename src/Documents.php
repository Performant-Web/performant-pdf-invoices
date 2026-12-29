<?php
/**
 * Issuing an invoice: the number, date and snapshot, fixed once (SPEC §5.1, §5.5, F2, F7).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Gives an order its invoice record exactly once, and reads it back.
 *
 * The record is one order meta, written through the order's CRUD methods (HPOS on or off). It holds the
 * snapshot in both storage modes, so a PDF is only ever printed from it, never from live order data.
 * Nothing here edits or deletes a record: an issued invoice is never changed.
 */
final class Documents {

	public const META = '_perfpdf_invoice';

	/**
	 * Seconds to wait for another request that is issuing the same order.
	 */
	private const LOCK_TIMEOUT = 5;

	/**
	 * Bytes of serialised record above which the snapshot is stored compressed. HPOS keeps order meta in a
	 * TEXT column (65,535 bytes), and a record over that is not saved: a few hundred lines are enough.
	 */
	private const PACK_ABOVE = 40000;

	/**
	 * The order's invoice record, or null when it has none.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string, mixed>|null Keys number, formatted, date, status, data, hash.
	 */
	public static function get( \WC_Order $order ): ?array {
		$record = $order->get_meta( self::META, true, 'edit' );
		if ( is_array( $record ) && isset( $record['packed'] ) ) {
			$record = self::unpack( $record );
		}
		return is_array( $record ) && isset( $record['number'], $record['data'] ) ? $record : null;
	}

	/**
	 * Issue the order's invoice: take a number, fix the date and store the snapshot. An order that has a
	 * record keeps it; this returns it and changes nothing.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string, mixed>|\WP_Error The record, or why there is none (no number was taken).
	 */
	public static function issue( \WC_Order $order ) {
		$record = self::get( $order );
		if ( null !== $record ) {
			return $record;
		}

		$issued   = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$settings = Settings::get();
		try {
			// Built before the lock and the transaction: it reads only the order and the settings.
			$data = DocumentData::from_order( $order, DocumentData::INVOICE, Settings::shop() );
		} catch ( \Throwable $e ) {
			return self::failure( $e );
		}

		$lock = 'perfpdf_issue_' . get_current_blog_id() . '_' . $order->get_id();
		if ( ! self::lock( $lock ) ) {
			return new \WP_Error( 'perfpdf_busy', __( 'another request is issuing this invoice. Try again in a moment.', 'performant-pdf-invoices' ) );
		}
		try {
			$result = self::issue_locked( $order, $data, $issued, $settings );
			if ( is_wp_error( $result ) && 'perfpdf_no_number' === $result->get_error_code() ) {
				// Last resort, after the rollback: a site of a network can lack its table (a large network,
				// or a site from before activation). Only after the failure, so a normal request runs no
				// extra query. install(), not maybe_install(): the version option may outlive a dropped table.
				Sequence::install();
				$result = self::issue_locked( $order, $data, $issued, $settings );
			}
			return $result;
		} finally {
			self::unlock( $lock );
		}
	}

	/**
	 * The transaction: read the record again, else take a number and save the record. Any failure rolls
	 * back, which gives the number back to the sequence.
	 *
	 * @param \WC_Order            $order    The order.
	 * @param array<string, mixed> $data     The snapshot.
	 * @param \DateTimeImmutable   $issued   The issue date.
	 * @param array<string, mixed> $settings The settings.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function issue_locked( \WC_Order $order, array $data, \DateTimeImmutable $issued, array $settings ) {
		try {
			self::query( 'START TRANSACTION' );
			// Another request may have issued it while we waited for the lock: trust the database, not our copy.
			$order->read_meta_data( true );
			$record = self::get( $order );
			if ( null === $record ) {
				$record = self::record( $data, $issued, $settings );
				$order->update_meta_data( self::META, self::pack( $record ) );
				$order->save();
				self::check_saved( $order, $record );
			}
			self::query( 'COMMIT' );
			return $record;
		} catch ( \Throwable $e ) {
			self::query_quietly( 'ROLLBACK' );
			self::forget( $order );
			return self::failure( $e );
		}
	}

	/**
	 * Take the number and fill the record.
	 *
	 * @param array<string, mixed> $data     The snapshot.
	 * @param \DateTimeImmutable   $issued   The issue date.
	 * @param array<string, mixed> $settings The settings.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the snapshot can't be encoded; SequenceUnavailable when no number can be taken.
	 */
	private static function record( array $data, \DateTimeImmutable $issued, array $settings ): array {
		$name = NumberFormat::sequence_name( DocumentData::INVOICE, $issued, $settings );
		Sequence::raise_to( $name, (int) $settings['start_number'] - 1 );
		$number    = Sequence::next( $name );
		$formatted = NumberFormat::format( $number, $issued, $settings );
		$date      = $issued->format( DATE_ATOM );

		$data['document']['number'] = $formatted;
		$data['document']['date']   = $date;
		$json                       = wp_json_encode( $data );
		if ( false === $json ) {
			throw new \RuntimeException( 'The invoice data could not be encoded.' );
		}

		return array(
			'number'    => $number,
			'formatted' => $formatted,
			'date'      => $date,
			'status'    => 'issued',
			'data'      => $data,
			'hash'      => hash( 'sha256', $json ),
		);
	}

	/**
	 * The record as it is stored: a snapshot that would not fit a TEXT column is kept compressed in `packed`
	 * (what `data` holds, serialised and deflated), everything else as is. `hash` is of the snapshot, so it
	 * does not change. Without zlib the record is stored as is.
	 *
	 * @param array<string, mixed> $record The record.
	 * @return array<string, mixed>
	 */
	private static function pack( array $record ): array {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- our own data, read back by unpack().
		if ( strlen( serialize( $record ) ) <= self::PACK_ABOVE || ! function_exists( 'gzcompress' ) ) {
			return $record;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- our own data, read back by unpack().
		$packed = gzcompress( serialize( $record['data'] ) );
		if ( false === $packed ) {
			return $record;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a binary-safe column value, not obfuscation.
		return self::replace_key( $record, 'data', 'packed', base64_encode( $packed ) );
	}

	/**
	 * The record with its snapshot back in `data`. A snapshot that can't be read (no zlib on this server now)
	 * comes back empty: the record still counts as issued, and its hash no longer matches, so no PDF is made
	 * from it and no second number is taken.
	 *
	 * @param array<string, mixed> $record The stored record, with `packed`.
	 * @return array<string, mixed>
	 */
	private static function unpack( array $record ): array {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reading back what pack() wrote.
		$raw  = base64_decode( (string) $record['packed'], true );
		$data = false !== $raw && function_exists( 'gzuncompress' ) ? @gzuncompress( $raw ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a damaged value is handled below.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- our own data; no classes.
		$data = false === $data ? false : unserialize( $data, array( 'allowed_classes' => false ) );
		return self::replace_key( $record, 'packed', 'data', is_array( $data ) ? $data : array() );
	}

	/**
	 * The record with one key swapped for another in the same place: records are compared as arrays, order included.
	 *
	 * @param array<string, mixed> $record The record.
	 * @param string               $from   The key to replace.
	 * @param string               $to     The new key.
	 * @param mixed                $value  Its value.
	 * @return array<string, mixed>
	 */
	private static function replace_key( array $record, string $from, string $to, $value ): array {
		$out = array();
		foreach ( $record as $key => $kept ) {
			$out[ $from === $key ? $to : $key ] = $from === $key ? $value : $kept;
		}
		return $out;
	}

	/**
	 * Read the meta back inside the transaction, so a save that failed quietly is not committed.
	 *
	 * @param \WC_Order            $order  The order.
	 * @param array<string, mixed> $record The record just saved.
	 * @throws \RuntimeException When the database doesn't hold it.
	 */
	private static function check_saved( \WC_Order $order, array $record ): void {
		// WooCommerce's save() logs an exception instead of throwing it; 11.2.2+ keeps it for us.
		$error = method_exists( $order, 'get_last_save_error' ) ? $order->get_last_save_error() : null;
		$order->read_meta_data( true );
		if ( self::get( $order ) !== $record ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output.
			throw new \RuntimeException( $error instanceof \Throwable ? $error->getMessage() : 'The order was not saved.' );
		}
	}

	/**
	 * After a rollback, drop what the cache and the order object hold, so neither shows a record.
	 *
	 * @param \WC_Order $order The order.
	 */
	private static function forget( \WC_Order $order ): void {
		if ( class_exists( \Automattic\WooCommerce\Caches\OrderCache::class ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order->get_id() );
		}
		try {
			$order->read_meta_data( true );
		} catch ( \Throwable $e ) {
			// The rollback already holds; the object is only stale.
			unset( $e );
		}
	}

	/**
	 * The error for a failure, with its cause.
	 *
	 * @param \Throwable $e What went wrong.
	 */
	private static function failure( \Throwable $e ): \WP_Error {
		if ( $e instanceof SequenceUnavailable ) {
			/* translators: %s: the database's message. */
			$message = sprintf( __( 'no invoice number could be taken (%s).', 'performant-pdf-invoices' ), $e->getMessage() );
			return new \WP_Error( 'perfpdf_no_number', $message );
		}
		/* translators: %s: what went wrong. */
		return new \WP_Error( 'perfpdf_not_saved', sprintf( __( 'the invoice could not be saved (%s).', 'performant-pdf-invoices' ), $e->getMessage() ) );
	}

	/**
	 * Take the per-order lock, waiting up to LOCK_TIMEOUT seconds.
	 *
	 * @param string $name Lock name.
	 */
	private static function lock( string $name ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, not data.
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, self::LOCK_TIMEOUT ) );
	}

	/**
	 * Release the per-order lock.
	 *
	 * @param string $name Lock name.
	 */
	private static function unlock( string $name ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, not data.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
	}

	/**
	 * Run a transaction statement.
	 *
	 * @param string $sql START TRANSACTION or COMMIT.
	 * @throws \RuntimeException When it fails.
	 */
	private static function query( string $sql ): void {
		global $wpdb;
		if ( false === self::query_quietly( $sql ) ) {
			throw new \RuntimeException( $wpdb->last_error ? $wpdb->last_error : $sql ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output.
		}
	}

	/**
	 * Run a transaction statement without printing the database error.
	 *
	 * @param string $sql The statement.
	 * @return int|bool The query's result.
	 */
	private static function query_quietly( string $sql ) {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$result   = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- a constant statement.
		$wpdb->suppress_errors( $suppress );
		return $result;
	}
}
