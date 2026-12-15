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

Performant PDF Invoices for WooCommerce is in development and not yet released.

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
* Status tab checks: a Checks section at the top of the Status tab says whether anything stops or degrades your PDF invoices (a missing numbering table, a folder for issued PDFs that can't be written or has lost its protection, a missing PHP extension, invoice records changed outside the plugin), each with its cause and how to fix it. Copy diagnostics lists the same problems.
* Status tab checks: when a check doesn't pass, a line under the Checks points to Copy diagnostics on the Support tab, to paste into a support request.
* Test PDF and font check: the Status tab has a "Print a test PDF" button that prints a sample invoice with your settings and template, without taking an invoice number, and a Fonts table that says which scripts (Latin, Greek, Cyrillic, Hebrew, Arabic, Chinese, Japanese, Korean) the PDF's fonts can print.
* Template override check: the Status tab's Checks say whether the invoice and the packing slip use the plugin's template or your theme's, and warn when a theme's override declares no template version or an older one than the plugin's, with what to compare it against.
* Copy diagnostics (WooCommerce → PDF Invoices → Support): the plain-text support block that lists your versions, settings, numbering, template overrides and any problems found, without customer data or your shop's details, with a button to copy it. Without JavaScript, select the text and copy it.
* Site Health: Tools → Site Health → Info has a Performant PDF Invoices section with the same settings, numbering, PDF engine, template and problem lines, so WordPress's "Copy site info to clipboard" includes them.
* Refunds: when an invoiced order is refunded, the invoice is marked "Refunded" or "Partly refunded" on the Status tab and in the order's "PDF documents" box, with an order note. The issued invoice, its number and its PDF stay exactly as issued.
* Multisite: network-activating the plugin gives every site its invoice numbering table (on very large networks, a site gets it with its first invoice), and so does each site created afterwards. Each site numbers its invoices on its own.
* PDF engine: a document's HTML printed as an A4 or US Letter PDF with the bundled Dompdf, with embedded fonts and no remote loading.
* Front-end pages no longer load the plugin's settings code when another plugin saves a new option.
