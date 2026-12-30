<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Returns & Exchanges — storefront page controller.
 * Views: home (my returns + guest lookup), order (pick items), view/print RMA.
 */
require_once dirname(__DIR__, 3) . '/classes/ZenxReturnsManager.php';

$zenxRmaError = '';
$zenxRmaNotice = '';
$zenxRmaView = 'home';
$zenxRmaOrder = null;
$zenxRmaInfo = [];
$zenxRmaRequest = null;
$zenxRmaItems = [];
$zenxRmaHistory = [];
$zenxRmaMine = [];
$zenxRmaPrint = !empty($_GET['print']);
$customerId = isset($_SESSION['customer_id']) ? (int)$_SESSION['customer_id'] : 0;

$zenxRmaOwnsOrder = static function (array $order) use ($customerId): bool {
    if ($customerId > 0 && (int)$order['customers_id'] === $customerId) return true;
    $email = trim((string)($_POST['email'] ?? $_GET['email'] ?? $_SESSION['zenx_rma_email'] ?? ''));
    if ($email !== '' && ZenxReturnsManager::cfg('ALLOW_GUEST', 'true') === 'true'
        && strcasecmp($email, trim((string)$order['customers_email_address'])) === 0) {
        $_SESSION['zenx_rma_email'] = $email;
        return true;
    }
    return false;
};

// View / print an existing RMA by number + token.
if (!empty($_GET['rma'])) {
    $zenxRmaRequest = ZenxReturnsManager::getByNumberToken((string)$_GET['rma'], (string)($_GET['token'] ?? ''));
    if ($zenxRmaRequest) {
        // Customer adds return tracking.
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'tracking') {
            global $db;
            $tracking = substr(trim((string)($_POST['return_tracking'] ?? '')), 0, 128);
            $carrier = substr(trim((string)($_POST['return_carrier'] ?? '')), 0, 64);
            if ($tracking !== '') {
                $db->Execute("UPDATE " . ZenxReturnsManager::requestsTable()
                    . " SET return_tracking = '" . zen_db_input($tracking) . "', return_carrier = '" . zen_db_input($carrier) . "', last_modified = NOW()"
                    . " WHERE rma_id = " . (int)$zenxRmaRequest['rma_id']);
                if (in_array($zenxRmaRequest['status'], ['approved', 'requested'], true)) {
                    ZenxReturnsManager::setStatus((int)$zenxRmaRequest['rma_id'], 'in_transit',
                        'Customer shipped the return' . ($carrier !== '' ? ' via ' . $carrier : '') . ', tracking ' . $tracking . '.', 0, false);
                } else {
                    ZenxReturnsManager::addHistory((int)$zenxRmaRequest['rma_id'], (string)$zenxRmaRequest['status'],
                        'Customer updated return tracking: ' . trim($carrier . ' ' . $tracking) . '.', 0);
                }
                zen_redirect(ZenxReturnsManager::viewUrl($zenxRmaRequest));
            }
            $zenxRmaError = 'Please enter the tracking number.';
        }
        $zenxRmaView = 'view';
        $zenxRmaItems = ZenxReturnsManager::items((int)$zenxRmaRequest['rma_id']);
        $zenxRmaHistory = ZenxReturnsManager::history((int)$zenxRmaRequest['rma_id']);
        $breadcrumb->add('Returns & Exchanges', zen_href_link('zenx_returns'));
        $breadcrumb->add((string)$zenxRmaRequest['rma_number']);
    } else {
        $zenxRmaError = 'That return link is not valid. Please check the RMA number and link from your email.';
    }
}

// Start a return: order lookup (POST) or ?order_id= from My Account.
$lookupOrderId = 0;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'lookup') {
    $lookupOrderId = (int)($_POST['orders_id'] ?? 0);
} elseif (!empty($_GET['order_id'])) {
    $lookupOrderId = (int)$_GET['order_id'];
}
if ($zenxRmaView === 'home' && $lookupOrderId > 0) {
    $order = ZenxReturnsManager::orderRow($lookupOrderId);
    if (!$order) {
        $zenxRmaError = 'We could not find that order number.';
    } elseif (!$zenxRmaOwnsOrder($order)) {
        $zenxRmaError = $customerId > 0
            ? 'That order does not belong to your account.'
            : 'The email address does not match that order. Please check both and try again, or log in.';
    } else {
        $zenxRmaOrder = $order;
        [, $msg, $zenxRmaInfo] = ZenxReturnsManager::eligibility($order);
        $zenxRmaView = 'order';
        if ($msg !== '') $zenxRmaError = $msg;
        $breadcrumb->add('Returns & Exchanges', zen_href_link('zenx_returns'));
        $breadcrumb->add('Order #' . (int)$order['orders_id']);
    }
}

// Submit the return.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
    $order = ZenxReturnsManager::orderRow((int)($_POST['orders_id'] ?? 0));
    if (!$order || !$zenxRmaOwnsOrder($order)) {
        $zenxRmaError = 'We could not verify that order. Please look it up again.';
        $zenxRmaView = 'home';
    } else {
        $lines = [];
        $qtys = is_array($_POST['qty'] ?? null) ? $_POST['qty'] : [];
        foreach ($qtys as $opid => $qty) {
            $opid = (int)$opid;
            $photo = '';
            if (!empty($_FILES['photo']['name'][$opid]) && ($_FILES['photo']['error'][$opid] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $tmp = (string)$_FILES['photo']['tmp_name'][$opid];
                $size = (int)($_FILES['photo']['size'][$opid] ?? 0);
                $ext = strtolower(pathinfo((string)$_FILES['photo']['name'][$opid], PATHINFO_EXTENSION));
                $mime = function_exists('mime_content_type') ? (string)mime_content_type($tmp) : '';
                if ($size > 0 && $size <= 5242880 && in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)
                    && ($mime === '' || strpos($mime, 'image/') === 0)) {
                    $dir = DIR_FS_CATALOG_IMAGES . 'zenx_rma/';
                    if (!is_dir($dir)) @mkdir($dir, 0755, true);
                    $fn = 'rma-' . date('YmdHis') . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
                    if (@move_uploaded_file($tmp, $dir . $fn)) $photo = 'zenx_rma/' . $fn;
                }
            }
            $lines[$opid] = [
                'qty' => (float)$qty,
                'reason' => (string)($_POST['reason'][$opid] ?? 'Other'),
                'condition' => (string)($_POST['condition'][$opid] ?? ''),
                'photo' => $photo,
                'exchange_note' => (string)($_POST['exchange_note'][$opid] ?? ''),
            ];
        }
        [$rma, $err] = ZenxReturnsManager::createRequest(
            $order,
            (string)($_POST['resolution'] ?? 'refund'),
            (string)($_POST['comment'] ?? ''),
            $lines
        );
        if ($rma) {
            zen_redirect(ZenxReturnsManager::viewUrl($rma));
        }
        $zenxRmaError = $err;
        $zenxRmaOrder = $order;
        [, , $zenxRmaInfo] = ZenxReturnsManager::eligibility($order);
        $zenxRmaView = 'order';
    }
}

if ($zenxRmaView === 'home') {
    $breadcrumb->add('Returns & Exchanges');
    if ($customerId > 0) $zenxRmaMine = ZenxReturnsManager::customerRequests($customerId);
}
