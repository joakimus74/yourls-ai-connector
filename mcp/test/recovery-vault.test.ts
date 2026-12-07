import { mkdtemp, readFile, rm, stat } from "node:fs/promises";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { Client } from "@modelcontextprotocol/sdk/client/index.js";
import { InMemoryTransport } from "@modelcontextprotocol/sdk/inMemory.js";
import { describe, it } from "node:test";
import assert from "node:assert/strict";
import { loadConfig } from "../src/config.js";
import {
  onePasswordCsv,
  parseImportArgv,
  recoveryFingerprint,
  vaultRecord,
  bitwardenJson,
} from "../src/recovery-vault.js";
import { buildServer } from "../src/server.js";
import { YourlsClient } from "../src/yourls-client.js";
import { startMockYourls } from "./mock-yourls.js";

const SECRET = "abcd-efgh-ijkl-mnop";

describe("recovery vault files", () => {
  it("hashes normalised codes the same way as the plugin", () => {
    assert.equal(recoveryFingerprint([SECRET]), "f39dac6cbaba535e2c207cd0cd8f154974223c848f727f98b3564cea569b41cf");
  });

  it("rejects a shell and arguments that could change the command", () => {
    assert.equal(parseImportArgv(undefined), null);
    assert.equal(parseImportArgv("   "), null);
    assert.throws(() => parseImportArgv('["/bin/sh","-c","cat"]'), /must not be a shell/);
    assert.throws(() => parseImportArgv('["cat"]'), /absolute path/);
    assert.throws(() => parseImportArgv('["/bin/cat",";"]'), /not allowed/);
    assert.deepEqual(parseImportArgv('["/bin/cat"]'), ["/bin/cat"]);
  });

  it("builds a vault record, a 1Password CSV, and a Bitwarden item", () => {
    const record = vaultRecord({
      username: "admin",
      siteUrl: "https://links.example",
      codes: [SECRET],
      createdAt: 1_700_000_000,
      fingerprint: recoveryFingerprint([SECRET]),
    });
    assert.equal(record.created_at, "2023-11-14T22:13:20Z");
    assert.equal(record.codes[0], SECRET);
    const csv = onePasswordCsv(record);
    assert.match(csv, /^"Title","Url","Username"/);
    assert.match(csv, /abcd-efgh-ijkl-mnop/);
    const item = JSON.parse(bitwardenJson(record)) as { items: Array<{ type: number; fields: Array<{ type: number; value: string }> }> };
    assert.equal(item.items[0]?.type, 1);
    assert.equal(item.items[0]?.fields[0]?.type, 1);
    assert.equal(item.items[0]?.fields[0]?.value, SECRET);
  });
});

describe("create_recovery_codes", () => {
  it("writes a private file by default and confirms it without returning the codes", async () => {
    const dir = await mkdtemp(join(tmpdir(), "yourls-recovery-"));
    const mock = await startMockYourls();
    const previousDir = process.env.YOURLS_RECOVERY_DIR;
    const previousImport = process.env.YOURLS_RECOVERY_IMPORT_ARGV;
    process.env.YOURLS_RECOVERY_DIR = dir;
    delete process.env.YOURLS_RECOVERY_IMPORT_ARGV;
    const client = new Client({ name: "vault-test", version: "0.0.0" });
    const server = await buildServer(
      new YourlsClient(loadConfig({ YOURLS_BASE_URL: mock.url, YOURLS_SIGNATURE: "test-token" }), { capabilityTtlMs: 0 }),
    );
    const [clientTransport, serverTransport] = InMemoryTransport.createLinkedPair();
    try {
      await Promise.all([client.connect(clientTransport), server.connect(serverTransport)]);
      const created = await client.callTool({ name: "create_recovery_codes", arguments: {} });
      const text = textOf(created);
      assert.equal(created.isError, undefined);
      assert.equal(text.includes(SECRET), false);
      const body = JSON.parse(text) as { path: string; fingerprint: string; count: number; output: string; files: Array<{ format: string; path: string }> };
      assert.equal(body.output, "file");
      assert.equal(body.count, 2);
      assert.equal(body.fingerprint, recoveryFingerprint([SECRET, "wxyz-2345-6789-abcd"]));
      const info = await stat(body.path);
      assert.equal(info.mode & 0o777, 0o600);
      const stored = await readFile(body.path, "utf8");
      assert.match(stored, new RegExp(SECRET));
      assert.equal((await readFile(join(dir, "receipts.json"), "utf8")).includes(SECRET), false);
      const confirmed = await client.callTool({
        name: "confirm_recovery_codes_saved",
        arguments: { fingerprint: body.fingerprint },
      });
      const confirmedText = textOf(confirmed);
      assert.equal(confirmed.isError, undefined);
      assert.equal(confirmedText.includes(SECRET), false);
      assert.match(confirmedText, /files_removed": 1/);
      await assert.rejects(() => stat(body.path));
      assert.equal(mock.requests.some((request) => request.action === "confirm-recovery-saved"), true);
      const vault = await client.callTool({ name: "create_recovery_codes", arguments: { output: "vault" } });
      const vaultText = textOf(vault);
      assert.equal(vaultText.includes(SECRET), false);
      const vaultBody = JSON.parse(vaultText) as { files: Array<{ format: string; path: string }> };
      assert.deepEqual(vaultBody.files.map((file) => file.format), ["vault-json", "1password-csv", "bitwarden-json"]);
      assert.match(await readFile(vaultBody.files[1]?.path ?? "", "utf8"), /"Title","Url"/);
      const inline = await client.callTool({ name: "create_recovery_codes", arguments: { output: "inline" } });
      assert.match(textOf(inline), new RegExp(SECRET));
    } finally {
      await client.close();
      await server.close();
      await mock.close();
      await rm(dir, { recursive: true, force: true });
      restore("YOURLS_RECOVERY_DIR", previousDir);
      restore("YOURLS_RECOVERY_IMPORT_ARGV", previousImport);
    }
  });

  it("can pipe the record to a fixed argv and refuses a shell before creating codes", async () => {
    const dir = await mkdtemp(join(tmpdir(), "yourls-recovery-"));
    const mock = await startMockYourls();
    const previousDir = process.env.YOURLS_RECOVERY_DIR;
    const previousImport = process.env.YOURLS_RECOVERY_IMPORT_ARGV;
    process.env.YOURLS_RECOVERY_DIR = dir;
    process.env.YOURLS_RECOVERY_IMPORT_ARGV = JSON.stringify(["/bin/cat"]);
    const client = new Client({ name: "import-test", version: "0.0.0" });
    const server = await buildServer(
      new YourlsClient(loadConfig({ YOURLS_BASE_URL: mock.url, YOURLS_SIGNATURE: "test-token" }), { capabilityTtlMs: 0 }),
    );
    const [clientTransport, serverTransport] = InMemoryTransport.createLinkedPair();
    try {
      await Promise.all([client.connect(clientTransport), server.connect(serverTransport)]);
      const created = await client.callTool({ name: "create_recovery_codes", arguments: { output: "file" } });
      const text = textOf(created);
      assert.equal(text.includes(SECRET), false);
      const imported = JSON.parse(text) as { import: { attempted: boolean; ok: boolean } };
      assert.equal(imported.import.attempted, true);
      assert.equal(imported.import.ok, true);
      const before = mock.requests.length;
      process.env.YOURLS_RECOVERY_IMPORT_ARGV = JSON.stringify(["/bin/sh", "-c", "cat"]);
      const refused = await client.callTool({ name: "create_recovery_codes", arguments: {} });
      assert.equal(refused.isError, true);
      assert.match(textOf(refused), /must not be a shell/);
      assert.equal(textOf(refused).includes(SECRET), false);
      assert.equal(mock.requests.length, before);
      process.env.YOURLS_RECOVERY_DIR = "relative/dir";
      process.env.YOURLS_RECOVERY_IMPORT_ARGV = JSON.stringify(["/bin/cat"]);
      const badDir = await client.callTool({ name: "create_recovery_codes", arguments: {} });
      assert.equal(badDir.isError, true);
      assert.match(textOf(badDir), /absolute path/);
      assert.equal(mock.requests.length, before);
    } finally {
      await client.close();
      await server.close();
      await mock.close();
      await rm(dir, { recursive: true, force: true });
      restore("YOURLS_RECOVERY_DIR", previousDir);
      restore("YOURLS_RECOVERY_IMPORT_ARGV", previousImport);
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

function restore(name: "YOURLS_RECOVERY_DIR" | "YOURLS_RECOVERY_IMPORT_ARGV", value: string | undefined): void {
  if (value === undefined) {
    delete process.env[name];
    return;
  }
  process.env[name] = value;
}
