import { createHash } from "node:crypto";
import type { SignatureHash, SignatureMode } from "./config.js";

export function authFields(
  token: string,
  mode: SignatureMode,
  hash: SignatureHash,
  nowSeconds: number,
): Record<string, string> {
  if (mode === "static") {
    return { signature: token };
  }
  const timestamp = String(nowSeconds);
  const signature = createHash(hash).update(timestamp + token).digest("hex");
  return { timestamp, signature, hash };
}
