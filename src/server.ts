import { McpServer } from "@modelcontextprotocol/sdk/server/mcp.js";
import type { ToolAnnotations } from "@modelcontextprotocol/sdk/types.js";
import { z } from "zod";
import {
  RecoveryVaultError,
  confirmRecoveryFiles,
  parseImportArgv,
  publicDelivery,
  recoveryFingerprint,
  resolveRecoveryDir,
  runImport,
  vaultRecord,
  writeRecoveryFiles,
} from "./recovery-vault.js";
import { YourlsClient, type YourlsResult } from "./yourls-client.js";

const READ: ToolAnnotations = {
  readOnlyHint: true,
  destructiveHint: false,
  idempotentHint: true,
  openWorldHint: true,
};

const CREATE: ToolAnnotations = {
  readOnlyHint: false,
  destructiveHint: false,
  idempotentHint: false,
  openWorldHint: true,
};

const OVERWRITE: ToolAnnotations = {
  readOnlyHint: false,
  destructiveHint: true,
  idempotentHint: true,
  openWorldHint: true,
};

const INSTALL: ToolAnnotations = {
  readOnlyHint: false,
  destructiveHint: true,
  idempotentHint: false,
  openWorldHint: true,
};

const BUILTIN_ACTIONS = new Set([
  "shorturl",
  "expand",
  "url-stats",
  "stats",
  "db-stats",
  "version",
  "update",
  "delete",
  "list",
  "qr",
  "plugins",
  "plugin-install",
  "plugin-activate",
  "plugin-deactivate",
  "plugin-uninstall",
  "capabilities",
  "list-qr-styles",
  "get-qr-style",
  "create-qr-style",
  "update-qr-style",
  "delete-qr-style",
  "set-default-qr-style",
  "set-link-qr-style",
  "get-affiliate-settings",
  "set-affiliate-settings",
  "list-affiliate-markets",
  "set-affiliate-market",
  "list-affiliate-links",
  "set-link-affiliate",
  "list-themes",
  "get-theme",
  "install-theme",
  "activate-theme",
  "delete-theme",
  "get-front-page",
  "set-front-page",
  "list-passkeys",
  "revoke-passkey",
  "rename-passkey",
  "set-password-login",
  "create-recovery-codes",
  "confirm-recovery-saved",
  "create-passkey-link",
  "get-login-order",
  "set-login-order",
  "list-oidc-providers",
  "list-oidc-links",
  "unlink-oidc",
  "add-oidc-allow",
  "remove-oidc-allow",
  "set-oidc-provider",
  "run-link-check",
  "list-link-checks",
  "get-link-status",
  "ignore-link-check",
  "update-link-target",
  "accept-link-redirect",
]);

type ToolContent = { type: "text"; text: string };

export interface ToolResult {
  [key: string]: unknown;
  content: ToolContent[];
  isError?: boolean;
}

export async function buildServer(client: YourlsClient): Promise<McpServer> {
  const server = new McpServer({
    name: "yourls-ai-connector",
    title: "YOURLS AI Connector",
    version: "1.0.0",
    description:
      "Manage a YOURLS short-link install: shorten, expand, update, delete, search, stats, QR codes, and allowlisted plugin management.",
  });
  registerBuiltinTools(server, client);
  await registerExtensionTools(server, client);
  return server;
}

function registerBuiltinTools(server: McpServer, client: YourlsClient): void {
  server.registerTool(
    "shorten_url",
    {
      title: "Shorten URL",
      description:
        "Create a YOURLS short URL. Optional keyword and title. This creates a new public redirect and needs user approval.",
      inputSchema: {
        url: z.string().describe("Long http or https URL to shorten."),
        keyword: z.string().optional().describe("Custom keyword. Omit to let YOURLS choose one."),
        title: z.string().optional().describe("Link title. YOURLS fetches one when this is omitted."),
      },
      annotations: { ...CREATE, title: "Shorten URL" },
    },
    async (args) => run(client, "shorturl", args),
  );

  server.registerTool(
    "expand_url",
    {
      title: "Expand short URL",
      description: "Resolve a YOURLS keyword or short URL to its long URL and title. Read-only.",
      inputSchema: {
        shorturl: z.string().describe("Keyword, such as abc, or the full short URL."),
      },
      annotations: { ...READ, title: "Expand short URL" },
    },
    async ({ shorturl }) => run(client, "expand", { shorturl }),
  );

  server.registerTool(
    "update_url",
    {
      title: "Update short URL",
      description:
        "Replace the destination of an existing keyword. The previous destination is overwritten. Needs user approval.",
      inputSchema: {
        keyword: z.string().describe("Existing keyword."),
        url: z.string().describe("New http or https destination."),
        title: z.string().optional().describe("New title. The current title is kept when this is omitted."),
        newkeyword: z.string().optional().describe("Optional replacement keyword."),
      },
      annotations: { ...OVERWRITE, title: "Update short URL" },
    },
    async (args) => run(client, "update", args),
  );

  server.registerTool(
    "delete_url",
    {
      title: "Delete short URL",
      description: "Delete a keyword and its click log. This cannot be undone. Needs user approval.",
      inputSchema: {
        keyword: z.string().describe("Keyword to delete."),
      },
      annotations: { ...OVERWRITE, title: "Delete short URL" },
    },
    async ({ keyword }) => run(client, "delete", { keyword }),
  );

  server.registerTool(
    "list_links",
    {
      title: "List or search links",
      description: "Search keywords, long URLs, and titles, or list the newest links. Read-only. Requires the AI Connector plugin.",
      inputSchema: {
        search: z.string().optional().describe("Substring to match. Omit to list links."),
        limit: z.number().int().min(1).max(100).optional().describe("Page size. Default 20."),
        offset: z.number().int().min(0).max(10000).optional().describe("Rows to skip."),
        sort: z.enum(["newest", "oldest", "clicks", "keyword"]).optional(),
      },
      annotations: { ...READ, title: "List or search links" },
    },
    async (args) => run(client, "list", args),
  );

  server.registerTool(
    "get_link_stats",
    {
      title: "Link stats",
      description: "Clicks and metadata for one short URL. Read-only.",
      inputSchema: {
        shorturl: z.string().describe("Keyword or full short URL."),
      },
      annotations: { ...READ, title: "Link stats" },
    },
    async ({ shorturl }) => run(client, "url-stats", { shorturl }),
  );

  server.registerTool(
    "get_global_stats",
    {
      title: "Global stats",
      description: "Total number of links and total clicks in this YOURLS install. Read-only.",
      inputSchema: {},
      annotations: { ...READ, title: "Global stats" },
    },
    async () => run(client, "db-stats", {}),
  );

  server.registerTool(
    "rank_links",
    {
      title: "Rank links",
      description: "YOURLS core stats: top, bottom, newest, or random links. Read-only.",
      inputSchema: {
        filter: z.enum(["top", "bottom", "rand", "last"]).optional().describe("Default is top."),
        limit: z.number().int().min(1).max(100).optional(),
      },
      annotations: { ...READ, title: "Rank links" },
    },
    async (args) => run(client, "stats", args),
  );

  server.registerTool(
    "create_qr_code",
    {
      title: "Create QR code",
      description:
        "Build a QR code for an existing short URL. SVG works everywhere; PNG needs GD. style names come from list_qr_styles. If style is omitted, the QR Styles plugin uses the link's style, then its default style. Plain leaves the code black on white. Read-only.",
      inputSchema: {
        keyword: z.string().describe("Existing keyword."),
        format: z.enum(["svg", "png"]).optional().describe("Default svg."),
        style: z.string().optional().describe("Style id from list_qr_styles, such as plain, navy, wine, light-blue, or rose."),
        scale: z.number().int().min(1).max(12).optional(),
        margin: z.number().int().min(2).max(8).optional().describe("Quiet zone in modules. Default 4."),
        ecc: z.enum(["L", "M", "Q", "H"]).optional().describe("Error correction. Default M."),
      },
      annotations: { ...READ, title: "Create QR code" },
    },
    async ({ format, ...rest }) => run(client, "qr", { ...rest, image: format }),
  );

  registerQrStyleTools(server, client);
  registerAffiliateTools(server, client);
  registerFrontTools(server, client);
  registerPasskeyTools(server, client);
  registerOidcTools(server, client);
  registerLinkTools(server, client);

  server.registerTool(
    "list_plugins",
    {
      title: "List plugins",
      description: "List installed YOURLS plugins and whether each one is active. Read-only.",
      inputSchema: {},
      annotations: { ...READ, title: "List plugins" },
    },
    async () => run(client, "plugins", {}),
  );

  server.registerTool(
    "install_plugin",
    {
      title: "Install plugin",
      description:
        "Install a plugin zip from an allowlisted GitHub repository or URL. Refused for any other source. If the response message is confirmation_required, show the summary to the user and call this tool again with confirm_token only after they approve. Do not invent a token or a confirmation phrase.",
      inputSchema: {
        source: z.string().describe("GitHub owner/repo, a GitHub URL, or an allowlisted https URL."),
        ref: z.string().optional().describe("Release tag or 40-character commit. Required for GitHub unless the URL already pins one."),
        checksum: z.string().optional().describe("SHA-256 hex of the zip."),
        folder: z.string().optional().describe("Destination folder. Cannot be ai-connector."),
        activate: z.boolean().optional().describe("Activate after a successful install."),
        upgrade: z.boolean().optional().describe("Replace an existing folder."),
        confirm_token: z.string().optional().describe("Token from a confirmation_required response."),
        confirm_phrase: z.string().optional().describe("Phrase the user typed. The API never reveals it."),
      },
      annotations: { ...INSTALL, title: "Install plugin" },
    },
    async (args) => run(client, "plugin-install", args),
  );

  server.registerTool(
    "activate_plugin",
    {
      title: "Activate plugin",
      description:
        "Activate an installed plugin folder. Needs user approval. If confirmation_required is returned, ask the user and retry with confirm_token.",
      inputSchema: {
        plugin: z.string().describe("Plugin folder name."),
        confirm_token: z.string().optional(),
        confirm_phrase: z.string().optional(),
      },
      annotations: {
        readOnlyHint: false,
        destructiveHint: false,
        idempotentHint: true,
        openWorldHint: true,
        title: "Activate plugin",
      },
    },
    async (args) => run(client, "plugin-activate", args),
  );

  server.registerTool(
    "deactivate_plugin",
    {
      title: "Deactivate plugin",
      description:
        "Deactivate an installed plugin. AI Connector cannot deactivate itself through the API. Needs user approval.",
      inputSchema: {
        plugin: z.string().describe("Plugin folder name."),
        confirm_token: z.string().optional(),
        confirm_phrase: z.string().optional(),
      },
      annotations: { ...OVERWRITE, title: "Deactivate plugin" },
    },
    async (args) => run(client, "plugin-deactivate", args),
  );

  server.registerTool(
    "uninstall_plugin",
    {
      title: "Uninstall plugin",
      description:
        "Deactivate and delete a plugin folder. This cannot be undone. AI Connector cannot uninstall itself. Needs user approval.",
      inputSchema: {
        plugin: z.string().describe("Plugin folder name."),
        confirm_token: z.string().optional(),
        confirm_phrase: z.string().optional(),
      },
      annotations: { ...OVERWRITE, title: "Uninstall plugin" },
    },
    async (args) => run(client, "plugin-uninstall", args),
  );

  server.registerTool(
    "get_version",
    {
      title: "YOURLS version",
      description: "Read the YOURLS version. Read-only.",
      inputSchema: {},
      annotations: { ...READ, title: "YOURLS version" },
    },
    async () => run(client, "version", {}),
  );

  server.registerTool(
    "discover_capabilities",
    {
      title: "Discover capabilities",
      description:
        "List core actions, AI Connector actions, and actions added by companion plugins, plus QR styles and installer limits. Read-only. Call this before invoke_action when a task does not match a built-in tool.",
      inputSchema: {},
      annotations: { ...READ, title: "Discover capabilities" },
    },
    async () => {
      const result = await run(client, "capabilities", {});
      if (result.isError) {
        return result;
      }
      const parsed = JSON.parse(result.content[0]?.text ?? "{}") as Record<string, unknown>;
      parsed.configured_site = client.siteHost();
      parsed.extension_hint =
        "Companion plugins that register api_action_* show up here. A stdio process loads extra tools at startup; invoke_action can call a newly registered action immediately.";
      return textResult(parsed, false);
    },
  );

  server.registerTool(
    "invoke_action",
    {
      title: "Invoke YOURLS action",
      description:
        "Call any YOURLS API action, including actions added later by companion plugins. Treat this as destructive: it can change the install. Prefer a specific tool when one exists. Pass arguments_json as a JSON object. Honour confirmation_required the same way as install_plugin.",
      inputSchema: {
        action: z.string().describe("API action name, for example affiliate-route."),
        arguments_json: z.string().optional().describe("JSON object of action arguments."),
        confirm_token: z.string().optional(),
        confirm_phrase: z.string().optional(),
      },
      annotations: { ...INSTALL, title: "Invoke YOURLS action" },
    },
    async ({ action, arguments_json, confirm_token, confirm_phrase }) => {
      if (!/^[a-z0-9][a-z0-9_-]{0,60}$/.test(action)) {
        return textResult({ message: "The action name is not valid." }, true);
      }
      let extra: Record<string, string> = {};
      if (arguments_json) {
        try {
          const parsed = JSON.parse(arguments_json) as unknown;
          if (!parsed || typeof parsed !== "object" || Array.isArray(parsed)) {
            return textResult({ message: "arguments_json must be a JSON object." }, true);
          }
          for (const [key, value] of Object.entries(parsed)) {
            if (typeof value === "string" || typeof value === "number" || typeof value === "boolean") {
              extra[key] = typeof value === "boolean" ? (value ? "1" : "0") : String(value);
            }
          }
        } catch {
          return textResult({ message: "arguments_json is not valid JSON." }, true);
        }
      }
      if (action === "create-recovery-codes") {
        return createRecoveryCodes(client, extra.output, process.env);
      }
      if (action === "confirm-recovery-saved") {
        return confirmRecoverySaved(client, extra.fingerprint ?? "", process.env);
      }
      return run(client, action, { ...extra, confirm_token, confirm_phrase });
    },
  );
}

function registerQrStyleTools(server: McpServer, client: YourlsClient): void {
  const colors = {
    name: z.string().describe("Style id. Letters, numbers, and hyphens."),
    label: z.string().describe("Name shown to people."),
    module: z.string().describe("Module colour as hex, such as #1b365d."),
    background: z.string().describe("Background colour as hex."),
    eye: z.string().optional().describe("Finder eye colour. Defaults to the module colour."),
    shape: z.enum(["square", "rounded", "dot"]).optional(),
    margin: z.number().int().min(2).max(8).optional().describe("Quiet zone in modules."),
    description: z.string().optional(),
    logo_svg: z.string().optional().describe("Optional centre logo as SVG. Scripts are stripped. A logo forces error correction H."),
  };
  server.registerTool(
    "list_qr_styles",
    {
      title: "List QR styles",
      description: "List built-in and custom QR styles, with contrast ratios. Read-only.",
      inputSchema: {},
      annotations: { ...READ, title: "List QR styles" },
    },
    async () => run(client, "list-qr-styles", {}),
  );
  server.registerTool(
    "get_qr_style",
    {
      title: "Get QR style",
      description: "Read one QR style, including whether its contrast is at least 7:1. Read-only.",
      inputSchema: { name: z.string() },
      annotations: { ...READ, title: "Get QR style" },
    },
    async ({ name }) => run(client, "get-qr-style", { name }),
  );
  server.registerTool(
    "create_qr_style",
    {
      title: "Create QR style",
      description: "Create a custom QR style. The plugin refuses to save it when module, eye, or logo contrast against the background is below 7:1.",
      inputSchema: colors,
      annotations: { ...CREATE, title: "Create QR style" },
    },
    async (args) => run(client, "create-qr-style", args),
  );
  server.registerTool(
    "update_qr_style",
    {
      title: "Update QR style",
      description: "Replace a custom QR style. Built-in colours cannot be changed. Contrast below 7:1 is refused, including a logo colour. Sending logo_svg to a built-in style replaces only its logo.",
      inputSchema: colors,
      annotations: { ...OVERWRITE, title: "Update QR style" },
    },
    async (args) => run(client, "update-qr-style", args),
  );
  server.registerTool(
    "delete_qr_style",
    {
      title: "Delete QR style",
      description: "Delete a custom QR style. Built-in styles cannot be deleted.",
      inputSchema: { name: z.string() },
      annotations: { ...OVERWRITE, title: "Delete QR style" },
    },
    async ({ name }) => run(client, "delete-qr-style", { name }),
  );
  server.registerTool(
    "set_default_qr_style",
    {
      title: "Set default QR style",
      description: "Set the style used when a short link has no style of its own. Plain keeps codes black on white.",
      inputSchema: { name: z.string() },
      annotations: {
        readOnlyHint: false,
        destructiveHint: false,
        idempotentHint: true,
        openWorldHint: true,
        title: "Set default QR style",
      },
    },
    async ({ name }) => run(client, "set-default-qr-style", { name }),
  );
  server.registerTool(
    "set_link_qr_style",
    {
      title: "Set link QR style",
      description: "Choose the QR style for one keyword. Send an empty style to clear it and fall back to the default.",
      inputSchema: {
        keyword: z.string(),
        style: z.string().optional().describe("Style id, or empty to clear."),
      },
      annotations: {
        readOnlyHint: false,
        destructiveHint: false,
        idempotentHint: true,
        openWorldHint: true,
        title: "Set link QR style",
      },
    },
    async (args) => run(client, "set-link-qr-style", args),
  );
}

function registerAffiliateTools(server: McpServer, client: YourlsClient): void {
  const setting = {
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: true,
  } as const;
  server.registerTool(
    "get_affiliate_settings",
    {
      title: "Get affiliate settings",
      description: "Read disclosure mode, texts, theme, and the public disclosure page URL. Read-only.",
      inputSchema: {},
      annotations: { ...READ, title: "Get affiliate settings" },
    },
    async () => run(client, "get-affiliate-settings", {}),
  );
  server.registerTool(
    "set_affiliate_settings",
    {
      title: "Set affiliate settings",
      description:
        "Change disclosure mode (never, always, or first), locale switching, theme, or texts. Automatic continuation is off unless auto_seconds is between 5 and 30, and it can be paused. Needs user approval.",
      inputSchema: {
        mode: z.enum(["never", "always", "first"]).optional(),
        auto_seconds: z.number().int().min(0).max(30).optional().describe("0 off, or 5 to 30."),
        locale_switch: z.enum(["0", "1"]).optional().describe("1 switches an Amazon product using Accept-Language."),
        theme: z.string().optional().describe("Theme id. Neutral is the public default."),
        logo_svg: z.string().optional().describe("Optional logo SVG. Scripts are removed."),
        texts_json: z.string().optional().describe("JSON object with sv and en copy."),
      },
      annotations: { ...setting, title: "Set affiliate settings" },
    },
    async (args) => run(client, "set-affiliate-settings", args),
  );
  server.registerTool(
    "list_affiliate_markets",
    {
      title: "List affiliate marketplaces",
      description: "List marketplaces and the affiliate tag configured for each. Read-only.",
      inputSchema: {},
      annotations: { ...READ, title: "List affiliate marketplaces" },
    },
    async () => run(client, "list-affiliate-markets", {}),
  );
  server.registerTool(
    "set_affiliate_market",
    {
      title: "Set affiliate marketplace",
      description:
        "Set the affiliate tag for a marketplace such as amazon-se, amazon-com, or amazon-de. Send hosts to add a custom marketplace. A template must be https and contain {url} and {tag}. Needs user approval.",
      inputSchema: {
        id: z.string().describe("Marketplace id."),
        tag: z.string().optional().describe("Affiliate tag. Empty clears it."),
        hosts: z.string().optional().describe("Comma-separated hosts for a custom marketplace."),
        label: z.string().optional(),
        mode: z.enum(["param", "template"]).optional(),
        tag_param: z.string().optional(),
        template: z.string().optional(),
        locale: z.string().optional(),
      },
      annotations: { ...setting, title: "Set affiliate marketplace" },
    },
    async (args) => run(client, "set-affiliate-market", args),
  );
  server.registerTool(
    "list_affiliate_links",
    {
      title: "List affiliate links",
      description: "List keywords that add an affiliate tag. Tagging is off until a keyword is enabled. Read-only.",
      inputSchema: {},
      annotations: { ...READ, title: "List affiliate links" },
    },
    async () => run(client, "list-affiliate-links", {}),
  );
  server.registerTool(
    "set_link_affiliate",
    {
      title: "Set link affiliate",
      description: "Turn affiliate tagging on or off for one existing keyword. The default for every link is off. Needs user approval.",
      inputSchema: {
        keyword: z.string().describe("Existing keyword."),
        enabled: z.enum(["0", "1"]).optional().describe("1 on, 0 off. Default 1."),
      },
      annotations: { ...setting, title: "Set link affiliate" },
    },
    async (args) => run(client, "set-link-affiliate", args),
  );
}

function registerFrontTools(server: McpServer, client: YourlsClient): void {
  const setting = {
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: true,
  } as const;
  server.registerTool(
    "list_themes",
    {
      title: "List themes",
      description: "List front-page themes and their contrast ratios. Read-only.",
      inputSchema: {},
      annotations: { ...READ, title: "List themes" },
    },
    async () => run(client, "list-themes", {}),
  );
  server.registerTool(
    "get_theme",
    {
      title: "Get theme",
      description: "Read one theme, including whether its text contrast is at least 7:1. Read-only.",
      inputSchema: { id: z.string() },
      annotations: { ...READ, title: "Get theme" },
    },
    async ({ id }) => run(client, "get-theme", { id }),
  );
  server.registerTool(
    "install_theme",
    {
      title: "Install theme",
      description: "Save a theme from manifest_json. Refused when text, button, or link contrast is below 7:1. Needs user approval.",
      inputSchema: {
        id: z.string().optional(),
        name: z.string().optional(),
        manifest_json: z.string().describe("JSON theme manifest with a colors object."),
        css: z.string().optional().describe("Optional extra CSS. Remote imports are removed."),
        logo_svg: z.string().optional(),
      },
      annotations: { ...CREATE, title: "Install theme" },
    },
    async (args) => run(client, "install-theme", args),
  );
  server.registerTool(
    "activate_theme",
    {
      title: "Activate theme",
      description: "Use a theme for the front page and the login page. Refused below 7:1. Needs user approval.",
      inputSchema: { id: z.string() },
      annotations: { ...setting, title: "Activate theme" },
    },
    async ({ id }) => run(client, "activate-theme", { id }),
  );
  server.registerTool(
    "delete_theme",
    {
      title: "Delete theme",
      description: "Delete a custom theme. Built-in themes cannot be deleted.",
      inputSchema: { id: z.string() },
      annotations: { ...OVERWRITE, title: "Delete theme" },
    },
    async ({ id }) => run(client, "delete-theme", { id }),
  );
  server.registerTool(
    "get_front_page",
    {
      title: "Get front page",
      description: "Read the public front page settings. Read-only.",
      inputSchema: {},
      annotations: { ...READ, title: "Get front page" },
    },
    async () => run(client, "get-front-page", {}),
  );
  server.registerTool(
    "set_front_page",
    {
      title: "Set front page",
      description: "Change the front page text, links, shorten form, or https redirect. The shorten form stays off unless shorten is users. Needs user approval.",
      inputSchema: {
        mode: z.enum(["page", "redirect"]).optional(),
        redirect_url: z.string().optional(),
        shorten: z.enum(["off", "users"]).optional(),
        texts_json: z.string().optional(),
        links_json: z.string().optional(),
      },
      annotations: { ...setting, title: "Set front page" },
    },
    async (args) => run(client, "set-front-page", args),
  );
}

function registerPasskeyTools(server: McpServer, client: YourlsClient): void {
  const setting = {
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: true,
  } as const;
  server.registerTool(
    "list_passkeys",
    {
      title: "List passkeys",
      description: "List passkeys for the signed-in account. Includes whether the current recovery set is marked as saved in a vault. Recovery codes are not included. Read-only.",
      inputSchema: {},
      annotations: { ...READ, title: "List passkeys" },
    },
    async () => run(client, "list-passkeys", {}),
  );
  server.registerTool(
    "revoke_passkey",
    {
      title: "Revoke passkey",
      description: "Revoke one passkey. Refused when it is the last passkey and password sign-in is off.",
      inputSchema: { id: z.string().describe("Passkey id from list_passkeys.") },
      annotations: { ...OVERWRITE, title: "Revoke passkey" },
    },
    async ({ id }) => run(client, "revoke-passkey", { id }),
  );
  server.registerTool(
    "rename_passkey",
    {
      title: "Rename passkey",
      description: "Rename one passkey. Needs user approval.",
      inputSchema: { id: z.string(), name: z.string() },
      annotations: { ...setting, title: "Rename passkey" },
    },
    async (args) => run(client, "rename-passkey", args),
  );
  server.registerTool(
    "set_password_login",
    {
      title: "Set password login",
      description:
        "Turn the normal password form on or off. It cannot be turned off until a passkey or a linked external identity exists. A config.php constant can force it back on. Needs user approval.",
      inputSchema: { enabled: z.enum(["0", "1"]).describe("1 keeps password sign-in. 0 turns it off.") },
      annotations: { ...setting, title: "Set password login" },
    },
    async ({ enabled }) => run(client, "set-password-login", { enabled }),
  );
  server.registerTool(
    "create_recovery_codes",
    {
      title: "Create recovery codes",
      description:
        "Replace recovery codes. The default output is file: codes are written to a mode 0600 JSON file on the connector host, and this result contains only the path, count, and fingerprint. Import that file into a password manager or the agent vault. Never read the file into the chat, and never echo, quote, or paraphrase the codes. Then call confirm_recovery_codes_saved. output=vault also writes a 1Password CSV and a Bitwarden JSON file. output=inline puts the codes in this result and therefore in the transcript; do not use it. Previous codes stop working.",
      inputSchema: {
        output: z
          .enum(["inline", "file", "vault"])
          .optional()
          .describe("file is the default. vault adds 1Password and Bitwarden files. inline returns the codes and must not be used."),
      },
      annotations: { ...OVERWRITE, title: "Create recovery codes" },
    },
    async ({ output }) => createRecoveryCodes(client, output, process.env),
  );
  server.registerTool(
    "confirm_recovery_codes_saved",
    {
      title: "Confirm recovery codes saved",
      description:
        "Call this only after the recovery file is stored in a vault. It deletes the temporary file and marks the set as saved. Pass the fingerprint from create_recovery_codes, never the codes. Safe to call again for the same set.",
      inputSchema: {
        fingerprint: z.string().describe("Fingerprint from create_recovery_codes. This is not a recovery code."),
      },
      annotations: { ...setting, title: "Confirm recovery codes saved" },
    },
    async ({ fingerprint }) => confirmRecoverySaved(client, fingerprint, process.env),
  );
  server.registerTool(
    "create_passkey_link",
    {
      title: "Create passkey link",
      description: "Return a one-time browser link for registering a passkey. The link is shown only once and expires in 15 minutes. Needs user approval.",
      inputSchema: {},
      annotations: { ...CREATE, title: "Create passkey link" },
    },
    async () => run(client, "create-passkey-link", {}),
  );
  server.registerTool(
    "get_login_order",
    {
      title: "Get login order",
      description: "Read the login page order. Passkey is first unless an admin changed it. Read-only.",
      inputSchema: {},
      annotations: { ...READ, title: "Get login order" },
    },
    async () => run(client, "get-login-order", {}),
  );
  server.registerTool(
    "set_login_order",
    {
      title: "Set login order",
      description:
        "Set the login page order. Pass passkey, external, and password once each. The default is passkey, then external accounts, then the password form. Needs user approval.",
      inputSchema: {
        order: z.string().describe("Comma-separated order, for example passkey,external,password."),
      },
      annotations: { ...setting, title: "Set login order" },
    },
    async ({ order }) => run(client, "set-login-order", { order }),
  );
}

function registerOidcTools(server: McpServer, client: YourlsClient): void {
  const setting = {
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: true,
  } as const;
  server.registerTool(
    "list_oidc_providers",
    {
      title: "List external providers",
      description: "List Google, Microsoft, Apple, GitHub, and custom providers, whether each is configured, and the redirect URI. Secrets are not included. Read-only.",
      inputSchema: {},
      annotations: { ...READ, title: "List external providers" },
    },
    async () => run(client, "list-oidc-providers", {}),
  );
  server.registerTool(
    "list_oidc_links",
    {
      title: "List linked identities",
      description: "List external identities linked to YOURLS users. Read-only.",
      inputSchema: {},
      annotations: { ...READ, title: "List linked identities" },
    },
    async () => run(client, "list-oidc-links", {}),
  );
  server.registerTool(
    "unlink_oidc_identity",
    {
      title: "Unlink identity",
      description: "Unlink one external identity. Refused when that would remove the last way to sign in.",
      inputSchema: { id: z.string().describe("Link id from list_oidc_links.") },
      annotations: { ...OVERWRITE, title: "Unlink identity" },
    },
    async ({ id }) => run(client, "unlink-oidc", { id }),
  );
  server.registerTool(
    "add_oidc_allow",
    {
      title: "Add allowlist entry",
      description: "Allow a provider subject, or a verified email, to sign in as an existing YOURLS user. Unverified email is never accepted. Needs user approval.",
      inputSchema: {
        provider: z.string(),
        user: z.string().describe("Existing YOURLS username. This does not create a user."),
        subject: z.string().optional(),
        email: z.string().optional().describe("Used only when the provider says the email is verified."),
      },
      annotations: { ...setting, idempotentHint: false, title: "Add allowlist entry" },
    },
    async (args) => run(client, "add-oidc-allow", args),
  );
  server.registerTool(
    "remove_oidc_allow",
    {
      title: "Remove allowlist entry",
      description: "Remove one allowlist entry. Refused when that would remove the last way to sign in.",
      inputSchema: { id: z.string() },
      annotations: { ...OVERWRITE, title: "Remove allowlist entry" },
    },
    async ({ id }) => run(client, "remove-oidc-allow", { id }),
  );
  server.registerTool(
    "set_oidc_provider",
    {
      title: "Enable or disable a provider",
      description:
        "Turn a provider on or off. It cannot be enabled until its secret is configured, and it cannot be disabled when that would lock the admin out. Needs user approval.",
      inputSchema: {
        provider: z.string(),
        enabled: z.enum(["0", "1"]),
      },
      annotations: { ...setting, title: "Enable or disable a provider" },
    },
    async ({ provider, enabled }) => run(client, "set-oidc-provider", { provider, enabled }),
  );
}

function registerLinkTools(server: McpServer, client: YourlsClient): void {
  const setting = {
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: true,
  } as const;
  server.registerTool(
    "run_link_check",
    {
      title: "Run link check",
      description: "Check one short link, or the next batch when keyword is omitted. A full run resumes across calls. Needs user approval.",
      inputSchema: { keyword: z.string().optional().describe("Short keyword. Omit to check the next batch.") },
      annotations: { ...setting, idempotentHint: false, title: "Run link check" },
    },
    async ({ keyword }) => run(client, "run-link-check", { keyword }),
  );
  server.registerTool(
    "list_link_checks",
    {
      title: "List link checks",
      description: "List link check results. Use status broken, redirected, or unverified for the main queues. Read-only.",
      inputSchema: { status: z.string().optional() },
      annotations: { ...READ, title: "List link checks" },
    },
    async ({ status }) => run(client, "list-link-checks", { status }),
  );
  server.registerTool(
    "get_link_status",
    {
      title: "Get link status",
      description: "Read the stored check for one short link. Read-only.",
      inputSchema: { keyword: z.string() },
      annotations: { ...READ, title: "Get link status" },
    },
    async ({ keyword }) => run(client, "get-link-status", { keyword }),
  );
  server.registerTool(
    "ignore_link_check",
    {
      title: "Ignore link check",
      description: "Ignore a short link, or set ignored to 0 to check it again. Needs user approval.",
      inputSchema: {
        keyword: z.string(),
        ignored: z.enum(["0", "1"]).describe("1 ignores the link. 0 checks it again."),
      },
      annotations: { ...setting, title: "Ignore link check" },
    },
    async (args) => run(client, "ignore-link-check", args),
  );
  server.registerTool(
    "update_link_target",
    {
      title: "Update link target",
      description: "Replace the target URL of a short link. This changes where the short link sends people and needs approval.",
      inputSchema: { keyword: z.string(), url: z.string().describe("New public http or https URL.") },
      annotations: { ...OVERWRITE, idempotentHint: false, title: "Update link target" },
    },
    async (args) => run(client, "update-link-target", args),
  );
  server.registerTool(
    "accept_link_redirect",
    {
      title: "Accept permanent redirect",
      description: "Replace the target with the stored permanent final URL. This changes where the short link sends people and needs approval.",
      inputSchema: { keyword: z.string() },
      annotations: { ...OVERWRITE, idempotentHint: false, title: "Accept permanent redirect" },
    },
    async ({ keyword }) => run(client, "accept-link-redirect", { keyword }),
  );
}

async function registerExtensionTools(server: McpServer, client: YourlsClient): Promise<void> {
  const capabilities = await client.capabilities();
  const actions = Array.isArray(capabilities?.actions) ? capabilities.actions : [];
  const used = new Set<string>();
  for (const entry of actions) {
    if (!isRecord(entry) || typeof entry.name !== "string" || BUILTIN_ACTIONS.has(entry.name)) {
      continue;
    }
    if (entry.source === "core" || entry.source === "ai-connector") {
      continue;
    }
    const toolName = uniqueName(extensionToolName(entry.name), used);
    const mutating = entry.mutating !== false;
    const shape: Record<string, z.ZodTypeAny> = {};
    const params = Array.isArray(entry.params) ? entry.params : [];
    for (const param of params) {
      if (!isRecord(param) || typeof param.name !== "string" || !/^[a-zA-Z_][a-zA-Z0-9_-]{0,40}$/.test(param.name)) {
        continue;
      }
      let field: z.ZodTypeAny =
        param.type === "number" ? z.number() : param.type === "boolean" ? z.boolean() : z.string();
      if (typeof param.description === "string" && param.description !== "") {
        field = field.describe(param.description);
      }
      if (param.required !== true) {
        field = field.optional();
      }
      shape[param.name] = field;
    }
    if (params.length === 0) {
      shape.arguments_json = z.string().optional().describe("JSON object of arguments. The plugin did not describe its parameters.");
    }
    shape.confirm_token = z.string().optional();
    shape.confirm_phrase = z.string().optional();
    const actionName = entry.name;
    const description =
      (typeof entry.description === "string" && entry.description !== ""
        ? entry.description
        : `Companion action ${actionName}.`) +
      " Registered by a YOURLS plugin. If confirmation_required is returned, ask the user before retrying.";
    server.registerTool(
      toolName,
      {
        title: typeof entry.title === "string" ? entry.title : actionName,
        description,
        inputSchema: shape,
        annotations: {
          title: typeof entry.title === "string" ? entry.title : actionName,
          readOnlyHint: !mutating,
          destructiveHint: mutating && entry.destructive !== false,
          idempotentHint: entry.idempotent === true,
          openWorldHint: true,
        },
      },
      async (args: Record<string, unknown>) => {
        const flat: Record<string, string | number | boolean | undefined> = {};
        for (const [key, value] of Object.entries(args)) {
          if (key === "arguments_json" && typeof value === "string" && value !== "") {
            const parsed = JSON.parse(value) as Record<string, unknown>;
            for (const [inner, innerValue] of Object.entries(parsed)) {
              if (typeof innerValue === "string" || typeof innerValue === "number" || typeof innerValue === "boolean") {
                flat[inner] = innerValue;
              }
            }
            continue;
          }
          if (typeof value === "string" || typeof value === "number" || typeof value === "boolean") {
            flat[key] = value;
          }
        }
        return run(client, actionName, flat);
      },
    );
  }
}

function extensionToolName(action: string): string {
  const cleaned = action.replace(/[^a-zA-Z0-9_]/g, "_").replace(/^_+/, "") || "action";
  return `ext_${cleaned}`.slice(0, 64);
}

function uniqueName(name: string, used: Set<string>): string {
  let candidate = name;
  let suffix = 2;
  while (used.has(candidate)) {
    candidate = `${name.slice(0, 60)}_${suffix}`;
    suffix += 1;
  }
  used.add(candidate);
  return candidate;
}

async function createRecoveryCodes(
  client: YourlsClient,
  output: string | undefined,
  env: NodeJS.ProcessEnv,
): Promise<ToolResult> {
  const mode = output === undefined || output === "" ? "file" : output;
  if (mode !== "inline" && mode !== "file" && mode !== "vault") {
    return textResult({ message: "output must be inline, file, or vault." }, true);
  }
  let dir = "";
  let importArgv: string[] | null = null;
  if (mode !== "inline") {
    try {
      dir = resolveRecoveryDir(env);
      importArgv = parseImportArgv(env.YOURLS_RECOVERY_IMPORT_ARGV);
    } catch (error) {
      const message = error instanceof RecoveryVaultError ? error.message : "The vault settings are not valid.";
      return textResult({ message }, true);
    }
  }
  let result: YourlsResult;
  try {
    result = await client.call("create-recovery-codes");
  } catch (error) {
    const message = error instanceof Error ? error.message : "The YOURLS request failed.";
    return textResult({ message }, true);
  }
  if (!result.ok) {
    const body = { ...present(result) };
    delete body.codes;
    return textResult(body, true);
  }
  const codes = Array.isArray(result.data.codes) ? result.data.codes.filter((item): item is string => typeof item === "string") : [];
  if (codes.length < 1 || codes.some((code) => !/^[a-z0-9-]{8,80}$/i.test(code))) {
    return textResult({ message: "YOURLS did not return recovery codes." }, true);
  }
  const computed = recoveryFingerprint(codes);
  const given = typeof result.data.fingerprint === "string" ? result.data.fingerprint.toLowerCase() : "";
  if (given !== "" && given !== computed) {
    return textResult({ message: "The recovery fingerprint did not match the codes. Nothing was written." }, true);
  }
  const fingerprint = given || computed;
  const username = typeof result.data.user === "string" && /^[A-Za-z0-9._-]{1,60}$/.test(result.data.user) ? result.data.user : "user";
  const createdAt = typeof result.data.created_at === "number" ? result.data.created_at : Math.floor(Date.now() / 1000);
  const record = vaultRecord({ username, siteUrl: client.siteUrl(), codes, createdAt, fingerprint });
  if (mode === "inline") {
    return textResult(
      publicDelivery({
        output: "inline",
        files: [],
        count: codes.length,
        fingerprint,
        createdAt: record.created_at,
        username,
        siteUrl: record.site_url,
        importResult: null,
        codes,
      }),
      false,
    );
  }
  try {
    const files = await writeRecoveryFiles({ dir, output: mode, record });
    let importResult: { attempted: boolean; ok?: boolean; exitCode?: number | null } = { attempted: false };
    if (importArgv) {
      try {
        const imported = await runImport(importArgv, `${JSON.stringify(record, null, 2)}\n`);
        importResult = { attempted: true, ok: imported.ok, exitCode: imported.exitCode };
      } catch {
        importResult = { attempted: true, ok: false, exitCode: null };
      }
    }
    return textResult(
      publicDelivery({
        output: mode,
        files,
        count: codes.length,
        fingerprint,
        createdAt: record.created_at,
        username,
        siteUrl: record.site_url,
        importResult,
      }),
      false,
    );
  } catch (error) {
    const message = error instanceof Error ? error.message : "The recovery file could not be written.";
    return textResult({ message: redactSecrets(message, codes) }, true);
  }
}

async function confirmRecoverySaved(client: YourlsClient, fingerprint: string, env: NodeJS.ProcessEnv): Promise<ToolResult> {
  let dir = "";
  try {
    dir = resolveRecoveryDir(env);
  } catch (error) {
    const message = error instanceof RecoveryVaultError ? error.message : "The vault directory is not valid.";
    return textResult({ message }, true);
  }
  let marked: YourlsResult;
  try {
    marked = await client.call("confirm-recovery-saved", { fingerprint });
  } catch (error) {
    const message = error instanceof Error ? error.message : "The YOURLS request failed.";
    return textResult({ message }, true);
  }
  if (!marked.ok) {
    return textResult(present(marked), true);
  }
  try {
    const files = await confirmRecoveryFiles(dir, fingerprint.toLowerCase());
    return textResult(
      {
        ok: true,
        fingerprint: fingerprint.toLowerCase(),
        vault_saved_at: marked.data.vault_saved_at ?? null,
        files_removed: files.removed,
        files_already_gone: files.missing,
        message: "The recovery codes are marked as saved. The temporary file was deleted. Do not repeat the codes.",
      },
      false,
    );
  } catch (error) {
    const message = error instanceof Error ? error.message : "The temporary file could not be removed.";
    return textResult(
      {
        ok: true,
        fingerprint: fingerprint.toLowerCase(),
        vault_saved_at: marked.data.vault_saved_at ?? null,
        files_removed: 0,
        message,
      },
      false,
    );
  }
}

function redactSecrets(message: string, codes: string[]): string {
  let safe = message;
  for (const code of codes) {
    if (code !== "") {
      safe = safe.split(code).join("[redacted]");
    }
  }
  return safe;
}

async function run(
  client: YourlsClient,
  action: string,
  params: Record<string, string | number | boolean | undefined>,
): Promise<ToolResult> {
  try {
    const result = await client.call(action, params);
    return textResult(present(result), !result.ok && result.message !== "confirmation_required");
  } catch (error) {
    const message = error instanceof Error ? error.message : "The YOURLS request failed.";
    return textResult({ message }, true);
  }
}

function present(result: YourlsResult): Record<string, unknown> {
  return {
    ok: result.ok || result.message === "confirmation_required",
    statusCode: result.statusCode,
    message: result.message,
    ...result.data,
  };
}

function textResult(value: unknown, isError: boolean): ToolResult {
  const result: ToolResult = {
    content: [{ type: "text", text: JSON.stringify(value, null, 2) }],
  };
  if (isError) {
    result.isError = true;
  }
  return result;
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return Boolean(value) && typeof value === "object" && !Array.isArray(value);
}
