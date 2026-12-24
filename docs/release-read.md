# Release read: v0.1 against SPEC

Read on 2026-12-24 at commit `0f88cf8`, for issue #201. This is one pass by one reader; it is not an audit.

## What was read

`src/` (all files), `uninstall.php` and `performant-pdf-invoices.php`, against SPEC §5 (Must never), §6 (F1 to F7) and the parity table. The read was targeted: the request handlers, the SQL, uninstall and the paths each "Must never" line depends on were read in full. The Dompdf layer, the RTL shaping code and the template files were read for how they are called, not line by line.

## Must never

| # | Line | What proves it |
| --- | --- | --- |
| 1 | No change to an issued invoice | `Documents::issue()` writes the record once; `DocumentsTest` (`test_a_failed_save_takes_no_number_and_leaves_no_record` and the issue-once tests); `StorageTest` (hash check; a record that no longer matches its hash returns an error, `Download::response()` answers 500); `RefundsTest` (a refund adds a marker, the invoice stays). |
| 2 | An order email is never blocked by a failed PDF | `AutomationTest::test_a_failed_pdf_still_sends_the_email_and_records_the_failure`, `test_a_thrown_error_still_sends_the_email`, `test_after_three_failed_retries_none_is_scheduled`; `BackgroundTest::test_a_failing_print_follows_the_failure_path_and_sends_nothing`. |
| 3 | A documented template override keeps working | `TemplateContractTest`, `TemplateDocsTest`. |
| 4 | No text as boxes | `FontsTest::test_a_character_no_font_has_is_logged_once_and_the_pdf_still_prints`, `test_every_script_is_covered_with_the_fallback_font`; `PdfTest::test_every_font_is_embedded`; `PdfToolchainTest::test_every_font_is_embedded`; `RtlTest`. |
| 5 | No gap or reused invoice number | `SequenceTest::test_parallel_processes_take_every_number_once_with_no_gap`; the number is taken by `UPDATE ... LAST_INSERT_ID(n+1)` in `Sequence` (`src/Sequence.php`), not `MAX()+1`; `DocumentsTest::test_a_failed_save_takes_no_number_and_leaves_no_record`. |
| 6 | No PDF code on page loads | `PdfTest::test_a_front_page_load_does_not_load_the_libraries`; `AutomationTest::test_no_pdf_code_on_a_page_load_but_the_order_placing_request_is_not_one`; `OrderBoxTest::test_rendering_the_box_loads_no_pdf_code`; `PluginLoadsTest::test_boot_on_a_front_end_request_runs_no_query`; `PlaceOrderBudgetTest`, `PrintBudgetTest`. Code read: the libraries are required only in `Pdf`. |

## Parity table (v0.1 rows)

| Row | What proves it |
| --- | --- |
| Invoice and packing slip downloadable from the order screen | `DownloadTest::test_the_order_box_shows_the_invoice_and_its_link`, `PackingSlipsTest::test_the_order_box_shows_the_packing_slip_or_says_there_is_none`; seen by hand (below). |
| Invoice attached to chosen emails | `AutomationTest::test_the_order_details_email_attaches_the_invoice_and_refund_cancel_failed_never_do`, `test_the_order_placed_at_checkout_gets_the_invoice_on_its_confirmation_email`; `PackingSlipsTest::test_no_woocommerce_email_carries_a_packing_slip`. |
| Bulk invoices and packing slips | `BulkActionsTest::test_three_invoices_print_in_the_lists_order_each_on_its_own_page`; `tests/e2e/bulk.spec.ts`. Not used by hand. |
| Sequential invoice numbers, gap-free | `SequenceTest`, see Must never 5. |
| One template, HTML and CSS customisable | `TemplateTest`, `TemplateContractTest`. |
| Letter or A4 | `SettingsTest`, `PrintQualityTest::test_page_size_margins_and_no_images`; the setting was seen at 390 px. |
| Logo, shop data, footer | `SettingsScreenTest`, `DocumentDataTest`; the fields were seen at 390 px. |
| Customers download from My Account | `DownloadTest` (`may_download()`: the logged-in customer who placed the order, invoice only). Not used by hand: no customer account was made. |
| Arabic, right-to-left, CJK built in | `RtlTest`, `PrintQualityTest::test_the_text_reads_in_order_with_embedded_fonts`, `tests/e2e/rtl.spec.ts`. |

Rows marked "later" in the table (e-invoices, Peppol, tax summary) are not in v0.1 and were not checked.

## Security look

Every route and handler found by grep over `src/`; there is no REST route and no WP-CLI command.

| Entry | Capability | Nonce | Input | Output |
| --- | --- | --- | --- | --- |
| `admin_post[_nopriv]_perfpdf_download` (`Download`) | logged in, then `edit_shop_orders`, or the customer of that order for the invoice only | per order and type, checked | `absint`, `sanitize_key` | PDF bytes with `nosniff`, `private, no-store`; messages through `esc_html` |
| `admin_post_perfpdf_retry` (`RetryAction`) | `manage_woocommerce` | per order, checked, POST | `absint` | notice |
| `admin_post` test PDF (`TestPdf`) | `manage_woocommerce` | checked, POST | none | PDF |
| Bulk actions (`BulkActions`) | `edit_shop_orders` | core's bulk-action nonce on the list | IDs capped at 50 | PDF or notice |
| Settings (`SettingsScreen`, `Settings`) | `manage_woocommerce` (the screen; `options.php` capability is lowered to match), Settings API | Settings API nonce | sanitised in `Settings` | escaped on print |
| Status and Support tabs | `manage_woocommerce` | read-only; `$_GET` values go through `absint` and `sanitize_key` | | |

SQL: every query that takes a value uses `$wpdb->prepare()`. The ones built from a table name (`Sequence`, `uninstall.php`) use `$wpdb->prefix` only. Unknown or foreign orders answer 403 like someone else's order, so the route does not say which orders exist. Multisite: `MultisiteActivationTest`, and the gate runs PHPUnit on multisite. Not tested by hand.

## Used by hand

Dev site (WordPress 7.2, WooCommerce 11.4.1, Chrome through DevTools; no Playwright script was written, and no mail server exists, so order emails fail to send with "Could not instantiate mail function" in the order notes. The failure is the sandbox's, not the plugin's).

Content made: one product, one guest order (Ana Müller, Berlin, 2 × $49.50, processing).

| Flow | 1280 px | 390 px |
| --- | --- | --- |
| Order reaches Processing | Invoice 1 and the packing slip were issued on their own; the order notes say "PDF invoice 1 issued." The email failure was noted and did not stop the invoice. | not repeated |
| Order screen, PDF documents box | Shows "Invoice 1, December 24, 2026" with a download link, and the packing slip with its link. Clear. | not looked at |
| Download the PDF | **Not done**: the PDF was not opened in the browser. Covered by `DownloadTest` and `download.spec.ts`. | not done |
| Settings tab | not screenshotted at 1280 | One column, nothing cut off, every field and the Save button reachable. |
| Status tab | "All checks passed", no failures, empty queue, fonts table, one issued invoice and one packing slip listed. No layout shift seen. | Page fits. The issued-invoices and packing-slips tables: header labels sit in one row while each row's cells stack, so labels do not line up with values (#202). |
| Support tab | **Not looked at** | **Not looked at** |
| Bulk action from the orders list | **Not done** | **Not done** |
| My Account download | **Not done** (no customer account) | **Not done** |
| Print a test PDF, retry a failure | **Not done** | **Not done** |
| Deactivate, uninstall | **Not done**. Covered by `UninstallTest`; the uninstall file was read (drops the sequence table, deletes options and failure meta; keeps issued PDFs unless the setting says to delete them). | |

Also seen: the browser console shows one `ERR_NAME_NOT_RESOLVED` on each admin page, a request for an outside resource that the sandbox blocks; it was not traced to the plugin or to core and WooCommerce. A caption repeats each table's heading on the Status tab (#202). The Chinese, Japanese and Korean samples in the Fonts table show as boxes in the browser next to "Covered" (#203).

## Found

- #202: Status tables at 390 px misalign and repeat their heading as a caption.
- #203: Status Fonts table shows CJK samples as boxes next to "Covered".

No defect small and certain enough to fix in this PR was found, so no code changed.

## Not checked

The parts marked "Not done" above; Dompdf and the prefixed vendor code; the PDF's look on paper; the e2e specs were not run one by one (the gate runs the changed ones); performance numbers beyond the tests named; any real mail delivery; real-browser use of RTL and CJK PDFs.
