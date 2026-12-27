# src/: the plugin's components

The product code, one class per file under `Performant\PdfInvoices` (design: [SPEC §7](../SPEC.md#7-design)).
`Plugin::boot()` hooks everything up; nothing here loads the PDF libraries on a front-end page load. An invoice is
made like this: an order reaching one of the invoice statuses (`Automation`), or "Create PDF invoice" in the order
screen's Order actions, builds the snapshot with `DocumentData::from_order()`; `Documents::issue()` takes a number from `Sequence` (formatted by
`NumberFormat`) and saves the record once; when someone downloads it (`Download`, `Account`),
`Storage::invoice_pdf()` gives the bytes, printing them from the record with `Template::html()` and
`Pdf::render()` the first time. Admin screens are in [`Admin/`](Admin/README.md), our WooCommerce email in [`Emails/`](Emails/README.md); the shared Copy diagnostics block
is in [`Diagnostics/`](Diagnostics/README.md).

| Class | What it does | Hooks or public methods | Tests |
| --- | --- | --- | --- |
| `Plugin` | Boots the plugin, creates the sequence table on activation and upgrade, declares WooCommerce compatibility | `boot()`, `activate()`, `initialize_site()`, `maybe_upgrade()`, `settings_autoload()` (`wp_default_autoload_value`), `declare_compatibility()` (`before_woocommerce_init`; not on a front-end page load, `declares_compatibility()`) | `PluginLoadsTest`, `MultisiteActivationTest`, `CompatibilityTest`; e2e `smoke`, `org/frontend-zero` |
| `Requirements` | Checks PHP, WordPress and WooCommerce versions before booting; else an admin notice | `are_met()`, `woocommerce_is_met()`, `boot()`, `boot_if_met()`, `render_notice()` (`admin_notices`) | `RequirementsTest`, `CompatibilityTest` |
| `Autoloader` | Loads `Performant\PdfInvoices` classes from `src/` | `register()` | every test (loaded by the bootstrap); e2e `org/frontend-zero` |
| `Settings` | Every choice in the `perfpdf_settings` option, never autoloaded | `defaults()`, `get()`, `shop()`, `sanitize()`, `statuses()` | `SettingsTest`, `SettingsScreenTest`; e2e `settings` |
| `Sequence` | The gap-free numbering table, one row per sequence | `install()`, `maybe_install()`, `next()`, `peek()`, `all()`, `raise_to()` | `SequenceTest` |
| `SequenceUnavailable` | Thrown when the numbering table is missing, so nothing is issued | (exception) | `SequenceTest` |
| `NumberFormat` | Prints a number with prefix, suffix, padding and date tokens; names the sequence | `format()`, `sequence_name()` | `NumberFormatTest` |
| `DocumentData` | The version-1 snapshot of an order that templates read (`perfpdf_document_data`) | `from_order()` | `DocumentDataTest`, `TemplateContractTest` |
| `TaxSummary` | The invoice's tax rows per rate, from the order as issued (no PDF code) | `from_order()`, `line_rates()` | `TaxSummaryTest`, `DocumentDataTest` |
| `Template` | Builds the HTML from the snapshot alone; finds theme overrides (`perfpdf_template_path`) | `html()`, `path()`, `version()` | `TemplateTest`, `TemplateContractTest` |
| `Pdf` | The only code that loads Dompdf; HTML to PDF bytes | `render()`, `last_stats()` | `PdfTest`, `PdfMetadataTest`, `PrintQualityTest`; e2e `visual` |
| `PdfFailed` | Thrown by `Pdf::render()`, the engine's error as `previous` | (exception) | `PdfTest` |
| `Documents` | Issues an order's invoice record exactly once, and reads it | `issue()`, `get()` | `DocumentsTest`; e2e `order-invoice` |
| `PackingSlips` | Gives an order its packing slip record (no number) on the configured statuses or on request, and prints it from the snapshot | `status_changed()` (`woocommerce_order_status_changed`), `create()`, `update()`, `get()`, `pdf()` | `PackingSlipsTest`, `PlaceOrderBudgetTest`; e2e `packing-slip` |
| `Storage` | The issued invoice's PDF bytes, from the stored file or the snapshot; paper size (the setting, `perfpdf_paper_size`) | `invoice_pdf()`, `keep_invoice()`, `paper()`, `automatic_paper()`, `invoice_file()`, `base_dir()`, `take_print_ms()` | `StorageTest` |
| `Automation` | Issues the invoice on the configured statuses and attaches it to the customer emails, the confirmation email at checkout included; deferred invoices and successful retries follow in a separate email; a failure never stops an email | `status_changed()` (`woocommerce_order_status_changed`), `attach()` (`woocommerce_email_attachments`), `deferred_notice()` (`woocommerce_email_order_details`), `print_invoice()` (`perfpdf_print_invoice`), `retry()` (`perfpdf_retry_invoice`), `on_page_load()`, `placing_order()`, `clean_up()` | `AutomationTest`; e2e `order-invoice` |
| `PrintTimes` | The last 5 invoice print times (`perfpdf_print_times`, not autoloaded); slow when 3+ and their median is over 300 ms (`perfpdf_defer_after_ms`) | `record()`, `all()`, `median()`, `slow()` | `PrintTimesTest` |
| `Background` | Huge invoices (over 200 lines, `perfpdf_background_line_threshold`): no PDF on the email, printed by Action Scheduler and sent in the "invoice ready" email, once | `too_large()`, `defer()`, `run()` (`perfpdf_print_in_background`), `send_ready()`, `email_classes()` (`woocommerce_email_classes`) | `BackgroundTest` |
| `Retention` | Keeps an invoice's PDF when its order is permanently deleted | `register()`, `order_deleted()`, `post_deleted()` | `RetentionTest` |
| `PrivacyExporter` | Adds an order's invoice and packing-slip rows to WooCommerce's personal-data export, from the snapshots; suggests the policy text | `add_to_order()` (`woocommerce_privacy_export_order_personal_data`), `suggest_policy()` (`admin_init`) | `PrivacyExporterTest` |
| `PrivacyEraser` | On a personal-data erasure that removes order data, retains the invoice unchanged (reported as retained) and anonymises the packing slip's snapshot, its hash recomputed | `register()` (`wp_privacy_personal_data_erasers`), `erase()`, `order_data_removed()` (`woocommerce_privacy_remove_order_personal_data`) | `PrivacyEraserTest` |
| `Refunds` | Marks an invoice as (partly) refunded in separate meta, never the record | `mark()` (`woocommerce_order_refunded`), `unmark()` (`woocommerce_refund_deleted`), `marks()`, `label()` | `RefundsTest` |
| `Download` | The signed `admin-post.php` URL that serves a PDF to staff or the order's customer | `register()`, `url()`, `handle()`, `response()`, `may_download()` | `DownloadTest`; e2e `download` |
| `Account` | The "Invoice" button and link in My Account | `register()`, `actions()`, `link()` | `DownloadTest`; e2e `download` |
| `Sample` | The fixed document behind "Print a test PDF"; takes no number | `document()` | `SampleTest`; e2e `status-test-pdf` |
| `Fonts` | Which scripts the bundled fonts cover, for the Status tab | `files()`, `labels()`, `coverage()` | `FontsTest` |
| `Rtl` | Right-to-left text before Dompdf: Arabic letters joined, Hebrew and Arabic runs put in visual order | `html()`, `line()`, `shape()` | `RtlTest`; e2e `rtl` |
| `Rtl\Shaping` | Arabic letters in their joined presentation forms, lam-alef as one ligature (used by `Rtl`) | `shape()` | `RtlTest` |
| `Rtl\Order` | One line of text in visual order: right-to-left runs, numbers, neutrals and mirrored brackets (used by `Rtl`) | `line()`, `has_rtl_letters()` | `RtlTest`; e2e `rtl` |
| `Checks` | What stops or degrades PDF invoices, each `pass`, `warn` or `fail` | `run()`, `problems()`, `php_extensions()` | `ChecksTest`; e2e `status` |
| `Diagnostics` | The plugin's Copy diagnostics block and its Site Health sections | `text()`, `sections()` | `DiagnosticsTest`; e2e `support` |

PHPUnit tests are in `tests/phpunit/<name>.php`; e2e specs in `tests/e2e/<name>.spec.ts`.
