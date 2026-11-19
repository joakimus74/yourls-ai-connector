<?php

declare(strict_types=1);

if (!defined('YOURLS_ABSPATH') && !defined('AIC_TESTING')) {
    http_response_code(403);
    exit;
}

/**
 * @return list<string>
 */
function aic_resolve_host(string $host): array
{
    $ips = [];
    if (function_exists('dns_get_record')) {
        $records = @dns_get_record($host, DNS_A + DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (!empty($record['ip'])) {
                    $ips[] = (string) $record['ip'];
                }
                if (!empty($record['ipv6'])) {
                    $ips[] = (string) $record['ipv6'];
                }
            }
        }
    }
    if ($ips === []) {
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }
    }

    return array_values(array_unique($ips));
}

/**
 * Download a URL that has already been allowlisted. Follows a few redirects
 * and pins curl to the resolved address so DNS rebinding cannot swap it.
 *
 * @return array{ok: bool, error: string, path: string}
 */
function aic_download_to_temp(string $url, bool $allowPrivate): array
{
    $current = $url;
    $originalHost = strtolower((string) parse_url($url, PHP_URL_HOST));
    $tmpBase = aic_tmp_dir();
    $tmp = tempnam($tmpBase !== null ? $tmpBase : sys_get_temp_dir(), 'aic');
    if ($tmp === false) {
        return ['ok' => false, 'error' => 'Could not create a temporary file.', 'path' => ''];
    }

    for ($hop = 0; $hop < 4; $hop++) {
        $parts = parse_url($current);
        if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])) {
            @unlink($tmp);

            return ['ok' => false, 'error' => 'The download URL is not valid.', 'path' => ''];
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        if (!aic_valid_host($host) || !aic_scheme_allowed($scheme, $port, $allowPrivate)) {
            @unlink($tmp);

            return ['ok' => false, 'error' => 'The download URL is not allowed.', 'path' => ''];
        }
        if ($hop > 0 && !aic_redirect_host_allowed($originalHost, $host)) {
            @unlink($tmp);

            return ['ok' => false, 'error' => 'The download redirected to a host that is not allowed.', 'path' => ''];
        }
        $ips = aic_resolve_host($host);
        if (!aic_ips_allowed($ips, $allowPrivate)) {
            @unlink($tmp);

            return ['ok' => false, 'error' => 'The host does not resolve to an allowed address.', 'path' => ''];
        }

        $result = function_exists('curl_init')
            ? aic_curl_once($current, $tmp, $host, $scheme, $port, $ips[0], $allowPrivate)
            : aic_fopen_once($current, $tmp, $allowPrivate);
        if (!$result['ok']) {
            @unlink($tmp);

            return ['ok' => false, 'error' => $result['error'], 'path' => ''];
        }
        if ($result['redirect'] === '') {
            $header = (string) @file_get_contents($tmp, false, null, 0, 4);
            if (!str_starts_with($header, "PK\x03\x04") && !str_starts_with($header, "PK\x05\x06")) {
                @unlink($tmp);

                return ['ok' => false, 'error' => 'The download is not a zip archive.', 'path' => ''];
            }

            return ['ok' => true, 'error' => '', 'path' => $tmp];
        }
        $current = aic_resolve_redirect($current, $result['redirect']);
        if ($current === null) {
            @unlink($tmp);

            return ['ok' => false, 'error' => 'The download redirected to an invalid URL.', 'path' => ''];
        }
    }

    @unlink($tmp);

    return ['ok' => false, 'error' => 'The download redirected too many times.', 'path' => ''];
}

/**
 * @return array{ok: bool, error: string, redirect: string}
 */
function aic_curl_once(string $url, string $tmp, string $host, string $scheme, ?int $port, string $ip, bool $allowHttp): array
{
    $handle = fopen($tmp, 'wb');
    if ($handle === false) {
        return ['ok' => false, 'error' => 'Could not write the download.', 'redirect' => ''];
    }
    $written = 0;
    $location = '';
    $ch = curl_init($url);
    if ($ch === false) {
        fclose($handle);

        return ['ok' => false, 'error' => 'Could not start a download.', 'redirect' => ''];
    }
    $resolvePort = $port ?? ($scheme === 'https' ? 443 : 80);
    $pinned = str_contains($ip, ':') ? "[{$ip}]" : $ip;
    $options = [
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_USERAGENT => 'YOURLS-AI-Connector/' . AIC_VERSION,
        CURLOPT_RESOLVE => ["{$host}:{$resolvePort}:{$pinned}"],
        CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$location): int {
            if (stripos($header, 'Location:') === 0) {
                $location = trim(substr($header, 9));
            }

            return strlen($header);
        },
        CURLOPT_WRITEFUNCTION => static function ($curl, string $data) use ($handle, &$written): int {
            $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($code >= 300 && $code < 400) {
                return strlen($data);
            }
            $length = strlen($data);
            if ($written + $length > AIC_MAX_DOWNLOAD_BYTES) {
                return 0;
            }
            $written += $length;
            fwrite($handle, $data);

            return $length;
        },
    ];
    curl_setopt_array($ch, $options);
    if (defined('CURLOPT_PROTOCOLS_STR')) {
        $protocols = $allowHttp ? 'http,https' : 'https';
        curl_setopt($ch, CURLOPT_PROTOCOLS_STR, $protocols);
        curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS_STR, $protocols);
    } elseif (defined('CURLOPT_PROTOCOLS')) {
        $mask = CURLPROTO_HTTPS | ($allowHttp ? CURLPROTO_HTTP : 0);
        curl_setopt($ch, CURLOPT_PROTOCOLS, $mask);
        curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, $mask);
    }
    $ok = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    fclose($handle);

    if ($ok === false) {
        return ['ok' => false, 'error' => $written >= AIC_MAX_DOWNLOAD_BYTES ? 'The download is larger than 8 MB.' : 'The download failed.', 'redirect' => ''];
    }
    if ($status >= 300 && $status < 400) {
        return ['ok' => true, 'error' => '', 'redirect' => $location];
    }
    if ($status !== 200) {
        return ['ok' => false, 'error' => 'The download returned HTTP ' . $status . '.', 'redirect' => ''];
    }
    if ($error !== '') {
        return ['ok' => false, 'error' => 'The download failed.', 'redirect' => ''];
    }

    return ['ok' => true, 'error' => '', 'redirect' => ''];
}

/**
 * @return array{ok: bool, error: string, redirect: string}
 */
function aic_fopen_once(string $url, string $tmp, bool $allowHttp): array
{
    if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
        return ['ok' => false, 'error' => 'This server has neither the curl extension nor allow_url_fopen, so it cannot download plugins.', 'redirect' => ''];
    }
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    if ($scheme === 'http' && !$allowHttp) {
        return ['ok' => false, 'error' => 'Only https downloads are allowed.', 'redirect' => ''];
    }
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 30,
            'follow_location' => 0,
            'max_redirects' => 0,
            'header' => "User-Agent: YOURLS-AI-Connector/" . AIC_VERSION . "\r\n",
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);
    $remote = @fopen($url, 'rb', false, $context);
    if ($remote === false) {
        return ['ok' => false, 'error' => 'The download failed.', 'redirect' => ''];
    }
    $status = 0;
    $location = '';
    if (isset($http_response_header) && is_array($http_response_header)) {
        foreach ($http_response_header as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $header, $match)) {
                $status = (int) $match[1];
            }
            if (stripos($header, 'Location:') === 0) {
                $location = trim(substr($header, 9));
            }
        }
    }
    $out = fopen($tmp, 'wb');
    if ($out === false) {
        fclose($remote);

        return ['ok' => false, 'error' => 'Could not write the download.', 'redirect' => ''];
    }
    $written = 0;
    while (!feof($remote)) {
        $chunk = fread($remote, 65536);
        if ($chunk === false) {
            break;
        }
        $written += strlen($chunk);
        if ($written > AIC_MAX_DOWNLOAD_BYTES) {
            fclose($remote);
            fclose($out);

            return ['ok' => false, 'error' => 'The download is larger than 8 MB.', 'redirect' => ''];
        }
        fwrite($out, $chunk);
    }
    fclose($remote);
    fclose($out);
    if ($status >= 300 && $status < 400) {
        return ['ok' => true, 'error' => '', 'redirect' => $location];
    }
    if ($status !== 0 && $status !== 200) {
        return ['ok' => false, 'error' => 'The download returned HTTP ' . $status . '.', 'redirect' => ''];
    }

    return ['ok' => true, 'error' => '', 'redirect' => ''];
}

function aic_resolve_redirect(string $current, string $location): ?string
{
    $location = trim($location);
    if ($location === '' || preg_match('/[\x00-\x20]/', $location)) {
        return null;
    }
    if (str_starts_with($location, 'https://') || str_starts_with($location, 'http://')) {
        return $location;
    }
    $parts = parse_url($current);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return null;
    }
    $port = isset($parts['port']) ? ':' . $parts['port'] : '';
    $origin = $parts['scheme'] . '://' . $parts['host'] . $port;
    if (str_starts_with($location, '/')) {
        return $origin . $location;
    }

    return null;
}
