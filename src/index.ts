#!/usr/bin/env node
import { StdioServerTransport } from "@modelcontextprotocol/sdk/server/stdio.js";
import { loadConfig } from "./config.js";
import { startHttp } from "./http.js";
import { buildServer } from "./server.js";
import { YourlsClient } from "./yourls-client.js";

const httpMode = process.argv.includes("--http");

try {
  const config = loadConfig(process.env);
  if (httpMode) {
    await startHttp(config);
    console.error(
      `YOURLS AI Connector listening on http://${config.httpHost}:${config.httpPort}/mcp (stateless Streamable HTTP)`,
    );
  } else {
    const server = await buildServer(new YourlsClient(config));
    await server.connect(new StdioServerTransport());
  }
} catch (error) {
  console.error(error instanceof Error ? error.message : error);
  process.exit(1);
}
