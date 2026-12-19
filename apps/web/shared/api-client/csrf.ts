const COOKIE = "XSRF-TOKEN";

/** The value of the XSRF-TOKEN cookie, URL decoded, or null (the cookie is readable on purpose, conventions.md 8.2). */
export function readXsrfToken(cookieString: string): string | null {
  for (const part of cookieString.split(";")) {
    const [name, ...rest] = part.trim().split("=");
    if (name === COOKIE) {
      try {
        return decodeURIComponent(rest.join("="));
      } catch {
        return null;
      }
    }
  }
  return null;
}
