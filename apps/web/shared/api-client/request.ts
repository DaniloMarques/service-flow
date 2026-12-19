import { readXsrfToken } from "./csrf";
import { ApiError, type AuthFailureCode } from "./errors";
import type { paths } from "./schema";
import type {
  ApiResult,
  HttpMethod,
  PathsWith,
  RequestOptions,
  ResponseBody,
} from "./types";

/**
 * Browser side API client (ADR-0013 C-A): a thin wrapper over fetch with the types of the generated OpenAPI contract.
 * Same origin through the proxy, so cookies travel with `credentials: "same-origin"`; the CSRF token is copied from
 * the XSRF-TOKEN cookie into X-XSRF-TOKEN; a 419 renews the cookie and repeats the request once; a 429 becomes an
 * error carrying Retry-After; a 401 is reported to the shell, which decides the screen (FLW-14).
 */

const BASE = "/api/v1";
const TIMEOUT_MS = 30_000;

export type SessionHeaders = {
  idleExpiresAt: string;
  absoluteExpiresAt: string;
  /** `Date` of the response (server clock), when the browser exposes it */
  serverDate: string | null;
};

export type ClientHooks = {
  /** Called for every response that carries X-Session-* (conventions.md 3.3), the source of the session timer */
  onSessionHeaders?: (headers: SessionHeaders) => void;
  /** Called for a 401; `request.ignoreAuthFailure` skips it */
  onAuthFailure?: (code: AuthFailureCode) => void;
};

let hooks: ClientHooks = {};

/** Registers the hooks of the shell. Returns the function that removes them. */
export function configureApiClient(next: ClientHooks): () => void {
  hooks = next;
  return () => {
    if (hooks === next) hooks = {};
  };
}

export function newRequestId(): string {
  if (
    typeof crypto !== "undefined" &&
    typeof crypto.randomUUID === "function"
  ) {
    return crypto.randomUUID();
  }
  return Array.from({ length: 4 }, () =>
    Math.random().toString(16).slice(2, 10).padEnd(8, "0"),
  ).join("");
}

let pendingCsrf: Promise<void> | null = null;

/** GET /sanctum/csrf-cookie: (re)issues the XSRF-TOKEN cookie. Repeated after login, logout and password change. */
export function refreshCsrfCookie(): Promise<void> {
  pendingCsrf ??= fetch("/sanctum/csrf-cookie", {
    credentials: "same-origin",
    headers: { Accept: "application/json", "X-Request-Id": newRequestId() },
    cache: "no-store",
  })
    .then(async (response) => {
      if (!response.ok) throw await ApiError.fromResponse(response);
    })
    .catch((error: unknown) => {
      throw error instanceof ApiError ? error : ApiError.network(error);
    })
    .finally(() => {
      pendingCsrf = null;
    });
  return pendingCsrf;
}

async function csrfToken(): Promise<string> {
  let token = readXsrfToken(document.cookie);
  if (!token) {
    await refreshCsrfCookie();
    token = readXsrfToken(document.cookie);
  }
  return token ?? "";
}

function buildUrl(
  path: string,
  options: {
    path?: Record<string, string | number>;
    query?: Record<string, unknown>;
  },
): string {
  let url = path;
  for (const [key, value] of Object.entries(options.path ?? {})) {
    url = url.replace(`{${key}}`, encodeURIComponent(String(value)));
  }
  const query = new URLSearchParams();
  for (const [key, value] of Object.entries(options.query ?? {})) {
    if (value !== undefined && value !== null) query.set(key, String(value));
  }
  const text = query.toString();
  return `${BASE}${url}${text ? `?${text}` : ""}`;
}

type LooseOptions = {
  headers?: Record<string, string>;
  signal?: AbortSignal;
  idempotencyKey?: string;
  body?: unknown;
  path?: Record<string, string | number>;
  query?: Record<string, unknown>;
  ignoreAuthFailure?: boolean;
};

async function send(
  method: HttpMethod,
  path: string,
  options: LooseOptions,
  retried: boolean,
): Promise<Response> {
  const headers: Record<string, string> = {
    Accept: "application/json",
    "X-Request-Id": newRequestId(),
    ...options.headers,
  };
  if (options.idempotencyKey)
    headers["Idempotency-Key"] = options.idempotencyKey;
  if (options.body !== undefined) headers["Content-Type"] = "application/json";
  if (method !== "get") headers["X-XSRF-TOKEN"] = await csrfToken();

  const signal = options.signal
    ? AbortSignal.any([options.signal, AbortSignal.timeout(TIMEOUT_MS)])
    : AbortSignal.timeout(TIMEOUT_MS);

  let response: Response;
  try {
    response = await fetch(buildUrl(path, options), {
      method: method.toUpperCase(),
      headers,
      body:
        options.body === undefined ? undefined : JSON.stringify(options.body),
      credentials: "same-origin",
      cache: "no-store",
      signal,
    });
  } catch (error) {
    if (options.signal?.aborted) throw error;
    throw ApiError.network(error);
  }

  if (response.status === 419 && !retried) {
    await refreshCsrfCookie();
    return send(method, path, options, true);
  }
  return response;
}

function reportSession(response: Response): void {
  const idle = response.headers.get("x-session-idle-expires-at");
  const absolute = response.headers.get("x-session-absolute-expires-at");
  if (idle && absolute) {
    hooks.onSessionHeaders?.({
      idleExpiresAt: idle,
      absoluteExpiresAt: absolute,
      serverDate: response.headers.get("date"),
    });
  }
}

async function request<P extends keyof paths, M extends HttpMethod>(
  method: M,
  path: P,
  loose: LooseOptions,
): Promise<ApiResult<ResponseBody<P, M>>> {
  const response = await send(method, path, loose, false);
  reportSession(response);

  if (!response.ok) {
    const error = await ApiError.fromResponse(response);
    const failure = error.authFailure;
    if (failure && !loose.ignoreAuthFailure) hooks.onAuthFailure?.(failure);
    throw error;
  }

  const data =
    response.status === 204
      ? undefined
      : ((await response.json()) as ResponseBody<P, M>);
  return {
    status: response.status,
    data: data as ResponseBody<P, M>,
    requestId: response.headers.get("x-request-id"),
    headers: response.headers,
  };
}

type Extra = { ignoreAuthFailure?: boolean };

// Optional options only when the operation needs none (for example GET /auth/me).
type Args<P extends keyof paths, M extends HttpMethod> =
  object extends RequestOptions<P, M>
    ? [options?: RequestOptions<P, M> & Extra]
    : [options: RequestOptions<P, M> & Extra];

export const api = {
  get: <P extends PathsWith<"get">>(path: P, ...args: Args<P, "get">) =>
    request<P, "get">("get", path, (args[0] ?? {}) as LooseOptions),
  post: <P extends PathsWith<"post">>(path: P, ...args: Args<P, "post">) =>
    request<P, "post">("post", path, (args[0] ?? {}) as LooseOptions),
  put: <P extends PathsWith<"put">>(path: P, ...args: Args<P, "put">) =>
    request<P, "put">("put", path, (args[0] ?? {}) as LooseOptions),
  patch: <P extends PathsWith<"patch">>(path: P, ...args: Args<P, "patch">) =>
    request<P, "patch">("patch", path, (args[0] ?? {}) as LooseOptions),
  delete: <P extends PathsWith<"delete">>(
    path: P,
    ...args: Args<P, "delete">
  ) => request<P, "delete">("delete", path, (args[0] ?? {}) as LooseOptions),
};
