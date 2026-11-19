<?php

declare(strict_types=1);

if (!defined('YOURLS_ABSPATH') && !defined('AIC_TESTING')) {
    http_response_code(403);
    exit;
}

function aic_api_capabilities($return)
{
    if (is_array($return)) {
        return $return;
    }

    $catalog = aic_action_catalog();
    $styles = [];
    foreach (aic_qr_styles() as $name => $style) {
        $styles[] = array_merge(['name' => $name], $style);
    }
    $root = aic_plugin_root();

    return [
        'statusCode' => 200,
        'message' => 'success',
        'simple' => 'capabilities',
        'capabilities' => [
            'connector' => AIC_VERSION,
            'php' => PHP_VERSION,
            'yourls' => defined('YOURLS_VERSION') ? YOURLS_VERSION : '',
            'confirmation_mode' => aic_confirmation_state()['mode'],
            'private_network_downloads' => aic_private_networks_enabled(),
            'limits' => [
                'max_download_bytes' => AIC_MAX_DOWNLOAD_BYTES,
                'confirmation_ttl' => AIC_CONFIRMATION_TTL,
            ],
            'plugin_dir' => [
                'writable' => $root !== '' && is_writable($root),
                'zip' => class_exists('ZipArchive'),
                'curl' => function_exists('curl_init'),
                'allow_url_fopen' => (bool) filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN),
                'gd' => extension_loaded('gd'),
            ],
            'qr_styles' => $styles,
            'actions' => array_values($catalog),
        ],
    ];
}

/**
 * @return array<string, array<string, mixed>>
 */
function aic_action_catalog(): array
{
    $actions = aic_known_actions();
    if (function_exists('yourls_apply_filter')) {
        $filtered = yourls_apply_filter('ai_connector_actions', $actions);
        if (is_array($filtered)) {
            foreach ($filtered as $name => $action) {
                if (!is_string($name) || !preg_match('/^[a-z0-9][a-z0-9_-]{0,60}$/', $name) || !is_array($action)) {
                    continue;
                }
                $actions[$name] = aic_normalize_action($name, $action, (string) ($action['source'] ?? 'extension'));
            }
        }
    }

    global $yourls_filters;
    if (is_array($yourls_filters ?? null)) {
        foreach (array_keys($yourls_filters) as $hook) {
            $hook = (string) $hook;
            if (!str_starts_with($hook, 'api_action_')) {
                continue;
            }
            $name = substr($hook, strlen('api_action_'));
            if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,60}$/', $name)) {
                continue;
            }
            if (!isset($actions[$name])) {
                $actions[$name] = aic_normalize_action($name, [
                    'description' => 'Custom API action registered by a plugin. Arguments are not described.',
                    'mutating' => true,
                    'destructive' => true,
                    'schema' => 'unknown',
                ], 'extension');
            }
            $actions[$name]['registered'] = true;
        }
    }

    ksort($actions);

    return $actions;
}

/**
 * @return array<string, array<string, mixed>>
 */
function aic_known_actions(): array
{
    $core = static function (string $name, string $title, string $description, array $params): array {
        return aic_normalize_action($name, [
            'title' => $title,
            'description' => $description,
            'mutating' => false,
            'destructive' => false,
            'idempotent' => true,
            'confirmation' => false,
            'params' => $params,
        ], 'core');
    };
    $own = static function (string $name, string $title, string $description, bool $mutating, bool $destructive, bool $confirmation, array $params, bool $idempotent = false): array {
        return aic_normalize_action($name, [
            'title' => $title,
            'description' => $description,
            'mutating' => $mutating,
            'destructive' => $destructive,
            'idempotent' => $idempotent,
            'confirmation' => $confirmation,
            'params' => $params,
        ], 'ai-connector');
    };

    return [
        'shorturl' => $core('shorturl', 'Shorten URL', 'Create a short URL. Provided by YOURLS core.', [
            aic_param('url', 'Long http(s) URL to shorten.', true),
            aic_param('keyword', 'Optional custom keyword.', false),
            aic_param('title', 'Optional title. Core fetches one when this is omitted.', false),
        ]),
        'expand' => $core('expand', 'Expand short URL', 'Resolve a keyword to its long URL. Provided by YOURLS core.', [
            aic_param('shorturl', 'Keyword or full short URL.', true),
        ]),
        'url-stats' => $core('url-stats', 'Link stats', 'Clicks and metadata for one short URL. Provided by YOURLS core.', [
            aic_param('shorturl', 'Keyword or full short URL.', true),
        ]),
        'stats' => $core('stats', 'Ranked link stats', 'Top, bottom, newest, or random links. Provided by YOURLS core.', [
            aic_param('filter', 'One of top, bottom, rand, last.', false),
            aic_param('limit', 'Maximum rows.', false, 'number'),
        ]),
        'db-stats' => $core('db-stats', 'Global stats', 'Total links and total clicks. Provided by YOURLS core.', []),
        'version' => $core('version', 'YOURLS version', 'YOURLS version string. Provided by YOURLS core.', []),
        'update' => $own('update', 'Update short URL', 'Change the long URL of an existing keyword.', true, true, false, [
            aic_param('keyword', 'Existing keyword.', true),
            aic_param('url', 'New http(s) destination.', true),
            aic_param('title', 'Replacement title. The current title is kept when this is omitted.', false),
            aic_param('newkeyword', 'Optional replacement keyword.', false),
        ], true),
        'delete' => $own('delete', 'Delete short URL', 'Delete a keyword and its click log.', true, true, false, [
            aic_param('keyword', 'Keyword to delete.', true),
        ], true),
        'list' => $own('list', 'List or search links', 'Search keywords, destinations, and titles.', false, false, false, [
            aic_param('search', 'Optional substring.', false),
            aic_param('limit', 'Page size, 1 to 100. Default 20.', false, 'number'),
            aic_param('offset', 'Rows to skip.', false, 'number'),
            aic_param('sort', 'newest, oldest, clicks, or keyword.', false),
        ], true),
        'qr' => $own('qr', 'QR code', 'QR code for a short URL. The style name is reserved for a future QR-style plugin.', false, false, false, [
            aic_param('keyword', 'Existing keyword.', true),
            aic_param('image', 'svg (default) or png. Named image because YOURLS reserves format for json, xml, or simple.', false),
            aic_param('style', 'Named style. Only default is built in.', false),
            aic_param('scale', 'Module scale from 1 to 12.', false, 'number'),
            aic_param('margin', 'Quiet zone in modules, 2 to 8. Default 4.', false, 'number'),
            aic_param('ecc', 'Error correction L, M, Q, or H. Default M.', false),
        ], true),
        'plugins' => $own('plugins', 'List plugins', 'Installed plugins and whether each one is active.', false, false, false, [], true),
        'plugin-install' => $own('plugin-install', 'Install plugin', 'Install a zip from an allowlisted GitHub repository or URL.', true, true, true, [
            aic_param('source', 'owner/repo or an https URL.', true),
            aic_param('ref', 'Release tag or 40-character commit.', false),
            aic_param('checksum', 'SHA-256 of the zip. Required when the allowlist says so.', false),
            aic_param('folder', 'Destination folder. Cannot be ai-connector.', false),
            aic_param('activate', 'Activate after install.', false, 'boolean'),
            aic_param('upgrade', 'Replace an existing folder.', false, 'boolean'),
            aic_param('confirm_token', 'One-time token from a previous confirmation_required response.', false),
            aic_param('confirm_phrase', 'Admin confirmation phrase, when phrase mode is on.', false),
        ]),
        'plugin-activate' => $own('plugin-activate', 'Activate plugin', 'Activate an installed plugin.', true, false, true, [
            aic_param('plugin', 'Plugin folder name.', true),
            aic_param('confirm_token', 'One-time confirmation token.', false),
            aic_param('confirm_phrase', 'Admin confirmation phrase.', false),
        ], true),
        'plugin-deactivate' => $own('plugin-deactivate', 'Deactivate plugin', 'Deactivate an installed plugin. AI Connector cannot be deactivated through the API.', true, true, true, [
            aic_param('plugin', 'Plugin folder name.', true),
            aic_param('confirm_token', 'One-time confirmation token.', false),
            aic_param('confirm_phrase', 'Admin confirmation phrase.', false),
        ], true),
        'plugin-uninstall' => $own('plugin-uninstall', 'Uninstall plugin', 'Deactivate and delete a plugin folder. AI Connector cannot uninstall itself.', true, true, true, [
            aic_param('plugin', 'Plugin folder name.', true),
            aic_param('confirm_token', 'One-time confirmation token.', false),
            aic_param('confirm_phrase', 'Admin confirmation phrase.', false),
        ], true),
        'capabilities' => $own('capabilities', 'Discover capabilities', 'List API actions, QR styles, and installer limits, including actions added by companion plugins.', false, false, false, [], true),
    ];
}

/**
 * @param array<string, mixed> $action
 * @return array<string, mixed>
 */
function aic_normalize_action(string $name, array $action, string $source): array
{
    $params = [];
    foreach ($action['params'] ?? [] as $param) {
        if (!is_array($param) || empty($param['name'])) {
            continue;
        }
        $params[] = [
            'name' => aic_plain_text((string) $param['name'], 40),
            'type' => in_array(($param['type'] ?? 'string'), ['string', 'number', 'boolean'], true) ? $param['type'] : 'string',
            'required' => !empty($param['required']),
            'description' => aic_plain_text((string) ($param['description'] ?? ''), 200),
        ];
    }

    return [
        'name' => $name,
        'title' => aic_plain_text((string) ($action['title'] ?? $name), 80),
        'description' => aic_plain_text((string) ($action['description'] ?? ''), 400),
        'mutating' => !empty($action['mutating']),
        'destructive' => !empty($action['destructive']),
        'idempotent' => !empty($action['idempotent']),
        'confirmation' => !empty($action['confirmation']),
        'source' => aic_plain_text($source, 40),
        'schema' => (string) ($action['schema'] ?? 'described'),
        'registered' => true,
        'params' => $params,
    ];
}

/**
 * @return array{name: string, type: string, required: bool, description: string}
 */
function aic_param(string $name, string $description, bool $required, string $type = 'string'): array
{
    return [
        'name' => $name,
        'type' => $type,
        'required' => $required,
        'description' => $description,
    ];
}
