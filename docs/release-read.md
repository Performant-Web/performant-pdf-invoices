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

Second pass on 2026-12-25 (issue #208), on a fresh site. Content made: two products (one with a long name), three orders in Processing (Ana Müller, Berlin; a customer with a 50-letter surname, a long company name and a long address, with several rows; a third for the same customer), one customer account (`cust1`), and, for the failed state, a `_perfpdf_failure` record written on two orders by WP-CLI. Every flow below was looked at in Chrome at 1280 px and 390 px with a screenshot; the screenshots were read and are not committed.

| Flow | 1280 px | 390 px |
| --- | --- | --- |
| Order reaches Processing | Invoice and packing slip were issued on their own; the notes say "PDF invoice 2 issued." The two email failures were noted and did not stop the invoice. | not repeated |
| Order screen, PDF documents box | "Invoice 2, December 25, 2026" and the packing slip, each with its link, in the sidebar under the notes. Clear. | The box sits above the order on one column; both links readable, nothing cut off. The long name wraps. |
| Download the PDF | Both links answer 200, `application/pdf`, `inline`, a file starting `%PDF-1.7`. The browser's own PDF viewer was not looked at (headless Chrome). | same links |
| Settings tab | Looked at in full: every section reachable, labels beside fields, nothing cut off. | One column, nothing cut off, every field and the Save button reachable. |
| Status tab | Checks, Failures (two rows, one with a long cause text, each with a Retry button), Test PDF, Fonts, Issued invoices and Packing slips with the long name. No overlap. | Page fits. Failures empty state ("No failed PDFs.") looked at here; the tables' header labels line up with their cells (the #202 fault is gone). |
| Support tab | Diagnostics text box and Copy diagnostics button; text readable, no email or customer detail in it. | Same on one column; the box scrolls, the button is below it. |
| Bulk action from the orders list | The "PDF invoices" and "PDF packing slips" actions are in the dropdown. Applying "PDF invoices" to the three orders opened one PDF. Packing slips take the same path and were not applied. | The list shows the long name wrapped, the checkboxes and the Bulk actions dropdown with Apply; usable. |
| My Account download | The customer sees Orders #14 and #15 with View and Invoice buttons, and no packing slip. Both Invoice links answer 200 as PDF; the same link pointed at another customer's order answers 403. | Buttons stack in full width; nothing cut off. |
| Print a test PDF | The button posts and answers a PDF (200, `%PDF-1.7`). | Button reachable. |
| Retry a failure | Retry on #15 redirected with `retry=success`, the notice said "PDF invoice 3 printed. It is ready on the order screen and in the customer's account; no email was sent.", and the row left the Failures list (one row remained). | same buttons |
| Deactivate, uninstall | Deactivated, then `wp plugin uninstall performant-pdf-invoices --skip-delete`: the sequence table, options and failure meta were gone; the PDFs in uploads stayed (the setting was off); the one option left is `perfpdf_high_water`, kept on purpose so a number is not reused (`uninstall.php`). The plugin folder stayed. Activated again afterwards. | not applicable (WP-CLI) |

Also seen: the browser console shows one `ERR_NAME_NOT_RESOLVED` on each admin page (the admin-bar avatar with no network, not a finding). The Chinese, Japanese and Korean samples in the Fonts table show as boxes in the browser; the note under the table now says this does not affect the PDF (#203). The "Covered" label next to them is the PDF fonts', and the PDFs themselves were not read back in a viewer.

## Found

- #202: Status tables at 390 px misalign and repeat their heading as a caption. Not seen on the second pass.
- #203: Status Fonts table shows CJK samples as boxes next to "Covered". Answered by the note under the table.

No new defect was found on the second pass, so no code changed.

## Not checked

Dompdf and the prefixed vendor code; the PDF's look on paper and in a PDF viewer; the e2e specs were not run one by one (the gate runs the changed ones); performance numbers beyond the tests named; any real mail delivery (no mail server in the sandbox); real-browser use of RTL and CJK PDFs; the packing-slip bulk action and an empty bulk selection; multisite by hand.
