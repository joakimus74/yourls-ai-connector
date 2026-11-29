import { spawn } from "node:child_process";
import { createHash, randomBytes } from "node:crypto";
import { chmod, mkdir, readFile, rm, writeFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { isAbsolute, join, relative, resolve } from "node:path";

const SHELLS = new Set(["sh", "bash", "dash", "zsh", "busybox", "cmd", "powershell", "pwsh"]);

export class RecoveryVaultError extends Error {}

export interface VaultRecord {
  title: string;
  site_url: string;
  username: string;
  notes: string;
  codes: string[];
  created_at: string;
  fingerprint: string;
}

export interface VaultFile {
  format: "vault-json" | "1password-csv" | "bitwarden-json";
  path: string;
}

export function recoveryFingerprint(codes: string[]): string {
  const lines = codes.map((code) => code.toLowerCase().replace(/[^a-z0-9]/g, ""));
  return createHash("sha256").update(lines.join("\n")).digest("hex");
}

export function vaultRecord(input: {
  username: string;
  siteUrl: string;
  codes: string[];
  createdAt: number;
  fingerprint: string;
}): VaultRecord {
  return {
    title: "YOURLS recovery codes",
    site_url: input.siteUrl,
    username: input.username,
    notes: `One-time YOURLS recovery codes. Each code works once. Generating a new set replaces these codes. Fingerprint: ${input.fingerprint}`,
    codes: input.codes,
    created_at: new Date(input.createdAt * 1000).toISOString().replace(/\.\d{3}Z$/, "Z"),
    fingerprint: input.fingerprint,
  };
}

export function onePasswordCsv(record: VaultRecord): string {
  const notes = [record.notes, ...record.codes].join("\n");
  const header = ["Title", "Url", "Username", "Password", "OTPAuth", "Favorite", "Archived", "Tags", "Notes"];
  const row = [record.title, record.site_url, record.username, "", "", "", "", "yourls,recovery", notes];
  return `${header.map(csvField).join(",")}
${row.map(csvField).join(",")}
`;
}

export function bitwardenJson(record: VaultRecord): string {
  const document = {
    encrypted: false,
    folders: [],
    items: [
      {
        id: fingerprintUuid(record.fingerprint),
        organizationId: null,
        folderId: null,
        type: 1,
        name: record.title,
        notes: record.notes,
        favorite: false,
        login: {
          username: record.username,
          password: null,
          totp: null,
          uris: [{ match: null, uri: record.site_url }],
        },
        secureNote: null,
        card: null,
        identity: null,
        fields: record.codes.map((code, index) => ({
          name: `Recovery code ${index + 1}`,
          value: code,
          type: 1,
          linkedId: null,
        })),
        reprompt: 0,
      },
    ],
  };
  return `${JSON.stringify(document, null, 2)}\n`;
}

export function resolveRecoveryDir(env: NodeJS.ProcessEnv): string {
  const raw = env.YOURLS_RECOVERY_DIR?.trim();
  if (!raw) {
    return join(tmpdir(), "yourls-recovery-codes");
  }
  if (!isAbsolute(raw) || raw.includes("\0") || raw.split(/[\\/]/).includes("..")) {
    throw new RecoveryVaultError("YOURLS_RECOVERY_DIR must be an absolute path without ..");
  }
  return raw;
}

/** Argv only. No shell. Unset means the importer is off. */
export function parseImportArgv(raw: string | undefined): string[] | null {
  if (!raw?.trim()) {
    return null;
  }
  let parsed: unknown;
  try {
    parsed = JSON.parse(raw);
  } catch {
    throw new RecoveryVaultError("YOURLS_RECOVERY_IMPORT_ARGV must be a JSON array of strings.");
  }
  if (!Array.isArray(parsed) || parsed.length < 1 || parsed.length > 16) {
    throw new RecoveryVaultError("YOURLS_RECOVERY_IMPORT_ARGV must contain 1 to 16 strings.");
  }
  const argv = parsed.map((part) => {
    if (typeof part !== "string") {
      throw new RecoveryVaultError("YOURLS_RECOVERY_IMPORT_ARGV must contain only strings.");
    }
    return part;
  });
  const [bin, ...args] = argv;
  if (!bin || !isAbsolute(bin) || bin.includes("\0") || bin.split(/[\\/]/).includes("..")) {
    throw new RecoveryVaultError("The import command must be an absolute path.");
  }
  const base = bin.split(/[\\/]/).pop() ?? "";
  if (SHELLS.has(base)) {
    throw new RecoveryVaultError("The import command must not be a shell.");
  }
  for (const arg of args) {
    if (!/^[\w.+=,@:/-]{0,200}$/.test(arg)) {
      throw new RecoveryVaultError("An import argument contains a character that is not allowed.");
    }
  }
  return argv;
}

export async function writeRecoveryFiles(input: {
  dir: string;
  output: "file" | "vault";
  record: VaultRecord;
}): Promise<VaultFile[]> {
  await mkdir(input.dir, { recursive: true, mode: 0o700 });
  await chmod(input.dir, 0o700);
  const stamp = `${safeName(input.record.username)}-${input.record.fingerprint.slice(0, 12)}-${randomBytes(4).toString("hex")}`;
  const bodies: Array<{ format: VaultFile["format"]; name: string; body: string }> = [
    { format: "vault-json", name: `yourls-recovery-${stamp}.json`, body: `${JSON.stringify(input.record, null, 2)}\n` },
  ];
  if (input.output === "vault") {
    bodies.push(
      { format: "1password-csv", name: `yourls-recovery-${stamp}.1password.csv`, body: onePasswordCsv(input.record) },
      { format: "bitwarden-json", name: `yourls-recovery-${stamp}.bitwarden.json`, body: bitwardenJson(input.record) },
    );
  }
  const written: VaultFile[] = [];
  for (const file of bodies) {
    const path = join(input.dir, file.name);
    await writeFile(path, file.body, { mode: 0o600, flag: "wx" });
    await chmod(path, 0o600);
    written.push({ format: file.format, path });
  }
  await rememberReceipt(input.dir, input.record.fingerprint, written.map((file) => file.path));
  return written;
}

export async function confirmRecoveryFiles(dir: string, fingerprint: string): Promise<{ removed: number; missing: number }> {
  if (!/^[a-f0-9]{64}$/.test(fingerprint)) {
    throw new RecoveryVaultError("The fingerprint is not valid.");
  }
  const receipts = await readReceipts(dir);
  const paths = receipts[fingerprint] ?? [];
  delete receipts[fingerprint];
  await writeReceipts(dir, receipts);
  const root = resolve(dir);
  let removed = 0;
  let missing = 0;
  for (const path of paths) {
    const target = resolve(path);
    const rel = relative(root, target);
    if (rel.startsWith("..") || isAbsolute(rel)) {
      continue;
    }
    try {
      await rm(target, { force: false });
      removed += 1;
    } catch (error) {
      const code = (error as NodeJS.ErrnoException).code;
      if (code === "ENOENT") {
        missing += 1;
      } else {
        throw error;
      }
    }
  }
  return { removed, missing };
}

export async function runImport(argv: string[], stdin: string, timeoutMs = 10_000): Promise<{ ok: boolean; exitCode: number | null }> {
  return new Promise((resolvePromise, reject) => {
    const child = spawn(argv[0] ?? "", argv.slice(1), { shell: false, stdio: ["pipe", "ignore", "ignore"] });
    const timer = setTimeout(() => {
      child.kill("SIGKILL");
    }, timeoutMs);
    child.on("error", (error) => {
      clearTimeout(timer);
      reject(error);
    });
    child.on("close", (exitCode) => {
      clearTimeout(timer);
      resolvePromise({ ok: exitCode === 0, exitCode });
    });
    child.stdin?.end(stdin);
  });
}

export function publicDelivery(input: {
  output: "inline" | "file" | "vault";
  files: VaultFile[];
  count: number;
  fingerprint: string;
  createdAt: string;
  username: string;
  siteUrl: string;
  importResult: { attempted: boolean; ok?: boolean; exitCode?: number | null } | null;
  codes?: string[];
}): Record<string, unknown> {
  const body: Record<string, unknown> = {
    ok: true,
    output: input.output,
    count: input.count,
    fingerprint: input.fingerprint,
    created_at: input.createdAt,
    username: input.username,
    site_url: input.siteUrl,
    files: input.files,
    path: input.files[0]?.path ?? null,
    import: input.importResult ?? { attempted: false },
  };
  if (input.output === "inline") {
    body.codes = input.codes ?? [];
    body.message =
      "These codes are in the tool result, so they will be stored in the transcript. Do not repeat them in the chat. Prefer output file or vault.";
    return body;
  }
  body.message =
    "Recovery codes were written to a file on this host. Import that file into a vault. Do not read the file into the chat and do not repeat the codes. Then call confirm_recovery_codes_saved with the fingerprint.";
  return body;
}

function csvField(value: string): string {
  return `"${value.replace(/"/g, '""')}"`;
}

function fingerprintUuid(fingerprint: string): string {
  const hex = fingerprint.replace(/[^a-f0-9]/g, "").padEnd(32, "0").slice(0, 32);
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20, 32)}`;
}

function safeName(username: string): string {
  const cleaned = username.replace(/[^A-Za-z0-9._-]/g, "").slice(0, 60);
  return cleaned === "" ? "user" : cleaned;
}

async function rememberReceipt(dir: string, fingerprint: string, paths: string[]): Promise<void> {
  const receipts = await readReceipts(dir);
  receipts[fingerprint] = paths;
  await writeReceipts(dir, receipts);
}

async function readReceipts(dir: string): Promise<Record<string, string[]>> {
  try {
    const parsed = JSON.parse(await readFile(join(dir, "receipts.json"), "utf8")) as unknown;
    if (!parsed || typeof parsed !== "object" || Array.isArray(parsed)) {
      return {};
    }
    const receipts: Record<string, string[]> = {};
    for (const [key, value] of Object.entries(parsed)) {
      if (/^[a-f0-9]{64}$/.test(key) && Array.isArray(value) && value.every((item) => typeof item === "string")) {
        receipts[key] = value;
      }
    }
    return receipts;
  } catch (error) {
    if ((error as NodeJS.ErrnoException).code === "ENOENT") {
      return {};
    }
    throw error;
  }
}

async function writeReceipts(dir: string, receipts: Record<string, string[]>): Promise<void> {
  await mkdir(dir, { recursive: true, mode: 0o700 });
  const path = join(dir, "receipts.json");
  await writeFile(path, `${JSON.stringify(receipts, null, 2)}\n`, { mode: 0o600 });
  await chmod(path, 0o600);
}
