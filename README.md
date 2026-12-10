# YOURLS AI Connector

[![Listed in Awesome YOURLS!](https://img.shields.io/badge/Awesome-YOURLS-C5A3BE)](https://github.com/YOURLS/awesome-yourls/)

🇸🇪 [Svensk version längre ner](#svenska)

An open-source connector that lets an AI assistant manage a [YOURLS](https://yourls.org) install. It has two parts:

- a **YOURLS plugin** that adds the API actions core does not ship
- an **MCP server** (Model Context Protocol) with local stdio and remote Streamable HTTP

YOURLS core can shorten, expand, and report stats. It cannot update a destination, delete a keyword, search links, make a QR code, or manage plugins. This plugin adds those actions. The MCP server calls core and the plugin with the signature token from your Tools page. The token is read from the environment. It is not stored in the repository.

The project is general. Anyone who runs YOURLS can use it.

The plugin targets YOURLS 1.10.x on shared hosting: PHP 8.1 or newer (tested against the 1.10.6 image), Apache, no shell access, and a writable plugin directory. A reference shape for that environment is PHP 8.5 on Apache. Nothing here connects to a production server. Local testing uses Docker.

License: MIT, which is GPL-compatible with YOURLS. The vendored QR library is MIT as well. See `NOTICE` in the plugin folder. The author line on the plugins is “YOURLS AI Connector contributors”. Site-specific style packs are not in this repository. `php scripts/package-release.php` writes `dist/yourls-ai-connector-public.zip` from the public allowlist.

Requires YOURLS 1.10.5 or newer and PHP 8.1 or newer.

## Security model

Installing a plugin means running PHP as the web user. The controls are:

- **Allowlist.** Installs are refused unless the GitHub account, or the URL host and path prefix, was added on the admin page. The API cannot edit that list. The API also cannot change the confirmation mode or the confirmation phrase. Only a signed-in administrator can do that.
- **Pinned source.** GitHub installs must name a release tag or a 40-character commit. Branch names are refused unless that entry opts in. Branches such as `main` are refused unless the source explicitly allows them. An entry can require a SHA-256 checksum or pin one exact checksum.
- **Download checks.** HTTPS only, no private or link-local addresses, curl pinned to the resolved IP, redirects limited to the original host or GitHub's own download hosts, zip-slip and symlink rejection, and a size cap (8 MB download, 20 MB unpacked).
- **Confirmation.** Plugin install, activate, deactivate, and uninstall use token mode by default. The first call returns a one-time token and changes nothing. Phrase mode requires a phrase the API never returns. Off mode still writes the audit log.
- **Audit log.** Every attempt is stored in YOURLS options and shown on the admin page. That includes every install, activation, deactivation, removal, and denied request. Secrets are not stored.
- **Self-protection.** The API cannot deactivate or replace AI Connector. It cannot uninstall AI Connector either.
- **MCP annotations.** Mutating tools set `readOnlyHint: false`. Destructive tools also set `destructiveHint: true`, so a client can require a person's approval before the call. Tools that change data are marked so the client can require that approval.

Link edits are authorized by the signature token and by those annotations. They do not use the plugin confirmation step.

SVG QR codes work without GD. PNG requires the PHP GD extension. The QR Styles plugin (`plugin/qr-styles`) provides the styles Enkel, Marin, Vinröd, Ljusblå, and Rosé. Modules, eyes, and the logo must be at least 7:1. See the Swedish part of `plugin/qr-styles/README.md`.

Details and the test-only private-network switch are in [SECURITY.md](SECURITY.md).

## Install the plugin

1. Clone this repository into `user/plugins/yourls-ai-connector` on the YOURLS server. `plugin.php` is in the root of that folder. Upload the folder as it is. `vendor/` is already there and must be included, so the server does not need Composer. The `mcp/` directory is the server for the assistant. YOURLS does not run it.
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

On a private YOURLS install, open **Tools** and copy the signature token. Put it in the MCP client as `YOURLS_SIGNATURE`, not in the plugin.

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

This local stdio run is also documented. Environment variables: `YOURLS_BASE_URL` and `YOURLS_SIGNATURE`.

```bash
cd mcp && npm ci && npm run build
node dist/index.js
```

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

This shorter HTTP start is also documented:

```bash
AI_CONNECTOR_HTTP_PORT=8787 node dist/index.js --http
```

The server listens on `127.0.0.1` if you do not set `AI_CONNECTOR_HTTP_TOKEN`. Set that token, and put TLS in front, if the server should be reached from outside.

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

## Shared hosting limits

No shell is used. Installation requires that the plugin directory is writable, that PHP has `zip`, and that either `curl` or `allow_url_fopen` can fetch HTTPS. Some web hosts block outgoing requests. Then plugins that are already in `user/plugins` can still be activated, but not fetched. See `REPORT.md`.

## How AI was used

This project was built with heavy AI assistance, using Cursor cloud agents between November and December 2026. The exact model version for each change was not recorded. I (Joakim Uppsäll-Sjögren) decided what it should do, wrote the requirements, including the accessibility goals, and tested it on my own live YOURLS install. Most of the code, tests and documentation were written by the AI agents, which is why the commits are by `Cursor Agent`. Every change was checked against the automated tests before it was published.

If you find a bug or a security issue, please open an issue.

---

<a id="svenska"></a>

## Svenska

AI Connector låter en AI-assistent hantera en egen YOURLS-installation: korta länkar, statistik, QR-koder och tillägg. Det är öppen källkod. Det finns två delar:

- ett **YOURLS-tillägg** som lägger till de API-anrop som kärnan saknar
- en **MCP-server** (Model Context Protocol) med lokal stdio och Streamable HTTP på avstånd

YOURLS-kärnan kan korta länkar, expandera dem och visa statistik. Den kan inte ändra ett mål, radera ett nyckelord, söka länkar, göra en QR-kod eller hantera tillägg. Tillägget lägger till de anropen (ändra mål, radera, söka, QR, tilläggshantering). MCP-servern anropar kärnan och tillägget med signaturtoken från sidan Verktyg. Token läses från miljön. Den sparas inte i arkivet. En MCP-server anropar API:t, antingen lokalt via stdio eller på avstånd via Streamable HTTP.

Projektet är generellt och kan användas av vem som helst som kör YOURLS.

Tillägget är gjort för YOURLS 1.10.x på vanligt webbhotell: PHP 8.1 eller nyare (testat mot avbildningen 1.10.6), Apache, ingen shell och en skrivbar tilläggsmapp. En referens för den miljön är PHP 8.5 på Apache. Inget i det här arkivet ansluter till en skarp server. Lokala tester använder Docker.

Licensen är MIT, som är förenlig med YOURLS GPL-kompatibla licens. QR-biblioteket som följer med är också MIT. Se `NOTICE` i tilläggsmappen. Raderna för författare på tilläggen är “YOURLS AI Connector contributors”. Stilpaket för en enskild webbplats finns inte i det här arkivet. `php scripts/package-release.php` skriver `dist/yourls-ai-connector-public.zip` från den offentliga listan med tillåtna källor.

Kräver YOURLS 1.10.5 eller nyare och PHP 8.1 eller nyare.

### Säkerhetsmodell

Att installera ett tillägg betyder att PHP körs som webbserverns användare. Kontrollerna är:

- **Lista över tillåtna källor.** Installation nekas om inte GitHub-kontot, eller URL:ens värd och sökvägsprefix, har lagts till på adminsidan. API:t kan inte ändra listan över tillåtna källor, bekräftelseläget eller bekräftelsefrasen. Det görs bara av en inloggad administratör.
- **Fäst källa.** Installation från GitHub kräver en tagg eller en commit på 40 tecken. Grenar nekas om den källan inte väljer att tillåta dem. Grenar som `main` nekas om källan inte uttryckligen tillåter dem. En källa kan kräva SHA-256 eller vara låst till en viss checksumma.
- **Kontroll vid nedladdning.** Nedladdning sker över HTTPS, vägrar privata och länk-lokala adresser, och zip-filer kontrolleras mot sökvägsflykt och symboliska länkar. Curl är låst till den IP-adress som namnet pekade ut. Omdirigeringar begränsas till den ursprungliga värden eller GitHubs egna nedladdningsvärdar. Zip-slip avvisas. Storleksgränsen är 8 MB nedladdat och 20 MB uppackat.
- **Bekräftelse.** Standardläget för bekräftelse är en engångstoken. Första anropet ändrar ingenting. Frasläget kräver en fras som API:t aldrig skickar tillbaka. Avstängt läge skriver ändå till granskningsloggen. Installation, aktivering, avaktivering och borttagning av tillägg använder det här tokenläget som standard.
- **Granskningslogg.** Varje försök sparas i YOURLS options och visas på adminsidan. Varje installation, aktivering, avaktivering, borttagning och nekad begäran syns i granskningsloggen på adminsidan. Hemligheter sparas inte.
- **Skydd av sig själv.** API:t kan inte avaktivera eller ersätta AI Connector. AI Connector kan inte avinstallera sig själv via API:t.
- **MCP-märkning.** MCP-verktyg som ändrar data är märkta så att klienten kan kräva godkännande av en människa. Verktyg som ändrar data sätter `readOnlyHint: false`. Förstörande verktyg sätter också `destructiveHint: true`.

Länkändringar godkänns av signaturtoken och av de märkningarna. De använder inte tilläggets bekräftelsesteg.

QR-koder i SVG fungerar utan GD. PNG kräver PHP-tillägget GD. Tillägget QR Styles (`plugin/qr-styles`) ger stilarna Enkel, Marin, Vinröd, Ljusblå och Rosé. Moduler, ögon och logotyp måste ha minst 7:1. Se den svenska delen i `plugin/qr-styles/README.md`.

Detaljer och omkopplaren för privata nätverk, som bara finns för tester, finns i [SECURITY.md](SECURITY.md).

### Installera tillägget

1. Klona det här arkivet till `user/plugins/yourls-ai-connector` på YOURLS-servern. `plugin.php` ligger i roten. Ladda upp mappen som den är. Mappen `vendor/` ska följa med, så servern behöver inte Composer. Katalogen `mcp/` är servern för assistenten. YOURLS kör den inte.
2. I YOURLS, öppna **Hantera tillägg** och aktivera **AI Connector**.
3. Öppna adminsidan **AI Connector**.
4. Lägg till minst en tillåten källa innan något tillägg installeras via API:t. Låt kravet på tagg eller commit vara på, och lämna grenar avstängda.
5. Välj ett bekräftelseläge. Token är standard. Använd frasläge om personen måste skriva en hemlighet som assistenten inte redan har.

Adminsidan är på engelska. Den går att använda med tangentbord, fälten har etiketter, och den är satt för WCAG 2.2 AA med kontrastmål 7:1. Den fungerar utan JavaScript, utom att fokus flyttas till felöversikten efter en misslyckad sparning.

Direkta anrop till tilläggsmappen nekas av `.htaccess`. YOURLS läser in tillägget från disk.

### Uppgradera och avinstallera

Byt ut en tilläggsmapp för att uppgradera. `vendor/` ligger redan i mappen när tillägget har en sådan. Inställningar, passkeys, hashvärden för återställningskoder, teman och poster från länkkontroll ligger kvar i YOURLS-databasen. Att avaktivera eller avinstallera ett tillägg raderar dem inte. Om inloggning med lösenord var avstängd och tillägget Passkeys tas bort, fungerar lösenordsformuläret igen, eftersom filtret som gömmer det är borta. Medan det tillägget fortfarande är aktivt tvingar `define('YOURLS_PASSKEY_PASSWORD_LOGIN', true);` i `user/config.php` fram lösenordsformuläret.

### Cache

Cacha inte HTML från `yourls-loader.php` eller från admin. En cache som Varnish behåller en gammal sida, inklusive versionsnumret, tills den rensas. Versionsnumret är versionssträngen från YOURLS. Efter att du slår på Hide Version, eller efter att du ändrar förstasidan eller ett tema, rensa cachad HTML.

### Tillägg

- [AI Connector](plugin/ai-connector/README.md)
- [QR Styles](plugin/qr-styles/README.md)
- [Affiliate Switch](plugin/affiliate-switch/README.md)
- [Front Page & Themes](plugin/front-themes/README.md)
- [Passkeys](plugin/passkeys/README.md)
- [External sign-in](plugin/oidc-login/README.md)
- [Link check](plugin/link-checker/README.md)
- [Hide Version](plugin/hide-version/README.md)

### Signaturtoken

På en privat YOURLS-installation, öppna **Verktyg** och kopiera signaturtoken. Lägg den i MCP-klienten som `YOURLS_SIGNATURE`, inte i tillägget.

Ge den till MCP-servern som `YOURLS_SIGNATURE`. Standardläget skickar inte den token på nätverket. Varje anrop skickar:

- `timestamp` — aktuell Unix-tid
- `hash=sha256`
- `signature` — `sha256(timestamp + token)`

Det stämmer med YOURLS 1.10.5 och nyare, även 1.10.6. Klockan behöver ligga inom `YOURLS_NONCE_LIFE` (12 timmar som standard).

`YOURLS_SIGNATURE_MODE=static` skickar token som parametern `signature`. Använd det bara för en äldre YOURLS. `YOURLS_SIGNATURE_HASH=md5` finns av samma skäl och skriver en varning.

`YOURLS_BASE_URL` är sajtens rot, till exempel `https://example.com/s`, eller hela URL:en till `yourls-api.php`.

### MCP-klienter

Bygg servern en gång:

```bash
cd mcp
npm ci
npm run build
```

Node.js 20 eller nyare krävs.

Den här lokala stdio-körningen finns också beskriven. Miljövariabler: `YOURLS_BASE_URL` och `YOURLS_SIGNATURE`.

```bash
cd mcp && npm ci && npm run build
node dist/index.js
```

#### Cursor eller Claude Desktop, lokal stdio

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

Stdio är standard. `--stdio` godtas och gör samma sak.

#### Cursor, Claude eller en klient med Streamable HTTP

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

Den här kortare HTTP-starten finns också beskriven:

```bash
AI_CONNECTOR_HTTP_PORT=8787 node dist/index.js --http
```

Servern lyssnar på `127.0.0.1` om du inte sätter `AI_CONNECTOR_HTTP_TOKEN`. Sätt den token, och lägg TLS framför, om servern ska nås utifrån.

För en klient på avstånd, sätt `AI_CONNECTOR_HTTP_TOKEN` och lägg TLS framför processen. Servern vägrar lyssna på en adress som inte är loopback om den token saknas. Skicka `Authorization: Bearer <token>`. Svaren är enstaka JSON-dokument (`enableJsonResponse`). Det är läget för anrop och svar i Streamable HTTP, och det är lättare att proxya än en långlivad SSE-ström.

En hälsokontroll är `GET /health`. Den svarar `{"status":"ok"}` och inget om YOURLS-sajten.

### Verktyg

| Verktyg | Åtkomst | Vad det anropar |
| --- | --- | --- |
| `shorten_url` | skapar en länk | kärnans `shorturl` |
| `expand_url` | läser | kärnans `expand` |
| `update_url` | skriver över målet | tilläggets `update` |
| `delete_url` | raderar nyckelordet och klickloggen | tilläggets `delete` |
| `list_links` | läser, med sök | tilläggets `list` |
| `get_link_stats` | läser | kärnans `url-stats` |
| `get_global_stats` | läser | kärnans `db-stats` |
| `rank_links` | läser | kärnans `stats` (`top`, `bottom`, `last`, `rand`) |
| `get_version` | läser | kärnans `version` |
| `create_qr_code` | läser | tilläggets `qr`, stil från QR Styles när det tillägget är aktivt |
| `list_qr_styles`, `get_qr_style` | läser | QR Styles |
| `create_qr_style` | skapar en stil, nekas under 7:1 | QR Styles |
| `update_qr_style` | skriver över en egen stil, nekas under 7:1 | QR Styles |
| `delete_qr_style` | raderar en egen stil | QR Styles |
| `set_default_qr_style`, `set_link_qr_style` | väljer en stil | QR Styles |
| `get_affiliate_settings`, `list_affiliate_markets`, `list_affiliate_links` | läser | Affiliate Switch |
| `set_affiliate_settings`, `set_affiliate_market`, `set_link_affiliate` | ändrar, inte förstörande | Affiliate Switch |
| `list_themes`, `get_theme`, `get_front_page` | läser | Front Page & Themes |
| `install_theme` | skapar ett tema, nekas under 7:1 | Front Page & Themes |
| `activate_theme`, `set_front_page` | ändrar, inte förstörande | Front Page & Themes |
| `delete_theme` | raderar ett eget tema | Front Page & Themes |
| `list_passkeys` | läser | Passkeys |
| `rename_passkey`, `set_password_login` | ändrar, inte förstörande | Passkeys |
| `revoke_passkey`, `create_recovery_codes` | förstörande. Återställningskoder går som standard till en privat fil, inte till verktygets svar | Passkeys |
| `confirm_recovery_codes_saved` | raderar den tillfälliga filen och markerar satsen som sparad | Passkeys |
| `create_passkey_link` | en engångsadress för registrering | Passkeys |
| `list_oidc_providers`, `list_oidc_links` | läser, inga hemligheter | External sign-in |
| `add_oidc_allow`, `set_oidc_provider` | ändrar, inte förstörande | External sign-in |
| `unlink_oidc_identity`, `remove_oidc_allow` | förstörande, nekas om det tar bort sista sättet att logga in | External sign-in |
| `list_link_checks`, `get_link_status` | läser | Link check |
| `run_link_check`, `ignore_link_check` | ändrar, inte förstörande | Link check |
| `update_link_target`, `accept_link_redirect` | byter ut målet | Link check |
| `list_plugins` | läser | tilläggets `plugins` |
| `install_plugin` | förstörande | tilläggets `plugin-install` |
| `activate_plugin` | ändrar, idempotent | tilläggets `plugin-activate` |
| `deactivate_plugin` | förstörande, idempotent | tilläggets `plugin-deactivate` |
| `uninstall_plugin` | förstörande, idempotent | tilläggets `plugin-uninstall` |
| `discover_capabilities` | läser | tilläggets `capabilities` |
| `invoke_action` | räknas som förstörande | valfri API-åtgärd |

`create_qr_code` tar `format` (`svg` eller `png`), `scale`, `margin`, `ecc` och `style`. Tillägget [QR Styles](plugin/qr-styles/README.md) ger `plain`, `navy`, `wine`, `light-blue` och `rose`, och varje egen stil vars moduler, ögon och logotypfärger klarar en kontrastkontroll på 7:1. [Affiliate Switch](plugin/affiliate-switch/README.md) lägger till en valfri marknadsplatstagg och en reklammarkering. Se [docs/companion-plugins.md](docs/companion-plugins.md).

`discover_capabilities` listar kärnans åtgärder, tilläggets åtgärder och åtgärder som andra tillägg har registrerat, även sådant den här servern aldrig har hört talas om. Stdio laddar extra verktyg vid start. HTTP uppdaterar dem ungefär var 30:e sekund. `invoke_action` kan anropa en ny åtgärd direkt. Skicka argumenten som `arguments_json`.

Om ett tilläggsverktyg svarar `confirmation_required`, visa sammanfattningen för personen och anropa verktyget igen med `confirm_token` först när personen har godkänt. Hitta inte på en token. I frasläge, be personen skriva frasen och skicka `confirm_phrase`.

### Lokal YOURLS

```bash
docker compose up -d --build
```

Compose-filen bygger `docker/Dockerfile` ovanpå `yourls:1.10.6-apache` och lägger till tilläggen GD och Zip. Den oförändrade officiella avbildningen har inget av dem, så PNG-QR och installation av tillägg skulle misslyckas. Vanligt webbhotell har oftast båda.

- Admin: `http://localhost:8091/admin/`
- Användare: `admin`
- Lösenord: `adminpassword`

Aktivera **AI Connector** på tilläggssidan. Den här compose-filen slår inte på nedladdning från privata nätverk.

Integrationsstacken lägger till en fixtur-webbserver och är bara till för tester:

```bash
tests/integration/run.sh
```

### Tester

```bash
cd mcp && npm ci && npm test && npm run build
php tests/php/run.php
tests/integration/run.sh
```

PHP-kontrollerna täcker listan över tillåtna källor, checksummeregler, SSRF-adressregler, bekräftelsetoken och fraser, avvisning av zip-slip och symboliska länkar, QR-utdata (skannas med `zbarimg` när det är installerat), kontrastförhållanden i admin och etiketterna i adminformuläret. MCP-kontrollerna täcker signering av anrop, verktygsmärkning, stdio och Streamable HTTP mot en fejkad YOURLS. Docker-skriptet kör samma API mot YOURLS 1.10.6, inklusive en riktig installation från fixturservern och en följeslagaråtgärd som MCP-servern upptäcker.

GitHub Actions kör alla tre jobben. Se [REPORT.md](REPORT.md) för vad som täcks och vad vanligt webbhotell inte kan göra.

### Layout

```
plugin/ai-connector/     YOURLS plugin, upload this folder
mcp/                     TypeScript MCP server
tests/php/               plugin unit checks
tests/integration/       Docker checks
docs/companion-plugins.md
SECURITY.md
```

### Uppgradera och avinstallera

Byt ut den här katalogen, eller hämta senaste commit, för att uppgradera. När det här tillägget behöver ett bibliotek är `vendor/` redan med. Inställningarna ligger kvar i YOURLS-databasen. Att avaktivera eller radera tillägget raderar inte de inställningarna. Om inloggning med lösenord var avstängd, lägg `define('YOURLS_PASSKEY_PASSWORD_LOGIN', true);` i `user/config.php` innan du tar bort [Passkeys](https://github.com/joakimus74/yourls-passkeys), eller avaktivera det tillägget så kommer lösenordsformuläret tillbaka.

### Säkerhet

Det här tillägget kan installera PHP på YOURLS-servern. Behandla MCP-processen och YOURLS signaturtoken som administratörsuppgifter.

Installationer begränsas till en lista över tillåtna källor som du redigerar på adminsidan, inte via API:t. Installation från GitHub måste ange en tagg eller en commit på 40 tecken, om inte den källan säger något annat. Nedladdningar är bara HTTPS, nekar privata och länk-lokala adresser, och avvisar sökvägsflykt och symboliska länkar. Installation, aktivering, avaktivering och borttagning av tillägg använder en engångstoken för bekräftelse som standard. Granskningsloggen sparar inte signaturtoken eller bekräftelsefrasen.

`YOURLS_SIGNATURE` hör hemma i MCP-klientens miljö, inte i det här tillägget. Standardläget skickar `sha256(timestamp + token)`. HTTP-transporten lyssnar på `127.0.0.1` om inte `AI_CONNECTOR_HTTP_TOKEN` är satt.

Rapportera en sårbarhet privat till den som sköter installationen. Öppna inte en offentlig issue som innehåller ett fungerande utnyttjande, en token som används, eller en återställningskod. Se [SECURITY.md](SECURITY.md).

### Tillgänglighet

Sidor som det här tillägget ritar siktar på WCAG 2.2 AAA för kontrast, träffyta och tangentbord, och minst AA i övrigt. Text, knappar och länkar som det färgar har minst 7:1. Fokus är en kontur på 3 px. Knappar för åtgärder är minst 44 px på den korta sidan. Fel exponeras som alerts. Det här är inte ett certifikat för YOURLS adminsidor som tillägget inte har ändrat.

### Andra tillägg

- [QR Styles](https://github.com/joakimus74/yourls-qr-styles)
- [Affiliate Switch](https://github.com/joakimus74/yourls-affiliate-switch)
- [Front Page & Themes](https://github.com/joakimus74/yourls-front-themes)
- [Passkeys](https://github.com/joakimus74/yourls-passkeys)
- [External sign-in](https://github.com/joakimus74/yourls-oidc-login)
- [Link check](https://github.com/joakimus74/yourls-link-checker)
- [Hide Version](https://github.com/joakimus74/yourls-hide-version)

### Begränsningar på webbhotell

Inget shell används. Installation kräver att tilläggsmappen är skrivbar, att PHP har `zip`, och att antingen `curl` eller `allow_url_fopen` kan hämta HTTPS. Vissa webbhotell blockerar utgående anrop. Då kan tillägg som redan ligger i `user/plugins` fortfarande aktiveras, men inte hämtas. Se `REPORT.md`.

### Så användes AI

Det här projektet byggdes med mycket hjälp av AI, med Cursors molnagenter mellan november och december 2026. Exakt vilken modellversion som användes för varje ändring sparades inte. Jag (Joakim Uppsäll-Sjögren) bestämde vad det skulle göra, skrev kraven, bland annat målen för tillgänglighet, och testade det på min egen YOURLS-installation som är i drift. Det mesta av koden, testerna och dokumentationen skrevs av AI-agenterna. Därför står commitarna på `Cursor Agent`. Varje ändring kontrollerades mot de automatiska testerna innan den publicerades.

Om du hittar ett fel eller ett säkerhetsproblem, öppna gärna en issue.
