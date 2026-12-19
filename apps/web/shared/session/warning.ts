import type { SessionWarningConfig } from "./config";

export type SessionTimes = {
  /** epoch ms, server clock */
  idleExpiresAt: number;
  absoluteExpiresAt: number;
  remember: boolean;
};

export type WarningPlan = {
  /** "idle" shows "Continuar conectado"; "absolute" only asks the user to save and sign in again */
  kind: "idle" | "absolute";
  endsAt: number;
  showAt: number;
};

/**
 * Which limit ends the session first, and when to warn. Pure: the caller supplies the clock.
 * With "lembrar-me" and option A the inactivity limit is ignored (the device token restores the session in silence).
 */
export function planWarning(
  times: SessionTimes,
  config: SessionWarningConfig,
): WarningPlan {
  const watchIdle =
    !times.remember || config.rememberMe === "idle_and_absolute";
  const idleEnd = watchIdle ? times.idleExpiresAt : Number.POSITIVE_INFINITY;
  const kind = times.absoluteExpiresAt <= idleEnd ? "absolute" : "idle";
  const endsAt = Math.min(idleEnd, times.absoluteExpiresAt);

  return { kind, endsAt, showAt: endsAt - config.warnBeforeMs };
}

/** setTimeout stores a signed 32 bit number: a 30 day wait must be split. */
export const MAX_TIMER_MS = 2 ** 31 - 1;

export function nextCheckDelay(now: number, plan: WarningPlan): number {
  const target = now < plan.showAt ? plan.showAt : plan.endsAt;
  return Math.max(0, Math.min(target - now, MAX_TIMER_MS));
}
