# Performant PDF Invoices for WooCommerce

> **In development.** Not released yet; nothing here is ready to install. Follow progress in the issues.

PDF invoices and packing slips for WooCommerce that don't break on update: issued invoices never change and a failed PDF never delays an order email.

- What it will do: [SPEC.md](SPEC.md)
- What's next: [ROADMAP.md](ROADMAP.md)
- Working in this repo (people and agents): [AGENTS.md](AGENTS.md)
- Plugin page: [performantweb.com/plugins/pdf-invoices](https://performantweb.com/plugins/pdf-invoices)

Free and GPL. Part of the [Performant](https://performantweb.com) plugin collection.

## WordPress.org review notes

What ships in `vendor-prefixed/` (Dompdf and the libraries it needs, prefixed with Strauss), checked against the [Detailed Plugin Guidelines](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/) on 2026-12-15 (#54). The plugin is "GPLv2 or later" (`readme.txt`, `composer.json`). A finding is a proposal for a follow-up issue, not a change made here.

### 1. Licences (guideline 1)

> "Although any GPL-compatible license is acceptable, using the same license as WordPress — "GPLv2 or later" — is strongly recommended. All code, data, and images — anything stored in the plugin directory hosted on WordPress.org — must comply with the GPL or a GPL-Compatible license. Included third-party libraries, code, images, or otherwise, must be compatible."
> — [Guideline 1](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/#1-plugins-must-be-compatible-with-the-gnu-general-public-license), which points to the [GNU GPL-compatible licence list](https://www.gnu.org/licenses/license-list.html#GPLCompatibleLicenses).

| Bundled | Version | Licence (from its `composer.json` and licence file) | GNU list entry | Result |
| --- | --- | --- | --- | --- |
| `dompdf/dompdf` | 3.1.6 | `LGPL-2.1`; `LICENSE.LGPL` | [LGPLv2.1](https://www.gnu.org/licenses/license-list.html#LGPLv2.1) | Pass |
| `dompdf/php-font-lib` | 1.0.2 | `LGPL-2.1-or-later`; `LICENSE` | [LGPLv2.1](https://www.gnu.org/licenses/license-list.html#LGPLv2.1) | Pass |
| `dompdf/php-svg-lib` | 1.0.2 | `LGPL-3.0-or-later`; `LICENSE` (LGPL 3) | [LGPLv3](https://www.gnu.org/licenses/license-list.html#LGPLv3) | Finding A |
| `masterminds/html5` | 2.13.0 | `MIT`; `LICENSE.txt` | [Expat](https://www.gnu.org/licenses/license-list.html#Expat) | Pass |
| `sabberworm/php-css-parser` | 9.5.0 | `MIT`; `LICENSE` | [Expat](https://www.gnu.org/licenses/license-list.html#Expat) | Pass |
| DejaVu fonts (`dompdf/dompdf/lib/fonts/DejaVu*.ttf`, 12 files) | as Dompdf 3.1.6 | Bitstream Vera licence, with DejaVu's changes in the public domain; the notice is inside each `.ttf` (name table), with no separate file | Fonts section | Finding B |
| Core 14 font metrics (`lib/fonts/*.afm`, 14 files) | as Dompdf 3.1.6 | Adobe's AFM licence in `lib/fonts/mustRead.html`: "may be used, copied, and distributed for any purpose and without charge, with or without modification", keeping the notices | none | Finding B |
| sRGB profile (`lib/res/sRGB2014.icc`) | as Dompdf 3.1.6 | ICC licence in `lib/res/sRGB2014.icc.LICENSE`: "may be copied, distributed, embedded, made, used, and sold without restriction" | none | Finding B |

Dompdf's `composer.json` says `LGPL-2.1` (no "or later"). That is still compatible: LGPL 2.1 section 3 lets the code be used under "version 2 ... or any later version" of the GPL.

- **Finding A.** php-svg-lib is LGPL 3, not the LGPL 2.1 or MIT the licence decision assumed. The GNU list marks LGPLv3 compatible with GPLv3, not GPLv2. The plugin's own code can stay "GPLv2 or later". The zip as a whole can be distributed only under GPLv3 terms because of the "or later". Proposed: a `needs-human` (licensing) issue to decide whether `readme.txt` says so.
- **Finding B.** The fonts, the font metrics and the ICC profile are data, and guideline 1 covers data. Their licences are free and permissive. The Bitstream Vera licence is not GPL, and neither of the other two is on the GNU list's code licences. The GNU page wasn't reachable from this check's environment, so its fonts section was not read here. Proposed: a `needs-human` (licensing) issue to read the GNU list's font and data entries, and to decide whether to ship DejaVu's `LICENSE` as a file next to the fonts.

### 2. Licence files are in the zip

The zip is built from the repo minus `.distignore` (`npm run dist`, then `zip`, as in CI's plugin-check job). `.distignore` doesn't exclude anything under `vendor-prefixed/`, so the built zip has every licence and notice file:

```
vendor-prefixed/dompdf/dompdf/LICENSE.LGPL
vendor-prefixed/dompdf/dompdf/AUTHORS.md
vendor-prefixed/dompdf/dompdf/VERSION
vendor-prefixed/dompdf/dompdf/lib/fonts/mustRead.html
vendor-prefixed/dompdf/dompdf/lib/res/sRGB2014.icc.LICENSE
vendor-prefixed/dompdf/php-font-lib/LICENSE
vendor-prefixed/dompdf/php-svg-lib/LICENSE
vendor-prefixed/dompdf/php-svg-lib/AUTHORS.md
vendor-prefixed/masterminds/html5/LICENSE.txt
vendor-prefixed/masterminds/html5/CREDITS
vendor-prefixed/sabberworm/php-css-parser/LICENSE
```

Result: pass (the DejaVu notice is in the font files themselves; see finding B).

### 3. Human-readable code (guideline 4)

> "Obscuring code by hiding it with techniques or systems similar to p,a,c,k,e,r's obfuscate feature, uglify's mangle, or unclear naming conventions such as $z12sdf813d, is not permitted in the directory."
> — [Guideline 4](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/#4-code-must-be-mostly-human-readable)

- There are no `*.min.*` files, and all 224 PHP files are the upstream source. Strauss changes only namespaces and class names (`Performant\PdfInvoices\Vendor\`).
- The longest line in any PHP file is 671 characters: the inline SVG for Dompdf's broken-image placeholder (`src/Image/Cache.php:47`). The next longest is 379 characters.
- `eval` appears only in Dompdf's `PhpEvaluator`, which runs inline PHP only when `isPhpEnabled` is on. `src/Pdf.php` turns it off. `base64_decode` decodes data URIs and font data, not hidden code.

Result: pass.

### 4. No remote loading (guideline 8)

> "Externally loading code from documented services is permitted, however all communication must be made as securely as possible. Executing outside code within a plugin when not acting as a service is not allowed."
> — [Guideline 8](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/#8-plugins-may-not-send-executable-code-via-third-party-systems)

- `.wporg-readiness.json` allows five hosts. Here is where each appears in the bundled code:
  - `www.aiim.org`, `purl.org` and `ns.adobe.com`: XML namespaces written into a PDF's XMP metadata (`lib/Cpdf.php`).
  - `www.adobe.com`: the source link in `lib/fonts/mustRead.html`.
  - `github.com`: homepage fields and comments.
  
  None of them is fetched.
- Dompdf runs with remote loading, PHP and JavaScript off, and file access is limited to the plugin and uploads (`src/Pdf.php`, `print_html()`). `PdfTest::test_a_remote_image_is_never_fetched` (#20) proves no HTTP request is made.

Result: pass.

### 5. Versions match `composer.lock`

- Dompdf's `VERSION` file reads `3.1.6`, and `composer.lock` pins `v3.1.6`.
- The other packages' `composer.json` files carry no version. Their versions are fixed by `bin/prefix --check` in CI's lint job ("vendor-prefixed/ matches composer.lock"). That step rebuilds `vendor-prefixed/` from the lock file and fails on any difference. It passed on `main` at `d17a89e`.

Result: pass.
