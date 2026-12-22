import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { json, problem } from "@/test/fixtures";

import { ApiError } from "./errors";
import { api, configureApiClient } from "./request";

function stubFetch(
  ...answers: Array<Response | Error | ((request: Request) => Response)>
) {
  const calls: Request[] = [];
  const mock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const request = new Request(
      new URL(String(input), "http://localhost:8088"),
      init,
    );
    calls.push(request);
    const next = answers.shift();
    if (next === undefined) throw new Error("unexpected extra request");
    if (next instanceof Error) throw next;
    return typeof next === "function" ? next(request) : next;
  });
  vi.stubGlobal("fetch", mock);
  return { calls, mock };
}

const noContent = () => new Response(null, { status: 204 });

describe("api client", () => {
  beforeEach(() => {
    document.cookie = "XSRF-TOKEN=; Max-Age=0; path=/";
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    configureApiClient({});
  });

  it("reads with credentials, Accept JSON and a request id, and returns the envelope", async () => {
    const { calls, mock } = stubFetch(
      json(200, { data: { ok: true } }, { "x-request-id": "srv-1" }),
    );

    const result = await api.get("/auth/me");

    expect(result.status).toBe(200);
    expect(result.requestId).toBe("srv-1");
    expect(calls[0]?.headers.get("accept")).toBe("application/json");
    expect(calls[0]?.headers.get("x-request-id")).toMatch(
      /^[A-Za-z0-9._-]{8,64}$/,
    );
    expect(calls[0]?.headers.get("x-xsrf-token")).toBeNull();
    expect(mock.mock.calls[0]?.[1]).toMatchObject({
      credentials: "same-origin",
      cache: "no-store",
    });
    expect(calls[0]?.url).toBe("http://localhost:8088/api/v1/auth/me");
  });

  it("fetches the CSRF cookie before the first mutation and copies it, decoded, into X-XSRF-TOKEN", async () => {
    const { calls } = stubFetch(
      (request) => {
        expect(new URL(request.url).pathname).toBe("/sanctum/csrf-cookie");
        document.cookie = "XSRF-TOKEN=abc%3D%3D; path=/";
        return noContent();
      },
      json(200, { data: {} }),
    );

    await api.post("/auth/login", {
      body: { email: "a@b.test", password: "x", remember: false },
    });

    expect(calls.map((c) => new URL(c.url).pathname)).toEqual([
      "/sanctum/csrf-cookie",
      "/api/v1/auth/login",
    ]);
    expect(calls[1]?.headers.get("x-xsrf-token")).toBe("abc==");
    expect(calls[1]?.headers.get("content-type")).toBe("application/json");
    expect(await calls[1]?.json()).toEqual({
      email: "a@b.test",
      password: "x",
      remember: false,
    });
  });

  it("does not ask for the cookie again when it is already there", async () => {
    document.cookie = "XSRF-TOKEN=present; path=/";
    const { calls } = stubFetch(noContent());

    await api.post("/auth/logout");

    expect(calls).toHaveLength(1);
    expect(calls[0]?.headers.get("x-xsrf-token")).toBe("present");
  });

  it("on 419 renews the CSRF cookie and repeats the request once", async () => {
    document.cookie = "XSRF-TOKEN=old; path=/";
    const { calls } = stubFetch(
      problem(419, "csrf_token_mismatch"),
      () => {
        document.cookie = "XSRF-TOKEN=fresh; path=/";
        return noContent();
      },
      noContent(),
    );

    const result = await api.post("/auth/logout");

    expect(result.status).toBe(204);
    expect(calls.map((c) => `${c.method} ${new URL(c.url).pathname}`)).toEqual([
      "POST /api/v1/auth/logout",
      "GET /sanctum/csrf-cookie",
      "POST /api/v1/auth/logout",
    ]);
    expect(calls[2]?.headers.get("x-xsrf-token")).toBe("fresh");
  });

  it("gives up after the second 419 (the repeat happens only once)", async () => {
    document.cookie = "XSRF-TOKEN=old; path=/";
    const { calls } = stubFetch(
      problem(419, "csrf_token_mismatch"),
      noContent(),
      problem(419, "csrf_token_mismatch"),
    );

    await expect(api.post("/auth/logout")).rejects.toMatchObject({
      status: 419,
      code: "csrf_token_mismatch",
    });
    expect(calls).toHaveLength(3);
  });

  it("turns a 429 into a typed error with Retry-After, without repeating the request", async () => {
    stubFetch(
      problem(
        429,
        "rate_limited",
        { retry_after_seconds: 30 },
        { "retry-after": "42" },
      ),
    );

    const error = await api.get("/auth/me").catch((e: unknown) => e);

    expect(error).toBeInstanceOf(ApiError);
    expect(error).toMatchObject({
      status: 429,
      code: "rate_limited",
      retryAfterSeconds: 42,
      isRateLimited: true,
    });
  });

  it("keeps the members of the problem beyond the standard ones (blocking_orders of a 409)", async () => {
    stubFetch(
      problem(409, "technician_has_active_orders", {
        blocking_orders: [
          { id: "o-1", number: "OS-2026-000123", status: "scheduled" },
        ],
        blocking_orders_total: 1,
      }),
    );

    const error = await api
      .post("/users/{user_id}/deactivate", { path: { user_id: "u-1" } })
      .catch((e: unknown) => e);

    expect(error).toBeInstanceOf(ApiError);
    expect((error as ApiError).extensions).toEqual({
      blocking_orders: [
        { id: "o-1", number: "OS-2026-000123", status: "scheduled" },
      ],
      blocking_orders_total: 1,
    });
    expect((error as ApiError).code).toBe("technician_has_active_orders");
  });

  it("turns a 422 into field errors with stable codes", async () => {
    document.cookie = "XSRF-TOKEN=t; path=/";
    stubFetch(
      problem(422, "validation_failed", {
        errors: {
          password: [{ code: "password_too_common", message: "Senha comum." }],
        },
      }),
    );

    const error = (await api
      .put("/auth/me/password", {
        body: { current_password: "a", password: "b" },
      })
      .catch((e: unknown) => e)) as ApiError;

    expect(error.isValidation).toBe(true);
    expect(error.fieldErrors.password?.[0]?.code).toBe("password_too_common");
    expect(error.requestId).toBe("req-test-1");
  });

  it.each(["unauthenticated", "session_expired", "session_revoked"] as const)(
    "reports a 401 %s to the shell hook and rejects with the same code",
    async (code) => {
      const onAuthFailure = vi.fn();
      configureApiClient({ onAuthFailure });
      stubFetch(problem(401, code));

      const error = (await api
        .get("/auth/me")
        .catch((e: unknown) => e)) as ApiError;

      expect(error.authFailure).toBe(code);
      expect(onAuthFailure).toHaveBeenCalledExactlyOnceWith(code);
    },
  );

  it("does not call the hook when the caller asks to ignore the auth failure (logout)", async () => {
    document.cookie = "XSRF-TOKEN=t; path=/";
    const onAuthFailure = vi.fn();
    configureApiClient({ onAuthFailure });
    stubFetch(problem(401, "session_expired"));

    await expect(
      api.post("/auth/logout", { ignoreAuthFailure: true }),
    ).rejects.toMatchObject({ status: 401 });
    expect(onAuthFailure).not.toHaveBeenCalled();
  });

  it("hands the X-Session-* headers of every response to the session timer", async () => {
    const onSessionHeaders = vi.fn();
    configureApiClient({ onSessionHeaders });
    stubFetch(
      json(
        200,
        { data: {} },
        {
          "x-session-idle-expires-at": "2026-12-19T20:00:00Z",
          "x-session-absolute-expires-at": "2026-12-20T08:00:00Z",
        },
      ),
    );

    await api.get("/auth/me");

    expect(onSessionHeaders).toHaveBeenCalledWith(
      expect.objectContaining({
        idleExpiresAt: "2026-12-19T20:00:00Z",
        absoluteExpiresAt: "2026-12-20T08:00:00Z",
      }),
    );
  });

  it("sends the same Idempotency-Key it was given", async () => {
    document.cookie = "XSRF-TOKEN=t; path=/";
    const { calls } = stubFetch(noContent());

    await api.post("/auth/logout", { idempotencyKey: "form-key-1" });

    expect(calls[0]?.headers.get("idempotency-key")).toBe("form-key-1");
  });

  it("a network failure is a typed error with status 0", async () => {
    stubFetch(new TypeError("Failed to fetch"));

    const error = (await api
      .get("/auth/me")
      .catch((e: unknown) => e)) as ApiError;

    expect(error).toBeInstanceOf(ApiError);
    expect(error.isNetwork).toBe(true);
    expect(error.status).toBe(0);
  });

  it("an error with no readable body still has a stable code", async () => {
    stubFetch(
      new Response("<html>bad gateway</html>", {
        status: 502,
        headers: { "content-type": "text/html" },
      }),
    );

    await expect(api.get("/auth/me")).rejects.toMatchObject({
      status: 502,
      code: "http_502",
    });
  });
});
