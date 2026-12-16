# Org pain suite

The shared end-to-end tests every Performant plugin runs. They encode the factory's trust rules (STANDARDS.md §1) and the most common failure patterns from wordpress.org reviews. The full list, with what each test does and when it fails, is in the factory's [QUALITY.md §3](https://github.com/Performant-Web/factory/blob/main/QUALITY.md).

| Spec | Checks |
| --- | --- |
| `lifecycle.spec.ts` | activate → every screen → main flow → deactivate → uninstall with a clean `debug.log` and nothing left behind (QUALITY §3.1): the leftover scan of options, user meta, order meta (posts and HPOS), cron, Action Scheduler, tables and uploads finds only the kept `_perfpdf_invoice`/`_perfpdf_packing_slip` meta and the PDF folder (SPEC §10). Uninstall runs as `wp plugin uninstall --skip-delete`, since the plugin folder is the developer's checkout |
| `no-nags.spec.ts` | no notices from us outside our own screens: after activation, Dashboard, Posts, Pages, Media, Users, Plugins, Settings → General and WooCommerce → Home, Orders and Settings show no `.notice` naming "PDF Invoices" or carrying a `perfpdf` class or attribute |
| `menus.spec.ts` | only the menu entry SPEC §7 declares: the admin menu as the administrator sees it, plugin inactive vs active, differs by WooCommerce → PDF Invoices (`page=perfpdf`) alone |
| `no-outbound.spec.ts` | no server-side request to another host and no third-party browser request over activation, a settings save, "Create PDF invoice", the Status tab, a due cron run and the shop, product, cart and checkout pages. Each flow runs with the plugin inactive first; only what core and WooCommerce also do then is allowed, and nothing called from our code. `fixtures/outbound-logger.php` logs the requests as a must-use plugin, removed after the run |
| `consent.spec.ts` | nothing sent before opt-in or after opt-out |
| `security.spec.ts` | every `wp_ajax_perfpdf_*`, `admin_post_perfpdf_*` hook and `performant-pdf/v1` REST route, listed at run time by `fixtures/entry-points.php` (a must-use plugin, removed after the run), refuses a logged-out visitor, a subscriber and a shop manager without a nonce (401/403, `wp_die`, AJAX `-1`/`0` or a redirect to log in), and `perfpdf_settings`, the sequence table and `_perfpdf_*` order meta are unchanged. A nopriv hook fails the spec, except the download link's, which must send a logged-out visitor to the login screen |
| `textdomain.spec.ts` | site and administrator in German with a test-only `.mo` for our domain (`fixtures/languages/`, copied into `wp-content/languages/plugins` for the run): our tabs show the translated string, and the Settings and Status tabs and the front page log no `_load_textdomain_just_in_time` notice naming `performant-pdf-invoices` |
| `autoload.spec.ts` | autoloaded options grow by at most 2 KB over the same flows (`utils/org-flows.ts`), and `perfpdf_settings` is saved with autoload off |
| `frontend-zero.spec.ts` | SPEC §8 on the front end, plugin active vs inactive: home, shop, a product and the cart logged out, My Account → Orders and View order as an invoiced order's customer. The median query count of 5 runs is equal on every page; no response names our folder; no request includes a `vendor-prefixed/` file or a class outside the spec's `FRONT_END_CLASSES`. Times and peak memory are reported in the attached table, not enforced. `fixtures/perf-harness.php` logs each request as a must-use plugin, removed after the run; `fixtures/frontend-zero.php` makes and removes the customer, product and order (checkout: #35) |
| `a11y.spec.ts` | axe-core (`utils/axe.ts`): no serious or critical violations on the Settings tab and the Status tab, empty and with an invoice |
| `upgrade.spec.ts` | upgrading from every released version keeps data and settings |
| `pain-p1-currency.spec.ts` | P1 (SPEC §3): an EUR store with `,` decimals prints `1.234,50` and `€`, never ` EUR`; a USD store prints `$` |
| `pain-p2-overrides.spec.ts` | P2: the fixture theme's `woocommerce/pdf/invoice.php` is used, the plugin's template otherwise (both `@version 1`); a 200-line order prints first to last line within SPEC §8's 3 s |
| `pain-p3-scripts.spec.ts` | P3: "Zoë Müller", Greek "Αθήνα" and Cyrillic "Москва" come back out of the PDF unchanged (RTL and CJK: `tests/e2e/rtl.spec.ts`) |

The pain specs follow the store's own path: an order set up through WP-CLI, then "Download invoice (PDF)" on the order screen, read back with `pdftotext` (`tests/e2e/utils/pdf-text.ts`). They fail, never skip, without `pdftotext`.

The specs land here as the screens and flows they test are built (ROADMAP *Now*). This folder is copied from the pilot into the shared template in factory PLAN Phase 6; until then, edit it here.

Run it with the rest of the e2e suite: `npx playwright test` (or only this folder: `npx playwright test tests/e2e/org`).
