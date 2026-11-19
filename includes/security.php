<?php
/**
 * Pure helpers: no YOURLS calls, no I/O except hashing.
 * Safe to include from the test harness.
 */

declare(strict_types=1);

if (!defined('YOURLS_ABSPATH') && !defined('AIC_TESTING')) {
    http_response_code(403);
    exit;
}

if (!defined('AIC_VERSION')) {
    define('AIC_VERSION', '1.0.0');
}

const AIC_MAX_DOWNLOAD_BYTES = 8388608;
const AIC_MAX_UNCOMPRESSED_BYTES = 20971520;
const AIC_MAX_ZIP_FILES = 400;
const AIC_CONFIRMATION_TTL = 600;
const AIC_AUDIT_LIMIT = 500;
const AIC_SELF_FOLDER = 'ai-connector';

/**
 * @return array<string, string>
 */
function aic_colors(): array
{
    return [
        'text' => '#1a1a1a',
        'bg' => '#ffffff',
        'panel' => '#f3f1ea',
        'link' => '#073572',
        'button' => '#0a2f66',
        'button_text' => '#ffffff',
        'danger' => '#6f1222',
        'danger_text' => '#ffffff',
        'error_bg' => '#fdecee',
        'success_bg' => '#e7f4ea',
        'success_text' => '#0e2a16',
        'focus' => '#0a2f66',
        'border' => '#1a1a1a',
    ];
}

/**
 * Text and control pairs that the admin page must keep at AAA contrast,
 * plus non-text pairs (focus, borders) at the 3:1 AA floor.
 *
 * @return list<array{0: string, 1: string, 2: float, 3: string}>
 */
function aic_color_pairs(): array
{
    $c = aic_colors();

    return [
        [$c['text'], $c['bg'], 7.0, 'body text on white'],
        [$c['text'], $c['panel'], 7.0, 'body text on panel'],
        [$c['link'], $c['bg'], 7.0, 'link on white'],
        [$c['link'], $c['panel'], 7.0, 'link on panel'],
        [$c['button_text'], $c['button'], 7.0, 'button label'],
        [$c['danger_text'], $c['danger'], 7.0, 'danger button label'],
        [$c['danger'], $c['bg'], 7.0, 'error text on white'],
        [$c['danger'], $c['error_bg'], 7.0, 'error text on error panel'],
        [$c['success_text'], $c['success_bg'], 7.0, 'success text'],
        [$c['focus'], $c['bg'], 3.0, 'focus ring on white'],
        [$c['border'], $c['bg'], 3.0, 'border on white'],
        [$c['button'], $c['bg'], 3.0, 'button edge on white'],
    ];
}

function aic_contrast_ratio(string $foreground, string $background): float
{
    $l1 = aic_relative_luminance($foreground);
    $l2 = aic_relative_luminance($background);
    $lighter = max($l1, $l2);
    $darker = min($l1, $l2);

    return ($lighter + 0.05) / ($darker + 0.05);
}

function aic_relative_luminance(string $hex): float
{
    $rgb = aic_hex_to_rgb($hex);
    $linear = [];
    foreach ($rgb as $channel) {
        $s = $channel / 255;
        $linear[] = $s <= 0.04045 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
    }

    return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
}

/**
 * @return array{0: int, 1: int, 2: int}
 */
function aic_hex_to_rgb(string $hex): array
{
    $hex = ltrim(trim($hex), '#');
    if (strlen($hex) === 3) {
        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
        return [0, 0, 0];
    }

    return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
}

function aic_error(int $code, string $message, array $extra = []): array
{
    return array_merge([
        'statusCode' => $code,
        'errorCode' => (string) $code,
        'message' => $message,
        'simple' => $message,
    ], $extra);
}

/**
 * @param array<string, mixed> $params
 */
function aic_canonical_params(array $params): string
{
    $ignored = [
        'confirm_token' => true,
        'confirm_phrase' => true,
        'signature' => true,
        'timestamp' => true,
        'hash' => true,
        'format' => true,
        'callback' => true,
        'jsonp' => true,
        'action' => true,
        'nonce' => true,
    ];
    $clean = [];
    foreach ($params as $key => $value) {
        if (!is_string($key) || isset($ignored[$key])) {
            continue;
        }
        if (is_bool($value)) {
            $value = $value ? '1' : '0';
        } elseif (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            continue;
        }
        $clean[$key] = $value;
    }
    ksort($clean);
    $json = json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    return $json === false ? '{}' : $json;
}

/**
 * @param array<string, mixed> $params
 */
function aic_action_summary(string $action, array $params): string
{
    $plugin = isset($params['plugin']) && is_string($params['plugin']) ? $params['plugin'] : '';
    $source = isset($params['source']) && is_string($params['source']) ? $params['source'] : '';
    $ref = isset($params['ref']) && is_string($params['ref']) ? $params['ref'] : '';
    $folder = isset($params['folder']) && is_string($params['folder']) ? $params['folder'] : '';
    $activate = isset($params['activate']) && (string) $params['activate'] === '1';

    return match ($action) {
        'plugin-install' => sprintf(
            'Install %s%s into folder %s%s.',
            $source !== '' ? $source : 'a plugin',
            $ref !== '' ? ' at ' . $ref : '',
            $folder !== '' ? $folder : '(chosen from the archive name)',
            $activate ? ' and activate it' : ''
        ),
        'plugin-activate' => 'Activate the plugin in folder ' . ($plugin !== '' ? $plugin : '(missing)') . '.',
        'plugin-deactivate' => 'Deactivate the plugin in folder ' . ($plugin !== '' ? $plugin : '(missing)') . '.',
        'plugin-uninstall' => 'Deactivate and delete the plugin in folder ' . ($plugin !== '' ? $plugin : '(missing)') . '.',
        default => 'Run the action ' . $action . '.',
    };
}

/**
 * Decide whether a plugin-management action may run.
 *
 * @param array{mode?: string, phrase_hash?: string, pending?: list<array<string, mixed>>} $state
 * @param array<string, mixed> $params
 * @return array{
 *   decision: string,
 *   state: array{mode: string, phrase_hash: string, pending: list<array<string, mixed>>},
 *   token: string,
 *   error: string,
 *   summary: string
 * }
 */
function aic_confirmation_prepare(array $state, string $action, array $params, int $now, ?callable $tokenFactory = null): array
{
    $mode = $state['mode'] ?? 'token';
    if (!in_array($mode, ['off', 'token', 'phrase'], true)) {
        $mode = 'token';
    }
    $phraseHash = isset($state['phrase_hash']) && is_string($state['phrase_hash']) ? $state['phrase_hash'] : '';
    $pending = [];
    foreach ($state['pending'] ?? [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $expires = (int) ($row['expires'] ?? 0);
        if ($expires >= $now && isset($row['hash'], $row['action'], $row['params_hash']) && is_string($row['hash'])) {
            $pending[] = [
                'hash' => $row['hash'],
                'expires' => $expires,
                'action' => (string) $row['action'],
                'params_hash' => (string) $row['params_hash'],
                'summary' => isset($row['summary']) ? (string) $row['summary'] : '',
            ];
        }
    }

    $summary = aic_action_summary($action, $params);
    $paramsHash = hash('sha256', $action . "\n" . aic_canonical_params($params));
    $next = ['mode' => $mode, 'phrase_hash' => $phraseHash, 'pending' => $pending];

    if ($mode === 'off') {
        return ['decision' => 'allow', 'state' => $next, 'token' => '', 'error' => '', 'summary' => $summary];
    }

    if ($mode === 'phrase') {
        if ($phraseHash === '') {
            return [
                'decision' => 'deny',
                'state' => $next,
                'token' => '',
                'error' => 'Confirmation phrase mode is on, but no phrase is set. Set one on the AI Connector admin page.',
                'summary' => $summary,
            ];
        }
        $given = isset($params['confirm_phrase']) && is_string($params['confirm_phrase']) ? $params['confirm_phrase'] : '';
        if ($given === '' || !password_verify($given, $phraseHash)) {
            return [
                'decision' => 'deny',
                'state' => $next,
                'token' => '',
                'error' => 'The confirmation phrase did not match.',
                'summary' => $summary,
            ];
        }

        return ['decision' => 'allow', 'state' => $next, 'token' => '', 'error' => '', 'summary' => $summary];
    }

    $givenToken = isset($params['confirm_token']) && is_string($params['confirm_token']) ? $params['confirm_token'] : '';
    if ($givenToken !== '') {
        $givenHash = hash('sha256', $givenToken);
        $kept = [];
        $matched = false;
        $paramsOk = false;
        foreach ($pending as $row) {
            if (hash_equals($row['hash'], $givenHash)) {
                $matched = true;
                $paramsOk = hash_equals($row['params_hash'], $paramsHash) && $row['action'] === $action;
                continue;
            }
            $kept[] = $row;
        }
        $next['pending'] = $kept;
        if (!$matched || !$paramsOk) {
            return [
                'decision' => 'deny',
                'state' => $next,
                'token' => '',
                'error' => 'The confirmation token is invalid, expired, or was issued for a different request.',
                'summary' => $summary,
            ];
        }

        return ['decision' => 'allow', 'state' => $next, 'token' => '', 'error' => '', 'summary' => $summary];
    }

    $token = $tokenFactory !== null ? (string) $tokenFactory() : bin2hex(random_bytes(16));
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
        $token = bin2hex(random_bytes(16));
    }
    $next['pending'][] = [
        'hash' => hash('sha256', $token),
        'expires' => $now + AIC_CONFIRMATION_TTL,
        'action' => $action,
        'params_hash' => $paramsHash,
        'summary' => $summary,
    ];
    if (count($next['pending']) > 20) {
        $next['pending'] = array_slice($next['pending'], -20);
    }

    return [
        'decision' => 'challenge',
        'state' => $next,
        'token' => $token,
        'error' => '',
        'summary' => $summary,
    ];
}

/**
 * @param list<array<string, mixed>> $log
 * @param array<string, mixed> $entry
 * @return list<array<string, mixed>>
 */
function aic_audit_append(array $log, array $entry, int $limit = AIC_AUDIT_LIMIT): array
{
    array_unshift($log, $entry);
    if (count($log) > $limit) {
        $log = array_slice($log, 0, $limit);
    }

    return $log;
}

function aic_valid_host(string $host): bool
{
    $host = strtolower(trim($host));
    if ($host === '' || strlen($host) > 253) {
        return false;
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return false;
    }
    if (!preg_match('/^[a-z0-9.-]+$/', $host)) {
        return false;
    }
    if (str_contains($host, '..') || str_starts_with($host, '.') || str_ends_with($host, '.') || str_starts_with($host, '-')) {
        return false;
    }
    $labels = explode('.', $host);
    $numeric = 0;
    foreach ($labels as $label) {
        if ($label === '' || strlen($label) > 63 || str_starts_with($label, '-') || str_ends_with($label, '-')) {
            return false;
        }
        if (preg_match('/^[0-9]+$/', $label)) {
            $numeric++;
        }
    }
    if ($numeric === count($labels)) {
        return false;
    }
    $blocked = ['localhost', 'localhost.localdomain', 'metadata.google.internal', 'metadata.google.com'];
    if (in_array($host, $blocked, true)) {
        return false;
    }
    foreach (['.local', '.localhost', '.internal', '.localdomain'] as $suffix) {
        if (str_ends_with($host, $suffix)) {
            return false;
        }
    }

    return true;
}

function aic_ip_is_public(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

function aic_ip_is_metadata(string $ip): bool
{
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        return true;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $long = ip2long($ip);
        if ($long === false) {
            return true;
        }
        $start = ip2long('169.254.0.0');
        $end = ip2long('169.254.255.255');
        if ($long >= $start && $long <= $end) {
            return true;
        }
        if ($long >= ip2long('0.0.0.0') && $long <= ip2long('0.255.255.255')) {
            return true;
        }

        return false;
    }
    if ($ip === '::' || $ip === '::1') {
        return true;
    }

    return false;
}

function aic_ip_allowed(string $ip, bool $allowPrivate): bool
{
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        return false;
    }
    if (aic_ip_is_metadata($ip)) {
        return false;
    }
    if (aic_ip_is_public($ip)) {
        return true;
    }
    if (!$allowPrivate) {
        return false;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $long = ip2long($ip);
        if ($long === false) {
            return false;
        }
        $ranges = [
            ['10.0.0.0', '10.255.255.255'],
            ['172.16.0.0', '172.31.255.255'],
            ['192.168.0.0', '192.168.255.255'],
        ];
        foreach ($ranges as [$start, $end]) {
            if ($long >= ip2long($start) && $long <= ip2long($end)) {
                return true;
            }
        }

        return false;
    }
    $bytes = inet_pton($ip);
    if ($bytes !== false && strlen($bytes) === 16 && (ord($bytes[0]) & 0xfe) === 0xfc) {
        return true;
    }

    return false;
}

/**
 * @param list<string> $ips
 */
function aic_ips_allowed(array $ips, bool $allowPrivate): bool
{
    if ($ips === []) {
        return false;
    }
    foreach ($ips as $ip) {
        if (!aic_ip_allowed($ip, $allowPrivate)) {
            return false;
        }
    }

    return true;
}

function aic_normalize_checksum(string $checksum): string
{
    $checksum = strtolower(trim($checksum));
    if ($checksum !== '' && !preg_match('/^[a-f0-9]{64}$/', $checksum)) {
        return '';
    }

    return $checksum;
}

function aic_sanitize_folder(string $name): ?string
{
    $name = strtolower(trim($name));
    $name = preg_replace('/[^a-z0-9-]+/', '-', $name) ?? '';
    $name = trim($name, '-');
    if ($name === '' || strlen($name) > 40) {
        return null;
    }
    if (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $name)) {
        return null;
    }
    if ($name === AIC_SELF_FOLDER) {
        return null;
    }

    return $name;
}

function aic_classify_ref(string $ref): string
{
    $ref = trim($ref);
    if ($ref === '' || strlen($ref) > 80 || str_contains($ref, '/') || str_contains($ref, '\\')) {
        return 'invalid';
    }
    if (preg_match('/^[a-f0-9]{40}$/', strtolower($ref))) {
        return 'commit';
    }
    if (in_array(strtolower($ref), ['master', 'main', 'develop', 'dev', 'trunk', 'head'], true)) {
        return 'branch';
    }
    if (preg_match('/^[A-Za-z0-9._-]{1,80}$/', $ref)) {
        return 'tag';
    }

    return 'invalid';
}

/**
 * @return array<string, mixed>
 */
function aic_parse_install_source(string $source, string $ref = ''): array
{
    $source = trim($source);
    $ref = trim($ref);
    if ($source === '' || strlen($source) > 500 || preg_match('/[\x00-\x20]/', $source)) {
        return ['ok' => false, 'error' => 'Enter a GitHub repository or an https URL.'];
    }

    if (preg_match('#^[A-Za-z0-9_.-]{1,80}/[A-Za-z0-9_.-]{1,80}$#', $source)) {
        [$owner, $repo] = explode('/', $source, 2);

        return aic_github_source($owner, aic_strip_git_suffix($repo), $ref, 'tag-or-ref');
    }

    $parts = parse_url($source);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return ['ok' => false, 'error' => 'The source is not a repository or an URL.'];
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return ['ok' => false, 'error' => 'URLs with embedded usernames are not allowed.'];
    }
    $scheme = strtolower((string) $parts['scheme']);
    if (!in_array($scheme, ['https', 'http'], true)) {
        return ['ok' => false, 'error' => 'Only https URLs are allowed.'];
    }
    $host = strtolower((string) $parts['host']);
    if (!aic_valid_host($host)) {
        return ['ok' => false, 'error' => 'That host name is not allowed.'];
    }
    $port = isset($parts['port']) ? (int) $parts['port'] : null;
    $path = isset($parts['path']) ? (string) $parts['path'] : '/';
    if (!aic_path_is_safe($path)) {
        return ['ok' => false, 'error' => 'That URL path is not allowed.'];
    }
    $query = isset($parts['query']) ? (string) $parts['query'] : '';
    if ($query !== '' && !preg_match('/^[A-Za-z0-9._~=&%-]{1,200}$/', $query)) {
        return ['ok' => false, 'error' => 'That URL query string is not allowed.'];
    }

    if ($host === 'github.com' || $host === 'codeload.github.com') {
        $parsed = aic_parse_github_path($host, $path, $ref);
        if (($parsed['ok'] ?? false) !== true) {
            return $parsed;
        }
        $parsed['scheme'] = 'https';
        $parsed['port'] = null;
        $parsed['query'] = '';

        return $parsed;
    }

    $folderHint = aic_sanitize_folder(basename($path, '.zip') ?: '');
    $download = $scheme . '://' . $host . ($port !== null ? ':' . $port : '') . $path . ($query !== '' ? '?' . $query : '');

    return [
        'ok' => true,
        'kind' => 'url',
        'scheme' => $scheme,
        'host' => $host,
        'port' => $port,
        'path' => $path,
        'query' => $query,
        'owner' => '',
        'repo' => '',
        'ref' => '',
        'ref_type' => 'url',
        'asset' => '',
        'download_url' => $download,
        'folder_hint' => $folderHint ?? '',
    ];
}

/**
 * @return array<string, mixed>
 */
function aic_github_source(string $owner, string $repo, string $ref, string $hint): array
{
    if (!preg_match('/^[A-Za-z0-9_.-]{1,80}$/', $owner) || !preg_match('/^[A-Za-z0-9_.-]{1,80}$/', $repo)) {
        return ['ok' => false, 'error' => 'The GitHub owner or repository name is not valid.'];
    }
    $refType = aic_classify_ref($ref);
    if ($ref === '' || $refType === 'invalid') {
        return ['ok' => false, 'error' => 'Name a release tag or a 40-character commit. Branch names are refused unless that source explicitly allows them.'];
    }
    if ($hint === 'branch') {
        $refType = 'branch';
    } elseif ($hint === 'tag') {
        $refType = $refType === 'commit' ? 'commit' : 'tag';
    }

    return aic_github_result($owner, $repo, $ref, $refType, '');
}

/**
 * @return array<string, mixed>
 */
function aic_github_result(string $owner, string $repo, string $ref, string $refType, string $asset): array
{
    $owner = $owner;
    $repo = aic_strip_git_suffix($repo);
    $encodedRef = rawurlencode($ref);
    if ($refType === 'commit') {
        $download = "https://codeload.github.com/{$owner}/{$repo}/zip/{$encodedRef}";
    } elseif ($refType === 'branch') {
        $download = "https://codeload.github.com/{$owner}/{$repo}/zip/refs/heads/{$encodedRef}";
    } elseif ($refType === 'asset') {
        $download = "https://github.com/{$owner}/{$repo}/releases/download/{$encodedRef}/{$asset}";
    } else {
        $refType = 'tag';
        $download = "https://codeload.github.com/{$owner}/{$repo}/zip/refs/tags/{$encodedRef}";
    }
    $folder = aic_sanitize_folder($repo) ?? '';

    return [
        'ok' => true,
        'kind' => 'github',
        'scheme' => 'https',
        'host' => 'github.com',
        'port' => null,
        'path' => '/' . $owner . '/' . $repo,
        'query' => '',
        'owner' => $owner,
        'repo' => $repo,
        'ref' => $ref,
        'ref_type' => $refType,
        'asset' => $asset,
        'download_url' => $download,
        'folder_hint' => $folder,
    ];
}

/**
 * @return array<string, mixed>
 */
function aic_parse_github_path(string $host, string $path, string $ref): array
{
    $path = trim($path, '/');
    $bits = $path === '' ? [] : explode('/', $path);
    if (count($bits) < 2) {
        return ['ok' => false, 'error' => 'The GitHub URL needs an owner and a repository.'];
    }
    $owner = $bits[0];
    $repo = aic_strip_git_suffix($bits[1]);

    if ($host === 'github.com' && count($bits) === 2) {
        return aic_github_source($owner, $repo, $ref, 'tag-or-ref');
    }

    if ($host === 'github.com' && ($bits[2] ?? '') === 'archive' && ($bits[3] ?? '') === 'refs' && isset($bits[4], $bits[5])) {
        $kind = $bits[4] === 'heads' ? 'branch' : ($bits[4] === 'tags' ? 'tag' : '');
        $leaf = preg_replace('/\.zip$/', '', $bits[5]) ?? '';
        if ($kind === '' || $leaf === '') {
            return ['ok' => false, 'error' => 'That GitHub archive URL is not a tag, commit, or branch.'];
        }
        $parsed = aic_github_source($owner, $repo, $leaf, $kind === 'branch' ? 'branch' : 'tag');
        if (($parsed['ok'] ?? false) === true && $kind === 'branch') {
            $parsed['ref_type'] = 'branch';
            $parsed['download_url'] = "https://codeload.github.com/{$owner}/{$repo}/zip/refs/heads/" . rawurlencode($leaf);
        }

        return $parsed;
    }

    if ($host === 'github.com' && ($bits[2] ?? '') === 'archive' && isset($bits[3])) {
        $leaf = preg_replace('/\.zip$/', '', $bits[3]) ?? '';

        return aic_github_source($owner, $repo, $leaf, 'tag-or-ref');
    }

    if ($host === 'github.com' && ($bits[2] ?? '') === 'releases' && ($bits[3] ?? '') === 'download' && isset($bits[4], $bits[5])) {
        $tag = $bits[4];
        $asset = $bits[5];
        if (!preg_match('/^[A-Za-z0-9._-]{1,80}\.zip$/', $asset) || aic_classify_ref($tag) === 'invalid') {
            return ['ok' => false, 'error' => 'Release downloads must be a .zip asset from a tag or commit.'];
        }
        $parsed = aic_github_source($owner, $repo, $tag, 'tag');
        if (($parsed['ok'] ?? false) !== true) {
            return $parsed;
        }
        $parsed['ref_type'] = 'asset';
        $parsed['asset'] = $asset;
        $parsed['download_url'] = "https://github.com/{$owner}/{$repo}/releases/download/" . rawurlencode($tag) . '/' . $asset;

        return $parsed;
    }

    if ($host === 'codeload.github.com' && ($bits[2] ?? '') === 'zip') {
        if (($bits[3] ?? '') === 'refs' && isset($bits[4], $bits[5])) {
            $kind = $bits[4] === 'heads' ? 'branch' : 'tag';
            $parsed = aic_github_source($owner, $repo, $bits[5], $kind === 'branch' ? 'branch' : 'tag');
            if (($parsed['ok'] ?? false) === true && $kind === 'branch') {
                $parsed['ref_type'] = 'branch';
            }

            return $parsed;
        }
        if (isset($bits[3])) {
            return aic_github_source($owner, $repo, $bits[3], 'tag-or-ref');
        }
    }

    return ['ok' => false, 'error' => 'That GitHub URL is not a pinned tag, commit, or release asset.'];
}

function aic_strip_git_suffix(string $repo): string
{
    return str_ends_with($repo, '.git') ? substr($repo, 0, -4) : $repo;
}

function aic_path_is_safe(string $path): bool
{
    if ($path === '' || strlen($path) > 400 || str_contains($path, '\\') || str_contains($path, "\0")) {
        return false;
    }
    foreach (explode('/', $path) as $part) {
        if ($part === '..') {
            return false;
        }
    }

    return true;
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function aic_normalize_allowlist_entry(array $input): array
{
    $kind = isset($input['kind']) ? (string) $input['kind'] : '';
    $note = aic_plain_text(isset($input['note']) ? (string) $input['note'] : '', 200);
    $id = isset($input['id']) && is_string($input['id']) && preg_match('/^[a-f0-9]{8,32}$/', $input['id'])
        ? $input['id']
        : bin2hex(random_bytes(8));
    $pinChecksum = aic_normalize_checksum(isset($input['pin_checksum']) ? (string) $input['pin_checksum'] : '');
    if ((isset($input['pin_checksum']) ? trim((string) $input['pin_checksum']) : '') !== '' && $pinChecksum === '') {
        return ['ok' => false, 'error' => 'A pinned checksum must be a SHA-256 hex string.'];
    }

    if ($kind === 'github') {
        $owner = trim((string) ($input['owner'] ?? ''));
        $repo = trim((string) ($input['repo'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_.-]{1,80}$/', $owner)) {
            return ['ok' => false, 'error' => 'Enter a GitHub account or organization name.'];
        }
        if ($repo !== '' && !preg_match('/^[A-Za-z0-9_.-]{1,80}$/', $repo)) {
            return ['ok' => false, 'error' => 'The repository name is not valid. Leave it blank to allow every repository in that account.'];
        }
        $pinRef = trim((string) ($input['pin_ref'] ?? ''));
        if ($pinRef !== '' && aic_classify_ref($pinRef) === 'invalid') {
            return ['ok' => false, 'error' => 'A pinned ref must be a tag or a 40-character commit.'];
        }

        return ['ok' => true, 'entry' => [
            'id' => $id,
            'kind' => 'github',
            'host' => 'github.com',
            'owner' => $owner,
            'repo' => $repo,
            'path_prefix' => '',
            'require_ref' => !empty($input['require_ref']),
            'allow_branches' => !empty($input['allow_branches']),
            'require_checksum' => !empty($input['require_checksum']),
            'pin_ref' => $pinRef,
            'pin_checksum' => $pinChecksum,
            'note' => $note,
        ]];
    }

    if ($kind === 'url') {
        $host = strtolower(trim((string) ($input['host'] ?? '')));
        if (!aic_valid_host($host)) {
            return ['ok' => false, 'error' => 'Enter a public host name, without a scheme or path.'];
        }
        $prefix = aic_normalize_prefix((string) ($input['path_prefix'] ?? ''));
        if ($prefix === null) {
            return ['ok' => false, 'error' => 'The path prefix must start with / and must not contain ..'];
        }

        return ['ok' => true, 'entry' => [
            'id' => $id,
            'kind' => 'url',
            'host' => $host,
            'owner' => '',
            'repo' => '',
            'path_prefix' => $prefix,
            'require_ref' => false,
            'allow_branches' => false,
            'require_checksum' => array_key_exists('require_checksum', $input) ? !empty($input['require_checksum']) : true,
            'pin_ref' => '',
            'pin_checksum' => $pinChecksum,
            'note' => $note,
        ]];
    }

    return ['ok' => false, 'error' => 'Choose a GitHub source or a URL source.'];
}

function aic_normalize_prefix(string $prefix): ?string
{
    $prefix = trim($prefix);
    if ($prefix === '') {
        $prefix = '/';
    }
    if (!str_starts_with($prefix, '/') || !aic_path_is_safe($prefix) || strlen($prefix) > 200) {
        return null;
    }
    if (!preg_match('#^[A-Za-z0-9._~/%-]+$#', $prefix)) {
        return null;
    }
    if (!str_ends_with($prefix, '/')) {
        $prefix .= '/';
    }

    return $prefix;
}

function aic_plain_text(string $value, int $limit): string
{
    $value = preg_replace('/[\x00-\x1F\x7F]/', '', $value) ?? '';
    $value = trim($value);
    if (strlen($value) > $limit) {
        $value = substr($value, 0, $limit);
    }

    return $value;
}

/**
 * @param array<string, mixed> $parsed
 * @param list<array<string, mixed>> $allowlist
 * @return array{ok: bool, error: string, entry: array<string, mixed>|null}
 */
function aic_allowlist_permits(array $parsed, array $allowlist, string $checksum = ''): array
{
    if (($parsed['ok'] ?? false) !== true) {
        return ['ok' => false, 'error' => (string) ($parsed['error'] ?? 'The source could not be read.'), 'entry' => null];
    }
    $checksum = aic_normalize_checksum($checksum);
    $rawChecksum = $checksum;
    $matchedReason = '';
    foreach ($allowlist as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $result = aic_entry_permits($parsed, $entry, $rawChecksum);
        if ($result['ok'] === true) {
            return ['ok' => true, 'error' => '', 'entry' => $entry];
        }
        if ($result['matched'] === true) {
            $matchedReason = $result['error'];
        }
    }
    if ($matchedReason !== '') {
        return ['ok' => false, 'error' => $matchedReason, 'entry' => null];
    }

    return ['ok' => false, 'error' => 'That source is not on the allowlist. Add it from the AI Connector admin page before installing.', 'entry' => null];
}

/**
 * @param array<string, mixed> $parsed
 * @param array<string, mixed> $entry
 * @return array{ok: bool, matched: bool, error: string}
 */
function aic_entry_permits(array $parsed, array $entry, string $checksum): array
{
    $kind = (string) ($entry['kind'] ?? '');
    if ($kind === 'github' && ($parsed['kind'] ?? '') === 'github') {
        if (strcasecmp((string) $entry['owner'], (string) $parsed['owner']) !== 0) {
            return ['ok' => false, 'matched' => false, 'error' => ''];
        }
        $repo = (string) ($entry['repo'] ?? '');
        if ($repo !== '' && strcasecmp($repo, (string) $parsed['repo']) !== 0) {
            return ['ok' => false, 'matched' => false, 'error' => ''];
        }
        $refType = (string) ($parsed['ref_type'] ?? '');
        if ($refType === 'branch' && empty($entry['allow_branches'])) {
            return ['ok' => false, 'matched' => true, 'error' => 'Branch installs are turned off for this source. Use a release tag or a commit.'];
        }
        if (!empty($entry['require_ref']) && in_array($refType, ['', 'url'], true)) {
            return ['ok' => false, 'matched' => true, 'error' => 'This source requires a release tag or a commit.'];
        }
        $pinRef = (string) ($entry['pin_ref'] ?? '');
        if ($pinRef !== '' && $pinRef !== (string) ($parsed['ref'] ?? '')) {
            return ['ok' => false, 'matched' => true, 'error' => 'This source is pinned to ' . $pinRef . '.'];
        }

        return aic_checksum_rule($entry, $checksum, true);
    }

    if ($kind === 'url' && ($parsed['kind'] ?? '') === 'url') {
        if (strcasecmp((string) $entry['host'], (string) $parsed['host']) !== 0) {
            return ['ok' => false, 'matched' => false, 'error' => ''];
        }
        $prefix = (string) ($entry['path_prefix'] ?? '/');
        $path = (string) ($parsed['path'] ?? '/');
        if (!str_starts_with($path, $prefix)) {
            return ['ok' => false, 'matched' => false, 'error' => ''];
        }

        return aic_checksum_rule($entry, $checksum, true);
    }

    return ['ok' => false, 'matched' => false, 'error' => ''];
}

/**
 * @param array<string, mixed> $entry
 * @return array{ok: bool, matched: bool, error: string}
 */
function aic_checksum_rule(array $entry, string $checksum, bool $matched): array
{
    $pin = aic_normalize_checksum((string) ($entry['pin_checksum'] ?? ''));
    if ($pin !== '') {
        if ($checksum === '' || !hash_equals($pin, $checksum)) {
            return ['ok' => false, 'matched' => $matched, 'error' => 'This source is pinned to a SHA-256 checksum. Send that checksum with the install request.'];
        }
    } elseif (!empty($entry['require_checksum']) && $checksum === '') {
        return ['ok' => false, 'matched' => $matched, 'error' => 'This source requires a SHA-256 checksum.'];
    }

    return ['ok' => true, 'matched' => $matched, 'error' => ''];
}

function aic_scheme_allowed(string $scheme, ?int $port, bool $allowPrivate): bool
{
    if ($scheme === 'https') {
        return $port === null || $port === 443;
    }
    if ($scheme === 'http' && $allowPrivate) {
        return $port === null || ($port > 0 && $port < 65536);
    }

    return false;
}

function aic_redirect_host_allowed(string $originalHost, string $nextHost): bool
{
    $originalHost = strtolower($originalHost);
    $nextHost = strtolower($nextHost);
    if ($originalHost === $nextHost) {
        return true;
    }
    $githubCdn = [
        'github.com',
        'codeload.github.com',
        'objects.githubusercontent.com',
        'release-assets.githubusercontent.com',
        'github-releases.githubusercontent.com',
    ];
    if (in_array($originalHost, ['github.com', 'codeload.github.com'], true) && in_array($nextHost, $githubCdn, true)) {
        return true;
    }

    return false;
}

function aic_zip_entry_safe(string $name): bool
{
    $name = str_replace('\\', '/', $name);
    if ($name === '' || str_contains($name, "\0") || str_contains($name, ':')) {
        return false;
    }
    if (str_starts_with($name, '/')) {
        return false;
    }
    foreach (explode('/', $name) as $part) {
        if ($part === '..') {
            return false;
        }
    }

    return true;
}

/**
 * @param list<string> $names
 * @return array{ok: bool, error: string, prefix: string, files: list<string>}
 */
function aic_zip_plan(array $names): array
{
    $files = [];
    foreach ($names as $name) {
        if (!is_string($name) || !aic_zip_entry_safe($name)) {
            return ['ok' => false, 'error' => 'The archive contains an unsafe path.', 'prefix' => '', 'files' => []];
        }
        if (str_ends_with($name, '/')) {
            continue;
        }
        $files[] = $name;
    }
    if ($files === []) {
        return ['ok' => false, 'error' => 'The archive is empty.', 'prefix' => '', 'files' => []];
    }
    if (count($files) > AIC_MAX_ZIP_FILES) {
        return ['ok' => false, 'error' => 'The archive has too many files.', 'prefix' => '', 'files' => []];
    }
    $prefix = '';
    $first = $files[0];
    $slash = strpos($first, '/');
    if ($slash !== false && !in_array('plugin.php', $files, true)) {
        $candidate = substr($first, 0, $slash + 1);
        $allShare = true;
        foreach ($files as $file) {
            if (!str_starts_with($file, $candidate)) {
                $allShare = false;
                break;
            }
        }
        if ($allShare) {
            $prefix = $candidate;
        }
    }
    $plugin = $prefix . 'plugin.php';
    if (!in_array($plugin, $files, true)) {
        return ['ok' => false, 'error' => 'The archive must contain plugin.php at the plugin root.', 'prefix' => $prefix, 'files' => []];
    }

    return ['ok' => true, 'error' => '', 'prefix' => $prefix, 'files' => $files];
}

function aic_path_is_inside(string $root, string $path): bool
{
    $root = rtrim($root, '/');
    $path = rtrim($path, '/');

    return $path === $root || str_starts_with($path, $root . '/');
}
