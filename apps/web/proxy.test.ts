// @vitest-environment node
import { NextRequest } from "next/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import type { ServerSession } from "@/shared/api-client/server";
import { decodeSession } from "@/shared/session/server-constants";
import { makeMe } from "@/test/fixtures";

const fetchSession = vi.hoisted(() =>
  vi.fn<(input: unknown) => Promise<ServerSession>>(),
);
vi.mock("@/shared/api-client/server", () => ({ fetchSession }));

import { config, proxy } from "./proxy";

const base = "http://localhost:8088";

function request(path: string, headers: Record<string, string> = {}) {
  return new NextRequest(new URL(path, base), {
    headers: {
      host: "localhost:8088",
      "x-forwarded-proto": "http",
      "x-forwarded-host": "localhost:8088",
      "x-forwarded-for": "203.0.113.7",
      "x-request-id": "req-edge-1",
      cookie: "serviceflow_session=abc",
      ...headers,
    },
  });
}

const authenticated = (
  role: Parameters<typeof makeMe>[0] extends { role?: infer R } | undefined
    ? R
    : never = "owner",
) =>
  ({
    status: "authenticated",
    me: makeMe({ role }),
    requestId: "req-edge-1",
    serverNow: 1_800_000_000_000,
  }) as ServerSession;

beforeEach(() => {
  fetchSession.mockReset();
  vi.stubEnv("WEB_SESSION_SIGNING_KEY", "k".repeat(64));
  vi.stubEnv(
    "WEB_PUBLIC_ORIGINS",
    "http://localhost:8088,https://localhost:8443",
  );
});
afterEach(() => {
  vi.unstubAllEnvs();
});

describe("access guard (proxy.ts)", () => {
  it("forwards the visitor's cookie, the request id and the scheme and host set by the edge to the API (no client address)", async () => {
    fetchSession.mockResolvedValue(authenticated());

    await proxy(
      request("/dashboard", {
        "x-forwarded-proto": "https",
        "x-forwarded-host": "localhost:8443",
      }),
    );

    expect(fetchSession).toHaveBeenCalledExactlyOnceWith({
      cookie: "serviceflow_session=abc",
      requestId: "req-edge-1",
      forwardedProto: "https",
      forwardedHost: "localhost:8443",
    });
  });

  it("a protected path without a session redirects to the login with the way back, on the origin the browser used", async () => {
    fetchSession.mockResolvedValue({
      status: "anonymous",
      reason: "unauthenticated",
      requestId: "req-edge-1",
    });

    const response = await proxy(
      request("/work-orders?view=board", {
        "x-forwarded-proto": "https",
        "x-forwarded-host": "localhost:8443",
      }),
    );

    expect(response.status).toBe(307);
    expect(response.headers.get("location")).toBe(
      "https://localhost:8443/login?next=%2Fwork-orders%3Fview%3Dboard",
    );
    expect(response.headers.get("x-sf-guard-request-id")).toBe("req-edge-1");
    expect(response.headers.get("cache-control")).toBe("no-store");
  });

  it.each([
    ["session_expired", "/session-expired"],
    ["session_revoked", "/session-revoked"],
    ["unauthenticated", "/login"],
  ] as const)("a 401 %s goes to %s (FLW-14)", async (reason, screen) => {
    fetchSession.mockResolvedValue({
      status: "anonymous",
      reason,
      requestId: null,
    });

    const response = await proxy(request("/account"));

    expect(response.headers.get("location")).toBe(
      `${base}${screen}?next=%2Faccount`,
    );
  });

  it("drops the _rsc plumbing of a client navigation from the way back and keeps the real query", async () => {
    fetchSession.mockResolvedValue({
      status: "anonymous",
      reason: "unauthenticated",
      requestId: null,
    });

    const response = await proxy(request("/customers?search=ana&_rsc=abc123"));

    expect(response.headers.get("location")).toBe(
      `${base}/login?next=${encodeURIComponent("/customers?search=ana")}`,
    );
  });

  it("a session passes the request on and hands the session to the layout in a request header", async () => {
    fetchSession.mockResolvedValue(authenticated("technician"));

    const response = await proxy(request("/my-work"));

    expect(response.status).toBe(200);
    const passed = response.headers.get("x-middleware-request-x-sf-session");
    expect(passed).toBeTruthy();
    const decoded = decodeSession(passed as string);
    expect(decoded?.me.membership.role_key).toBe("technician");
    expect(response.headers.get("x-middleware-request-x-sf-pathname")).toBe(
      "/my-work",
    );
  });

  it("never copies a Set-Cookie to the response (the guard only reads the API)", async () => {
    fetchSession.mockResolvedValue(authenticated());

    const response = await proxy(request("/dashboard"));

    expect(response.headers.get("set-cookie")).toBeNull();
  });

  it("a session header sent by the client is replaced by the real one, or removed", async () => {
    const forged = Buffer.from(
      JSON.stringify({
        me: { user: { name: "Intruso" }, membership: { role_key: "owner" } },
      }),
    ).toString("base64url");

    fetchSession.mockResolvedValue({
      status: "unavailable",
      requestId: null,
      httpStatus: 0,
    });
    const unavailable = await proxy(
      request("/dashboard", { "x-sf-session": forged }),
    );
    expect(
      unavailable.headers.get("x-middleware-request-x-sf-session"),
    ).toBeNull();

    fetchSession.mockResolvedValue(authenticated());
    const real = await proxy(request("/dashboard", { "x-sf-session": forged }));
    const decoded = decodeSession(
      real.headers.get("x-middleware-request-x-sf-session") as string,
    );
    expect(decoded?.me.user.name).toBe("Marta Oliveira");

    const pub = await proxy(request("/signup", { "x-sf-session": forged }));
    expect(pub.headers.get("x-middleware-request-x-sf-session")).toBeNull();
  });

  it("a redirect never takes its origin from the Host or X-Forwarded-Host sent by the client", async () => {
    fetchSession.mockResolvedValue({
      status: "anonymous",
      reason: "unauthenticated",
      requestId: null,
    });

    for (const [proto, host, expected] of [
      ["http", "evil.example", "http://localhost:8088"],
      ["https", "evil.example", "https://localhost:8443"],
      ["http", "evil.example:8088", "http://localhost:8088"],
      ["https", "localhost:8443", "https://localhost:8443"],
    ]) {
      const response = await proxy(
        request("/dashboard", {
          host: "evil.example",
          "x-forwarded-proto": proto as string,
          "x-forwarded-host": host as string,
        }),
      );
      expect(response.headers.get("location")).toBe(
        `${expected}/login?next=%2Fdashboard`,
      );
    }
  });

  it("without WEB_PUBLIC_ORIGINS the guard fails loudly instead of trusting the request", async () => {
    vi.stubEnv("WEB_PUBLIC_ORIGINS", "");
    fetchSession.mockResolvedValue({
      status: "anonymous",
      reason: "unauthenticated",
      requestId: null,
    });

    await expect(proxy(request("/dashboard"))).rejects.toThrow(
      /WEB_PUBLIC_ORIGINS/,
    );
  });

  it("when the API cannot be reached it shows the unavailable page with 503, it does not send the user to the login", async () => {
    fetchSession.mockResolvedValue({
      status: "unavailable",
      requestId: "req-edge-1",
      httpStatus: 503,
    });

    const response = await proxy(request("/dashboard"));

    expect(response.status).toBe(503);
    expect(response.headers.get("x-middleware-rewrite")).toContain(
      "/service-unavailable",
    );
    expect(response.headers.get("location")).toBeNull();
  });

  it.each([
    "/signup",
    "/forgot-password",
    "/reset-password/abc123",
    "/invite/abc123",
    "/session-expired",
    "/session-revoked",
    "/service-unavailable",
  ])("the public path %s is not checked (no call to the API)", async (path) => {
    const response = await proxy(request(path));

    expect(response.status).toBe(200);
    expect(fetchSession).not.toHaveBeenCalled();
  });

  it("/login with a session goes to the home of the role, or to a safe next path", async () => {
    fetchSession.mockResolvedValue(authenticated("technician"));
    expect((await proxy(request("/login"))).headers.get("location")).toBe(
      `${base}/my-work`,
    );

    fetchSession.mockResolvedValue(authenticated("owner"));
    expect(
      (await proxy(request("/login?next=%2Faccount"))).headers.get("location"),
    ).toBe(`${base}/account`);
    expect(
      (await proxy(request("/login?next=%2F%2Fevil.example"))).headers.get(
        "location",
      ),
    ).toBe(`${base}/dashboard`);
  });

  it("/login without a session is shown (and the API is asked once)", async () => {
    fetchSession.mockResolvedValue({
      status: "anonymous",
      reason: "unauthenticated",
      requestId: null,
    });

    const response = await proxy(request("/login"));

    expect(response.status).toBe(200);
    expect(fetchSession).toHaveBeenCalledTimes(1);
  });

  it("the matcher skips prefetches, so they never renew the session", () => {
    const [entry] = config.matcher as Array<{
      source: string;
      missing: Array<{ type: string; key: string; value?: string }>;
    }>;

    expect(entry?.missing).toEqual([
      { type: "header", key: "next-router-prefetch" },
      { type: "header", key: "purpose", value: "prefetch" },
    ]);
    const matcher = new RegExp(
      `^${entry?.source.replace("/((?!", "/(?!").replace(").*)", ").*")}$`,
    );
    expect(matcher.test("/dashboard")).toBe(true);
    expect(matcher.test("/_next/static/chunks/app.js")).toBe(false);
    expect(matcher.test("/brand/mark.svg")).toBe(false);
    expect(matcher.test("/favicon.ico")).toBe(false);
  });
});
