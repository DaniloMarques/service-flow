/**
 * The origin that a redirect of the access guard points to. It comes from WEB_PUBLIC_ORIGINS (the origins the app
 * is really served on), never from the Host header: the edge proxy reports the host and scheme the browser used in
 * X-Forwarded-*, and those only choose among the configured origins. An unknown host gets the first origin of the same
 * scheme, or the first origin.
 */
export function configuredOrigins(): string[] {
  const origins = (process.env.WEB_PUBLIC_ORIGINS ?? "")
    .split(",")
    .map((origin) => origin.trim().replace(/\/$/, ""))
    .filter(Boolean);
  // A deployment error, not a client error: let it surface
  if (origins.length === 0) throw new Error("WEB_PUBLIC_ORIGINS is not set");
  return origins;
}

export function publicOrigin(
  forwardedProto: string | null,
  forwardedHost: string | null,
): string {
  const origins = configuredOrigins();
  const scheme = forwardedProto === "https" ? "https" : "http";
  const wanted = forwardedHost ? `${scheme}://${forwardedHost}` : null;
  return (
    origins.find((origin) => origin === wanted) ??
    origins.find((origin) => origin.startsWith(`${scheme}://`)) ??
    origins[0]
  );
}
