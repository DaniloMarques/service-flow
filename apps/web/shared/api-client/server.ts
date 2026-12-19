import "server-only";

import { isAuthFailureCode, type AuthFailureCode } from "./errors";
import type { Me } from "./types";

/**
 * Server side access to the API, only for the access guard and the session bootstrap (ADR-0013 D-C).
 *
 * The Next.js server calls GET /auth/me through the internal listener of the proxy (API_INTERNAL_URL), not through the
 * browser, forwarding the visitor's cookie, `X-Request-Id` and the forwarded address and scheme that the edge proxy set.
 * The response is read and discarded: **Set-Cookie of the API never goes back to the browser** (nothing here writes
 * cookies), because a server render cannot set them and the session rotation would be lost anyway.
 *
 * GET /auth/me renews the inactivity time like any authenticated request (the contract says so). It is called once per
 * navigation by the proxy (never for prefetches) and never in a loop.
 */

export type ServerSession =
  | {
      status: "authenticated";
      me: Me;
      requestId: string | null;
      serverNow: number;
    }
  | { status: "anonymous"; reason: AuthFailureCode; requestId: string | null }
  | { status: "unavailable"; requestId: string | null; httpStatus: number };

export type ForwardedRequest = {
  cookie: string | null;
  requestId: string;
  forwardedFor?: string | null;
  forwardedProto?: string | null;
  forwardedHost?: string | null;
};

const TIMEOUT_MS = 5000;

// The cookies that can carry a session: the session cookie and the "lembrar-me" device cookie, with the `__Host-`
// prefix on HTTPS. The base name is the API's SESSION_COOKIE; change both together.
const SESSION_COOKIES =
  /(?:^|;\s*)(?:__Host-)?serviceflow_(?:session|remember)=/;

function internalBase(): string {
  const base = process.env.API_INTERNAL_URL;
  if (!base) throw new Error("API_INTERNAL_URL is not set");
  return base.replace(/\/$/, "");
}

export async function fetchSession(
  input: ForwardedRequest,
): Promise<ServerSession> {
  const headers: Record<string, string> = {
    Accept: "application/json",
    "X-Request-Id": input.requestId,
  };
  if (input.cookie) headers.Cookie = input.cookie;
  if (input.forwardedFor) headers["X-Forwarded-For"] = input.forwardedFor;
  if (input.forwardedProto) headers["X-Forwarded-Proto"] = input.forwardedProto;
  if (input.forwardedHost) headers["X-Forwarded-Host"] = input.forwardedHost;

  // A visitor with no session cookie at all is anonymous: no call. (A call would make the API start a session that no
  // cookie ever reaches, since this server does not write cookies, and each such session lives 2 h in Valkey.)
  if (!input.cookie || !SESSION_COOKIES.test(input.cookie)) {
    return {
      status: "anonymous",
      reason: "unauthenticated",
      requestId: input.requestId,
    };
  }

  // A missing configuration is a deployment error, not an unavailable API: let it surface (before the try)
  const url = `${internalBase()}/api/v1/auth/me`;

  let response: Response;
  try {
    response = await fetch(url, {
      method: "GET",
      headers,
      cache: "no-store",
      redirect: "manual",
      signal: AbortSignal.timeout(TIMEOUT_MS),
    });
  } catch {
    return { status: "unavailable", requestId: input.requestId, httpStatus: 0 };
  }

  const requestId = response.headers.get("x-request-id") ?? input.requestId;

  if (response.status === 200) {
    try {
      const body = (await response.json()) as { data?: Me };
      if (body.data?.user && body.data.membership) {
        return {
          status: "authenticated",
          me: body.data,
          requestId,
          serverNow: Date.now(),
        };
      }
    } catch {
      // falls through to unavailable
    }
    return { status: "unavailable", requestId, httpStatus: 200 };
  }

  if (response.status === 401) {
    let code: unknown;
    try {
      code = ((await response.json()) as { code?: unknown }).code;
    } catch {
      code = undefined;
    }
    return {
      status: "anonymous",
      reason: isAuthFailureCode(code) ? code : "unauthenticated",
      requestId,
    };
  }

  return { status: "unavailable", requestId, httpStatus: response.status };
}
