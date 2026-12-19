import type { Me } from "@/shared/api-client";

/** Request header that proxy.ts sets (and always overwrites) with the session it just read; it never leaves the server. */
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

// base64url of UTF-8 JSON: a header value must be ASCII, a name may have accents
export function encodeSession(payload: SessionPayload): string {
  return Buffer.from(JSON.stringify(payload), "utf8").toString("base64url");
}

export function decodeSession(value: string): SessionPayload | null {
  try {
    const parsed = JSON.parse(
      Buffer.from(value, "base64url").toString("utf8"),
    ) as SessionPayload;
    return parsed?.me?.user && parsed.me.membership ? parsed : null;
  } catch {
    return null;
  }
}
