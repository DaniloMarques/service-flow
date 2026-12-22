import type { Schemas } from "./types";

export type FieldError = Schemas["FieldError"];

/** The three 401 codes of the contract (conventions.md 3.4). The interface treats them as three different screens. */
export type AuthFailureCode =
  "unauthenticated" | "session_expired" | "session_revoked";

export const AUTH_FAILURE_CODES: readonly AuthFailureCode[] = [
  "unauthenticated",
  "session_expired",
  "session_revoked",
];

export function isAuthFailureCode(value: unknown): value is AuthFailureCode {
  return (
    typeof value === "string" &&
    (AUTH_FAILURE_CODES as readonly string[]).includes(value)
  );
}

/** What an error means to the interface, by HTTP status (conventions.md 7.1): the screen reacts to the kind, never to text. */
export type FailureKind =
  | "network"
  | "unauthenticated"
  | "forbidden"
  | "not_found"
  | "conflict"
  | "validation"
  | "rate_limited"
  | "unexpected";

type ProblemBody = Partial<Schemas["Problem"]> & {
  errors?: Record<string, FieldError[]>;
  retry_after_seconds?: number;
};

const STANDARD_MEMBERS = [
  "type",
  "title",
  "status",
  "detail",
  "instance",
  "code",
  "request_id",
  "errors",
  "retry_after_seconds",
];

function extensionsOf(body: object): Record<string, unknown> {
  return Object.fromEntries(
    Object.entries(body).filter(([key]) => !STANDARD_MEMBERS.includes(key)),
  );
}

/**
 * A response that is not a success, as a typed error: the HTTP status, the stable `code` of the RFC 9457 body
 * (the interface decides and translates by code, never by text), the `request_id` for support and the field errors
 * of a 422. `status` 0 means the request never got an answer (network failure, timeout).
 */
export class ApiError extends Error {
  readonly status: number;
  readonly code: string;
  readonly requestId: string | null;
  readonly fieldErrors: Record<string, FieldError[]>;
  /** Seconds from `Retry-After` of a 429 */
  readonly retryAfterSeconds: number | null;
  /** The members of the problem body beyond the standard ones, for example `blocking_orders` of a 409 */
  readonly extensions: Record<string, unknown>;

  constructor(init: {
    status: number;
    code: string;
    message: string;
    requestId?: string | null;
    fieldErrors?: Record<string, FieldError[]>;
    retryAfterSeconds?: number | null;
    extensions?: Record<string, unknown>;
  }) {
    super(init.message);
    this.name = "ApiError";
    this.status = init.status;
    this.code = init.code;
    this.requestId = init.requestId ?? null;
    this.fieldErrors = init.fieldErrors ?? {};
    this.retryAfterSeconds = init.retryAfterSeconds ?? null;
    this.extensions = init.extensions ?? {};
  }

  get kind(): FailureKind {
    switch (this.status) {
      case 0:
        return "network";
      case 401:
        return "unauthenticated";
      case 403:
        return "forbidden";
      case 404:
        return "not_found";
      case 409:
        return "conflict";
      case 422:
        return "validation";
      case 429:
        return "rate_limited";
      default:
        return "unexpected";
    }
  }

  get isNetwork(): boolean {
    return this.status === 0;
  }

  get isRateLimited(): boolean {
    return this.status === 429;
  }

  get isValidation(): boolean {
    return this.status === 422 && Object.keys(this.fieldErrors).length > 0;
  }

  get authFailure(): AuthFailureCode | null {
    return this.status === 401 && isAuthFailureCode(this.code)
      ? this.code
      : null;
  }

  static network(cause: unknown): ApiError {
    const error = new ApiError({
      status: 0,
      code: "network_error",
      message: cause instanceof Error ? cause.message : "Network error",
    });
    error.cause = cause;
    return error;
  }

  /** Builds the error from a failed response. Never throws: an unreadable body becomes a generic code. */
  static async fromResponse(response: Response): Promise<ApiError> {
    let body: ProblemBody = {};
    try {
      const type = response.headers.get("content-type") ?? "";
      if (type.includes("json")) body = (await response.json()) as ProblemBody;
    } catch {
      body = {};
    }

    const header = Number.parseInt(
      response.headers.get("retry-after") ?? "",
      10,
    );
    const retryAfter = Number.isFinite(header)
      ? header
      : typeof body.retry_after_seconds === "number"
        ? body.retry_after_seconds
        : null;

    return new ApiError({
      status: response.status,
      code:
        typeof body.code === "string" ? body.code : `http_${response.status}`,
      message: body.detail ?? body.title ?? `HTTP ${response.status}`,
      requestId: body.request_id ?? response.headers.get("x-request-id"),
      fieldErrors: body.errors ?? {},
      retryAfterSeconds: retryAfter,
      extensions: extensionsOf(body),
    });
  }
}
