<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX Returns & Exchanges installer (v1.0.0).
 * Creates RMA tables, Configuration > zenX Returns & Exchanges settings,
 * and the Customers > zenX Returns & Exchanges admin page.
 * Uninstall deregisters the admin page and removes settings; RMA tables
 * and history are retained (purge SQL in README) so return records are
 * never destroyed by an uninstall.
 */
class ScriptedInstaller extends ScriptedInstallBase
{

    /** ScriptedInstallHelpers (addConfigurationKey/deleteConfigurationKeys/
     *  addConfigurationGroup) arrived in Zen Cart 2.0.1; on 2.0.0 do the
     *  same work directly. addConfigurationGroup also changed signature:
     *  2.0.1 takes (string $title, array $properties), 2.1+ takes
     *  (array $properties). */
    private function zenxAddConfigurationKey(string $key, array $properties): void
    {
        if (method_exists($this, 'addConfigurationKey')) {
            $this->addConfigurationKey($key, $properties);
            return;
        }
        global $db;
        $exists = $db->Execute("SELECT configuration_id FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key = '" . $db->prepare_input($key) . "' LIMIT 1");
        if (!$exists->EOF) return;
        $data = ['configuration_key' => $key, 'date_added' => 'now()'];
        foreach (['configuration_title', 'configuration_value', 'configuration_description',
                  'configuration_group_id', 'sort_order', 'use_function', 'set_function',
                  'val_function'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform(TABLE_CONFIGURATION, $data);
    }

    private function zenxAddConfigurationGroup(array $properties): int
    {
        global $db;
        $title = (string)($properties['configuration_group_title'] ?? '');
        if ($title !== '') {
            $existing = $db->Execute("SELECT configuration_group_id FROM " . TABLE_CONFIGURATION_GROUP
                . " WHERE configuration_group_title = '" . $db->prepare_input($title) . "'"
                . " ORDER BY configuration_group_id LIMIT 1");
            if (!$existing->EOF) return (int)$existing->fields['configuration_group_id'];
        }
        if (method_exists($this, 'addConfigurationGroup')) {
            $param = (new ReflectionMethod($this, 'addConfigurationGroup'))->getParameters()[0] ?? null;
            $type = $param !== null ? $param->getType() : null;
            if ($type instanceof ReflectionNamedType && $type->getName() === 'string') {
                // Zen Cart 2.0.1 signature. Its implementation runs a
                // broken UPDATE (double WHERE) when sort_order is empty,
                // which is a fatal DB error, so always supply one.
                if (empty($properties['sort_order'])) {
                    $max = $db->Execute("SELECT COALESCE(MAX(configuration_group_id), 0) AS m FROM " . TABLE_CONFIGURATION_GROUP);
                    $properties['sort_order'] = (int)$max->fields['m'] + 1;
                }
                return (int)$this->addConfigurationGroup($title, $properties);
            }
            return (int)$this->addConfigurationGroup($properties);
        }
        $data = [];
        foreach (['configuration_group_title', 'configuration_group_description',
                  'sort_order', 'visible'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform(TABLE_CONFIGURATION_GROUP, $data);
        $groupId = (int)$db->insert_ID();
        if (empty($properties['sort_order']) && $groupId > 0) {
            $db->Execute("UPDATE " . TABLE_CONFIGURATION_GROUP . " SET sort_order = " . $groupId
                . " WHERE configuration_group_id = " . $groupId);
        }
        return $groupId;
    }
    private function createTables(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $p . "zenx_rma_requests (
            rma_id int(11) NOT NULL AUTO_INCREMENT,
            rma_number varchar(32) NOT NULL DEFAULT '',
            access_token char(32) NOT NULL DEFAULT '',
            orders_id int(11) NOT NULL DEFAULT 0,
            customers_id int(11) NOT NULL DEFAULT 0,
            customer_name varchar(128) NOT NULL DEFAULT '',
            customer_email varchar(255) NOT NULL DEFAULT '',
            status varchar(32) NOT NULL DEFAULT 'requested',
            resolution varchar(32) NOT NULL DEFAULT 'refund',
            customer_comment text,
            admin_comment text,
            return_tracking varchar(128) NOT NULL DEFAULT '',
            return_carrier varchar(64) NOT NULL DEFAULT '',
            restocking_percent decimal(6,2) NOT NULL DEFAULT 0.00,
            items_total decimal(12,2) NOT NULL DEFAULT 0.00,
            restocking_amount decimal(12,2) NOT NULL DEFAULT 0.00,
            refund_amount decimal(12,2) NOT NULL DEFAULT 0.00,
            refund_method varchar(32) NOT NULL DEFAULT '',
            exchange_order_id int(11) NOT NULL DEFAULT 0,
            date_added datetime DEFAULT NULL,
            last_modified datetime DEFAULT NULL,
            approved_date datetime DEFAULT NULL,
            received_date datetime DEFAULT NULL,
            completed_date datetime DEFAULT NULL,
            PRIMARY KEY (rma_id),
            UNIQUE KEY idx_rma_number (rma_number),
            KEY idx_orders (orders_id), KEY idx_customer (customers_id), KEY idx_status (status)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $p . "zenx_rma_items (
            item_id int(11) NOT NULL AUTO_INCREMENT,
            rma_id int(11) NOT NULL DEFAULT 0,
            orders_products_id int(11) NOT NULL DEFAULT 0,
            products_id int(11) NOT NULL DEFAULT 0,
            products_model varchar(64) NOT NULL DEFAULT '',
            products_name varchar(255) NOT NULL DEFAULT '',
            qty_requested decimal(10,2) NOT NULL DEFAULT 0.00,
            qty_received decimal(10,2) NOT NULL DEFAULT 0.00,
            qty_restocked decimal(10,2) NOT NULL DEFAULT 0.00,
            unit_price decimal(12,2) NOT NULL DEFAULT 0.00,
            reason varchar(128) NOT NULL DEFAULT '',
            condition_status varchar(64) NOT NULL DEFAULT '',
            disposition varchar(32) NOT NULL DEFAULT 'pending',
            photo varchar(255) NOT NULL DEFAULT '',
            exchange_note varchar(255) NOT NULL DEFAULT '',
            PRIMARY KEY (item_id), KEY idx_rma (rma_id), KEY idx_op (orders_products_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $p . "zenx_rma_history (
            history_id int(11) NOT NULL AUTO_INCREMENT,
            rma_id int(11) NOT NULL DEFAULT 0,
            status varchar(32) NOT NULL DEFAULT '',
            comment text,
            notified tinyint(1) NOT NULL DEFAULT 0,
            admin_id int(11) NOT NULL DEFAULT 0,
            date_added datetime DEFAULT NULL,
            PRIMARY KEY (history_id), KEY idx_rma (rma_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    }

    private function installSettings(): void
    {
        $groupId = $this->zenxAddConfigurationGroup([
            'configuration_group_title' => 'zenX Returns & Exchanges',
            'configuration_group_description' => 'Self-serve returns (RMA) rules and emails',
            'visible' => 1,
        ]);
        $bool = "zen_cfg_select_option(['true', 'false'], ";
        $settings = [
            'ZENX_RMA_ENABLED' => ['Returns Enabled', 'true', 'Allow customers to start returns online.', $bool],
            'ZENX_RMA_WINDOW_DAYS' => ['Return Window (days)', '30', 'Days from purchase date a return can be started. 0 = no time limit.', null],
            'ZENX_RMA_CATEGORY_WINDOWS' => ['Per-Category Window Overrides', '', 'Comma list of categoryId:days, e.g. 12:14,25:60. Overrides the return window for products in that master category.', null],
            'ZENX_RMA_NONRETURNABLE_MODELS' => ['Non-Returnable Models', '', 'Comma-separated product models that can never be returned online.', null],
            'ZENX_RMA_RESTOCKING_PERCENT' => ['Restocking Fee %', '0', 'Percentage deducted from the item total on refunds. 0 = no restocking fee.', null],
            'ZENX_RMA_AUTO_APPROVE' => ['Auto-Approve Returns', 'false', 'Approve eligible requests immediately instead of manual review.', $bool],
            'ZENX_RMA_ALLOW_GUEST' => ['Allow Guest Lookup', 'true', 'Let guests start a return with order number + email (no account needed).', $bool],
            'ZENX_RMA_WHO_PAYS_SHIPPING' => ['Who Pays Return Shipping', 'customer', 'customer = customer pays, store = store covers it, label = prepaid label provided after approval.', "zen_cfg_select_option(['customer', 'store', 'label'], "],
            'ZENX_RMA_ELIGIBLE_STATUSES' => ['Eligible Order Status IDs', '', 'Comma-separated order status IDs that may be returned. Blank = any status.', null],
            'ZENX_RMA_REASONS' => ['Return Reasons', 'Changed my mind,Wrong item ordered,Wrong size or color,Damaged or defective,Arrived late,Not as described,Other', 'Comma-separated reasons shown to the customer.', null],
            'ZENX_RMA_CONDITIONS' => ['Item Conditions', 'Unopened,Opened - like new,Used,Damaged', 'Comma-separated condition choices shown to the customer.', null],
            'ZENX_RMA_RETURN_ADDRESS' => ['Return Ship-To Address', '', 'Address customers ship returns to. Blank = store name/address from store settings.', null],
            'ZENX_RMA_INSTRUCTIONS' => ['Return Instructions', '', 'Extra instructions shown on the returns page and packing slip (optional).', null],
            'ZENX_RMA_EMAIL_CUSTOMER' => ['Email Customer on Updates', 'true', 'Email the customer when a return is created and on status changes.', $bool],
            'ZENX_RMA_EMAIL_ADMIN' => ['Email Admin on New Return', 'true', 'Email the store when a new return request arrives.', $bool],
            'ZENX_RMA_ADMIN_EMAIL' => ['Admin Notification Email', '', 'Where new-return notices go. Blank = store owner email.', null],
            'ZENX_RMA_NUMBER_PREFIX' => ['RMA Number Prefix', 'RMA-', 'Prefix for new return numbers, e.g. RMA-20261230-12. Default: RMA-', null],
            'ZENX_RMA_AGING_DAYS' => ['Aging Report Days', '14', 'Open returns older than this many days count as aging in reports. Default: 14', null],
            'ZENX_RMA_LIST_PER_PAGE' => ['Returns Per Page (admin list)', '25', 'How many returns each page of the admin list shows. Default: 25. Staff can pick a different count on the list itself.', null],
            'ZENX_RMA_ARCHIVE_AFTER_DAYS' => ['Archive Finished Returns After (days)', '365', 'Refunded, exchanged, denied, cancelled and closed returns older than this move off the Working list onto the Archived tab. Default: 365. 0 archives them as soon as they finish. Archiving only changes which tab shows them — nothing is deleted, and search/status links still find them under All.', null],
            'ZENX_RMA_EMAIL_SUBJECT_CUSTOMER' => ['Customer Email Subject', '', 'Blank = default "{store_name} return {rma_number} — {status}". Placeholders: {store_name} {rma_number} {order_id} {status}.', null],
            'ZENX_RMA_EMAIL_SUBJECT_ADMIN' => ['Admin Email Subject', '', 'Blank = default "New return request {rma_number} (order #{order_id})". Placeholders: {rma_number} {order_id}.', null],
        ];
        $sort = 1;
        foreach ($settings as $key => [$title, $default, $description, $setFunction]) {
            $properties = [
                'configuration_title' => $title,
                'configuration_value' => $default,
                'configuration_description' => $description,
                'configuration_group_id' => $groupId,
                'sort_order' => $sort++,
            ];
            if ($setFunction !== null) $properties['set_function'] = $setFunction;
            $this->zenxAddConfigurationKey($key, $properties);
        }
    }

    private function registerAdminPage(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_register_admin_page') && function_exists('zen_page_key_exists')) {
            if (!zen_page_key_exists('zenxReturns')) {
                zen_register_admin_page('zenxReturns', 'BOX_ZENX_RETURNS', 'FILENAME_ZENX_RETURNS', '', 'customers', 'Y', 29);
            }
        } else {
            // Installer run outside admin context: register directly.
            $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages"
                . " (page_key, language_key, main_page, page_params, menu_key, display_on_menu, sort_order)"
                . " VALUES ('zenxReturns','BOX_ZENX_RETURNS','FILENAME_ZENX_RETURNS','','customers','Y',29)");
        }
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key) VALUES (1, 'zenxReturns')");
    }

    protected function executeInstall()
    {
        $this->createTables();
        $this->installSettings();
        $this->registerAdminPage();
        parent::executeInstall();
    }
    protected function executeUpgrade($oldVersion = null)
    {
        $this->createTables();
        $this->installSettings();
        $this->registerAdminPage();
        parent::executeUpgrade($oldVersion);
    }
    protected function executeUninstall()
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages(['zenxReturns']);
        } else {
            $db->Execute("DELETE FROM " . $p . "admin_pages WHERE page_key = 'zenxReturns'");
        }
        $db->Execute("DELETE FROM " . $p . "admin_pages_to_profiles WHERE page_key = 'zenxReturns'");
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : $p . 'configuration';
        $groupTable = defined('TABLE_CONFIGURATION_GROUP') ? TABLE_CONFIGURATION_GROUP : $p . 'configuration_group';
        $db->Execute("DELETE FROM " . $configTable . " WHERE configuration_key LIKE 'ZENX_RMA_%'");
        $db->Execute("DELETE FROM " . $groupTable . " WHERE configuration_group_title = 'zenX Returns & Exchanges'");
        // RMA tables retained intentionally; see README purge SQL.
        parent::executeUninstall();
    }
}
