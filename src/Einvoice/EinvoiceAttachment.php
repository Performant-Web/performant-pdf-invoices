<?php
/**
 * The e-invoice XML on the invoice email (SPEC §12 F11).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Einvoice;

use Performant\PdfInvoices\Automation;
use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Settings;

/**
 * Adds invoice-<number>.xml after the PDF to every email that already carries this order's invoice PDF, when the
 * setting is on. Any failure leaves the email with the PDF only, logged and noted (Must never 2). Plugin::boot()
 * hooks it by class name, so with the setting off no other Einvoice file loads.
 */
final class EinvoiceAttachment {

	/**
	 * Add the XML to an email that carries the invoice PDF.
	 *
	 * @param mixed $attachments The email's attachments.
	 * @param mixed $email_id    The email's ID.
	 * @param mixed $order       The email's object.
	 * @param mixed $email       The email.
	 * @return mixed
	 */
	public static function attach( $attachments, $email_id = '', $order = null, $email = null ) {
		unset( $email_id, $email );
		if ( empty( Settings::get()['attach_einvoice'] ) || ! is_array( $attachments ) || ! $order instanceof \WC_Order ) {
			return $attachments;
		}
		try {
			$record = Documents::get( $order );
			if ( null === $record || ! self::has_pdf( $attachments, Automation::file_name( $order, 'pdf' ) ) ) {
				return $attachments;
			}
			$attachments[] = self::write( $order, $record );
		} catch ( EinvoiceUnavailable $e ) {
			self::note( $order, __( 'E-invoice not attached: this invoice was issued before version 0.2.', 'performant-pdf-invoices' ) );
		} catch ( \Throwable $e ) {
			self::fail( $order, $e->getMessage() );
		}
		return $attachments;
	}

	/**
	 * Build, check and write the XML.
	 *
	 * @param \WC_Order            $order  The order.
	 * @param array<string, mixed> $record The invoice record.
	 * @throws \RuntimeException When a rule fails or the file can't be written.
	 */
	private static function write( \WC_Order $order, array $record ): string {
		$xml      = UblInvoice::xml( $record );
		$failures = UblRules::check( $xml );
		if ( array() !== $failures ) {
			throw new \RuntimeException( implode( '; ', $failures ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output.
		}
		return Automation::write_temp( Automation::file_name( $order, 'xml' ), $xml );
	}

	/**
	 * Whether the list holds the invoice PDF by its file name.
	 *
	 * @param array<mixed> $attachments The attachments.
	 * @param string       $name        The PDF's file name.
	 */
	private static function has_pdf( array $attachments, string $name ): bool {
		foreach ( $attachments as $path ) {
			if ( is_string( $path ) && basename( $path ) === $name ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Log and note a failure.
	 *
	 * @param \WC_Order $order The order.
	 * @param string    $cause What went wrong.
	 */
	private static function fail( \WC_Order $order, string $cause ): void {
		try {
			wc_get_logger()->error( sprintf( 'Could not attach the e-invoice for order %d: %s', $order->get_id(), $cause ), array( 'source' => 'performant-pdf-invoices' ) );
			/* translators: %s: why the e-invoice could not be attached. */
			self::note( $order, sprintf( __( 'E-invoice not attached: %s', 'performant-pdf-invoices' ), $cause ) );
		} catch ( \Throwable $e ) {
			unset( $e ); // Recording the failure must not stop the email either.
		}
	}

	/**
	 * Add a private note unless the order already has one with this text.
	 *
	 * @param \WC_Order $order The order.
	 * @param string    $text  The note.
	 */
	private static function note( \WC_Order $order, string $text ): void {
		// WooCommerce's own function; the stubs PHPStan loads lack it.
		$notes = wc_get_order_notes( // @phpstan-ignore function.notFound
			array(
				'order_id' => $order->get_id(),
				'type'     => 'internal',
			)
		);
		foreach ( $notes as $note ) {
			if ( $note->content === $text ) {
				return;
			}
		}
		try {
			$order->add_order_note( $text );
		} catch ( \Throwable $e ) {
			unset( $e ); // A note never stops the email.
		}
	}
}
