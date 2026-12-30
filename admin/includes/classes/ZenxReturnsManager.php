<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Returns & Exchanges (RMA) — shared manager.
 * Self-contained encapsulated plugin code. No core edits.
 * Copyright (C) 2026 zenX. GPL v2 or later; see LICENSE.
 */
class ZenxReturnsManager
{
    /** Uncached query: RMA reads must never serve stale status/quantities. */
    private static function q(string $sql)
    {
        global $db;
        return method_exists($db, 'ExecuteNoCache') ? $db->ExecuteNoCache($sql) : $db->Execute($sql);
    }
    public static function cfg(string $key, string $default = ''): string
    {
        $name = 'ZENX_RMA_' . $key;
        return defined($name) ? (string)constant($name) : $default;
    }
    public static function enabled(): bool { return self::cfg('ENABLED', 'true') === 'true'; }
    /** Editable wording; blank setting = general default.
     *  Placeholders: {store_name} {rma_number} {order_id} {status}. */
    public static function wording(string $key, string $default, array $vars = []): string
    {
        $v = trim(self::cfg($key, ''));
        if ($v === '') $v = $default;
        return $vars ? strtr($v, $vars) : $v;
    }
    public static function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
    public static function money(float $v): string
    {
        global $currencies;
        if (isset($currencies) && is_object($currencies) && method_exists($currencies, 'format')) {
            return $currencies->format($v);
        }
        return '$' . number_format($v, 2);
    }
    public static function statuses(): array
    {
        return [
            'requested' => 'Requested', 'approved' => 'Approved', 'in_transit' => 'In Transit',
            'received' => 'Received', 'inspected' => 'Inspected', 'refunded' => 'Refunded',
            'exchanged' => 'Exchanged', 'denied' => 'Denied', 'cancelled' => 'Cancelled',
            'closed' => 'Closed',
        ];
    }
    public static function statusLabel(string $s): string { return self::statuses()[$s] ?? ucfirst(str_replace('_', ' ', $s)); }
    public static function listSetting(string $key, string $default): array
    {
        $raw = trim(self::cfg($key, $default));
        if ($raw === '') $raw = $default;
        return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn($v) => $v !== ''));
    }
    public static function reasons(): array
    {
        return self::listSetting('REASONS', 'Changed my mind,Wrong item ordered,Wrong size or color,Damaged or defective,Arrived late,Not as described,Other');
    }
    public static function conditions(): array
    {
        return self::listSetting('CONDITIONS', 'Unopened,Opened - like new,Used,Damaged');
    }
    private static function table(string $suffix): string
    {
        $const = 'TABLE_ZENX_RMA_' . strtoupper($suffix);
        if (defined($const)) return (string)constant($const);
        return (defined('DB_PREFIX') ? DB_PREFIX : '') . 'zenx_rma_' . $suffix;
    }
    public static function requestsTable(): string { return self::table('requests'); }
    public static function itemsTable(): string { return self::table('items'); }
    public static function historyTable(): string { return self::table('history'); }

    public static function orderRow(int $ordersId): ?array
    {
        global $db;
        $r = self::q("SELECT * FROM " . TABLE_ORDERS . " WHERE orders_id = " . $ordersId . " LIMIT 1");
        return $r->EOF ? null : $r->fields;
    }
    public static function orderItems(int $ordersId): array
    {
        global $db;
        $rows = [];
        $r = self::q("SELECT op.*, p.master_categories_id FROM " . TABLE_ORDERS_PRODUCTS . " op"
            . " LEFT JOIN " . TABLE_PRODUCTS . " p ON p.products_id = op.products_id"
            . " WHERE op.orders_id = " . $ordersId . " ORDER BY op.orders_products_id");
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        return $rows;
    }
    /** Quantity already claimed by live (not denied/cancelled) RMAs. */
    public static function alreadyReturned(int $ordersProductsId): float
    {
        global $db;
        $r = self::q("SELECT COALESCE(SUM(i.qty_requested),0) AS q FROM " . self::itemsTable() . " i"
            . " JOIN " . self::requestsTable() . " r ON r.rma_id = i.rma_id"
            . " WHERE i.orders_products_id = " . $ordersProductsId
            . " AND r.status NOT IN ('denied','cancelled')");
        return (float)($r->fields['q'] ?? 0);
    }
    public static function windowDaysForItem(array $item): int
    {
        $days = max(0, (int)self::cfg('WINDOW_DAYS', '30'));
        $cat = (int)($item['master_categories_id'] ?? 0);
        foreach (self::listSetting('CATEGORY_WINDOWS', '') as $pair) {
            $parts = array_map('trim', explode(':', $pair, 2));
            if (count($parts) === 2 && (int)$parts[0] === $cat) return max(0, (int)$parts[1]);
        }
        return $days;
    }
    public static function isNonReturnable(array $item): bool
    {
        $model = trim((string)($item['products_model'] ?? ''));
        if ($model === '') return false;
        foreach (self::listSetting('NONRETURNABLE_MODELS', '') as $m) {
            if (strcasecmp($m, $model) === 0) return true;
        }
        return false;
    }
    /** Returns [eligible bool, message, per-item info keyed by orders_products_id]. */
    public static function eligibility(array $order): array
    {
        $info = [];
        $statuses = self::listSetting('ELIGIBLE_STATUSES', '');
        if ($statuses !== [] && !in_array((string)(int)$order['orders_status'], $statuses, true)) {
            return [false, 'This order is not in a returnable status yet. Please contact us if you need help.', $info];
        }
        $purchased = strtotime((string)$order['date_purchased']) ?: time();
        $any = false;
        foreach (self::orderItems((int)$order['orders_id']) as $item) {
            $opid = (int)$item['orders_products_id'];
            $ordered = (float)$item['products_quantity'];
            $claimed = self::alreadyReturned($opid);
            $available = max(0.0, $ordered - $claimed);
            $window = self::windowDaysForItem($item);
            $deadline = $purchased + ($window * 86400);
            $expired = $window > 0 && time() > $deadline;
            $blocked = self::isNonReturnable($item);
            $ok = $available > 0 && !$expired && !$blocked;
            if ($ok) $any = true;
            $info[$opid] = [
                'item' => $item, 'ordered' => $ordered, 'claimed' => $claimed,
                'available' => $available, 'window_days' => $window,
                'deadline' => $deadline, 'expired' => $expired,
                'non_returnable' => $blocked, 'eligible' => $ok,
            ];
        }
        if (!$any) return [false, 'No items on this order are currently eligible for return (window closed, non-returnable, or already returned).', $info];
        return [true, '', $info];
    }

    /**
     * Create an RMA. $lines: [orders_products_id => ['qty'=>float,'reason'=>,'condition'=>,'photo'=>,'exchange_note'=>]]
     * Returns [rma row|null, error string].
     */
    public static function createRequest(array $order, string $resolution, string $comment, array $lines): array
    {
        global $db;
        if (!self::enabled()) return [null, 'Returns are not available online right now. Please contact us.'];
        if (!in_array($resolution, ['refund', 'store_credit', 'exchange'], true)) $resolution = 'refund';
        [$eligible, $msg, $info] = self::eligibility($order);
        if (!$eligible) return [null, $msg];
        $clean = [];
        $itemsTotal = 0.0;
        foreach ($lines as $opid => $line) {
            $opid = (int)$opid;
            $qty = (float)($line['qty'] ?? 0);
            if ($qty <= 0 || !isset($info[$opid]) || !$info[$opid]['eligible']) continue;
            if ($qty > $info[$opid]['available']) {
                return [null, 'Quantity for "' . $info[$opid]['item']['products_name'] . '" is more than the quantity available to return.'];
            }
            $unit = (float)$info[$opid]['item']['final_price'];
            $itemsTotal += $unit * $qty;
            $clean[] = ['info' => $info[$opid], 'qty' => $qty, 'unit' => $unit,
                'reason' => substr(trim((string)($line['reason'] ?? 'Other')), 0, 128),
                'condition' => substr(trim((string)($line['condition'] ?? '')), 0, 64),
                'photo' => substr(trim((string)($line['photo'] ?? '')), 0, 255),
                'exchange_note' => substr(trim((string)($line['exchange_note'] ?? '')), 0, 255)];
        }
        if ($clean === []) return [null, 'Please choose at least one item and quantity to return.'];
        $restockPct = max(0.0, min(100.0, (float)self::cfg('RESTOCKING_PERCENT', '0')));
        $restockAmt = round($itemsTotal * $restockPct / 100, 2);
        $refund = max(0.0, round($itemsTotal - $restockAmt, 2));
        $auto = self::cfg('AUTO_APPROVE', 'false') === 'true';
        $status = $auto ? 'approved' : 'requested';
        $token = bin2hex(random_bytes(16));
        $name = trim((string)($order['customers_name'] ?? ''));
        $email = trim((string)($order['customers_email_address'] ?? ''));
        $db->Execute("INSERT INTO " . self::requestsTable()
            . " (rma_number, access_token, orders_id, customers_id, customer_name, customer_email, status, resolution,"
            . " customer_comment, restocking_percent, items_total, restocking_amount, refund_amount, refund_method,"
            . " date_added, last_modified, approved_date) VALUES ('PENDING','" . zen_db_input($token) . "',"
            . (int)$order['orders_id'] . "," . (int)($order['customers_id'] ?? 0) . ","
            . "'" . zen_db_input($name) . "','" . zen_db_input($email) . "','" . $status . "','" . $resolution . "',"
            . "'" . zen_db_input(substr($comment, 0, 2000)) . "'," . $restockPct . "," . round($itemsTotal, 2) . ","
            . $restockAmt . "," . $refund . ",'" . ($resolution === 'exchange' ? '' : $resolution) . "',NOW(),NOW(),"
            . ($auto ? 'NOW()' : 'NULL') . ")");
        $rmaId = (int)$db->Insert_ID();
        $prefix = trim(self::cfg('NUMBER_PREFIX', 'RMA-'));
        $number = ($prefix !== '' ? $prefix : 'RMA-') . date('Ymd') . '-' . $rmaId;
        $db->Execute("UPDATE " . self::requestsTable() . " SET rma_number = '" . zen_db_input($number) . "' WHERE rma_id = " . $rmaId);
        foreach ($clean as $c) {
            $it = $c['info']['item'];
            $db->Execute("INSERT INTO " . self::itemsTable()
                . " (rma_id, orders_products_id, products_id, products_model, products_name, qty_requested, unit_price,"
                . " reason, condition_status, photo, exchange_note) VALUES (" . $rmaId . "," . (int)$it['orders_products_id'] . ","
                . (int)$it['products_id'] . ",'" . zen_db_input((string)$it['products_model']) . "',"
                . "'" . zen_db_input((string)$it['products_name']) . "'," . $c['qty'] . "," . $c['unit'] . ","
                . "'" . zen_db_input($c['reason']) . "','" . zen_db_input($c['condition']) . "',"
                . "'" . zen_db_input($c['photo']) . "','" . zen_db_input($c['exchange_note']) . "')");
        }
        self::addHistory($rmaId, $status, $auto ? 'Return request received and auto-approved.' : 'Return request received.', 0);
        $rma = self::getRequest($rmaId);
        self::emailCustomer($rma, 'created');
        self::emailAdmin($rma);
        return [$rma, ''];
    }

    public static function getRequest(int $rmaId): ?array
    {
        global $db;
        $r = self::q("SELECT * FROM " . self::requestsTable() . " WHERE rma_id = " . $rmaId . " LIMIT 1");
        return $r->EOF ? null : $r->fields;
    }
    public static function getByNumberToken(string $number, string $token): ?array
    {
        global $db;
        $r = self::q("SELECT * FROM " . self::requestsTable() . " WHERE rma_number = '" . zen_db_input($number) . "' LIMIT 1");
        if ($r->EOF) return null;
        if (!hash_equals((string)$r->fields['access_token'], $token)) return null;
        return $r->fields;
    }
    public static function items(int $rmaId): array
    {
        global $db;
        $rows = [];
        $r = self::q("SELECT * FROM " . self::itemsTable() . " WHERE rma_id = " . $rmaId . " ORDER BY item_id");
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        return $rows;
    }
    public static function history(int $rmaId): array
    {
        global $db;
        $rows = [];
        $r = self::q("SELECT * FROM " . self::historyTable() . " WHERE rma_id = " . $rmaId . " ORDER BY history_id");
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        return $rows;
    }
    public static function addHistory(int $rmaId, string $status, string $comment, int $adminId = 0, bool $notified = false): void
    {
        global $db;
        $db->Execute("INSERT INTO " . self::historyTable() . " (rma_id, status, comment, notified, admin_id, date_added) VALUES ("
            . $rmaId . ",'" . zen_db_input($status) . "','" . zen_db_input(substr($comment, 0, 2000)) . "',"
            . ($notified ? 1 : 0) . "," . $adminId . ",NOW())");
    }
    public static function setStatus(int $rmaId, string $status, string $comment = '', int $adminId = 0, bool $notify = true): ?array
    {
        global $db;
        if (!isset(self::statuses()[$status])) return null;
        $extra = '';
        if ($status === 'approved') $extra = ", approved_date = NOW()";
        if ($status === 'received') $extra = ", received_date = NOW()";
        if (in_array($status, ['refunded', 'exchanged', 'denied', 'cancelled', 'closed'], true)) $extra = ", completed_date = NOW()";
        $db->Execute("UPDATE " . self::requestsTable() . " SET status = '" . $status . "', last_modified = NOW()" . $extra
            . " WHERE rma_id = " . $rmaId);
        self::addHistory($rmaId, $status, $comment !== '' ? $comment : 'Status updated to ' . self::statusLabel($status) . '.', $adminId, $notify);
        $rma = self::getRequest($rmaId);
        if ($notify && $rma) self::emailCustomer($rma, 'status', $comment);
        return $rma;
    }
    public static function customerRequests(int $customersId): array
    {
        global $db;
        $rows = [];
        if ($customersId <= 0) return $rows;
        $r = self::q("SELECT * FROM " . self::requestsTable() . " WHERE customers_id = " . $customersId . " ORDER BY rma_id DESC");
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        return $rows;
    }
    public static function viewUrl(array $rma, bool $print = false): string
    {
        $params = 'rma=' . urlencode((string)$rma['rma_number']) . '&token=' . urlencode((string)$rma['access_token']) . ($print ? '&print=1' : '');
        if (function_exists('zen_href_link') && !defined('IS_ADMIN_FLAG')) return zen_href_link('zenx_returns', $params);
        if (function_exists('zen_catalog_href_link')) return zen_catalog_href_link('zenx_returns', $params);
        return 'index.php?main_page=zenx_returns&' . $params;
    }
    public static function returnAddress(): string
    {
        $addr = trim(self::cfg('RETURN_ADDRESS', ''));
        if ($addr !== '') return $addr;
        return defined('STORE_NAME_ADDRESS') ? trim(strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", (string)STORE_NAME_ADDRESS))) : (defined('STORE_NAME') ? (string)STORE_NAME : '');
    }
    public static function whoPaysText(): string
    {
        switch (self::cfg('WHO_PAYS_SHIPPING', 'customer')) {
            case 'store': return 'We cover return shipping — follow the instructions in your approval email.';
            case 'label': return 'A prepaid return label will be provided once your return is approved.';
            default: return 'Return shipping is paid by the customer. Use a trackable service and add the tracking number to your return.';
        }
    }
    private static function sendMail(string $to, string $name, string $subject, string $body, string $html = ''): void
    {
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return;
        // Direct mail() fallback must respect the store email switch too.
        if (defined('SEND_EMAILS') && SEND_EMAILS !== 'true') return;
        $from = defined('EMAIL_FROM') ? (string)EMAIL_FROM : (defined('STORE_OWNER_EMAIL_ADDRESS') ? (string)STORE_OWNER_EMAIL_ADDRESS : '');
        $store = defined('STORE_NAME') ? (string)STORE_NAME : 'Store';
        if (function_exists('zen_mail')) {
            zen_mail($name !== '' ? $name : $to, $to, $subject, $body, $store, $from,
                $html !== '' ? ['EMAIL_MESSAGE_HTML' => $html] : [], 'zenx_rma');
        } elseif (function_exists('mail')) {
            @mail($to, $subject, $body, 'From: ' . $store . ' <' . $from . '>');
        }
    }
    public static function emailCustomer(array $rma, string $kind, string $note = ''): void
    {
        if (self::cfg('EMAIL_CUSTOMER', 'true') !== 'true') return;
        $store = defined('STORE_NAME') ? (string)STORE_NAME : 'Our store';
        $subject = self::wording('EMAIL_SUBJECT_CUSTOMER', '{store_name} return {rma_number} — {status}', ['{store_name}' => $store, '{rma_number}' => $rma['rma_number'], '{order_id}' => $rma['orders_id'], '{status}' => self::statusLabel((string)$rma['status'])]);
        $lines = [];
        $lines[] = 'Hello ' . ($rma['customer_name'] !== '' ? $rma['customer_name'] : 'there') . ',';
        $lines[] = '';
        if ($kind === 'created') {
            $lines[] = 'We received your return request for order #' . $rma['orders_id'] . '.';
            $lines[] = 'Your RMA number is ' . $rma['rma_number'] . '. Please write it on the outside of the box and include the printable packing slip inside.';
            if ($rma['status'] === 'approved') {
                $lines[] = '';
                $lines[] = 'Your return is approved. Ship the item(s) to:';
                $lines[] = self::returnAddress();
                $lines[] = self::whoPaysText();
            } else {
                $lines[] = 'We will email you once it has been reviewed — please do not ship anything until it is approved.';
            }
        } else {
            $lines[] = 'Your return ' . $rma['rma_number'] . ' for order #' . $rma['orders_id'] . ' is now: ' . self::statusLabel((string)$rma['status']) . '.';
            if ($rma['status'] === 'approved') {
                $lines[] = '';
                $lines[] = 'Ship the item(s) to:';
                $lines[] = self::returnAddress();
                $lines[] = self::whoPaysText();
            }
            if ((float)$rma['refund_amount'] > 0 && in_array($rma['status'], ['refunded', 'closed'], true)) {
                $lines[] = 'Refund amount: ' . self::money((float)$rma['refund_amount']) . ($rma['refund_method'] !== '' ? ' (' . str_replace('_', ' ', (string)$rma['refund_method']) . ')' : '') . '.';
            }
        }
        if ($note !== '') { $lines[] = ''; $lines[] = $note; }
        $lines[] = '';
        $lines[] = 'View your return and print the packing slip:';
        $lines[] = self::viewUrl($rma);
        $lines[] = '';
        $lines[] = 'Thank you,';
        $lines[] = $store;
        $items = [];
        foreach (self::items((int)$rma['rma_id']) as $it) {
            $items[] = ['name' => (string)$it['products_name'],
                'model' => (string)$it['products_model'],
                'qty' => rtrim(rtrim(number_format((float)$it['qty_requested'], 2), '0'), '.'),
                'amount' => self::money((float)$it['unit_price'] * (float)$it['qty_requested'])];
        }
        $paras = [];
        foreach ($lines as $line) {
            if ($line === '' || $line === 'Thank you,' || $line === $store
                || $line === self::viewUrl($rma)
                || $line === 'View your return and print the packing slip:') continue;
            $paras[] = $line;
        }
        $html = self::brandedEmailHtml(
            'Return ' . $rma['rma_number'] . ' — ' . self::statusLabel((string)$rma['status']),
            $paras, $items,
            ['View your return / print packing slip' => self::viewUrl($rma)]);
        self::sendMail((string)$rma['customer_email'], (string)$rma['customer_name'], $subject, implode("\n", $lines), $html);
    }
    public static function emailAdmin(array $rma): void
    {
        if (self::cfg('EMAIL_ADMIN', 'true') !== 'true') return;
        $to = trim(self::cfg('ADMIN_EMAIL', ''));
        if ($to === '' && defined('STORE_OWNER_EMAIL_ADDRESS')) $to = (string)STORE_OWNER_EMAIL_ADDRESS;
        $subject = self::wording('EMAIL_SUBJECT_ADMIN', 'New return request {rma_number} (order #{order_id})', ['{rma_number}' => $rma['rma_number'], '{order_id}' => $rma['orders_id']]);
        $body = "A new return request was submitted.\n\nRMA: " . $rma['rma_number']
            . "\nOrder: #" . $rma['orders_id'] . "\nCustomer: " . $rma['customer_name'] . ' <' . $rma['customer_email'] . '>'
            . "\nResolution: " . str_replace('_', ' ', (string)$rma['resolution'])
            . "\nItems total: " . self::money((float)$rma['items_total'])
            . "\nStatus: " . self::statusLabel((string)$rma['status'])
            . "\n\nReview it in Admin > Customers > zenX Returns & Exchanges.";
        $items = [];
        foreach (self::items((int)$rma['rma_id']) as $it) {
            $items[] = ['name' => (string)$it['products_name'],
                'model' => (string)$it['products_model'],
                'qty' => rtrim(rtrim(number_format((float)$it['qty_requested'], 2), '0'), '.'),
                'amount' => self::money((float)$it['unit_price'] * (float)$it['qty_requested'])];
        }
        $html = self::brandedEmailHtml('New return request ' . $rma['rma_number'],
            explode("\n\n", $body), $items);
        self::sendMail($to, 'Store Admin', $subject, $body, $html);
    }
    /** Code 39 barcode as inline HTML bars (no image library needed). */
    public static function barcodeHtml(string $text): string
    {
        $map = [
            '0'=>'nnnwwnwnn','1'=>'wnnwnnnnw','2'=>'nnwwnnnnw','3'=>'wnwwnnnnn','4'=>'nnnwwnnnw',
            '5'=>'wnnwwnnnn','6'=>'nnwwwnnnn','7'=>'nnnwnnwnw','8'=>'wnnwnnwnn','9'=>'nnwwnnwnn',
            'A'=>'wnnnnwnnw','B'=>'nnwnnwnnw','C'=>'wnwnnwnnn','D'=>'nnnnwwnnw','E'=>'wnnnwwnnn',
            'F'=>'nnwnwwnnn','G'=>'nnnnnwwnw','H'=>'wnnnnwwnn','I'=>'nnwnnwwnn','J'=>'nnnnwwwnn',
            'K'=>'wnnnnnnww','L'=>'nnwnnnnww','M'=>'wnwnnnnwn','N'=>'nnnnwnnww','O'=>'wnnnwnnwn',
            'P'=>'nnwnwnnwn','Q'=>'nnnnnnwww','R'=>'wnnnnnwwn','S'=>'nnwnnnwwn','T'=>'nnnnwnwwn',
            'U'=>'wwnnnnnnw','V'=>'nwwnnnnnw','W'=>'wwwnnnnnn','X'=>'nwnnwnnnw','Y'=>'wwnnwnnnn',
            'Z'=>'nwwnwnnnn','-'=>'nwnnnnwnw','.'=>'wwnnnnwnn',' '=>'nwwnnnwnn','*'=>'nwnnwnwnn',
            '$'=>'nwnwnwnnn','/'=>'nwnwnnnwn','+'=>'nwnnnwnwn','%'=>'nnnwnwnwn',
        ];
        $text = strtoupper(preg_replace('/[^A-Z0-9\-\. \$\/\+%]/', '-', $text));
        $full = '*' . $text . '*';
        $html = '<div class="zenx-rma-barcode" aria-label="' . self::e($text) . '">';
        foreach (str_split($full) as $ch) {
            $pattern = $map[$ch] ?? $map['-'];
            foreach (str_split($pattern) as $i => $w) {
                $width = $w === 'w' ? 3 : 1;
                $html .= '<span style="display:inline-block;height:48px;width:' . $width . 'px;background:'
                    . ($i % 2 === 0 ? '#000' : '#fff') . '"></span>';
            }
            $html .= '<span style="display:inline-block;height:48px;width:1px;background:#fff"></span>';
        }
        return $html . '</div><div class="zenx-rma-barcode-text">' . self::e($text) . '</div>';
    }

    /** Receiving/inspection: save received qtys/dispositions, restock once. Returns units restocked. */
    public static function receiveItems(int $rmaId, array $received, array $dispositions): float
    {
        global $db;
        $restockedTotal = 0.0;
        foreach (self::items($rmaId) as $item) {
            $itemId = (int)$item['item_id'];
            $qtyReceived = max(0.0, (float)($received[$itemId] ?? $item['qty_received']));
            $disposition = (string)($dispositions[$itemId] ?? $item['disposition']);
            if (!in_array($disposition, ['pending','restock','quarantine','damaged','dispose'], true)) $disposition = 'pending';
            $already = (float)$item['qty_restocked'];
            $newRestocked = $already;
            if ($disposition === 'restock' && $qtyReceived > $already) {
                $add = $qtyReceived - $already;
                $db->Execute("UPDATE " . TABLE_PRODUCTS . " SET products_quantity = products_quantity + " . $add
                    . " WHERE products_id = " . (int)$item['products_id']);
                $newRestocked = $qtyReceived;
                $restockedTotal += $add;
            }
            $db->Execute("UPDATE " . self::itemsTable() . " SET qty_received = " . $qtyReceived
                . ", disposition = '" . $disposition . "', qty_restocked = " . $newRestocked
                . " WHERE item_id = " . $itemId);
        }
        return $restockedTotal;
    }
    /** Create a $0 exchange order copying customer/address. Returns [orderId, error]. */
    public static function createExchangeOrder(array $rma, int $adminId = 0): array
    {
        global $db;
        if ((int)$rma['exchange_order_id'] > 0) return [(int)$rma['exchange_order_id'], 'already exists'];
        $orig = self::orderRow((int)$rma['orders_id']);
        if (!$orig) return [0, 'Original order not found'];
        $cols = ['customers_id','customers_name','customers_company','customers_street_address','customers_suburb',
            'customers_city','customers_postcode','customers_state','customers_country','customers_telephone',
            'customers_email_address','customers_address_format_id','delivery_name','delivery_company',
            'delivery_street_address','delivery_suburb','delivery_city','delivery_postcode','delivery_state',
            'delivery_country','delivery_address_format_id','billing_name','billing_company','billing_street_address',
            'billing_suburb','billing_city','billing_postcode','billing_state','billing_country',
            'billing_address_format_id','currency','currency_value'];
        $names = []; $values = [];
        foreach ($cols as $c) {
            if (array_key_exists($c, $orig)) { $names[] = $c; $values[] = "'" . zen_db_input((string)$orig[$c]) . "'"; }
        }
        $names[] = 'payment_method'; $values[] = "'Exchange " . zen_db_input((string)$rma['rma_number']) . "'";
        $names[] = 'payment_module_code'; $values[] = "''";
        $names[] = 'shipping_method'; $values[] = "''";
        $names[] = 'shipping_module_code'; $values[] = "''";
        $names[] = 'order_total'; $values[] = '0';
        $names[] = 'order_tax'; $values[] = '0';
        $names[] = 'orders_status'; $values[] = '1';
        $names[] = 'date_purchased'; $values[] = 'NOW()';
        $names[] = 'last_modified'; $values[] = 'NOW()';
        $db->Execute("INSERT INTO " . TABLE_ORDERS . " (" . implode(',', $names) . ") VALUES (" . implode(',', $values) . ")");
        $newOrderId = (int)$db->Insert_ID();
        foreach (self::items((int)$rma['rma_id']) as $item) {
            $name = (string)$item['products_name'] . ($item['exchange_note'] !== '' ? ' — exchange for: ' . $item['exchange_note'] : '');
            $db->Execute("INSERT INTO " . TABLE_ORDERS_PRODUCTS
                . " (orders_id, products_id, products_model, products_name, products_price, final_price, products_tax, products_quantity, products_prid)"
                . " VALUES (" . $newOrderId . "," . (int)$item['products_id'] . ",'" . zen_db_input((string)$item['products_model']) . "',"
                . "'" . zen_db_input($name) . "',0,0,0," . (float)$item['qty_requested'] . ",'" . (int)$item['products_id'] . "')");
        }
        $db->Execute("INSERT INTO " . TABLE_ORDERS_TOTAL . " (orders_id, title, text, value, class, sort_order)"
            . " VALUES (" . $newOrderId . ",'Total:','" . zen_db_input(self::money(0)) . "',0,'ot_total',999)");
        $db->Execute("INSERT INTO " . TABLE_ORDERS_STATUS_HISTORY
            . " (orders_id, orders_status_id, date_added, customer_notified, comments)"
            . " VALUES (" . $newOrderId . ",1,NOW(),0,'Exchange order created from return "
            . zen_db_input((string)$rma['rma_number']) . " (original order #" . (int)$rma['orders_id'] . ").')");
        $db->Execute("UPDATE " . self::requestsTable() . " SET exchange_order_id = " . $newOrderId
            . ", last_modified = NOW() WHERE rma_id = " . (int)$rma['rma_id']);
        self::addHistory((int)$rma['rma_id'], (string)$rma['status'], 'Exchange order #' . $newOrderId . ' created.', $adminId);
        return [$newOrderId, ''];
    }

    /* ---- Branded customer email/form header (shared zenX design) ----
     * Light background, store name/address/phone at left, logo or navy
     * title banner at right, navy #173f63 headings and product table.
     * Store-neutral: every value comes from store constants/settings.
     * The store email template shell already carries the identity/logo
     * header above zen_mail() messages, so those fragments start at the
     * navy title (no duplicate header); direct mail and print slips
     * pass $withLogo = true for the full header. */
    public static function brandedStoreInfo(): array
    {
        $name = defined('STORE_NAME') && trim((string)STORE_NAME) !== ''
            ? trim((string)STORE_NAME) : 'Store';
        $phone = '';
        foreach (['STORE_PHONE', 'STORE_TELEPHONE_CUSTSERVICE', 'STORE_TELEPHONE_CUST_SERVICE'] as $const) {
            if (defined($const) && trim((string)constant($const)) !== '') {
                $phone = trim((string)constant($const));
                break;
            }
        }
        $address = [];
        if (defined('STORE_NAME_ADDRESS')) {
            $raw = str_replace(['<br>', '<br/>', '<br />'], "\n", (string)STORE_NAME_ADDRESS);
            foreach (preg_split('/\R/', strip_tags($raw)) ?: [] as $line) {
                $line = trim($line);
                if ($line === '') continue;
                // Drop the store-name line and any phone-only line; both
                // are shown separately in the header.
                if ($address === [] && !preg_match('/\d/', $line)) continue;
                if ($phone !== '' && preg_replace('/\D+/', '', $line) === preg_replace('/\D+/', '', $phone)) continue;
                if (preg_match('/^[\d\s()+\-.]+$/', $line) && strlen(preg_replace('/\D+/', '', $line)) >= 7) {
                    if ($phone === '') $phone = $line;
                    continue;
                }
                $address[] = $line;
            }
        }
        return ['name' => $name, 'address' => $address, 'phone' => $phone];
    }

    public static function brandedLogoUrl(): string
    {
        $base = '';
        foreach (['HTTPS_CATALOG_SERVER', 'HTTP_CATALOG_SERVER', 'HTTPS_SERVER', 'HTTP_SERVER'] as $const) {
            if (defined($const) && trim((string)constant($const)) !== '') {
                $base = rtrim(trim((string)constant($const)), '/');
                break;
            }
        }
        if ($base === '') return '';
        $catalog = defined('DIR_WS_CATALOG') ? (string)DIR_WS_CATALOG : '/';
        $file = defined('EMAIL_LOGO_FILENAME') && trim((string)EMAIL_LOGO_FILENAME) !== ''
            ? trim((string)EMAIL_LOGO_FILENAME) : 'header.jpg';
        $prefix = trim($catalog, '/');
        return $base . '/' . ($prefix !== '' ? $prefix . '/' : '') . 'email/' . $file;
    }

    public static function brandedHeaderHtml(string $title, bool $withLogo = false): string
    {
        $info = self::brandedStoreInfo();
        $e = static function ($v): string {
            return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        };
        $left = '<div style="font-size:20px;font-weight:bold;color:#173f63;line-height:1.2">'
            . $e($info['name']) . '</div>';
        foreach ($info['address'] as $line) {
            $left .= '<div style="font-size:12px;color:#555555;line-height:1.45">' . $e($line) . '</div>';
        }
        if ($info['phone'] !== '') {
            $left .= '<div style="font-size:12px;color:#555555;line-height:1.45">' . $e($info['phone']) . '</div>';
        }
        $logo = $withLogo ? self::brandedLogoUrl() : '';
        if ($logo !== '') {
            $right = '<img src="' . $e($logo) . '" alt="' . $e($info['name'])
                . '" style="max-width:220px;max-height:64px;border:0">';
        } else {
            $right = '<div style="display:inline-block;background:#173f63;color:#ffffff;'
                . 'font-size:13px;font-weight:bold;letter-spacing:1px;padding:8px 14px;border-radius:4px">'
                . $e(strtoupper($title)) . '</div>';
        }
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
            . 'style="border-collapse:collapse;background:#ffffff"><tr>'
            . '<td align="left" valign="top" style="font-family:Arial,Helvetica,sans-serif;padding:0 12px 10px 0">'
            . $left . '</td>'
            . '<td align="right" valign="top" style="font-family:Arial,Helvetica,sans-serif;padding:0 0 10px 0">'
            . $right . '</td></tr></table>'
            . '<div style="border-top:3px solid #173f63;margin:0 0 16px 0"></div>';
    }

    /**
     * Branded HTML body. $paragraphs: plain-text paragraphs (URLs are
     * linkified). $items: rows with name/model/qty/amount keys (model and
     * amount columns appear only when a row carries them). $links:
     * label => URL navy buttons.
     */
    public static function brandedEmailHtml(string $title, array $paragraphs, array $items = [], array $links = [], bool $withLogo = false): string
    {
        $e = static function ($v): string {
            return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        };
        $html = '<div style="font-family:Arial,Helvetica,sans-serif;color:#222222;'
            . 'background:#ffffff;max-width:680px;margin:0 auto;padding:8px 4px">'
            . ($withLogo ? self::brandedHeaderHtml($title, true) : '')
            . '<h2 style="font-size:18px;color:#173f63;margin:0 0 12px 0">' . $e($title) . '</h2>';
        foreach ($paragraphs as $para) {
            $para = trim((string)$para);
            if ($para === '') continue;
            $safe = nl2br($e($para));
            $safe = preg_replace_callback('#https?://[^\s<]+#', static function ($m) {
                $url = rtrim($m[0], '.,)');
                return '<a href="' . $url . '" style="color:#173f63">' . $url . '</a>'
                    . substr($m[0], strlen($url));
            }, $safe);
            $html .= '<p style="font-size:14px;line-height:1.55;margin:0 0 12px 0">' . $safe . '</p>';
        }
        if ($items !== []) {
            $hasModel = false;
            $hasAmount = false;
            foreach ($items as $it) {
                if (trim((string)($it['model'] ?? '')) !== '') $hasModel = true;
                if (trim((string)($it['amount'] ?? '')) !== '') $hasAmount = true;
            }
            $th = 'background:#173f63;color:#ffffff;font-size:12px;text-align:left;padding:8px 10px';
            $html .= '<table width="100%" cellpadding="0" cellspacing="0" '
                . 'style="border-collapse:collapse;border:1px solid #d7e0ea;margin:4px 0 16px 0"><tr>'
                . '<th style="' . $th . '">Item</th>'
                . ($hasModel ? '<th style="' . $th . '">Model</th>' : '')
                . '<th style="' . $th . ';text-align:right">Qty</th>'
                . ($hasAmount ? '<th style="' . $th . ';text-align:right">Amount</th>' : '')
                . '</tr>';
            $i = 0;
            foreach ($items as $it) {
                $bg = ($i++ % 2 === 1) ? 'background:#f2f6fa;' : '';
                $td = $bg . 'font-size:13px;padding:8px 10px;border-top:1px solid #d7e0ea;vertical-align:top';
                $html .= '<tr><td style="' . $td . '">' . $e($it['name'] ?? '') . '</td>'
                    . ($hasModel ? '<td style="' . $td . '">' . $e($it['model'] ?? '') . '</td>' : '')
                    . '<td style="' . $td . ';text-align:right">' . $e($it['qty'] ?? '') . '</td>'
                    . ($hasAmount ? '<td style="' . $td . ';text-align:right">' . $e($it['amount'] ?? '') . '</td>' : '')
                    . '</tr>';
            }
            $html .= '</table>';
        }
        foreach ($links as $label => $url) {
            if (trim((string)$url) === '') continue;
            $html .= '<p style="margin:0 0 12px 0"><a href="' . $e($url) . '" '
                . 'style="display:inline-block;background:#173f63;color:#ffffff;text-decoration:none;'
                . 'font-size:14px;font-weight:bold;padding:10px 18px;border-radius:4px">'
                . $e($label) . '</a></p>';
        }
        $info = self::brandedStoreInfo();
        $html .= '<div style="border-top:1px solid #d7e0ea;margin-top:18px;padding-top:10px;'
            . 'font-size:12px;color:#666666">Thank you,<br>' . $e($info['name'])
            . ($info['phone'] !== '' ? ' &middot; ' . $e($info['phone']) : '')
            . '</div></div>';
        return $html;
    }

}
