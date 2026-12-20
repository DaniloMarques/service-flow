import { createHmac, timingSafeEqual } from "node:crypto";

import type { Me } from "@/shared/api-client";

/**
 * Request header that proxy.ts sets (and always overwrites) with the session it just read. It is signed (see below):
 * a header that a client sends, or that reaches a path the proxy skips, carries no valid signature and is ignored.
 */
export const SESSION_HEADER = "x-sf-session";
/** Request header with the path that proxy.ts saw, for the redirect of a layout that finds no session */
export const PATHNAME_HEADER = "x-sf-pathname";

/** Response header with the request id that the API echoed for the guard call (support and the proof) */
export const GUARD_REQUEST_ID_HEADER = "x-sf-guard-request-id";

export type SessionPayload = {
  me: Me;
  serverNow: number;
  requestId: string | null;
};

const KEY_VARIABLE = "WEB_SESSION_SIGNING_KEY";
const MIN_KEY_LENGTH = 32;

function signingKey(): string | null {
  const key = process.env[KEY_VARIABLE];
  return key && key.length >= MIN_KEY_LENGTH ? key : null;
}

function sign(body: string, key: string): string {
  return createHmac("sha256", key).update(body).digest("base64url");
}

/**
 * `<base64url JSON>.<base64url HMAC-SHA256>`. The key exists only in the environment of the Next.js server (made at each
 * start of the container), so the signature proves the header was written by proxy.ts on this very request path.
 * A header value must be ASCII (a name may have accents), hence base64url.
 */
export function encodeSession(payload: SessionPayload): string {
  const key = signingKey();
  // A deployment error, not a client error: refuse to hand out an unsigned session
  if (!key)
    throw new Error(`${KEY_VARIABLE} is not set (at least 32 characters)`);
  const body = Buffer.from(JSON.stringify(payload), "utf8").toString(
    "base64url",
  );
  return `${body}.${sign(body, key)}`;
}

/** The payload of a header signed by this server, or null (unsigned, forged, tampered, or no key configured). */
export function decodeSession(value: string): SessionPayload | null {
  const key = signingKey();
  const dot = value.indexOf(".");
  if (!key || dot < 1) return null;

  const body = value.slice(0, dot);
  const given = Buffer.from(value.slice(dot + 1), "utf8");
  const expected = Buffer.from(sign(body, key), "utf8");
  if (given.length !== expected.length || !timingSafeEqual(given, expected)) {
    return null;
  }

  try {
    const parsed = JSON.parse(
      Buffer.from(body, "base64url").toString("utf8"),
    ) as SessionPayload;
    return parsed?.me?.user && parsed.me.membership ? parsed : null;
  } catch {
    return null;
  }
}
