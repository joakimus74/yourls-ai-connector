<?php
/*
Plugin Name: AI Connector
Plugin URI: https://yourls.org/
Description: API actions for AI assistants. Adds update, delete, search, QR codes, and a locked-down plugin installer with an allowlist, checksums, confirmation, and an audit log.
Version: 1.0.0
Author: YOURLS AI Connector contributors
Author URI: https://yourls.org/
License: MIT
*/

if (!defined('YOURLS_ABSPATH')) {
    http_response_code(403);
    exit;
}

define('AIC_VERSION', '1.0.0');
define('AIC_PLUGIN_FILE', __FILE__);
define('AIC_PLUGIN_DIR', __DIR__);

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/request.php';
require_once __DIR__ . '/includes/store.php';
require_once __DIR__ . '/includes/download.php';
require_once __DIR__ . '/includes/zip.php';
require_once __DIR__ . '/includes/links.php';
require_once __DIR__ . '/includes/qr.php';
require_once __DIR__ . '/includes/plugins.php';
require_once __DIR__ . '/includes/capabilities.php';
require_once __DIR__ . '/includes/admin.php';

$aicVendor = __DIR__ . '/vendor/autoload.php';
if (is_file($aicVendor)) {
    require_once $aicVendor;
}

/**
 * Register API actions as soon as the plugin file loads. YOURLS includes
 * active plugins before it dispatches yourls-api.php.
 */
foreach ([
    'update' => 'aic_api_update',
    'delete' => 'aic_api_delete',
    'list' => 'aic_api_list',
    'qr' => 'aic_api_qr',
    'plugins' => 'aic_api_plugins',
    'plugin-install' => 'aic_api_plugin_install',
    'plugin-activate' => 'aic_api_plugin_activate',
    'plugin-deactivate' => 'aic_api_plugin_deactivate',
    'plugin-uninstall' => 'aic_api_plugin_uninstall',
    'capabilities' => 'aic_api_capabilities',
] as $aicAction => $aicCallback) {
    yourls_add_filter('api_action_' . $aicAction, $aicCallback);
}

yourls_add_action('plugins_loaded', 'aic_register_admin_page');

function aic_register_admin_page(): void
{
    yourls_register_plugin_page('ai_connector', 'AI Connector', 'aic_admin_page');
}
