# zenX Returns & Exchanges — Instructions

## For the store owner
1. **Install:** Plugin Manager > zenX Returns & Exchanges > Install + Enable.
2. **Set your rules** (Configuration > zenX Returns & Exchanges):
   - *Return Window* — days from purchase (0 = no limit). *Per-Category Windows* overrides by master category, e.g. `12:14,25:60`.
   - *Non-Returnable Models* — comma list of models that can never be returned online.
   - *Restocking Fee %* — deducted from refunds (0 = none).
   - *Auto-Approve* — on = eligible returns approve instantly; off = you review first (customers are told not to ship until approved).
   - *Who Pays Return Shipping* — customer, store, or prepaid label after approval.
   - *Return Ship-To Address* — blank uses your store address.
   - Reasons/conditions lists, guest lookup, eligible order statuses, and email toggles are all configurable.
3. **Work a return:** Customers > zenX Returns & Exchanges > Open. Approve or deny, then when the box arrives use *Receiving & inspection*: enter received quantities and disposition (Restock adds stock back once; Quarantine/Damaged/Dispose do not). Set the refund amount/method and mark Refunded after issuing payment in your gateway/POS. For exchanges, *Create exchange order* makes a $0 order to review/edit before shipping.
4. **Reports** tab: returns by status/reason, restocking fees collected, refunded total, aging open RMAs, most-returned products.

## For customers (what they see)
My Account > Returns & Exchanges (or guest order lookup) → pick items/quantities/reason/condition → choose refund, store credit or exchange → RMA number by email → print the packing slip, ship after approval, add tracking on the return page, and get emailed at every step.

## Notes
- Quantities already claimed by an open RMA can't be returned twice.
- Customer photos (JPG/PNG/WebP, max 5 MB) are stored in `images/zenx_rma/`.
- Uninstall keeps return records; purge SQL is in the README.

## v1.0.2 (2026-12-23)

Compatibility widened to Zen Cart 2.0.0-2.2.3 (PHP 8.0+). Installer configuration key/group writes now fall back on 2.0.0 and use the 2.0.1 string-title group signature. No settings or data changes; upgrade via Plugin Manager as usual and delete the old version folder afterwards.


## v1.0.3 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.

## v1.0.4 (2026-12-30)

Branded RMA customer/admin emails with return item table and branded printable packing slip (store header with logo, navy headings/table); plain-text part unchanged. The direct mail() fallback now respects SEND_EMAILS. No settings or data changes.

## v1.0.5 (2026-12-30)

Hardcoded-settings audit: RMA number prefix, aging-report days, and customer/admin email subjects are now settings (general defaults shown beside each field). Restocking %, window, reasons/conditions were already settings. Existing values/behavior unchanged.

## v1.0.6 (2026-12-30)

Admin list pagination/archive: the old silent 200-row cap is gone.
Working / Archived / All tabs with counts (Working is the default —
open returns plus finished ones from the last Archive After days,
default 365; Archived is refunded / exchanged / denied / cancelled /
closed older than that; 0 archives finished returns right away).
Real pagination with a Returns Per Page setting (default 25, staff
can pick 10/25/50/100 on the list), numbered First/Previous/Next/
Last pager, Showing X-Y of Z, search (now also product/model and
exchange order #), status filter with counts, and From/To date
filters that all carry through the pager. Archiving only changes
which tab shows a return — nothing is deleted, and explicit
status/search/date links search All. Two new settings (Settings >
Admin list & archive); no table changes, no return/email/refund/
exchange behavior changes.
