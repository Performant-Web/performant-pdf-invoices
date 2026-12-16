<?php
/**
 * The "Your invoice for order #<n>" email (#36).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Emails;

/**
 * Sends the customer the invoice of a huge order once it was printed in the background. Listed and switchable under
 * WooCommerce → Settings → Emails, enabled by default; `Automation::attach()` adds the PDF, like any customer email.
 */
final class InvoiceReady extends \WC_Email {

	public const ID = 'perfpdf_invoice_ready';

	/**
	 * Set the email up.
	 */
	public function __construct() {
		$this->id             = self::ID;
		$this->customer_email = true;
		$this->title          = __( 'PDF invoice ready', 'performant-pdf-invoices' );
		$this->description    = __( 'Sent to the customer with the PDF invoice of a large order, once it has been prepared in the background.', 'performant-pdf-invoices' );
		$this->template_base  = PERFPDF_DIR . '/templates/';
		$this->template_html  = 'emails/invoice-ready.php';
		$this->template_plain = 'emails/plain/invoice-ready.php';
		$this->placeholders   = array(
			'{order_number}' => '',
			'{order_date}'   => '',
		);
		parent::__construct();
	}

	/**
	 * The default subject.
	 */
	public function get_default_subject(): string {
		return __( 'Your invoice for order #{order_number}', 'performant-pdf-invoices' );
	}

	/**
	 * The default heading.
	 */
	public function get_default_heading(): string {
		return __( 'Your invoice is ready', 'performant-pdf-invoices' );
	}

	/**
	 * Send it to the order's billing email.
	 *
	 * @param int                 $order_id The order ID.
	 * @param \WC_Order|bool|null $order    The order, when the caller has it.
	 */
	public function trigger( $order_id, $order = false ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$this->setup_locale();
		$this->object                         = $order;
		$this->recipient                      = $order->get_billing_email();
		$this->placeholders['{order_number}'] = $order->get_order_number();
		$this->placeholders['{order_date}']   = wc_format_datetime( $order->get_date_created() );
		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}
		$this->restore_locale();
	}

	/**
	 * The HTML body.
	 */
	public function get_content_html(): string {
		return wc_get_template_html( $this->template_html, $this->template_args(), '', $this->template_base );
	}

	/**
	 * The plain-text body.
	 */
	public function get_content_plain(): string {
		return wc_get_template_html( $this->template_plain, $this->template_args(), '', $this->template_base );
	}

	/**
	 * What the templates get.
	 *
	 * @return array<string, mixed>
	 */
	private function template_args(): array {
		return array(
			'order'         => $this->object,
			'email_heading' => $this->get_heading(),
			'account_url'   => wc_get_page_permalink( 'myaccount' ),
			'sent_to_admin' => false,
			'plain_text'    => 'plain' === $this->get_email_type(),
			'email'         => $this,
		);
	}
}
