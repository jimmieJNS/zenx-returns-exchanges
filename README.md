# zenX Returns & Exchanges (RMA) v1.0.6

Self-serve returns and exchanges for Zen Cart 2.0.0-2.2.3. Encapsulated plugin — no core edits.

## What it does
- Customers start a return from **My Account > Returns & Exchanges**, from a **Return items** button on order detail, or as a **guest** with order number + email.
- Pick items and quantities (already-returned quantities are deducted), reason, condition, optional photo, and resolution: **refund, store credit, or exchange**.
- Rules engine: return window in days with per-category overrides, non-returnable models, restocking fee %, who pays return shipping (customer / store / prepaid label), eligible order statuses, auto-approve or manual approval.
- Every return gets an **RMA number**, a customer status page (secure token link), a **printable packing slip with barcode**, return tracking entry, and **emails at each step**.
- Status pipeline: Requested → Approved → In Transit → Received → Inspected → Refunded / Exchanged / Denied / Closed.
- Admin (**Customers > zenX Returns & Exchanges**): filter/search, approve/deny, receiving & inspection with **restock-to-inventory** (or quarantine/damaged/dispose, never double-restocks), refund amount/method recording, **exchange order creation**, settings, and reports (by status/reason, restocking fees, aging, most-returned products).
- If zenX Store Credit is installed, marking a return Refunded with method *Store credit* posts the credit automatically; it works standalone without it. Actual money refunds are issued in your payment gateway/POS as usual and recorded here.

## Install
1. Copy the `ZenxReturns` folder into `zc_plugins/` (or upload the zip in Plugin Manager where supported).
2. Admin > Modules > Plugin Manager > zenX Returns & Exchanges > Install, then enable it.
3. Set your rules in **Configuration > zenX Returns & Exchanges** (or Customers > zenX Returns & Exchanges > Settings): window, restocking %, return address, who pays shipping.
4. Link customers to `index.php?main_page=zenx_returns` anywhere you like; the My Account link and order-detail button are added automatically.

## Upgrade
Replace the plugin folder with the new version and run Plugin Manager upgrade. Tables, settings and return history are preserved.

## Uninstall
Plugin Manager > Uninstall deregisters the admin page and removes settings. Return tables/history are **retained** so records are never destroyed. To purge everything manually after uninstall:
```sql
DROP TABLE IF EXISTS zenx_rma_history, zenx_rma_items, zenx_rma_requests;
```
(add your DB prefix if you use one).

## License
GPL v2 or later. See LICENSE.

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
