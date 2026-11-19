<?php

declare(strict_types=1);

if (!defined('YOURLS_ABSPATH') && !defined('AIC_TESTING')) {
    http_response_code(403);
    exit;
}

function aic_admin_page(): void
{
    $state = [
        'mode' => aic_confirmation_state()['mode'],
        'phrase_hash' => aic_confirmation_state()['phrase_hash'],
        'allowlist' => aic_allowlist(),
        'private_networks' => aic_private_networks_enabled(),
    ];
    $errors = [];
    $status = '';
    $values = [];

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        yourls_verify_nonce('ai_connector', $_REQUEST['nonce'] ?? false, false, 'The form expired. Reload the page and try again.');
        $result = aic_admin_apply($state, $_POST, time(), aic_client_ip());
        $state = $result['state'];
        $errors = $result['errors'];
        $status = $result['status'];
        $values = $result['values'];
        if ($errors === []) {
            aic_with_lock(static function () use ($state): void {
                $current = aic_confirmation_state();
                $current['mode'] = $state['mode'];
                $current['phrase_hash'] = $state['phrase_hash'];
                aic_confirmation_save($current);
                aic_save_allowlist($state['allowlist']);
                aic_set_option('aic_allow_private_networks', $state['private_networks'] ? '1' : '0');
            });
            foreach ($result['audit'] as $event) {
                aic_audit($event['action'], 'success', $event['target'], $event['detail'], 'admin');
            }
        }
    }

    $root = aic_plugin_root();
    echo aic_render_admin([
        'action' => yourls_admin_url('plugins.php?page=ai_connector'),
        'nonce' => yourls_create_nonce('ai_connector'),
        'errors' => $errors,
        'status' => $status,
        'mode' => $state['mode'],
        'phrase_set' => $state['phrase_hash'] !== '',
        'private_networks' => $state['private_networks'],
        'allowlist' => $state['allowlist'],
        'audit' => array_slice(aic_audit_log(), 0, 100),
        'values' => $values,
        'health' => [
            'writable' => $root !== '' && is_writable($root),
            'zip' => class_exists('ZipArchive'),
            'curl' => function_exists('curl_init'),
            'fopen' => (bool) filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN),
            'gd' => extension_loaded('gd'),
            'php' => PHP_VERSION,
            'version' => AIC_VERSION,
        ],
        'tools_url' => yourls_admin_url('tools.php'),
        'plugins_url' => yourls_admin_url('plugins.php'),
    ]);
}

/**
 * @param array{mode: string, phrase_hash: string, allowlist: list<array<string, mixed>>, private_networks: bool} $state
 * @param array<string, mixed> $post
 * @return array{state: array{mode: string, phrase_hash: string, allowlist: list<array<string, mixed>>, private_networks: bool}, errors: list<array{field: string, message: string}>, status: string, values: array<string, string>, audit: list<array{action: string, target: string, detail: string}>}
 */
function aic_admin_apply(array $state, array $post, int $now, string $ip): array
{
    unset($now, $ip);
    $form = isset($post['aic_form']) && is_string($post['aic_form']) ? $post['aic_form'] : '';
    $values = ['aic_form' => $form];
    foreach ($post as $key => $value) {
        if (!is_string($key) || is_array($value) || $key === 'nonce' || str_contains($key, 'phrase')) {
            continue;
        }
        $values[$key] = aic_plain_text((string) $value, 300);
    }
    $errors = [];
    $audit = [];
    $status = '';

    if ($form === 'settings') {
        $mode = $values['confirmation-mode'] ?? '';
        if (!in_array($mode, ['token', 'phrase', 'off'], true)) {
            $errors[] = ['field' => 'mode-token', 'message' => 'Choose a confirmation mode.'];
        }
        $phrase = isset($post['confirm-phrase']) && is_string($post['confirm-phrase']) ? trim($post['confirm-phrase']) : '';
        $clear = isset($post['clear-phrase']);
        if ($phrase !== '' && $clear) {
            $errors[] = ['field' => 'confirm-phrase', 'message' => 'Replace the phrase or remove it, not both.'];
        } elseif ($phrase !== '' && strlen($phrase) < 8) {
            $errors[] = ['field' => 'confirm-phrase', 'message' => 'Use at least 8 characters for the confirmation phrase.'];
        }
        $hash = $state['phrase_hash'];
        if ($errors === []) {
            if ($clear) {
                $hash = '';
                $audit[] = ['action' => 'settings', 'target' => 'phrase', 'detail' => 'Confirmation phrase removed.'];
            } elseif ($phrase !== '') {
                $hash = password_hash($phrase, PASSWORD_DEFAULT);
                $audit[] = ['action' => 'settings', 'target' => 'phrase', 'detail' => 'Confirmation phrase replaced.'];
            }
            if ($mode === 'phrase' && $hash === '') {
                $errors[] = ['field' => 'confirm-phrase', 'message' => 'Set a confirmation phrase before turning on phrase mode.'];
            }
        }
        if ($errors === []) {
            if ($state['mode'] !== $mode) {
                $audit[] = ['action' => 'settings', 'target' => 'mode', 'detail' => 'Confirmation mode set to ' . $mode . '.'];
            }
            $state['mode'] = $mode;
            $state['phrase_hash'] = $hash === false ? $state['phrase_hash'] : (string) $hash;
            $status = 'Settings saved.';
            $values = [];
        }
    } elseif ($form === 'add_github' || $form === 'add_url') {
        $trustField = $form === 'add_github' ? 'gh-trust' : 'url-trust';
        if (!isset($post[$trustField])) {
            $errors[] = ['field' => $trustField, 'message' => 'Confirm that you trust this source to run PHP on this server.'];
        }
        if (count($state['allowlist']) >= 50) {
            $errors[] = ['field' => $trustField, 'message' => 'The allowlist already has 50 sources. Remove one before adding another.'];
        }
        $input = $form === 'add_github'
            ? [
                'kind' => 'github',
                'owner' => $values['gh-owner'] ?? '',
                'repo' => $values['gh-repo'] ?? '',
                'require_ref' => isset($post['gh-require-ref']),
                'allow_branches' => isset($post['gh-allow-branches']),
                'require_checksum' => isset($post['gh-require-checksum']),
                'pin_ref' => $values['gh-pin-ref'] ?? '',
                'pin_checksum' => $values['gh-pin-checksum'] ?? '',
                'note' => $values['gh-note'] ?? '',
            ]
            : [
                'kind' => 'url',
                'host' => $values['url-host'] ?? '',
                'path_prefix' => $values['url-prefix'] ?? '',
                'require_checksum' => isset($post['url-require-checksum']),
                'pin_checksum' => $values['url-pin-checksum'] ?? '',
                'note' => $values['url-note'] ?? '',
            ];
        $normalized = aic_normalize_allowlist_entry($input);
        if (($normalized['ok'] ?? false) !== true) {
            $field = $form === 'add_github' ? 'gh-owner' : 'url-host';
            $errors[] = ['field' => $field, 'message' => (string) $normalized['error']];
        } elseif ($errors === []) {
            foreach ($state['allowlist'] as $existing) {
                if (aic_same_source($existing, $normalized['entry'])) {
                    $errors[] = ['field' => $form === 'add_github' ? 'gh-owner' : 'url-host', 'message' => 'That source is already on the allowlist.'];
                    break;
                }
            }
        }
        if ($errors === []) {
            $state['allowlist'][] = $normalized['entry'];
            $audit[] = [
                'action' => 'allowlist-add',
                'target' => aic_source_label($normalized['entry']),
                'detail' => 'Allowlist entry added from the admin page.',
            ];
            $status = 'Source added to the allowlist.';
            $values = [];
        }
    } elseif ($form === 'remove') {
        $id = $values['entry_id'] ?? '';
        $kept = [];
        $removed = null;
        foreach ($state['allowlist'] as $entry) {
            if ((string) ($entry['id'] ?? '') === $id && $removed === null) {
                $removed = $entry;
                continue;
            }
            $kept[] = $entry;
        }
        if ($removed === null) {
            $errors[] = ['field' => 'aic-allowlist', 'message' => 'That allowlist entry is no longer there. Reload the page.'];
        } else {
            $state['allowlist'] = $kept;
            $audit[] = [
                'action' => 'allowlist-remove',
                'target' => aic_source_label($removed),
                'detail' => 'Allowlist entry removed from the admin page.',
            ];
            $status = 'Source removed from the allowlist.';
            $values = [];
        }
    } elseif ($form === 'disable_private') {
        $state['private_networks'] = false;
        $audit[] = ['action' => 'settings', 'target' => 'private-networks', 'detail' => 'Private-network downloads turned off.'];
        $status = 'Private-network downloads are off.';
        $values = [];
    } else {
        $errors[] = ['field' => 'aic-heading', 'message' => 'The form was not recognised. Reload the page and try again.'];
    }

    return [
        'state' => $state,
        'errors' => $errors,
        'status' => $errors === [] ? $status : '',
        'values' => $values,
        'audit' => $errors === [] ? $audit : [],
    ];
}

/**
 * @param array<string, mixed> $left
 * @param array<string, mixed> $right
 */
function aic_same_source(array $left, array $right): bool
{
    if (($left['kind'] ?? '') !== ($right['kind'] ?? '')) {
        return false;
    }
    if (($left['kind'] ?? '') === 'github') {
        return strcasecmp((string) $left['owner'], (string) $right['owner']) === 0
            && strcasecmp((string) $left['repo'], (string) $right['repo']) === 0;
    }

    return strcasecmp((string) $left['host'], (string) $right['host']) === 0
        && (string) ($left['path_prefix'] ?? '/') === (string) ($right['path_prefix'] ?? '/');
}

/**
 * @param array<string, mixed> $entry
 */
function aic_source_label(array $entry): string
{
    if (($entry['kind'] ?? '') === 'github') {
        $repo = (string) ($entry['repo'] ?? '');

        return 'github.com/' . $entry['owner'] . ($repo !== '' ? '/' . $repo : ' (every repository)');
    }

    return (string) ($entry['host'] ?? '') . (string) ($entry['path_prefix'] ?? '/');
}

/**
 * @param array<string, mixed> $model
 */
function aic_render_admin(array $model): string
{
    $c = aic_colors();
    $h = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $errors = is_array($model['errors'] ?? null) ? $model['errors'] : [];
    $errorFields = [];
    foreach ($errors as $error) {
        if (is_array($error) && isset($error['field'])) {
            $errorFields[(string) $error['field']] = (string) ($error['message'] ?? '');
        }
    }
    $values = is_array($model['values'] ?? null) ? $model['values'] : [];
    $checked = static function (string $form, string $field, bool $default) use ($values): string {
        if (($values['aic_form'] ?? '') !== $form) {
            return $default ? ' checked' : '';
        }

        return isset($values[$field]) && $values[$field] !== '' ? ' checked' : '';
    };
    $val = static function (string $key) use ($values, $h): string {
        return $h((string) ($values[$key] ?? ''));
    };
    $invalid = static function (string $id) use ($errorFields): string {
        return isset($errorFields[$id]) ? ' aria-invalid="true" aria-describedby="' . $id . '-error"' : '';
    };
    $fieldError = static function (string $id) use ($errorFields, $h): string {
        if (!isset($errorFields[$id])) {
            return '';
        }

        return '<p class="aic-field-error" id="' . $id . '-error">Error: ' . $h($errorFields[$id]) . '</p>';
    };

    $health = is_array($model['health'] ?? null) ? $model['health'] : [];
    $download = !empty($health['curl']) ? 'curl is available.' : (!empty($health['fopen']) ? 'curl is missing. Downloads can use allow_url_fopen, which cannot pin DNS.' : 'Neither curl nor allow_url_fopen is available, so installs from a URL will fail.');
    $rows = [
        'Plugin directory' => !empty($health['writable']) ? 'The plugin directory is writable.' : 'The plugin directory is not writable, so installs will fail.',
        'ZIP support' => !empty($health['zip']) ? 'The PHP zip extension is available.' : 'The PHP zip extension is missing, so archives cannot be extracted.',
        'Downloads' => $download,
        'PNG QR codes' => !empty($health['gd']) ? 'GD is available, so PNG and SVG QR codes both work.' : 'GD is not available. SVG QR codes still work.',
        'PHP' => (string) ($health['php'] ?? ''),
        'AI Connector' => (string) ($health['version'] ?? AIC_VERSION),
    ];

    $errorHtml = '';
    if ($errors !== []) {
        $items = '';
        foreach ($errors as $error) {
            if (!is_array($error)) {
                continue;
            }
            $items .= '<li><a href="#' . $h((string) $error['field']) . '">' . $h((string) $error['message']) . '</a></li>';
        }
        $errorHtml = '<div class="aic-errors" id="aic-errors" role="alert" tabindex="-1"><h3>There is a problem with the form</h3><ul>' . $items . '</ul></div>';
    }
    $statusHtml = '';
    if (($model['status'] ?? '') !== '') {
        $statusHtml = '<div class="aic-status" role="status">' . $h((string) $model['status']) . '</div>';
    }
    $privateHtml = '';
    if (!empty($model['private_networks'])) {
        $privateHtml = '<div class="aic-errors" role="alert"><h3>Private-network downloads are enabled</h3><p>This switch exists for local tests. Turn it off on any server that can be reached from the internet.</p>'
            . aic_admin_form_open($model, 'disable_private')
            . '<button type="submit">Turn off private-network downloads</button></form></div>';
    }

    $mode = (string) ($model['mode'] ?? 'token');
    if (($values['aic_form'] ?? '') === 'settings' && in_array(($values['confirmation-mode'] ?? ''), ['token', 'phrase', 'off'], true)) {
        $mode = (string) $values['confirmation-mode'];
    }
    $settings = aic_admin_form_open($model, 'settings')
        . '<fieldset><legend>Confirmation mode</legend>'
        . aic_choice('mode-token', 'confirmation-mode', 'token', $mode === 'token', 'Require a one-time confirmation token', 'The API returns a token and does nothing until the same request comes back with that token. Ask the person before sending it.')
        . aic_choice('mode-phrase', 'confirmation-mode', 'phrase', $mode === 'phrase', 'Require the confirmation phrase', 'The phrase is never returned by the API. The person has to type it.')
        . aic_choice('mode-off', 'confirmation-mode', 'off', $mode === 'off', 'Do not require a second confirmation', 'The signature token alone can install and delete plugins. The action is still written to the audit log.')
        . '</fieldset>'
        . '<p><label for="confirm-phrase">New confirmation phrase</label></p>'
        . '<p id="confirm-phrase-hint">At least 8 characters. Leave this empty to keep the current phrase. It is stored as a hash and is not shown again.</p>'
        . '<input id="confirm-phrase" name="confirm-phrase" type="text" autocomplete="off" spellcheck="false" maxlength="200" aria-describedby="confirm-phrase-hint"' . $invalid('confirm-phrase') . '>'
        . $fieldError('confirm-phrase')
        . (!empty($model['phrase_set'])
            ? '<label class="aic-choice" for="clear-phrase"><input id="clear-phrase" name="clear-phrase" type="checkbox" value="1"><span>Remove the stored confirmation phrase</span></label>'
            : '<p>' . (!empty($model['phrase_set']) ? '' : 'No confirmation phrase is set.') . '</p>')
        . '<button type="submit">Save settings</button></form>';

    $github = aic_admin_form_open($model, 'add_github')
        . '<h4 id="aic-add-github">Add a GitHub account</h4>'
        . '<p><label for="gh-owner">GitHub account or organization</label></p>'
        . '<input id="gh-owner" name="gh-owner" type="text" required maxlength="80" autocomplete="off" value="' . $val('gh-owner') . '"' . $invalid('gh-owner') . '>'
        . $fieldError('gh-owner')
        . '<p><label for="gh-repo">One repository, optional</label></p>'
        . '<p id="gh-repo-hint">Leave this empty to allow every repository in that account. A blank repository is a wide permission.</p>'
        . '<input id="gh-repo" name="gh-repo" type="text" maxlength="80" autocomplete="off" aria-describedby="gh-repo-hint" value="' . $val('gh-repo') . '">'
        . aic_check_label('gh-require-ref', 'gh-require-ref', '1', $checked('add_github', 'gh-require-ref', true), 'Require a release tag or a commit')
        . aic_check_label('gh-allow-branches', 'gh-allow-branches', '1', $checked('add_github', 'gh-allow-branches', false), 'Also allow branch names such as main')
        . aic_check_label('gh-require-checksum', 'gh-require-checksum', '1', $checked('add_github', 'gh-require-checksum', false), 'Require a SHA-256 checksum on every install')
        . '<p><label for="gh-pin-ref">Pinned tag or commit, optional</label></p>'
        . '<input id="gh-pin-ref" name="gh-pin-ref" type="text" maxlength="80" autocomplete="off" value="' . $val('gh-pin-ref') . '">'
        . '<p><label for="gh-pin-checksum">Pinned SHA-256 checksum, optional</label></p>'
        . '<input id="gh-pin-checksum" name="gh-pin-checksum" type="text" maxlength="64" spellcheck="false" autocomplete="off" value="' . $val('gh-pin-checksum') . '">'
        . '<p><label for="gh-note">Note, optional</label></p>'
        . '<input id="gh-note" name="gh-note" type="text" maxlength="200" value="' . $val('gh-note') . '">'
        . aic_check_label('gh-trust', 'gh-trust', '1', '', 'I understand plugins from this account run as PHP on this server')
        . $fieldError('gh-trust')
        . '<button type="submit">Add GitHub source</button></form>';

    $urlForm = aic_admin_form_open($model, 'add_url')
        . '<h4 id="aic-add-url">Add a URL prefix</h4>'
        . '<p><label for="url-host">Host name</label></p>'
        . '<p id="url-host-hint">Host name only, such as downloads.example.com. No scheme and no IP address.</p>'
        . '<input id="url-host" name="url-host" type="text" required maxlength="253" autocomplete="off" aria-describedby="url-host-hint" value="' . $val('url-host') . '"' . $invalid('url-host') . '>'
        . $fieldError('url-host')
        . '<p><label for="url-prefix">Path prefix</label></p>'
        . '<p id="url-prefix-hint">Must start with /. A trailing slash is added so /zips does not also allow /zips-other.</p>'
        . '<input id="url-prefix" name="url-prefix" type="text" required maxlength="200" value="' . $val('url-prefix') . '" aria-describedby="url-prefix-hint">'
        . aic_check_label('url-require-checksum', 'url-require-checksum', '1', $checked('add_url', 'url-require-checksum', true), 'Require a SHA-256 checksum')
        . '<p><label for="url-pin-checksum">Pinned SHA-256 checksum, optional</label></p>'
        . '<input id="url-pin-checksum" name="url-pin-checksum" type="text" maxlength="64" spellcheck="false" autocomplete="off" value="' . $val('url-pin-checksum') . '">'
        . '<p><label for="url-note">Note, optional</label></p>'
        . '<input id="url-note" name="url-note" type="text" maxlength="200" value="' . $val('url-note') . '">'
        . aic_check_label('url-trust', 'url-trust', '1', '', 'I understand plugins from this host run as PHP on this server')
        . $fieldError('url-trust')
        . '<button type="submit">Add URL source</button></form>';

    $table = '<p>No sources are allowed yet. Install requests are refused until you add one.</p>';
    $allowlist = is_array($model['allowlist'] ?? null) ? $model['allowlist'] : [];
    if ($allowlist !== []) {
        $body = '';
        foreach ($allowlist as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $label = aic_source_label($entry);
            $constraints = [];
            if (!empty($entry['require_ref'])) {
                $constraints[] = 'tag or commit required';
            }
            if (!empty($entry['allow_branches'])) {
                $constraints[] = 'branches allowed';
            }
            if (!empty($entry['require_checksum'])) {
                $constraints[] = 'checksum required';
            }
            if (($entry['pin_ref'] ?? '') !== '') {
                $constraints[] = 'pinned to ' . $entry['pin_ref'];
            }
            if (($entry['pin_checksum'] ?? '') !== '') {
                $constraints[] = 'checksum pinned';
            }
            $body .= '<tr><td>' . $h($label) . '</td><td>' . $h($constraints === [] ? 'No extra constraints' : implode('; ', $constraints)) . '</td><td>'
                . $h((string) ($entry['note'] ?? '')) . '</td><td>'
                . aic_admin_form_open($model, 'remove')
                . '<input type="hidden" name="entry_id" value="' . $h((string) ($entry['id'] ?? '')) . '">'
                . '<button type="submit">Remove ' . $h($label) . '</button></form></td></tr>';
        }
        $table = '<div class="aic-scroll" tabindex="0" role="region" aria-label="Allowlist, scroll horizontally if the table is wider than the window"><table><caption>Sources that the API is allowed to install from</caption><thead><tr>'
            . '<th scope="col">Source</th><th scope="col">Constraints</th><th scope="col">Note</th><th scope="col">Action</th></tr></thead><tbody>'
            . $body . '</tbody></table></div>';
    }

    $auditHtml = '<p>No plugin actions have been recorded yet.</p>';
    $audit = is_array($model['audit'] ?? null) ? $model['audit'] : [];
    if ($audit !== []) {
        $body = '';
        foreach ($audit as $event) {
            if (!is_array($event)) {
                continue;
            }
            $time = (string) ($event['time'] ?? '');
            $body .= '<tr><td><time datetime="' . $h($time) . '">' . $h($time) . '</time></td><td>'
                . $h((string) ($event['action'] ?? '')) . '</td><td>' . $h((string) ($event['result'] ?? '')) . '</td><td>'
                . $h((string) ($event['target'] ?? '')) . '</td><td>' . $h((string) ($event['detail'] ?? '')) . '</td><td>'
                . $h((string) ($event['actor'] ?? '')) . '</td><td>' . $h((string) ($event['ip'] ?? '')) . '</td></tr>';
        }
        $auditHtml = '<div class="aic-scroll" tabindex="0" role="region" aria-label="Audit log, scroll horizontally if the table is wider than the window"><table><caption>Recent plugin management events, newest first</caption><thead><tr>'
            . '<th scope="col">Time (UTC)</th><th scope="col">Action</th><th scope="col">Result</th><th scope="col">Target</th><th scope="col">Detail</th><th scope="col">Actor</th><th scope="col">IP</th>'
            . '</tr></thead><tbody>' . $body . '</tbody></table></div>';
    }

    $definition = '';
    foreach ($rows as $term => $detail) {
        $definition .= '<dt>' . $h($term) . '</dt><dd>' . $h($detail) . '</dd>';
    }

    $phraseState = !empty($model['phrase_set']) ? 'A confirmation phrase is set.' : 'No confirmation phrase is set.';

    return '<section class="aic" lang="en" aria-labelledby="aic-heading"><style>' . aic_admin_css() . '</style>'
        . '<h2 id="aic-heading">AI Connector</h2>'
        . '<p>This plugin adds the YOURLS API actions an assistant needs: update, delete, search, QR codes, and plugin management. The API cannot change this allowlist.</p>'
        . '<p><a href="' . $h((string) ($model['plugins_url'] ?? '#')) . '">Back to plugins</a>. Copy the signature token from the <a href="' . $h((string) ($model['tools_url'] ?? '#')) . '">Tools page</a> into the MCP client. Do not paste it here.</p>'
        . '<nav aria-label="On this page"><ul><li><a href="#aic-status">Status</a></li><li><a href="#aic-confirmation">Confirmation</a></li><li><a href="#aic-allowlist">Allowlist</a></li><li><a href="#aic-audit">Audit log</a></li></ul></nav>'
        . $errorHtml . $statusHtml . $privateHtml
        . '<section aria-labelledby="aic-status"><h3 id="aic-status">Status</h3><dl>' . $definition . '</dl><p>Confirmation mode is ' . $h($mode) . '. ' . $h($phraseState) . '</p></section>'
        . '<section aria-labelledby="aic-confirmation"><h3 id="aic-confirmation">Confirmation</h3>'
        . '<p>Plugin installs, activation, deactivation, and uninstall go through the mode you choose. Link edits do not. ' . $phraseState . '</p>'
        . $settings . '</section>'
        . '<section aria-labelledby="aic-allowlist"><h3 id="aic-allowlist">Allowlist</h3>'
        . '<p>An allowlisted source is trusted completely: the zip is extracted into the plugin directory and PHP runs it as the web user. Start with one account, prefer a pinned tag and checksum, and leave branch installs off.</p>'
        . $table . $github . $urlForm . '</section>'
        . '<section aria-labelledby="aic-audit"><h3 id="aic-audit">Audit log</h3>' . $auditHtml . '</section>'
        . ($errors !== [] ? '<script>document.getElementById("aic-errors")&&document.getElementById("aic-errors").focus();</script>' : '')
        . '</section>';
}

/**
 * @param array<string, mixed> $model
 */
function aic_admin_form_open(array $model, string $form): string
{
    $h = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    return '<form method="post" action="' . $h((string) ($model['action'] ?? '')) . '">'
        . '<input type="hidden" name="nonce" value="' . $h((string) ($model['nonce'] ?? '')) . '">'
        . '<input type="hidden" name="aic_form" value="' . $h($form) . '">';
}

function aic_choice(string $id, string $name, string $value, bool $selected, string $label, string $hint): string
{
    $h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    return '<label class="aic-choice" for="' . $h($id) . '"><input id="' . $h($id) . '" name="' . $h($name) . '" type="radio" value="' . $h($value) . '"'
        . ($selected ? ' checked' : '') . '><span><span class="aic-choice-label">' . $h($label) . '</span><span class="aic-hint" id="' . $h($id) . '-hint">' . $h($hint) . '</span></span></label>';
}

function aic_check_label(string $id, string $name, string $value, string $checked, string $label): string
{
    $h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    return '<label class="aic-choice" for="' . $h($id) . '"><input id="' . $h($id) . '" name="' . $h($name) . '" type="checkbox" value="' . $h($value) . '"'
        . $checked . '><span>' . $h($label) . '</span></label>';
}

function aic_admin_css(): string
{
    $c = aic_colors();

    return <<<CSS
.aic{color:{$c['text']};background:{$c['bg']};font-size:1.125rem;line-height:1.5;max-width:72rem;padding:0.5rem 0 2rem}
.aic *{box-sizing:border-box}
.aic h2,.aic h3,.aic h4{color:{$c['text']};line-height:1.3;margin:1.5rem 0 0.5rem}
.aic h2{font-size:2rem}
.aic h3{font-size:1.5rem}
.aic p,.aic li,.aic dd,.aic label{color:{$c['text']}}
.aic a:any-link{color:{$c['link']};text-decoration-thickness:2px}
.aic a:hover,.aic a:focus{text-decoration-thickness:3px}
.aic :focus{outline:none}
.aic :focus-visible{outline:3px solid {$c['focus']};outline-offset:3px}
.aic input,.aic button,.aic select,.aic textarea{font:inherit;color:{$c['text']};background:{$c['bg']}}
.aic input[type="text"],.aic input[type="url"]{display:block;width:min(100%,40rem);min-height:44px;border:2px solid {$c['border']};border-radius:4px;padding:0.4rem 0.6rem;margin:0.25rem 0 0.75rem}
.aic button{min-height:44px;min-width:44px;margin:0.75rem 0;padding:0.5rem 1rem;border:3px solid {$c['button']};border-radius:4px;background:{$c['button']};color:{$c['button_text']};cursor:pointer}
.aic button:hover{background:{$c['text']};border-color:{$c['text']}}
.aic .aic-choice{display:flex;align-items:flex-start;gap:0.75rem;min-height:44px;padding:0.45rem 0;max-width:46rem}
.aic input[type="checkbox"],.aic input[type="radio"]{width:1.5rem;height:1.5rem;min-width:1.5rem;margin-top:0.15rem;accent-color:{$c['button']}}
.aic .aic-hint{display:block;margin-top:0.15rem}
.aic .aic-errors{background:{$c['error_bg']};color:{$c['danger']};border:3px solid {$c['danger']};padding:0.75rem 1rem;margin:1rem 0}
.aic .aic-errors h3,.aic .aic-errors p,.aic .aic-errors a{color:{$c['danger']}}
.aic .aic-status{background:{$c['success_bg']};color:{$c['success_text']};border:3px solid {$c['success_text']};padding:0.75rem 1rem;margin:1rem 0}
.aic .aic-field-error{color:{$c['danger']};font-weight:700;margin:0.25rem 0 0.75rem}
.aic section{background:{$c['panel']};padding:0.25rem 1rem 1rem;margin:1rem 0;border:2px solid {$c['border']}}
.aic dl{display:grid;grid-template-columns:minmax(8rem,14rem) 1fr;gap:0.35rem 1rem}
.aic dt{font-weight:700}
.aic table{border-collapse:collapse;width:100%;background:{$c['bg']};color:{$c['text']}}
.aic caption{text-align:left;font-weight:700;margin:0.5rem 0}
.aic th,.aic td{border:2px solid {$c['border']};padding:0.5rem;text-align:left;vertical-align:top}
.aic th{background:{$c['bg']}}
.aic .aic-scroll{overflow-x:auto;max-width:100%}
@media (forced-colors: active){
  .aic :focus-visible{outline:3px solid CanvasText}
  .aic button{border:3px solid ButtonText}
}
@media (prefers-reduced-motion: reduce){
  .aic *{scroll-behavior:auto}
}
@media (max-width: 40rem){
  .aic dl{grid-template-columns:1fr}
  .aic{font-size:1.0625rem}
}
CSS;
}
