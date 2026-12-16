<?php
/**
 * The "Your invoice for order #<n>" email, HTML. Override it in your theme at woocommerce/emails/invoice-ready.php.
 *
 * @package Performant\PdfInvoices
 *
 * @var \WC_Order $order
 * @var string    $email_heading
 * @var string    $account_url
 * @var \WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
?>
<p>
	<?php
	/* translators: %s: the customer's first name. */
	printf( esc_html__( 'Hi %s,', 'performant-pdf-invoices' ), esc_html( $order->get_billing_first_name() ) );
	?>
</p>
<p>
	<?php
	/* translators: %s: the order number. */
	printf( esc_html__( 'The PDF invoice for your order #%s is attached to this email.', 'performant-pdf-invoices' ), esc_html( $order->get_order_number() ) );
	?>
</p>
<p>
	<?php
	printf(
		/* translators: %s: link to My Account. */
		esc_html__( 'You can also download it any time from %s.', 'performant-pdf-invoices' ),
		'<a href="' . esc_url( $account_url ) . '">' . esc_html__( 'your account', 'performant-pdf-invoices' ) . '</a>'
	);
	?>
</p>
<?php
do_action( 'woocommerce_email_footer', $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
