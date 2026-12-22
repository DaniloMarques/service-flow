/** Routes that never need a session (the guard in proxy.ts and the return path check use the same list). */
export const PUBLIC_PREFIXES = [
  "/login",
  "/signup",
  "/forgot-password",
  "/reset-password",
  "/invite",
  "/session-expired",
  "/session-revoked",
  "/service-unavailable",
] as const;

export function isPublicPath(pathname: string): boolean {
  return PUBLIC_PREFIXES.some(
    (prefix) => pathname === prefix || pathname.startsWith(`${prefix}/`),
  );
}

/** First screen after signing in (sitemap 6, FLW-02): the technician goes to "Minhas ordens". */
export function homeFor(role: string): string {
  if (role === "technician") return "/my-work";
  if (role === "customer") return "/portal";
  return "/dashboard";
}
