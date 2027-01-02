# Roadmap

**Now: v0.1** (the free scope in SPEC §6). The planner fills this repo's queue with `ready` issues from SPEC.md (factory#343); the developer workflow takes the highest-priority, then oldest, pickable one every 30 minutes (factory DECISIONS rows 90 and 94).

**Then: v0.2** (SPEC §12; Mike, 2026-12-25, on #212: v0.2 issues do not wait for a release). Build order, after the v0.1 milestones:
1. F9 Tax summary (adds `tax_summary` to the snapshot; F10 needs it).
2. F10 UBL 2.1 e-invoice (`Einvoice\UblInvoice`, `Einvoice\UblRules`, the download and the order box link).
3. F11 E-invoice by email (the `attach_einvoice` setting and `Einvoice\EinvoiceAttachment`).
4. The status check, the diagnostics line and the extra visual fixture.

**Next:** feedback from the first users, then the Pro candidates in SPEC §6 (in the Pro repo, once v0.1 ships). **Then: v0.3** is Factur-X/ZUGFeRD (F12, SPEC §13; free, Mike 2027-01-01, on #255; the spike #260 found Dompdf can write the PDF/A-3b, so no new library). The Peppol BIS 3.0 profile is Pro, with the B2B fields, after the first release (#256, Mike 2027-01-01).
