<?php
/**
 * Huge orders: printed in the background, never in the email request, and sent when ready (SPEC §7 PDF engine, §8).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Decides when an invoice is too large to print while an email is being sent, queues its print with Action Scheduler,
 * and sends it in the "Your invoice for order #<n>" email once it is printed. Loads no PDF code itself: the job prints
 * through Automation, so a failure takes #23's path (log, note, `_perfpdf_failure`, up to three retries).
 */
final class Background {

	public const ACTION = 'perfpdf_print_in_background';

	public const READY_META = '_perfpdf_ready_sent';

	/**
	 * More lines than this is huge: §8 budgets 200 lines at 3 seconds.
	 */
	public const LINE_THRESHOLD = 200;

	/**
	 * Whether the invoice has too many lines to print in the request that sends an email.
	 *
	 * @param array<string, mixed> $record The invoice record.
	 */
	public static function too_large( array $record ): bool {
		$lines = $record['data']['lines'] ?? array();
		/**
		 * The most lines an invoice may have and still be printed while an email is sent.
		 *
		 * @param int $threshold 200.
		 */
		$threshold = (int) apply_filters( 'perfpdf_background_line_threshold', self::LINE_THRESHOLD );
		return is_array( $lines ) && count( $lines ) > $threshold;
	}

	/**
	 * Queue the order's background print, once per order, and say so on the order. An order whose invoice was
	 * already sent when ready gets no second print.
	 *
	 * @param \WC_Order $order The order.
	 */
	public static function defer( \WC_Order $order ): void {
		$args = array( $order->get_id() );
		if ( ! function_exists( 'as_enqueue_async_action' ) || '' !== $order->get_meta( self::READY_META ) || false !== as_next_scheduled_action( self::ACTION, $args, Automation::GROUP ) ) {
			return;
		}
		as_enqueue_async_action( self::ACTION, $args, Automation::GROUP, true );
		$order->add_order_note( __( 'The PDF invoice is large and is being prepared in the background.', 'performant-pdf-invoices' ) );
	}

	/**
	 * The Action Scheduler job: print the invoice (kept as a file in `files` mode), then send it when ready.
	 *
	 * @param mixed $order_id The order ID.
	 */
	public static function run( $order_id ): void {
		Automation::print_invoice( $order_id );
	}

	/**
	 * Send the "Your invoice for order #<n>" email with the PDF, once per order, when it is enabled.
	 *
	 * @param \WC_Order $order The order.
	 */
	public static function send_ready( \WC_Order $order ): void {
		if ( '' !== $order->get_meta( self::READY_META ) ) {
			return;
		}
		// Outside the admin WooCommerce's list doesn't have it (see Plugin::boot()); the mailer loads WC_Email.
		$email = WC()->mailer()->get_emails()[ Emails\InvoiceReady::ID ] ?? new Emails\InvoiceReady();
		if ( ! $email->is_enabled() ) {
			return;
		}
		$order->update_meta_data( self::READY_META, time() );
		$order->save();
		$email->trigger( $order->get_id(), $order );
	}

	/**
	 * Add our email to WooCommerce's (woocommerce_email_classes, hooked in the admin), so it is listed under
	 * Settings → Emails.
	 *
	 * @param mixed $emails WooCommerce's email objects, by key.
	 * @return mixed
	 */
	public static function email_classes( $emails ) {
		if ( is_array( $emails ) && class_exists( 'WC_Email' ) ) {
			$emails[ Emails\InvoiceReady::ID ] = new Emails\InvoiceReady();
		}
		return $emails;
	}
}
