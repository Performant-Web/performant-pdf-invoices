<?php
/**
 * Settings: defaults, sanitising, storage and the shop details.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Plugin;
use Performant\PdfInvoices\Settings;
use WP_UnitTestCase;

/**
 * Covers src/Settings.php.
 */
class SettingsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
	}

	private function require_woocommerce(): void {
		if ( ! function_exists( 'wc_get_order_statuses' ) ) {
			$this->markTestSkipped( 'WooCommerce is not in this stack.' );
		}
	}

	public function test_defaults() {
		update_option( 'blogname', 'Corner Shop' );
		$settings = Settings::get();

		$this->assertSame( 'Corner Shop', $settings['shop_name'] );
		$this->assertSame( '', $settings['tax_id'] );
		$this->assertSame( 0, $settings['logo'] );
		$this->assertSame( '#1a1a1a', $settings['accent'] );
		$this->assertSame( '', $settings['footer'] );
		$this->assertSame( array( 'processing', 'completed' ), $settings['invoice_statuses'] );
		$this->assertSame( array( 'processing' ), $settings['packing_slip_statuses'] );
		$this->assertSame( '', $settings['prefix'] );
		$this->assertSame( '', $settings['suffix'] );
		$this->assertSame( 0, $settings['padding'] );
		$this->assertFalse( $settings['yearly_reset'] );
		$this->assertSame( 1, $settings['start_number'] );
		$this->assertSame( 'files', $settings['storage'] );
		$this->assertSame( 'auto', $settings['paper'] );
	}

	public function test_default_address_is_the_woocommerce_store_address() {
		$this->require_woocommerce();
		update_option( 'woocommerce_store_address', '1 High Street' );
		update_option( 'woocommerce_store_address_2', 'Unit 4' );
		update_option( 'woocommerce_store_city', 'Leeds' );
		update_option( 'woocommerce_store_postcode', 'LS1 1AA' );
		update_option( 'woocommerce_default_country', 'GB' );

		$address = Settings::get()['address'];

		foreach ( array( '1 High Street', 'Unit 4', 'Leeds', 'LS1 1AA' ) as $part ) {
			$this->assertStringContainsString( $part, $address );
		}
		$this->assertStringNotContainsString( '<', $address );
	}

	public function test_get_merges_saved_values_over_the_defaults_and_drops_unknown_keys() {
		update_option(
			Settings::OPTION,
			array(
				'tax_id'  => 'GB123',
				'unknown' => 'x',
			)
		);
		$settings = Settings::get();

		$this->assertSame( 'GB123', $settings['tax_id'] );
		$this->assertSame( 'files', $settings['storage'] );
		$this->assertArrayNotHasKey( 'unknown', $settings );
	}

	public function test_the_option_is_saved_with_autoload_off() {
		global $wpdb;
		update_option( Settings::OPTION, Settings::sanitize( array( 'shop_name' => 'Corner Shop' ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the autoload column has no API.
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Settings::OPTION ) );

		$this->assertNotNull( $autoload );
		$this->assertNotContains( $autoload, wp_autoload_values_to_autoload() );
		$this->assertArrayNotHasKey( Settings::OPTION, wp_load_alloptions( true ) );
	}

	public function test_the_plugin_names_the_same_option() {
		$this->assertSame( Settings::OPTION, Plugin::SETTINGS_OPTION );
	}

	public function test_text_fields_are_sanitised() {
		$clean = Settings::sanitize(
			array(
				'shop_name' => " <b>Corner</b> Shop\n",
				'tax_id'    => '<script>x</script>GB123',
				'prefix'    => 'INV-{year}-<i>',
				'suffix'    => "\t/A ",
				'address'   => "1 High Street\n<em>Leeds</em>",
				'footer'    => "Thanks!\nSee you <script>soon</script>",
			)
		);

		$this->assertSame( 'Corner Shop', $clean['shop_name'] );
		$this->assertSame( 'GB123', $clean['tax_id'] );
		$this->assertSame( 'INV-{year}-', $clean['prefix'] );
		$this->assertSame( '/A', $clean['suffix'] );
		$this->assertSame( "1 High Street\nLeeds", $clean['address'] );
		$this->assertSame( "Thanks!\nSee you", $clean['footer'] );
	}

	/**
	 * The colour cleaning rule.
	 *
	 * @dataProvider colours
	 *
	 * @param mixed      $input    Submitted value.
	 * @param string|int $expected Saved value.
	 */
	public function test_the_colour_must_be_a_3_or_6_digit_hex_value( $input, $expected ) {
		$this->assertSame( $expected, Settings::sanitize( array( 'accent' => $input ) )['accent'] );
	}

	public static function colours(): array {
		return array(
			'3 digits'       => array( '#AbC', '#abc' ),
			'6 digits'       => array( '#12ab9F', '#12ab9f' ),
			'no hash'        => array( '12ab9f', '#1a1a1a' ),
			'5 digits'       => array( '#12345', '#1a1a1a' ),
			'a name'         => array( 'red', '#1a1a1a' ),
			'not hex'        => array( '#ggg', '#1a1a1a' ),
			'an array'       => array( array( '#fff' ), '#1a1a1a' ),
			'trailing stuff' => array( "#fff\n;", '#1a1a1a' ),
		);
	}

	public function test_statuses_are_limited_to_existing_ones() {
		$this->require_woocommerce();
		$clean = Settings::sanitize(
			array(
				'invoice_statuses'      => array( 'processing', 'made-up', 'wc-completed', 'processing' ),
				'packing_slip_statuses' => 'processing',
			)
		);

		$this->assertSame( array( 'processing', 'completed' ), $clean['invoice_statuses'] );
		$this->assertSame( array(), $clean['packing_slip_statuses'] );
	}

	public function test_no_ticked_statuses_saves_none() {
		$clean = Settings::sanitize( array() );

		$this->assertSame( array(), $clean['invoice_statuses'] );
		$this->assertSame( array(), $clean['packing_slip_statuses'] );
	}

	public function test_statuses_have_no_wc_prefix() {
		$this->require_woocommerce();
		$statuses = Settings::statuses();

		$this->assertArrayHasKey( 'processing', $statuses );
		$this->assertArrayHasKey( 'completed', $statuses );
		$this->assertArrayNotHasKey( 'wc-processing', $statuses );
	}

	/**
	 * The digits cleaning rule.
	 *
	 * @dataProvider paddings
	 *
	 * @param mixed      $input    Submitted value.
	 * @param string|int $expected Saved value.
	 */
	public function test_digits_are_clamped_to_0_to_10( $input, $expected ) {
		$this->assertSame( $expected, Settings::sanitize( array( 'padding' => $input ) )['padding'] );
	}

	public static function paddings(): array {
		return array(
			'negative'    => array( '-3', 0 ),
			'in range'    => array( '6', 6 ),
			'too many'    => array( '15', 10 ),
			'not numeric' => array( 'six', 0 ),
		);
	}

	/**
	 * The start number cleaning rule.
	 *
	 * @dataProvider start_numbers
	 *
	 * @param mixed      $input    Submitted value.
	 * @param string|int $expected Saved value.
	 */
	public function test_the_start_number_is_at_least_1( $input, $expected ) {
		$this->assertSame( $expected, Settings::sanitize( array( 'start_number' => $input ) )['start_number'] );
	}

	public static function start_numbers(): array {
		return array(
			'zero'        => array( '0', 1 ),
			'negative'    => array( '-5', 1 ),
			'missing'     => array( '', 1 ),
			'a number'    => array( '1000', 1000 ),
			'not numeric' => array( 'ten', 1 ),
		);
	}

	public function test_yearly_reset_is_off_unless_ticked() {
		$this->assertFalse( Settings::sanitize( array() )['yearly_reset'] );
		$this->assertTrue( Settings::sanitize( array( 'yearly_reset' => '1' ) )['yearly_reset'] );
	}

	public function test_background_invoices_are_off_unless_ticked() {
		$this->assertFalse( Settings::get()['background_invoices'] );
		$this->assertFalse( Settings::sanitize( array() )['background_invoices'] );
		$this->assertTrue( Settings::sanitize( array( 'background_invoices' => '1' ) )['background_invoices'] );
	}

	public function test_attach_einvoice_is_off_unless_ticked() {
		$this->assertFalse( Settings::get()['attach_einvoice'] );
		$this->assertTrue( Settings::sanitize( array( 'attach_einvoice' => '1' ) )['attach_einvoice'] );
		foreach ( array( null, '0', array( '1' ) ) as $bad ) {
			$input = null === $bad ? array() : array( 'attach_einvoice' => $bad );
			$this->assertFalse( Settings::sanitize( $input )['attach_einvoice'] );
		}
	}

	public function test_paper_is_automatic_a4_or_letter() {
		$this->assertSame( 'auto', Settings::sanitize( array() )['paper'] );
		$this->assertSame( 'A4', Settings::sanitize( array( 'paper' => 'A4' ) )['paper'] );
		$this->assertSame( 'letter', Settings::sanitize( array( 'paper' => 'letter' ) )['paper'] );
		$this->assertSame( 'auto', Settings::sanitize( array( 'paper' => 'auto' ) )['paper'] );
		foreach ( array( 'Letter', 'legal', '', array( 'A4' ) ) as $bad ) {
			$this->assertSame( 'auto', Settings::sanitize( array( 'paper' => $bad ) )['paper'] );
		}
	}

	public function test_storage_is_files_or_snapshot() {
		$this->assertSame( 'snapshot', Settings::sanitize( array( 'storage' => 'snapshot' ) )['storage'] );
		$this->assertSame( 'files', Settings::sanitize( array( 'storage' => 'files' ) )['storage'] );
		$this->assertSame( 'files', Settings::sanitize( array( 'storage' => 'cloud' ) )['storage'] );
		$this->assertSame( 'files', Settings::sanitize( array() )['storage'] );
	}

	public function test_the_logo_must_be_an_image_attachment() {
		$image    = self::factory()->attachment->create_object( 'logo.png', 0, array( 'post_mime_type' => 'image/png' ) );
		$document = self::factory()->attachment->create_object( 'terms.pdf', 0, array( 'post_mime_type' => 'application/pdf' ) );

		$this->assertSame( $image, Settings::sanitize( array( 'logo' => (string) $image ) )['logo'] );
		$this->assertSame( 0, Settings::sanitize( array( 'logo' => (string) $document ) )['logo'] );
		$this->assertSame( 0, Settings::sanitize( array( 'logo' => '999999' ) )['logo'] );
		$this->assertSame( 0, Settings::sanitize( array( 'logo' => 'abc' ) )['logo'] );
	}

	public function test_sanitising_twice_changes_nothing() {
		$this->require_woocommerce();
		$once = Settings::sanitize(
			array(
				'shop_name'        => 'Corner Shop',
				'invoice_statuses' => array( 'completed' ),
				'yearly_reset'     => '1',
				'padding'          => '4',
				'storage'          => 'snapshot',
			)
		);

		$this->assertSame( $once, Settings::sanitize( $once ) );
	}

	public function test_a_non_array_input_gives_safe_values() {
		$clean = Settings::sanitize( 'nonsense' );

		$this->assertSame( array_keys( Settings::defaults() ), array_keys( $clean ) );
		$this->assertSame( 'files', $clean['storage'] );
	}

	public function test_shop_has_the_keys_document_data_takes() {
		update_option( 'woocommerce_default_country', 'GB:LDS' );
		update_option(
			Settings::OPTION,
			array(
				'shop_name' => 'Corner Shop',
				'address'   => "1 High Street\r\n\r\nLeeds  \nLS1 1AA",
				'tax_id'    => 'GB123',
				'logo'      => 12,
				'accent'    => '#336699',
				'footer'    => 'Thanks!',
			)
		);

		$this->assertSame(
			array(
				'name'    => 'Corner Shop',
				'address' => array( '1 High Street', 'Leeds', 'LS1 1AA' ),
				'country' => 'GB',
				'tax_id'  => 'GB123',
				'logo'    => 12,
				'accent'  => '#336699',
				'footer'  => 'Thanks!',
			),
			Settings::shop()
		);
	}

	public function test_shop_country_is_the_base_country() {
		update_option( 'woocommerce_default_country', 'DE' );
		$this->assertSame( 'DE', Settings::shop()['country'] );
	}

	public function test_a_front_end_request_does_not_read_the_option() {
		$reads = 0;
		$count = static function ( $value ) use ( &$reads ) {
			++$reads;
			return $value;
		};
		add_filter( 'pre_option_' . Settings::OPTION, $count );

		$this->go_to( home_url( '/' ) );
		do_action( 'wp_enqueue_scripts' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
		get_echo( 'wp_head' );
		get_echo( 'wp_footer' );

		$this->assertSame( 0, $reads );
		$ours = array_filter( wp_scripts()->queue, static fn( $handle ) => str_starts_with( $handle, 'perfpdf' ) );
		$this->assertSame( array(), $ours );
	}
}
