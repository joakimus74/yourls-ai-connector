import { createHash } from "node:crypto";
import { Client } from "@modelcontextprotocol/sdk/client/index.js";
import { StreamableHTTPClientTransport } from "@modelcontextprotocol/sdk/client/streamableHttp.js";
import { getDefaultEnvironment, StdioClientTransport } from "@modelcontextprotocol/sdk/client/stdio.js";
import { fileURLToPath } from "node:url";
import { describe, it } from "node:test";
import assert from "node:assert/strict";
import { loadConfig } from "../src/config.js";
import { bearerMatches, startHttp } from "../src/http.js";
import { buildServer } from "../src/server.js";
import { authFields } from "../src/signature.js";
import { YourlsClient } from "../src/yourls-client.js";
import { startMockYourls } from "./mock-yourls.js";

describe("signature", () => {
  it("hashes timestamp and token with sha256 and does not send the token", () => {
    const fields = authFields("test-token", "timestamp", "sha256", 1700000000);
    assert.equal(fields.timestamp, "1700000000");
    assert.equal(fields.hash, "sha256");
    assert.equal(fields.signature, createHash("sha256").update("1700000000test-token").digest("hex"));
    assert.equal(JSON.stringify(fields).includes("test-token"), false);
  });

  it("can send the static token when asked", () => {
    assert.deepEqual(authFields("test-token", "static", "sha256", 1), { signature: "test-token" });
  });
});

describe("config", () => {
  it("rejects a missing signature without echoing a value", () => {
    assert.throws(() => loadConfig({ YOURLS_BASE_URL: "https://example.com/s" }), /YOURLS_SIGNATURE is required/);
  });

  it("builds the API URL from a site root or an explicit API path", () => {
    const rooted = loadConfig({ YOURLS_BASE_URL: "https://example.com/s/", YOURLS_SIGNATURE: "token" });
    const explicit = loadConfig({
      YOURLS_BASE_URL: "https://example.com/s/yourls-api.php",
      YOURLS_SIGNATURE: "token",
    });
    assert.equal(rooted.apiUrl, "https://example.com/s/yourls-api.php");
    assert.equal(explicit.apiUrl, "https://example.com/s/yourls-api.php");
  });
});

describe("YOURLS client", () => {
  it("signs requests and reports API errors", async () => {
    const mock = await startMockYourls();
    try {
      const client = new YourlsClient(
        loadConfig({ YOURLS_BASE_URL: mock.url, YOURLS_SIGNATURE: "test-token", YOURLS_SIGNATURE_MODE: "timestamp" }),
        { now: () => 1_700_000_000_000 },
      );
      const expanded = await client.call("expand", { shorturl: "demo" });
      assert.equal(expanded.ok, true);
      assert.equal(expanded.data.longurl, "https://example.com/page");
      const sent = mock.requests.at(-1);
      assert.ok(sent);
      assert.equal(sent.params.get("signature")?.includes("test-token"), false);
      assert.equal(sent.params.get("hash"), "sha256");
      const missing = await client.call("expand", { shorturl: "missing" });
      assert.equal(missing.ok, false);
      assert.equal(missing.statusCode, 404);
    } finally {
      await mock.close();
    }
  });
});

describe("MCP tools", () => {
  it("marks mutating tools for approval and keeps reads read-only", async () => {
    const mock = await startMockYourls();
    const client = new Client({ name: "test", version: "0.0.0" });
    const server = await buildServer(
      new YourlsClient(loadConfig({ YOURLS_BASE_URL: mock.url, YOURLS_SIGNATURE: "test-token" }), {
        capabilityTtlMs: 0,
      }),
    );
    const { InMemoryTransport } = await import("@modelcontextprotocol/sdk/inMemory.js");
    const [clientTransport, serverTransport] = InMemoryTransport.createLinkedPair();
    try {
      await Promise.all([client.connect(clientTransport), server.connect(serverTransport)]);
      const listed = await client.listTools();
      const byName = new Map(listed.tools.map((tool) => [tool.name, tool]));
      assert.equal(byName.get("expand_url")?.annotations?.readOnlyHint, true);
      assert.equal(byName.get("delete_url")?.annotations?.readOnlyHint, false);
      assert.equal(byName.get("delete_url")?.annotations?.destructiveHint, true);
      assert.equal(byName.get("shorten_url")?.annotations?.destructiveHint, false);
      assert.equal(byName.get("install_plugin")?.annotations?.destructiveHint, true);
      assert.equal(byName.get("list_qr_styles")?.annotations?.readOnlyHint, true);
      assert.equal(byName.get("create_qr_style")?.annotations?.readOnlyHint, false);
      assert.equal(byName.get("create_qr_style")?.annotations?.destructiveHint, false);
      assert.equal(byName.get("delete_qr_style")?.annotations?.destructiveHint, true);
      assert.equal(byName.get("list_affiliate_links")?.annotations?.readOnlyHint, true);
      assert.equal(byName.get("set_link_affiliate")?.annotations?.readOnlyHint, false);
      assert.equal(byName.get("set_link_affiliate")?.annotations?.destructiveHint, false);
      assert.equal(byName.get("set_affiliate_market")?.annotations?.readOnlyHint, false);
      assert.match(byName.get("set_affiliate_settings")?.description ?? "", /auto_seconds/);
      assert.equal(byName.get("list_themes")?.annotations?.readOnlyHint, true);
      assert.equal(byName.get("install_theme")?.annotations?.readOnlyHint, false);
      assert.equal(byName.get("install_theme")?.annotations?.destructiveHint, false);
      assert.equal(byName.get("delete_theme")?.annotations?.destructiveHint, true);
      assert.match(byName.get("install_theme")?.description ?? "", /7:1/);
      assert.equal(byName.get("list_passkeys")?.annotations?.readOnlyHint, true);
      assert.equal(byName.get("revoke_passkey")?.annotations?.destructiveHint, true);
      assert.equal(byName.get("set_password_login")?.annotations?.readOnlyHint, false);
      assert.match(byName.get("set_password_login")?.description ?? "", /cannot be turned off/);
      assert.equal(byName.get("get_login_order")?.annotations?.readOnlyHint, true);
      assert.equal(byName.get("set_login_order")?.annotations?.destructiveHint, false);
      assert.match(byName.get("set_login_order")?.description ?? "", /passkey, then external accounts, then the password form/);
      assert.equal(byName.get("list_link_checks")?.annotations?.readOnlyHint, true);
      assert.equal(byName.get("run_link_check")?.annotations?.destructiveHint, false);
      assert.equal(byName.get("update_link_target")?.annotations?.destructiveHint, true);
      assert.equal(byName.get("accept_link_redirect")?.annotations?.readOnlyHint, false);
      assert.match(byName.get("create_recovery_codes")?.description ?? "", /Never read the file into the chat/);
      assert.equal(byName.get("list_oidc_providers")?.annotations?.readOnlyHint, true);
      assert.match(byName.get("list_oidc_providers")?.description ?? "", /Secrets are not included/);
      assert.equal(byName.get("unlink_oidc_identity")?.annotations?.destructiveHint, true);
      assert.equal(byName.get("set_oidc_provider")?.annotations?.destructiveHint, false);
      assert.match(byName.get("set_oidc_provider")?.description ?? "", /lock the admin out/);
      assert.equal(byName.get("confirm_recovery_codes_saved")?.annotations?.readOnlyHint, false);
      assert.equal(byName.get("confirm_recovery_codes_saved")?.annotations?.destructiveHint, false);
      assert.match(byName.get("create_qr_code")?.description ?? "", /list_qr_styles/);
      assert.equal(byName.get("uninstall_plugin")?.annotations?.idempotentHint, true);
      assert.equal(byName.get("ext_affiliate_route")?.annotations?.readOnlyHint, false);
      assert.equal(byName.get("ext_affiliate_route")?.annotations?.destructiveHint, false);
      assert.match(byName.get("install_plugin")?.description ?? "", /confirmation_required/);

      const expanded = await client.callTool({ name: "expand_url", arguments: { shorturl: "demo" } });
      assert.equal(expanded.isError, undefined);
      const missing = await client.callTool({ name: "expand_url", arguments: { shorturl: "missing" } });
      assert.equal(missing.isError, true);
      const install = await client.callTool({
        name: "install_plugin",
        arguments: { source: "YOURLS/random-keywords", ref: "1.2.3" },
      });
      assert.equal(install.isError, undefined);
      assert.match(textOf(install), /confirmation_required/);
      assert.match(textOf(install), /issued-token/);
      const routed = await client.callTool({
        name: "ext_affiliate_route",
        arguments: { keyword: "spring" },
      });
      assert.match(textOf(routed), /spring/);
    } finally {
      await client.close();
      await server.close();
      await mock.close();
    }
  });
});

describe("streamable HTTP", () => {
  it("lists tools and rejects a bad bearer token", async () => {
    const mock = await startMockYourls();
    const config = loadConfig({
      YOURLS_BASE_URL: mock.url,
      YOURLS_SIGNATURE: "test-token",
      AI_CONNECTOR_HTTP_HOST: "127.0.0.1",
    });
    const httpServer = await startHttp({ ...config, httpPort: 0, httpToken: "http-secret" });
    const address = httpServer.address();
    if (!address || typeof address === "string") {
      throw new Error("HTTP server did not bind");
    }
    const endpoint = new URL(`http://127.0.0.1:${address.port}/mcp`);
    try {
      const health = await fetch(`http://127.0.0.1:${address.port}/health`);
      assert.equal(health.status, 200);
      const denied = await fetch(endpoint, {
        method: "POST",
        headers: { "content-type": "application/json", authorization: "Bearer wrong" },
        body: "{}",
      });
      assert.equal(denied.status, 401);
      assert.equal(bearerMatches("Bearer http-secret", "http-secret"), true);
      assert.equal(bearerMatches("Bearer other", "http-secret"), false);

      const mcp = new Client({ name: "http-test", version: "0.0.0" });
      const transport = new StreamableHTTPClientTransport(endpoint, {
        requestInit: { headers: { authorization: "Bearer http-secret" } },
      });
      await mcp.connect(transport);
      const tools = await mcp.listTools();
      assert.ok(tools.tools.some((tool) => tool.name === "delete_url"));
      const version = await mcp.callTool({ name: "get_version", arguments: {} });
      assert.match(textOf(version), /1\.10\.6/);
      await mcp.close();
    } finally {
      await new Promise<void>((resolve, reject) => httpServer.close((error) => (error ? reject(error) : resolve())));
      await mock.close();
    }
  });

  it("refuses to bind a public interface without a bearer token", async () => {
    const config = loadConfig({
      YOURLS_BASE_URL: "https://example.com/s",
      YOURLS_SIGNATURE: "test-token",
      AI_CONNECTOR_HTTP_HOST: "0.0.0.0",
    });
    await assert.rejects(() => startHttp(config), /AI_CONNECTOR_HTTP_TOKEN/);
  });
});

describe("stdio", () => {
  it("answers tools/list over stdio", async () => {
    const mock = await startMockYourls();
    const transport = new StdioClientTransport({
      command: process.execPath,
      args: ["dist-test/src/index.js"],
      cwd: fileURLToPath(new URL("../..", import.meta.url)),
      env: {
        ...getDefaultEnvironment(),
        YOURLS_BASE_URL: mock.url,
        YOURLS_SIGNATURE: "test-token",
      },
      stderr: "pipe",
    });
    const client = new Client({ name: "stdio-test", version: "0.0.0" });
    try {
      await client.connect(transport);
      const tools = await client.listTools();
      assert.ok(tools.tools.some((tool) => tool.name === "shorten_url"));
      const shortened = await client.callTool({
        name: "shorten_url",
        arguments: { url: "https://example.com/docs", keyword: "docs" },
      });
      assert.match(textOf(shortened), /docs/);
    } finally {
      await client.close();
      await mock.close();
    }
  });
});

function textOf(result: unknown): string {
  const content = result && typeof result === "object" && "content" in result ? result.content : undefined;
  if (!Array.isArray(content)) {
    return "";
  }
  return content
    .map((item) => (item && typeof item === "object" && "text" in item ? String(item.text) : ""))
    .join("\n");
}
