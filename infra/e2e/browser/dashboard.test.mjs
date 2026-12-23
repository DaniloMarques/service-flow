// make test-e2e (second part): the panel of SCR-07 in a REAL Chromium, through the real Nginx, over the DEMONSTRATION data (`make seed-demo`, which the
// make target runs before and undoes after, whatever the result). The numbers that do not depend on the date (open, in progress, overdue, without a deadline)
// are fixed by the seed; the ones that do (completed in the month) are compared with what the API says to the same session.
// US-DSH-01 to 05, US-WO-35, BR-DASH-00 to 04, BR-PER-04, UX-28.
import assert from "node:assert/strict";
import { after, afterEach, before, beforeEach, describe, test } from "node:test";

import { launch, newSession, signInThroughTheForm, signOut } from "../lib/browser.mjs";
import { env, resetLimiter, users } from "../lib/stack.mjs";

let browser;
const open = [];
const base = env.http;

before(async () => {
  browser = await launch();
});
after(async () => {
  await browser.close();
});
beforeEach(resetLimiter);

async function signedIn(user, landing, options) {
  const created = await newSession(browser, options);
  open.push({ ...created, base });
  await signInThroughTheForm(created.page, base, user);
  await created.page.waitForURL(landing);
  return created;
}

afterEach(async () => {
  for (const { context, problems } of open.splice(0)) {
    await signOut(context, base);
    await context.close();
    assert.deepEqual(problems, [], "the browser reported errors");
  }
});

/** The API as the signed in browser calls it (the cookie of the context): the second witness for what the screen says. */
function apiOf(context) {
  return async (urlPath) => {
    const response = await context.request.fetch(new URL(`/api/v1${urlPath}`, base).href, { headers: { Accept: "application/json" }, failOnStatusCode: false });
    assert.ok(response.ok(), `GET ${urlPath} answered ${response.status()}`);
    return response.json();
  };
}

const overflow = (page) => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);

/** The big number of a cell, read from the link that carries its whole name ("7 ordens atrasadas, ver lista"). */
async function cellNumber(page, pattern) {
  const link = page.getByRole("region", { name: "Indicadores das ordens" }).getByRole("link", { name: pattern });
  await link.waitFor();
  return Number.parseInt((await link.getAttribute("aria-label")).split(" ")[0], 10);
}

describe("painel (SCR-07)", () => {
  test("the Dispatcher sees the numbers of the demonstration data, and each cell leads to the list already filtered with the same count (US-DSH-01 to 03, US-WO-35)", async () => {
    const { page, context } = await signedIn(users.dispatcherA, "**/dashboard");
    const api = apiOf(context);
    await page.getByRole("heading", { level: 1, name: "Painel" }).waitFor();
    const card = page.getByRole("region", { name: "Indicadores das ordens" });
    await card.waitFor();

    // fixed by the seed of company A: 12 open (5 + 3 + 4), 6 in progress (4 + 2), 7 overdue, 3 without a deadline
    const open = await cellNumber(page, /ordens abertas, ver lista/);
    const running = await cellNumber(page, /ordens em andamento, ver lista/);
    const overdue = await cellNumber(page, /ordens atrasadas, ver lista/);
    const completed = await cellNumber(page, /ordens concluídas no período, ver lista/);
    assert.deepEqual([open, running, overdue], [12, 6, 7]);
    assert.ok(completed >= 1, "orders completed in the month");
    await card.getByRole("link", { name: "3 ativas sem prazo" }).waitFor();

    // the screen says what the API says to the same session
    const data = (await api("/dashboard")).data;
    assert.deepEqual([data.open.total, data.in_progress.total, data.overdue.total, data.completed.total, data.overdue.without_due_date_total], [open, running, overdue, completed, 3]);
    assert.equal(data.scope, "company");

    // "Atrasadas há mais tempo": at most five, the longest first, with the number and the customer
    const longest = page.getByRole("region", { name: "Atrasadas há mais tempo" });
    assert.equal(await longest.getByRole("listitem").count(), 5);
    assert.match(await longest.getByRole("listitem").getByRole("link").first().getAttribute("aria-label"), /^OS-\d{4}-\d{6}, .+, atrasada há \d+ dias?$/);
    // the bars: five statuses, the count written out
    const bars = page.getByRole("region", { name: "Ordens ativas por status" });
    assert.equal(await bars.getByRole("listitem").count(), 5);
    assert.equal(await bars.getByRole("link", { name: "Aberta: 5" }).count(), 1);

    // each cell opens the list with the same number
    const total = async () => Number.parseInt((await page.locator("p[aria-live=polite]").first().innerText()).split(" ")[0], 10);
    for (const [name, expected, urlPart] of [
      [/ordens atrasadas, ver lista/, overdue, "view=overdue"],
      [/ordens abertas, ver lista/, open, "status=open%2Cassigned%2Cscheduled"],
      [/ordens em andamento, ver lista/, running, "status=in_progress%2Cwaiting"],
      [/ordens concluídas no período, ver lista/, completed, "completed_from="],
    ]) {
      await page.goto(new URL("/dashboard", base).href);
      await page.getByRole("region", { name: "Indicadores das ordens" }).getByRole("link", { name }).click();
      await page.waitForURL(`**/work-orders?*${urlPart}*`);
      await page.getByRole("table").waitFor();
      await page.waitForFunction((n) => document.querySelector("p[aria-live=polite]")?.textContent?.startsWith(`${n} `), expected);
      assert.equal(await total(), expected, `the list of ${name}`);
    }

    // the overdue list: every row says for how long (US-WO-35), and the tab "Atrasadas" is the current one
    await page.goto(new URL("/dashboard", base).href);
    await page.getByRole("region", { name: "Indicadores das ordens" }).getByRole("link", { name: /ordens atrasadas, ver lista/ }).click();
    await page.getByRole("table").waitFor();
    assert.equal(await page.getByRole("link", { name: "Atrasadas", exact: true }).getAttribute("aria-current"), "page");
    const rows = page.getByRole("table").getByText(/Atrasada há \d+/);
    assert.equal(await rows.count(), 7);

    // without a deadline: its own tab
    await page.goto(new URL("/dashboard", base).href);
    await page.getByRole("link", { name: "3 ativas sem prazo" }).click();
    await page.waitForURL("**/work-orders?view=no_due_date");
    await page.waitForFunction(() => document.querySelector("p[aria-live=polite]")?.textContent?.startsWith("3 "));

    // an overdue order of the panel opens its detail, with the badge of the deadline
    await page.goto(new URL("/dashboard", base).href);
    await page.getByRole("region", { name: "Atrasadas há mais tempo" }).getByRole("link").first().click();
    await page.waitForURL("**/work-orders/*");
    await page.getByText("Atrasada", { exact: true }).waitFor();
  });

  test("the Technician has a summary of his own, as text, with no link to the list and no technician filter, at 390 px (US-DSH-04, BR-PER-04, UX-28)", async () => {
    const { page, context } = await signedIn(users.technicianA, "**/my-work", { viewport: { width: 390, height: 844 } });
    const api = apiOf(context);
    const mine = (await api("/dashboard")).data;
    assert.equal(mine.scope, "own");
    // his own orders only: what the list of his active orders says is what the panel says
    const active = await api("/work-orders?view=active&per_page=100");
    assert.equal(mine.open.total + mine.in_progress.total, active.meta.total);

    await page.goto(new URL("/dashboard", base).href);
    await page.getByRole("heading", { level: 1, name: "Resumo" }).waitFor();
    const card = page.getByRole("region", { name: "Indicadores das ordens" });
    await card.waitFor();
    assert.equal(await card.getByRole("link").count(), 0, "numbers as text, no link (UX-28)");
    assert.match(await card.innerText(), new RegExp(`\\b${mine.open.total}\\b`));
    assert.equal(await page.getByRole("link", { name: "Ver todas as atrasadas" }).count(), 0);
    assert.equal(await page.getByRole("combobox", { name: "Técnico" }).count(), 0, "no technician filter");
    assert.equal(await page.getByRole("region", { name: "Ordens ativas por status" }).getByRole("link").count(), 0);

    // less than the company, from the same data (the dispatcher's number is the whole company)
    assert.ok(mine.open.total + mine.in_progress.total > 0, "the demonstration gives him orders");
    const forbidden = await context.request.fetch(new URL(`/api/v1/dashboard?technician_id=${mine.overdue.longest_overdue[0]?.id ?? "0193a5c2-7b1e-7259-9a1b-000000000101"}`, base).href, { headers: { Accept: "application/json" }, failOnStatusCode: false });
    assert.equal(forbidden.status(), 403);
    assert.equal((await forbidden.json()).code, "field_forbidden");

    // 390 px: nothing scrolls sideways, the controls are 44 px high, his overdue orders open his own order
    assert.ok((await overflow(page)) <= 0, "horizontal scroll at 390 px");
    const toggle = page.getByRole("button", { name: /^Filtros/ });
    assert.ok((await toggle.boundingBox()).height >= 44, "the button of the filters is 44 px high");
    if (mine.overdue.longest_overdue.length > 0) {
      const item = page.getByRole("region", { name: "Atrasadas há mais tempo" }).getByRole("link").first();
      assert.ok((await item.boundingBox()).height >= 44, "the item of the overdue list is 44 px high");
      await item.click();
      await page.waitForURL("**/work-orders/*");
      await page.getByRole("heading", { level: 1 }).waitFor();
    }
  });
});
