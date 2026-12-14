# SPEC: Performant PDF Invoices for WooCommerce

| Field | Value |
| --- | --- |
| Slug | `performant-pdf-invoices` |
| Status | approved (Mike, 12-12, factory#343, with his delta comment) |
| Last updated | 2026-12-12 |
| Minimum versions | WordPress 6.8, PHP 8.0 (as cm; factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-pdf-invoices.md`; data in Performant-Web/plugin-scout |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |

## 1. One-liner
PDF invoices and packing slips for WooCommerce that don't break on update: issued invoices never change, your templates survive every version, and a failed PDF never delays an order email.

## 2. Who has the problem
WooCommerce stores that must send a proper invoice with every order (most of them, by law or by customer expectation), and B2B stores whose buyers need PO numbers, payment terms and statements. Agencies that have been burned by a template override breaking after a plugin update.

## 3. The pains we fix (99 low-star reviews across the top plugins; shares overlap)
- **P1 Paywalled basics (42% "billing/licensing"):** "you have to pay for most useful features"; currency shown as a code instead of a symbol in the free tier.
- **P2 Breaks on update (36% "crash/performance"):** template overrides that stop working at a major version (Delivery Notes v7); PDF engine memory errors on large orders.
- **P3 Fonts and scripts:** Unicode, non-Latin and RTL text rendered as boxes.
- **P4 Support (35%):** reports go unanswered; "it breaks the code".
- **P5 Trust in the document:** an invoice that changes after it was sent, or numbering with gaps, is a bookkeeping problem for the store.

## 4. Competitors and our angle
The leader (PDF Invoices & Packing Slips, 300k+, 5.0★) is excellent and well maintained; this is not a broken incumbent. The market is large (471k+ installs across 23 plugins) and the paid gate is proven (every competitor sells credit notes, bulk actions and B2B fields). **Our angle:** a free tier that is complete for a normal store (invoice + packing slip, attached to the right emails, sequential numbering, symbol currency, Unicode fonts), **immutability and template stability as promises**, and B2B as the Pro gate.

## 5. Must never
1. Change an issued invoice. Issued PDFs are immutable; corrections are credit notes (Pro) or a new document, never an edit.
2. Block or delay an order email because a PDF failed. Send the email, log the failure, show it on the status screen, retry on the next cron tick.
3. Break a documented template override across versions (STANDARDS N7). Template variables are versioned; a deprecated variable keeps working for two majors with a notice in the plugin's own screen only.
4. Render text as boxes: the bundled fonts cover Latin, Cyrillic, Greek, Arabic (RTL), Hebrew, CJK fallback. If a glyph is missing, log it and fall back to a font that has it.
5. Produce a gap in invoice numbers, or reuse one, including under concurrent orders.
6. Load any PDF code on front-end page loads or in the checkout request.

## 6. Scope
**Free (v0.1):**
- **F1 Documents:** invoice and packing slip PDFs, generated when an order reaches configurable statuses (default: invoice on processing/completed, packing slip on processing), attached to the matching WooCommerce emails, downloadable from the order screen and the customer's My Account order page.
- **F2 Numbering:** sequential, gap-free, with a format (prefix, padding, yearly reset) and a starting number; the invoice date and number are fixed at issue time.
- **F3 Templates:** one clean default template; basic styling free: store logo, colours, address, footer text, tax ID; theme overrides in `woocommerce/pdf/` with versioned variables; currency symbols and locale number formats by default (P1). Custom branding and more templates are Pro (decision 3).
- **F7 Storage (a setting, decision 5):** keep the issued PDF file (default), or keep no files and store an issue-time snapshot of the order data, regenerating on demand from the snapshot, never from live order data. Immutability (Must never 1) holds either way.
- **F4 Bulk:** print or download selected orders' invoices and packing slips from the orders list, HPOS included.
- **F5 Status screen:** every generated document, failures with cause and a Retry button, font coverage check, a test PDF button (SPEC §9 admin UI kit).
- **F6 Fonts:** bundled Unicode font set; per-language fallback; RTL layout for Arabic/Hebrew locales.

**Pro (later, candidates):** gated on obvious business value for large stores with real sales, things a small store wouldn't miss (design-guidance #3): credit notes on refunds (linked to the original invoice), customer statements, B2B fields (PO number via the checkout fields API, payment terms, due date), bulk and scheduled exports, accounting handoffs, multi-store, custom branding and templates, proforma invoices, cloud storage, per-country numbering rules. Monetisation ideas beyond the usual gate belong in the Pro repo's plan.

## 7. Design
- PDF engine: Dompdf (decision 3; mPDF only if acceptance criterion 3a or 3b fails in testing), vendored and prefixed (CORE.md Packaging), run only in admin, email and cron contexts, never on front-end page loads; memory and time budget per document with a fallback to "generate in background and email when ready" for huge orders. `Pdf::render( $html, $paper )` (`A4` or `letter`, portrait) is the only code that loads the libraries, on its first call; remote loading, PHP and JavaScript are off and file access is limited to the plugin and uploads; it raises the memory limit through `wp_raise_memory_limit( 'perfpdf' )` (filter `perfpdf_memory_limit`), reports time and peak memory through `Pdf::last_stats()`, and throws `PdfFailed` (the engine's error as `previous`) for the caller to handle.
- Documents stored (default; F7) as files in `uploads/performant-pdf-invoices/<year>/` with a hashed name, or as an issue-time snapshot when the store keeps no files; metadata (number, date, hash, status) in order meta (HPOS-safe). `Storage::invoice_pdf( $order )` gives the bytes of the order's issued invoice (or a `WP_Error`: `perfpdf_no_invoice`, `perfpdf_record_changed` when the snapshot no longer matches its hash, `perfpdf_print_failed`). It prints only from the record's snapshot, never from the live order. With `files` the first PDF is written to a temporary name and moved into place at `<year of issue>/<HMAC-SHA256 of '<blog>:<order>:invoice:<hash>' with the auth salt>.pdf`, then served from there, never overwritten or deleted; the folder gets an empty `index.php` and a `.htaccess` that denies every request. A failed write still returns the PDF and is logged to WooCommerce's log (source `performant-pdf-invoices`). With `snapshot` nothing is written and the PDF is printed each time. Paper: Letter when the store's base country is US, CA, MX or PH, A4 elsewhere (`Storage::paper()`, filter `perfpdf_paper_size`), read at print time, so a kept file keeps the paper it was first printed on. Access through a signed URL checked against the current user's capability or order ownership. `Download` is that URL: `admin-post.php?action=perfpdf_download&order=<id>&type=invoice&_wpnonce=<nonce>` (`Download::url( $order, $type )`; nonce action `perfpdf_download_<order>_<type>`), hooked in admin requests only, so no front-end page load runs it. A user with `edit_shop_orders` or the logged-in customer whose ID is the order's `get_customer_id()` gets the PDF (200, `application/pdf`, `inline; filename="invoice-<formatted number>.pdf"`, `nosniff`, `Cache-Control: private, no-store`); logged out goes to the login screen; a bad nonce, an unknown type, an unknown order or someone else's order is 403 with the same message; no invoice yet is 404; a `Storage` error is 500. Guest orders are staff only. `Admin\OrderBox` is the order screen's "PDF documents" side box (HPOS and legacy screens): the invoice's number and issue date and a download link, or "No invoice yet." `Account` adds an "Invoice" button to My Account's orders list and a download link after the view-order page's order table, for invoiced orders; it reads only the order's loaded meta: no query, no PDF code.
- Numbering: a dedicated sequence row with `SELECT … FOR UPDATE` (or an atomic `UPDATE … SET n = LAST_INSERT_ID(n+1)`), never `MAX()+1`. `Sequence` (table `{prefix}perfpdf_sequences`, one row per sequence; `next()`, `peek()`, `raise_to()`, which never lowers a sequence; a missing table throws `SequenceUnavailable`, so nothing is issued without a number) and `NumberFormat` (prefix, suffix, padding 0–10, `{year}` `{month}` `{day}` in the site's timezone; with yearly reset the sequence is `invoice:<year>` and the number starts with the year unless `{year}` is printed). The table is created on activation and when `perfpdf_db_version` differs, checked in admin and cron requests only.
- Settings: `Settings` holds every choice in one option, `perfpdf_settings`, never autoloaded, so front-end requests don't load it: shop name, address, tax ID, logo (attachment ID), accent colour and footer (`Settings::shop()` passes them to `DocumentData`); the order statuses that create the invoice and the packing slip; the number format (`prefix`, `suffix`, `padding`, `yearly_reset`, as `NumberFormat` takes them) and `start_number`; and `storage` (`files` or `snapshot`). Defaults come from the site title and WooCommerce's store address; `Settings::sanitize()` cleans every value. `Admin\SettingsScreen` (WooCommerce → PDF Invoices, `manage_woocommerce`, the Settings API) and `Admin\SettingsFields` (the fields' markup) load in admin only; the logo picker's script loads on that screen only.
- Templates: `Template::html( $data )` builds a complete HTML document from the document data alone (the template file receives only `$doc`; it never reads WooCommerce or the database). The file is `woocommerce/pdf/<type>.php` in the child theme, then the parent theme, else the plugin's `templates/<type>.php`, through `perfpdf_template_path`. Each template declares `@version 1` (`Template::version()`); `$doc`'s version-1 keys are the override contract. `Template` adds one derived key, `shop.logo_path` (the logo attachment's local file, or `''`), so no template looks it up. Source order is header, parties, line items (a real table), totals, footer; CSS 2.1 inline, DejaVu Sans, no remote URLs.
- Issuing: `Documents::issue( $order )` gives an order its invoice record exactly once and returns it (or a `WP_Error`, with no number taken); `Documents::get( $order )` reads it, and nothing edits or deletes it. The record is one order meta, `_perfpdf_invoice`, written through the order's CRUD methods (HPOS-safe): `number`, `formatted`, `date` (ISO 8601, UTC), `status` (`issued`), `data` (the `DocumentData` snapshot with `document.number` and `document.date` filled in) and `hash` (SHA-256 of its JSON). The snapshot is kept in both storage modes, so every PDF, a retried one included, is printed from it. The snapshot is built first; then, under `GET_LOCK( 'perfpdf_issue_<blog>_<order>', 5 )` and in one transaction, the order's meta is read again from the database, the sequence (from `NumberFormat::sequence_name()`) is raised to the starting number − 1, a number is taken, and the record is saved and read back. Any failure rolls back, so the number is not lost; without the lock nothing is taken. `Admin\OrderActions` offers "Create PDF invoice" in the order screen's Order actions while the order has no invoice, and notes the result on the order.
- Status: `Admin\StatusScreen` is the Status tab beside the settings (`admin.php?page=perfpdf&tab=status`, WordPress's `nav-tab-wrapper`, `manage_woocommerce`). It lists every order with a `_perfpdf_invoice` record, newest order first, 20 a page, through `wc_get_orders()` (HPOS on or off): the record's formatted number, the order (linked), the issue date in the site's timezone, and the customer and total from the snapshot, never the live order. A record whose `hash` no longer matches its `data` shows "Record changed outside the plugin". It reads order meta only and loads no PDF code.
- Hooks: `perfpdf_document_data`, `perfpdf_template_path`, `perfpdf_number_format`, `perfpdf_paper_size` for Pro and developers.
- Document data: `DocumentData::from_order( $order, 'invoice'|'packing-slip', $shop )` returns the snapshot (version 1) that templates read and the issuer stores: shop, order, billing, shipping, lines and WooCommerce's totals rows, with money as `amount` (decimal string) plus `text` formatted for the order's currency at issue time; a packing slip has no amounts. Order CRUD getters only (HPOS on or off); shop settings and `tax_display` (`incl`/`excl`, defaulting to how the order's prices were entered) come in through `$shop`. Passes through `perfpdf_document_data`.

## 8. Performance budget
- Front-end and checkout: 0 bytes of our code, +0 queries.
- Generation: a typical 10-line invoice under 300 ms and under 32 MB peak on the most-common image; a 200-line order under 3 s.
- Orders list with bulk actions: +2 queries or fewer.

## 9. Compatibility and tests
- WordPress oldest-supported/most-common/newest; WooCommerce current and one back; HPOS on and off; block checkout and classic checkout.
- PHPUnit: numbering under concurrency (parallel requests), immutability (regenerating an issued invoice is refused), email attachment on each status, failure path (engine throws → email still sent, failure logged).
- Playwright: order → invoice attached; bulk print; template override from a theme; RTL order renders right-to-left; the org pain suite reproduces P1–P3.
- Visual regression on a fixed set of orders' PDFs (rendered to images) on every PR (Must never 3).
- **Reading order (decision 3a):** `pdftotext -raw` (the content stream's order; plain `pdftotext` guesses columns from the layout, decided on #20) on each fixture PDF yields header, parties, line items in table order, totals, footer, compared with the expected text; no shuffled columns.
- **Print quality (decision 3b):** vector text, embedded fonts, print-correct margins, no rasterised text; checked on the fixtures; Mike reviews the visual-regression fixtures once.

## 10. Privacy, security, install
- No outside connections. Documents contain customer PII: stored with no public listing, served only to the order's customer or shop staff; included in WooCommerce's personal-data exporter and eraser.
- Uninstall removes settings and the sequence; keeps generated PDFs unless the user chooses to delete them (they are accounting records).
- Country rules: the plugin produces a complete, sequential, immutable invoice; it does not claim legal compliance for any country. The readme lists what it covers and links a guide per region.

## 11. Decisions (Mike, 12-12; factory#343 and his delta comment)

1. **Name:** "Performant PDF Invoices for WooCommerce", slug `performant-pdf-invoices`. Names are descriptive and use the words people search, with "for WooCommerce" where that is how they search (design-guidance #20, NAMING.md).
2. **Free vs Pro:** stay close to the leader's free tier; a little more for free where it makes things easier for us or users; never cripple Pro. Credit notes are Pro, but the free plugin never *needs* them to stay correct: a refund marks the invoice "refunded" and the store can issue a manual note. Revisit after launch feedback.
3. **PDF quality, two hard acceptance criteria:**
   - (a) **Machine-readable:** `pdftotext -raw` on any generated PDF yields the document in reading order (header, parties, line items in table order, totals, footer), with no shuffled columns, so a person or an LLM can parse it. A test extracts text from the fixture PDFs and compares it with the expected order. Tagged or structured output where the engine allows.
   - (b) **Professional:** crisp vector text, embedded fonts, print-correct margins, no rasterised text. Visual-regression fixtures reviewed by Mike once.
   - **Styling:** basic styling free (logo, colours, footer text, a clean default template); Pro adds custom branding and templates. The engine stays Dompdf unless (a) or (b) fails in testing; then mPDF.
4. **Statuses:** invoices on processing and completed; packing slips on processing; configurable.
5. **Storage, a setting (F7):** default keeps the issued PDF file (the immutable artefact). Alternative: keep no files; store an issue-time snapshot of the order data and regenerate on demand from the snapshot (never from live order data), so immutability holds either way. Same convention as the leader; no reinvention.
