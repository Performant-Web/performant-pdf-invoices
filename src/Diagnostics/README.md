# src/Diagnostics/: the shared Copy diagnostics block

The Copy diagnostics block every Performant plugin prints (factory CORE C8; design:
[SPEC §7](../../SPEC.md#7-design)), under `Performant\PdfInvoices\Diagnostics`. `Diagnostics::text()` (in `src/`)
creates a `DiagnosticsBlock`, adds the plugin's own sections with `add_section()`, and calls `text()`; the block
writes the header, Environment, Active plugins and Theme, then those sections, all through one sanitising gate (no
emails, no URLs beyond the home URL's scheme and host, no server paths). The Support tab and Site Health read it.

**Copied unchanged, namespace apart, from performant-cron-manager, and it must stay so**: both plugins' blocks then
parse the same way. Don't edit it here; change it there first and copy it back.

| Class | What it does | Hooks or public methods | Tests |
| --- | --- | --- | --- |
| `DiagnosticsBlock` | Builds and sanitises the plain-text block | `__construct( $plugin_name, $plugin_version )`, `add_section()`, `text()` | `DiagnosticsTest`; e2e `support` |

PHPUnit tests are in `tests/phpunit/<name>.php`; e2e specs in `tests/e2e/<name>.spec.ts`.
