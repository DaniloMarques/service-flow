import { NextResponse, type NextRequest } from "next/server";

import { fetchSession } from "@/shared/api-client/server";
import { homeFor, isPublicPath } from "@/shared/lib/routes";
import { safeNextPath } from "@/shared/lib/safe-next";
import { authScreenPath } from "@/shared/session/auth-redirect";
import { publicOrigin } from "@/shared/session/public-origin";
import {
  encodeSession,
  GUARD_REQUEST_ID_HEADER,
  PATHNAME_HEADER,
  SESSION_HEADER,
} from "@/shared/session/server-constants";

// Next.js only accepts an absolute Location from the proxy. The origin is one of the configured public origins
// (WEB_PUBLIC_ORIGINS), chosen by the scheme and host that the edge proxy reports, never built from the Host header.
function redirectTo(request: NextRequest, path: string): NextResponse {
  const origin = publicOrigin(
    request.headers.get("x-forwarded-proto"),
    request.headers.get("x-forwarded-host") ?? request.headers.get("host"),
  );
  const response = NextResponse.redirect(new URL(path, origin), 307);
  response.headers.set("cache-control", "no-store");
  return response;
}

/**
 * Access guard (ADR-0013 D-C). Runs before a route renders (on the Node.js runtime of Next.js 16,
 * where `middleware` was renamed `proxy`):
 *
 *  - a protected path: one GET /auth/me through the internal listener of the proxy (shared/api-client/server.ts),
 *    with the visitor's cookie and the request id. No session: redirect to the login (or the expired or revoked screen)
 *    with the way back in `?next=`, before any protected HTML exists, so there is no flash. A session: the result goes
 *    to the layout in a request header, so the server render needs no second call;
 *  - /login with a valid session goes to the home of the role;
 *  - prefetches never reach it: the matcher below skips them (the call renews the inactivity time, and a prefetch is not
 *    user activity). Next.js hides the internal navigation headers from the proxy on purpose, so the matcher is the
 *    only place that can tell them apart;
 *  - the API answer is only read: no Set-Cookie of the API is ever copied to the response.
 *
 * The session header is removed from every incoming request first and is signed with a key that only this server has
 * a client cannot forge it, and a path or request that skips this function (a prefetch, an address
 * the matcher excludes) has no valid header, so the layout asks the API itself. Nginx also drops it at the edge.
 */
export async function proxy(request: NextRequest) {
  const { pathname, searchParams } = request.nextUrl;

  const forwarded = new Headers(request.headers);
  forwarded.delete(SESSION_HEADER);
  forwarded.set(PATHNAME_HEADER, pathname);

  const publicPath = isPublicPath(pathname);
  const needsCheck = !publicPath || pathname === "/login";

  if (!needsCheck) {
    return NextResponse.next({ request: { headers: forwarded } });
  }

  const requestId = request.headers.get("x-request-id") ?? crypto.randomUUID();
  const session = await fetchSession({
    cookie: request.headers.get("cookie"),
    requestId,
    forwardedProto: request.headers.get("x-forwarded-proto"),
    forwardedHost: request.headers.get("x-forwarded-host"),
  });

  // The request id that the API echoed: proof for support (and for the guard test) that it saw the id we forwarded
  const tag = (response: NextResponse): NextResponse => {
    if (session.requestId) {
      response.headers.set(GUARD_REQUEST_ID_HEADER, session.requestId);
    }
    return response;
  };

  if (pathname === "/login") {
    if (session.status === "authenticated") {
      const target =
        safeNextPath(searchParams.get("next")) ??
        homeFor(session.me.membership.role_key);
      return tag(redirectTo(request, target));
    }
    return tag(NextResponse.next({ request: { headers: forwarded } }));
  }

  if (session.status === "anonymous") {
    // `_rsc` is Next.js plumbing of client navigations, not part of the page address
    const back = new URLSearchParams(searchParams);
    back.delete("_rsc");
    const search = back.size > 0 ? `?${back.toString()}` : "";
    return tag(
      redirectTo(
        request,
        authScreenPath(session.reason, `${pathname}${search}`),
      ),
    );
  }

  if (session.status === "unavailable") {
    return tag(
      NextResponse.rewrite(new URL("/service-unavailable", request.url), {
        status: 503,
        request: { headers: forwarded },
      }),
    );
  }

  forwarded.set(
    SESSION_HEADER,
    encodeSession({
      me: session.me,
      serverNow: session.serverNow,
      requestId: session.requestId,
    }),
  );
  return tag(NextResponse.next({ request: { headers: forwarded } }));
}

// Everything except Next.js internals and static files, and never a prefetch (header `next-router-prefetch`, or
// `purpose: prefetch` from a browser): those are not user activity and must not renew the session. The config must be
// a literal object: Next.js reads it at compile time.
export const config = {
  matcher: [
    {
      source:
        "/((?!_next/|api/|sanctum/|favicon\\.ico|brand/|.*\\.(?:svg|png|jpg|jpeg|gif|webp|ico|txt|xml|map|woff2?)$).*)",
      missing: [
        { type: "header", key: "next-router-prefetch" },
        { type: "header", key: "purpose", value: "prefetch" },
      ],
    },
  ],
};
