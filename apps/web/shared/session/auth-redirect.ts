import type { AuthFailureCode } from "@/shared/api-client";
import { hardNavigate } from "@/shared/lib/navigate";

const SCREENS: Record<AuthFailureCode, string> = {
  session_expired: "/session-expired",
  session_revoked: "/session-revoked",
  unauthenticated: "/login",
};

let redirecting = false;

/** Test helper: the flag lives as long as the page, a test needs a fresh page. */
export function resetAuthRedirect(): void {
  redirecting = false;
}

/**
 * FLW-14: a 401 sends the user to the screen of its code with the current page as the way back. A hard navigation on
 * purpose: it drops all client state of the previous session. Several parallel 401s redirect only once.
 */
export function goToAuthScreen(code: AuthFailureCode, returnTo?: string): void {
  if (redirecting) return;
  redirecting = true;
  const here =
    returnTo ?? `${window.location.pathname}${window.location.search}`;
  hardNavigate(`${SCREENS[code]}?next=${encodeURIComponent(here)}`);
}

export function authScreenPath(code: AuthFailureCode, next: string): string {
  return `${SCREENS[code]}?next=${encodeURIComponent(next)}`;
}
