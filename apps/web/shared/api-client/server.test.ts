import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { json, makeMe, problem } from "@/test/fixtures";

import { fetchSession } from "./server";

const forwarded = {
  cookie: "serviceflow_session=abc",
  requestId: "req-guard-1",
  forwardedFor: "203.0.113.9",
  forwardedProto: "https",
  forwardedHost: "localhost:8443",
};

describe("server side session read", () => {
  beforeEach(() => {
    vi.stubEnv("API_INTERNAL_URL", "http://proxy:8081");
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    vi.unstubAllEnvs();
  });

  it("calls GET /auth/me on the internal listener with the cookie, the request id and the forwarded address and scheme", async () => {
    const fetchMock = vi.fn(async () =>
      json(200, { data: makeMe() }, { "x-request-id": "req-guard-1" }),
    );
    vi.stubGlobal("fetch", fetchMock);

    const result = await fetchSession(forwarded);

    expect(result.status).toBe("authenticated");
    const [url, init] = fetchMock.mock.calls[0] as unknown as [
      string,
      RequestInit,
    ];
    expect(url).toBe("http://proxy:8081/api/v1/auth/me");
    expect(init.method).toBe("GET");
    expect(init.cache).toBe("no-store");
    expect(init.headers).toMatchObject({
      Cookie: "serviceflow_session=abc",
      "X-Request-Id": "req-guard-1",
      "X-Forwarded-For": "203.0.113.9",
      "X-Forwarded-Proto": "https",
      "X-Forwarded-Host": "localhost:8443",
      Accept: "application/json",
    });
  });

  it("never exposes a Set-Cookie of the API: the answer is reduced to the session data", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () => {
        const response = json(200, { data: makeMe() });
        response.headers.append(
          "set-cookie",
          "serviceflow_session=rotated; Path=/; HttpOnly",
        );
        return response;
      }),
    );

    const result = await fetchSession(forwarded);

    expect(JSON.stringify(result)).not.toMatch(/rotated|set-cookie/i);
  });

  it.each(["unauthenticated", "session_expired", "session_revoked"] as const)(
    "maps a 401 %s",
    async (code) => {
      vi.stubGlobal(
        "fetch",
        vi.fn(async () => problem(401, code)),
      );

      expect(await fetchSession(forwarded)).toMatchObject({
        status: "anonymous",
        reason: code,
      });
    },
  );

  it("an unknown 401 code is a plain unauthenticated", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () => problem(401, "something_new")),
    );

    expect(await fetchSession(forwarded)).toMatchObject({
      status: "anonymous",
      reason: "unauthenticated",
    });
  });

  it.each([429, 500, 503])(
    "a %s is unavailable, never a logout",
    async (status) => {
      vi.stubGlobal(
        "fetch",
        vi.fn(async () => problem(status, "internal_error")),
      );

      expect(await fetchSession(forwarded)).toMatchObject({
        status: "unavailable",
        httpStatus: status,
      });
    },
  );

  it("a network failure or a timeout is unavailable", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () => Promise.reject(new TypeError("fetch failed"))),
    );

    expect(await fetchSession(forwarded)).toMatchObject({
      status: "unavailable",
      httpStatus: 0,
    });
  });

  it("a 200 without a user is unavailable (the answer is not trusted)", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () => json(200, { data: {} })),
    );

    expect(await fetchSession(forwarded)).toMatchObject({
      status: "unavailable",
    });
  });

  it.each([null, "", "XSRF-TOKEN=abc", "theme=dark; other=1"])(
    "a visitor with no session cookie (%j) is anonymous without calling the API",
    async (cookie) => {
      const fetchMock = vi.fn();
      vi.stubGlobal("fetch", fetchMock);

      const result = await fetchSession({ ...forwarded, cookie });

      expect(result).toMatchObject({
        status: "anonymous",
        reason: "unauthenticated",
      });
      expect(fetchMock).not.toHaveBeenCalled();
    },
  );

  it.each([
    "serviceflow_session=abc",
    "__Host-serviceflow_session=abc",
    "serviceflow_remember=abc",
    "__Host-serviceflow_remember=abc",
    "XSRF-TOKEN=x; serviceflow_session=abc",
  ])(
    "a cookie that can carry a session (%s) is sent to the API",
    async (cookie) => {
      const fetchMock = vi.fn(async () => json(200, { data: makeMe() }));
      vi.stubGlobal("fetch", fetchMock);

      await fetchSession({ ...forwarded, cookie });

      expect(fetchMock).toHaveBeenCalledTimes(1);
    },
  );

  it("fails loudly when the internal URL is not configured", async () => {
    vi.stubEnv("API_INTERNAL_URL", "");

    await expect(fetchSession(forwarded)).rejects.toThrow(/API_INTERNAL_URL/);
  });
});
