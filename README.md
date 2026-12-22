# zenX Returns & Exchanges (RMA) v1.0.1

Self-serve returns and exchanges for Zen Cart 2.2.2. Encapsulated plugin — no core edits.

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
