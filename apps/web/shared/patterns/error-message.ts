import { ApiError } from "@/shared/api-client";
import { formatWait, m } from "@/shared/i18n";

/**
 * One short sentence for an API failure, for a toast or a line of text (conventions.md 7.1). The
 * status decides, in our words: the `detail` of the server is a fallback for developers and never reaches the person
 * for these statuses. A 422 with field errors is not a message: it goes under the fields (useFormFeedback).
 */
export function errorMessage(error: unknown): string {
  if (!(error instanceof ApiError)) return m.failure.unexpected;

  switch (error.kind) {
    case "network":
      return m.failure.network;
    case "unauthenticated":
      return m.failure.unauthenticated;
    case "forbidden":
      return m.failure.forbidden;
    case "not_found":
      return m.failure.notFound;
    case "conflict":
      return m.failure.conflict;
    case "validation":
      return m.failure.validation;
    case "rate_limited":
      return m.failure.rateLimited(formatWait(error.retryAfterSeconds ?? 60));
    default:
      return m.failure.unexpected;
  }
}
