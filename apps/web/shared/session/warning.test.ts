import { describe, expect, it, vi } from "vitest";

import { SESSION_WARNING, type SessionWarningConfig } from "./config";
import { createSessionStore } from "./store";
import {
  MAX_TIMER_MS,
  nextCheckDelay,
  planWarning,
  type SessionTimes,
} from "./warning";

const MIN = 60_000;
const HOUR = 60 * MIN;
const DAY = 24 * HOUR;
const T0 = Date.UTC(2026, 11, 19, 12, 0, 0);

const optionA: SessionWarningConfig = {
  warnBeforeMs: 2 * MIN,
  rememberMe: "absolute_only",
};
const optionB: SessionWarningConfig = {
  warnBeforeMs: 2 * MIN,
  rememberMe: "idle_and_absolute",
};

const times = (overrides: Partial<SessionTimes>): SessionTimes => ({
  idleExpiresAt: T0 + 2 * HOUR,
  absoluteExpiresAt: T0 + 12 * HOUR,
  remember: false,
  ...overrides,
});

describe("planWarning", () => {
  it("without remember me, the warning is about inactivity and comes 2 minutes before the 2 h end", () => {
    expect(planWarning(times({}), optionA)).toEqual({
      kind: "idle",
      endsAt: T0 + 2 * HOUR,
      showAt: T0 + 2 * HOUR - 2 * MIN,
    });
  });

  it("near the 12 h absolute limit the warning is about the limit, which has no keep alive", () => {
    const plan = planWarning(
      times({
        idleExpiresAt: T0 + 12 * HOUR + HOUR,
        absoluteExpiresAt: T0 + 12 * HOUR,
      }),
      optionA,
    );
    expect(plan.kind).toBe("absolute");
    expect(plan.endsAt).toBe(T0 + 12 * HOUR);
  });

  it("option A (default): with remember me there is no inactivity warning, only the one near the 30 days", () => {
    const plan = planWarning(
      times({ remember: true, absoluteExpiresAt: T0 + 30 * DAY }),
      optionA,
    );
    expect(plan).toEqual({
      kind: "absolute",
      endsAt: T0 + 30 * DAY,
      showAt: T0 + 30 * DAY - 2 * MIN,
    });
  });

  it("option B: with remember me the 2 h inactivity warning stays", () => {
    const plan = planWarning(
      times({ remember: true, absoluteExpiresAt: T0 + 30 * DAY }),
      optionB,
    );
    expect(plan.kind).toBe("idle");
    expect(plan.endsAt).toBe(T0 + 2 * HOUR);
  });

  it("the shipped default is option A (the documented proposal) and a 2 minute lead", () => {
    expect(SESSION_WARNING).toEqual({
      warnBeforeMs: 2 * MIN,
      rememberMe: "absolute_only",
    });
  });
});

describe("nextCheckDelay", () => {
  it("waits for the start of the warning, then for the end", () => {
    const plan = planWarning(times({}), optionA);
    expect(nextCheckDelay(T0, plan)).toBe(2 * HOUR - 2 * MIN);
    expect(nextCheckDelay(plan.showAt + 10, plan)).toBe(2 * MIN - 10);
  });

  it("splits a wait longer than setTimeout allows (30 days)", () => {
    const plan = planWarning(
      times({ remember: true, absoluteExpiresAt: T0 + 30 * DAY }),
      optionA,
    );
    expect(nextCheckDelay(T0, plan)).toBe(MAX_TIMER_MS);
  });

  it("is zero when the end has passed", () => {
    const plan = planWarning(times({}), optionA);
    expect(nextCheckDelay(plan.endsAt + 5000, plan)).toBe(0);
  });
});

describe("session store", () => {
  const info = (idleInMs: number, absoluteInMs: number, remember = false) => ({
    idle_expires_at: new Date(T0 + idleInMs).toISOString(),
    absolute_expires_at: new Date(T0 + absoluteInMs).toISOString(),
    remember,
  });

  it("uses the server clock: a computer clock one hour ahead does not move the end of the session", () => {
    const store = createSessionStore(
      info(2 * HOUR, 12 * HOUR),
      T0,
      () => T0 + HOUR,
    );
    expect(store.now()).toBe(T0);
    expect(store.get().idleExpiresAt - store.now()).toBe(2 * HOUR);
  });

  it("applies the X-Session-* headers and tells the subscribers only when something changed", () => {
    const store = createSessionStore(info(2 * HOUR, 12 * HOUR), T0, () => T0);
    const listener = vi.fn();
    store.subscribe(listener);

    store.applyHeaders(
      new Date(T0 + 2 * HOUR).toISOString(),
      new Date(T0 + 12 * HOUR).toISOString(),
    );
    expect(listener).not.toHaveBeenCalled();

    store.applyHeaders(
      new Date(T0 + 3 * HOUR).toISOString(),
      new Date(T0 + 12 * HOUR).toISOString(),
    );
    expect(listener).toHaveBeenCalledTimes(1);
    expect(store.get().idleExpiresAt).toBe(T0 + 3 * HOUR);
  });

  it("ignores an unreadable date", () => {
    const store = createSessionStore(info(2 * HOUR, 12 * HOUR), T0, () => T0);
    store.applyHeaders("not a date", "also not");
    expect(store.get().idleExpiresAt).toBe(T0 + 2 * HOUR);
  });

  it("a navigation moves the idle end forward by the window seen before (the guard renews it on the server)", () => {
    let clock = T0;
    const store = createSessionStore(
      info(2 * HOUR, 12 * HOUR),
      T0,
      () => clock,
    );
    clock = T0 + 90 * MIN;
    store.touchActivity();
    expect(store.get().idleExpiresAt).toBe(T0 + 90 * MIN + 2 * HOUR);
    expect(store.get().absoluteExpiresAt).toBe(T0 + 12 * HOUR);
  });

  it("keeps the remember flag from the body of /auth/me", () => {
    const store = createSessionStore(
      info(2 * HOUR, 30 * DAY, true),
      T0,
      () => T0,
    );
    expect(store.get().remember).toBe(true);
    store.applyHeaders(
      new Date(T0 + 2 * HOUR).toISOString(),
      new Date(T0 + 30 * DAY).toISOString(),
    );
    expect(store.get().remember).toBe(true);
  });
});
