<?php

declare(strict_types=1);

if (!defined('YOURLS_ABSPATH') && !defined('AIC_TESTING')) {
    http_response_code(403);
    exit;
}

function aic_api_update($return)
{
    if (is_array($return)) {
        return $return;
    }
    try {
        return aic_handle_update();
    } catch (Throwable $e) {
        aic_debug('update', $e);

        return aic_error(500, 'The update action failed.');
    }
}

function aic_api_delete($return)
{
    if (is_array($return)) {
        return $return;
    }
    try {
        return aic_handle_delete();
    } catch (Throwable $e) {
        aic_debug('delete', $e);

        return aic_error(500, 'The delete action failed.');
    }
}

function aic_api_list($return)
{
    if (is_array($return)) {
        return $return;
    }
    try {
        return aic_handle_list();
    } catch (Throwable $e) {
        aic_debug('list', $e);

        return aic_error(500, 'The list action failed.');
    }
}

function aic_handle_update(): array
{
    $keyword = aic_keyword_param('keyword');
    if ($keyword === null) {
        return aic_error(400, 'A keyword is required.');
    }
    $url = aic_http_url(aic_request_string('url', 4096));
    if ($url === null) {
        return aic_error(400, 'A valid http or https URL is required.');
    }
    if (!function_exists('yourls_get_keyword_longurl') || yourls_get_keyword_longurl($keyword) === false) {
        return aic_error(404, 'That short keyword was not found.');
    }
    $titleInput = aic_request_string('title', 500);
    $title = $titleInput !== '' ? $titleInput : (string) yourls_get_keyword_title($keyword);
    $newKeyword = aic_request_string('newkeyword', 200);
    $newKeyword = $newKeyword !== '' ? yourls_sanitize_keyword($newKeyword) : $keyword;
    if ($newKeyword === '') {
        return aic_error(400, 'The new keyword is not valid.');
    }

    $result = yourls_edit_link(yourls_sanitize_url($url), $keyword, $newKeyword, yourls_sanitize_title($title));
    $currentUrl = (string) yourls_get_keyword_longurl($newKeyword);
    $currentTitle = (string) yourls_get_keyword_title($newKeyword);
    $savedUrl = (string) yourls_sanitize_url($url);
    $savedTitle = (string) yourls_sanitize_title($title);
    if (($result['status'] ?? '') !== 'success' && !($currentUrl === $savedUrl && $currentTitle === $savedTitle)) {
        $message = isset($result['message']) ? (string) $result['message'] : 'The link could not be updated.';

        return aic_error(400, $message);
    }

    return [
        'statusCode' => 200,
        'message' => 'success',
        'simple' => yourls_link($newKeyword),
        'link' => aic_link_payload($newKeyword, $savedUrl, $savedTitle),
    ];
}

function aic_handle_delete(): array
{
    $keyword = aic_keyword_param('keyword');
    if ($keyword === null) {
        $keyword = aic_keyword_param('shorturl');
    }
    if ($keyword === null) {
        return aic_error(400, 'A keyword is required.');
    }
    if (yourls_get_keyword_longurl($keyword) === false) {
        return aic_error(404, 'That short keyword was not found.');
    }
    $deleted = yourls_delete_link_by_keyword($keyword);
    if (!$deleted) {
        return aic_error(500, 'The link could not be deleted.');
    }
    if (defined('YOURLS_DB_TABLE_LOG') && preg_match('/^[A-Za-z0-9_]+$/', YOURLS_DB_TABLE_LOG)) {
        try {
            yourls_get_db()->fetchAffected(
                'DELETE FROM `' . YOURLS_DB_TABLE_LOG . '` WHERE `shorturl` = :keyword',
                ['keyword' => $keyword]
            );
        } catch (Throwable $e) {
            aic_debug('delete-log', $e);
        }
    }

    return [
        'statusCode' => 200,
        'message' => 'success',
        'simple' => 'Deleted ' . $keyword,
        'deleted' => ['keyword' => $keyword],
    ];
}

function aic_handle_list(): array
{
    $table = defined('YOURLS_DB_TABLE_URL') ? YOURLS_DB_TABLE_URL : '';
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        return aic_error(500, 'The link table is not available.');
    }
    $search = aic_plain_text(aic_request_string('search', 200), 200);
    $limit = (int) aic_request_string('limit', 4);
    if ($limit < 1) {
        $limit = 20;
    }
    $limit = min($limit, 100);
    $offset = max(0, min(10000, (int) aic_request_string('offset', 6)));
    $orders = [
        'newest' => '`timestamp` DESC',
        'oldest' => '`timestamp` ASC',
        'clicks' => '`clicks` DESC',
        'keyword' => '`keyword` ASC',
    ];
    $sort = aic_request_string('sort', 20);
    $order = $orders[$sort] ?? $orders['newest'];
    $where = '';
    $binds = [];
    if ($search !== '') {
        $where = ' WHERE `keyword` LIKE :q OR `url` LIKE :q OR `title` LIKE :q';
        $binds['q'] = '%' . addcslashes($search, '%_\\') . '%';
    }
    $ydb = yourls_get_db();
    $total = (int) $ydb->fetchValue('SELECT COUNT(*) FROM `' . $table . '`' . $where, $binds);
    $rows = $ydb->fetchObjects(
        'SELECT `keyword`, `url`, `title`, `timestamp`, `clicks` FROM `' . $table . '`' . $where
        . ' ORDER BY ' . $order . ' LIMIT ' . $limit . ' OFFSET ' . $offset,
        $binds
    );
    $links = [];
    foreach ((array) $rows as $row) {
        $links[] = aic_link_payload(
            (string) $row->keyword,
            (string) $row->url,
            (string) $row->title,
            (int) $row->clicks,
            (string) $row->timestamp
        );
    }

    return [
        'statusCode' => 200,
        'message' => 'success',
        'simple' => $total . ' links',
        'list' => [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'sort' => isset($orders[$sort]) ? $sort : 'newest',
            'search' => $search,
            'links' => $links,
        ],
    ];
}

function aic_keyword_param(string $key): ?string
{
    $raw = aic_request_string($key, 200);
    if ($raw === '') {
        return null;
    }
    if (str_contains($raw, '/')) {
        $raw = basename(parse_url($raw, PHP_URL_PATH) ?: $raw);
    }
    $keyword = yourls_sanitize_keyword($raw);
    if ($keyword === '') {
        return null;
    }

    return $keyword;
}

function aic_http_url(string $url): ?string
{
    if ($url === '' || !function_exists('yourls_sanitize_url')) {
        return null;
    }
    $clean = yourls_sanitize_url($url);
    if (!is_string($clean) || $clean === '') {
        return null;
    }
    $scheme = strtolower((string) parse_url($clean, PHP_URL_SCHEME));
    if (!in_array($scheme, ['http', 'https'], true)) {
        return null;
    }

    return $clean;
}

/**
 * @return array<string, mixed>
 */
function aic_link_payload(string $keyword, string $url, string $title, int $clicks = -1, string $timestamp = ''): array
{
    $payload = [
        'keyword' => $keyword,
        'url' => $url,
        'title' => $title,
        'shorturl' => function_exists('yourls_link') ? yourls_link($keyword) : $keyword,
    ];
    if ($clicks >= 0) {
        $payload['clicks'] = $clicks;
    }
    if ($timestamp !== '') {
        $payload['timestamp'] = $timestamp;
    }

    return $payload;
}

function aic_debug(string $action, Throwable $e): void
{
    if (function_exists('yourls_debug_log')) {
        yourls_debug_log('ai-connector ' . $action . ': ' . $e->getMessage());
    }
}
