<?php

declare(strict_types=1);

if (!defined('YOURLS_ABSPATH') && !defined('AIC_TESTING')) {
    http_response_code(403);
    exit;
}

function aic_api_qr($return)
{
    if (is_array($return)) {
        return $return;
    }
    try {
        return aic_handle_qr();
    } catch (Throwable $e) {
        aic_debug('qr', $e);

        return aic_error(500, 'The QR action failed.');
    }
}

/**
 * Styles registered by this plugin and by future companion plugins.
 *
 * @return array<string, array<string, string>>
 */
function aic_qr_styles(): array
{
    $styles = [
        'default' => [
            'label' => 'Default',
            'description' => 'Black modules on a white field. SVG always; PNG when GD is installed.',
            'source' => 'ai-connector',
        ],
    ];
    if (function_exists('yourls_apply_filter')) {
        $filtered = yourls_apply_filter('ai_connector_qr_styles', $styles);
        if (is_array($filtered)) {
            $styles = [];
            foreach ($filtered as $name => $style) {
                $safe = strtolower((string) $name);
                if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,40}$/', $safe) || !is_array($style)) {
                    continue;
                }
                $styles[$safe] = [
                    'label' => aic_plain_text((string) ($style['label'] ?? $safe), 80),
                    'description' => aic_plain_text((string) ($style['description'] ?? ''), 240),
                    'source' => aic_plain_text((string) ($style['source'] ?? 'extension'), 80),
                ];
            }
        }
    }

    return $styles;
}

function aic_handle_qr(): array
{
    $keyword = aic_keyword_param('keyword');
    if ($keyword === null) {
        $keyword = aic_keyword_param('shorturl');
    }
    if ($keyword === null || yourls_get_keyword_longurl($keyword) === false) {
        return aic_error(404, 'That short keyword was not found.');
    }
    // `format` is reserved by YOURLS for json/xml/simple, so the image type is `image`.
    $format = strtolower(aic_request_string('image', 10));
    if ($format === '') {
        $format = 'svg';
    }
    if (!in_array($format, ['svg', 'png'], true)) {
        return aic_error(400, 'Format must be svg or png.');
    }
    $style = strtolower(aic_request_string('style', 40));
    if ($style !== '' && !preg_match('/^[a-z0-9][a-z0-9_-]{0,40}$/', $style)) {
        return aic_error(400, 'The style name is not valid.');
    }
    $scale = (int) aic_request_string('scale', 2);
    if ($scale < 1) {
        $scale = 6;
    }
    $scale = min($scale, 12);
    $margin = (int) aic_request_string('margin', 2);
    if ($margin < 2) {
        $margin = 4;
    }
    $margin = min($margin, 8);
    $ecc = strtoupper(aic_request_string('ecc', 1));
    if (!in_array($ecc, ['L', 'M', 'Q', 'H'], true)) {
        $ecc = 'M';
    }

    $shorturl = yourls_link($keyword);
    $context = [
        'style' => $style,
        'format' => $format,
        'scale' => $scale,
        'margin' => $margin,
        'ecc' => $ecc,
        'keyword' => $keyword,
        'shorturl' => $shorturl,
        'longurl' => (string) yourls_get_keyword_longurl($keyword),
        'payload' => $shorturl,
    ];
    $rendered = yourls_apply_filter('ai_connector_qr_render', null, $context);
    if (!is_array($rendered) || !isset($rendered['body'], $rendered['mime'])) {
        if ($style !== '' && $style !== 'default') {
            return aic_error(400, 'Unknown QR style. Installed styles: ' . implode(', ', array_keys(aic_qr_styles())) . '.');
        }
        $rendered = aic_render_default_qr($shorturl, $format, $scale, $margin, $ecc, $keyword);
        if (isset($rendered['error'])) {
            return aic_error(400, (string) $rendered['error']);
        }
    }
    $body = (string) $rendered['body'];
    $mime = (string) $rendered['mime'];
    if ($body === '' || !in_array($mime, ['image/svg+xml', 'image/png'], true)) {
        return aic_error(500, 'The QR style did not return an image.');
    }
    $filename = isset($rendered['filename']) ? (string) $rendered['filename'] : ($keyword . ($mime === 'image/png' ? '.png' : '.svg'));

    return [
        'statusCode' => 200,
        'message' => 'success',
        'simple' => 'QR code for ' . $keyword,
        'qr' => [
            'keyword' => $keyword,
            'shorturl' => $shorturl,
            'style' => isset($rendered['style']) ? (string) $rendered['style'] : ($style !== '' ? $style : 'default'),
            'format' => $mime === 'image/png' ? 'png' : 'svg',
            'mime' => $mime,
            'filename' => aic_plain_text($filename, 80),
            'encoding' => 'base64',
            'data' => base64_encode($body),
        ],
    ];
}

/**
 * Built-in renderer. Companion plugins replace this by returning a body
 * from the ai_connector_qr_render filter.
 *
 * @return array<string, string>
 */
function aic_render_default_qr(string $payload, string $format, int $scale, int $margin, string $ecc, string $filename = 'qr'): array
{
    if ($format === 'png' && !extension_loaded('gd')) {
        return ['error' => 'PNG needs the PHP GD extension. Ask for SVG instead.'];
    }
    $autoload = defined('AIC_PLUGIN_DIR') ? AIC_PLUGIN_DIR . '/vendor/autoload.php' : dirname(__DIR__) . '/vendor/autoload.php';
    if (!class_exists('chillerlan\\QRCode\\QRCode') && is_file($autoload)) {
        require_once $autoload;
    }
    if (!class_exists('chillerlan\\QRCode\\QRCode')) {
        return ['error' => 'The QR library is missing from the plugin vendor directory.'];
    }

    $levels = [
        'L' => chillerlan\QRCode\Common\EccLevel::L,
        'M' => chillerlan\QRCode\Common\EccLevel::M,
        'Q' => chillerlan\QRCode\Common\EccLevel::Q,
        'H' => chillerlan\QRCode\Common\EccLevel::H,
    ];
    $options = new chillerlan\QRCode\QROptions([
        'outputType' => $format === 'png'
            ? chillerlan\QRCode\Output\QROutputInterface::GDIMAGE_PNG
            : chillerlan\QRCode\Output\QROutputInterface::MARKUP_SVG,
        'outputBase64' => false,
        'eccLevel' => $levels[$ecc] ?? $levels['M'],
        'scale' => $scale,
        'addQuietzone' => true,
        'quietzoneSize' => $margin,
    ]);
    $body = (new chillerlan\QRCode\QRCode($options))->render($payload);
    if (!is_string($body) || $body === '') {
        return ['error' => 'The QR code could not be rendered.'];
    }
    $safe = aic_sanitize_folder($filename) ?? 'qr';

    return [
        'mime' => $format === 'png' ? 'image/png' : 'image/svg+xml',
        'body' => $body,
        'filename' => $safe . '.' . $format,
    ];
}
