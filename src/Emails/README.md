# src/Emails/: our WooCommerce emails

The emails the plugin adds to WooCommerce → Settings → Emails, under `Performant\PdfInvoices\Emails` (design:
[SPEC §7](../../SPEC.md#7-design)). `Background::email_classes()` adds them on `woocommerce_email_classes`, hooked in the
admin only: building one reads its settings, a query no front-end load may make (§8). `Background::send_ready()`
builds the email itself when it sends. Their
templates are in `templates/emails/` and can be overridden in a theme's `woocommerce/emails/` folder.

| Class | What it does | Hooks or public methods | Tests |
| --- | --- | --- | --- |
| `InvoiceReady` | "Your invoice for order #<n>" (`perfpdf_invoice_ready`), the huge order's invoice once printed in the background; enabled by default | `trigger( $order_id, $order )`, `get_content_html()`, `get_content_plain()` | `BackgroundTest` |

PHPUnit tests are in `tests/phpunit/<name>.php`; e2e specs in `tests/e2e/<name>.spec.ts`.
