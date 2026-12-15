<?php
/**
 * PDF Invoices' facts in Tools → Site Health → Info (factory CORE C8, SPEC §7).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Admin;

use Performant\PdfInvoices\Diagnostics;

/**
 * Adds a section to core's `debug_information`, so core's own "Copy site info to clipboard" carries it: one field
 * per line of Diagnostics' Settings, Documents, PDF engine, Template overrides and Problems sections, with the same
 * sanitised values. Core's Environment, plugins and theme sections already cover the block's shared ones.
 *
 * Core builds `debug_information` only for the Info tab and its copy, behind Site Health's own capability, so the
 * diagnostics are built only there. Hooked in the admin only; no button and no script on core's screen.
 */
final class SiteHealthInfo {

	public const KEY = 'performant-pdf-invoices';

	/**
	 * Hook the section.
	 */
	public static function register(): void {
		add_filter( 'debug_information', array( self::class, 'add' ) );
	}

	/**
	 * Add the section.
	 *
	 * @param mixed $info Core's sections.
	 * @return mixed
	 */
	public static function add( $info ) {
		if ( ! is_array( $info ) ) {
			return $info;
		}
		$local   = Diagnostics::sections();
		$english = self::english( $local );

		$info[ self::KEY ] = array(
			'label'       => __( 'Performant PDF Invoices', 'performant-pdf-invoices' ),
			'description' => self::description(),
			'fields'      => self::fields( $local, $english ),
		);
		return $info;
	}

	/**
	 * The fields, keyed by the English section title and label; `debug` holds the English value for core's copy.
	 *
	 * @param array<int, array{title: string, lines: array<int, array{0: string|null, 1: string}>}> $local   The sections in the admin's language.
	 * @param array<int, array{title: string, lines: array<int, array{0: string|null, 1: string}>}> $english The same sections in English.
	 * @return array<string, array{label: string, value: string, debug: string}>
	 */
	private static function fields( array $local, array $english ): array {
		$fields = array();
		foreach ( $local as $i => $section ) {
			$en_section = $english[ $i ] ?? $section;
			$prefix     = self::slug( $en_section['title'] );
			foreach ( $section['lines'] as $j => list( $label, $value ) ) {
				$en_line = $en_section['lines'][ $j ] ?? array( $label, $value );
				$key     = null === $en_line[0] ? (string) ( $j + 1 ) : self::slug( $en_line[0] );

				$fields[ $prefix . '_' . $key ] = array(
					'label' => $label ?? $section['title'],
					'value' => $value,
					'debug' => $en_line[1],
				);
			}
		}
		return $fields;
	}

	/**
	 * The sections again in English, for core's copy; the same ones when the admin already reads English.
	 *
	 * @param array<int, array{title: string, lines: array<int, array{0: string|null, 1: string}>}> $local The sections as built.
	 * @return array<int, array{title: string, lines: array<int, array{0: string|null, 1: string}>}>
	 */
	private static function english( array $local ): array {
		// False when the admin already reads English: nothing to switch.
		if ( ! switch_to_locale( 'en_US' ) ) {
			return $local;
		}
		try {
			return Diagnostics::sections();
		} finally {
			restore_previous_locale();
		}
	}

	/**
	 * Points to the Support tab, where the full block is.
	 */
	private static function description(): string {
		return sprintf(
			/* translators: %s: a link to WooCommerce → PDF Invoices → Support. */
			esc_html__( 'For a support request, copy the full diagnostics from %s.', 'performant-pdf-invoices' ),
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=perfpdf&tab=support' ) ),
				esc_html__( 'WooCommerce → PDF Invoices → Support', 'performant-pdf-invoices' )
			)
		);
	}

	/**
	 * A field key part: lower case, words joined with underscores.
	 *
	 * @param string $text An English title or label.
	 */
	private static function slug( string $text ): string {
		return trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( $text ) ), '_' );
	}
}
