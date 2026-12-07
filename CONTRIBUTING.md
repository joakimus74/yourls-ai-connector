# Contributing

Requirements: PHP 8.1 or newer. PHP 8.5 matches the reference host. Composer is only needed if you refresh `vendor/`. The published tree already includes `vendor/` when a library is required.

```bash
php tests/run.php
cd mcp && npm ci && npm test && npm run build
```

GitHub Actions runs the PHP file on PHP 8.1 and PHP 8.5, and runs the MCP tests on Node.js 22.

Do not add site-specific names, personal addresses, or live tokens. The author line stays “YOURLS AI Connector contributors”. Report a vulnerability privately. Do not open a public issue that includes a working exploit, a live token, or a recovery code.
