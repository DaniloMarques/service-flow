import type { SessionTimes } from "./warning";

export type SessionInfoInput = {
  idle_expires_at: string;
  absolute_expires_at: string;
  remember?: boolean;
};

export type SessionStore = {
  get: () => SessionTimes;
  subscribe: (listener: () => void) => () => void;
  /** The current instant on the server clock (client clock plus the offset measured at the bootstrap) */
  now: () => number;
  /** From the body of /auth/me, login or keep-alive */
  applyInfo: (info: SessionInfoInput) => void;
  /** From the X-Session-* headers of any authenticated response */
  applyHeaders: (idle: string, absolute: string) => void;
  /**
   * A navigation goes through the access guard, which calls GET /auth/me and renews the inactivity time on the
   * server. The store mirrors that: the idle end moves forward by the window last seen.
   */
  touchActivity: () => void;
};

/**
 * Per instance state (one per provider, never a module global: the server renders many users in one process).
 * `serverNow` is the server clock at the moment `initial` was read; the offset keeps the timer right when the
 * computer clock is wrong.
 */
export function createSessionStore(
  initial: SessionInfoInput,
  serverNow: number,
  clientNow: () => number = Date.now,
): SessionStore {
  const offset = serverNow - clientNow();
  const now = () => clientNow() + offset;
  const listeners = new Set<() => void>();

  let idleWindowMs = Math.max(
    0,
    Date.parse(initial.idle_expires_at) - serverNow,
  );
  let times: SessionTimes = {
    idleExpiresAt: Date.parse(initial.idle_expires_at),
    absoluteExpiresAt: Date.parse(initial.absolute_expires_at),
    remember: initial.remember ?? false,
  };

  function set(next: SessionTimes) {
    if (
      next.idleExpiresAt === times.idleExpiresAt &&
      next.absoluteExpiresAt === times.absoluteExpiresAt &&
      next.remember === times.remember
    ) {
      return;
    }
    times = next;
    listeners.forEach((listener) => listener());
  }

  function applyTimes(idle: string, absolute: string, remember?: boolean) {
    const idleAt = Date.parse(idle);
    const absoluteAt = Date.parse(absolute);
    if (Number.isNaN(idleAt) || Number.isNaN(absoluteAt)) return;
    const window = idleAt - now();
    if (window > 60_000) idleWindowMs = window;
    set({
      idleExpiresAt: idleAt,
      absoluteExpiresAt: absoluteAt,
      remember: remember ?? times.remember,
    });
  }

  return {
    get: () => times,
    subscribe: (listener) => {
      listeners.add(listener);
      return () => listeners.delete(listener);
    },
    now,
    applyInfo: (info) =>
      applyTimes(info.idle_expires_at, info.absolute_expires_at, info.remember),
    applyHeaders: (idle, absolute) => applyTimes(idle, absolute),
    touchActivity: () => {
      if (idleWindowMs > 0)
        set({ ...times, idleExpiresAt: now() + idleWindowMs });
    },
  };
}
