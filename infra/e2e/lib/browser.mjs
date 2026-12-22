// Real browser helpers (Playwright's library driving the Chromium of the Alpine package, `make test-e2e`).
import { chromium } from "playwright-core";

import { env, sessionIdFromCookie, valkey } from "./stack.mjs";

export async function launch() {
  return chromium.launch({
    executablePath: process.env.CHROMIUM_PATH ?? "/usr/bin/chromium",
    args: ["--no-sandbox", "--disable-gpu", "--disable-dev-shm-usage"],
  });
}

const DEV_ONLY_REACT_TIMING = /^Failed to execute 'measure' on 'Performance': 'CatchAllPage' cannot have a negative time stamp\.$/;

/**
 * A fresh browser context (own cookies) with a collector of the problems a user would not see in the interface:
 * errors printed to the console (hydration, React, CSP) and uncaught exceptions. The 4xx lines that Chromium prints
 * for a failed request are expected on the error screens and are not collected. One more is left out: the exception that React
 * 19 in `next dev` throws from `performance.measure` ("'CatchAllPage' cannot have a negative time stamp") when an async server
 * component answers a 404. It comes from the performance track of the React dev tools, appears only in development, and shows on any
 * 404 with the current Chromium of the throwaway container (checked with the Owner and with the Technician); it is not a defect of a screen.
 * The filter names the one component of the 404 route (`CatchAllPage`): the same exception from any other component is a real finding.
 */
export async function newSession(browser, { viewport = { width: 1440, height: 900 }, javaScriptEnabled = true } = {}) {
  const context = await browser.newContext({ viewport, ignoreHTTPSErrors: true, javaScriptEnabled, locale: "pt-BR" });
  const problems = [];
  const watch = (page) => {
    page.on("console", (message) => {
      if (message.type() === "error" && !/Failed to load resource/.test(message.text())) problems.push(`console: ${message.text()}`);
    });
    page.on("pageerror", (error) => {
      if (!DEV_ONLY_REACT_TIMING.test(error.message)) problems.push(`exception: ${error.message}`);
    });
  };
  context.on("page", watch);
  const page = await context.newPage();
  return { context, page, problems };
}

export async function signInThroughTheForm(page, base, email, { password = env.password, next, remember = false } = {}) {
  const target = next ? `/login?next=${encodeURIComponent(next)}` : "/login";
  await page.goto(new URL(target, base).href);
  await page.getByLabel("E-mail").fill(email);
  await page.getByLabel("Senha", { exact: true }).fill(password);
  if (remember) await page.getByRole("checkbox", { name: "Lembrar-me por 30 dias" }).check();
  await page.getByRole("button", { name: "Entrar" }).click();
}

/** The id of the server side session behind the session cookie of the browser context. */
export async function sessionIdOf(context) {
  const cookies = await context.cookies();
  const cookie = cookies.find((c) => c.name === "__Host-serviceflow_session" || c.name === "serviceflow_session");
  if (!cookie) throw new Error("no session cookie in the browser");
  return sessionIdFromCookie(cookie.value);
}

/** What the 2 h of inactivity do on the server: the session disappears from Valkey (the cookie stays in the browser). */
export async function expireSessionOf(context) {
  const id = await sessionIdOf(context);
  const keys = await valkey(env.sessionDb, "KEYS", `*${id}`);
  if (keys.length === 0) throw new Error("session not found in Valkey");
  for (const key of keys) await valkey(env.sessionDb, "DEL", key);
}

/** Ends the session of a context at the end of a test (leaves nothing behind). A session that is gone already is fine. */
export async function signOut(context, base) {
  const cookies = await context.cookies();
  const xsrf = cookies.find((c) => c.name === "XSRF-TOKEN");
  const hasSession = cookies.some((c) => c.name.endsWith("serviceflow_session"));
  if (!hasSession) return;
  await context.request.post(new URL("/api/v1/auth/logout", base).href, {
    headers: { Accept: "application/json", "X-XSRF-TOKEN": xsrf ? decodeURIComponent(xsrf.value) : "" },
    failOnStatusCode: false,
  });
}
