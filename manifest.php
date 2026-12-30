<?php
return [
    'pluginVersion' => 'v1.0.5',
    'pluginName' => 'zenX Returns & Exchanges',
    'pluginDescription' => 'Self-serve returns and exchanges (RMA) for Zen Cart 2.2.2: customers start a return from My Account or guest order lookup, pick items/quantities/reason/condition, choose refund, store credit or exchange, and get an RMA number with a printable packing slip and barcode. Rules engine for return window (with per-category overrides), non-returnable models, restocking fee, who pays return shipping, and auto-approve or manual approval. Status pipeline with customer emails and return tracking. Admin receiving/inspection screen with restock-to-inventory, refund recording, exchange order creation, and return reports. Encapsulated, no core edits.',
    'pluginAuthor' => 'zenX',
    'pluginId' => 0,
    'zcVersions' => ['v200', 'v201', 'v210', 'v221', 'v222', 'v223'],
    'changelog' => 'v1.0.5 2026-12-30: Hardcoded-settings audit: RMA number prefix, aging-report days, and customer/admin email subjects are now settings (general defaults shown beside each field). Restocking %, window, reasons/conditions were already settings. Existing values/behavior unchanged. v1.0.4 2026-12-30: Branded RMA customer/admin emails with return item table and branded printable packing slip (store header with logo, navy headings/table); plain-text part unchanged. The direct mail() fallback now respects SEND_EMAILS. No settings or data changes. v1.0.3 2026-12-30: direct-access guards on plugin PHP files (typing a plugin file URL now shows Illegal Access instead of a server error). v1.0.2 2026-12-23: compatibility widened to Zen Cart 2.0.0-2.2.3 (manifest zcVersions now v200/v201/v210/v221/v222/v223; installer configuration key/group writes now fall back on 2.0.0 and use the 2.0.1 string-title group signature; no settings or data changes). v1.0.1 2026-12-21: admin layout only — tabs, sectioned settings with search and sticky save, detail section tabs. v1.0.0 2026-12-20: initial release.',
    'github_repo' => '',
    'pluginGroups' => [],
    'removesOldVersions' => true,
];
