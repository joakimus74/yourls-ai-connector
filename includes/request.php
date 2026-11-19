<?php

declare(strict_types=1);

if (!defined('YOURLS_ABSPATH') && !defined('AIC_TESTING')) {
    http_response_code(403);
    exit;
}

function aic_request_string(string $key, int $limit = 2000): string
{
    if (!isset($_REQUEST[$key]) || is_array($_REQUEST[$key])) {
        return '';
    }
    $value = trim((string) $_REQUEST[$key]);
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? '';
    if (strlen($value) > $limit) {
        $value = substr($value, 0, $limit);
    }

    return $value;
}

function aic_request_bool(string $key): bool
{
    return in_array(strtolower(aic_request_string($key, 20)), ['1', 'true', 'yes', 'on'], true);
}

/**
 * @param list<string> $keys
 * @return array<string, string>
 */
function aic_request_params(array $keys): array
{
    $params = [];
    foreach ($keys as $key) {
        if ($key === 'activate' || $key === 'upgrade') {
            $params[$key] = aic_request_bool($key) ? '1' : '0';
            continue;
        }
        $params[$key] = aic_request_string($key, $key === 'source' ? 500 : 2000);
    }

    return $params;
}
