// make test-e2e: the user flows of the frontend in a REAL Chromium, through the real Nginx, on HTTP (8088) and HTTPS
// (8443, `__Host-` cookies). Fictitious seed users only (companies A and B). Every context signs out when its test
// ends, and the one test that changes a password puts the seed password back (even when it fails).
import assert from "node:assert/strict";
import { after, afterEach, before, beforeEach, describe, test } from "node:test";

import { expireSessionOf, launch, newSession, signInThroughTheForm, signOut } from "../lib/browser.mjs";
import { env, resetLimiter, schemes, users } from "../lib/stack.mjs";

let browser;
const open = [];

before(async () => {
  browser = await launch();
});
after(async () => {
  await browser.close();
});
beforeEach(resetLimiter);

async function session(base, options) {
  const created = await newSession(browser, options);
  open.push({ ...created, base });
  return created;
}

afterEach(async () => {
  for (const { context, base, problems } of open.splice(0)) {
    await signOut(context, base);
    await context.close();
    assert.deepEqual(problems, [], "the browser reported errors");
  }
});

const path = (page) => new URL(page.url()).pathname + new URL(page.url()).search;

for (const [scheme, base] of schemes) {
  describe(`browser flows over ${scheme}`, { timeout: 120_000 }, () => {
    test("wrong password: one generic message, the e-mail stays, still on the login", async () => {
      const { page } = await session(base);

      await signInThroughTheForm(page, base, users.ownerA, { password: "senha-errada-123456" });

      // (the route announcer of Next.js is also a role=alert, an empty one: pick ours by its text)
      const alert = page.getByRole("alert").filter({ hasText: "E-mail ou senha inválidos" });
      await alert.waitFor();
      assert.equal(await alert.count(), 1);
      assert.equal(await page.getByLabel("E-mail").inputValue(), users.ownerA);
      assert.equal(new URL(page.url()).pathname, "/login");
    });

    test("login, shell, a client navigation, logout and back to the login", async () => {
      const { page, context } = await session(base);

      await signInThroughTheForm(page, base, users.ownerA);
      await page.waitForURL("**/dashboard");

      assert.equal(await page.getByRole("heading", { level: 1 }).innerText(), "Painel");
      assert.equal(await page.getByRole("link", { name: "Quadro" }).count(), 1);
      const cookies = await context.cookies();
      const sessionCookie = cookies.find((c) => c.name.endsWith("serviceflow_session"));
      assert.equal(sessionCookie.httpOnly, true);
      assert.equal(sessionCookie.name, scheme === "https" ? "__Host-serviceflow_session" : "serviceflow_session");
      assert.equal(sessionCookie.secure, scheme === "https");
      assert.equal(cookies.some((c) => /session|remember/i.test(c.name) && !c.httpOnly), false, "no session cookie readable by script");

      // client navigation by the account menu, the focus moves to the title of the new page
      await page.getByRole("button", { name: "Menu da conta" }).click();
      await page.getByRole("menuitem", { name: "Meu perfil" }).click();
      await page.waitForURL("**/account");
      await page.getByRole("heading", { level: 1, name: "Meu perfil" }).waitFor();
      assert.equal(await page.evaluate(() => document.activeElement?.tagName), "H1");

      await page.getByRole("button", { name: "Menu da conta" }).click();
      await page.getByRole("menuitem", { name: "Sair" }).click();
      await page.waitForURL("**/login");
      await page.getByRole("heading", { level: 1, name: "Entrar na sua conta" }).waitFor();

      // the session is really over: a protected page sends the visitor back to the login
      await page.goto(new URL("/account", base).href);
      assert.equal(path(page), "/login?next=%2Faccount");
    });

    test("a protected page without a session redirects before any protected HTML, and login brings the user back", async () => {
      const { page } = await session(base);
      const statuses = [];
      page.on("response", (response) => {
        if (response.request().resourceType() === "document") statuses.push(`${response.status()} ${new URL(response.url()).pathname}`);
      });

      await page.goto(new URL("/account", base).href);
      assert.deepEqual(statuses, ["307 /account", "200 /login"]);
      assert.equal(path(page), "/login?next=%2Faccount");

      await page.getByLabel("E-mail").fill(users.ownerA);
      await page.getByLabel("Senha", { exact: true }).fill(env.password);
      await page.getByRole("button", { name: "Entrar" }).click();
      await page.waitForURL("**/account");
      await page.getByRole("heading", { level: 1, name: "Meu perfil" }).waitFor();
    });

    test("?next never leaves the application: an address of another site is dropped", async () => {
      const { page } = await session(base);

      await signInThroughTheForm(page, base, users.ownerA, { next: "//evil.example/steal" });

      await page.waitForURL("**/dashboard");
      assert.equal(new URL(page.url()).origin, new URL(base).origin);
    });

    test("with JavaScript off the shell is already in the page the server sent (no flash, no client fetch)", async () => {
      const first = await session(base);
      await signInThroughTheForm(first.page, base, users.ownerA);
      await first.page.waitForURL("**/dashboard");

      const noScript = await session(base, { javaScriptEnabled: false });
      await noScript.context.addCookies(await first.context.cookies());
      await noScript.page.goto(new URL("/dashboard", base).href);

      assert.equal(await noScript.page.getByRole("heading", { level: 1 }).innerText(), "Painel");
      assert.equal(await noScript.page.getByRole("navigation", { name: "Navegação principal" }).count(), 1);
      assert.match(await noScript.page.getByText("Empresa Demo A").first().innerText(), /Empresa Demo A/);
    });

    test("expired session on a client navigation: the expired screen, and login returns to the page that was clicked", async () => {
      const { page, context } = await session(base);
      await signInThroughTheForm(page, base, users.ownerA);
      await page.waitForURL("**/dashboard");

      await expireSessionOf(context);
      await page.getByRole("link", { name: "Clientes" }).click();

      await page.waitForURL("**/session-expired**");
      assert.equal(path(page), "/session-expired?next=%2Fcustomers");
      assert.match(await page.getByRole("status").innerText(), /Sua sessão terminou/);
      await page.getByLabel("E-mail").fill(users.ownerA);
      await page.getByLabel("Senha", { exact: true }).fill(env.password);
      await page.getByRole("button", { name: "Entrar" }).click();

      await page.waitForURL("**/customers");
      await page.getByRole("heading", { level: 1, name: "Clientes" }).waitFor();
    });

    test("expired session found by an API call: the same screen, with the current page as the way back", async () => {
      const { page, context } = await session(base);
      await signInThroughTheForm(page, base, users.ownerA);
      await page.waitForURL("**/dashboard");
      await page.goto(new URL("/account", base).href);
      await page.getByRole("heading", { level: 1, name: "Meu perfil" }).waitFor();
      await page.waitForFunction(() => Object.keys(document).some((key) => key.startsWith("__reactContainer")));
      await page.waitForTimeout(1500);

      await expireSessionOf(context);
      await page.getByLabel("Nome").fill("Owner a editado");
      await page.getByRole("button", { name: "Salvar" }).click();

      await page.waitForURL("**/session-expired**");
      assert.equal(path(page), "/session-expired?next=%2Faccount");
    });

    test("the technician lands on his own screen, sees only his menu and gets 403 and 404 inside the shell", async () => {
      const { page } = await session(base, { viewport: { width: 390, height: 844 } });

      await signInThroughTheForm(page, base, users.technicianA);
      await page.waitForURL("**/my-work");

      const bar = page.getByRole("navigation", { name: "Navegação do técnico" });
      assert.deepEqual(await bar.getByRole("link").allInnerTexts(), ["Minhas ordens", "Resumo", "Perfil"]);
      assert.equal(await page.getByRole("button", { name: "Menu", exact: true }).count(), 0);

      await page.goto(new URL("/settings/users", base).href);
      await page.getByRole("heading", { level: 1, name: "Sem permissão" }).waitFor();
      await page.goto(new URL("/nao-existe", base).href);
      await page.getByRole("heading", { level: 1, name: "Página não encontrada" }).waitFor();
    });
  });
}

describe("browser flows (HTTP only)", { timeout: 120_000 }, () => {
  const base = env.http;

  test("revoked session: another session changed the password, the user lands on the revoked screen (a different one)", async () => {
    const temporary = "e2e-temporary-Password-8851";
    const mine = await session(base);
    const other = await session(base);
    await signInThroughTheForm(mine.page, base, users.adminB);
    await mine.page.waitForURL("**/dashboard");
    await signInThroughTheForm(other.page, base, users.adminB);
    await other.page.waitForURL("**/dashboard");

    const change = async (from, to) => {
      await other.page.goto(new URL("/account", base).href);
      await other.page.getByLabel("Senha atual").fill(from);
      await other.page.getByLabel("Nova senha").fill(to);
      await other.page.getByRole("button", { name: "Alterar senha" }).click();
      await other.page.getByText("Senha alterada").waitFor();
    };

    try {
      await change(env.password, temporary);
      await mine.page.getByRole("link", { name: "Clientes" }).click();

      await mine.page.waitForURL("**/session-revoked**");
      assert.match(await mine.page.getByRole("status").innerText(), /Sua sessão foi encerrada/);
      assert.doesNotMatch(await mine.page.getByRole("status").innerText(), /Sua sessão terminou/);
    } finally {
      await change(temporary, env.password);
    }
  });

  test("the session warning shows 2 minutes before the end and Continuar conectado calls the renewal", async () => {
    const { page, context } = await session(base);
    await context.clock.install({ time: new Date() });
    await signInThroughTheForm(page, base, users.ownerA);
    await page.waitForURL("**/dashboard");
    await page.getByRole("heading", { level: 1, name: "Painel" }).waitFor();
    // the clock may only move once the client code runs (the timers are created at hydration)
    await page.waitForFunction(() => Object.keys(document).some((key) => key.startsWith("__reactContainer")));
    // (no networkidle: the development server keeps a connection open for hot reload)
    await page.waitForTimeout(2000);

    await page.clock.fastForward("01:57:00");
    assert.equal(await page.getByRole("dialog").count(), 0, "nothing before the last 2 minutes");

    await page.clock.fastForward("00:01:30");
    const dialog = page.getByRole("dialog", { name: "Sua sessão vai terminar" });
    await dialog.waitFor();
    assert.match(await dialog.innerText(), /A sessão termina em 2 minutos/);

    // The page clock jumped, the server clock did not: the renewed end (2 h from the real time) is still inside the
    // warning window of the jumped page, so the dialog stays. What must hold is the call, its answer and no error.
    const keepAlive = page.waitForResponse((r) => r.url().endsWith("/api/v1/auth/session/keep-alive"));
    await dialog.getByRole("button", { name: "Continuar conectado" }).click();
    const answer = await keepAlive;
    assert.equal(answer.status(), 200);
    assert.ok(answer.headers()["x-session-idle-expires-at"], "the answer carries the new inactivity end");
    await dialog.getByRole("button", { name: "Continuar conectado" }).waitFor();
    assert.equal(await dialog.getByText("Não foi possível renovar").count(), 0);
  });

  test("keyboard: the order of the login form is e-mail, password, show password, remember me, enter, links, with a visible focus", async () => {
    const { page } = await session(base);
    await page.goto(new URL("/login", base).href);
    // the first focus is set by the form itself once the page is interactive
    await page.waitForFunction(() => document.activeElement?.getAttribute("type") === "email");

    const order = [];
    for (let step = 0; step < 7; step += 1) {
      order.push(
        await page.evaluate(
          () =>
            document.activeElement?.getAttribute("aria-label") ||
            document.activeElement?.labels?.[0]?.textContent?.trim() ||
            document.activeElement?.textContent?.trim(),
        ),
      );
      await page.keyboard.press("Tab");
    }
    assert.deepEqual(order, [
      "E-mail",
      "Senha",
      "Mostrar senha",
      "Lembrar-me por 30 dias",
      "Entrar",
      "Esqueci minha senha",
      "Cadastrar empresa",
    ]);

    await page.getByRole("button", { name: "Entrar" }).focus();
    await page.keyboard.press("Shift+Tab");
    await page.keyboard.press("Tab");
    const outline = await page.getByRole("button", { name: "Entrar" }).evaluate((el) => {
      const style = getComputedStyle(el);
      return { width: style.outlineWidth, style: style.outlineStyle };
    });
    assert.equal(outline.style, "solid");
    assert.equal(outline.width, "2px");
  });

  test("responsive: no horizontal scroll from 320 to 1440 px, and the navigation follows the breakpoints", async () => {
    const { page } = await session(base, { viewport: { width: 1440, height: 900 } });
    await signInThroughTheForm(page, base, users.ownerA);
    await page.waitForURL("**/dashboard");

    const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    const sidebarWidth = () => page.evaluate(() => document.querySelector("aside")?.getBoundingClientRect().width ?? 0);

    assert.equal(await sidebarWidth(), 240, "1440: fixed sidebar of 240");
    for (const [width, expectation] of [
      [1280, 240],
      [1100, 64],
      [800, 0],
      [390, 0],
      [320, 0],
    ]) {
      await page.setViewportSize({ width, height: 900 });
      await page.goto(new URL("/account", base).href);
      await page.getByRole("heading", { level: 1, name: "Meu perfil" }).waitFor();
      assert.ok((await overflow()) <= 0, `horizontal scroll at ${width} px`);
      assert.equal(await sidebarWidth(), expectation, `sidebar at ${width} px`);
    }

    // below 1024 the menu is a drawer
    await page.getByRole("button", { name: "Menu", exact: true }).click();
    const drawer = page.getByRole("dialog", { name: "Menu" });
    await drawer.waitFor();
    assert.equal(await drawer.getByRole("link", { name: "Usuários" }).count(), 1);
    await page.keyboard.press("Escape");
    await drawer.waitFor({ state: "detached" });
  });

  test("the login at 320 px keeps every control reachable and 44 px high", async () => {
    const { page } = await session(base, { viewport: { width: 320, height: 640 } });
    await page.goto(new URL("/login", base).href);

    const heights = await page.evaluate(() =>
      ["input[type=email]", "input[type=password]", "button[type=submit]"].map((s) => Math.round(document.querySelector(s).getBoundingClientRect().height)),
    );
    assert.deepEqual(heights, [44, 44, 44]);
    assert.ok((await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)) <= 0);
  });
});
