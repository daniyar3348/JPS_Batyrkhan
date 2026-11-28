/** Requests from the platform to rebuild pages are signed: HMAC-SHA256 of the body with a shared secret. */
import { createHmac, timingSafeEqual } from "node:crypto";

/** How old a request may be: a captured request cannot be replayed later. */
export const MAX_AGE_SECONDS = 300;

export function sign(secret: string, body: string): string {
  return `sha256=${createHmac("sha256", secret).update(body, "utf8").digest("hex")}`;
}

export function validSignature(secret: string, body: string, header: string | null): boolean {
  if (!header) return false;
  const expected = Buffer.from(sign(secret, body));
  const given = Buffer.from(header.trim());
  return expected.length === given.length && timingSafeEqual(expected, given);
}

export interface RevalidationRequest {
  paths: string[];
  sent_at: string;
}

/** The body, if it is well formed and recent; otherwise null. */
export function parseRequest(body: string, now: Date = new Date()): RevalidationRequest | null {
  let data: unknown;
  try {
    data = JSON.parse(body);
  } catch {
    return null;
  }
  if (typeof data !== "object" || data === null) return null;
  const { paths, sent_at } = data as Record<string, unknown>;
  if (
    !Array.isArray(paths) ||
    !paths.every((p) => typeof p === "string" && (p === "*" || p.startsWith("/")))
  ) {
    return null;
  }
  if (typeof sent_at !== "string") return null;
  const sent = Date.parse(sent_at);
  if (Number.isNaN(sent)) return null;
  const age = (now.getTime() - sent) / 1000;
  if (age > MAX_AGE_SECONDS || age < -60) return null;
  return { paths: paths as string[], sent_at };
}

/** Requests from the platform are a few hundred bytes; anything larger is refused before it is read. */
export const MAX_BODY_BYTES = 64 * 1024;

/** The body as text, or null when it is larger than `limit` (read in chunks, never all at once). */
export async function readLimited(request: Request, limit = MAX_BODY_BYTES): Promise<string | null> {
  const declared = Number(request.headers.get("content-length") ?? "0");
  if (declared > limit) return null;
  if (!request.body) return "";
  const reader = request.body.getReader();
  const chunks: Uint8Array[] = [];
  let size = 0;
  for (;;) {
    const { done, value } = await reader.read();
    if (done) break;
    size += value.byteLength;
    if (size > limit) {
      await reader.cancel();
      return null;
    }
    chunks.push(value);
  }
  return Buffer.concat(chunks).toString("utf8");
}
