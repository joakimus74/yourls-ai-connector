<?php

declare(strict_types=1);

define('AIC_TESTING', true);

$root = dirname(__DIR__);
require $root . '/includes/security.php';
require $root . '/includes/request.php';
require $root . '/includes/zip.php';
require $root . '/includes/qr.php';
require $root . '/includes/admin.php';

foreach ([
    'security.php', 'request.php', 'store.php', 'download.php', 'zip.php',
    'links.php', 'qr.php', 'plugins.php', 'capabilities.php', 'admin.php', 'plugin.php',
] as $file) {
    $path = $root . '/' . (str_contains($file, '/') ? $file : (str_ends_with($file, 'plugin.php') ? '' : 'includes/') . $file);
    if ($file === 'plugin.php') {
        $path = $root . '/plugin.php';
    }
    $lint = shell_exec('php -l ' . escapeshellarg($path) . ' 2>&1');
    check(is_string($lint) && str_contains($lint, 'No syntax errors'), 'syntax ' . $file . ' ' . trim((string) $lint));
}

foreach (aic_color_pairs() as [$foreground, $background, $minimum, $label]) {
    $ratio = aic_contrast_ratio($foreground, $background);
    check($ratio + 0.01 >= $minimum, sprintf('%s contrast %.2f >= %.1f', $label, $ratio, $minimum));
}
check(str_contains(aic_admin_css(), ':focus-visible'), 'admin CSS has a visible focus style');
check(str_contains(aic_admin_css(), 'outline:3px solid'), 'focus style is at least 3px');
check(str_contains(aic_admin_css(), 'min-height:44px'), 'controls meet a 44px target size');

$paramsA = ['source' => 'YOURLS/demo', 'ref' => '1.2.3', 'confirm_token' => 'ignore-me', 'activate' => '1'];
$paramsB = ['activate' => '1', 'ref' => '1.2.3', 'source' => 'YOURLS/demo', 'signature' => 'secret'];
check(aic_canonical_params($paramsA) === aic_canonical_params($paramsB), 'canonical params ignore order and secrets');
check(!str_contains(aic_canonical_params($paramsA), 'ignore-me'), 'confirmation token is not part of the bound params');

$state = ['mode' => 'token', 'phrase_hash' => '', 'pending' => []];
$challenge = aic_confirmation_prepare($state, 'plugin-install', ['source' => 'YOURLS/demo', 'ref' => '1.2.3'], 1_700_000_000, static fn (): string => '0123456789abcdef0123456789abcdef');
check($challenge['decision'] === 'challenge', 'token mode challenges the first request');
check($challenge['token'] === '0123456789abcdef0123456789abcdef', 'token is returned once');
check(!str_contains(json_encode($challenge['state']), $challenge['token']), 'stored state keeps only the token hash');
$allow = aic_confirmation_prepare($challenge['state'], 'plugin-install', ['source' => 'YOURLS/demo', 'ref' => '1.2.3', 'confirm_token' => $challenge['token']], 1_700_000_100);
check($allow['decision'] === 'allow', 'matching token allows the same request');
check($allow['state']['pending'] === [], 'token is single use');
$replay = aic_confirmation_prepare($allow['state'], 'plugin-install', ['source' => 'YOURLS/demo', 'ref' => '1.2.3', 'confirm_token' => $challenge['token']], 1_700_000_120);
check($replay['decision'] === 'deny', 'replaying a token is denied');
$again = aic_confirmation_prepare($state, 'plugin-install', ['source' => 'YOURLS/demo', 'ref' => '1.2.3'], 1_700_000_000, static fn (): string => '0123456789abcdef0123456789abcdef');
$wrong = aic_confirmation_prepare($again['state'], 'plugin-uninstall', ['plugin' => 'demo', 'confirm_token' => $again['token']], 1_700_000_100);
check($wrong['decision'] === 'deny', 'a token cannot be used for a different action');
$expired = aic_confirmation_prepare($again['state'], 'plugin-install', ['source' => 'YOURLS/demo', 'ref' => '1.2.3', 'confirm_token' => $again['token']], 1_700_000_000 + AIC_CONFIRMATION_TTL + 5);
check($expired['decision'] === 'deny', 'expired tokens are denied');

$hash = password_hash('correct horse', PASSWORD_DEFAULT);
$phraseOk = aic_confirmation_prepare(['mode' => 'phrase', 'phrase_hash' => $hash, 'pending' => []], 'plugin-activate', ['plugin' => 'demo', 'confirm_phrase' => 'correct horse'], 10);
$phraseBad = aic_confirmation_prepare(['mode' => 'phrase', 'phrase_hash' => $hash, 'pending' => []], 'plugin-activate', ['plugin' => 'demo', 'confirm_phrase' => 'nope'], 10);
$phraseMissing = aic_confirmation_prepare(['mode' => 'phrase', 'phrase_hash' => '', 'pending' => []], 'plugin-activate', ['plugin' => 'demo', 'confirm_phrase' => 'correct horse'], 10);
check($phraseOk['decision'] === 'allow', 'phrase mode accepts the phrase');
check($phraseBad['decision'] === 'deny', 'phrase mode rejects a wrong phrase');
check($phraseMissing['decision'] === 'deny' && !str_contains($phraseMissing['error'], 'correct horse'), 'missing phrase setup does not echo a phrase');
$off = aic_confirmation_prepare(['mode' => 'off', 'phrase_hash' => '', 'pending' => []], 'plugin-uninstall', ['plugin' => 'demo'], 10);
check($off['decision'] === 'allow', 'off mode does not ask for confirmation');

$log = aic_audit_append([['action' => 'old']], ['action' => 'new'], 1);
check(count($log) === 1 && $log[0]['action'] === 'new', 'audit log keeps the newest entries up to the limit');

check(aic_ip_allowed('8.8.8.8', false), 'public IPv4 is allowed');
check(!aic_ip_allowed('10.1.2.3', false), 'private IPv4 is blocked by default');
check(aic_ip_allowed('10.1.2.3', true), 'private IPv4 is allowed only for the test switch');
check(!aic_ip_allowed('127.0.0.1', true), 'loopback stays blocked when private networks are allowed');
check(!aic_ip_allowed('169.254.169.254', true), 'link-local metadata stays blocked');
check(!aic_ip_allowed('192.168.1.9', false), 'RFC1918 is blocked by default');
check(aic_ips_allowed(['8.8.8.8', '1.1.1.1'], false), 'every resolved address must be allowed');
check(!aic_ips_allowed(['8.8.8.8', '10.0.0.1'], false), 'one private address rejects the whole set');
check(!aic_valid_host('localhost') && !aic_valid_host('169.254.169.254') && !aic_valid_host('metadata.google.internal'), 'local and metadata hosts are rejected');
check(aic_valid_host('github.com') && aic_valid_host('fixture'), 'normal host names are accepted');
check(!aic_scheme_allowed('http', 80, false) && aic_scheme_allowed('https', null, false), 'public installs are https only');
check(aic_scheme_allowed('http', 8080, true), 'the test switch can use http on a chosen port');
check(aic_redirect_host_allowed('github.com', 'codeload.github.com'), 'GitHub may redirect to codeload');
check(!aic_redirect_host_allowed('github.com', 'evil.example'), 'GitHub may not redirect to another host');

$tag = aic_parse_install_source('YOURLS/random-keywords', '1.2.3');
check(($tag['ok'] ?? false) === true && ($tag['ref_type'] ?? '') === 'tag', 'owner/repo plus a tag is a pinned GitHub source');
check(($tag['download_url'] ?? '') === 'https://codeload.github.com/YOURLS/random-keywords/zip/refs/tags/1.2.3', 'tag downloads use the canonical codeload URL');
$commit = aic_parse_install_source('https://github.com/YOURLS/random-keywords', '0123456789abcdef0123456789abcdef01234567');
check(($commit['ref_type'] ?? '') === 'commit', 'a 40-character ref is a commit');
$branch = aic_parse_install_source('YOURLS/random-keywords', 'main');
check(($branch['ref_type'] ?? '') === 'branch', 'main is classified as a branch');
$heads = aic_parse_install_source('https://github.com/YOURLS/random-keywords/archive/refs/heads/main.zip');
check(($heads['ref_type'] ?? '') === 'branch', 'archive/refs/heads is a branch');
$asset = aic_parse_install_source('https://github.com/YOURLS/random-keywords/releases/download/1.2.3/plugin.zip');
check(($asset['ok'] ?? false) === true && ($asset['ref_type'] ?? '') === 'asset', 'a release asset zip is accepted');
$userInfo = aic_parse_install_source('https://user:pass@github.com/YOURLS/random-keywords/archive/refs/tags/1.2.3.zip');
check(($userInfo['ok'] ?? false) === false, 'embedded credentials are rejected');
$traversal = aic_parse_install_source('https://downloads.example.com/zips/../../secret.zip');
check(($traversal['ok'] ?? false) === false, 'URL paths cannot climb with ..');

$githubEntry = aic_normalize_allowlist_entry([
    'kind' => 'github',
    'owner' => 'YOURLS',
    'repo' => '',
    'require_ref' => true,
    'allow_branches' => false,
    'require_checksum' => false,
]);
check(($githubEntry['ok'] ?? false) === true, 'a GitHub allowlist entry normalizes');
$entry = $githubEntry['entry'];
$allowed = aic_allowlist_permits($tag, [$entry]);
$blockedBranch = aic_allowlist_permits($branch, [$entry]);
$other = aic_allowlist_permits(aic_parse_install_source('someone/else', '1.0.0'), [$entry]);
check($allowed['ok'] === true, 'an allowlisted organization can install a tag');
check($blockedBranch['ok'] === false && str_contains($blockedBranch['error'], 'Branch'), 'branches are refused until the entry allows them');
check($other['ok'] === false && str_contains($other['error'], 'allowlist'), 'other accounts are refused');

$pinned = aic_normalize_allowlist_entry([
    'kind' => 'url',
    'host' => 'downloads.example.com',
    'path_prefix' => '/zips',
    'require_checksum' => true,
    'pin_checksum' => str_repeat('ab', 32),
]);
check(($pinned['entry']['path_prefix'] ?? '') === '/zips/', 'URL prefixes gain a trailing slash');
$urlHit = aic_parse_install_source('https://downloads.example.com/zips/demo.zip');
$urlMiss = aic_parse_install_source('https://downloads.example.com/zips-other/demo.zip');
check(aic_allowlist_permits($urlHit, [$pinned['entry']], str_repeat('ab', 32))['ok'] === true, 'a prefixed URL with the pinned checksum is allowed');
check(aic_allowlist_permits($urlHit, [$pinned['entry']])['ok'] === false, 'a pinned checksum is required before download');
check(aic_allowlist_permits($urlMiss, [$pinned['entry']], str_repeat('ab', 32))['ok'] === false, 'a nearby path is not the same prefix');
check(aic_sanitize_folder('AI_Connector') === null, 'the connector folder cannot be reused');
check(aic_sanitize_folder('My Plugin') === 'my-plugin', 'folder names are normalized');

$tmp = sys_get_temp_dir() . '/aic-test-' . bin2hex(random_bytes(4));
mkdir($tmp);
$good = $tmp . '/good.zip';
$zip = new ZipArchive();
$zip->open($good, ZipArchive::CREATE);
$zip->addFromString('demo-plugin-1.0.0/plugin.php', "<?php\n/*\nPlugin Name: Demo Fixture\nDescription: Harmless.\nVersion: 0.0.1\n*/\n");
$zip->addFromString('demo-plugin-1.0.0/readme.txt', "hello\n");
$zip->close();
$dest = $tmp . '/extracted';
mkdir($dest);
$extracted = aic_extract_zip_to($good, $dest);
check($extracted['ok'] === true && is_file($dest . '/plugin.php'), 'a single wrapper directory is stripped');
check(is_file($dest . '/readme.txt') && !is_dir($dest . '/demo-plugin-1.0.0'), 'plugin files land at the destination root');

$evil = $tmp . '/evil.zip';
$zip = new ZipArchive();
$zip->open($evil, ZipArchive::CREATE);
$zip->addFromString('../evil.php', '<?php echo "no";');
$zip->addFromString('plugin.php', "<?php\n/*\nPlugin Name: Bad\n*/\n");
$zip->close();
$evilDest = $tmp . '/evil-dest';
mkdir($evilDest);
$rejected = aic_extract_zip_to($evil, $evilDest);
check($rejected['ok'] === false, 'zip slip entries are rejected');
check(!is_file(dirname($evilDest) . '/evil.php') && !is_file($evilDest . '/plugin.php'), 'rejected archives do not write files');

$plain = $tmp . '/plain.zip';
$zip = new ZipArchive();
$zip->open($plain, ZipArchive::CREATE);
$zip->addFromString('plugin.php', "<?php\necho 'no header';\n");
$zip->close();
$plainDest = $tmp . '/plain-dest';
mkdir($plainDest);
$noHeader = aic_extract_zip_to($plain, $plainDest);
check($noHeader['ok'] === false, 'plugin.php must contain a Plugin Name header');

$linkZip = $tmp . '/link.zip';
$zip = new ZipArchive();
$zip->open($linkZip, ZipArchive::CREATE);
$zip->addFromString('plugin.php', "<?php\n/*\nPlugin Name: Link\n*/\n");
$zip->addFromString('alias', 'plugin.php');
$zip->setExternalAttributesName('alias', ZipArchive::OPSYS_UNIX, 0120000 << 16);
$zip->close();
$linkDest = $tmp . '/link-dest';
mkdir($linkDest);
$linkResult = aic_extract_zip_to($linkZip, $linkDest);
check($linkResult['ok'] === false && str_contains($linkResult['error'], 'symlink'), 'symlink entries are rejected');

$outside = $tmp . '/outside-target';
mkdir($outside);
check(aic_rrmdir($tmp, $outside) === false, 'recursive delete refuses a directory that is not inside the given root');
check(is_dir($tmp), 'the refused delete leaves the directory in place');

$svg = aic_render_default_qr('https://example.com/abc', 'svg', 4, 4, 'M', 'abc');
$png = aic_render_default_qr('https://example.com/abc', 'png', 4, 4, 'M', 'abc');
check(($svg['mime'] ?? '') === 'image/svg+xml' && str_contains((string) ($svg['body'] ?? ''), '<svg'), 'default style renders SVG');
check(($png['mime'] ?? '') === 'image/png' && str_starts_with((string) ($png['body'] ?? ''), "\x89PNG"), 'default style renders PNG when GD is present');
$missing = aic_render_default_qr('https://example.com/abc', 'svg', 4, 4, 'M');
file_put_contents($tmp . '/code.svg', $svg['body']);
file_put_contents($tmp . '/code.png', $png['body']);
if (is_executable('/usr/bin/zbarimg')) {
    $svgScan = shell_exec('zbarimg --raw --quiet ' . escapeshellarg($tmp . '/code.svg') . ' 2>/dev/null');
    $pngScan = shell_exec('zbarimg --raw --quiet ' . escapeshellarg($tmp . '/code.png') . ' 2>/dev/null');
    check(trim((string) $svgScan) === 'https://example.com/abc', 'SVG QR scans back to the payload');
    check(trim((string) $pngScan) === 'https://example.com/abc', 'PNG QR scans back to the payload');
} else {
    check(true, 'zbarimg is not installed; scan test skipped');
}
unset($missing);

$admin = aic_render_admin([
    'action' => 'plugins.php?page=ai_connector',
    'nonce' => 'nonce-value',
    'errors' => [['field' => 'gh-owner', 'message' => 'Enter the GitHub account.']],
    'status' => '',
    'mode' => 'token',
    'phrase_set' => true,
    'private_networks' => true,
    'allowlist' => [[
        'id' => 'abcdef01',
        'kind' => 'github',
        'owner' => 'YOURLS',
        'repo' => '',
        'note' => '<script>alert(1)</script>',
        'require_ref' => true,
    ]],
    'audit' => [[
        'time' => '2026-01-01T00:00:00Z',
        'action' => 'plugin-install',
        'result' => 'denied',
        'target' => 'evil.example',
        'detail' => 'Not allowlisted',
        'actor' => 'api',
        'ip' => '203.0.113.4',
    ]],
    'values' => [],
    'health' => ['writable' => false, 'zip' => true, 'curl' => true, 'fopen' => true, 'gd' => true, 'php' => '8.3.6', 'version' => '1.0.0'],
    'tools_url' => 'tools.php',
    'plugins_url' => 'plugins.php',
]);
check(str_contains($admin, 'role="alert"'), 'errors are exposed to assistive technology');
check(str_contains($admin, '<h2 id="aic-heading">'), 'the page has one h2');
check(str_contains($admin, '<fieldset>') && str_contains($admin, '<legend>'), 'radio groups use a fieldset and legend');
check(str_contains($admin, '<caption>'), 'data tables have captions');
check(str_contains($admin, 'scope="col"'), 'table headers are marked as column headers');
check(str_contains($admin, 'lang="en"'), 'the page language is set');
check(!str_contains($admin, '<script>alert(1)</script>'), 'allowlist notes are escaped');
check(str_contains($admin, '&lt;script&gt;'), 'escaped note remains visible as text');
check(!preg_match('/tabindex="[1-9]/', $admin), 'the page does not use a positive tabindex');
preg_match_all('/<input\b[^>]*>/', $admin, $inputs);
foreach ($inputs[0] as $tag) {
    if (str_contains($tag, 'type="hidden"')) {
        continue;
    }
    check((bool) preg_match('/\bid="([^"]+)"/', $tag, $id), 'input has an id: ' . $tag);
    if (!isset($id[1])) {
        continue;
    }
    check(str_contains($admin, 'for="' . $id[1] . '"'), 'label is associated with ' . $id[1]);
}
check(!preg_match('/<button[^>]*>\s*<\/button>/', $admin), 'buttons have visible names');
check(str_contains($admin, 'The plugin directory is not writable'), 'status is text, not colour alone');

$baseState = ['mode' => 'token', 'phrase_hash' => '', 'allowlist' => [], 'private_networks' => false];
$short = aic_admin_apply($baseState, ['aic_form' => 'settings', 'confirmation-mode' => 'phrase', 'confirm-phrase' => 'short'], time(), '127.0.0.1');
check($short['errors'] !== [] && $short['state']['mode'] === 'token', 'a short phrase does not change the saved mode');
$saved = aic_admin_apply($baseState, ['aic_form' => 'settings', 'confirmation-mode' => 'phrase', 'confirm-phrase' => 'long enough phrase'], time(), '127.0.0.1');
check($saved['errors'] === [] && $saved['state']['mode'] === 'phrase' && $saved['state']['phrase_hash'] !== '' && !str_contains($saved['state']['phrase_hash'], 'long enough'), 'a phrase is stored only as a hash');
$untrusted = aic_admin_apply($baseState, ['aic_form' => 'add_github', 'gh-owner' => 'YOURLS'], time(), '127.0.0.1');
check($untrusted['errors'] !== [] && $untrusted['state']['allowlist'] === [], 'adding a source requires the trust confirmation');
$added = aic_admin_apply($baseState, [
    'aic_form' => 'add_github',
    'gh-owner' => 'YOURLS',
    'gh-require-ref' => '1',
    'gh-trust' => '1',
    'gh-note' => 'Official',
], time(), '127.0.0.1');
check(count($added['state']['allowlist']) === 1 && $added['audit'] !== [], 'a trusted GitHub account is added and audited');
$duplicate = aic_admin_apply($added['state'], ['aic_form' => 'add_github', 'gh-owner' => 'yourls', 'gh-trust' => '1'], time(), '127.0.0.1');
check($duplicate['errors'] !== [], 'the same account cannot be added twice');
$removed = aic_admin_apply($added['state'], ['aic_form' => 'remove', 'entry_id' => $added['state']['allowlist'][0]['id']], time(), '127.0.0.1');
check($removed['state']['allowlist'] === [], 'an allowlist entry can be removed');

aic_rrmdir($tmp, dirname($tmp));
check(!is_dir($tmp), 'test fixture directory is removed');

