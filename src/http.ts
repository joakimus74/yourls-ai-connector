import { createHash, timingSafeEqual } from "node:crypto";
import { createServer, type IncomingMessage, type Server, type ServerResponse } from "node:http";
import { StreamableHTTPServerTransport } from "@modelcontextprotocol/sdk/server/streamableHttp.js";
import { isLoopbackHost, type Config } from "./config.js";
import { buildServer } from "./server.js";
import { YourlsClient } from "./yourls-client.js";

export async function startHttp(config: Config): Promise<Server> {
  if (!isLoopbackHost(config.httpHost) && !config.httpToken) {
    throw new Error(
      "Refusing to listen on a non-loopback address without AI_CONNECTOR_HTTP_TOKEN. The HTTP endpoint can use the YOURLS signature.",
    );
  }
  const client = new YourlsClient(config);
  const server = createServer((req, res) => {
    void handle(req, res, config, client);
  });
  await new Promise<void>((resolve, reject) => {
    server.once("error", reject);
    server.listen(config.httpPort, config.httpHost, () => {
      server.off("error", reject);
      resolve();
    });
  });
  return server;
}

async function handle(req: IncomingMessage, res: ServerResponse, config: Config, client: YourlsClient): Promise<void> {
  try {
    const url = new URL(req.url ?? "/", `http://${req.headers.host ?? "localhost"}`);
    if (req.method === "GET" && url.pathname === "/health") {
      res.writeHead(200, { "content-type": "application/json; charset=utf-8" });
      res.end(JSON.stringify({ status: "ok" }));
      return;
    }
    if (url.pathname !== "/mcp") {
      res.writeHead(404, { "content-type": "text/plain; charset=utf-8" });
      res.end("Not found");
      return;
    }
    if (config.httpToken && !bearerMatches(req.headers.authorization, config.httpToken)) {
      res.writeHead(401, { "content-type": "text/plain; charset=utf-8" });
      res.end("Unauthorized");
      return;
    }
    const mcp = await buildServer(client);
    const transport = new StreamableHTTPServerTransport({
      sessionIdGenerator: undefined,
      enableJsonResponse: true,
    });
    res.on("close", () => {
      void transport.close();
      void mcp.close();
    });
    await mcp.connect(transport);
    await transport.handleRequest(req, res);
  } catch (error) {
    console.error(error instanceof Error ? error.message : error);
    if (!res.headersSent) {
      res.writeHead(500, { "content-type": "text/plain; charset=utf-8" });
      res.end("MCP request failed");
    }
  }
}

export function bearerMatches(header: string | undefined, token: string): boolean {
  const actual = createHash("sha256").update(header ?? "").digest();
  const expected = createHash("sha256").update(`Bearer ${token}`).digest();
  return timingSafeEqual(actual, expected);
}
