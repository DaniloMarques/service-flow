import { vi } from "vitest";

import type { Me } from "@/shared/api-client";

type Role = Me["membership"]["role_key"];

/** A fictitious `GET /auth/me` answer. `idleInMs` and `absoluteInMs` are relative to `now`. */
export function makeMe(
  options: {
    role?: Role;
    name?: string;
    now?: number;
    idleInMs?: number;
    absoluteInMs?: number;
    remember?: boolean;
    permissions?: Me["permissions"];
  } = {},
): Me {
  const now = options.now ?? Date.now();
  const role = options.role ?? "owner";
  return {
    user: {
      id: "0193a5c2-7b1e-7001-9a1b-000000000001",
      name: options.name ?? "Marta Oliveira",
      email: "marta@example.test",
    },
    company: {
      id: "0193a5c2-7b1e-7064-9a1b-000000000064",
      name: "Empresa Demo Refrigeração",
      locale: "pt-BR",
      currency_code: "BRL",
      timezone: "America/Sao_Paulo",
      has_logo: false,
    },
    membership: {
      role_key: role,
      role_name: role,
      status: "active",
      joined_at: "2026-12-01T12:00:00Z",
    },
    memberships: [
      {
        company_id: "0193a5c2-7b1e-7064-9a1b-000000000064",
        company_name: "Empresa Demo Refrigeração",
        role_key: role,
        is_active_context: true,
      },
    ],
    permissions: options.permissions ?? { "customers.view": "all" },
    technician_id: null,
    session: {
      idle_expires_at: new Date(
        now + (options.idleInMs ?? 2 * 60 * 60 * 1000),
      ).toISOString(),
      absolute_expires_at: new Date(
        now + (options.absoluteInMs ?? 12 * 60 * 60 * 1000),
      ).toISOString(),
      remember: options.remember ?? false,
    },
  } as Me;
}

/** A Problem Details (RFC 9457) response like the API sends. */
export function problem(
  status: number,
  code: string,
  extra: Record<string, unknown> = {},
  headers: Record<string, string> = {},
): Response {
  return new Response(
    JSON.stringify({
      type: `urn:serviceflow:problem:${code}`,
      title: code,
      status,
      detail: `detail of ${code}`,
      code,
      request_id: "req-test-1",
      ...extra,
    }),
    {
      status,
      headers: {
        "content-type": "application/problem+json",
        "x-request-id": "req-test-1",
        ...headers,
      },
    },
  );
}

export function json(
  status: number,
  body: unknown,
  headers: Record<string, string> = {},
): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "content-type": "application/json", ...headers },
  });
}

type Handler = Response | ((request: Request) => Response | Promise<Response>);

/**
 * Replaces fetch with a router of "METHOD /path" handlers. The CSRF cookie route answers by itself and sets a token,
 * as the real one does. Returns the list of requests made, in order.
 */
export function mockApi(routes: Record<string, Handler>) {
  const calls: Request[] = [];
  const stub = async (input: RequestInfo | URL, init?: RequestInit) => {
    // Vitest cannot read the bytes of a jsdom Blob (a file chosen in a form): the request keeps its method and headers
    const body = init?.body instanceof Blob ? undefined : init?.body;
    const request = new Request(
      new URL(String(input), "http://localhost:8088"),
      {
        ...init,
        body,
      },
    );
    calls.push(request);
    const path = new URL(request.url).pathname;
    if (path === "/sanctum/csrf-cookie") {
      document.cookie = "XSRF-TOKEN=test-token; path=/";
      return new Response(null, { status: 204 });
    }
    const handler = routes[`${request.method} ${path}`];
    if (!handler) throw new Error(`no mock for ${request.method} ${path}`);
    return typeof handler === "function" ? handler(request) : handler.clone();
  };
  vi.stubGlobal("fetch", vi.fn(stub));
  return calls;
}
