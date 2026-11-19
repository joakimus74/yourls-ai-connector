<?php

declare(strict_types=1);

if (!defined('YOURLS_ABSPATH') && !defined('AIC_TESTING')) {
    http_response_code(403);
    exit;
}

function aic_option(string $name, mixed $default = null): mixed
{
    if (!function_exists('yourls_get_option')) {
        return $default;
    }
    $value = yourls_get_option($name);
    if ($value === false || $value === null) {
        return $default;
    }

    return $value;
}

function aic_set_option(string $name, mixed $value): void
{
    if (!function_exists('yourls_get_option')) {
        return;
    }
    $current = yourls_get_option($name);
    if ($current === false) {
        yourls_add_option($name, $value);
        return;
    }
    yourls_update_option($name, $value);
}

/**
 * @template T
 * @param callable(bool): T $callback
 * @return T
 */
function aic_with_lock(callable $callback): mixed
{
    $dir = aic_tmp_dir();
    $handle = $dir !== null ? @fopen($dir . '/lock', 'c') : false;
    if ($handle === false) {
        return $callback(false);
    }
    $locked = flock($handle, LOCK_EX);
    try {
        return $callback($locked);
    } finally {
        if ($locked) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);
    }
}

function aic_tmp_dir(): ?string
{
    $candidates = [];
    $system = sys_get_temp_dir();
    if (is_string($system) && $system !== '') {
        $candidates[] = $system;
    }
    if (defined('AIC_PLUGIN_DIR')) {
        $candidates[] = AIC_PLUGIN_DIR . '/tmp';
    }
    foreach ($candidates as $dir) {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            continue;
        }
        if (!is_writable($dir)) {
            continue;
        }
        $real = realpath($dir);
        $plugin = defined('AIC_PLUGIN_DIR') ? realpath(AIC_PLUGIN_DIR) : false;
        if (is_string($real) && is_string($plugin) && aic_path_is_inside($plugin, $real)) {
            $htaccess = $real . '/.htaccess';
            if (!is_file($htaccess)) {
                @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
            }
        }

        return $dir;
    }

    return null;
}

/**
 * @return array{mode: string, phrase_hash: string, pending: list<array<string, mixed>>}
 */
function aic_confirmation_state(): array
{
    $mode = aic_option('aic_confirmation_mode', 'token');
    if (!is_string($mode) || !in_array($mode, ['off', 'token', 'phrase'], true)) {
        $mode = 'token';
    }
    $phrase = aic_option('aic_confirm_phrase_hash', '');
    $pending = aic_option('aic_confirmations', []);

    return [
        'mode' => $mode,
        'phrase_hash' => is_string($phrase) ? $phrase : '',
        'pending' => is_array($pending) ? array_values($pending) : [],
    ];
}

/**
 * @param array{mode: string, phrase_hash: string, pending: list<array<string, mixed>>} $state
 */
function aic_confirmation_save(array $state): void
{
    aic_set_option('aic_confirmation_mode', $state['mode']);
    aic_set_option('aic_confirm_phrase_hash', $state['phrase_hash']);
    aic_set_option('aic_confirmations', array_values($state['pending']));
}

function aic_private_networks_enabled(): bool
{
    if (getenv('AIC_ALLOW_PRIVATE_NETWORKS') === '1') {
        return true;
    }

    return aic_option('aic_allow_private_networks', '0') === '1';
}

/**
 * @return list<array<string, mixed>>
 */
function aic_allowlist(): array
{
    $list = aic_option('aic_allowlist', []);

    return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
}

/**
 * @param list<array<string, mixed>> $entries
 */
function aic_save_allowlist(array $entries): void
{
    aic_set_option('aic_allowlist', array_values($entries));
}

/**
 * @return list<array<string, mixed>>
 */
function aic_audit_log(): array
{
    $log = aic_option('aic_audit', []);

    return is_array($log) ? array_values($log) : [];
}

function aic_audit(string $action, string $result, string $target, string $detail, string $actor = 'api'): void
{
    $entry = [
        'time' => gmdate('c'),
        'action' => aic_plain_text($action, 40),
        'result' => aic_plain_text($result, 40),
        'actor' => aic_plain_text($actor, 20),
        'ip' => aic_client_ip(),
        'target' => aic_plain_text($target, 180),
        'detail' => aic_plain_text($detail, 300),
    ];
    aic_with_lock(static function () use ($entry): void {
        aic_set_option('aic_audit', aic_audit_append(aic_audit_log(), $entry));
    });
}

function aic_client_ip(): string
{
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';

    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
}

/**
 * @param array<string, mixed> $params
 * @return array<string, mixed>|null Null when the action may proceed.
 */
function aic_gate_confirmation(string $action, array $params): ?array
{
    $prepared = ['decision' => 'deny', 'state' => aic_confirmation_state(), 'token' => '', 'error' => '', 'summary' => ''];
    aic_with_lock(static function () use ($action, $params, &$prepared): void {
        $prepared = aic_confirmation_prepare(aic_confirmation_state(), $action, $params, time());
        aic_confirmation_save($prepared['state']);
    });

    if ($prepared['decision'] === 'allow') {
        return null;
    }

    $target = aic_plain_text((string) ($params['source'] ?? $params['plugin'] ?? ''), 180);
    if ($prepared['decision'] === 'challenge') {
        aic_audit($action, 'confirmation_required', $target, $prepared['summary']);

        return [
            'statusCode' => 202,
            'message' => 'confirmation_required',
            'simple' => 'Confirmation required',
            'confirmation' => [
                'token' => $prepared['token'],
                'expires_in' => AIC_CONFIRMATION_TTL,
                'action' => $action,
                'summary' => $prepared['summary'],
                'requires' => 'Ask a person to approve this, then send the same request again with confirm_token set to this token.',
            ],
        ];
    }

    aic_audit($action, 'denied', $target, $prepared['error']);

    return aic_error(403, $prepared['error'] !== '' ? $prepared['error'] : 'Confirmation failed.');
}
