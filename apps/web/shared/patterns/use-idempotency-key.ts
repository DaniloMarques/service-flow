"use client";

import * as React from "react";

import { newRequestId } from "@/shared/api-client";

/** The payload with its keys sorted, so that the same content in another property order is the same payload. */
function canonical(value: unknown): string {
  if (Array.isArray(value)) return `[${value.map(canonical).join(",")}]`;
  if (value && typeof value === "object") {
    return `{${Object.entries(value as Record<string, unknown>)
      .sort(([a], [b]) => (a < b ? -1 : 1))
      .map(([key, item]) => `${JSON.stringify(key)}:${canonical(item)}`)
      .join(",")}}`;
  }
  return JSON.stringify(value) ?? "null";
}

/**
 * The `Idempotency-Key` of a creation form (conventions.md 10, FLW-07). The key is generated when the form opens
 * and sent again as it is when the same content is retried (network failure, 429, double click): the server then
 * answers with the stored response instead of creating a second record. If the content changed since the last attempt
 * a new key is made, because the same key with another body is a 422 `idempotency_key_reuse`. After a success, `done()`
 * starts a new key for the next creation.
 */
export function useIdempotencyKey() {
  const state = React.useRef<{ key: string; payload: string | null }>({
    key: newRequestId(),
    payload: null,
  });

  const forPayload = React.useCallback((payload: unknown): string => {
    const text = canonical(payload);
    if (state.current.payload !== null && state.current.payload !== text) {
      state.current = { key: newRequestId(), payload: null };
    }
    state.current.payload = text;
    return state.current.key;
  }, []);

  const done = React.useCallback(() => {
    state.current = { key: newRequestId(), payload: null };
  }, []);

  return { forPayload, done };
}
