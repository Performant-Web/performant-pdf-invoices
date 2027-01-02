<?php
/**
 * The store owner's settings: one option, its defaults and its sanitising.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Reads and cleans `perfpdf_settings`. The option is never autoloaded, so a front-end request never loads it
 * (SPEC §5.6, §8); only admin screens and document generation call get().
 */
final class Settings {

	public const OPTION = 'perfpdf_settings';

	public const DEFAULT_ACCENT = '#1a1a1a';

	public const STORAGE_MODES = array( 'files', 'snapshot' );

	/**
	 * Automatic follows the store's base country (Storage::paper()); A4 and letter always print that paper.
	 */
	public const PAPERS = array( 'auto', 'A4', 'letter' );

	/**
	 * The defaults. The shop name and address follow the site title and WooCommerce's store address.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'shop_name'                 => get_bloginfo( 'name' ),
			'address'                   => self::store_address(),
			'tax_id'                    => '',
			'logo'                      => 0,
			'accent'                    => self::DEFAULT_ACCENT,
			'footer'                    => '',
			'invoice_statuses'          => array( 'processing', 'completed' ),
			'packing_slip_statuses'     => array( 'processing' ),
			'background_invoices'       => false,
			'attach_einvoice'           => false,
			'paper'                     => 'auto',
			'prefix'                    => '',
			'suffix'                    => '',
			'padding'                   => 0,
			'yearly_reset'              => false,
			'start_number'              => 1,
			'storage'                   => 'files',
			'delete_files_on_uninstall' => false,
		);
	}

	/**
	 * The saved values over the defaults; unknown keys are dropped.
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$defaults = self::defaults();
		$saved    = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( $defaults, array_intersect_key( $saved, $defaults ) );
	}

	/**
	 * The shop details a document prints, as DocumentData::from_order() takes them (#3).
	 *
	 * @return array{name: string, address: string[], tax_id: string, logo: int, accent: string, footer: string}
	 */
	public static function shop(): array {
		$settings = self::get();
		$lines    = preg_split( '/\R/', (string) $settings['address'] );
		return array(
			'name'    => (string) $settings['shop_name'],
			'address' => array_values( array_filter( array_map( 'trim', $lines ? $lines : array() ), static fn( string $line ): bool => '' !== $line ) ),
			'country' => self::base_country(),
			'tax_id'  => (string) $settings['tax_id'],
			'logo'    => (int) $settings['logo'],
			'accent'  => (string) $settings['accent'],
			'footer'  => (string) $settings['footer'],
		);
	}

	/**
	 * The store's base country (two letters), or '' without WooCommerce.
	 */
	private static function base_country(): string {
		if ( ! function_exists( 'WC' ) ) {
			return '';
		}
		return (string) WC()->countries->get_base_country();
	}

	/**
	 * Clean what the settings form sends. A missing checkbox means off, or no statuses ticked.
	 *
	 * @param mixed $input The submitted values.
	 * @return array<string, mixed>
	 */
	public static function sanitize( $input ): array {
		// options.php has already unslashed the values.
		$input = is_array( $input ) ? $input : array();
		$text  = static fn( string $key ): string => sanitize_text_field( (string) ( $input[ $key ] ?? '' ) );
		$area  = static fn( string $key ): string => sanitize_textarea_field( (string) ( $input[ $key ] ?? '' ) );

		return array(
			'shop_name'                 => $text( 'shop_name' ),
			'address'                   => $area( 'address' ),
			'tax_id'                    => $text( 'tax_id' ),
			'logo'                      => self::clean_logo( $input['logo'] ?? 0 ),
			'accent'                    => self::clean_colour( $input['accent'] ?? '' ),
			'footer'                    => $area( 'footer' ),
			'invoice_statuses'          => self::clean_statuses( $input['invoice_statuses'] ?? array() ),
			'packing_slip_statuses'     => self::clean_statuses( $input['packing_slip_statuses'] ?? array() ),
			'background_invoices'       => ! empty( $input['background_invoices'] ),
			'attach_einvoice'           => ! empty( $input['attach_einvoice'] ) && ! is_array( $input['attach_einvoice'] ),
			'paper'                     => in_array( $input['paper'] ?? '', self::PAPERS, true ) ? $input['paper'] : 'auto',
			'prefix'                    => $text( 'prefix' ),
			'suffix'                    => $text( 'suffix' ),
			'padding'                   => max( 0, min( 10, self::to_int( $input['padding'] ?? 0 ) ) ),
			'yearly_reset'              => ! empty( $input['yearly_reset'] ),
			'start_number'              => max( 1, self::to_int( $input['start_number'] ?? 1 ) ),
			'storage'                   => in_array( $input['storage'] ?? '', self::STORAGE_MODES, true ) ? $input['storage'] : 'files',
			'delete_files_on_uninstall' => ! empty( $input['delete_files_on_uninstall'] ),
		);
	}

	/**
	 * WooCommerce's order statuses, without the `wc-` prefix, as `slug => label`.
	 *
	 * @return array<string, string>
	 */
	public static function statuses(): array {
		if ( ! function_exists( 'wc_get_order_statuses' ) ) {
			return array();
		}
		$statuses = array();
		foreach ( (array) wc_get_order_statuses() as $key => $label ) {
			$statuses[ preg_replace( '/^wc-/', '', (string) $key ) ] = (string) $label;
		}
		return $statuses;
	}

	/**
	 * Only known statuses, each once.
	 *
	 * @param mixed $statuses Submitted statuses.
	 * @return string[]
	 */
	private static function clean_statuses( $statuses ): array {
		if ( ! is_array( $statuses ) ) {
			return array();
		}
		$slugs = array_map( static fn( $s ): string => (string) preg_replace( '/^wc-/', '', (string) $s ), $statuses );
		return array_values( array_unique( array_intersect( $slugs, array_keys( self::statuses() ) ) ) );
	}

	/**
	 * A 3- or 6-digit hex colour, else the default.
	 *
	 * @param mixed $colour Submitted colour.
	 */
	private static function clean_colour( $colour ): string {
		$colour = is_string( $colour ) ? trim( $colour ) : '';
		return preg_match( '/^#(?:[0-9a-f]{3}){1,2}$/i', $colour ) ? strtolower( $colour ) : self::DEFAULT_ACCENT;
	}

	/**
	 * An image attachment's ID, else 0 (no logo).
	 *
	 * @param mixed $logo Submitted attachment ID.
	 */
	private static function clean_logo( $logo ): int {
		$id = self::to_int( $logo );
		return $id > 0 && wp_attachment_is_image( $id ) ? $id : 0;
	}

	/**
	 * An integer from a form value; anything else is 0.
	 *
	 * @param mixed $value Submitted value.
	 */
	private static function to_int( $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * WooCommerce's store address as lines, in the store country's format; empty without WooCommerce.
	 */
	private static function store_address(): string {
		if ( ! function_exists( 'WC' ) ) {
			return '';
		}
		$country = explode( ':', (string) get_option( 'woocommerce_default_country', '' ) );
		$parts   = array(
			'address_1' => (string) get_option( 'woocommerce_store_address', '' ),
			'address_2' => (string) get_option( 'woocommerce_store_address_2', '' ),
			'city'      => (string) get_option( 'woocommerce_store_city', '' ),
			'postcode'  => (string) get_option( 'woocommerce_store_postcode', '' ),
			'country'   => $country[0],
			'state'     => $country[1] ?? '',
		);
		$address = WC()->countries->get_formatted_address( $parts, "\n" );
		return html_entity_decode( wp_strip_all_tags( (string) $address ), ENT_QUOTES, 'UTF-8' );
	}
}
