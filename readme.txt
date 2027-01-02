=== Performant PDF Invoices for WooCommerce ===
Contributors: performantweb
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
* **E-invoices:** invoices issued after you update are also Factur-X / ZUGFeRD files (PDF/A-3b with the invoice data inside, MINIMUM profile), and shop staff and the customer can download the invoice as a UBL 2.1 XML file, which can also be attached to the invoice email (a setting, off by default). Both are free and are made from the invoice as it was issued.
* **Bulk printing:** select up to 50 orders in WooCommerce → Orders and choose "PDF invoices" or "PDF packing slips": one PDF opens with each order's document on its own page, ready to print or save. Orders without an invoice are skipped and named; packing slips are created for orders that have none.
* **Storage:** keep each issued PDF as a file in a protected uploads folder (the default), or keep no files and print the PDF from the saved copy each time it is downloaded. In both cases the invoice reads the same every time.
* **Refunds:** when an invoiced order is refunded, the invoice is marked "Refunded" or "Partly refunded". The invoice itself, its number and its PDF stay exactly as issued.
* **Paper:** A4 or US Letter. Automatic by default: Letter for stores based in the US, Canada, Mexico and the Philippines, A4 elsewhere; or choose A4 or Letter in the settings.
* **Fonts:** the bundled fonts are embedded in every PDF and print Latin, Greek and Cyrillic text. The Status tab's Fonts table shows which scripts your PDF can print.
* **Status tab:** every issued invoice and packing slip, newest first, every PDF that failed with its cause and a Retry button, with checks that tell you when something stops or degrades your PDFs, each with its cause and how to fix it. A "Print a test PDF" button shows your settings and template on a sample invoice without taking a number.
* **Theme templates:** copy the invoice template to `woocommerce/pdf/` in your theme to change it. The Status tab tells you when your copy is older than the plugin's template.
* **Support details:** Copy diagnostics on the Support tab, and a section in Tools → Site Health → Info, list your versions, settings and any problems, without customer data, to paste into a support request.
* **Multisite:** each site numbers its own invoices.

= Our promises =

* An issued invoice never changes. Its number, date and contents stay as they were on the day it was issued, whatever happens to the order later.
* No gaps in invoice numbers, and no number used twice.
* No PDF code on your shop's pages. The shop, cart and checkout pages load none of it and make no extra database queries. The invoice is made once, when the order is placed, and a failed PDF never holds up an order email.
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

== Installation ==

1. Install the plugin from Plugins → Add New (or upload the plugin's zip file) and activate it. WooCommerce must be active too; otherwise the plugin shows a requirements notice.
2. Open WooCommerce → PDF Invoices and fill in your shop's details, the order statuses that create invoices and packing slips, and the invoice number format.
3. Invoices are then created on the statuses you chose, or from an order's "Create PDF invoice" action on the order screen.

On multisite, network activation gives every site its own invoice numbering table, so each site numbers its invoices on its own.

== Frequently Asked Questions ==

= Does the invoice meet my country's legal requirements? =

The plugin gives you a complete invoice with a sequential number, an issue date, your details and your tax ID, the customer's details, the line items and the tax totals, and it never changes once issued. It does not claim compliance with any country's rules, because those vary and change. Check your country's rules with your accountant.

= What happens to an invoice when I edit the order afterwards? =

Nothing. The invoice was made from a copy of the order's details saved when it was issued, so editing the order later does not change the invoice or its PDF.

= What happens to an invoice when I refund the order? =

The invoice stays as issued. The Status tab and the order's "PDF documents" box mark it "Refunded" or "Partly refunded", and a note is added to the order. If you delete the refund, the mark follows what is still refunded, with a note.

= Can an invoice number be skipped or used twice? =

No. Numbers are taken in sequence in a single step, so two orders invoiced at the same moment get different numbers. If issuing fails, no number is taken.

= Are the invoices Factur-X or ZUGFeRD e-invoices? =

Invoices issued after you update carry the Factur-X / ZUGFeRD data inside the PDF: a PDF/A-3b file with the invoice data in factur-x.xml, at the MINIMUM profile. Invoices issued before the update stay as they were, plain PDFs, because issued invoices never change. Packing slips, bulk PDFs and the Status tab's test PDF are plain PDFs.

MINIMUM holds the invoice's number, totals and parties, not its line items. The UBL 2.1 XML is a separate file: download it from the order's "PDF documents" box, or turn on the e-invoice email setting to attach it to the invoice email.

The plugin does not claim that an invoice meets any country's e-invoicing rules. Check with your accountant what your country and your buyers require.

= Does the plugin slow down my shop or checkout? =

Your shop, cart and checkout pages load none of our PDF code and make no extra database queries. The invoice is made once, when the customer places the order, so it goes out with the confirmation email. On a slow server you can have it made in the background instead and sent in a separate email: tick "Make checkout invoices in the background" under WooCommerce → PDF Invoices.

= Letters show as boxes (□) in my invoice PDF =

The PDF prints with its bundled fonts, which are embedded in every PDF and cover Latin, Greek and Cyrillic text. A box means those fonts have no character for that letter: the Fonts table on WooCommerce → PDF Invoices → Status says "Covered" for each script they can print, or "Missing <n> of <m> characters". Use "Print a test PDF" on the same tab to see your settings and template on a sample invoice.

= "Allowed memory size of … bytes exhausted" when printing a large order =

PHP ran out of memory while making the PDF. The plugin already raises the memory limit while it prints, to WordPress's own limit for heavy work (developers can change it with the `perfpdf_memory_limit` filter); if the error remains, ask your host to raise PHP's memory_limit. The Support tab's Copy diagnostics shows your current PHP memory limit.

= My theme's invoice template stopped working after an update =

A theme's own copy of the template lives in `woocommerce/pdf/` and declares the template version it was written for, `@version 1` today. The Checks on the Status tab warn when your copy "was written for template version <n>" older than the plugin's, or "declares no @version", and say what to compare it with. Variables that are ever deprecated keep working for two major versions.

= "PDF invoice not created: …" =

This order note means "Create PDF invoice" failed, and the rest of the note says why. Nothing was issued and no invoice number was taken, so fix the cause and run "Create PDF invoice" again from the order screen.

= "PHP’s mbstring extension is missing, so PDFs can’t be printed." =

The PDF engine needs PHP's mbstring and dom extensions, and the Checks on the Status tab show this message (or the same one for dom) when one is missing. Ask your host to enable the extension; the check passes once it is on.

= What does deleting the plugin remove? =

Its settings, its numbering table, its temporary data and its scheduled tasks. Issued invoices stay on their orders, so if you install the plugin again the numbering continues where it stopped and no number is used twice. It also keeps the highest number each numbering sequence ever issued, even when that invoice's order was deleted, so a number is not used again after a reinstall; ticking the setting below deletes that too, and then numbering starts again from the invoices that remain. The stored PDF files stay too, unless you tick "Delete stored PDF files when the plugin is deleted" in the settings first. Invoices are accounting records: keep a copy before you tick it.

= For developers: how do I change the invoice or packing slip template? =

Copy `templates/invoice.php` or `templates/packing-slip.php` from the plugin to `woocommerce/pdf/invoice.php` or `woocommerce/pdf/packing-slip.php` in your child theme (or theme), and edit the copy. The child theme's copy wins over the parent theme's, and the theme's over the plugin's.

The template receives one variable, `$doc`, and reads nothing else: no WooCommerce calls and no database. It declares `@version 1` in its header. Keep it to CSS 2.1 and local files: the PDF engine loads nothing remote.

Our promise: the version-1 keys below keep working in later versions. A key that is ever deprecated keeps working for two major versions, with a notice on the plugin's own Status tab only. The Status tab's Checks warn when your override declares no version or an older one.

Version-1 keys of the invoice (`*` stands for each item of a list):

* `version`, `type`, `locale`, `rtl`
* `document.number`, `document.date`, `document.facturx` (absent on invoices issued before this version)
* `shop.name`, `shop.address.*`, `shop.country`, `shop.tax_id`, `shop.logo`, `shop.logo_path`, `shop.accent`, `shop.footer`
* `order.id`, `order.number`, `order.date`, `order.status`, `order.currency`, `order.payment_method`, `order.customer_note`
* `billing.name`, `billing.company`, `billing.address.*`, `billing.email`, `billing.phone`
* `shipping.name`, `shipping.company`, `shipping.address.*`, `shipping.method`
* `lines.*.name`, `lines.*.sku`, `lines.*.quantity`, `lines.*.price.amount`, `lines.*.price.text`, `lines.*.total.amount`, `lines.*.total.text`, `lines.*.meta.*.label`, `lines.*.meta.*.value`
* `totals.*.key`, `totals.*.label`, `totals.*.value`
* `lines.*.net.amount`, `lines.*.net.text`, `lines.*.tax.amount`, `lines.*.tax.text`, `lines.*.tax_rates.*`
* `amounts.subtotal.amount`, `amounts.subtotal.text`, `amounts.discount.amount`, `amounts.discount.text`, `amounts.shipping.amount`, `amounts.shipping.text`, `amounts.fees.amount`, `amounts.fees.text`, `amounts.tax.amount`, `amounts.tax.text`, `amounts.total.amount`, `amounts.total.text`
* `tax_summary.*.label`, `tax_summary.*.rate`, `tax_summary.*.base.amount`, `tax_summary.*.base.text`, `tax_summary.*.tax.amount`, `tax_summary.*.tax.text` (absent on invoices issued before this version)

Version-1 keys of the packing slip, which has no amounts:

* `version`, `type`, `locale`, `rtl`
* `document.number`, `document.date`
* `shop.name`, `shop.address.*`, `shop.country`, `shop.tax_id`, `shop.logo`, `shop.logo_path`, `shop.accent`, `shop.footer`
* `order.id`, `order.number`, `order.date`, `order.status`, `order.currency`, `order.payment_method`, `order.customer_note`
* `billing.name`, `billing.company`, `billing.address.*`, `billing.email`, `billing.phone`
* `shipping.name`, `shipping.company`, `shipping.address.*`, `shipping.method`
* `lines.*.name`, `lines.*.sku`, `lines.*.quantity`, `lines.*.meta.*.label`, `lines.*.meta.*.value`
* `totals` (always an empty list)

Filters:

* `perfpdf_document_data( $data, $order, $type )`: change the saved copy of the order's details a document is made from, before it is stored.
* `perfpdf_template_path( $path, $type, $data )`: use a different template file for a document type.
* `perfpdf_number_format( $formatted, $n, $issued, $settings )`: change how an invoice number is printed.
* `perfpdf_paper_size( $paper, $data )`: print on `A4` or `letter` paper.
* `perfpdf_defer_invoice( $defer, $order )`: return true (the default is the "Make checkout invoices in the background" setting, or this site's recent prints being over budget) to print the invoice of the order being placed in the background and send it in a separate email, instead of attaching it to the confirmation email.
* `perfpdf_defer_after_ms( $limit )`: the median print time in milliseconds (300) of the site's last five invoices over which the invoice of an order being placed is made in the background.
* `perfpdf_background_line_threshold( $lines )`: the most lines (200) an invoice may have and still be made while an email is sent; larger ones are made in the background and sent in their own email.

= How do I get help? =

Open WooCommerce → PDF Invoices → Support, click Copy diagnostics, and paste the text into your post on the support forum. It lists versions, settings and any problems found, with no customer data, email addresses or links beyond your site's domain.

== Screenshots ==

1. A printed invoice: your logo and colour, prices with the currency symbol, and Greek and Cyrillic product names.
2. The order screen's PDF documents box: the invoice's number and date, and the packing slip.
3. Settings: your shop's name, address, tax ID, logo, accent colour and footer text.
4. Status: every issued invoice, from the copy saved when it was issued.

== Credits ==

* DejaVu Sans (bundled with Dompdf): Bitstream Vera licence and public domain changes, https://dejavu-fonts.github.io/License.html
* Droid Sans Fallback, © 2005–2008 The Android Open Source Project: Apache License 2.0, in `assets/fonts/DroidSansFallback-LICENSE.txt`.

== Privacy ==

Performant PDF Invoices stores the records below on your site and sends nothing anywhere.

* **Invoice records:** when an invoice is issued, a copy of the order's details is saved in the order's data: the invoice number and date, your shop's details, the customer's name, billing and shipping address, email and phone, the items and the totals. The invoice never changes after that, even if the order is edited later.
* **Packing slip records:** a packing slip is saved in the order's data the same way, with the customer's shipping address.
* **PDF files:** with the default storage setting, each issued PDF is also kept as a file in `wp-content/uploads/performant-pdf-invoices/`. The folder has an empty index file so its contents can't be listed, and on Apache a rule refuses direct requests to it: the plugin serves the files itself. With "Keep no files", no PDF is written; the PDF is printed again from the saved copy when it is needed.
* **Who can read them:** shop staff who can edit orders, and the logged-in customer whose order it is. Nobody else can download an invoice or packing slip.
* **Personal data export:** WooCommerce's personal-data export (Tools → Export Personal Data) includes the invoice and packing-slip records of the customer's orders, as they were issued. WordPress's privacy policy guide includes suggested text about them.
* **Personal data erasure:** when WooCommerce erases an order's personal data (Tools → Erase Personal Data, with "Remove personal data from orders on request" on), the personal details on the packing slip are removed. Invoices are kept unchanged as accounting records, and the erasure report says so.
* **Uninstall:** deleting the plugin removes its settings, its invoice numbering table and its temporary data. It keeps the invoice and packing-slip records on the orders, so reinstalling continues the numbering without reusing a number, and it keeps the stored PDF files unless "Delete stored PDF files when the plugin is deleted" was ticked.
* **Nothing leaves your site:** no tracking, no usage statistics, no outside services, and no remote fonts or images in the PDFs.

== Changelog ==

= 0.1.0 =
* In development.
* Factur-X: invoices issued from now on are printed as PDF/A-3b files with their e-invoice XML (factur-x.xml, MINIMUM profile) inside, wherever the PDF is served. Earlier invoices, packing slips and bulk PDFs stay plain PDFs. If the XML cannot be made the plain PDF is still served, and the order gets one note.
* E-invoice: an issued invoice can be downloaded as a UBL 2.1 XML file (invoice-<number>.xml), built from the record kept at issue time. Shop staff can download it from the order screen's "PDF documents" box, and so can the order's customer. Invoices issued before version 0.2 have no e-invoice.
* E-invoice by email: a new setting, off by default, attaches invoice-<number>.xml (UBL 2.1) after the PDF to every email that carries the invoice. Invoices issued before version 0.2 are sent without it.
* Status tab and Copy diagnostics: an "E-invoices" check warns when the PHP dom extension is missing, and the diagnostics say whether the e-invoice attachment is on.
* Orders with hundreds of lines get their invoice: the stored snapshot is compressed when it would not fit the 64 KB order meta column that WooCommerce's order tables use, which refused to save it. Smaller invoices are stored as before.
* Invoices show a "Tax summary" table after the totals: per tax rate, its label, the rate, the taxable amount and the tax, as stored when the invoice was issued. Invoices issued before it, tax-free orders and theme templates that don't print it look as before.
* With WooCommerce 11.4 the shop's front-end pages again make no extra database query because of this plugin: the HPOS and block-checkout compatibility notes WooCommerce reads in the admin, from the command line and over the REST API are no longer made on page loads, where it never reads them.
* Uninstall also removes the recent print times that decide when checkout invoices are made in the background.
* Uninstall keeps the highest invoice number each sequence ever issued (one option per site), so a deleted order's number is not issued again after a reinstall.
* Paper size setting: automatic (the store's country, as before), A4 or Letter. Invoices already kept as files keep their paper.
* Automatic invoices add a private order note, "PDF invoice <number> issued.", once, as the manual "Create PDF invoice" action does.
* Background PDFs: when this site's recent invoices took more than 300 ms to make (the median of the last five), the invoice of an order being placed is made in the background and follows in a separate email, so checkout stays fast. It switches back by itself when prints get faster. Copy diagnostics and Site Health show "Background PDFs" and the recent print median.
* Status tab: "Waiting to be made in the background" lists the invoices still scheduled to be made in the background. An invoice that has waited more than 10 minutes is marked late, and the tab says what causes it (WordPress's scheduler, WP-Cron) and how to fix it.
* Status tab: after a test print, "Last test PDF: N ms, M MB peak." shows under the button, so you can see how fast your invoices print. The print budget (SPEC §8) is now held by a test on typical, logo, Arabic, Chinese, packing-slip, 50-line and 200-line documents.
* Personal data erasure: when WooCommerce is set to remove personal data from orders on request, invoices are kept unchanged as accounting records (the erasure report says so) and packing slips lose the customer's name, address and contact details.
* Personal data: invoice and packing-slip records appear in WooCommerce's personal-data export (Tools → Export Personal Data) as they were issued, and the privacy policy suggestion says what is kept and why.
* Default invoice and packing slip templates as HTML, overridable from the theme in `woocommerce/pdf/`.
* Gap-free invoice numbering: an atomic sequence that holds under parallel orders, and the number format (prefix, suffix, padding, yearly reset).
* Document data: the snapshot of an order that invoices and packing slips are built from, with prices formatted in the order's currency at issue time. Developers can adjust it with the `perfpdf_document_data` filter.
* Issued invoices are kept as PDF files in a protected uploads folder (the default), or printed from their issue-time snapshot each time when the store keeps no files. Paper is automatic by default (Letter for stores based in the US, Canada, Mexico and the Philippines, A4 elsewhere), or A4 or Letter as chosen in the settings; developers can change it with the `perfpdf_paper_size` filter.
* Automatic invoices: an order that reaches one of the invoice statuses gets its invoice, attached to the customer's processing, completed and on-hold emails and to the "Order details" email. The order placed at checkout gets its invoice on the confirmation email; when it is made in the background instead (the "Make checkout invoices in the background" setting, or the `perfpdf_defer_invoice` filter), the email says so and the invoice follows in a separate email. If a PDF fails, the email still goes out on time; the failure is logged and noted on the order, and the print is retried up to three times; a successful retry sends the invoice in a separate email, once.
* Large orders: an invoice of more than 200 lines is never made while an email is being sent. The email goes out on time without it, the order is noted, and the invoice is made in the background and sent in a "Your invoice for order #…" email, which you can switch off under WooCommerce → Settings → Emails. Developers can change the size with the `perfpdf_background_line_threshold` filter.
* Settings screen (WooCommerce → PDF Invoices): your shop's name, address, tax ID, logo, accent colour and footer text; the order statuses that create the invoice and the packing slip; the invoice number format and starting number; and whether to keep issued PDFs as files or rebuild them from a saved copy of the order's details.
* Create PDF invoice: a new order action on the order screen gives the order its invoice number, date and a saved copy of its details, once. They never change afterwards, and a failed attempt takes no number. The result shows as an order note.
* Status tab (WooCommerce → PDF Invoices → Status): every issued invoice, newest first, with its number, order, issue date, customer and total as they were when it was issued. An invoice whose saved record was changed outside the plugin is flagged.
* Status tab, Failures: every order whose invoice PDF could not be made, with the cause, when it happened and the attempts so far, and a Retry button that makes the PDF again without emailing anyone. Once it works the row goes; to send it, use WooCommerce's "Resend order details".
* Status tab: a Packing slips list under the issued invoices, newest first, with each slip's order, when it was created, the customer it ships to and its number of items, as they were when it was created. Each list has its own pages, and a slip whose saved record was changed outside the plugin is flagged.
* Invoice downloads: a "PDF documents" box on the order screen shows the invoice's number and date with a download link, and customers get an "Invoice" button in My Account → Orders and a download link on the order's page. Only shop staff and the customer who placed the order can download it, through a link signed for them.
* Deleting an order keeps its issued invoice: the PDF stays in the protected uploads folder (it is saved there first when the store keeps no files), the invoice number is never reused, and WooCommerce's log records where the PDF is. Switching to "Keep no files" leaves PDFs already kept in place.
* Bulk actions on the orders list (HPOS and legacy): "PDF invoices" and "PDF packing slips" open one PDF of the selected orders' documents, each printed from its saved copy on its own page, up to 50 orders at a time.
* Every invoice and packing slip PDF names itself in its file properties: the title, your shop's name as the author, and the document type as the subject, so archives and screen readers can tell what a file is without opening it. No customer details go there.
* Status tab checks: a Checks section at the top of the Status tab says whether anything stops or degrades your PDF invoices (a missing numbering table, a folder for issued PDFs that can't be written or has lost its protection, a missing PHP extension, invoice records changed outside the plugin), each with its cause and how to fix it. Copy diagnostics lists the same problems.
* Status tab checks: when a check doesn't pass, a line under the Checks points to Copy diagnostics on the Support tab, to paste into a support request.
* Test PDF and font check: the Status tab has a "Print a test PDF" button that prints a sample invoice with your settings and template, without taking an invoice number, and a Fonts table that says which scripts (Latin, Greek, Cyrillic, Hebrew, Arabic, Chinese, Japanese, Korean) the PDF's fonts can print.
* Template override check: the Status tab's Checks say whether the invoice and the packing slip use the plugin's template or your theme's, and warn when a theme's override declares no template version or an older one than the plugin's, with what to compare it against.
* Order screen: when an invoice's saved record was changed outside the plugin, the "PDF documents" box says so, and how to fix it, instead of offering a download link that fails.
* Copy diagnostics (WooCommerce → PDF Invoices → Support): the plain-text support block that lists your versions, settings, numbering, template overrides and any problems found, without customer data or your shop's details, with a button to copy it. Without JavaScript, select the text and copy it.
* Site Health: Tools → Site Health → Info has a Performant PDF Invoices section with the same settings, numbering, PDF engine, template and problem lines, so WordPress's "Copy site info to clipboard" includes them.
* Refunds: when an invoiced order is refunded, the invoice is marked "Refunded" or "Partly refunded" on the Status tab and in the order's "PDF documents" box, with an order note. Deleting a refund updates or removes the mark, with a note. The issued invoice, its number and its PDF stay exactly as issued.
* Multisite: network-activating the plugin gives every site its invoice numbering table (on very large networks, a site gets it with its first invoice), and so does each site created afterwards. Each site numbers its invoices on its own.
* Packing slips: an order gets its packing slip when it reaches the statuses you choose (Processing by default), or from the order action "Create packing slip". It keeps the order's details as they were then; "Update packing slip" takes them again after you edit the order. Shop staff print it from the "PDF documents" box on the order screen; customers don't see it, and it is not attached to emails.
* PDF engine: a document's HTML printed as an A4 or US Letter PDF with the bundled Dompdf, with embedded fonts and no remote loading.
* Front-end pages no longer load the plugin's settings code when another plugin saves a new option.
* Developer FAQ: how to override the invoice and packing slip templates from a theme, the version-1 keys of each, and the four filters.
* FAQ: entries titled with the messages people search: letters shown as boxes, "Allowed memory size … exhausted", theme templates after an update, "PDF invoice not created: …" and the missing mbstring or dom extension.
* Uninstall: deleting the plugin removes its settings, numbering table, temporary data and scheduled tasks on every site. Issued invoices stay on their orders, and the numbering continues from them after a reinstall. A new setting, off by default, also deletes the stored PDF files.
* Every script prints: Hebrew and Arabic read right to left, with Arabic letters joined and table columns mirrored when your store's language is written right to left; Chinese, Japanese and Korean print with the bundled Droid Sans Fallback font. A character no bundled font has is written to the WooCommerce log (WooCommerce → Status → Logs, source performant-pdf-invoices), and the PDF is still printed.
