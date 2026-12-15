=== Performant PDF Invoices for WooCommerce ===
Tags: pdf invoices, packing slips, woocommerce, invoice, pdf
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

PDF invoices and packing slips for WooCommerce that don't break on update: issued invoices never change and a failed PDF never delays an order email.

== Description ==

Performant PDF Invoices gives your WooCommerce orders a proper PDF invoice: numbered in sequence, dated when it is issued, and never changed afterwards. Everything below is in the free plugin.

= What it does =

* **Create PDF invoice:** an action on the order screen gives the order its invoice number and date, and keeps a saved copy of the order's details as they were at that moment. The result is noted on the order.
* **Gap-free numbering:** every invoice takes the next number, even when many orders are invoiced at once. A failed attempt takes no number, and no number is ever used twice. You choose the prefix, suffix, padding, starting number and a yearly reset.
* **Your shop's details:** name, address, tax ID, logo, accent colour and footer text, set once under WooCommerce → PDF Invoices.
* **Prices as your customers saw them:** amounts printed with the order's currency symbol and number format, as they were when the invoice was issued.
* **Downloads:** shop staff download the invoice from a "PDF documents" box on the order screen. Customers get an "Invoice" button in My Account → Orders and a link on the order's page. Each link is signed for the person it was made for.
* **Storage:** keep each issued PDF as a file in a protected uploads folder (the default), or keep no files and print the PDF from the saved copy each time it is downloaded. In both cases the invoice reads the same every time.
* **Refunds:** when an invoiced order is refunded, the invoice is marked "Refunded" or "Partly refunded". The invoice itself, its number and its PDF stay exactly as issued.
* **Paper:** US Letter for stores based in the US, Canada, Mexico and the Philippines, A4 elsewhere.
* **Fonts:** the bundled fonts are embedded in every PDF and print Latin, Greek and Cyrillic text. The Status tab's Fonts table shows which scripts your PDF can print.
* **Status tab:** every issued invoice, newest first, with checks that tell you when something stops or degrades your PDFs, each with its cause and how to fix it. A "Print a test PDF" button shows your settings and template on a sample invoice without taking a number.
* **Theme templates:** copy the invoice template to `woocommerce/pdf/` in your theme to change it. The Status tab tells you when your copy is older than the plugin's template.
* **Support details:** Copy diagnostics on the Support tab, and a section in Tools → Site Health → Info, list your versions, settings and any problems, without customer data, to paste into a support request.
* **Multisite:** each site numbers its own invoices.

= Our promises =

* An issued invoice never changes. Its number, date and contents stay as they were on the day it was issued, whatever happens to the order later.
* No gaps in invoice numbers, and no number used twice.
* No PDF code on your shop's pages or in checkout. The plugin's PDF code loads only when a PDF is made, so it never slows checkout or holds up an order email.
* Template overrides in your theme keep working across updates, and the Status tab warns you when one needs a look.

= What your invoice covers =

Each invoice holds:

* a sequential invoice number and the issue date;
* the order number, order date and payment method;
* your shop's name, address and tax ID;
* the customer's billing details, and the shipping address when there is one;
* the line items, with quantity, price and total;
* the order's totals, including shipping, discounts and tax.

The plugin produces a complete, sequential invoice that does not change once issued. It does not claim that the invoice meets the rules of any country. Check your country's rules with your accountant.

= External services =

None. The plugin makes no outside connections: no telemetry, no remote fonts or images, and nothing about your shop or your customers leaves your site.

== Frequently Asked Questions ==

= Does the invoice meet my country's legal requirements? =

The plugin gives you a complete invoice with a sequential number, an issue date, your details and your tax ID, the customer's details, the line items and the tax totals, and it never changes once issued. It does not claim compliance with any country's rules, because those vary and change. Check your country's rules with your accountant.

= What happens to an invoice when I edit the order afterwards? =

Nothing. The invoice was made from a copy of the order's details saved when it was issued, so editing the order later does not change the invoice or its PDF.

= What happens to an invoice when I refund the order? =

The invoice stays as issued. The Status tab and the order's "PDF documents" box mark it "Refunded" or "Partly refunded", and a note is added to the order.

= Can an invoice number be skipped or used twice? =

No. Numbers are taken in sequence in a single step, so two orders invoiced at the same moment get different numbers. If issuing fails, no number is taken.

= Does the plugin slow down my shop or checkout? =

No. None of the PDF code loads on your shop's pages or in the checkout request. It loads only in the request that makes or downloads a PDF.

== Frequently Asked Questions ==

= What does deleting the plugin remove? =

Its settings, its numbering table, its temporary data and its scheduled tasks. Issued invoices stay on their orders, so if you install the plugin again the numbering continues where it stopped and no number is used twice. The stored PDF files stay too, unless you tick "Delete stored PDF files when the plugin is deleted" in the settings first. Invoices are accounting records: keep a copy before you tick it.

== Changelog ==

= 0.1.0 =
* In development.
* Default invoice and packing slip templates as HTML, overridable from the theme in `woocommerce/pdf/`.
* Gap-free invoice numbering: an atomic sequence that holds under parallel orders, and the number format (prefix, suffix, padding, yearly reset).
* Document data: the snapshot of an order that invoices and packing slips are built from, with prices formatted in the order's currency at issue time. Developers can adjust it with the `perfpdf_document_data` filter.
* Issued invoices are kept as PDF files in a protected uploads folder (the default), or printed from their issue-time snapshot each time when the store keeps no files. Letter paper for stores based in the US, Canada, Mexico and the Philippines, A4 elsewhere; developers can change it with the `perfpdf_paper_size` filter.
* Settings screen (WooCommerce → PDF Invoices): your shop's name, address, tax ID, logo, accent colour and footer text; the order statuses that create the invoice and the packing slip; the invoice number format and starting number; and whether to keep issued PDFs as files or rebuild them from a saved copy of the order's details.
* Create PDF invoice: a new order action on the order screen gives the order its invoice number, date and a saved copy of its details, once. They never change afterwards, and a failed attempt takes no number. The result shows as an order note.
* Status tab (WooCommerce → PDF Invoices → Status): every issued invoice, newest first, with its number, order, issue date, customer and total as they were when it was issued. An invoice whose saved record was changed outside the plugin is flagged.
* Invoice downloads: a "PDF documents" box on the order screen shows the invoice's number and date with a download link, and customers get an "Invoice" button in My Account → Orders and a download link on the order's page. Only shop staff and the customer who placed the order can download it, through a link signed for them.
* Deleting an order keeps its issued invoice: the PDF stays in the protected uploads folder (it is saved there first when the store keeps no files), the invoice number is never reused, and WooCommerce's log records where the PDF is. Switching to "Keep no files" leaves PDFs already kept in place.
* Status tab checks: a Checks section at the top of the Status tab says whether anything stops or degrades your PDF invoices (a missing numbering table, a folder for issued PDFs that can't be written or has lost its protection, a missing PHP extension, invoice records changed outside the plugin), each with its cause and how to fix it. Copy diagnostics lists the same problems.
* Status tab checks: when a check doesn't pass, a line under the Checks points to Copy diagnostics on the Support tab, to paste into a support request.
* Test PDF and font check: the Status tab has a "Print a test PDF" button that prints a sample invoice with your settings and template, without taking an invoice number, and a Fonts table that says which scripts (Latin, Greek, Cyrillic, Hebrew, Arabic, Chinese, Japanese, Korean) the PDF's fonts can print.
* Template override check: the Status tab's Checks say whether the invoice and the packing slip use the plugin's template or your theme's, and warn when a theme's override declares no template version or an older one than the plugin's, with what to compare it against.
* Order screen: when an invoice's saved record was changed outside the plugin, the "PDF documents" box says so, and how to fix it, instead of offering a download link that fails.
* Copy diagnostics (WooCommerce → PDF Invoices → Support): the plain-text support block that lists your versions, settings, numbering, template overrides and any problems found, without customer data or your shop's details, with a button to copy it. Without JavaScript, select the text and copy it.
* Site Health: Tools → Site Health → Info has a Performant PDF Invoices section with the same settings, numbering, PDF engine, template and problem lines, so WordPress's "Copy site info to clipboard" includes them.
* Refunds: when an invoiced order is refunded, the invoice is marked "Refunded" or "Partly refunded" on the Status tab and in the order's "PDF documents" box, with an order note. The issued invoice, its number and its PDF stay exactly as issued.
* Multisite: network-activating the plugin gives every site its invoice numbering table (on very large networks, a site gets it with its first invoice), and so does each site created afterwards. Each site numbers its invoices on its own.
* PDF engine: a document's HTML printed as an A4 or US Letter PDF with the bundled Dompdf, with embedded fonts and no remote loading.
* Front-end pages no longer load the plugin's settings code when another plugin saves a new option.
* Uninstall: deleting the plugin removes its settings, numbering table, temporary data and scheduled tasks on every site. Issued invoices stay on their orders, and the numbering continues from them after a reinstall. A new setting, off by default, also deletes the stored PDF files.
