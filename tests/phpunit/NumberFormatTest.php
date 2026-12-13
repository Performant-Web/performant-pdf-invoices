<?php
/**
 * The printed invoice number (SPEC F2).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Performant\PdfInvoices\NumberFormat;
use WP_UnitTestCase;

/**
 * Covers NumberFormat.
 */
class NumberFormatTest extends WP_UnitTestCase {

	/**
	 * 2026-03-07 10:00 UTC.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $issued;

	public function set_up() {
		parent::set_up();
		update_option( 'timezone_string', 'UTC' );
		$this->issued = new DateTimeImmutable( '2026-03-07 10:00:00', new DateTimeZone( 'UTC' ) );
	}

	public function test_defaults_print_the_bare_number() {
		$this->assertSame( '7', NumberFormat::format( 7, $this->issued, array() ) );
	}

	public function test_padding_left_pads_with_zeros() {
		$this->assertSame( '0007', NumberFormat::format( 7, $this->issued, array( 'padding' => 4 ) ) );
		$this->assertSame( '12345', NumberFormat::format( 12345, $this->issued, array( 'padding' => 4 ) ) );
		$this->assertSame( '0000000007', NumberFormat::format( 7, $this->issued, array( 'padding' => 25 ) ) );
		$this->assertSame( '7', NumberFormat::format( 7, $this->issued, array( 'padding' => -3 ) ) );
	}

	public function test_prefix_and_suffix_are_printed_around_the_number() {
		$this->assertSame( 'INV-0042/A', NumberFormat::format( 42, $this->issued, self::settings( 'INV-', '/A', 4 ) ) );
	}

	public function test_each_placeholder_becomes_the_issue_date_part() {
		$this->assertSame( '2026-1', NumberFormat::format( 1, $this->issued, array( 'prefix' => '{year}-' ) ) );
		$this->assertSame( '03-1', NumberFormat::format( 1, $this->issued, array( 'prefix' => '{month}-' ) ) );
		$this->assertSame( '1-07', NumberFormat::format( 1, $this->issued, array( 'suffix' => '-{day}' ) ) );
	}

	public function test_placeholders_use_the_site_timezone() {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$issued = new DateTimeImmutable( '2026-12-31 12:00:00', new DateTimeZone( 'UTC' ) );
		$this->assertSame( '2027/01/01-5', NumberFormat::format( 5, $issued, array( 'prefix' => '{year}/{month}/{day}-' ) ) );
	}

	public function test_yearly_reset_without_a_year_placeholder_starts_with_the_year() {
		$this->assertSame( '2026-0001', NumberFormat::format( 1, $this->issued, self::settings( '', '', 4, true ) ) );
		$this->assertSame( '2026-INV-1', NumberFormat::format( 1, $this->issued, self::settings( 'INV-', '', 0, true ) ) );
	}

	public function test_yearly_reset_with_a_year_placeholder_adds_nothing() {
		$this->assertSame( 'INV-2026-1', NumberFormat::format( 1, $this->issued, self::settings( 'INV-{year}-', '', 0, true ) ) );
		$this->assertSame( '1/2026', NumberFormat::format( 1, $this->issued, self::settings( '', '/{year}', 0, true ) ) );
	}

	public function test_the_filter_gets_the_result_and_its_inputs() {
		$seen = array();
		add_filter(
			'perfpdf_number_format',
			static function ( $formatted, $n, $issued, $settings ) use ( &$seen ) {
				$seen = array( $formatted, $n, $issued, $settings );
				return 'X' . $formatted;
			},
			10,
			4
		);
		$settings = array( 'prefix' => 'A-' );
		$this->assertSame( 'XA-9', NumberFormat::format( 9, $this->issued, $settings ) );
		$this->assertSame( array( 'A-9', 9, $this->issued, $settings ), $seen );
	}

	public function test_sequence_name_for_each_setting() {
		$this->assertSame( 'invoice', NumberFormat::sequence_name( 'invoice', $this->issued, array() ) );
		$this->assertSame( 'invoice', NumberFormat::sequence_name( 'invoice', $this->issued, array( 'yearly_reset' => false ) ) );
		$this->assertSame( 'invoice:2026', NumberFormat::sequence_name( 'invoice', $this->issued, array( 'yearly_reset' => true ) ) );
	}

	public function test_sequence_name_uses_the_site_timezone_year() {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$issued = new DateTimeImmutable( '2026-12-31 12:00:00', new DateTimeZone( 'UTC' ) );
		$this->assertSame( 'invoice:2027', NumberFormat::sequence_name( 'invoice', $issued, array( 'yearly_reset' => true ) ) );
	}
	/**
	 * A full settings array.
	 *
	 * @param string $prefix       Prefix.
	 * @param string $suffix       Suffix.
	 * @param int    $padding      Padding.
	 * @param bool   $yearly_reset Yearly reset.
	 * @return array<string,mixed>
	 */
	private static function settings( string $prefix, string $suffix, int $padding, bool $yearly_reset = false ): array {
		return array(
			'prefix'       => $prefix,
			'suffix'       => $suffix,
			'padding'      => $padding,
			'yearly_reset' => $yearly_reset,
		);
	}
}
