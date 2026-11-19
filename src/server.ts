import { McpServer } from "@modelcontextprotocol/sdk/server/mcp.js";
import type { ToolAnnotations } from "@modelcontextprotocol/sdk/types.js";
import { z } from "zod";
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
        "Build a QR code for an existing short URL. SVG works everywhere; PNG needs GD. The style argument is reserved for a future QR-style plugin. Read-only.",
      inputSchema: {
        keyword: z.string().describe("Existing keyword."),
        format: z.enum(["svg", "png"]).optional().describe("Default svg."),
        style: z.string().optional().describe("Named style. Only default is built in until a style plugin registers more."),
        scale: z.number().int().min(1).max(12).optional(),
        margin: z.number().int().min(2).max(8).optional().describe("Quiet zone in modules. Default 4."),
        ecc: z.enum(["L", "M", "Q", "H"]).optional().describe("Error correction. Default M."),
      },
      annotations: { ...READ, title: "Create QR code" },
    },
    async ({ format, ...rest }) => run(client, "qr", { ...rest, image: format }),
  );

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
      return run(client, action, { ...extra, confirm_token, confirm_phrase });
    },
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
