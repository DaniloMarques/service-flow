import { act, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { configureApiClient } from "@/shared/api-client";
import { json, problem } from "@/test/fixtures";

import type { SessionWarningConfig } from "./config";
import { SessionWarning } from "./session-warning";
import { createSessionStore } from "./store";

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

function storeAt(idleInMs: number, absoluteInMs: number, remember = false) {
  return createSessionStore(
    {
      idle_expires_at: new Date(T0 + idleInMs).toISOString(),
      absolute_expires_at: new Date(T0 + absoluteInMs).toISOString(),
      remember,
    },
    T0,
  );
}

// React applies the state set by a timer and runs the next effect when act ends: step the clock, never jump it
async function advance(ms: number) {
  let left = ms;
  while (left > 0) {
    const step = Math.min(left, 30 * MIN);
    await act(() => vi.advanceTimersByTimeAsync(step));
    left -= step;
  }
}

const sessionBody = (
  idleInMs: number,
  absoluteInMs: number,
  remember = false,
) => ({
  data: {
    idle_expires_at: new Date(Date.now() + idleInMs).toISOString(),
    absolute_expires_at: new Date(Date.now() + absoluteInMs).toISOString(),
    remember,
  },
});

describe("session warning with a simulated clock", () => {
  beforeEach(() => {
    vi.useFakeTimers({ shouldAdvanceTime: false });
    vi.setSystemTime(T0);
    document.cookie = "XSRF-TOKEN=t; path=/";
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    configureApiClient({});
  });

  it("stays quiet until 2 minutes before the inactivity end, then asks for Continuar conectado", async () => {
    render(
      <SessionWarning store={storeAt(2 * HOUR, 12 * HOUR)} config={optionA} />,
    );
    expect(screen.queryByRole("dialog")).toBeNull();

    await advance(2 * HOUR - 2 * MIN - 1000);
    expect(screen.queryByRole("dialog")).toBeNull();

    await advance(1500);
    const dialog = screen.getByRole("dialog", {
      name: "Sua sessão vai terminar",
    });
    expect(dialog).toHaveTextContent(
      "A sessão termina em 2 minutos. Continue conectado",
    );
    expect(
      screen.getByRole("button", { name: "Continuar conectado" }),
    ).toBeInTheDocument();
  });

  it("Continuar conectado calls keep-alive, takes the new instants and closes the warning", async () => {
    const fetchMock = vi.fn(async () =>
      json(200, sessionBody(2 * HOUR, 11 * HOUR)),
    );
    vi.stubGlobal("fetch", fetchMock);
    const store = storeAt(2 * HOUR, 12 * HOUR);
    render(<SessionWarning store={store} config={optionA} />);
    await advance(2 * HOUR - MIN);

    fireEvent.click(
      screen.getByRole("button", { name: "Continuar conectado" }),
    );
    await advance(10);

    const [url, init] = fetchMock.mock.calls[0] as unknown as [
      string,
      RequestInit,
    ];
    expect(url).toBe("/api/v1/auth/session/keep-alive");
    expect(init.method).toBe("POST");
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(store.get().idleExpiresAt).toBeGreaterThan(T0 + 2 * HOUR);
  });

  it("shows a message and keeps the dialog when the renewal fails", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () => problem(500, "internal_error")),
    );
    render(
      <SessionWarning store={storeAt(2 * HOUR, 12 * HOUR)} config={optionA} />,
    );
    await advance(2 * HOUR - MIN);

    fireEvent.click(
      screen.getByRole("button", { name: "Continuar conectado" }),
    );
    await advance(10);

    expect(screen.getByRole("dialog")).toHaveTextContent(
      "Não foi possível renovar a sessão",
    );
  });

  it("near the 12 h absolute limit it warns without the Continuar conectado button", async () => {
    render(
      <SessionWarning store={storeAt(13 * HOUR, 12 * HOUR)} config={optionA} />,
    );

    await advance(12 * HOUR - MIN);

    const dialog = screen.getByRole("dialog");
    expect(dialog).toHaveTextContent("por limite de tempo");
    expect(
      screen.queryByRole("button", { name: "Continuar conectado" }),
    ).toBeNull();
    expect(screen.getByRole("button", { name: "Entendi" })).toBeInTheDocument();
  });

  it("option A: with remember me there is no warning at 2 h, only 2 minutes before the 30 days", async () => {
    render(
      <SessionWarning
        store={storeAt(2 * HOUR, 30 * DAY, true)}
        config={optionA}
      />,
    );

    await advance(2 * HOUR);
    expect(screen.queryByRole("dialog")).toBeNull();

    await advance(30 * DAY - 2 * HOUR - MIN);
    const dialog = screen.getByRole("dialog");
    expect(dialog).toHaveTextContent("por limite de tempo");
    expect(
      screen.queryByRole("button", { name: "Continuar conectado" }),
    ).toBeNull();
  });

  it("option B: with remember me the 2 h warning with Continuar conectado stays", async () => {
    render(
      <SessionWarning
        store={storeAt(2 * HOUR, 30 * DAY, true)}
        config={optionB}
      />,
    );

    await advance(2 * HOUR - MIN);

    expect(
      screen.getByRole("button", { name: "Continuar conectado" }),
    ).toBeInTheDocument();
  });

  it("at the end of the session it confirms once with GET /auth/me, and a 401 reaches the shell hook", async () => {
    const onAuthFailure = vi.fn();
    configureApiClient({ onAuthFailure });
    const fetchMock = vi.fn(async () => problem(401, "session_expired"));
    vi.stubGlobal("fetch", fetchMock);
    render(
      <SessionWarning store={storeAt(2 * HOUR, 12 * HOUR)} config={optionA} />,
    );

    await advance(2 * HOUR + 5000);

    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect((fetchMock.mock.calls[0] as unknown as [string])[0]).toBe(
      "/api/v1/auth/me",
    );
    expect(onAuthFailure).toHaveBeenCalledExactlyOnceWith("session_expired");

    await advance(10 * MIN);
    expect(fetchMock).toHaveBeenCalledTimes(1);
  });

  it("when another tab renewed the session, the confirmation takes the new end and nothing else happens", async () => {
    const fetchMock = vi.fn(async () =>
      json(200, { data: { session: sessionBody(2 * HOUR, 10 * HOUR).data } }),
    );
    vi.stubGlobal("fetch", fetchMock);
    const store = storeAt(2 * HOUR, 12 * HOUR);
    render(<SessionWarning store={store} config={optionA} />);

    await advance(2 * HOUR + 5000);

    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(store.get().idleExpiresAt).toBeGreaterThan(T0 + 2 * HOUR + 5000);
  });

  it("closing the warning with Esc dismisses it for that end instant only", async () => {
    render(
      <SessionWarning store={storeAt(2 * HOUR, 12 * HOUR)} config={optionA} />,
    );
    await advance(2 * HOUR - MIN);

    fireEvent.keyDown(screen.getByRole("dialog"), { key: "Escape" });

    expect(screen.queryByRole("dialog")).toBeNull();
  });
});
