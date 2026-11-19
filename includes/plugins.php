<?php

declare(strict_types=1);

if (!defined('YOURLS_ABSPATH') && !defined('AIC_TESTING')) {
    http_response_code(403);
    exit;
}

function aic_api_plugins($return)
{
    if (is_array($return)) {
        return $return;
    }
    try {
        return aic_handle_plugins();
    } catch (Throwable $e) {
        aic_debug('plugins', $e);

        return aic_error(500, 'The plugins action failed.');
    }
}

function aic_api_plugin_install($return)
{
    if (is_array($return)) {
        return $return;
    }
    try {
        return aic_handle_plugin_install();
    } catch (Throwable $e) {
        aic_debug('plugin-install', $e);

        return aic_error(500, 'The plugin install failed.');
    }
}

function aic_api_plugin_activate($return)
{
    if (is_array($return)) {
        return $return;
    }

    return aic_handle_plugin_lifecycle('plugin-activate');
}

function aic_api_plugin_deactivate($return)
{
    if (is_array($return)) {
        return $return;
    }

    return aic_handle_plugin_lifecycle('plugin-deactivate');
}

function aic_api_plugin_uninstall($return)
{
    if (is_array($return)) {
        return $return;
    }

    return aic_handle_plugin_lifecycle('plugin-uninstall');
}

function aic_handle_plugins(): array
{
    $found = function_exists('yourls_get_plugins') ? yourls_get_plugins() : [];
    $active = array_map('strval', (array) yourls_get_option('active_plugins'));
    $plugins = [];
    foreach ((array) $found as $file => $data) {
        if (!is_array($data)) {
            $data = [];
        }
        $file = (string) $file;
        $folder = dirname($file);
        $plugins[] = [
            'folder' => $folder,
            'file' => $file,
            'name' => (string) ($data['Plugin Name'] ?? $folder),
            'version' => (string) ($data['Version'] ?? ''),
            'author' => (string) ($data['Author'] ?? ''),
            'description' => (string) ($data['Description'] ?? ''),
            'active' => in_array($file, $active, true),
            'protected' => $folder === AIC_SELF_FOLDER,
        ];
    }

    return [
        'statusCode' => 200,
        'message' => 'success',
        'simple' => count($plugins) . ' plugins',
        'plugins' => $plugins,
        'plugin_dir_writable' => aic_plugin_root() !== '' && is_writable(aic_plugin_root()),
    ];
}

function aic_handle_plugin_install(): array
{
    $params = aic_request_params(['source', 'ref', 'checksum', 'folder', 'activate', 'upgrade', 'confirm_token', 'confirm_phrase']);
    $parsed = aic_parse_install_source($params['source'], $params['ref']);
    if (($parsed['ok'] ?? false) !== true) {
        aic_audit('plugin-install', 'denied', $params['source'], (string) $parsed['error']);

        return aic_error(400, (string) $parsed['error']);
    }
    if (trim($params['checksum']) !== '' && aic_normalize_checksum($params['checksum']) === '') {
        return aic_error(400, 'The checksum must be a SHA-256 hex string.');
    }
    $checksum = aic_normalize_checksum($params['checksum']);
    $permit = aic_allowlist_permits($parsed, aic_allowlist(), $checksum);
    if (!$permit['ok']) {
        aic_audit('plugin-install', 'denied', (string) $parsed['download_url'], $permit['error']);

        return aic_error(403, $permit['error']);
    }
    $allowPrivate = aic_private_networks_enabled();
    if (!aic_scheme_allowed((string) $parsed['scheme'], $parsed['port'] !== null ? (int) $parsed['port'] : null, $allowPrivate)) {
        aic_audit('plugin-install', 'denied', (string) $parsed['download_url'], 'Only https downloads are allowed.');

        return aic_error(403, 'Only https downloads are allowed.');
    }
    $folder = $params['folder'] !== '' ? aic_sanitize_folder($params['folder']) : aic_sanitize_folder((string) ($parsed['folder_hint'] ?? ''));
    if ($folder === null) {
        $message = strtolower($params['folder']) === AIC_SELF_FOLDER
            ? 'AI Connector cannot replace itself through the API.'
            : 'Give a folder name using lowercase letters, numbers, and hyphens.';
        aic_audit('plugin-install', 'denied', $params['folder'], $message);

        return aic_error(400, $message);
    }
    $root = aic_plugin_root();
    if ($root === '' || !is_writable($root)) {
        return aic_error(500, 'The YOURLS plugin directory is not writable.');
    }
    if (!class_exists('ZipArchive')) {
        return aic_error(500, 'The PHP zip extension is not installed.');
    }
    $dest = $root . '/' . $folder;
    if (is_dir($dest) && $params['upgrade'] !== '1') {
        return aic_error(409, 'That plugin folder already exists. Send upgrade=1 to replace it.');
    }

    $params['folder'] = $folder;
    $params['source'] = ($parsed['kind'] ?? '') === 'github'
        ? $parsed['owner'] . '/' . $parsed['repo']
        : (string) $parsed['download_url'];
    $params['ref'] = (string) ($parsed['ref'] ?? '');
    $gate = aic_gate_confirmation('plugin-install', $params);
    if ($gate !== null) {
        return $gate;
    }

    $download = aic_download_to_temp((string) $parsed['download_url'], $allowPrivate);
    if (!$download['ok']) {
        aic_audit('plugin-install', 'error', (string) $parsed['download_url'], $download['error']);

        return aic_error(502, $download['error']);
    }

    $fileHash = '';
    try {
        $hashed = hash_file('sha256', $download['path']);
        if (!is_string($hashed)) {
            aic_audit('plugin-install', 'error', $folder, 'Could not hash the download.');

            return aic_error(500, 'Could not hash the download.');
        }
        $fileHash = $hashed;
        $pin = aic_normalize_checksum((string) ($permit['entry']['pin_checksum'] ?? ''));
        if (($checksum !== '' && !hash_equals($checksum, $fileHash)) || ($pin !== '' && !hash_equals($pin, $fileHash))) {
            aic_audit('plugin-install', 'denied', $folder, 'The download checksum did not match.');

            return aic_error(400, 'The download checksum did not match.');
        }

        $tmp = aic_tmp_dir();
        if ($tmp === null) {
            return aic_error(500, 'Could not create a temporary directory.');
        }
        $stage = $tmp . '/stage-' . bin2hex(random_bytes(4));
        if (!mkdir($stage, 0700, true) && !is_dir($stage)) {
            return aic_error(500, 'Could not stage the plugin.');
        }
        $extracted = aic_extract_zip_to($download['path'], $stage);
        if (!$extracted['ok']) {
            aic_rrmdir($stage, $tmp);
            aic_audit('plugin-install', 'denied', $folder, $extracted['error']);

            return aic_error(400, $extracted['error']);
        }

        $backup = '';
        if (is_dir($dest)) {
            $backup = $dest . '.aic-bak-' . bin2hex(random_bytes(3));
            if (!aic_move_dir($dest, $backup)) {
                aic_rrmdir($stage, $tmp);

                return aic_error(500, 'Could not move the existing plugin aside.');
            }
        }
        if (!aic_move_dir($stage, $dest)) {
            if ($backup !== '' && !is_dir($dest)) {
                aic_move_dir($backup, $dest);
            }
            aic_rrmdir($stage, $tmp);

            return aic_error(500, 'Could not move the plugin into place.');
        }
        if ($backup !== '') {
            aic_rrmdir($backup, $root);
        }
    } finally {
        if (is_file($download['path'])) {
            @unlink($download['path']);
        }
    }

    $activated = false;
    $activationError = '';
    if ($params['activate'] === '1') {
        $result = yourls_activate_plugin($folder . '/plugin.php');
        if ($result === true) {
            $activated = true;
        } else {
            $activationError = is_string($result) ? $result : 'Activation failed.';
        }
    }
    aic_audit('plugin-install', 'success', $folder, (string) $parsed['download_url']);

    $plugin = [
        'folder' => $folder,
        'file' => $folder . '/plugin.php',
        'activated' => $activated,
        'checksum' => $fileHash,
    ];
    if ($activationError !== '') {
        $plugin['activation_error'] = $activationError;
    }

    return [
        'statusCode' => 200,
        'message' => $activationError === '' ? 'success' : 'installed_not_activated',
        'simple' => 'Installed ' . $folder,
        'plugin' => $plugin,
    ];
}

function aic_handle_plugin_lifecycle(string $action): array
{
    try {
        $raw = strtolower(aic_request_string('plugin', 80));
        if ($raw === AIC_SELF_FOLDER && $action !== 'plugin-activate') {
            aic_audit($action, 'denied', $raw, 'AI Connector cannot be deactivated or removed through the API.');

            return aic_error(403, 'AI Connector cannot be deactivated or removed through the API. Use the YOURLS plugin page.');
        }
        $folder = aic_sanitize_folder($raw);
        if ($folder === null) {
            return aic_error(400, 'Name the plugin folder using lowercase letters, numbers, and hyphens.');
        }
        $path = aic_folder_path($folder);
        $root = aic_plugin_root();
        if ($path === null || $root === '' || !is_dir($path) || !is_file($path . '/plugin.php')) {
            return aic_error(404, 'That plugin folder was not found.');
        }
        $params = aic_request_params(['plugin', 'confirm_token', 'confirm_phrase']);
        $params['plugin'] = $folder;
        $gate = aic_gate_confirmation($action, $params);
        if ($gate !== null) {
            return $gate;
        }

        $relative = $folder . '/plugin.php';
        if ($action === 'plugin-activate') {
            if (yourls_is_active_plugin($relative)) {
                return [
                    'statusCode' => 200,
                    'message' => 'success',
                    'simple' => $folder . ' is already active',
                    'plugin' => ['folder' => $folder, 'active' => true],
                ];
            }
            $result = yourls_activate_plugin($relative);
            if ($result !== true) {
                aic_audit($action, 'error', $folder, is_string($result) ? $result : 'Activation failed.');

                return aic_error(500, is_string($result) ? $result : 'Activation failed.');
            }
            aic_audit($action, 'success', $folder, 'Activated.');

            return ['statusCode' => 200, 'message' => 'success', 'simple' => 'Activated ' . $folder, 'plugin' => ['folder' => $folder, 'active' => true]];
        }

        if ($action === 'plugin-deactivate') {
            if (!yourls_is_active_plugin($relative)) {
                return [
                    'statusCode' => 200,
                    'message' => 'success',
                    'simple' => $folder . ' is not active',
                    'plugin' => ['folder' => $folder, 'active' => false],
                ];
            }
            $result = yourls_deactivate_plugin($relative);
            if ($result !== true) {
                aic_audit($action, 'error', $folder, is_string($result) ? $result : 'Deactivation failed.');

                return aic_error(500, is_string($result) ? $result : 'Deactivation failed.');
            }
            aic_audit($action, 'success', $folder, 'Deactivated.');

            return ['statusCode' => 200, 'message' => 'success', 'simple' => 'Deactivated ' . $folder, 'plugin' => ['folder' => $folder, 'active' => false]];
        }

        if (yourls_is_active_plugin($relative)) {
            $result = yourls_deactivate_plugin($relative);
            if ($result !== true) {
                aic_audit($action, 'error', $folder, is_string($result) ? $result : 'Could not deactivate before uninstall.');

                return aic_error(500, is_string($result) ? $result : 'Could not deactivate before uninstall.');
            }
        }
        if (!aic_rrmdir($path, $root)) {
            aic_audit($action, 'error', $folder, 'Could not delete the plugin directory.');

            return aic_error(500, 'Could not delete the plugin directory.');
        }
        aic_audit($action, 'success', $folder, 'Uninstalled.');

        return ['statusCode' => 200, 'message' => 'success', 'simple' => 'Uninstalled ' . $folder, 'plugin' => ['folder' => $folder, 'removed' => true]];
    } catch (Throwable $e) {
        aic_debug($action, $e);

        return aic_error(500, 'The plugin action failed.');
    }
}
