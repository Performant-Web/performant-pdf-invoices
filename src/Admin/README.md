# src/Admin/: the admin screens

Everything a store manager sees in wp-admin, under `Performant\PdfInvoices\Admin` (design:
[SPEC §7](../../SPEC.md#7-design)). `Plugin::boot()` registers these only when `is_admin()`, so none of them loads
on a front-end page. WooCommerce → PDF Invoices (`SettingsScreen`, `manage_woocommerce`) has three tabs: Settings
(`SettingsFields` through the Settings API, saved by `Settings::sanitize()`), Status (`StatusChecks`, then
`StatusFailures` with `RetryAction`'s Retry buttons, `StatusQueue`, `TestPdf`'s button, the Fonts table, then `StatusScreen`'s list of issued invoices) and Support (`SupportScreen`
prints `Diagnostics::text()`). On the order screen, `OrderActions` issues an invoice through `Documents::issue()`
and `OrderBox` shows it with its `Download` link. On the orders list, `BulkActions` prints the selected orders'
invoices or packing slips as one PDF. `SiteHealthInfo` adds the diagnostics to Site Health → Info.
None of them loads PDF code except `TestPdf`, `RetryAction` and `BulkActions` (on their own requests) and the Fonts table.

| Class | What it does | Hooks or public methods | Tests |
| --- | --- | --- | --- |
| `SettingsScreen` | The WooCommerce → PDF Invoices page and its tabs | `register()` (`admin_menu`, `admin_init`, `admin_enqueue_scripts`), `add_page()`, `register_setting()`, `enqueue()`, `render()`, `url()`, `current_tab()` | `SettingsScreenTest`; e2e `settings`, `admin-visual` |
| `SettingsFields` | The Settings tab's fields and their markup | `all()`, `render()` | `SettingsScreenTest`; e2e `settings` |
| `StatusScreen` | The Status tab: every issued invoice, 20 a page, from its snapshot | `render()`, `intact()` | `StatusScreenTest`; e2e `status`, `large` |
| `StatusChecks` | The Checks section at the top of the Status tab, from `Checks::run()` | `render()` | `ChecksTest`; e2e `status` |
| `StatusFailures` | The Status tab's Failures section: orders with `_perfpdf_failure`, newest first, 20 a page, with cause, time, attempts and a Retry button | `render()`, `row()`, `failed()` | `StatusScreenTest`; e2e `status-failures` |
| `StatusQueue` | The Status tab's "Waiting to be made in the background" section: pending `perfpdf` Action Scheduler actions, oldest first, 50 at most; those more than 10 minutes late get a warning with the cause, the fix and a "Learn more" link | `render()` | `StatusQueueTest`; e2e `status` |
| `RetryAction` | Retry for a failed invoice PDF (`admin_post_perfpdf_retry`, hooked by class name): prints it again, clears the failure, emails no one | `button()`, `notice()`, `handle()`, `response()`, `nonce_action()` | `RetryActionTest`; e2e `status-failures` |
| `TestPdf` | "Print a test PDF": prints `Sample::document()` (`admin_post_perfpdf_test_pdf`) | `register()`, `render()`, `notice()`, `handle()`, `response()` | `TestPdfTest`; e2e `status-test-pdf` |
| `SupportScreen` | The Support tab: the diagnostics textarea and its Copy button | `render()`, `enqueue()` | `SupportScreenTest`; e2e `support` |
| `SiteHealthInfo` | Our section in Site Health → Info (`debug_information`) | `register()`, `add()` | `SiteHealthInfoTest` |
| `OrderActions` | "Create PDF invoice" in the order screen's Order actions | `register()` (`woocommerce_order_actions`, `woocommerce_order_action_perfpdf_create_invoice`), `add()`, `create()` | `DocumentsTest`; e2e `order-invoice` |
| `OrderBox` | The order screen's "PDF documents" box (HPOS and legacy) | `register()` (`add_meta_boxes`), `add()`, `render()` | `OrderBoxTest`; e2e `order-invoice` |
| `BulkActions` | "PDF invoices" and "PDF packing slips" on the orders list (HPOS and legacy): one PDF from the records' snapshots, at most 50 orders | `register()` (`bulk_actions-*`, `handle_bulk_actions-*`, `admin_notices`), `add()`, `handle()`, `response()`, `combine()`, `notice()` | `BulkActionsTest`; e2e `bulk` |

PHPUnit tests are in `tests/phpunit/<name>.php`; e2e specs in `tests/e2e/<name>.spec.ts`.
