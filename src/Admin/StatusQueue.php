<?php
/**
 * The Status tab's "Waiting to be made in the background" section: the invoices whose background print is still
 * scheduled, and the late ones with what to do about it (#127; F5, P2, P8).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Admin;

use Performant\PdfInvoices\Automation;
use Performant\PdfInvoices\Documents;

/**
 * Lists pending Action Scheduler actions in the `perfpdf` group (background prints, huge-order prints and retries),
 * oldest first, 50 at most. An action more than ten minutes past its time is late: Automation retries every five
 * minutes, so that is two missed runs. Reads the queue and order meta only; loads no PDF code, and prints nothing
 * when Action Scheduler is missing (WooCommerce inactive). Rendered by StatusScreen, which checks the capability.
 */
final class StatusQueue {

	/**
	 * Where "Learn more" points. WordPress's own page until our guide is published; kept in one place to move it.
	 */
	public const GUIDE_URL = 'https://developer.wordpress.org/plugins/cron/hooking-wp-cron-into-the-system-task-scheduler/';

	/**
	 * A job scheduled longer ago than this is late.
	 */
	public const LATE_AFTER = 10 * MINUTE_IN_SECONDS;

	private const PER_PAGE = 50;

	/**
	 * Print the section, its warning when any job is late, and the table. Prints nothing without Action Scheduler.
	 */
	public static function render(): void {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler_Store' ) ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Waiting to be made in the background', 'performant-pdf-invoices' ) . '</h2>';
		try {
			$waiting = self::waiting();
		} catch ( \Throwable $error ) {
			/* translators: %s: the error's message. */
			printf( '<p>%s</p>', esc_html( sprintf( __( 'Could not read the background queue: %s.', 'performant-pdf-invoices' ), $error->getMessage() ) ) );
			return;
		}
		if ( array() === $waiting ) {
			echo '<p>' . esc_html__( 'Nothing is waiting.', 'performant-pdf-invoices' ) . '</p>';
			return;
		}
		$late = 0;
		foreach ( $waiting as $job ) {
			$late += self::is_late( $job['time'] ) ? 1 : 0;
		}
		if ( $late > 0 ) {
			self::warning( $late );
		}
		self::table( $waiting );
	}

	/**
	 * The pending jobs in the group, oldest first, each as its order's ID and the time it is due.
	 *
	 * @return array<int, array{order_id: int, time: int}>
	 */
	private static function waiting(): array {
		$actions = as_get_scheduled_actions(
			array(
				'group'    => Automation::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => self::PER_PAGE,
				'orderby'  => 'date',
				'order'    => 'ASC',
			)
		);

		$jobs = array();
		foreach ( $actions as $action ) {
			$args   = (array) $action->get_args();
			$date   = $action->get_schedule()->get_date();
			$jobs[] = array(
				'order_id' => absint( $args[0] ?? 0 ),
				'time'     => $date ? $date->getTimestamp() : 0,
			);
		}
		return $jobs;
	}

	/**
	 * Whether a job due at this time has waited past the late threshold.
	 *
	 * @param int $time The time the job is due (UTC timestamp).
	 */
	private static function is_late( int $time ): bool {
		return $time < time() - self::LATE_AFTER;
	}

	/**
	 * The notice above the table: what is late, why, and how to fix it. The plugin's name links to its install search
	 * for users who may install plugins; everyone else reads the name.
	 *
	 * @param int $late How many jobs are late.
	 */
	private static function warning( int $late ): void {
		$minutes = (int) ( self::LATE_AFTER / MINUTE_IN_SECONDS );
		/* translators: 1: the number of invoices, 2: minutes. */
		$count = sprintf( _n( '%1$d invoice has waited more than %2$d minutes.', '%1$d invoices have waited more than %2$d minutes.', $late, 'performant-pdf-invoices' ), $late, $minutes );
		$name  = esc_html__( 'Performant Cron Manager', 'performant-pdf-invoices' );
		if ( current_user_can( 'install_plugins' ) ) {
			$name = sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'plugin-install.php?s=performant-cron-manager&tab=search&type=term' ) ), $name );
		}
		printf(
			'<div class="notice notice-warning inline"><p>%s %s <a href="%s">%s</a></p></div>',
			esc_html( $count ),
			esc_html__( 'Cause: background jobs run through WordPress’s scheduler (WP-Cron), which only runs when someone visits the site, so on a quiet site or a busy host they run late. Fix: set up a real cron job on your server for WP-Cron, or check what the scheduler is doing with a scheduler plugin such as', 'performant-pdf-invoices' ) . ' ' . $name . '.', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the name is escaped above.
			esc_url( self::GUIDE_URL ),
			esc_html__( 'Learn more', 'performant-pdf-invoices' )
		);
	}

	/**
	 * The jobs table: the order (linked), its invoice's number, when it was due, and whether it is late.
	 *
	 * @param array<int, array{order_id: int, time: int}> $jobs The jobs.
	 */
	private static function table( array $jobs ): void {
		$columns = array(
			__( 'Order', 'performant-pdf-invoices' ),
			__( 'Invoice', 'performant-pdf-invoices' ),
			__( 'Waiting since', 'performant-pdf-invoices' ),
			__( 'Late', 'performant-pdf-invoices' ),
		);
		$caption = __( 'Waiting to be made in the background', 'performant-pdf-invoices' );
		StatusScreen::scroll_start( $caption );
		echo '<table class="widefat striped perfpdf-queue"><caption class="screen-reader-text">' . esc_html( $caption ) . '</caption><thead><tr>';
		foreach ( $columns as $column ) {
			echo '<th scope="col">' . esc_html( $column ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $jobs as $job ) {
			self::row( $job );
		}
		echo '</tbody></table></div>';
	}

	/**
	 * One job's row.
	 *
	 * @param array{order_id: int, time: int} $job The job.
	 */
	private static function row( array $job ): void {
		$order  = $job['order_id'] > 0 ? wc_get_order( $job['order_id'] ) : false;
		$number = $order instanceof \WC_Order ? (string) ( Documents::get( $order )['formatted'] ?? '' ) : '';
		$late   = self::is_late( $job['time'] );
		echo '<tr><td>';
		echo $order instanceof \WC_Order ? StatusScreen::order_link( $order ) : esc_html( '#' . $job['order_id'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in order_link().
		echo '</td><td>' . esc_html( '' !== $number ? $number : '—' ) . '</td>';
		echo '<td>' . self::time( $job['time'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in time().
		echo '<td>' . ( $late ? '<strong>' . esc_html__( 'Late', 'performant-pdf-invoices' ) . '</strong>' : '' ) . '</td></tr>';
	}

	/**
	 * When the job was due, in the site's timezone and date and time format, in a time element holding the UTC value.
	 *
	 * @param int $timestamp The time (UTC timestamp).
	 */
	private static function time( int $timestamp ): string {
		$format = (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' );
		return sprintf(
			'<time datetime="%s">%s</time>',
			esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ) ),
			esc_html( (string) wp_date( $format, $timestamp ) )
		);
	}
}
