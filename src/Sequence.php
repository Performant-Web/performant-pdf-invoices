<?php
/**
 * Gap-free number sequences (SPEC F2, §5.5, §7 Numbering).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * One row per sequence in {prefix}perfpdf_sequences; `n` is the last number taken.
 *
 * Every change is one atomic statement on the shared connection, so it takes part in the caller's
 * transaction: a rolled-back issue gives its number back, and parallel requests queue on the row lock.
 */
final class Sequence {

	/**
	 * Schema version; install() runs again when the stored option differs.
	 */
	public const DB_VERSION = '1';

	/**
	 * Option holding the installed schema version.
	 */
	public const VERSION_OPTION = 'perfpdf_db_version';

	/**
	 * Option holding the highest number each sequence issued, kept by uninstall (not autoloaded, per site). A
	 * reinstall raises the sequences to it, so a number of a deleted order is never issued again.
	 */
	public const HIGH_WATER_OPTION = 'perfpdf_high_water';

	/**
	 * The table name for the current site.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'perfpdf_sequences';
	}

	/**
	 * Create (or update) the table, then record the schema version. Runs on activation and from maybe_install().
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table = self::table();
		// InnoDB explicitly: row locks and rollback are what keep the numbers gap-free.
		dbDelta(
			"CREATE TABLE {$table} (
				name varchar(64) NOT NULL,
				n bigint(20) unsigned NOT NULL,
				PRIMARY KEY  (name)
			) ENGINE=InnoDB {$wpdb->get_charset_collate()};"
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a schema check, not cacheable.
		if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			update_option( self::VERSION_OPTION, self::DB_VERSION );
			self::raise_from_records();
			self::raise_from_high_water();
		}
	}

	/**
	 * Raise each sequence to the highest number uninstall kept for it. A deleted order's invoice leaves no record
	 * behind, so only this option knows that its number was taken. raise_to() never lowers, so the larger value wins.
	 *
	 * @throws SequenceUnavailable When the table is missing.
	 */
	private static function raise_from_high_water(): void {
		$kept = get_option( self::HIGH_WATER_OPTION, array() );
		foreach ( is_array( $kept ) ? $kept : array() as $name => $number ) {
			self::raise_to( (string) $name, (int) $number );
		}
	}

	/**
	 * Raise each invoice sequence to the highest number in the invoice records already on the site. Uninstall keeps
	 * those records, so a reinstall continues where the old install stopped and reuses no number (Must never 5).
	 * A record does not say whether it was taken with yearly reset on, so both `invoice` and `invoice:<year>` are
	 * raised: a sequence may skip ahead, never repeat.
	 *
	 * @throws SequenceUnavailable When the table is missing.
	 */
	public static function raise_from_records(): void {
		$highest = array();
		foreach ( self::kept_records() as $record ) {
			$number = (int) ( $record['number'] ?? 0 );
			try {
				$issued = new \DateTimeImmutable( (string) ( $record['date'] ?? '' ) );
			} catch ( \Exception $e ) {
				continue;
			}
			foreach ( array( false, true ) as $yearly ) {
				$name             = NumberFormat::sequence_name( DocumentData::INVOICE, $issued, array( 'yearly_reset' => $yearly ) );
				$highest[ $name ] = max( $highest[ $name ] ?? 0, $number );
			}
		}
		foreach ( $highest as $name => $number ) {
			self::raise_to( (string) $name, $number );
		}
	}

	/**
	 * Every `_perfpdf_invoice` record in order meta, HPOS or posts storage, read straight from the tables (at
	 * activation WooCommerce may not be loaded yet), 200 at a time.
	 *
	 * @return \Generator<int, array<string, mixed>>
	 */
	private static function kept_records(): \Generator {
		global $wpdb;
		$tables = array(
			$wpdb->postmeta                  => 'meta_id',
			$wpdb->prefix . 'wc_orders_meta' => 'id',
		);
		foreach ( $tables as $table => $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a schema check, not cacheable.
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
				continue;
			}
			for ( $offset = 0; ; $offset += 200 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- runs once at install; the table and column names are ours.
				$values = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$table} WHERE meta_key = %s ORDER BY {$id} LIMIT %d, 200", Documents::META, $offset ) );
				foreach ( $values as $value ) {
					$record = maybe_unserialize( $value );
					if ( is_array( $record ) ) {
						yield $record;
					}
				}
				if ( count( $values ) < 200 ) {
					break;
				}
			}
		}
	}

	/**
	 * Install when the stored schema version differs. Called in admin and cron requests only (SPEC §5.6).
	 */
	public static function maybe_install(): void {
		if ( self::DB_VERSION !== get_option( self::VERSION_OPTION ) ) {
			self::install();
		}
	}

	/**
	 * Take the next number: 1 for a new sequence, then one more than the last number taken.
	 *
	 * @param string $name Sequence name, e.g. `invoice` or `invoice:2026`.
	 * @return int
	 * @throws SequenceUnavailable When the table is missing or the statement fails.
	 */
	public static function next( string $name ): int {
		global $wpdb;
		$table = self::table();

		// One statement: the row lock serialises parallel callers, LAST_INSERT_ID(expr) hands back the
		// value this connection wrote. Never MAX() + 1, never read-then-write in PHP.
		$sql = $wpdb->prepare(
			"INSERT INTO {$table} (name, n) VALUES (%s, LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE n = LAST_INSERT_ID(n + 1)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is ours.
			$name
		);
		self::run( $sql, $name );

		$n = (int) $wpdb->insert_id;
		if ( $n < 1 ) {
			// Same connection, so this is the value the statement above set.
			$n = (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- per-connection value.
		}
		if ( $n < 1 ) {
			throw new SequenceUnavailable( sprintf( 'Sequence "%s" returned no number.', $name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output.
		}
		return $n;
	}

	/**
	 * The last number taken, 0 when none.
	 *
	 * @param string $name Sequence name.
	 * @return int
	 * @throws SequenceUnavailable When the table is missing.
	 */
	public static function peek( string $name ): int {
		global $wpdb;
		$table = self::table();

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- live counter, never cached; the table name is ours.
		$n = $wpdb->get_var( $wpdb->prepare( "SELECT n FROM {$table} WHERE name = %s", $name ) );
		$wpdb->suppress_errors( $suppress );

		if ( '' !== $wpdb->last_error ) {
			throw new SequenceUnavailable( $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output.
		}
		return (int) $n;
	}

	/**
	 * Every sequence's name, with Sequence::peek() for each (`name => last number taken`), in name order; one query.
	 * For Copy diagnostics.
	 *
	 * @return array<string, int>
	 * @throws SequenceUnavailable When the table is missing.
	 */
	public static function all(): array {
		global $wpdb;
		$table = self::table();

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- live counters, never cached; the table name is ours.
		$rows = $wpdb->get_results( "SELECT name, n FROM {$table} ORDER BY name", ARRAY_A );
		$wpdb->suppress_errors( $suppress );

		if ( '' !== $wpdb->last_error ) {
			throw new SequenceUnavailable( $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output.
		}
		return array_map( 'intval', array_column( (array) $rows, 'n', 'name' ) );
	}

	/**
	 * Set the last number taken to $n, only when $n is greater than it now: a sequence never goes down,
	 * so no number is reused. Used for a starting number.
	 *
	 * @param string $name Sequence name.
	 * @param int    $n    The new last number taken.
	 * @return bool Whether the sequence changed.
	 * @throws SequenceUnavailable When the table is missing.
	 */
	public static function raise_to( string $name, int $n ): bool {
		global $wpdb;
		if ( $n < 1 ) {
			return false;
		}
		$table = self::table();

		// Affected rows: 1 inserted, 2 raised, 0 already at or above $n.
		$sql = $wpdb->prepare(
			"INSERT INTO {$table} (name, n) VALUES (%s, %d) ON DUPLICATE KEY UPDATE n = GREATEST(n, %d)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is ours.
			$name,
			$n,
			$n
		);
		return self::run( $sql, $name ) > 0;
	}

	/**
	 * Run a write without printing or logging the database error, and turn a failure into an exception.
	 *
	 * @param string $sql  Prepared statement.
	 * @param string $name Sequence name, for the message.
	 * @return int Affected rows.
	 * @throws SequenceUnavailable When the statement fails.
	 */
	private static function run( string $sql, string $name ): int {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		$result   = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared by the caller.
		$wpdb->suppress_errors( $suppress );

		if ( false === $result ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output.
			throw new SequenceUnavailable( sprintf( 'Sequence "%s" is unavailable: %s', $name, $wpdb->last_error ) );
		}
		return (int) $result;
	}
}
