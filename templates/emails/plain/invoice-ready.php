<?php
/**
 * The "Your invoice for order #<n>" email, plain text. Override it in your theme at
 * woocommerce/emails/plain/invoice-ready.php.
 *
 * @package Performant\PdfInvoices
 *
 * @var \WC_Order $order
 * @var string    $email_heading
 * @var string    $account_url
 */

defined( 'ABSPATH' ) || exit;

echo '= ' . esc_html( wp_strip_all_tags( $email_heading ) ) . " =\n\n";

/* translators: %s: the customer's first name. */
echo esc_html( sprintf( __( 'Hi %s,', 'performant-pdf-invoices' ), $order->get_billing_first_name() ) ) . "\n\n";

/* translators: %s: the order number. */
echo esc_html( sprintf( __( 'The PDF invoice for your order #%s is attached to this email.', 'performant-pdf-invoices' ), $order->get_order_number() ) ) . "\n\n";

/* translators: %s: the My Account address. */
echo esc_html( sprintf( __( 'You can also download it any time from your account: %s', 'performant-pdf-invoices' ), $account_url ) ) . "\n";
