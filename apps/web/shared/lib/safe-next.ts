import { isPublicPath } from "./routes";

const MAX_LENGTH = 512;

/**
 * Validates the "return to" path that travels in `?next=` (FLW-14). Only a relative path of this application is
 * accepted: it must start with a single slash, have no backslash or control character (a browser would strip a tab
 * and read `/<TAB>/host` as `//host`), stay on the same origin when parsed and not point back to a public auth screen.
 * Anything else is dropped (null) and the caller uses the home of the role: no open redirect.
 */
export function safeNextPath(value: unknown): string | null {
  if (
    typeof value !== "string" ||
    value.length === 0 ||
    value.length > MAX_LENGTH
  )
    return null;
  if (!value.startsWith("/") || value.startsWith("//")) return null;
  if (/[\u0000-\u001f\u007f\\]/.test(value)) return null;

  let parsed: URL;
  try {
    parsed = new URL(value, "http://return.invalid");
  } catch {
    return null;
  }
  if (parsed.origin !== "http://return.invalid") return null;
  if (isPublicPath(parsed.pathname)) return null;

  return value;
}
