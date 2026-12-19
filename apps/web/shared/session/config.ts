/**
 * Session warning (auth-authz.md 6).
 *
 * OWNER DECISION STILL OPEN: what the warning does when the user chose "lembrar-me".
 *   "absolute_only"      Option A (documented proposal, the default): with "lembrar-me" there is no inactivity warning
 *                        (the server restores the session silently with the device token); the only warning comes 2 min
 *                        before the 30 day limit and has no "Continuar conectado" button.
 *   "idle_and_absolute"  Option B: keep the 2 h inactivity warning with "lembrar-me" too.
 * To switch, change `rememberMe` below (nothing else, and nothing on the server). Without "lembrar-me" the behavior is
 * the same in both options: inactivity warning with "Continuar conectado", and a warning without the button near the
 * 12 h absolute limit.
 */
export type RememberMeWarning = "absolute_only" | "idle_and_absolute";

export type SessionWarningConfig = {
  /** How long before the end the warning appears (2 minutes) */
  warnBeforeMs: number;
  rememberMe: RememberMeWarning;
};

export const SESSION_WARNING: SessionWarningConfig = {
  warnBeforeMs: 2 * 60 * 1000,
  rememberMe: "absolute_only",
};
