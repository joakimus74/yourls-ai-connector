# AI Connector for YOURLS

Upload this folder to `user/plugins/ai-connector`, then activate **AI Connector** under Manage Plugins. Open the AI Connector admin page and add an allowlist entry before any install is attempted.

The API cannot change the allowlist. Copy the signature token from the Tools page into your MCP client. Do not paste it into this plugin.

Full install steps, client examples, and the security model are in the repository README. A Swedish summary is at the bottom of that file.

This plugin is MIT licensed and does not need Composer on the server. `vendor/` is included on purpose. Direct web requests for this folder are denied by `.htaccess`; YOURLS loads the plugin from disk.
