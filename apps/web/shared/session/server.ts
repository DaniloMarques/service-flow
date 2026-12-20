import "server-only";

import { headers } from "next/headers";

import { fetchSession, type ServerSession } from "@/shared/api-client/server";
import { decodeSession, SESSION_HEADER } from "./server-constants";

/**
 * The session for rendering a protected layout. proxy.ts already called GET /auth/me for this request and passed the
 * result in a request header, so the normal case costs no second call (which would renew the inactivity time again).
 * Without a valid header (a path the matcher skips, a prefetch) the layout asks the API itself. The header is a
 * rendering hint and never an authority: it carries an HMAC that only this server can make, so
 * whatever a client sends in it is ignored, and the API decides on every call.
 */
export async function readSession(): Promise<ServerSession> {
  const incoming = await headers();

  // A prefetch skips the proxy (see proxy.ts), so the header below is not trustworthy here, and GET /auth/me would renew
  // the inactivity time: no session and no call. The page that the user really opens is a separate, checked request.
  if (
    incoming.get("next-router-prefetch") === "1" ||
    incoming.get("purpose") === "prefetch"
  ) {
    return { status: "unavailable", requestId: null, httpStatus: 0 };
  }

  const passed = incoming.get(SESSION_HEADER);
  const decoded = passed ? decodeSession(passed) : null;
  if (decoded) {
    return {
      status: "authenticated",
      me: decoded.me,
      requestId: decoded.requestId,
      serverNow: decoded.serverNow,
    };
  }

  return fetchSession({
    cookie: incoming.get("cookie"),
    requestId: incoming.get("x-request-id") ?? crypto.randomUUID(),
    forwardedProto: incoming.get("x-forwarded-proto"),
    forwardedHost: incoming.get("x-forwarded-host"),
  });
}
