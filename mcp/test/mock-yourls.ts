import { createHash } from "node:crypto";
import { createServer, type Server } from "node:http";
import { recoveryFingerprint } from "../src/recovery-vault.js";

export interface MockRequest {
  action: string;
  params: URLSearchParams;
}

export interface MockYourls {
  url: string;
  requests: MockRequest[];
  close: () => Promise<void>;
}

const TOKEN = "test-token";

export async function startMockYourls(): Promise<MockYourls> {
  const requests: MockRequest[] = [];
  const server = createServer(async (req, res) => {
    const chunks: Buffer[] = [];
    for await (const chunk of req) {
      chunks.push(Buffer.isBuffer(chunk) ? chunk : Buffer.from(chunk));
    }
    const params = new URLSearchParams(Buffer.concat(chunks).toString("utf8"));
    const action = params.get("action") ?? "";
    requests.push({ action, params });
    if (!authorized(params)) {
      send(res, 403, { message: "Unauthorized", errorCode: "403", statusCode: 403 });
      return;
    }
    const payload = respond(action, params);
    send(res, payload.statusCode, payload.body);
  });
  await listen(server);
  const address = server.address();
  if (!address || typeof address === "string") {
    throw new Error("mock YOURLS did not bind");
  }
  return {
    url: `http://127.0.0.1:${address.port}/yourls-api.php`,
    requests,
    close: () => new Promise((resolve, reject) => server.close((error) => (error ? reject(error) : resolve()))),
  };
}

function authorized(params: URLSearchParams): boolean {
  const signature = params.get("signature") ?? "";
  const timestamp = params.get("timestamp");
  if (!timestamp) {
    return signature === TOKEN;
  }
  const hash = params.get("hash") ?? "sha256";
  const forward = createHash(hash).update(timestamp + TOKEN).digest("hex");
  const reverse = createHash(hash).update(TOKEN + timestamp).digest("hex");
  return signature === forward || signature === reverse;
}

function respond(action: string, params: URLSearchParams): { statusCode: number; body: Record<string, unknown> } {
  if (action === "shorturl") {
    return {
      statusCode: 200,
      body: {
        statusCode: 200,
        message: "success",
        shorturl: "http://localhost:8091/demo",
        url: { keyword: params.get("keyword") || "demo", url: params.get("url"), title: params.get("title") || "Demo" },
      },
    };
  }
  if (action === "expand") {
    if (params.get("shorturl") === "missing") {
      return { statusCode: 404, body: { message: "Error: short URL not found", errorCode: "404", statusCode: 404 } };
    }
    return { statusCode: 200, body: { message: "success", statusCode: 200, longurl: "https://example.com/page", keyword: "demo" } };
  }
  if (action === "version") {
    return { statusCode: 200, body: { message: "success", statusCode: 200, version: "1.10.6" } };
  }
  if (action === "capabilities") {
    return {
      statusCode: 200,
      body: {
        message: "success",
        statusCode: 200,
        capabilities: {
          connector: "1.0.0",
          actions: [
            { name: "expand", source: "core", mutating: false },
            {
              name: "affiliate-route",
              title: "Affiliate route",
              description: "Route a keyword through an affiliate network.",
              source: "affiliate-router",
              mutating: true,
              destructive: false,
              idempotent: true,
              params: [{ name: "keyword", type: "string", required: true, description: "Short keyword." }],
            },
          ],
        },
      },
    };
  }
  if (action === "plugin-install" && !params.get("confirm_token")) {
    return {
      statusCode: 202,
      body: {
        statusCode: 202,
        message: "confirmation_required",
        confirmation: { token: "issued-token", summary: "Install the plugin." },
      },
    };
  }
  if (action === "create-recovery-codes") {
    const codes = ["abcd-efgh-ijkl-mnop", "wxyz-2345-6789-abcd"];
    return {
      statusCode: 200,
      body: {
        message: "success",
        statusCode: 200,
        codes,
        count: codes.length,
        fingerprint: recoveryFingerprint(codes),
        created_at: 1_700_000_000,
        user: "admin",
      },
    };
  }
  if (action === "confirm-recovery-saved") {
    const fingerprint = params.get("fingerprint") ?? "";
    if (!/^[a-f0-9]{64}$/.test(fingerprint)) {
      return { statusCode: 400, body: { message: "The fingerprint is not valid.", statusCode: 400, errorCode: "400" } };
    }
    return { statusCode: 200, body: { message: "success", statusCode: 200, fingerprint, vault_saved_at: 1_700_000_100 } };
  }
  if (action === "affiliate-route") {
    return { statusCode: 200, body: { message: "success", statusCode: 200, routed: params.get("keyword") } };
  }
  return { statusCode: 200, body: { message: "success", statusCode: 200, action } };
}

function send(res: import("node:http").ServerResponse, status: number, body: Record<string, unknown>): void {
  const json = JSON.stringify(body);
  res.writeHead(status, { "content-type": "application/json; charset=utf-8", "content-length": Buffer.byteLength(json) });
  res.end(json);
}

function listen(server: Server): Promise<void> {
  return new Promise((resolve, reject) => {
    server.once("error", reject);
    server.listen(0, "127.0.0.1", () => {
      server.off("error", reject);
      resolve();
    });
  });
}
