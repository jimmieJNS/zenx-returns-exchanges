<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
/**
 * zenX Returns & Exchanges — admin.
 * List/filter, detail with status pipeline, receiving/inspection with
 * restock-to-inventory, refund recording, exchange order creation,
 * settings, and reports.
 */
require 'includes/application_top.php';
require_once __DIR__ . '/includes/classes/ZenxReturnsManager.php';

function zr_e($v) { return ZenxReturnsManager::e($v); }
// zen_href_link() already returns &amp; for href use; escaping again
// double-encodes to &amp;amp; and the browser requests amp;action=...
function zr_url($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8', false); }
function zr_qty($v) { return rtrim(rtrim(number_format((float)$v, 2), '0'), '.'); }
$adminId = isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : 0;
$action = (string)($_GET['action'] ?? '');
$rmaId = (int)($_GET['rma_id'] ?? $_POST['rma_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['securityToken']) || !isset($_SESSION['securityToken']) || $_POST['securityToken'] !== $_SESSION['securityToken']) {
        $messageStack->add_session('Security token mismatch', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_RETURNS));
    }
    if ($action === 'settings') {
        $keys = ['ZENX_RMA_ENABLED','ZENX_RMA_WINDOW_DAYS','ZENX_RMA_CATEGORY_WINDOWS','ZENX_RMA_NONRETURNABLE_MODELS',
            'ZENX_RMA_RESTOCKING_PERCENT','ZENX_RMA_AUTO_APPROVE','ZENX_RMA_ALLOW_GUEST','ZENX_RMA_WHO_PAYS_SHIPPING',
            'ZENX_RMA_ELIGIBLE_STATUSES','ZENX_RMA_REASONS','ZENX_RMA_CONDITIONS','ZENX_RMA_RETURN_ADDRESS',
            'ZENX_RMA_INSTRUCTIONS','ZENX_RMA_EMAIL_CUSTOMER','ZENX_RMA_EMAIL_ADMIN','ZENX_RMA_ADMIN_EMAIL',
            'ZENX_RMA_NUMBER_PREFIX','ZENX_RMA_AGING_DAYS','ZENX_RMA_LIST_PER_PAGE','ZENX_RMA_ARCHIVE_AFTER_DAYS','ZENX_RMA_EMAIL_SUBJECT_CUSTOMER','ZENX_RMA_EMAIL_SUBJECT_ADMIN'];
        foreach ($keys as $key) {
            if (!isset($_POST[$key])) continue;
            $val = trim((string)$_POST[$key]);
            $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '" . zen_db_input($val)
                . "', last_modified = NOW() WHERE configuration_key = '" . $key . "'");
        }
        $messageStack->add_session('zenX Returns settings saved', 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_RETURNS, 'action=settings'));
    }
    $rma = $rmaId > 0 ? ZenxReturnsManager::getRequest($rmaId) : null;
    if (!$rma) {
        $messageStack->add_session('Return not found', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_RETURNS));
    }
    if ($action === 'status') {
        $status = (string)($_POST['status'] ?? '');
        $comment = trim((string)($_POST['comment'] ?? ''));
        $notify = !empty($_POST['notify']);
        if (isset($_POST['refund_amount'])) {
            $db->Execute("UPDATE " . ZenxReturnsManager::requestsTable()
                . " SET refund_amount = " . max(0, (float)$_POST['refund_amount'])
                . ", refund_method = '" . zen_db_input(substr((string)($_POST['refund_method'] ?? ''), 0, 32)) . "'"
                . ", admin_comment = '" . zen_db_input(substr($comment, 0, 2000)) . "' WHERE rma_id = " . $rmaId);
            $rma = ZenxReturnsManager::getRequest($rmaId);
        }
        if ($status === 'refunded' && ($rma['refund_method'] ?? '') === 'store_credit'
            && class_exists('ZenxStoreCreditManager') && method_exists('ZenxStoreCreditManager', 'addCredit')) {
            ZenxStoreCreditManager::addCredit((int)$rma['customers_id'], (float)$rma['refund_amount'],
                'Return ' . $rma['rma_number'] . ' store credit');
        }
        ZenxReturnsManager::setStatus($rmaId, $status, $comment, $adminId, $notify);
        $messageStack->add_session('Return ' . $rma['rma_number'] . ' updated to ' . ZenxReturnsManager::statusLabel($status), 'success');
    } elseif ($action === 'receive') {
        $restockedTotal = ZenxReturnsManager::receiveItems($rmaId,
            is_array($_POST['qty_received'] ?? null) ? $_POST['qty_received'] : [],
            is_array($_POST['disposition'] ?? null) ? $_POST['disposition'] : []);
        $comment = trim((string)($_POST['comment'] ?? ''));
        $note = 'Receiving/inspection saved' . ($restockedTotal > 0 ? '; ' . zr_qty($restockedTotal) . ' unit(s) restocked to inventory' : '') . '.'
            . ($comment !== '' ? ' ' . $comment : '');
        $newStatus = (string)($_POST['status'] ?? 'inspected');
        if (!in_array($newStatus, ['received','inspected'], true)) $newStatus = 'inspected';
        ZenxReturnsManager::setStatus($rmaId, $newStatus, $note, $adminId, !empty($_POST['notify']));
        $messageStack->add_session('Receiving saved for ' . $rma['rma_number'], 'success');
    } elseif ($action === 'exchange_order') {
        [$newOrderId, $err] = ZenxReturnsManager::createExchangeOrder($rma, $adminId);
        if ($err === 'already exists') {
            $messageStack->add_session('Exchange order #' . $newOrderId . ' already exists for this return', 'caution');
        } elseif ($err !== '') {
            $messageStack->add_session($err, 'error');
        } else {
            $messageStack->add_session('Exchange order #' . $newOrderId . ' created — review/edit it in Orders before shipping', 'success');
        }
    }
    zen_redirect(zen_href_link(FILENAME_ZENX_RETURNS, 'action=detail&rma_id=' . $rmaId));
}

// ---- data for views ----
$settings = [];
$r = $db->Execute("SELECT configuration_key, configuration_value FROM " . TABLE_CONFIGURATION . " WHERE configuration_key LIKE 'ZENX_RMA_%'");
while (!$r->EOF) { $settings[$r->fields['configuration_key']] = $r->fields['configuration_value']; $r->MoveNext(); }
$detail = null; $detailItems = []; $detailHistory = [];
if ($action === 'detail' && $rmaId > 0) {
    $detail = ZenxReturnsManager::getRequest($rmaId);
    if ($detail) {
        $detailItems = ZenxReturnsManager::items($rmaId);
        $detailHistory = ZenxReturnsManager::history($rmaId);
    }
}
$filterStatus = (string)($_GET['status'] ?? '');
$search = trim((string)($_GET['search'] ?? ''));
$zrDateOk = static function ($v) {
    $v = trim((string)$v);
    if ($v === '') return '';
    $d = DateTime::createFromFormat('Y-m-d', $v);
    return ($d !== false && $d->format('Y-m-d') === $v) ? $v : '';
};
$dateFrom = $zrDateOk($_GET['date_from'] ?? '');
$dateTo = $zrDateOk($_GET['date_to'] ?? '');
if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) { $zrSwap = $dateFrom; $dateFrom = $dateTo; $dateTo = $zrSwap; }
// Working list = open + recent by default. Archived = finished
// (refunded/exchanged/denied/cancelled/closed) older than the
// archive-age setting (0 = archive finished returns immediately).
// Nothing is deleted: Archived and All always reach every return.
// An explicit status/search/date link without a view searches All.
$listView = (string)($_GET['view'] ?? '');
if (!in_array($listView, ['working', 'archived', 'all'], true)) {
    $listView = ($filterStatus !== '' || $search !== '' || $dateFrom !== '' || $dateTo !== '') ? 'all' : 'working';
}
$archiveAfterDays = isset($settings['ZENX_RMA_ARCHIVE_AFTER_DAYS'])
    ? max(0, min(36500, (int)$settings['ZENX_RMA_ARCHIVE_AFTER_DAYS'])) : 365;
$zrArchivedSql = "(status IN ('refunded','exchanged','denied','cancelled','closed')"
    . ($archiveAfterDays > 0
        ? " AND COALESCE(last_modified, date_added) < DATE_SUB(NOW(), INTERVAL " . $archiveAfterDays . " DAY)"
        : '')
    . ')';
$viewCounts = ['working' => 0, 'archived' => 0, 'all' => 0];
$perPageSetting = (int)($settings['ZENX_RMA_LIST_PER_PAGE'] ?? 25);
$perPageSetting = $perPageSetting <= 0 ? 25 : max(5, min(200, $perPageSetting));
$perPageOptions = array_values(array_unique(array_merge([10, 25, 50, 100], [$perPageSetting])));
sort($perPageOptions);
$perPage = in_array((int)($_GET['per_page'] ?? 0), $perPageOptions, true)
    ? (int)$_GET['per_page'] : $perPageSetting;
$zrPage = max(1, (int)($_GET['page'] ?? 1));
$rows = []; $listTotal = 0; $listPages = 1;
if ($action !== 'detail') {
    $r = $db->Execute("SELECT COUNT(*) AS c, COALESCE(SUM(CASE WHEN " . $zrArchivedSql
        . " THEN 1 ELSE 0 END), 0) AS a FROM " . ZenxReturnsManager::requestsTable());
    if (!$r->EOF) {
        $viewCounts['all'] = (int)$r->fields['c'];
        $viewCounts['archived'] = (int)$r->fields['a'];
        $viewCounts['working'] = $viewCounts['all'] - $viewCounts['archived'];
    }
    $where = '1=1';
    if ($listView === 'archived') $where .= " AND " . $zrArchivedSql;
    elseif ($listView === 'working') $where .= " AND NOT " . $zrArchivedSql;
    if ($filterStatus !== '' && isset(ZenxReturnsManager::statuses()[$filterStatus])) $where .= " AND status = '" . $filterStatus . "'";
    if ($dateFrom !== '') $where .= " AND date_added >= '" . $dateFrom . " 00:00:00'";
    if ($dateTo !== '') $where .= " AND date_added < DATE_ADD('" . $dateTo . "', INTERVAL 1 DAY)";
    if ($search !== '') {
        $s = zen_db_input($search);
        $where .= " AND (rma_number LIKE '%" . $s . "%' OR customer_name LIKE '%" . $s . "%' OR customer_email LIKE '%" . $s
            . "%' OR resolution LIKE '%" . $s . "%'"
            . (is_numeric($search) ? " OR orders_id = " . (int)$search . " OR exchange_order_id = " . (int)$search : '')
            . " OR EXISTS (SELECT 1 FROM " . ZenxReturnsManager::itemsTable() . " zi"
            . " WHERE zi.rma_id = " . ZenxReturnsManager::requestsTable() . ".rma_id"
            . " AND (zi.products_name LIKE '%" . $s . "%' OR zi.products_model LIKE '%" . $s . "%')))";
    }
    $r = $db->Execute("SELECT COUNT(*) AS c FROM " . ZenxReturnsManager::requestsTable() . " WHERE " . $where);
    $listTotal = $r->EOF ? 0 : (int)$r->fields['c'];
    $listPages = max(1, (int)ceil($listTotal / $perPage));
    if ($zrPage > $listPages) $zrPage = $listPages;
    $r = $db->Execute("SELECT * FROM " . ZenxReturnsManager::requestsTable() . " WHERE " . $where
        . " ORDER BY rma_id DESC LIMIT " . $perPage . " OFFSET " . (($zrPage - 1) * $perPage));
    while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
}
// reports
$report = ['by_status' => [], 'by_reason' => [], 'restocking' => 0, 'refunded' => 0, 'aging' => 0, 'top_products' => []];
$r = $db->Execute("SELECT status, COUNT(*) AS c FROM " . ZenxReturnsManager::requestsTable() . " GROUP BY status");
while (!$r->EOF) { $report['by_status'][$r->fields['status']] = (int)$r->fields['c']; $r->MoveNext(); }
$r = $db->Execute("SELECT reason, COUNT(*) AS c, COALESCE(SUM(qty_requested),0) AS q FROM " . ZenxReturnsManager::itemsTable() . " GROUP BY reason ORDER BY c DESC LIMIT 10");
while (!$r->EOF) { $report['by_reason'][] = $r->fields; $r->MoveNext(); }
$r = $db->Execute("SELECT COALESCE(SUM(restocking_amount),0) AS fees, COALESCE(SUM(CASE WHEN status='refunded' THEN refund_amount ELSE 0 END),0) AS refunds,"
    . " COALESCE(SUM(CASE WHEN status IN ('requested','approved','in_transit','received','inspected') AND date_added < DATE_SUB(NOW(), INTERVAL " . max(1, (int)ZenxReturnsManager::cfg('AGING_DAYS', '14')) . " DAY) THEN 1 ELSE 0 END),0) AS aging"
    . " FROM " . ZenxReturnsManager::requestsTable());
if (!$r->EOF) { $report['restocking'] = (float)$r->fields['fees']; $report['refunded'] = (float)$r->fields['refunds']; $report['aging'] = (int)$r->fields['aging']; }
$r = $db->Execute("SELECT products_name, products_model, COUNT(*) AS c, COALESCE(SUM(qty_requested),0) AS q FROM "
    . ZenxReturnsManager::itemsTable() . " GROUP BY products_id, products_name, products_model ORDER BY q DESC LIMIT 10");
while (!$r->EOF) { $report['top_products'][] = $r->fields; $r->MoveNext(); }
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.zenx-rma-admin{padding:18px 22px 90px;max-width:1400px}
.zenx-rma-admin h1{font-weight:700;margin:0 0 4px}
.zenx-rma-admin .zr-sub{opacity:.75;margin:0 0 10px}
.zenx-rma-admin .card{background:#fff;border:1px solid #dbe3ec;border-radius:12px;padding:18px;margin:14px 0;box-shadow:0 1px 4px rgba(0,0,0,.06);color:#1c2733}
body.zenx-admin-skin.zenx-dark .zenx-rma-admin .card{background:#1e242e;border-color:#39434f;color:#e2e8f0}
.zenx-rma-admin .zr-tabs{position:sticky;top:0;z-index:30;display:flex;gap:10px;flex-wrap:wrap;margin:14px 0;padding:10px 0;background:#f4f6f9}
body.zenx-admin-skin.zenx-dark .zenx-rma-admin .zr-tabs{background:#161b22}
.zenx-rma-admin .zr-tab{display:inline-block;padding:11px 26px;font-size:16px;font-weight:700;border-radius:999px;border:2px solid #2b6cb0;color:#2b6cb0;background:#fff;text-decoration:none;cursor:pointer}
.zenx-rma-admin .zr-tab:hover{background:#e8f1fa;text-decoration:none;color:#1d4e79}
.zenx-rma-admin .zr-tab.active{background:#2b6cb0;color:#fff}
body.zenx-admin-skin.zenx-dark .zenx-rma-admin .zr-tab{background:#1e242e;color:#8fc1f0;border-color:#8fc1f0}
body.zenx-admin-skin.zenx-dark .zenx-rma-admin .zr-tab:hover{background:#27313f;color:#bcd9f7}
body.zenx-admin-skin.zenx-dark .zenx-rma-admin .zr-tab.active{background:#2b6cb0;color:#fff;border-color:#2b6cb0}
.zenx-rma-admin .zr-chips{display:flex;gap:10px;flex-wrap:wrap;margin:12px 0}
.zenx-rma-admin .zr-chip{background:#eef3f8;border:1px solid #cfdce9;border-radius:999px;padding:7px 16px;font-weight:700;color:#1b3a5c}
body.zenx-admin-skin.zenx-dark .zenx-rma-admin .zr-chip{background:#27313f;border-color:#3d4a5a;color:#cfe2f5}
.zenx-rma-admin .badge{display:inline-block;padding:3px 10px;border-radius:999px;background:#e8eef5;color:#1b3a5c;font-size:12px;font-weight:700;white-space:nowrap}
body.zenx-admin-skin.zenx-dark .zenx-rma-admin .badge{background:#31435a;color:#d6e7f8}
.zenx-rma-admin .badge.zr-good{background:#dff2e2;color:#14532d}
.zenx-rma-admin .badge.zr-bad{background:#fbe0e0;color:#7f1d1d}
.zenx-rma-admin .badge.zr-warn{background:#fdf0d3;color:#713f12}
body.zenx-admin-skin.zenx-dark .zenx-rma-admin .badge.zr-good{background:#1d4028;color:#b7e4c7}
body.zenx-admin-skin.zenx-dark .zenx-rma-admin .badge.zr-bad{background:#4a2222;color:#f3c2c2}
body.zenx-admin-skin.zenx-dark .zenx-rma-admin .badge.zr-warn{background:#4a3a17;color:#f5dfae}
.zenx-rma-admin .zr-toolbar{position:sticky;top:64px;z-index:20;display:flex;gap:12px;flex-wrap:wrap;align-items:end;background:#fff;border:1px solid #dbe3ec;border-radius:12px;padding:14px 16px;margin:14px 0}
body.zenx-admin-skin.zenx-dark .zenx-rma-admin .zr-toolbar{background:#1e242e;border-color:#39434f;color:#e2e8f0}
.zenx-rma-admin .zr-toolbar label{display:block;font-weight:700;margin:0 0 4px}
.zenx-rma-admin .zr-toolbar .zr-grow{flex:1 1 260px}
.zenx-rma-admin table{width:100%}
.zenx-rma-admin .table>tbody>tr>td{vertical-align:middle}
.zenx-rma-admin .zr-section{border:1px solid #dbe3ec;border-radius:12px;margin:14px 0;background:#fff;overflow:hidden}
body.zenx-admin-skin.zenx-dark .zenx-rma-admin .zr-section{background:#1e242e;border-color:#39434f}
.zenx-rma-admin .zr-section>summary{cursor:pointer;font-size:17px;font-weight:700;padding:15px 18px;list-style:none}
.zenx-rma-admin .zr-section>summary::-webkit-details-marker{display:none}
.zenx-rma-admin .zr-section>summary:before{content:"▸ ";color:#2b6cb0}
.zenx-rma-admin .zr-section[open]>summary:before{content:"▾ "}
.zenx-rma-admin .zr-rows{padding:2px 18px 14px}
.zenx-rma-admin .zr-row{display:grid;grid-template-columns:minmax(220px,1fr) minmax(240px,1.2fr);gap:18px;padding:13px 0;border-top:1px solid #e6edf4;align-items:start}
body.zenx-admin-skin.zenx-dark .zenx-rma-admin .zr-row{border-top-color:#333c48}
.zenx-rma-admin .zr-row label{font-weight:700;display:block;margin:0}
.zenx-rma-admin .zr-help{opacity:.72;font-size:13px;margin-top:3px}
.zenx-rma-admin .zr-savebar{position:sticky;bottom:0;z-index:25;display:flex;gap:14px;align-items:center;background:#fff;border:1px solid #dbe3ec;border-radius:12px;padding:13px 16px;margin-top:16px;box-shadow:0 -2px 10px rgba(0,0,0,.08)}
body.zenx-admin-skin.zenx-dark .zenx-rma-admin .zr-savebar{background:#232b36;border-color:#39434f;color:#e2e8f0}
.zenx-rma-admin .zr-unsaved{display:none;font-weight:700;color:#92400e;background:#fef3c7;border-radius:999px;padding:5px 13px}
body.zenx-admin-skin.zenx-dark .zenx-rma-admin .zr-unsaved{color:#fde68a;background:#4a3a17}
.zenx-rma-admin .zr-unsaved.on{display:inline-block}
.zenx-rma-admin .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:14px}
.zenx-rma-admin .zr-stat{font-size:26px;font-weight:800}
.zenx-rma-admin .zr-detail-panel{display:none}
.zenx-rma-admin .zr-detail-panel.active{display:block}
.zenx-rma-admin.no-js .zr-detail-panel{display:block}
.zenx-rma-admin input,.zenx-rma-admin select,.zenx-rma-admin textarea{max-width:100%}
@media(max-width:760px){.zenx-rma-admin{padding:14px 12px 90px}.zenx-rma-admin .zr-row{grid-template-columns:1fr;gap:6px}.zenx-rma-admin .zr-toolbar{top:0}.zenx-rma-admin .zr-tab{padding:9px 17px;font-size:15px}}
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid zenx-rma-admin no-js" id="zenxRmaAdmin">
<h1>zenX Returns &amp; Exchanges</h1>
<p class="zr-sub">Work returns, set your rules, and see return reports — each tab is its own page. Storefront: <a href="<?php echo zr_url(zen_catalog_href_link('zenx_returns')); ?>" target="_blank">index.php?main_page=zenx_returns</a></p>
<nav class="zr-tabs">
<a class="zr-tab<?php echo ($action !== 'settings' && $action !== 'reports') ? ' active' : ''; ?>" href="<?php echo zr_url(zen_href_link(FILENAME_ZENX_RETURNS)); ?>">All returns</a>
<a class="zr-tab<?php echo $action === 'settings' ? ' active' : ''; ?>" href="<?php echo zr_url(zen_href_link(FILENAME_ZENX_RETURNS, 'action=settings')); ?>">Settings</a>
<a class="zr-tab<?php echo $action === 'reports' ? ' active' : ''; ?>" href="<?php echo zr_url(zen_href_link(FILENAME_ZENX_RETURNS, 'action=reports')); ?>">Reports</a>
</nav>

<?php if ($action === 'settings') { ?>
<div class="zr-toolbar">
<div class="zr-grow"><label for="zrSettingsSearch">Search settings</label>
<input type="search" id="zrSettingsSearch" class="form-control" placeholder="Try: restocking, guest, email, window"></div>
<div><button type="button" class="btn btn-default" id="zrExpandAll">Expand all</button>
<button type="button" class="btn btn-default" id="zrCollapseAll">Collapse all</button></div>
</div>
<p>These are the same values as Configuration &gt; zenX Returns &amp; Exchanges.</p>
<?php echo zen_draw_form('zr_settings', FILENAME_ZENX_RETURNS, 'action=settings', 'post', 'id="zrSettingsForm"');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']);
$sections = [
 'General &amp; eligibility' => [
  'ZENX_RMA_ENABLED' => ['Returns enabled', 'bool', 'Turn the whole returns system on or off.'],
  'ZENX_RMA_WINDOW_DAYS' => ['Return window (days)', 'text', 'Days from purchase a return can be started. 0 = no limit.'],
  'ZENX_RMA_CATEGORY_WINDOWS' => ['Per-category windows', 'text', 'Overrides by master category, e.g. 12:14,25:60.'],
  'ZENX_RMA_NONRETURNABLE_MODELS' => ['Non-returnable models', 'text', 'Comma list of models that can never be returned online.'],
  'ZENX_RMA_ELIGIBLE_STATUSES' => ['Eligible order status IDs', 'text', 'Blank = any status can start a return.'],
  'ZENX_RMA_ALLOW_GUEST' => ['Allow guest order lookup', 'bool', 'Guests start a return with order number + email.'],
  'ZENX_RMA_AUTO_APPROVE' => ['Auto-approve eligible returns', 'bool', 'On = approved instantly. Off = you review first.'],
 ],
 'Fees &amp; shipping' => [
  'ZENX_RMA_RESTOCKING_PERCENT' => ['Restocking fee %', 'text', 'Deducted from refunds. 0 = none.'],
  'ZENX_RMA_WHO_PAYS_SHIPPING' => ['Who pays return shipping', 'pays', 'Customer, store, or a prepaid label after approval.'],
 ],
 'Customer choices' => [
  'ZENX_RMA_REASONS' => ['Return reasons', 'text', 'Comma list customers pick from.'],
  'ZENX_RMA_CONDITIONS' => ['Item conditions', 'text', 'Comma list customers pick from.'],
 ],
 'Address &amp; instructions' => [
  'ZENX_RMA_RETURN_ADDRESS' => ['Return ship-to address', 'area', 'Blank uses your store address.'],
  'ZENX_RMA_INSTRUCTIONS' => ['Customer instructions', 'area', 'Optional extra wording shown to customers.'],
 ],
 'Admin list &amp; archive' => [
  'ZENX_RMA_LIST_PER_PAGE' => ['Returns per page', 'text', 'Default: 25. How many returns each page of the admin list shows; staff can pick a different count on the list itself.'],
  'ZENX_RMA_ARCHIVE_AFTER_DAYS' => ['Archive finished returns after (days)', 'text', 'Default: 365. Refunded / exchanged / denied / cancelled / closed returns older than this move off the Working list onto the Archived tab. 0 archives them as soon as they finish. Archiving only changes which tab shows them — nothing is deleted.'],
 ],
 'Email notifications' => [
  'ZENX_RMA_EMAIL_CUSTOMER' => ['Email customer on updates', 'bool', 'Status-change emails to the customer.'],
  'ZENX_RMA_EMAIL_ADMIN' => ['Email admin on new return', 'bool', 'Notify the store when a return is started.'],
  'ZENX_RMA_ADMIN_EMAIL' => ['Admin notification email', 'text', 'Blank = store owner email.'],
  'ZENX_RMA_NUMBER_PREFIX' => ['RMA number prefix', 'text', 'Default: RMA- (e.g. RMA-20261230-12).'],
  'ZENX_RMA_AGING_DAYS' => ['Aging report days', 'text', 'Default: 14. Open returns older than this count as aging.'],
  'ZENX_RMA_EMAIL_SUBJECT_CUSTOMER' => ['Customer email subject', 'text', 'Default: {store_name} return {rma_number} — {status}. Blank uses the default.'],
  'ZENX_RMA_EMAIL_SUBJECT_ADMIN' => ['Admin email subject', 'text', 'Default: New return request {rma_number} (order #{order_id}). Blank uses the default.'],
 ],
];
foreach ($sections as $sectionTitle => $fields) {
    echo '<details class="zr-section" open><summary>' . $sectionTitle . '</summary><div class="zr-rows">';
    foreach ($fields as $key => [$label, $type, $help]) {
        $val = $settings[$key] ?? '';
        echo '<div class="zr-row" data-search="' . zr_e(strtolower($label . ' ' . $help . ' ' . $key)) . '"><div><label for="' . $key . '">' . zr_e($label) . '</label><div class="zr-help">' . zr_e($help) . '</div></div><div>';
        if ($type === 'bool') {
            echo '<select id="' . $key . '" name="' . $key . '" class="form-control"><option value="true"' . ($val === 'true' ? ' selected' : '') . '>Yes</option>'
                . '<option value="false"' . ($val !== 'true' ? ' selected' : '') . '>No</option></select>';
        } elseif ($type === 'pays') {
            echo '<select id="' . $key . '" name="' . $key . '" class="form-control">';
            foreach (['customer' => 'Customer pays', 'store' => 'Store covers it', 'label' => 'Prepaid label after approval'] as $v => $t) {
                echo '<option value="' . $v . '"' . ($val === $v ? ' selected' : '') . '>' . $t . '</option>';
            }
            echo '</select>';
        } elseif ($type === 'area') {
            echo '<textarea id="' . $key . '" name="' . $key . '" class="form-control" rows="3">' . zr_e($val) . '</textarea>';
        } else {
            echo '<input type="text" id="' . $key . '" name="' . $key . '" class="form-control" value="' . zr_e($val) . '">';
        }
        echo '</div></div>';
    }
    echo '</div></details>';
}
?>
<div class="zr-savebar"><button type="submit" class="btn btn-primary btn-lg">Save settings</button>
<span class="zr-unsaved" id="zrUnsaved">Unsaved changes</span></div>
</form>

<?php } elseif ($action === 'reports') { ?>
<div class="zr-chips">
<span class="zr-chip">Restocking fees: <?php echo zr_e(ZenxReturnsManager::money($report['restocking'])); ?></span>
<span class="zr-chip">Refunded: <?php echo zr_e(ZenxReturnsManager::money($report['refunded'])); ?></span>
<span class="zr-chip">Open older than <?php echo max(1, (int)ZenxReturnsManager::cfg('AGING_DAYS', '14')); ?> days: <?php echo (int)$report['aging']; ?></span>
</div>
<div class="grid">
<div class="card"><h3>By status</h3><ul>
<?php $anyStatus = false; foreach (ZenxReturnsManager::statuses() as $key => $label) { if (!empty($report['by_status'][$key])) { $anyStatus = true; ?>
<li><?php echo zr_e($label); ?>: <strong><?php echo (int)$report['by_status'][$key]; ?></strong></li><?php } } if (!$anyStatus) { ?><li>No returns yet.</li><?php } ?>
</ul></div>
<div class="card"><h3>Money</h3>
<p>Restocking fees (all RMAs)</p><p class="zr-stat"><?php echo zr_e(ZenxReturnsManager::money($report['restocking'])); ?></p>
<p>Refunded</p><p class="zr-stat"><?php echo zr_e(ZenxReturnsManager::money($report['refunded'])); ?></p>
<p>Open RMAs older than <?php echo max(1, (int)ZenxReturnsManager::cfg('AGING_DAYS', '14')); ?> days: <strong><?php echo (int)$report['aging']; ?></strong></p></div>
<div class="card"><h3>Top reasons</h3><ul>
<?php if (empty($report['by_reason'])) { ?><li>No returns yet.</li><?php } foreach ($report['by_reason'] as $row) { ?><li><?php echo zr_e($row['reason']); ?>: <?php echo (int)$row['c']; ?> (<?php echo zr_e(zr_qty($row['q'])); ?> units)</li><?php } ?>
</ul></div>
<div class="card"><h3>Most returned products</h3><ul>
<?php if (empty($report['top_products'])) { ?><li>No returns yet.</li><?php } foreach ($report['top_products'] as $row) { ?><li><?php echo zr_e($row['products_name']); ?><?php if ($row['products_model'] !== '') { ?> (<?php echo zr_e($row['products_model']); ?>)<?php } ?>: <?php echo zr_e(zr_qty($row['q'])); ?> units</li><?php } ?>
</ul></div>
</div>

<?php } elseif ($action === 'detail' && $detail) { $r = $detail;
$badgeClass = in_array($r['status'], ['refunded','exchanged','closed'], true) ? ' zr-good'
    : (in_array($r['status'], ['denied','cancelled'], true) ? ' zr-bad' : ' zr-warn'); ?>
<div class="zr-chips"><span class="zr-chip"><?php echo zr_e($r['rma_number']); ?></span>
<span class="badge<?php echo $badgeClass; ?>"><?php echo zr_e(ZenxReturnsManager::statusLabel((string)$r['status'])); ?></span>
<span class="zr-chip">Refund/credit <?php echo zr_e(ZenxReturnsManager::money((float)$r['refund_amount'])); ?></span></div>
<nav class="zr-tabs" aria-label="Return sections">
<button type="button" class="zr-tab zr-detail-tab active" data-panel="zrOverview">Overview</button>
<button type="button" class="zr-tab zr-detail-tab" data-panel="zrReceiving">Receiving &amp; inspection</button>
<button type="button" class="zr-tab zr-detail-tab" data-panel="zrStatusPanel">Status, refund &amp; exchange</button>
<button type="button" class="zr-tab zr-detail-tab" data-panel="zrHistory">History</button>
</nav>

<section class="zr-detail-panel active" id="zrOverview"><div class="card">
<h3><?php echo zr_e($r['rma_number']); ?> <span class="badge<?php echo $badgeClass; ?>"><?php echo zr_e(ZenxReturnsManager::statusLabel((string)$r['status'])); ?></span></h3>
<div class="zr-rows">
<div class="zr-row"><div><label>Order</label></div><div><a href="<?php echo zr_url(zen_href_link(FILENAME_ORDERS, 'oID=' . (int)$r['orders_id'] . '&action=edit')); ?>">#<?php echo (int)$r['orders_id']; ?></a></div></div>
<div class="zr-row"><div><label>Customer</label></div><div><?php echo zr_e($r['customer_name']); ?> &lt;<?php echo zr_e($r['customer_email']); ?>&gt;</div></div>
<div class="zr-row"><div><label>Resolution</label></div><div><?php echo zr_e(str_replace('_', ' ', (string)$r['resolution'])); ?></div></div>
<div class="zr-row"><div><label>Started</label></div><div><?php echo zr_e(date('M j, Y g:i A', strtotime((string)$r['date_added']))); ?></div></div>
<?php if ($r['return_tracking'] !== '') { ?><div class="zr-row"><div><label>Return tracking</label></div><div><?php echo zr_e(trim($r['return_carrier'] . ' ' . $r['return_tracking'])); ?></div></div><?php } ?>
<?php if ((int)$r['exchange_order_id'] > 0) { ?><div class="zr-row"><div><label>Exchange order</label></div><div><a href="<?php echo zr_url(zen_href_link(FILENAME_ORDERS, 'oID=' . (int)$r['exchange_order_id'] . '&action=edit')); ?>">#<?php echo (int)$r['exchange_order_id']; ?></a></div></div><?php } ?>
<?php if (trim((string)$r['customer_comment']) !== '') { ?><div class="zr-row"><div><label>Customer note</label></div><div><?php echo nl2br(zr_e($r['customer_comment'])); ?></div></div><?php } ?>
<div class="zr-row"><div><label>Items total</label></div><div><?php echo zr_e(ZenxReturnsManager::money((float)$r['items_total'])); ?></div></div>
<?php if ((float)$r['restocking_amount'] > 0) { ?><div class="zr-row"><div><label>Restocking (<?php echo zr_e(zr_qty($r['restocking_percent'])); ?>%)</label></div><div>&minus;<?php echo zr_e(ZenxReturnsManager::money((float)$r['restocking_amount'])); ?></div></div><?php } ?>
<div class="zr-row"><div><label>Refund/credit</label></div><div><strong><?php echo zr_e(ZenxReturnsManager::money((float)$r['refund_amount'])); ?></strong></div></div>
</div></div></section>

<section class="zr-detail-panel" id="zrReceiving"><div class="card"><h3>Receiving &amp; inspection</h3>
<?php echo zen_draw_form('zr_receive', FILENAME_ZENX_RETURNS, 'action=receive&rma_id=' . (int)$r['rma_id'], 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<div class="table-responsive"><table class="table"><thead><tr><th>Item</th><th>Requested</th><th>Received</th><th>Disposition</th><th>Restocked</th><th>Reason / condition</th></tr></thead><tbody>
<?php foreach ($detailItems as $it) { ?>
<tr><td><?php echo zr_e($it['products_name']); ?><?php if ($it['products_model'] !== '') { ?> (<?php echo zr_e($it['products_model']); ?>)<?php } ?>
<?php if ($it['exchange_note'] !== '') { ?><br><small>Exchange for: <?php echo zr_e($it['exchange_note']); ?></small><?php } ?>
<?php if ($it['photo'] !== '') { ?><br><a href="<?php echo zr_e(DIR_WS_CATALOG_IMAGES . $it['photo']); ?>" target="_blank">Customer photo</a><?php } ?></td>
<td><?php echo zr_e(zr_qty($it['qty_requested'])); ?></td>
<td><input type="number" step="any" min="0" name="qty_received[<?php echo (int)$it['item_id']; ?>]" value="<?php echo zr_e(zr_qty($it['qty_received'])); ?>" style="width:80px"></td>
<td><select name="disposition[<?php echo (int)$it['item_id']; ?>]">
<?php foreach (['pending' => 'Pending', 'restock' => 'Restock to inventory', 'quarantine' => 'Quarantine', 'damaged' => 'Damaged', 'dispose' => 'Dispose'] as $v => $t) { ?>
<option value="<?php echo $v; ?>"<?php echo $it['disposition'] === $v ? ' selected' : ''; ?>><?php echo $t; ?></option><?php } ?>
</select></td>
<td><?php echo zr_e(zr_qty($it['qty_restocked'])); ?></td>
<td><?php echo zr_e($it['reason']); ?><br><small><?php echo zr_e($it['condition_status']); ?></small></td></tr>
<?php } ?>
</tbody></table></div>
<div class="zr-rows">
<div class="zr-row"><div><label>Set status</label><div class="zr-help">Where this return moves after receiving is saved.</div></div>
<div><select name="status" class="form-control"><option value="received">Received</option><option value="inspected" selected>Inspected</option></select></div></div>
<div class="zr-row"><div><label>Note</label></div><div><input type="text" name="comment" class="form-control"></div></div>
<div class="zr-row"><div><label>Email customer</label></div><div><input type="checkbox" name="notify" value="1" checked></div></div>
</div>
<div class="zr-savebar"><button type="submit" class="btn btn-primary btn-lg">Save receiving</button>
<small>Restock adds stock back once — saving again never double-restocks.</small></div>
</form></div></section>

<section class="zr-detail-panel" id="zrStatusPanel"><div class="card"><h3>Status, refund &amp; exchange</h3>
<?php echo zen_draw_form('zr_status', FILENAME_ZENX_RETURNS, 'action=status&rma_id=' . (int)$r['rma_id'], 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<div class="zr-rows">
<div class="zr-row"><div><label>Status</label><div class="zr-help">Pipeline: Requested → Approved → In Transit → Received → Inspected → Refunded / Exchanged.</div></div>
<div><select name="status" class="form-control">
<?php foreach (ZenxReturnsManager::statuses() as $key => $label) { ?>
<option value="<?php echo $key; ?>"<?php echo $r['status'] === $key ? ' selected' : ''; ?>><?php echo zr_e($label); ?></option><?php } ?>
</select></div></div>
<div class="zr-row"><div><label>Refund / credit amount</label></div>
<div><input type="number" step="0.01" min="0" name="refund_amount" class="form-control" value="<?php echo zr_e(number_format((float)$r['refund_amount'], 2, '.', '')); ?>"></div></div>
<div class="zr-row"><div><label>Refund method</label><div class="zr-help">Store credit posts automatically if zenX Store Credit is installed.</div></div>
<div><select name="refund_method" class="form-control">
<?php foreach (['' => '—', 'refund' => 'Original payment', 'store_credit' => 'Store credit', 'exchange' => 'Exchange', 'check' => 'Check', 'cash' => 'Cash'] as $v => $t) { ?>
<option value="<?php echo $v; ?>"<?php echo $r['refund_method'] === $v ? ' selected' : ''; ?>><?php echo $t; ?></option><?php } ?>
</select></div></div>
<div class="zr-row"><div><label>Comment</label><div class="zr-help">Sent to the customer if notified.</div></div>
<div><input type="text" name="comment" class="form-control"></div></div>
<div class="zr-row"><div><label>Email customer</label></div><div><input type="checkbox" name="notify" value="1" checked></div></div>
</div>
<div class="zr-savebar"><button type="submit" class="btn btn-primary btn-lg">Update status</button>
<small>Refunds are recorded here; issue the actual payment in your gateway / POS.</small></div>
</form>
<?php if ((int)$r['exchange_order_id'] === 0) { ?>
<hr>
<?php echo zen_draw_form('zr_exchange', FILENAME_ZENX_RETURNS, 'action=exchange_order&rma_id=' . (int)$r['rma_id'], 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<button type="submit" class="btn btn-default">Create exchange order</button>
<small>Creates a $0 exchange order copying the customer/address — review and edit it in Orders before shipping.</small>
</form>
<?php } ?>
</div></section>

<section class="zr-detail-panel" id="zrHistory"><div class="card"><h3>History</h3><ul>
<?php foreach ($detailHistory as $h) { ?>
<li><strong><?php echo zr_e(ZenxReturnsManager::statusLabel((string)$h['status'])); ?></strong>
— <?php echo zr_e(date('M j, Y g:i A', strtotime((string)$h['date_added']))); ?>
<?php if (trim((string)$h['comment']) !== '') { ?><br><?php echo nl2br(zr_e($h['comment'])); ?><?php } ?></li>
<?php } ?>
</ul></div></section>

<?php } else { $totalReturns = array_sum($report['by_status']);
$zrListUrl = static function (array $params) use ($filterStatus, $search, $listView, $dateFrom, $dateTo, $perPage, $perPageSetting) {
    $base = ['view' => $listView];
    if ($filterStatus !== '') $base['status'] = $filterStatus;
    if ($search !== '') $base['search'] = $search;
    if ($dateFrom !== '') $base['date_from'] = $dateFrom;
    if ($dateTo !== '') $base['date_to'] = $dateTo;
    if ($perPage !== $perPageSetting) $base['per_page'] = $perPage;
    return zen_href_link(FILENAME_ZENX_RETURNS, http_build_query(array_merge($base, $params)));
}; ?>
<div class="zr-chips" role="navigation" aria-label="Working, archived or all returns">
<?php foreach (['working' => 'Working', 'archived' => 'Archived', 'all' => 'All returns'] as $zrViewKey => $zrViewLabel) { ?>
<a class="zr-tab<?php echo $listView === $zrViewKey ? ' active' : ''; ?>" style="padding:8px 20px;font-size:15px"
 href="<?php echo zr_url($zrListUrl(['view' => $zrViewKey, 'page' => 1])); ?>"><?php echo $zrViewLabel; ?> (<?php echo (int)$viewCounts[$zrViewKey]; ?>)</a>
<?php } ?>
</div>
<p class="zr-sub">Working = open returns plus finished ones from the last <?php echo (int)$archiveAfterDays; ?> days.
Archived = refunded / exchanged / denied / cancelled / closed older than that. Nothing is deleted — Archived and All always reach every return.</p>
<div class="zr-chips">
<span class="zr-chip"><?php echo (int)$totalReturns; ?> returns</span>
<span class="zr-chip">Open older than <?php echo max(1, (int)ZenxReturnsManager::cfg('AGING_DAYS', '14')); ?> days: <?php echo (int)$report['aging']; ?></span>
<span class="zr-chip">Restocking fees: <?php echo zr_e(ZenxReturnsManager::money($report['restocking'])); ?></span>
<span class="zr-chip">Refunded: <?php echo zr_e(ZenxReturnsManager::money($report['refunded'])); ?></span>
</div>
<?php echo zen_draw_form('zr_filter', FILENAME_ZENX_RETURNS, '', 'get');
echo zen_draw_hidden_field('view', $listView); ?>
<div class="zr-toolbar">
<div><label for="zrStatusFilter">Status</label>
<select id="zrStatusFilter" name="status" class="form-control"><option value="">All</option>
<?php foreach (ZenxReturnsManager::statuses() as $key => $label) { ?>
<option value="<?php echo $key; ?>"<?php echo $filterStatus === $key ? ' selected' : ''; ?>><?php echo zr_e($label); ?> (<?php echo (int)($report['by_status'][$key] ?? 0); ?>)</option><?php } ?>
</select></div>
<div class="zr-grow"><label for="zrSearch">Search</label>
<input id="zrSearch" type="search" name="search" class="form-control" value="<?php echo zr_e($search); ?>" placeholder="RMA, name, email, order #, product, model"></div>
<div><label for="zrDateFrom">From date</label>
<input id="zrDateFrom" type="date" name="date_from" class="form-control" value="<?php echo zr_e($dateFrom); ?>"></div>
<div><label for="zrDateTo">To date</label>
<input id="zrDateTo" type="date" name="date_to" class="form-control" value="<?php echo zr_e($dateTo); ?>"></div>
<div><label for="zrPerPage">Per page</label>
<select id="zrPerPage" name="per_page" class="form-control">
<?php foreach ($perPageOptions as $zrPp) { ?>
<option value="<?php echo (int)$zrPp; ?>"<?php echo $perPage === $zrPp ? ' selected' : ''; ?>><?php echo (int)$zrPp; ?></option>
<?php } ?></select></div>
<div><button type="submit" class="btn btn-primary">Filter</button>
<a class="btn btn-default" href="<?php echo zr_url(zen_href_link(FILENAME_ZENX_RETURNS)); ?>">Clear</a></div>
</div>
</form>
<div class="card">
<p class="zr-sub"><?php echo $listTotal > 0
    ? 'Showing ' . (($zrPage - 1) * $perPage + 1) . '–' . min($listTotal, $zrPage * $perPage) . ' of ' . (int)$listTotal
    : '0'; ?> return<?php echo $listTotal === 1 ? '' : 's'; ?>
 &middot; <?php echo $listView === 'archived' ? 'Archived' : ($listView === 'all' ? 'All returns' : 'Working'); ?>
<?php echo $filterStatus !== '' && isset(ZenxReturnsManager::statuses()[$filterStatus]) ? ' &middot; ' . zr_e(ZenxReturnsManager::statusLabel($filterStatus)) : ''; ?>
<?php echo $search !== '' ? ' matching &ldquo;' . zr_e($search) . '&rdquo;' : ''; ?>
<?php echo ($dateFrom !== '' || $dateTo !== '') ? ' &middot; ' . zr_e($dateFrom !== '' ? $dateFrom : '…') . ' to ' . zr_e($dateTo !== '' ? $dateTo : '…') : ''; ?></p>
<?php if (empty($rows)) { ?><p>No returns found.</p><?php } else { ?>
<div class="table-responsive"><table class="table"><thead><tr><th>RMA</th><th>Order</th><th>Customer</th><th>Status</th><th>Resolution</th><th>Amount</th><th>Started</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $row) { $bc = in_array($row['status'], ['refunded','exchanged','closed'], true) ? ' zr-good'
    : (in_array($row['status'], ['denied','cancelled'], true) ? ' zr-bad' : ' zr-warn'); ?>
<tr><td><strong><?php echo zr_e($row['rma_number']); ?></strong></td><td>#<?php echo (int)$row['orders_id']; ?></td>
<td><?php echo zr_e($row['customer_name']); ?><br><small><?php echo zr_e($row['customer_email']); ?></small></td>
<td><span class="badge<?php echo $bc; ?>"><?php echo zr_e(ZenxReturnsManager::statusLabel((string)$row['status'])); ?></span></td>
<td><?php echo zr_e(str_replace('_', ' ', (string)$row['resolution'])); ?></td>
<td><?php echo zr_e(ZenxReturnsManager::money((float)$row['refund_amount'])); ?></td>
<td><?php echo zr_e(date('M j, Y', strtotime((string)$row['date_added']))); ?></td>
<td><a class="btn btn-primary btn-sm" href="<?php echo zr_url(zen_href_link(FILENAME_ZENX_RETURNS, 'action=detail&rma_id=' . (int)$row['rma_id'])); ?>">Open</a></td></tr>
<?php } ?>
</tbody></table></div>
<?php if ($listPages > 1) { ?>
<nav aria-label="Return pages" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:12px">
<?php if ($zrPage > 1) { ?><a class="btn btn-default btn-sm" href="<?php echo zr_url($zrListUrl(['page' => 1])); ?>">&laquo; First</a>
<a class="btn btn-default btn-sm" href="<?php echo zr_url($zrListUrl(['page' => $zrPage - 1])); ?>">&larr; Previous</a><?php } ?>
<?php $zrPagerFrom = max(1, min($zrPage - 2, $listPages - 4)); $zrPagerTo = min($listPages, $zrPagerFrom + 4);
for ($zrPg = $zrPagerFrom; $zrPg <= $zrPagerTo; $zrPg++) {
    if ($zrPg === $zrPage) { ?><span class="btn btn-primary btn-sm" aria-current="page"><?php echo (int)$zrPg; ?></span><?php }
    else { ?><a class="btn btn-default btn-sm" href="<?php echo zr_url($zrListUrl(['page' => $zrPg])); ?>"><?php echo (int)$zrPg; ?></a><?php }
} ?>
<span>Page <?php echo (int)$zrPage; ?> of <?php echo (int)$listPages; ?></span>
<?php if ($zrPage < $listPages) { ?><a class="btn btn-default btn-sm" href="<?php echo zr_url($zrListUrl(['page' => $zrPage + 1])); ?>">Next &rarr;</a>
<a class="btn btn-default btn-sm" href="<?php echo zr_url($zrListUrl(['page' => $listPages])); ?>">Last &raquo;</a><?php } ?>
</nav>
<?php } ?>
<?php } ?>
</div>
<?php } ?>
</div>
<script>
(function(){
 var root=document.getElementById('zenxRmaAdmin'); if(root){root.classList.remove('no-js');}
 var tabs=document.querySelectorAll('.zr-detail-tab');
 function show(id){
   var found=false;
   tabs.forEach(function(t){var on=t.getAttribute('data-panel')===id; t.classList.toggle('active',on); if(on)found=true;});
   document.querySelectorAll('.zr-detail-panel').forEach(function(p){p.classList.toggle('active',p.id===id);});
   return found;
 }
 tabs.forEach(function(t){t.addEventListener('click',function(){
   var id=t.getAttribute('data-panel'); show(id);
   if(history.replaceState){history.replaceState(null,'','#'+id);}
 });});
 if(tabs.length && location.hash){show(location.hash.substring(1));}
 var search=document.getElementById('zrSettingsSearch');
 if(search){search.addEventListener('input',function(){
   var q=search.value.trim().toLowerCase();
   document.querySelectorAll('.zr-section').forEach(function(sec){
     var any=false;
     sec.querySelectorAll('.zr-row').forEach(function(row){
       var hit=!q || row.getAttribute('data-search').indexOf(q)>-1;
       row.style.display=hit?'':'none'; if(hit)any=true;
     });
     sec.style.display=any?'':'none'; if(q&&any){sec.open=true;}
   });
 });}
 var ex=document.getElementById('zrExpandAll'), co=document.getElementById('zrCollapseAll');
 if(ex){ex.addEventListener('click',function(){document.querySelectorAll('.zr-section').forEach(function(s){s.open=true;});});}
 if(co){co.addEventListener('click',function(){document.querySelectorAll('.zr-section').forEach(function(s){s.open=false;});});}
 var form=document.getElementById('zrSettingsForm'), badge=document.getElementById('zrUnsaved');
 if(form&&badge){
   var dirty=false;
   form.addEventListener('input',function(){dirty=true;badge.classList.add('on');});
   form.addEventListener('change',function(){dirty=true;badge.classList.add('on');});
   form.addEventListener('submit',function(){dirty=false;});
   window.addEventListener('beforeunload',function(e){if(dirty){e.preventDefault();e.returnValue='';}});
 }
})();
</script>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
