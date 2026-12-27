<?php
/**
 * Automatic invoices: issue on the configured statuses and attach to the customer emails (SPEC F1, decision 4).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices;

/**
 * Issues the invoice when an order reaches a configured status and attaches its PDF to the matching customer emails.
 * The order placed at checkout gets its invoice on the confirmation email, unless it is deferred (perfpdf_defer_invoice):
 * then the email says the PDF follows, Action Scheduler prints it and sends it in a follow-up email. A PDF failure never
 * stops or delays an email (Must never 2): the email goes without it, the failure is logged, noted and saved on the
 * order, and Action Scheduler retries the print; a successful retry sends the follow-up email, once. No PDF code runs on
 * a page load (Must never 6). Plugin::boot() hooks the static methods by class name, so this file loads only when one
 * of them runs (SPEC §7).
 */
final class Automation {

	public const PRINT_ACTION = 'perfpdf_print_invoice';

	public const RETRY_ACTION = 'perfpdf_retry_invoice';

	public const GROUP = 'perfpdf';

	public const FAILURE_META = '_perfpdf_failure';

	public const SENT_META = '_perfpdf_invoice_sent';

	public const MAX_ATTEMPTS = 3;

	public const RETRY_DELAY = 5 * MINUTE_IN_SECONDS;

	/**
	 * The customer emails that carry the invoice, with the status each belongs to. `customer_invoice` (the manual
	 * "Order details" email) has none: it carries the invoice whenever the order has one.
	 */
	private const EMAILS = array(
		'customer_processing_order' => 'processing',
		'customer_completed_order'  => 'completed',
		'customer_on_hold_order'    => 'on-hold',
		'customer_invoice'          => '',
		Emails\InvoiceReady::ID     => '',
	);

	/**
	 * Temporary attachment files of this request, deleted once the email is sent.
	 *
	 * @var string[]
	 */
	private static array $temp_files = array();

	/**
	 * Orders whose invoice was deferred in this request, by ID.
	 *
	 * @var array<int, true>
	 */
	private static array $deferred = array();

	/**
	 * Whether this request placed an order, through the classic or the Store API checkout.
	 */
	public static function placing_order(): bool {
		return did_action( 'woocommerce_checkout_order_processed' ) || did_action( 'woocommerce_store_api_checkout_order_processed' );
	}

	/**
	 * Whether this is a front-end page load (the shop, cart, the checkout page, order-received), where no PDF code runs.
	 * The request that places the order is not one, even when the classic checkout posts the page without JavaScript.
	 */
	public static function on_page_load(): bool {
		if ( self::placing_order() ) {
			return false;
		}
		$rest = defined( 'REST_REQUEST' ) && REST_REQUEST;
		$cli  = defined( 'WP_CLI' ) && WP_CLI;
		return ! is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() && ! $rest && ! $cli;
	}

	/**
	 * Issue the invoice when the new status is one of the configured ones. When it is deferred, queue its print.
	 *
	 * @param mixed $order_id The order ID.
	 * @param mixed $from     The old status.
	 * @param mixed $to       The new status.
	 * @param mixed $order    The order.
	 */
	public static function status_changed( $order_id, $from, $to, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! self::invoices_on( (string) $to ) ) {
			return;
		}
		try {
			if ( null !== self::issue( $order ) && ( self::deferred( $order ) || self::on_page_load() ) ) {
				self::queue_print( $order );
			}
		} catch ( \Throwable $e ) {
			// A status change, the checkout's included, never fails because of us (P2).
			self::log( $order, $e->getMessage() );
		}
	}

	/**
	 * Add the invoice's PDF to a matching customer email. Any failure leaves the attachments as they were.
	 *
	 * @param mixed $attachments The email's attachments.
	 * @param mixed $email_id    The email's ID.
	 * @param mixed $order       The email's object.
	 * @param mixed $email       The email.
	 * @return mixed
	 */
	public static function attach( $attachments, $email_id = '', $order = null, $email = null ) {
		unset( $email );
		if ( ! is_array( $attachments ) || ! $order instanceof \WC_Order || ! is_string( $email_id ) || ! array_key_exists( $email_id, self::EMAILS ) ) {
			return $attachments;
		}
		try {
			if ( self::on_page_load() || self::deferred( $order ) ) {
				return $attachments;
			}
			$file = self::attachment( $order, $email_id );
			if ( null !== $file ) {
				$attachments[] = $file;
			}
		} catch ( \Throwable $e ) {
			/* translators: %s: why the PDF could not be attached. */
			self::fail( $order, $e->getMessage(), __( 'PDF invoice could not be attached: %s.', 'performant-pdf-invoices' ) );
		}
		return $attachments;
	}

	/**
	 * The one line a deferred invoice's email carries (woocommerce_email_order_details, before the order table).
	 *
	 * @param mixed $order         The email's order.
	 * @param mixed $sent_to_admin Whether it goes to the shop.
	 * @param mixed $plain_text    Whether it is the plain-text version.
	 * @param mixed $email         The email.
	 */
	public static function deferred_notice( $order, $sent_to_admin = false, $plain_text = false, $email = null ): void {
		$id = $email instanceof \WC_Email ? $email->id : '';
		if ( $sent_to_admin || ! $order instanceof \WC_Order || ! isset( self::EMAILS[ $id ] ) || ! self::deferred( $order ) ) {
			return;
		}
		$line = __( 'Your PDF invoice will be sent in a separate email.', 'performant-pdf-invoices' );
		if ( $plain_text ) {
			echo esc_html( $line ) . "\n\n";
			return;
		}
		echo '<p>' . esc_html( $line ) . '</p>';
	}

	/**
	 * The background print of a deferred invoice; once printed, it goes to the customer in a follow-up email.
	 *
	 * @param mixed $order_id The order ID.
	 * @throws \RuntimeException Caught here: a print that gave no PDF.
	 */
	public static function print_invoice( $order_id ): void {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		try {
			$pdf = self::invoice_pdf( $order );
			if ( is_wp_error( $pdf ) ) {
				throw new \RuntimeException( $pdf->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output.
			}
			/* translators: %s: the invoice number, as printed. */
			$order->add_order_note( sprintf( __( 'PDF invoice %s printed.', 'performant-pdf-invoices' ), self::number( $order ) ) );
			self::send( $order );
		} catch ( \Throwable $e ) {
			/* translators: %s: why the PDF could not be printed. */
			self::fail( $order, $e->getMessage(), __( 'PDF invoice could not be printed: %s.', 'performant-pdf-invoices' ) );
		}
	}

	/**
	 * Print the PDF again after a failure; on success the customer gets it in the follow-up email, once. After the last
	 * attempt it waits for the Status tab.
	 *
	 * @param mixed $order_id The order ID.
	 * @param mixed $attempt  Which attempt this is, from 1.
	 */
	public static function retry( $order_id, $attempt = 1 ): void {
		$order   = wc_get_order( absint( $order_id ) );
		$attempt = max( 1, absint( $attempt ) );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		try {
			$pdf   = self::invoice_pdf( $order );
			$cause = is_wp_error( $pdf ) ? $pdf->get_error_message() : null;
		} catch ( \Throwable $e ) {
			$cause = $e->getMessage();
		}

		if ( null === $cause ) {
			$order->delete_meta_data( self::FAILURE_META );
			$order->save();
			/* translators: %s: the invoice number, as printed. */
			$order->add_order_note( sprintf( __( 'PDF invoice %s printed on retry.', 'performant-pdf-invoices' ), self::number( $order ) ) );
			self::send( $order );
			return;
		}

		self::log( $order, $cause );
		self::save_failure( $order, $cause, $attempt );
		if ( $attempt < self::MAX_ATTEMPTS ) {
			self::schedule_retry( $order, $attempt + 1 );
		}
	}

	/**
	 * Whether the order's invoice is printed in the background instead of in this request. Only the request that places
	 * the order defers; the choice is made before the email is built and kept for the request.
	 *
	 * @param \WC_Order $order The order.
	 */
	private static function deferred( \WC_Order $order ): bool {
		if ( ! self::placing_order() ) {
			return false;
		}
		if ( isset( self::$deferred[ $order->get_id() ] ) ) {
			return true;
		}
		/**
		 * Whether to print this order's invoice in the background and send it in a follow-up email.
		 *
		 * @param bool      $defer The "Make checkout invoices in the background" setting (off by default), or this
		 *                         site's recent prints being over budget (PrintTimes::slow()).
		 * @param \WC_Order $order The order being placed.
		 */
		$defer = (bool) Settings::get()['background_invoices'] || PrintTimes::slow();
		if ( ! apply_filters( 'perfpdf_defer_invoice', $defer, $order ) ) {
			return false;
		}
		self::$deferred[ $order->get_id() ] = true;
		return true;
	}

	/**
	 * Queue the background print, one per order (Action Scheduler's `unique` flag ignores the arguments).
	 *
	 * @param \WC_Order $order The order.
	 */
	private static function queue_print( \WC_Order $order ): void {
		$args = array( $order->get_id() );
		if ( function_exists( 'as_enqueue_async_action' ) && false === as_next_scheduled_action( self::PRINT_ACTION, $args, self::GROUP ) ) {
			as_enqueue_async_action( self::PRINT_ACTION, $args, self::GROUP );
		}
	}

	/**
	 * Send the invoice in WooCommerce's "Order details" email, which attaches it, once per order; a huge invoice goes
	 * in our "Your invoice for order #<n>" email instead (Background).
	 *
	 * @param \WC_Order $order The order.
	 */
	private static function send( \WC_Order $order ): void {
		$record = Documents::get( $order );
		if ( null !== $record && Background::too_large( $record ) ) {
			Background::send_ready( $order );
			return;
		}
		if ( '' !== $order->get_meta( self::SENT_META ) ) {
			return;
		}
		$order->update_meta_data( self::SENT_META, time() );
		$order->save();
		$emails = WC()->mailer()->get_emails();
		if ( isset( $emails['WC_Email_Customer_Invoice'] ) ) {
			$emails['WC_Email_Customer_Invoice']->trigger( $order->get_id(), $order );
		}
	}

	/**
	 * The invoice's PDF; when it had to be printed (not read from a kept file), the print's time goes to PrintTimes.
	 *
	 * @param \WC_Order $order The order.
	 * @return string|\WP_Error
	 */
	private static function invoice_pdf( \WC_Order $order ) {
		Storage::take_print_ms();
		try {
			return Storage::invoice_pdf( $order );
		} finally {
			$ms = Storage::take_print_ms();
			if ( null !== $ms ) {
				PrintTimes::record( $ms );
			}
		}
	}

	/**
	 * Delete this request's temporary attachment files.
	 */
	public static function clean_up(): void {
		foreach ( self::$temp_files as $file ) {
			wp_delete_file( $file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- our own empty temporary folder.
			@rmdir( dirname( $file ) );
		}
		self::$temp_files = array();
	}

	/**
	 * The attachment's path, or null when this email carries no invoice. A huge invoice is never printed for an email
	 * but in the background, then sent in its own email (Background).
	 *
	 * @param \WC_Order $order    The order.
	 * @param string    $email_id The email's ID, a key of EMAILS.
	 * @return string|null
	 * @throws \RuntimeException When the PDF can't be made or written.
	 */
	private static function attachment( \WC_Order $order, string $email_id ): ?string {
		$status = self::EMAILS[ $email_id ];
		if ( '' !== $status ) {
			// The status's emails go out before woocommerce_order_status_changed, so the invoice may not exist yet.
			$record = self::invoices_on( $status ) ? self::issue( $order ) : null;
		} else {
			$record = Documents::get( $order );
		}
		if ( null === $record ) {
			return null;
		}
		if ( Emails\InvoiceReady::ID !== $email_id && Background::too_large( $record ) ) {
			Background::defer( $order );
			return null;
		}

		$pdf = self::invoice_pdf( $order );
		if ( is_wp_error( $pdf ) ) {
			throw new \RuntimeException( $pdf->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output.
		}
		return self::temp_file( $order, $pdf );
	}

	/**
	 * Write the PDF to a temporary file named invoice-<number>.pdf, deleted once the email is sent.
	 *
	 * @param \WC_Order $order The order.
	 * @param string    $pdf   The PDF's bytes.
	 * @throws \RuntimeException When it can't be written.
	 */
	private static function temp_file( \WC_Order $order, string $pdf ): string {
		return self::write_temp( self::file_name( $order, 'pdf' ), $pdf );
	}

	/**
	 * The attachment's file name for the order's invoice: invoice-<number>.<extension>.
	 *
	 * @param \WC_Order $order     The order.
	 * @param string    $extension The extension, without the dot.
	 */
	public static function file_name( \WC_Order $order, string $extension ): string {
		return sanitize_file_name( 'invoice-' . self::number( $order ) . '.' . $extension );
	}

	/**
	 * Write bytes to a temporary file of this request, removed on wp_mail_succeeded, wp_mail_failed or shutdown.
	 *
	 * @param string $name  The file name.
	 * @param string $bytes The content.
	 * @throws \RuntimeException When it can't be written.
	 */
	public static function write_temp( string $name, string $bytes ): string {
		$dir = trailingslashit( get_temp_dir() ) . 'perfpdf-' . wp_generate_password( 16, false );
		if ( ! wp_mkdir_p( $dir ) ) {
			throw new \RuntimeException( 'the temporary folder could not be created.' );
		}
		$file = $dir . '/' . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- a local temporary file; the failure is handled.
		if ( strlen( $bytes ) !== @file_put_contents( $file, $bytes ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- our own temporary folder.
			@rmdir( $dir );
			throw new \RuntimeException( 'the temporary file could not be written.' );
		}
		if ( array() === self::$temp_files ) {
			// Hooked only now, so a request that attaches nothing never loads this class for them.
			add_action( 'wp_mail_succeeded', array( self::class, 'clean_up' ) );
			add_action( 'wp_mail_failed', array( self::class, 'clean_up' ) );
			add_action( 'shutdown', array( self::class, 'clean_up' ) );
		}
		self::$temp_files[] = $file;
		return $file;
	}

	/**
	 * Issue the order's invoice; note why on failure, and that it was issued the first time it is.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string, mixed>|null The record, or null when there is none.
	 */
	private static function issue( \WC_Order $order ): ?array {
		// Only the request that creates the record notes it: later emails and statuses find it and stay quiet.
		$had_record = null !== Documents::get( $order );
		$record     = Documents::issue( $order );
		if ( is_wp_error( $record ) ) {
			/* translators: %s: why the invoice was not created. */
			$order->add_order_note( sprintf( __( 'PDF invoice not created: %s', 'performant-pdf-invoices' ), $record->get_error_message() ) );
			return null;
		}
		if ( ! $had_record ) {
			/* translators: %s: the invoice number, as printed. Same string as Admin\OrderActions. */
			$order->add_order_note( sprintf( __( 'PDF invoice %s issued.', 'performant-pdf-invoices' ), $record['formatted'] ) );
		}
		return $record;
	}

	/**
	 * Whether the settings issue the invoice on this status.
	 *
	 * @param string $status The status, without `wc-`.
	 */
	private static function invoices_on( string $status ): bool {
		return in_array( preg_replace( '/^wc-/', '', $status ), (array) Settings::get()['invoice_statuses'], true );
	}

	/**
	 * Log, note and save the failure, and schedule the first retry.
	 *
	 * @param \WC_Order $order  The order.
	 * @param string    $cause  What went wrong.
	 * @param string    $format The order note, with the cause.
	 */
	private static function fail( \WC_Order $order, string $cause, string $format ): void {
		try {
			self::log( $order, $cause );
			$order->add_order_note( sprintf( $format, rtrim( $cause, '.' ) ) );
			self::save_failure( $order, $cause, 0 );
			self::schedule_retry( $order, 1 );
		} catch ( \Throwable $e ) {
			// Recording the failure must not stop the email either.
			unset( $e );
		}
	}

	/**
	 * Save the failure on the order, for the status screen.
	 *
	 * @param \WC_Order $order    The order.
	 * @param string    $cause    What went wrong.
	 * @param int       $attempts Retries made so far.
	 */
	private static function save_failure( \WC_Order $order, string $cause, int $attempts ): void {
		$order->update_meta_data(
			self::FAILURE_META,
			array(
				'cause'    => $cause,
				'time'     => time(),
				'attempts' => $attempts,
			)
		);
		$order->save();
	}

	/**
	 * Schedule a retry RETRY_DELAY from now (STANDARDS §4.4).
	 *
	 * @param \WC_Order $order   The order.
	 * @param int       $attempt Which attempt it will be.
	 */
	private static function schedule_retry( \WC_Order $order, int $attempt ): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + self::RETRY_DELAY, self::RETRY_ACTION, array( $order->get_id(), $attempt ), self::GROUP );
		}
	}

	/**
	 * The invoice number as printed, or an empty string.
	 *
	 * @param \WC_Order $order The order.
	 */
	private static function number( \WC_Order $order ): string {
		return (string) ( Documents::get( $order )['formatted'] ?? '' );
	}

	/**
	 * Log a failure to WooCommerce's log.
	 *
	 * @param \WC_Order $order The order.
	 * @param string    $cause What went wrong.
	 */
	private static function log( \WC_Order $order, string $cause ): void {
		wc_get_logger()->error( sprintf( 'Could not attach or print the PDF invoice for order %d: %s', $order->get_id(), $cause ), array( 'source' => Storage::DIR ) );
	}
}
