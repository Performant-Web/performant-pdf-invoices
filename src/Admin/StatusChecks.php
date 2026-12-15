<?php
/**
 * The Status tab's Checks section: what stops or degrades PDF invoices, with cause and fix (SPEC F5).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Admin;

use Performant\PdfInvoices\Checks;

/**
 * Prints Checks::run() as WordPress's own table, with a pointer to Copy diagnostics, or one line when every check
 * passes. Each status is a word with an icon, never colour alone. Shown on our Status tab only: no notice anywhere
 * else. Rendered by StatusScreen, behind SettingsScreen's capability check.
 */
final class StatusChecks {

	/**
	 * Print the section.
	 */
	public function render(): void {
		$results = Checks::run();
		echo '<h2>' . esc_html__( 'Checks', 'performant-pdf-invoices' ) . '</h2>';

		$problems = array_filter( $results, static fn( array $result ): bool => Checks::PASS !== $result['status'] );
		if ( ! $problems ) {
			echo '<p class="perfpdf-checks-passed">' . self::icon( Checks::PASS ) . ' ' . esc_html__( 'All checks passed.', 'performant-pdf-invoices' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in icon().
			return;
		}

		echo '<table class="widefat striped perfpdf-checks"><caption class="screen-reader-text">' . esc_html__( 'Checks', 'performant-pdf-invoices' ) . '</caption><thead><tr>';
		foreach ( array( __( 'Check', 'performant-pdf-invoices' ), __( 'Status', 'performant-pdf-invoices' ), __( 'Cause and fix', 'performant-pdf-invoices' ) ) as $column ) {
			echo '<th scope="col">' . esc_html( $column ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $results as $result ) {
			$this->row( $result );
		}
		echo '</tbody></table>';
		self::help();
	}

	/**
	 * Where to get help when a check doesn't pass: the Support tab's Copy diagnostics (STANDARDS §8.1).
	 */
	private static function help(): void {
		$url = add_query_arg(
			array(
				'page' => 'perfpdf',
				'tab'  => 'support',
			),
			admin_url( 'admin.php' )
		);
		printf(
			/* translators: %s: a link to the Support tab, reading "Copy diagnostics". */
			'<p class="perfpdf-checks-help">' . esc_html__( 'Need help? %s and paste them into a support request.', 'performant-pdf-invoices' ) . '</p>',
			'<a href="' . esc_url( $url ) . '">' . esc_html__( 'Copy diagnostics', 'performant-pdf-invoices' ) . '</a>'
		);
	}

	/**
	 * One check's row.
	 *
	 * @param array{id: string, label: string, status: string, cause: string, fix: string} $result The check's result.
	 */
	private function row( array $result ): void {
		printf(
			'<tr class="perfpdf-check-%1$s"><th scope="row">%2$s</th><td>%3$s %4$s</td><td>',
			esc_attr( $result['status'] ),
			esc_html( $result['label'] ),
			self::icon( $result['status'] ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in icon().
			esc_html( self::status( $result['status'] ) )
		);
		if ( '' !== $result['cause'] ) {
			echo '<p>' . esc_html( $result['cause'] ) . '</p>';
			/* translators: %s: what to do about a problem. */
			echo '<p>' . esc_html( sprintf( __( 'Fix: %s', 'performant-pdf-invoices' ), $result['fix'] ) ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * A status in words.
	 *
	 * @param string $status pass, warn or fail.
	 */
	private static function status( string $status ): string {
		$words = array(
			Checks::PASS => __( 'Passed', 'performant-pdf-invoices' ),
			Checks::WARN => __( 'Warning', 'performant-pdf-invoices' ),
			Checks::FAIL => __( 'Failed', 'performant-pdf-invoices' ),
		);
		return $words[ $status ] ?? $status;
	}

	/**
	 * The status's dashicon, hidden from screen readers: the word beside it says the same.
	 *
	 * @param string $status pass, warn or fail.
	 * @return string Escaped markup.
	 */
	private static function icon( string $status ): string {
		$icons = array(
			Checks::PASS => 'dashicons-yes-alt',
			Checks::WARN => 'dashicons-warning',
			Checks::FAIL => 'dashicons-dismiss',
		);
		return '<span class="dashicons ' . esc_attr( $icons[ $status ] ?? 'dashicons-warning' ) . '" aria-hidden="true"></span>';
	}
}
