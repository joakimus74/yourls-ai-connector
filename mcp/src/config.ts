export type SignatureMode = "timestamp" | "static";
export type SignatureHash = "sha256" | "sha384" | "sha512" | "md5";

export interface Config {
  baseUrl: string;
  apiUrl: string;
  signatureToken: string;
  signatureMode: SignatureMode;
  signatureHash: SignatureHash;
  httpHost: string;
  httpPort: number;
  httpToken: string | null;
}

export class ConfigError extends Error {}

const HASHES: readonly SignatureHash[] = ["sha256", "sha384", "sha512", "md5"];

export function loadConfig(env: NodeJS.ProcessEnv): Config {
  const baseUrl = required(env, "YOURLS_BASE_URL");
  const signatureToken = required(env, "YOURLS_SIGNATURE");
  let parsed: URL;
  try {
    parsed = new URL(baseUrl);
  } catch {
    throw new ConfigError("YOURLS_BASE_URL must be an http or https URL.");
  }
  if (parsed.protocol !== "http:" && parsed.protocol !== "https:") {
    throw new ConfigError("YOURLS_BASE_URL must use http or https.");
  }
  if (parsed.username || parsed.password) {
    throw new ConfigError("YOURLS_BASE_URL must not contain a username or password.");
  }

  const mode = (env.YOURLS_SIGNATURE_MODE ?? "timestamp").toLowerCase();
  if (mode !== "timestamp" && mode !== "static") {
    throw new ConfigError("YOURLS_SIGNATURE_MODE must be timestamp or static.");
  }
  const hash = (env.YOURLS_SIGNATURE_HASH ?? "sha256").toLowerCase();
  if (!HASHES.includes(hash as SignatureHash)) {
    throw new ConfigError("YOURLS_SIGNATURE_HASH must be sha256, sha384, sha512, or md5.");
  }
  if (hash === "md5") {
    console.error("YOURLS_SIGNATURE_HASH=md5 is only for YOURLS older than 1.10.5. Prefer sha256.");
  }

  const httpHost = env.AI_CONNECTOR_HTTP_HOST ?? "127.0.0.1";
  const httpPort = Number(env.AI_CONNECTOR_HTTP_PORT ?? "8787");
  if (!Number.isInteger(httpPort) || httpPort < 1 || httpPort > 65535) {
    throw new ConfigError("AI_CONNECTOR_HTTP_PORT must be a TCP port.");
  }
  const httpToken = env.AI_CONNECTOR_HTTP_TOKEN?.trim() ? env.AI_CONNECTOR_HTTP_TOKEN.trim() : null;

  return {
    baseUrl: parsed.origin + parsed.pathname.replace(/\/+$/, ""),
    apiUrl: apiUrl(parsed),
    signatureToken,
    signatureMode: mode,
    signatureHash: hash as SignatureHash,
    httpHost,
    httpPort,
    httpToken,
  };
}

export function apiUrl(parsed: URL): string {
  const path = parsed.pathname.replace(/\/+$/, "");
  if (path.endsWith("/yourls-api.php") || path === "/yourls-api.php") {
    return `${parsed.origin}${path}`;
  }
  return `${parsed.origin}${path}/yourls-api.php`;
}

export function isLoopbackHost(host: string): boolean {
  return host === "127.0.0.1" || host === "::1" || host === "localhost";
}

function required(env: NodeJS.ProcessEnv, name: string): string {
  const value = env[name]?.trim();
  if (!value) {
    throw new ConfigError(`${name} is required. See the README for the signature token and base URL.`);
  }
  return value;
}
