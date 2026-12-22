import { afterEach, describe, expect, it, vi } from "vitest";

import { json, mockApi, problem } from "@/test/fixtures";

import { ApiError } from "./errors";
import { fetchCursorPage, fetchPage } from "./lists";
import { api } from "./request";

afterEach(() => {
  vi.unstubAllGlobals();
});

describe("fetchPage (offset lists, conventions.md 4)", () => {
  const page = {
    data: [{ id: "c-1", name: "Padaria Sol" }],
    meta: { page: 2, per_page: 25, total: 31, last_page: 2, from: 26, to: 26 },
    links: {
      first: "/api/v1/customers?page=1",
      last: null,
      prev: null,
      next: null,
    },
  };

  it("sends page, per_page, sort and the filters as the query and returns items, meta and links", async () => {
    const calls = mockApi({
      "GET /api/v1/customers": json(200, page, { "x-request-id": "req-9" }),
    });

    const result = await fetchPage("/customers", {
      query: { page: 2, per_page: 25, sort: "name", search: "padaria" },
    });

    expect(new URL(calls[0]!.url).search).toBe(
      "?page=2&per_page=25&sort=name&search=padaria",
    );
    expect(calls[0]!.headers.get("Accept")).toBe("application/json");
    expect(result.items).toEqual(page.data);
    expect(result.meta.total).toBe(31);
    expect(result.links.first).toBe("/api/v1/customers?page=1");
    expect(result.requestId).toBe("req-9");
  });

  it("puts the path parameter in the URL, encoded", async () => {
    const calls = mockApi({
      "GET /api/v1/customers/abc/addresses": json(200, { ...page }),
    });

    await fetchPage("/customers/{customer_id}/addresses", {
      path: { customer_id: "abc" },
    });

    expect(new URL(calls[0]!.url).pathname).toBe(
      "/api/v1/customers/abc/addresses",
    );
  });

  it("carries the abort signal of the screen, so that a superseded request is cancelled", async () => {
    const calls = mockApi({ "GET /api/v1/customers": json(200, page) });
    const controller = new AbortController();

    await fetchPage("/customers", { signal: controller.signal });
    expect(calls[0]!.signal.aborted).toBe(false);

    controller.abort();
    expect(calls[0]!.signal.aborted).toBe(true);
  });
});

describe("fetchCursorPage (cursor lists)", () => {
  it("sends limit and cursor and returns the cursor meta", async () => {
    const calls = mockApi({
      "GET /api/v1/work-orders/w-1/history": json(200, {
        data: [],
        meta: {
          limit: 25,
          has_more: true,
          next_cursor: "abc.def",
          prev_cursor: null,
        },
      }),
    });

    const result = await fetchCursorPage(
      "/work-orders/{work_order_id}/history",
      {
        path: { work_order_id: "w-1" },
        query: { limit: 25, cursor: "prev.sig" },
      },
    );

    expect(new URL(calls[0]!.url).search).toBe("?limit=25&cursor=prev.sig");
    expect(result.meta).toMatchObject({
      has_more: true,
      next_cursor: "abc.def",
    });
  });
});

describe("the failures of the API arrive as ApiError with the kind of the status (conventions.md 7.1)", () => {
  const cases: [number, string, string][] = [
    [401, "session_expired", "unauthenticated"],
    [403, "forbidden", "forbidden"],
    [404, "not_found", "not_found"],
    [409, "customer_has_open_orders", "conflict"],
    [422, "validation_failed", "validation"],
    [429, "rate_limited", "rate_limited"],
    [500, "internal_error", "unexpected"],
  ];

  it.each(cases)(
    "%i %s is kind %s, with the stable code and the request id",
    async (status, code, kind) => {
      mockApi({
        "GET /api/v1/customers": problem(
          status,
          code,
          status === 422
            ? { errors: { search: [{ code: "too_short", message: "x" }] } }
            : {},
          status === 429 ? { "retry-after": "30" } : {},
        ),
      });

      const error = await fetchPage("/customers").catch((e: unknown) => e);

      expect(error).toBeInstanceOf(ApiError);
      expect((error as ApiError).kind).toBe(kind);
      expect((error as ApiError).status).toBe(status);
      expect((error as ApiError).code).toBe(code);
      expect((error as ApiError).requestId).toBe("req-test-1");
      if (status === 429)
        expect((error as ApiError).retryAfterSeconds).toBe(30);
      if (status === 422)
        expect((error as ApiError).fieldErrors.search?.[0]?.code).toBe(
          "too_short",
        );
    },
  );

  it("a request that never got an answer is the network kind", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn().mockRejectedValue(new TypeError("Failed to fetch")),
    );

    const error = await fetchPage("/customers").catch((e: unknown) => e);

    expect((error as ApiError).kind).toBe("network");
    expect((error as ApiError).isNetwork).toBe(true);
  });
});

describe("a mutation with an Idempotency-Key (conventions.md 10)", () => {
  it("sends the key, the CSRF header and the JSON body, and reads the 201 envelope", async () => {
    const calls = mockApi({
      "POST /api/v1/customers": json(
        201,
        { data: { id: "c-9" } },
        { "idempotency-replayed": "false" },
      ),
    });

    const { status, data, headers } = await api.post("/customers", {
      body: { type: "person", name: "Ana" } as never,
      idempotencyKey: "0b7e9c2a-0000-4000-8000-000000000001",
    });

    expect(status).toBe(201);
    expect((data as { data: { id: string } }).data.id).toBe("c-9");
    expect(headers.get("idempotency-replayed")).toBe("false");
    expect(calls.at(-1)!.headers.get("Idempotency-Key")).toBe(
      "0b7e9c2a-0000-4000-8000-000000000001",
    );
    expect(calls.at(-1)!.headers.get("X-XSRF-TOKEN")).toBe("test-token");
    expect(calls.at(-1)!.headers.get("Content-Type")).toBe("application/json");
  });

  it("a 422 idempotency_key_reuse is a validation kind error with its stable code", async () => {
    mockApi({
      "POST /api/v1/customers": problem(422, "idempotency_key_reuse"),
    });

    const error = await api
      .post("/customers", { body: {} as never, idempotencyKey: "k" })
      .catch((e: unknown) => e);

    expect((error as ApiError).code).toBe("idempotency_key_reuse");
    expect((error as ApiError).kind).toBe("validation");
  });

  it("renews the CSRF cookie and repeats the request once after a 419", async () => {
    let attempt = 0;
    const calls = mockApi({
      "POST /api/v1/customers": () => {
        attempt += 1;
        return attempt === 1
          ? problem(419, "csrf_token_mismatch")
          : json(201, { data: { id: "c-1" } });
      },
    });

    const result = await api.post("/customers", {
      body: {} as never,
      idempotencyKey: "k-1",
    });

    expect(result.status).toBe(201);
    const posts = calls.filter((c) => c.method === "POST");
    expect(posts).toHaveLength(2);
    // The retry is the same request: same key, so the server cannot create twice
    expect(posts[1]!.headers.get("Idempotency-Key")).toBe("k-1");
  });
});
