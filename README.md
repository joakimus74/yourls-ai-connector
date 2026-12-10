# YOURLS AI Connector

[![Listed in Awesome YOURLS!](https://img.shields.io/badge/Awesome-YOURLS-C5A3BE)](https://github.com/YOURLS/awesome-yourls/)

An open-source connector that lets an AI assistant manage a [YOURLS](https://yourls.org) install. It has two parts:

- a **YOURLS plugin** that adds the API actions core does not ship
- an **MCP server** (Model Context Protocol) with local stdio and remote Streamable HTTP

YOURLS core can shorten, expand, and report stats. It cannot update a destination, delete a keyword, search links, make a QR code, or manage plugins. This plugin adds those actions. The MCP server calls core and the plugin with the signature token from your Tools page. The token is read from the environment. It is not stored in the repository.

The plugin targets YOURLS 1.10.x on shared hosting: PHP 8.1 or newer (tested against the 1.10.6 image), Apache, no shell access, and a writable plugin directory. A reference shape for that environment is PHP 8.5 on Apache. Nothing here connects to a production server. Local testing uses Docker.

License: MIT, which is GPL-compatible with YOURLS. The vendored QR library is MIT as well. See `NOTICE` in the plugin folder. The author line on the plugins is “YOURLS AI Connector contributors”. Site-specific style packs are not in this repository. `php scripts/package-release.php` writes `dist/yourls-ai-connector-public.zip` from the public allowlist.

Requires YOURLS 1.10.5 or newer and PHP 8.1 or newer.

## Security model

Installing a plugin means running PHP as the web user. The controls are:

- **Allowlist.** Installs are refused unless the GitHub account, or the URL host and path prefix, was added on the admin page. The API cannot edit that list.
- **Pinned source.** GitHub installs must name a release tag or a 40-character commit. Branch names are refused unless that entry opts in. An entry can require a SHA-256 checksum or pin one exact checksum.
- **Download checks.** HTTPS only, no private or link-local addresses, curl pinned to the resolved IP, redirects limited to the original host or GitHub's own download hosts, zip-slip and symlink rejection, and a size cap (8 MB download, 20 MB unpacked).
- **Confirmation.** Plugin install, activate, deactivate, and uninstall use token mode by default. The first call returns a one-time token and changes nothing. Phrase mode requires a phrase the API never returns. Off mode still writes the audit log.
- **Audit log.** Every attempt is stored in YOURLS options and shown on the admin page. Secrets are not stored.
- **Self-protection.** The API cannot deactivate or replace AI Connector.
- **MCP annotations.** Mutating tools set `readOnlyHint: false`. Destructive tools also set `destructiveHint: true`, so a client can require a person's approval before the call.

Link edits are authorized by the signature token and by those annotations. They do not use the plugin confirmation step.

Details and the test-only private-network switch are in [SECURITY.md](SECURITY.md).

## Install the plugin

1. Clone this repository into `user/plugins/yourls-ai-connector` on the YOURLS server. Upload the folder as it is. `vendor/` is already there, so the server does not need Composer.
2. In YOURLS, open **Manage Plugins** and activate **AI Connector**.
3. Open the **AI Connector** admin page.
4. Add at least one allowlisted source before you ask an assistant to install anything. Leave "require a tag or commit" on. Leave branches off.
5. Choose a confirmation mode. Token is the default. Use phrase mode if the person must type a secret the assistant does not already have.

The admin page is English, keyboard operable, labelled, and set for WCAG 2.2 AA with a 7:1 contrast target. It works without JavaScript except for moving focus to the error summary after a failed save.

Direct requests for the plugin folder are denied by `.htaccess`. YOURLS includes the plugin from disk.

## Upgrade and uninstall

Replace a plugin folder to upgrade. `vendor/` is already in the folder when the plugin has one. Settings, passkeys, recovery-code hashes, themes, and link-check records stay in the YOURLS database. Deactivating or uninstalling a plugin does not delete them. If password sign-in was turned off and the passkeys plugin is removed, the password form works again because the filter that hides it is gone. While that plugin is still active, `define('YOURLS_PASSKEY_PASSWORD_LOGIN', true);` in `user/config.php` forces the password form on.

## Cache

Do not cache HTML from `yourls-loader.php` or from the admin. A cache such as Varnish keeps an old page, including a YOURLS version string, until it is purged. After enabling Hide Version, or after changing the front page or a theme, purge cached HTML.

## Plugins

- [AI Connector](plugin/ai-connector/README.md)
- [QR Styles](plugin/qr-styles/README.md)
- [Affiliate Switch](plugin/affiliate-switch/README.md)
- [Front Page & Themes](plugin/front-themes/README.md)
- [Passkeys](plugin/passkeys/README.md)
- [External sign-in](plugin/oidc-login/README.md)
- [Link check](plugin/link-checker/README.md)
- [Hide Version](plugin/hide-version/README.md)

## Signature token

On a private YOURLS install, open **Tools** and copy the signature token.

Give it to the MCP server as `YOURLS_SIGNATURE`. The default mode does not send that token on the wire. Each request sends:

- `timestamp` — current Unix time
- `hash=sha256`
- `signature` — `sha256(timestamp + token)`

That matches YOURLS 1.10.5 and newer, including 1.10.6. The clock needs to be within `YOURLS_NONCE_LIFE` (12 hours by default).

`YOURLS_SIGNATURE_MODE=static` sends the token as the `signature` parameter. Use it only for an older YOURLS. `YOURLS_SIGNATURE_HASH=md5` exists for the same reason and prints a warning.

`YOURLS_BASE_URL` is the site root, for example `https://example.com/s`, or the full `yourls-api.php` URL.

## MCP clients

Build the server once:

```bash
cd mcp
npm ci
npm run build
```

Node.js 20 or newer is required.

### Cursor or Claude Desktop, local stdio

```json
{
  "mcpServers": {
    "yourls": {
      "command": "node",
      "args": ["/absolute/path/to/mcp/dist/index.js"],
      "env": {
        "YOURLS_BASE_URL": "https://example.com/s",
        "YOURLS_SIGNATURE": "paste-the-tools-page-token"
      }
    }
  }
}
```

Stdio is the default. `--stdio` is accepted and does the same thing.

### Cursor, Claude, or any Streamable HTTP client

```bash
AI_CONNECTOR_HTTP_HOST=127.0.0.1 \
AI_CONNECTOR_HTTP_PORT=8787 \
YOURLS_BASE_URL=https://example.com/s \
YOURLS_SIGNATURE=paste-the-tools-page-token \
node mcp/dist/index.js --http
```

```json
{
  "mcpServers": {
    "yourls": {
      "url": "http://127.0.0.1:8787/mcp"
    }
  }
}
```

For a remote client, set `AI_CONNECTOR_HTTP_TOKEN` and put TLS in front of the process. The server refuses to listen on a non-loopback address without that token. Send `Authorization: Bearer <token>`. Responses are single JSON documents (`enableJsonResponse`), which is the Streamable HTTP request/response mode and is easier to proxy than a long-lived SSE stream.

A health check is `GET /health`. It returns `{"status":"ok"}` and nothing about the YOURLS site.

## Tools

| Tool | Access | What it calls |
| --- | --- | --- |
| `shorten_url` | creates a link | core `shorturl` |
| `expand_url` | read | core `expand` |
| `update_url` | overwrites the destination | plugin `update` |
| `delete_url` | deletes the keyword and click log | plugin `delete` |
| `list_links` | read, with search | plugin `list` |
| `get_link_stats` | read | core `url-stats` |
| `get_global_stats` | read | core `db-stats` |
| `rank_links` | read | core `stats` (`top`, `bottom`, `last`, `rand`) |
| `get_version` | read | core `version` |
| `create_qr_code` | read | plugin `qr`, style from QR Styles when that plugin is active |
| `list_qr_styles`, `get_qr_style` | read | QR Styles |
| `create_qr_style` | creates a style, refused below 7:1 | QR Styles |
| `update_qr_style` | overwrites a custom style, refused below 7:1 | QR Styles |
| `delete_qr_style` | deletes a custom style | QR Styles |
| `set_default_qr_style`, `set_link_qr_style` | chooses a style | QR Styles |
| `get_affiliate_settings`, `list_affiliate_markets`, `list_affiliate_links` | read | Affiliate Switch |
| `set_affiliate_settings`, `set_affiliate_market`, `set_link_affiliate` | mutating, not destructive | Affiliate Switch |
| `list_themes`, `get_theme`, `get_front_page` | read | Front Page & Themes |
| `install_theme` | creates a theme, refused below 7:1 | Front Page & Themes |
| `activate_theme`, `set_front_page` | mutating, not destructive | Front Page & Themes |
| `delete_theme` | deletes a custom theme | Front Page & Themes |
| `list_passkeys` | read | Passkeys |
| `rename_passkey`, `set_password_login` | mutating, not destructive | Passkeys |
| `revoke_passkey`, `create_recovery_codes` | destructive. Recovery codes default to a private file, not the tool result | Passkeys |
| `confirm_recovery_codes_saved` | deletes the temporary file and marks the set saved | Passkeys |
| `create_passkey_link` | one-time registration URL | Passkeys |
| `list_oidc_providers`, `list_oidc_links` | read, no secrets | External sign-in |
| `add_oidc_allow`, `set_oidc_provider` | mutating, not destructive | External sign-in |
| `unlink_oidc_identity`, `remove_oidc_allow` | destructive, refused if it removes the last way in | External sign-in |
| `list_link_checks`, `get_link_status` | read | Link check |
| `run_link_check`, `ignore_link_check` | mutating, not destructive | Link check |
| `update_link_target`, `accept_link_redirect` | replaces the target | Link check |
| `list_plugins` | read | plugin `plugins` |
| `install_plugin` | destructive | plugin `plugin-install` |
| `activate_plugin` | mutating, idempotent | plugin `plugin-activate` |
| `deactivate_plugin` | destructive, idempotent | plugin `plugin-deactivate` |
| `uninstall_plugin` | destructive, idempotent | plugin `plugin-uninstall` |
| `discover_capabilities` | read | plugin `capabilities` |
| `invoke_action` | treated as destructive | any API action |

`create_qr_code` takes `format` (`svg` or `png`), `scale`, `margin`, `ecc`, and `style`. The [QR Styles](plugin/qr-styles/README.md) plugin supplies `plain`, `navy`, `wine`, `light-blue`, and `rose`, and any custom style whose modules, eyes, and logo colours pass a 7:1 contrast check. [Affiliate Switch](plugin/affiliate-switch/README.md) adds an opt-in marketplace tag and an advertising disclosure. See [docs/companion-plugins.md](docs/companion-plugins.md).

`discover_capabilities` lists core actions, plugin actions, and actions other plugins have registered, including ones this server has never heard of. Stdio loads extra tools at startup. HTTP refreshes them about every 30 seconds. `invoke_action` can call a new action immediately. Pass its arguments as `arguments_json`.

If a plugin tool returns `confirmation_required`, show the summary to the person and call the tool again with `confirm_token` only after they approve. Do not invent a token. In phrase mode, ask them to type the phrase and pass `confirm_phrase`.

## Local YOURLS

```bash
docker compose up -d --build
```

The Compose file builds `docker/Dockerfile` on top of `yourls:1.10.6-apache` and adds the GD and Zip extensions. The unmodified official image has neither, so PNG QR codes and plugin installs would fail. Shared hosting usually already has both.

- Admin: `http://localhost:8091/admin/`
- User: `admin`
- Password: `adminpassword`

Activate **AI Connector** on the plugin page. This compose file does not enable private-network downloads.

The integration stack adds a fixture web server and is only for tests:

```bash
tests/integration/run.sh
```

## Tests

```bash
cd mcp && npm ci && npm test && npm run build
php tests/php/run.php
tests/integration/run.sh
```

PHP checks cover the allowlist, checksum rules, SSRF address rules, confirmation tokens and phrases, zip-slip and symlink rejection, QR output (scanned with `zbarimg` when it is installed), admin contrast ratios, and the admin form's labels. MCP checks cover request signing, tool annotations, stdio, and Streamable HTTP against a fake YOURLS. The Docker script runs the same API against YOURLS 1.10.6, including a real install from the fixture server and a companion action discovered by the MCP server.

GitHub Actions runs all three jobs. See [REPORT.md](REPORT.md) for what is covered and what shared hosting cannot do.

## Layout

```
plugin/ai-connector/     YOURLS plugin, upload this folder
mcp/                     TypeScript MCP server
tests/php/               plugin unit checks
tests/integration/       Docker checks
docs/companion-plugins.md
SECURITY.md
```


## Upgrade and uninstall

Replace this directory, or pull the latest commit, to upgrade. When this plugin needs a library, `vendor/` is already included. Settings stay in the YOURLS database. Deactivating or deleting the plugin does not delete those settings. If password sign-in was turned off, put `define('YOURLS_PASSKEY_PASSWORD_LOGIN', true);` in `user/config.php` before removing [Passkeys](https://github.com/joakimus74/yourls-passkeys), or deactivate that plugin and the password form returns.

## Security

This plugin can install PHP on the YOURLS server. Treat the MCP process and the YOURLS signature token as admin credentials.

Installs are limited to an allowlist you edit in the admin page, not through the API. GitHub installs must name a release tag or a 40-character commit unless that entry says otherwise. Downloads are HTTPS only, refuse private and link-local addresses, and reject path traversal and symlinks. Plugin install, activate, deactivate, and uninstall use a one-time confirmation token by default. The audit log does not store the signature token or the confirmation phrase.

`YOURLS_SIGNATURE` belongs in the MCP client environment, not in this plugin. The default mode sends `sha256(timestamp + token)`. The HTTP transport listens on `127.0.0.1` unless `AI_CONNECTOR_HTTP_TOKEN` is set.

Report a vulnerability privately to the maintainer of the install. Do not open a public issue that includes a working exploit, a live token, or a recovery code. See [SECURITY.md](SECURITY.md).

## Accessibility

Pages this plugin renders aim at WCAG 2.2 AAA for contrast, target size, and keyboard use, and at least AA elsewhere. Text, buttons, and links it colours are at least 7:1. Focus is a 3px outline. Action controls are at least 44px on the short side. Errors are exposed as alerts. This is not a certificate for unmodified YOURLS admin screens.

## Other plugins

- [QR Styles](https://github.com/joakimus74/yourls-qr-styles)
- [Affiliate Switch](https://github.com/joakimus74/yourls-affiliate-switch)
- [Front Page & Themes](https://github.com/joakimus74/yourls-front-themes)
- [Passkeys](https://github.com/joakimus74/yourls-passkeys)
- [External sign-in](https://github.com/joakimus74/yourls-oidc-login)
- [Link check](https://github.com/joakimus74/yourls-link-checker)
- [Hide Version](https://github.com/joakimus74/yourls-hide-version)

## Svenska

### Vad det här är

AI Connector låter en AI-assistent hantera en egen YOURLS-installation: korta länkar, statistik, QR-koder och tillägg. Det finns två delar. Ett YOURLS-tillägg lägger till de API-anrop som kärnan saknar (ändra mål, radera, söka, QR, tilläggshantering). En MCP-server anropar API:t, antingen lokalt via stdio eller på avstånd via Streamable HTTP.

Projektet är generellt och kan användas av vem som helst som kör YOURLS. Licensen är MIT, som är förenlig med YOURLS GPL-kompatibla licens. Det är byggt för YOURLS 1.10.x på vanligt webbhotell (PHP 8.1 eller nyare, Apache, ingen shell). Inget i det här arkivet ansluter till en skarp server. Cacha inte HTML från `yourls-loader.php` eller från admin. En cache som Varnish behåller en gammal sida, inklusive versionsnumret, tills den rensas.

### Installera tillägget

1. Klona det här arkivet till `user/plugins/yourls-ai-connector`. `plugin.php` ligger i roten. Mappen `vendor/` ska följa med. Servern behöver inte Composer. Katalogen `mcp/` är servern för assistenten. YOURLS kör den inte.
2. Aktivera **AI Connector** under Hantera tillägg.
3. Öppna adminsidan AI Connector. Lägg till minst en tillåten källa innan något tillägg installeras via API:t. Låt kravet på tagg eller commit vara på, och lämna grenar avstängda.
4. Kopiera signaturtoken under Verktyg. Lägg den i MCP-klienten som `YOURLS_SIGNATURE`, inte i tillägget.

`YOURLS_BASE_URL` är sajtens rot, till exempel `https://example.com/s`.

### Säkerhet, kort

API:t kan inte ändra listan över tillåtna källor, bekräftelseläget eller bekräftelsefrasen. Det görs bara av en inloggad administratör.

- Installation från GitHub kräver en tagg eller en commit på 40 tecken. Grenar som `main` nekas om källan inte uttryckligen tillåter dem.
- En källa kan kräva SHA-256 eller vara låst till en viss checksumma.
- Nedladdning sker över HTTPS, vägrar privata och länk-lokala adresser, och zip-filer kontrolleras mot sökvägsflykt och symboliska länkar.
- Standardläget för bekräftelse är en engångstoken. Första anropet ändrar ingenting. Frasläget kräver en fras som API:t aldrig skickar tillbaka. Avstängt läge skriver ändå till granskningsloggen.
- Varje installation, aktivering, avaktivering, borttagning och nekad begäran syns i granskningsloggen på adminsidan.
- AI Connector kan inte avinstallera sig själv via API:t.
- MCP-verktyg som ändrar data är märkta så att klienten kan kräva godkännande av en människa.

QR-koder i SVG fungerar utan GD. PNG kräver PHP-tillägget GD. Tillägget QR Styles (`plugin/qr-styles`) ger stilarna Enkel, Marin, Vinröd, Ljusblå och Rosé. Moduler, ögon och logotyp måste ha minst 7:1. Se den svenska delen i `plugin/qr-styles/README.md`.

### MCP-klient

Lokal stdio:

```bash
cd mcp && npm ci && npm run build
node dist/index.js
```

Miljövariabler: `YOURLS_BASE_URL` och `YOURLS_SIGNATURE`.

HTTP, för en klient som stöder Streamable HTTP:

```bash
AI_CONNECTOR_HTTP_PORT=8787 node dist/index.js --http
```

Servern lyssnar på `127.0.0.1` om du inte sätter `AI_CONNECTOR_HTTP_TOKEN`. Sätt den token, och lägg TLS framför, om servern ska nås utifrån.

### Begränsningar på webbhotell

Inget shell används. Installation kräver att tilläggsmappen är skrivbar, att PHP har `zip`, och att antingen `curl` eller `allow_url_fopen` kan hämta HTTPS. Vissa webbhotell blockerar utgående anrop. Då kan tillägg som redan ligger i `user/plugins` fortfarande aktiveras, men inte hämtas. Se `REPORT.md`.

## How AI was used

This project was built with heavy AI assistance, using Cursor cloud agents between November and December 2026. The exact model version for each change was not recorded. I (Joakim Uppsäll-Sjögren) decided what it should do, wrote the requirements, including the accessibility goals, and tested it on my own live YOURLS install. Most of the code, tests and documentation were written by the AI agents, which is why the commits are by `Cursor Agent`. Every change was checked against the automated tests before it was published.

If you find a bug or a security issue, please open an issue.
