<?php
/**
 * The invoice number as printed (SPEC F2).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Turns a sequence number and an issue date into the printed string, and names the sequence to draw from.
 */
final class NumberFormat {

	/**
	 * Defaults, close to the leader's free tier: the bare number.
	 */
	public const DEFAULTS = array(
		'prefix'       => '',
		'suffix'       => '',
		'padding'      => 0,
		'yearly_reset' => false,
	);

	/**
	 * Format a number.
	 *
	 * @param int                 $n        The number taken from the sequence.
	 * @param \DateTimeImmutable  $issued   Issue date; placeholders use the site's timezone.
	 * @param array<string,mixed> $settings Keys prefix, suffix (strings), padding (0–10), yearly_reset (bool).
	 * @return string
	 */
	public static function format( int $n, \DateTimeImmutable $issued, array $settings ): string {
		$clean  = self::clean( $settings );
		$parts  = self::date_parts( $issued );
		$prefix = strtr( $clean['prefix'], $parts );
		$suffix = strtr( $clean['suffix'], $parts );

		// A yearly sequence restarts at 1, so without the year printed two years would share numbers.
		if ( $clean['yearly_reset'] && ! str_contains( $clean['prefix'] . $clean['suffix'], '{year}' ) ) {
			$prefix = $parts['{year}'] . '-' . $prefix;
		}

		$formatted = $prefix . str_pad( (string) $n, $clean['padding'], '0', STR_PAD_LEFT ) . $suffix;

		/**
		 * Filters the invoice number as printed.
		 *
		 * @param string             $formatted The formatted number.
		 * @param int                $n         The number taken from the sequence.
		 * @param \DateTimeImmutable $issued    The issue date.
		 * @param array              $settings  The number format settings.
		 */
		return (string) apply_filters( 'perfpdf_number_format', $formatted, $n, $issued, $settings );
	}

	/**
	 * The sequence a document draws from: `invoice`, or `invoice:2026` with yearly reset on.
	 *
	 * @param string              $type     Document type, e.g. `invoice`.
	 * @param \DateTimeImmutable  $issued   Issue date.
	 * @param array<string,mixed> $settings Number format settings.
	 * @return string
	 */
	public static function sequence_name( string $type, \DateTimeImmutable $issued, array $settings ): string {
		if ( ! self::clean( $settings )['yearly_reset'] ) {
			return $type;
		}
		return $type . ':' . self::date_parts( $issued )['{year}'];
	}

	/**
	 * Settings with defaults filled in and padding kept to 0–10.
	 *
	 * @param array<string,mixed> $settings Raw settings.
	 * @return array{prefix:string,suffix:string,padding:int,yearly_reset:bool}
	 */
	private static function clean( array $settings ): array {
		$settings = array_merge( self::DEFAULTS, $settings );
		return array(
			'prefix'       => (string) $settings['prefix'],
			'suffix'       => (string) $settings['suffix'],
			'padding'      => max( 0, min( 10, (int) $settings['padding'] ) ),
			'yearly_reset' => (bool) $settings['yearly_reset'],
		);
	}

	/**
	 * The placeholders and the issue date's parts in the site's timezone.
	 *
	 * @param \DateTimeImmutable $issued Issue date.
	 * @return array{'{year}':string,'{month}':string,'{day}':string}
	 */
	private static function date_parts( \DateTimeImmutable $issued ): array {
		$local = $issued->setTimezone( wp_timezone() );
		return array(
			'{year}'  => $local->format( 'Y' ),
			'{month}' => $local->format( 'm' ),
			'{day}'   => $local->format( 'd' ),
		);
	}
}
