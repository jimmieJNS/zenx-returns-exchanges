<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
if (!defined('FILENAME_ZENX_RETURNS')) define('FILENAME_ZENX_RETURNS', 'zenx_returns');
if (!defined('TABLE_ZENX_RMA_REQUESTS')) define('TABLE_ZENX_RMA_REQUESTS', DB_PREFIX . 'zenx_rma_requests');
if (!defined('TABLE_ZENX_RMA_ITEMS')) define('TABLE_ZENX_RMA_ITEMS', DB_PREFIX . 'zenx_rma_items');
if (!defined('TABLE_ZENX_RMA_HISTORY')) define('TABLE_ZENX_RMA_HISTORY', DB_PREFIX . 'zenx_rma_history');
