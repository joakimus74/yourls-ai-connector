# Security

This plugin can install PHP on the YOURLS server. Treat the MCP process and the YOURLS signature token as admin credentials.

Installs are limited to an allowlist you edit in the admin page, not through the API. GitHub installs must name a release tag or a 40-character commit unless that entry says otherwise. Downloads are HTTPS only, refuse private and link-local addresses, and reject path traversal and symlinks. Plugin install, activate, deactivate, and uninstall use a one-time confirmation token by default. The audit log does not store the signature token or the confirmation phrase.

`YOURLS_SIGNATURE` belongs in the MCP client environment, not in this plugin. The default mode sends `sha256(timestamp + token)`. The HTTP transport listens on `127.0.0.1` unless `AI_CONNECTOR_HTTP_TOKEN` is set.

## Reporting

Describe a problem privately to the maintainer of the install. Do not open a public issue that includes a working exploit, a live token, or a recovery code.
