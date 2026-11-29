import type { Config } from "./config.js";
import { authFields } from "./signature.js";

export interface YourlsResult {
  ok: boolean;
  statusCode: number;
  message: string;
  data: Record<string, unknown>;
}

export interface YourlsClientOptions {
  fetchImpl?: typeof fetch;
  now?: () => number;
  timeoutMs?: number;
  capabilityTtlMs?: number;
}

const STRIPPED = new Set(["signature", "timestamp", "hash", "format", "callback", "jsonp", "action"]);

export class YourlsClient {
  private readonly fetchImpl: typeof fetch;
  private readonly now: () => number;
  private readonly timeoutMs: number;
  private readonly capabilityTtlMs: number;
  private capabilitiesCache: { at: number; data: Record<string, unknown> | null } | null = null;

  constructor(
    private readonly config: Config,
    options: YourlsClientOptions = {},
  ) {
    this.fetchImpl = options.fetchImpl ?? fetch;
    this.now = options.now ?? (() => Date.now());
    this.timeoutMs = options.timeoutMs ?? 30_000;
    this.capabilityTtlMs = options.capabilityTtlMs ?? 30_000;
  }

  siteHost(): string {
    return new URL(this.config.apiUrl).host;
  }

  siteUrl(): string {
    return this.config.baseUrl;
  }

  async call(
    action: string,
    params: Record<string, string | number | boolean | undefined> = {},
  ): Promise<YourlsResult> {
    const body = new URLSearchParams();
    body.set("format", "json");
    body.set("action", action);
    const auth = authFields(
      this.config.signatureToken,
      this.config.signatureMode,
      this.config.signatureHash,
      Math.floor(this.now() / 1000),
    );
    for (const [key, value] of Object.entries(auth)) {
      body.set(key, value);
    }
    for (const [key, value] of Object.entries(params)) {
      if (STRIPPED.has(key) || value === undefined || value === "") {
        continue;
      }
      body.set(key, typeof value === "boolean" ? (value ? "1" : "0") : String(value));
    }

    let response: Response;
    try {
      response = await this.fetchImpl(this.config.apiUrl, {
        method: "POST",
        headers: {
          "content-type": "application/x-www-form-urlencoded",
          accept: "application/json",
          "user-agent": "yourls-ai-connector/1.0.0",
        },
        body,
        redirect: "error",
        signal: AbortSignal.timeout(action === "plugin-install" ? Math.max(this.timeoutMs, 60_000) : this.timeoutMs),
      });
    } catch (error) {
      const message = error instanceof Error ? error.message : "The YOURLS request failed.";
      throw new Error(`Could not reach YOURLS at ${this.siteHost()}: ${message}`);
    }

    const text = await response.text();
    let data: Record<string, unknown>;
    try {
      const parsed = JSON.parse(text) as unknown;
      if (!parsed || typeof parsed !== "object" || Array.isArray(parsed)) {
        throw new Error("not an object");
      }
      data = parsed as Record<string, unknown>;
    } catch {
      throw new Error(`YOURLS returned a non-JSON response (HTTP ${response.status}).`);
    }

    const statusCode = numberFrom(data.statusCode ?? data.errorCode) ?? response.status;
    const message = typeof data.message === "string" ? data.message : "";
    const failed =
      statusCode >= 400 ||
      data.status === "fail" ||
      (typeof data.errorCode === "string" && Number(data.errorCode) >= 400);
    return { ok: !failed, statusCode, message, data };
  }

  async capabilities(): Promise<Record<string, unknown> | null> {
    if (this.capabilitiesCache && this.now() - this.capabilitiesCache.at < this.capabilityTtlMs) {
      return this.capabilitiesCache.data;
    }
    try {
      const result = await this.call("capabilities");
      const block = result.ok && isRecord(result.data.capabilities) ? result.data.capabilities : null;
      this.capabilitiesCache = { at: this.now(), data: block };
      return block;
    } catch {
      this.capabilitiesCache = { at: this.now(), data: null };
      return null;
    }
  }
}

function numberFrom(value: unknown): number | undefined {
  if (typeof value === "number" && Number.isFinite(value)) {
    return value;
  }
  if (typeof value === "string" && value.trim() !== "" && Number.isFinite(Number(value))) {
    return Number(value);
  }
  return undefined;
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return Boolean(value) && typeof value === "object" && !Array.isArray(value);
}
