// make test-e2e: the user flows of the frontend in a REAL Chromium, through the real Nginx, on HTTP (8088) and HTTPS
// (8443, `__Host-` cookies). Fictitious seed users only (companies A and B). Every context signs out when its test
// ends, and the one test that changes a password puts the seed password back (even when it fails).
import assert from "node:assert/strict";
import { randomUUID } from "node:crypto";
import { after, afterEach, before, beforeEach, describe, test } from "node:test";

import { expireSessionOf, launch, newSession, signInThroughTheForm, signOut } from "../lib/browser.mjs";
import { env, mailTo, resetLimiter, schemes, users } from "../lib/stack.mjs";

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


// A valid CNPJ for the run (alphanumeric): the check digits are the modulus 11 of the Receita Federal, ASCII minus 48, weights
// 2 to 9 from the right. A new number per run keeps the test independent of what an earlier run left in the database.
function randomCnpj() {
  const chars = "0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ";
  let base = "";
  for (let i = 0; i < 12; i += 1) base += chars[Math.floor(Math.random() * chars.length)];
  for (const length of [12, 13]) {
    let sum = 0;
    let weight = 2;
    for (let i = length - 1; i >= 0; i -= 1) {
      sum += (base.charCodeAt(i) - 48) * weight;
      weight = weight === 9 ? 2 : weight + 1;
    }
    base += sum % 11 < 2 ? 0 : 11 - (sum % 11);
  }
  return base;
}

const formatCnpj = (c) => `${c.slice(0, 2)}.${c.slice(2, 5)}.${c.slice(5, 8)}/${c.slice(8, 12)}-${c.slice(12)}`;

/** The API as the signed in browser calls it (the session cookie and the CSRF header of the context): for the references a flow needs and does not test. */
function apiOf(context, base) {
  return async (method, urlPath, data, headers = {}) => {
    const xsrf = (await context.cookies()).find((c) => c.name === "XSRF-TOKEN");
    const response = await context.request.fetch(new URL(`/api/v1${urlPath}`, base).href, {
      method,
      data,
      headers: { Accept: "application/json", "X-XSRF-TOKEN": xsrf ? decodeURIComponent(xsrf.value) : "", ...headers },
      failOnStatusCode: false,
    });
    assert.ok(response.ok(), `${method} ${urlPath} answered ${response.status()}: ${await response.text()}`);
    return response.status() === 204 ? null : (await response.json()).data;
  };
}

/** Fictitious references of an order (a customer with an address, a category and an active service), made by the Owner through the API. */
async function orderReferences(api, stamp, label) {
  const customer = await api("POST", "/customers", { type: "company", name: `E2E Cliente ${label} ${stamp} Ltda`, email: `e2e.${label}.${stamp}@example.test`, phone: "(11) 95555-0000" });
  const address = await api("POST", `/customers/${customer.id}/addresses`, { label: "Sede", street: "Avenida Paulista", number: "1000", city: "São Paulo", state: "SP", postal_code: "01310-100", is_primary: true });
  const category = await api("POST", "/service-categories", { name: `E2E Categoria ${label} ${stamp}` });
  const service = await api("POST", "/services", { category_id: category.id, name: `E2E Serviço ${label} ${stamp}`, estimated_duration_minutes: 90 });
  return { customer, service, address };
}

/** The two technician profiles of `make e2e-fixtures`: technician.a (the one who signs in) and the other one, who never does. */
async function technicianProfiles(api) {
  const list = await api("GET", "/technicians?per_page=100");
  const mine = list.find((technician) => technician.phone === "00000000");
  const other = list.find((technician) => technician.phone === "00000001");
  assert.ok(mine && other, "run make e2e-fixtures: the technician profiles of the flows are missing");
  return { mine, other };
}

/** An order made through the real workflow of the API: created by the Owner and, when a technician is given, assigned to him. */
async function makeOrder(api, references, description, technician = null) {
  let order = await api(
    "POST",
    "/work-orders",
    { customer_id: references.customer.id, address_id: references.address.id, service_id: references.service.id, description },
    { "Idempotency-Key": randomUUID() },
  );
  if (technician) order = await api("POST", `/work-orders/${order.id}/transitions`, { action: "assign", expected_status: "open", technician_id: technician.id });
  return order;
}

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

      // the panel asks its numbers after it hydrates: let those requests finish, or one of them is the first to meet the expired session
      await page.waitForLoadState("networkidle");
      await expireSessionOf(context);
      await page.getByRole("link", { name: "Clientes" }).click();

      await page.waitForURL("**/session-expired**");
      assert.equal(path(page), "/session-expired?next=%2Fcustomers");
      // (the "Rendering..." indicator of `next dev` is also a role=status: pick ours by its text)
      assert.match(await page.getByRole("status").filter({ hasText: "Sua sessão" }).innerText(), /Sua sessão terminou/);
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

describe("browser flows (HTTP only)", { timeout: 300_000 }, () => {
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
      // (the "Rendering..." indicator of `next dev` is also a role=status: pick ours by its text)
      const notice = mine.page.getByRole("status").filter({ hasText: "Sua sessão" });
      assert.match(await notice.innerText(), /Sua sessão foi encerrada/);
      assert.doesNotMatch(await notice.innerText(), /Sua sessão terminou/);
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
    const { page, context } = await session(base, { viewport: { width: 1440, height: 900 } });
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

    // The screens of the cadastros, with long unbroken text where it hurts: the e-mail and the name of a contact, the street.
    // The customer is fictitious ("E2E Cliente ...": `make e2e-cleanup` removes it).
    const api = async (method, urlPath, data) => {
      const xsrf = (await context.cookies()).find((c) => c.name === "XSRF-TOKEN");
      const response = await context.request.fetch(new URL(`/api/v1${urlPath}`, base).href, {
        method,
        data,
        headers: { Accept: "application/json", "X-XSRF-TOKEN": xsrf ? decodeURIComponent(xsrf.value) : "" },
      });
      assert.ok(response.ok(), `${method} ${urlPath} answered ${response.status()}`);
      return (await response.json()).data;
    };
    const stamp = Date.now();
    const customer = await api("POST", "/customers", {
      type: "company",
      name: `E2E Cliente largura ${stamp} Ltda`,
      email: `e2e.cliente.largura.com.um.endereco.muito.comprido.${stamp}@exemplo-de-dominio-longo.example.test`,
    });
    // a name without a space, as long as an e-mail address: the title of the page has to break it
    const unbroken = await api("POST", "/customers", {
      type: "company",
      name: `E2E Cliente ${stamp}-nome-sem-espacos-tao-comprido-quanto-um-endereco@exemplo.example.test`,
      email: `e2e.cliente.nome.longo.${stamp}@example.test`,
    });
    await api("POST", `/customers/${customer.id}/contacts`, {
      name: "Contato com um nome bem comprido para o teste de largura",
      role_title: "Responsável pela manutenção predial",
      email: `contato.com.um.endereco.muito.comprido.para.a.largura.${stamp}@exemplo-de-dominio-longo.example.test`,
      phone: "(11) 95555-4444",
      is_primary: true,
    });
    await api("POST", `/customers/${customer.id}/addresses`, {
      label: "Matriz com um nome comprido",
      street: "Avenida Governador Doutor Ademar Pereira de Barros Filho",
      number: "1000",
      city: "São Paulo",
      state: "SP",
      postal_code: "01310-100",
      is_primary: true,
    });
    await api("POST", `/customers/${customer.id}/assets`, {
      asset_type: "Split 18.000 BTU inverter com um nome comprido",
      serial_number: `SERIE-MUITO-COMPRIDA-SEM-ESPACOS-${stamp}`,
    });

    const screens = [
      ["/customers", "Clientes"],
      [`/customers/${customer.id}`, `E2E Cliente largura ${stamp} Ltda`],
      [`/customers/${unbroken.id}`, null],
      [`/customers/${customer.id}/edit`, null],
      ["/customers/new", null],
      ["/services", "Serviços"],
      ["/technicians", "Técnicos"],
      ["/settings/users", "Usuários e permissões"],
      ["/settings/company", null],
    ];
    for (const width of [320, 375, 768]) {
      await page.setViewportSize({ width, height: 900 });
      for (const [route, heading] of screens) {
        await page.goto(new URL(route, base).href);
        if (heading) await page.getByRole("heading", { level: 1, name: heading }).waitFor();
        else await page.getByRole("heading", { level: 1 }).first().waitFor();
        await page.waitForLoadState("networkidle");
        const wide = await overflow();
        const culprits =
          wide > 0
            ? await page.evaluate(() => {
                // the innermost elements that are wider than the screen or than themselves: where the width comes from
                const wide = (el) => el.getBoundingClientRect().right > window.innerWidth + 0.5 || el.scrollWidth > el.clientWidth + 1;
                return [...document.querySelectorAll("body *")]
                  .filter((el) => wide(el) && ![...el.children].some(wide))
                  .slice(0, 4)
                  .map((el) => `${el.tagName.toLowerCase()}.${String(el.className).slice(0, 80)} "${(el.textContent ?? "").trim().slice(0, 40)}"`);
              })
            : [];
        assert.ok(wide <= 0, `horizontal scroll of ${wide} px on ${route} at ${width} px: ${culprits.join(" | ")}`);
      }
    }
  });

  test("the Owner invites a person, the e-mail reaches Mailpit, the person accepts the link and signs in (E2E 5, US-TEN-06 and 07)", async () => {
    // Fictitious person, one address per run; `make e2e-cleanup` removes what this test leaves in the database
    const email = `e2e.invite.${Date.now()}@example.test`;
    const password = "uma frase longa e unica para o E2E 2026";
    const owner = await session(base);

    await signInThroughTheForm(owner.page, base, users.ownerA);
    await owner.page.waitForURL("**/dashboard");
    await owner.page.getByRole("link", { name: "Usuários" }).click();
    await owner.page.waitForURL("**/settings/users");
    await owner.page.getByRole("heading", { level: 1, name: "Usuários e permissões" }).waitFor();

    await owner.page.getByRole("button", { name: "Convidar usuário" }).click();
    const dialog = owner.page.getByRole("dialog", { name: "Convidar usuário" });
    await dialog.getByLabel("E-mail").fill(email);
    await dialog.getByLabel("Papel").selectOption("technician");
    await dialog.getByRole("button", { name: "Enviar convite" }).click();
    await owner.page.getByText("Convite enviado").waitFor();

    // the e-mail leaves through the queue (outbox, worker, SMTP) and reaches Mailpit with the link
    const mail = await mailTo(email);
    assert.deepEqual(mail.to, [email]);
    assert.match(mail.subject, /Você foi convidado para Empresa Demo A/);
    assert.doesNotMatch(mail.subject, /Demonstração/);
    const link = mail.text.match(/\/invite\/([A-Za-z0-9_-]{43})/);
    assert.ok(link, "the e-mail carries the invitation link");

    // the invited person opens it in another browser, with no session
    const guest = await session(base);
    await guest.page.goto(new URL(link[0], base).href);
    await guest.page.getByRole("heading", { level: 1, name: "Você foi convidado para Empresa Demo A" }).waitFor();
    assert.equal(await guest.page.getByText("Papel: Técnico").count(), 1);
    await guest.page.getByLabel("Seu nome").fill("Pessoa Convidada E2E");
    await guest.page.getByLabel("Senha", { exact: true }).fill(password);
    await guest.page.getByRole("button", { name: "Aceitar e entrar" }).click();

    // a technician starts at "Minhas ordens" and has no menu for settings
    await guest.page.waitForURL("**/my-work");
    await guest.page.getByRole("heading", { level: 1, name: "Minhas ordens" }).waitFor();
    assert.equal(await guest.page.getByRole("link", { name: "Usuários" }).count(), 0);
    const guestCookies = await guest.context.cookies();
    assert.equal(guestCookies.some((c) => /session|remember/i.test(c.name) && !c.httpOnly), false);

    // the link is spent: another visitor finds the same card for any dead link
    const late = await session(base);
    await late.page.goto(new URL(link[0], base).href);
    await late.page.getByRole("heading", { level: 1, name: "Este convite não é mais válido" }).waitFor();

    // the Owner sees the invitation accepted and the person in the list
    await owner.page.reload();
    await owner.page.getByRole("tab", { name: "Convites" }).click();
    const row = owner.page.getByRole("row").filter({ hasText: email });
    await row.getByText("Aceito").waitFor();
    await owner.page.getByRole("tab", { name: "Usuários" }).click();
    await owner.page.getByRole("row").filter({ hasText: "Pessoa Convidada E2E" }).waitFor();
  });

  test("the Owner registers a business with a contact, an address and equipment, finds it by name and by document, and reveals the document (E2E 3, US-CUS-01 to 09)", async () => {
    // Fictitious customer, one name per run; `make e2e-cleanup` removes what this test leaves in the database
    const stamp = Date.now();
    const name = `E2E Cliente ${stamp} Ltda`;
    const cnpj = randomCnpj();
    const masked = `**.***.${cnpj.slice(5, 8)}/${cnpj.slice(8, 12)}-**`;
    const owner = await session(base);

    await signInThroughTheForm(owner.page, base, users.ownerA);
    await owner.page.waitForURL("**/dashboard");
    await owner.page.getByRole("link", { name: "Clientes" }).click();
    await owner.page.waitForURL("**/customers");
    await owner.page.getByRole("heading", { level: 1, name: "Clientes" }).waitFor();
    await owner.page.getByRole("link", { name: "Novo cliente" }).first().click();
    await owner.page.waitForURL("**/customers/new");

    // the form: a business, a CNPJ with letters typed in lower case (the mask upper-cases it), contact and main address
    await owner.page.getByRole("radio", { name: "Pessoa jurídica" }).check();
    await owner.page.getByLabel("Razão social").fill(name);
    await owner.page.getByLabel(/Nome fantasia/).fill(`E2E ${stamp}`);
    await owner.page.getByLabel(/CNPJ/).pressSequentially(cnpj.toLowerCase());
    assert.equal(await owner.page.getByLabel(/CNPJ/).inputValue(), formatCnpj(cnpj));
    await owner.page.getByLabel("E-mail").fill(`e2e.cliente.${stamp}@example.test`);
    await owner.page.getByLabel("Telefone").fill("(11) 99999-0000");
    await owner.page.getByLabel("CEP").fill("01310-100");
    await owner.page.getByLabel("Logradouro").fill("Avenida Paulista");
    await owner.page.getByLabel("Número").fill("1000");
    await owner.page.getByLabel("Cidade").fill("São Paulo");
    await owner.page.getByLabel("UF").selectOption("SP");
    await owner.page.getByRole("button", { name: "Salvar cliente" }).click();

    // the detail: the document is masked, the address is the primary one
    await owner.page.waitForURL(/\/customers\/[0-9a-f-]{36}$/);
    await owner.page.getByRole("heading", { level: 1, name }).waitFor();
    assert.equal(await owner.page.getByTestId("document-value").innerText(), masked);
    await owner.page.getByText(/Avenida Paulista, 1000, São Paulo - SP, 01310-100/).waitFor();
    const detailPath = new URL(owner.page.url()).pathname;
    assert.ok(!owner.page.url().includes(cnpj), "the document is not in the address of the page");

    // a second contact and a piece of equipment, in their dialogs
    await owner.page.getByRole("button", { name: "Adicionar contato" }).click();
    const contact = owner.page.getByRole("dialog", { name: "Adicionar contato" });
    await contact.getByLabel("Nome").fill("Contato E2E");
    await contact.getByLabel(/Cargo ou relação/).fill("Zelador");
    await contact.getByLabel(/Telefone/).fill("(11) 95555-4444");
    await contact.getByRole("button", { name: "Salvar" }).click();
    await owner.page.getByText("Contato salvo").waitFor();
    await owner.page.getByText("Contato E2E").waitFor();

    await owner.page.getByRole("button", { name: "Adicionar equipamento" }).click();
    const asset = owner.page.getByRole("dialog", { name: "Adicionar equipamento" });
    await asset.getByLabel("Tipo").fill("Split 18.000 BTU E2E");
    await asset.getByLabel(/Número de série/).fill(`E2E-${stamp}`);
    await asset.getByRole("button", { name: "Salvar" }).click();
    await owner.page.getByText("Equipamento salvo").waitFor();
    await owner.page.getByText("Split 18.000 BTU E2E").waitFor();

    // the empty history says why it is empty, in words
    await owner.page.getByRole("heading", { name: "Nenhuma ordem" }).waitFor();

    // reveal and hide the document: the clear value is on the screen only while revealed
    await owner.page.getByRole("button", { name: "Revelar CNPJ" }).click();
    await owner.page.waitForFunction((value) => document.querySelector("[data-testid=document-value]")?.textContent === value, formatCnpj(cnpj));
    await owner.page.getByRole("button", { name: "Ocultar CNPJ" }).click();
    assert.equal(await owner.page.getByTestId("document-value").innerText(), masked);

    // the list finds it by a part of the name, and the row opens the detail
    await owner.page.getByRole("link", { name: "Clientes" }).first().click();
    await owner.page.waitForURL("**/customers");
    await owner.page.getByRole("searchbox", { name: "Buscar clientes" }).fill(`cliente ${stamp}`);
    await owner.page.keyboard.press("Enter");
    const row = owner.page.getByRole("row").filter({ hasText: name });
    await row.waitFor();
    // the list may still show the previous page for a moment (other customers exist): wait for the filtered one
    for (let waited = 0; waited < 50 && (await owner.page.getByRole("row").count()) !== 2; waited += 1) await owner.page.waitForTimeout(100);
    assert.equal(await owner.page.getByRole("row").count(), 2, "the header and the one customer");
    await row.getByRole("link", { name }).click();
    await owner.page.waitForURL(`**${detailPath}`);

    // the exact search by document: the number is typed, goes in a POST body, and is in no address of the page
    await owner.page.getByRole("link", { name: "Clientes" }).first().click();
    await owner.page.waitForURL("**/customers");
    const requests = [];
    owner.page.on("request", (request) => requests.push(request.url()));
    await owner.page.getByRole("searchbox", { name: "Buscar clientes" }).fill(formatCnpj(cnpj));
    await owner.page.keyboard.press("Enter");
    await owner.page.getByText("Busca por documento", { exact: true }).waitFor();
    await owner.page.getByRole("row").filter({ hasText: name }).waitFor();
    assert.ok(!owner.page.url().includes(cnpj.slice(0, 8)), "the page address has no part of the document");
    assert.deepEqual(requests.filter((url) => url.includes(cnpj) || url.includes(encodeURIComponent(formatCnpj(cnpj)))), []);
  });

  test("the Owner creates a category and a service, invites a Technician and creates the technician profile (E2E 4 and 5, US-SVC-01, US-SVC-02, US-TEC-01)", async () => {
    // Fictitious records, one name per run; `make e2e-cleanup` removes what this test leaves in the database
    const stamp = Date.now();
    const category = `E2E Categoria ${stamp}`;
    const service = `E2E Serviço ${stamp}`;
    const email = `e2e.invite.${stamp}@example.test`;
    const person = `Técnico E2E ${stamp}`;
    const password = "uma frase longa e unica para o E2E 2026";
    const owner = await session(base);

    await signInThroughTheForm(owner.page, base, users.ownerA);
    await owner.page.waitForURL("**/dashboard");

    // the catalog: a category, then a service in it with a duration and a reference price
    await owner.page.getByRole("link", { name: "Serviços" }).click();
    await owner.page.waitForURL("**/services");
    await owner.page.getByRole("heading", { level: 1, name: "Serviços" }).waitFor();
    await owner.page.getByRole("button", { name: "Adicionar categoria" }).click();
    const categoryDialog = owner.page.getByRole("dialog", { name: "Nova categoria" });
    await categoryDialog.getByLabel("Nome da categoria").fill(category);
    await categoryDialog.getByRole("button", { name: "Salvar" }).click();
    await owner.page.getByText("Categoria salva").waitFor();
    const panel = owner.page.getByRole("region", { name: "Categorias" });
    await panel.getByText(category).waitFor();

    // the same name in another case is a 409 shown on the field
    await owner.page.getByRole("button", { name: "Adicionar categoria" }).click();
    const again = owner.page.getByRole("dialog", { name: "Nova categoria" });
    await again.getByLabel("Nome da categoria").fill(category.toLowerCase());
    await again.getByRole("button", { name: "Salvar" }).click();
    await again.getByText("Já existe uma categoria com este nome.").first().waitFor();
    await again.getByRole("button", { name: "Voltar" }).click();

    await owner.page.getByRole("button", { name: "Novo serviço" }).first().click();
    const serviceDialog = owner.page.getByRole("dialog", { name: "Novo serviço" });
    await serviceDialog.getByLabel("Categoria").selectOption({ label: category });
    await serviceDialog.getByLabel("Nome").fill(service);
    await serviceDialog.getByLabel(/Duração/).fill("90");
    await serviceDialog.getByLabel(/Preço de referência/).fill("180,50");
    await serviceDialog.getByLabel(/Instruções/).fill("Levar a bomba de lavagem.");
    await serviceDialog.getByRole("button", { name: "Salvar" }).click();
    await owner.page.getByText("Serviço salvo").waitFor();
    const serviceRow = owner.page.getByRole("row").filter({ hasText: service });
    await serviceRow.getByText("90 min").waitFor();
    await serviceRow.getByText(/180,50/).waitFor();

    // the Owner invites a person with the role Technician, who accepts the link (the flow of the invitation test)
    await owner.page.getByRole("link", { name: "Usuários" }).click();
    await owner.page.waitForURL("**/settings/users");
    await owner.page.getByRole("button", { name: "Convidar usuário" }).click();
    const invite = owner.page.getByRole("dialog", { name: "Convidar usuário" });
    await invite.getByLabel("E-mail").fill(email);
    await invite.getByLabel("Papel").selectOption("technician");
    await invite.getByRole("button", { name: "Enviar convite" }).click();
    await owner.page.getByText("Convite enviado").waitFor();
    const mail = await mailTo(email);
    const link = mail.text.match(/\/invite\/([A-Za-z0-9_-]{43})/);
    assert.ok(link, "the e-mail carries the invitation link");
    const guest = await session(base);
    await guest.page.goto(new URL(link[0], base).href);
    await guest.page.getByLabel("Seu nome").fill(person);
    await guest.page.getByLabel("Senha", { exact: true }).fill(password);
    await guest.page.getByRole("button", { name: "Aceitar e entrar" }).click();
    await guest.page.waitForURL("**/my-work");

    // the technician list: the user with the role and no profile is offered, and the profile is created
    await owner.page.getByRole("link", { name: "Técnicos" }).click();
    await owner.page.waitForURL("**/technicians");
    await owner.page.getByRole("heading", { level: 1, name: "Técnicos" }).waitFor();
    await owner.page.getByText(/ainda não (tem|têm) perfil/).first().waitFor();
    await owner.page.getByRole("button", { name: "Novo técnico" }).click();
    const technician = owner.page.getByRole("dialog", { name: "Novo técnico" });
    await technician.getByLabel("Usuário").selectOption({ label: person });
    await technician.getByLabel(/Telefone/).fill("(11) 97777-6666");
    await technician.getByLabel("Especialidades (opcional)").fill("Split");
    await owner.page.keyboard.press("Enter");
    await technician.getByLabel("Especialidades (opcional)").fill("Chiller");
    await owner.page.keyboard.press("Enter");
    await technician.getByRole("button", { name: "Remover Split" }).waitFor();
    await technician.getByRole("button", { name: "Salvar" }).click();
    await owner.page.getByText("Perfil de técnico criado").waitFor();

    // the row has the phone, the specialties and the status; the person is no longer offered
    const row = owner.page.getByRole("row").filter({ hasText: person });
    await row.getByText("(11) 97777-6666").waitFor();
    await row.getByText("Split, Chiller").waitFor();
    await row.getByText("Ativo").waitFor();
    await row.getByRole("link", { name: person }).click();

    // the profile: data and the history of orders (empty, with its explanation), then the status is changed and back
    await owner.page.getByRole("heading", { level: 1, name: person }).waitFor();
    await owner.page.getByRole("heading", { name: "Nenhuma ordem" }).waitFor();
    await owner.page.getByRole("button", { name: "Mais ações" }).click();
    await owner.page.getByRole("menuitem", { name: "Desativar" }).click();
    const confirm = owner.page.getByRole("alertdialog", { name: `Desativar ${person}?` });
    await confirm.getByRole("button", { name: "Desativar técnico" }).click();
    await owner.page.getByText("Técnico desativado").waitFor();
    await owner.page.getByText(/Técnico inativo: não recebe novas ordens/).waitFor();
    // the deactivated technician has lost the login: the session of the guest ends at the next request
    await guest.page.reload();
    await guest.page.waitForURL(/\/session-revoked/);
    await owner.page.getByRole("button", { name: "Mais ações" }).click();
    await owner.page.getByRole("menuitem", { name: "Reativar" }).click();
    await owner.page.getByRole("alertdialog", { name: `Reativar ${person}?` }).getByRole("button", { name: "Reativar técnico" }).click();
    await owner.page.getByText("Técnico reativado").waitFor();
  });


  test("the Dispatcher creates an order for a customer, with an address, a service, a priority and a deadline: it is open, numbered, and appears in the list and on the board (E2E 6, US-WO-01, US-WO-03, US-WO-07)", async () => {
    const stamp = Date.now();
    const owner = await session(base);
    await signInThroughTheForm(owner.page, base, users.ownerA);
    await owner.page.waitForURL("**/dashboard");
    const { customer, service } = await orderReferences(apiOf(owner.context, base), stamp, "Ordem");

    const dispatcher = await session(base);
    await signInThroughTheForm(dispatcher.page, base, users.dispatcherA);
    await dispatcher.page.waitForURL("**/dashboard");
    await dispatcher.page.getByRole("link", { name: "Ordens", exact: true }).click();
    await dispatcher.page.waitForURL("**/work-orders");
    await dispatcher.page.getByRole("heading", { level: 1, name: "Ordens" }).waitFor();
    await dispatcher.page.getByRole("link", { name: "Nova ordem" }).first().click();
    await dispatcher.page.waitForURL("**/work-orders/new");

    // the customer is searched on the server; the main address comes with it; the service gives the duration
    await dispatcher.page.getByRole("combobox", { name: /^Cliente/ }).fill(customer.name);
    await dispatcher.page.getByRole("option", { name: new RegExp(customer.name) }).click();
    await dispatcher.page.waitForFunction(() => document.querySelector('select[name="address_id"]')?.value);
    assert.match(await dispatcher.page.getByLabel("Endereço").locator("option:checked").innerText(), /Principal - Sede/);
    await dispatcher.page.locator('select[name="service_id"]').selectOption({ label: service.name });
    assert.equal(await dispatcher.page.getByLabel(/Duração/).inputValue(), "90");
    await dispatcher.page.getByLabel("Problema relatado").fill("O ar-condicionado da recepção não gela desde ontem.");
    await dispatcher.page.getByRole("radio", { name: "Alta" }).check();
    const tomorrow = new Date(Date.now() + 24 * 60 * 60 * 1000).toISOString().slice(0, 10);
    await dispatcher.page.getByLabel(/^Data/).fill(tomorrow);
    await dispatcher.page.getByLabel(/^Hora/).fill("18:00");
    await dispatcher.page.getByRole("button", { name: "Criar ordem" }).click();

    // the order: open, numbered, with the customer, the address, the service and the deadline
    await dispatcher.page.waitForURL(/\/work-orders\/[0-9a-f-]{36}$/);
    const heading = dispatcher.page.getByRole("heading", { level: 1 });
    await heading.waitFor();
    const number = (await heading.innerText()).trim();
    assert.match(number, /^OS-\d{4}-\d{6,}$/);
    await dispatcher.page.getByText("Aberta", { exact: true }).first().waitFor();
    await dispatcher.page.getByText("Prioridade alta").waitFor();
    await dispatcher.page.getByText("O ar-condicionado da recepção não gela desde ontem.").waitFor();
    await dispatcher.page.getByText(/Avenida Paulista, 1000/).waitFor();
    await dispatcher.page.getByRole("region", { name: "Atendimento" }).getByText(/às 18:00/).waitFor();
    await dispatcher.page.getByRole("link", { name: "Editar" }).waitFor();

    // the list finds it by number, with the status and the priority
    await dispatcher.page.getByRole("link", { name: "Ordens", exact: true }).click();
    await dispatcher.page.waitForURL("**/work-orders");
    await dispatcher.page.getByRole("searchbox", { name: "Buscar ordens" }).fill(number);
    await dispatcher.page.keyboard.press("Enter");
    const row = dispatcher.page.getByRole("row").filter({ hasText: number });
    await row.waitFor();
    await row.getByText(customer.name).waitFor();
    await row.getByText("Aberta").waitFor();
    await row.getByText("Sem técnico").waitFor();

    // the board has it in the column Aberta, as a card that opens the order
    await dispatcher.page.getByRole("link", { name: "Quadro", exact: true }).first().click();
    await dispatcher.page.waitForURL(/view=board/);
    const column = dispatcher.page.getByRole("region", { name: /^Aberta \(/ });
    await column.waitFor();
    await column.getByRole("link", { name: `Abrir ordem ${number}` }).waitFor();
    // its one button is the next action of the order (SCR-09); there is no drag and drop
    await column.getByRole("button", { name: `Atribuir (${number})` }).waitFor();

    // the edition: the priority changes, and the customer cannot be changed in another status than open (here it is still open)
    await column.getByRole("link", { name: `Abrir ordem ${number}` }).click();
    await dispatcher.page.getByRole("link", { name: "Editar" }).click();
    await dispatcher.page.getByRole("radio", { name: "Urgente" }).check();
    await dispatcher.page.getByRole("button", { name: "Salvar alterações" }).click();
    await dispatcher.page.getByText("Prioridade urgente").waitFor();
  });

  test("a Technician sees only the orders that are his, cannot open or act on the order of another, has no board and no creation (E2E 11, US-SEC-06, AC-SEC-06-01)", async () => {
    const stamp = Date.now();
    const owner = await session(base);
    await signInThroughTheForm(owner.page, base, users.ownerA);
    await owner.page.waitForURL("**/dashboard");
    const api = apiOf(owner.context, base);
    const references = await orderReferences(api, stamp, "Campo");
    const { mine: technicianA, other: technicianB } = await technicianProfiles(api);
    // made through the real workflow (create, then assign): no row is written by hand
    const mine = await makeOrder(api, references, "Ordem E2E do técnico A: o ar-condicionado da recepção não gela.", technicianA);
    const other = await makeOrder(api, references, "Ordem E2E do outro técnico: a porta do balcão frigorífico não fecha.", technicianB);

    const technician = await session(base);
    await signInThroughTheForm(technician.page, base, users.technicianA);
    await technician.page.waitForURL("**/my-work");
    await technician.page.getByRole("heading", { level: 1, name: "Minhas ordens" }).waitFor();

    // the list of the field: his order is there with the customer and the address, the other technician's is not
    await technician.page.getByRole("link", { name: new RegExp(mine.number) }).waitFor();
    assert.equal(await technician.page.getByRole("link", { name: new RegExp(other.number) }).count(), 0);
    assert.equal(await technician.page.getByText("balcão frigorífico").count(), 0);

    // his own order opens: customer, contact, address, and nothing the Technician must not read (the e-mail of the customer, the notes)
    await technician.page.getByRole("link", { name: new RegExp(mine.number) }).click();
    await technician.page.waitForURL(`**/work-orders/${mine.id}`);
    await technician.page.getByRole("heading", { level: 1, name: mine.number }).waitFor();
    await technician.page.getByText(references.customer.name).waitFor();
    await technician.page.getByText(/Avenida Paulista, 1000/).waitFor();
    assert.equal(await technician.page.getByText(references.customer.email).count(), 0, "the e-mail of the customer is not shown to the Technician");
    assert.equal(await technician.page.getByRole("link", { name: "Editar" }).count(), 0);
    // what he may do is in the bar of the field, and only that
    // (at this width the actions are in the header; on a phone they are in the bar of the field)
    await technician.page.getByRole("button", { name: "Iniciar atendimento" }).waitFor();
    for (const name of ["Atribuir", "Agendar", "Cancelar ordem", "Fechar", "Reabrir", "Mais ações"]) assert.equal(await technician.page.getByRole("button", { name }).count(), 0, name);

    // the order of the other technician is the same screen as an order that does not exist, and the API says 404 to both, for the reading and for the actions
    await technician.page.goto(new URL(`/work-orders/${other.id}`, base).href);
    await technician.page.getByText("Ordem não encontrada").waitFor();
    assert.equal(await technician.page.getByText("balcão frigorífico").count(), 0);
    const answer = async (method, urlPath, data) => {
      const xsrf = (await technician.context.cookies()).find((c) => c.name === "XSRF-TOKEN");
      const response = await technician.context.request.fetch(new URL(`/api/v1${urlPath}`, base).href, {
        method,
        data,
        headers: { Accept: "application/json", "X-XSRF-TOKEN": xsrf ? decodeURIComponent(xsrf.value) : "" },
        failOnStatusCode: false,
      });
      return response.status();
    };
    assert.equal(await answer("GET", `/work-orders/${other.id}`), 404);
    assert.equal(await answer("GET", `/work-orders/${other.id}/history`), 404);
    assert.equal(await answer("POST", `/work-orders/${other.id}/transitions`, { action: "start", expected_status: "assigned" }), 404);
    assert.equal(await answer("PUT", `/work-orders/${other.id}/result`, { result_summary: "Não é minha ordem." }), 404);
    assert.equal(await answer("GET", "/work-orders/0193a5c2-7b1e-7e2e-9a1b-00000000dead"), 404);
    assert.equal(await answer("GET", "/work-orders/board"), 403);
    // on his own order what the office does is a 403, and his own history is readable
    assert.equal(await answer("POST", `/work-orders/${mine.id}/transitions`, { action: "close", expected_status: "assigned" }), 403);
    assert.equal(await answer("POST", `/work-orders/${mine.id}/transitions`, { action: "cancel", expected_status: "assigned", reason: "Quero cancelar esta ordem." }), 403);
    assert.equal(await answer("POST", `/work-orders/${mine.id}/reassign`, { expected_status: "assigned", technician_id: technicianB.id, reason: "Troca." }), 403);
    assert.equal(await answer("GET", `/work-orders/${mine.id}/history`), 200);
    const list = await technician.context.request.get(new URL("/api/v1/work-orders?view=active&per_page=100", base).href, { headers: { Accept: "application/json" } });
    const body = await list.json();
    const numbers = body.data.map((order) => order.number);
    assert.ok(numbers.includes(mine.number) && !numbers.includes(other.number));
    assert.ok(body.data.every((order) => order.technician.id === technicianA.id), "only the orders of his own profile");

    // the office screens are not for him: the list takes him to his own, and the creation is the screen of no permission
    await technician.page.goto(new URL("/work-orders?view=board", base).href);
    await technician.page.waitForURL("**/my-work");
    await technician.page.goto(new URL("/work-orders/new", base).href);
    await technician.page.getByRole("heading", { name: "Sem permissão" }).waitFor();
  });

  test("an archived customer and an inactive service are refused on the screen of the order, and are not offered to a new one (E2E 6, BR-CUS-12, BR-SVC-03)", async () => {
    const stamp = Date.now();
    const owner = await session(base);
    await signInThroughTheForm(owner.page, base, users.ownerA);
    await owner.page.waitForURL("**/dashboard");
    const api = apiOf(owner.context, base);
    const { customer, service } = await orderReferences(api, stamp, "Recusa");

    // the form is filled while the customer and the service are still good...
    await owner.page.goto(new URL("/work-orders/new", base).href);
    await owner.page.getByRole("heading", { level: 1, name: "Nova ordem" }).waitFor();
    // typed before the page is hydrated, the text would be lost: wait for the network to be quiet
    await owner.page.waitForLoadState("networkidle");
    await owner.page.getByRole("combobox", { name: /^Cliente/ }).fill(customer.name);
    await owner.page.getByRole("option", { name: new RegExp(customer.name) }).click();
    await owner.page.waitForFunction(() => document.querySelector('select[name="address_id"]')?.value);
    await owner.page.locator('select[name="service_id"]').selectOption({ label: service.name });
    await owner.page.getByLabel("Problema relatado").fill("Pedido de uma ordem que será recusada.");

    // ...and then they stop being good (another person archived the customer and inactivated the service)
    await api("POST", `/customers/${customer.id}/archive`);
    await api("PATCH", `/services/${service.id}`, { is_active: false });
    await owner.page.getByRole("button", { name: "Criar ordem" }).click();

    await owner.page.getByText("Este cliente está arquivado e não pode receber ordens.").first().waitFor();
    await owner.page.getByText("Este serviço está inativo e não pode ser escolhido.").first().waitFor();
    assert.equal(new URL(owner.page.url()).pathname, "/work-orders/new", "still on the form, with what was typed");
    assert.equal(await owner.page.getByLabel("Problema relatado").inputValue(), "Pedido de uma ordem que será recusada.");

    // a new form does not offer them: the customer is not found, and the service is not in the list
    await owner.page.goto(new URL("/work-orders/new", base).href);
    await owner.page.waitForLoadState("networkidle");
    await owner.page.getByRole("combobox", { name: /^Cliente/ }).fill(customer.name);
    await owner.page.getByText("Nenhum cliente encontrado.").waitFor();
    assert.equal(await owner.page.locator('select[name="service_id"]').locator("option", { hasText: service.name }).count(), 0);
  });

  test("responsive: the screens of the orders have no horizontal scroll at 320, 375 and 768 px (NFR-A11Y-05)", async () => {
    const dispatcher = await session(base);
    await signInThroughTheForm(dispatcher.page, base, users.dispatcherA);
    await dispatcher.page.waitForURL("**/dashboard");
    const technician = await session(base);
    await signInThroughTheForm(technician.page, base, users.technicianA);
    await technician.page.waitForURL("**/my-work");
    // an order of his, in progress (the bar of the field has Pausar and Concluir), made through the real workflow
    const owner = await session(base);
    await signInThroughTheForm(owner.page, base, users.ownerA);
    await owner.page.waitForURL("**/dashboard");
    const api = apiOf(owner.context, base);
    const references = await orderReferences(api, Date.now(), "Largura");
    const { mine: technicianA } = await technicianProfiles(api);
    const running = await makeOrder(api, references, "Ordem E2E para conferir a largura das telas.", technicianA);
    await api("POST", `/work-orders/${running.id}/transitions`, { action: "start", expected_status: "assigned" });
    const orders = { mine: { id: running.id, number: running.number } };

    const overflow = (page) => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    const screens = [
      [dispatcher.page, "/work-orders", "Ordens"],
      [dispatcher.page, "/work-orders?view=board", "Ordens"],
      [dispatcher.page, "/work-orders?view=overdue", "Ordens"],
      [dispatcher.page, "/work-orders/new", "Nova ordem"],
      [dispatcher.page, `/work-orders/${orders.mine.id}`, orders.mine.number],
      [dispatcher.page, `/work-orders/${orders.mine.id}/edit`, "Editar ordem"],
      [technician.page, "/my-work", "Minhas ordens"],
      [technician.page, `/work-orders/${orders.mine.id}`, orders.mine.number],
    ];
    for (const width of [320, 375, 768]) {
      for (const [page, route, heading] of screens) {
        await page.setViewportSize({ width, height: 900 });
        await page.goto(new URL(route, base).href);
        await page.getByRole("heading", { level: 1, name: heading }).waitFor();
        await page.waitForLoadState("networkidle");
        const wide = await overflow(page);
        const culprits =
          wide > 0
            ? await page.evaluate(() => {
                const tooWide = (el) => el.getBoundingClientRect().right > window.innerWidth + 0.5 || el.scrollWidth > el.clientWidth + 1;
                return [...document.querySelectorAll("body *")]
                  .filter((el) => tooWide(el) && ![...el.children].some(tooWide))
                  .slice(0, 4)
                  .map((el) => `${el.tagName.toLowerCase()}.${String(el.className).slice(0, 80)} "${(el.textContent ?? "").trim().slice(0, 40)}"`);
              })
            : [];
        assert.ok(wide <= 0, `horizontal scroll of ${wide} px on ${route} at ${width} px: ${culprits.join(" | ")}`);
      }

      // the office on a phone: the primary action and "Ações" in a bar fixed inside the screen (SCR-10)
      await dispatcher.page.setViewportSize({ width, height: 900 });
      await dispatcher.page.goto(new URL(`/work-orders/${orders.mine.id}`, base).href);
      const officeBar = dispatcher.page.getByRole("toolbar", { name: "Ações da ordem" });
      await officeBar.waitFor();
      const officeBox = await officeBar.boundingBox();
      assert.ok(officeBox.x >= 0 && officeBox.x + officeBox.width <= width + 0.5 && officeBox.y + officeBox.height <= 900.5, `the bar of the office is outside the screen at ${width} px`);
      for (const button of await officeBar.getByRole("button").all()) assert.ok((await button.boundingBox()).height >= 44, "the buttons of the bar of the office are at least 44 px high");
      await officeBar.getByRole("button", { name: "Ações" }).click();
      await dispatcher.page.getByRole("menuitem", { name: "Cancelar ordem" }).waitFor();
      await dispatcher.page.keyboard.press("Escape");

      // the dialogs of the workflow (a sheet on a phone) fit the width too, and the bar of the field is inside the screen
      await technician.page.setViewportSize({ width, height: 900 });
      await technician.page.goto(new URL(`/work-orders/${orders.mine.id}`, base).href);
      const fieldBar = technician.page.getByRole("toolbar", { name: "Ações da ordem em campo" });
      await fieldBar.waitFor();
      const box = await fieldBar.boundingBox();
      assert.ok(box.x >= 0 && box.x + box.width <= width + 0.5, `the bar of the field is outside the screen at ${width} px`);
      for (const button of await fieldBar.getByRole("button").all()) assert.ok((await button.boundingBox()).height >= 44, "the buttons of the bar are at least 44 px high");
      await fieldBar.getByRole("button", { name: "Concluir" }).click();
      const dialog = technician.page.getByRole("dialog", { name: "Concluir atendimento" });
      await dialog.waitFor();
      assert.ok((await overflow(technician.page)) <= 0, `horizontal scroll with the dialog of the conclusion open at ${width} px`);
      const frame = await dialog.boundingBox();
      assert.ok(frame.x >= -0.5 && frame.x + frame.width <= width + 0.5, `the dialog is outside the screen at ${width} px`);
      await technician.page.keyboard.press("Escape");
      await dialog.waitFor({ state: "hidden" });
    }
  });

  /** Signs a context in and waits for the landing page of the role. */
  async function signedIn(user, landing, options) {
    const created = await session(base, options);
    await signInThroughTheForm(created.page, base, user);
    await created.page.waitForURL(landing);
    return created;
  }

  test("the full cycle through the screens: the Dispatcher registers the customer and the address, creates, assigns and schedules; the Technician, in another browser, starts, pauses, resumes, comments, attaches, registers a material and concludes; the Dispatcher closes from the board; the panel and the history reflect it (E2E 3 and 7 to 9, US-CUS-01, US-WO-08 to 19, 25, 27, 31, 33, US-DSH-01, 02)", async () => {
    const stamp = Date.now();
    const owner = await signedIn(users.ownerA, "**/dashboard");
    const api = apiOf(owner.context, base);
    const { service } = await orderReferences(api, stamp, "Ciclo");
    const { mine: technicianA } = await technicianProfiles(api);

    const dispatcher = await signedIn(users.dispatcherA, "**/dashboard");
    const page = dispatcher.page;
    // what the panel counted before this order: the flows before this one leave orders of their own
    const panel = async () => (await apiOf(dispatcher.context, base)("GET", "/dashboard"));
    const before = await panel();
    const cell = async (name, expected) => {
      await page.goto(new URL("/dashboard", base).href);
      await page.getByRole("region", { name: "Indicadores das ordens" }).getByRole("link", { name: new RegExp(`^${expected} ${name}, ver lista`) }).waitFor();
    };

    // the Dispatcher registers the customer with the address on the screen
    const customer = { name: `E2E Cliente Ciclo tela ${stamp} Ltda` };
    await page.goto(new URL("/customers/new", base).href);
    await page.getByRole("heading", { level: 1, name: "Novo cliente" }).waitFor();
    await page.waitForLoadState("networkidle");
    await page.getByRole("radio", { name: "Pessoa jurídica" }).check();
    await page.getByLabel("Razão social").fill(customer.name);
    await page.getByLabel("E-mail").fill(`e2e.ciclo.${stamp}@example.test`);
    await page.getByLabel("Telefone").fill("(11) 99999-0000");
    await page.getByLabel("CEP").fill("01310-100");
    await page.getByLabel("Logradouro").fill("Avenida Paulista");
    await page.getByLabel("Número").fill("1000");
    await page.getByLabel("Cidade").fill("São Paulo");
    await page.getByLabel("UF").selectOption("SP");
    await page.getByRole("button", { name: "Salvar cliente" }).click();
    await page.waitForURL(/\/customers\/[0-9a-f-]{36}$/);
    await page.getByRole("heading", { level: 1, name: customer.name }).waitFor();

    // and creates the order for it
    await page.goto(new URL("/work-orders/new", base).href);
    await page.getByRole("heading", { level: 1, name: "Nova ordem" }).waitFor();
    await page.waitForLoadState("networkidle");
    await page.getByRole("combobox", { name: /^Cliente/ }).fill(customer.name);
    await page.getByRole("option", { name: new RegExp(customer.name) }).click();
    await page.waitForFunction(() => document.querySelector('select[name="address_id"]')?.value);
    await page.locator('select[name="service_id"]').selectOption({ label: service.name });
    await page.getByLabel("Problema relatado").fill("O compressor da câmara fria desarma a cada hora.");
    await page.getByRole("button", { name: "Criar ordem" }).click();
    await page.waitForURL(/\/work-orders\/[0-9a-f-]{36}$/);
    const number = (await page.getByRole("heading", { level: 1 }).innerText()).trim();
    await page.locator("[data-status=open]").waitFor();
    const orderPath = new URL(page.url()).pathname;
    await cell("orde(?:m|ns) abertas?", before.open.total + 1);
    await page.goto(new URL(orderPath, base).href);

    // assigns it to the technician (DLG-01): the order becomes Atribuída, and the status is announced
    await page.getByRole("button", { name: "Atribuir" }).click();
    const assign = page.getByRole("dialog", { name: "Atribuir técnico" });
    await assign.getByRole("combobox", { name: /Técnico/ }).selectOption({ label: technicianA.name });
    await assign.getByRole("button", { name: "Atribuir" }).click();
    await page.locator("[data-status=assigned]").waitFor();
    await page.getByText("A ordem agora está Atribuída.").waitFor({ state: "attached" });
    assert.equal(await page.evaluate(() => document.activeElement?.tagName), "H1", "the focus goes to the title after the action");

    // schedules the visit for tomorrow at 09:00 (DLG-02), in the timezone of the company
    await page.getByRole("button", { name: "Agendar" }).click();
    const schedule = page.getByRole("dialog", { name: "Agendar visita" });
    assert.match(await schedule.innerText(), /não verifica conflitos de agenda/);
    await schedule.getByLabel("Data").fill(new Date(Date.now() + 24 * 3600_000).toISOString().slice(0, 10));
    await schedule.getByLabel("Hora").fill("09:00");
    await schedule.getByRole("button", { name: "Salvar" }).click();
    await page.locator("[data-status=scheduled]").waitFor();
    await page.getByText(/às 09:00/).first().waitFor();

    // the Technician, in another browser (a phone): his list has the order; he starts it from the bar of the field
    const technician = await signedIn(users.technicianA, "**/my-work", { viewport: { width: 390, height: 844 } });
    const tech = technician.page;
    await tech.getByRole("link", { name: new RegExp(number) }).click();
    await tech.waitForURL(/\/work-orders\/[0-9a-f-]{36}$/);
    const bar = tech.getByRole("toolbar", { name: "Ações da ordem em campo" });
    await bar.getByRole("button", { name: "Iniciar atendimento" }).click();
    await tech.locator("[data-status=in_progress]").waitFor();

    // pauses with the reason of the wait (DLG-03), the banner says why, and resumes
    await bar.getByRole("button", { name: "Pausar" }).click();
    const pause = tech.getByRole("dialog", { name: "Pausar atendimento" });
    await pause.getByRole("button", { name: "Pausar" }).click();
    await pause.getByText("Escolha o motivo da espera.").first().waitFor();
    await pause.getByRole("radio", { name: "Aguardando peça" }).check();
    await pause.getByLabel(/Observação/).fill("Capacitor encomendado.");
    await pause.getByRole("button", { name: "Pausar" }).click();
    await tech.locator("[data-status=waiting]").waitFor();
    await tech.getByText(/Aguardando peça desde/).waitFor();
    await bar.getByRole("button", { name: "Retomar atendimento" }).click();
    await tech.locator("[data-status=in_progress]").waitFor();

    // a comment, a photo and a material, before the conclusion
    await tech.getByLabel("Novo comentário").fill("Compressor conferido no local.");
    await tech.getByRole("button", { name: "Comentar" }).click();
    await tech.getByRole("region", { name: /Comentários/ }).getByText("Compressor conferido no local.").waitFor();
    await tech.getByTestId("file-Adicionar arquivo").setInputFiles({ name: "compressor.png", mimeType: "image/png", buffer: PNG });
    await tech.getByRole("region", { name: /Anexos/ }).getByText(/Disponível ·/).first().waitFor({ timeout: 45_000 });
    await tech.getByRole("button", { name: "Adicionar material" }).click();
    const material = tech.getByRole("dialog", { name: "Adicionar material" });
    await material.getByLabel("Descrição").fill("Capacitor 45 uF");
    await material.getByLabel("Quantidade").fill("1");
    await material.getByRole("button", { name: "Salvar material" }).click();
    await tech.getByRole("region", { name: /Materiais/ }).getByText("Capacitor 45 uF").waitFor();

    // concludes with the result (DLG-04): the summary and the outcome are required
    await bar.getByRole("button", { name: "Concluir" }).click();
    const conclude = tech.getByRole("dialog", { name: "Concluir atendimento" });
    await conclude.getByLabel(/O que foi feito/).fill("curto");
    await conclude.getByRole("button", { name: "Concluir" }).click();
    await conclude.getByText("Descreva o que foi feito com pelo menos 10 caracteres.").first().waitFor();
    await conclude.getByLabel(/O que foi feito/).fill("Troca do capacitor de partida e teste de operação.");
    await conclude.getByRole("radio", { name: "Resolvido", exact: true }).check();
    await conclude.getByRole("button", { name: "Concluir" }).click();
    await tech.locator("[data-status=completed]").waitFor();
    assert.equal(await tech.getByRole("toolbar", { name: "Ações da ordem em campo" }).count(), 0, "a completed order has no bar of the field");
    await tech.getByText("Troca do capacitor de partida e teste de operação.").waitFor();

    // the panel counts it as concluded; the Dispatcher closes it (DLG-07) from the button of the card on the board: read only from then on
    await cell("orde(?:m|ns) concluídas? no período", before.completed.total + 1);
    await page.goto(new URL("/work-orders?view=board", base).href);
    await page.getByRole("button", { name: `Fechar (${number})` }).click();
    const close = page.getByRole("alertdialog", { name: "Fechar a ordem?" });
    await close.getByLabel(/Nota/).fill("Cliente satisfeito com o atendimento.");
    await close.getByRole("button", { name: "Fechar ordem" }).click();
    await page.getByRole("button", { name: `Fechar (${number})` }).waitFor({ state: "detached" });
    await cell("orde(?:m|ns) concluídas? no período", before.completed.total + 1);
    assert.equal((await panel()).open.total, before.open.total);
    await page.goto(new URL(orderPath, base).href);
    await page.locator("[data-status=closed]").waitFor();
    await page.getByText("Ordem fechada. Ela é somente para consulta.").waitFor();
    assert.equal(await page.getByRole("button", { name: "Mais ações" }).count(), 0);
    assert.equal(await page.getByRole("link", { name: "Editar" }).count(), 0);

    // the history has every step, newest first, with who did it
    const history = page.getByRole("region", { name: "Histórico" });
    for (const text of [/fechou a ordem/, /concluiu o atendimento/, /retomou o atendimento/, /pausou o atendimento/, /iniciou o atendimento/, /agendou a visita para/, new RegExp(`atribuiu a ordem a ${technicianA.name}`), /criou a ordem/])
      await history.getByText(text).first().waitFor();
    await history.getByText("Motivo: Aguardando peça").waitFor();
    await history.getByText("Resultado: Resolvido").waitFor();
    for (const text of [/comentou/, /anexou um arquivo/, /registrou um material/]) await history.getByText(text).first().waitFor();
    const lines = await history.getByRole("listitem").allInnerTexts();
    assert.match(lines[0], /fechou a ordem/);
    assert.match(lines.at(-1), /criou a ordem/);

    // the order left his active list for the tab of the completed ones
    await tech.goto(new URL("/my-work", base).href);
    await tech.getByRole("heading", { level: 1, name: "Minhas ordens" }).waitFor();
    assert.equal(await tech.getByRole("link", { name: new RegExp(number) }).count(), 0);
    await tech.getByRole("link", { name: "Concluídas" }).click();
    await tech.getByRole("link", { name: new RegExp(number) }).waitFor();
  });

  test("the Dispatcher cancels an assigned order with a justification of 10 characters: the order is read only, the reason is shown, and the Technician finds it cancelled (E2E 10, US-WO-21)", async () => {
    const stamp = Date.now();
    const owner = await signedIn(users.ownerA, "**/dashboard");
    const api = apiOf(owner.context, base);
    const references = await orderReferences(api, stamp, "Cancela");
    const { mine: technicianA } = await technicianProfiles(api);
    const order = await makeOrder(api, references, "Ordem E2E que o cliente vai desmarcar.", technicianA);

    const dispatcher = await signedIn(users.dispatcherA, "**/dashboard");
    const page = dispatcher.page;
    await page.goto(new URL(`/work-orders/${order.id}`, base).href);
    await page.locator("[data-status=assigned]").waitFor();
    await page.getByRole("button", { name: "Mais ações" }).click();
    await page.getByRole("menuitem", { name: "Cancelar ordem" }).click();
    const dialog = page.getByRole("alertdialog", { name: new RegExp(`Cancelar a ordem ${order.number}`) });
    assert.equal(await page.evaluate(() => document.activeElement?.tagName), "TEXTAREA", "the focus starts on the justification, never on the destructive button");
    await dialog.getByLabel(/Justificativa/).fill("curto");
    await dialog.getByRole("button", { name: "Cancelar ordem" }).click();
    await dialog.getByText("Escreva pelo menos 10 caracteres.").waitFor();
    assert.equal(await page.locator("[data-status=assigned]").count(), 1, "nothing was written");

    await dialog.getByLabel(/Justificativa/).fill("Cliente desistiu do serviço.");
    await dialog.getByRole("button", { name: "Cancelar ordem" }).click();
    await page.locator("[data-status=cancelled]").waitFor();
    await page.getByText("Ordem cancelada").first().waitFor();
    await page.getByText("Motivo: Cliente desistiu do serviço.").first().waitFor();
    assert.equal(await page.getByRole("button", { name: "Mais ações" }).count(), 0);

    // the Technician still reads it, as a read only order with the reason, and it is in neither of his tabs
    const technician = await signedIn(users.technicianA, "**/my-work", { viewport: { width: 390, height: 844 } });
    assert.equal(await technician.page.getByRole("link", { name: new RegExp(order.number) }).count(), 0);
    await technician.page.goto(new URL(`/work-orders/${order.id}`, base).href);
    await technician.page.getByText("Ordem cancelada").first().waitFor();
    assert.equal(await technician.page.getByRole("toolbar", { name: "Ações da ordem em campo" }).count(), 0);
  });

  test("the Dispatcher reopens a completed order with a reason: it goes back to in progress, the Technician has his bar again, and the history says so (E2E 9, US-WO-20)", async () => {
    const stamp = Date.now();
    const owner = await signedIn(users.ownerA, "**/dashboard");
    const api = apiOf(owner.context, base);
    const references = await orderReferences(api, stamp, "Reabre");
    const { mine: technicianA } = await technicianProfiles(api);
    const order = await makeOrder(api, references, "Ordem E2E que volta para retrabalho.", technicianA);
    const technician = await signedIn(users.technicianA, "**/my-work", { viewport: { width: 390, height: 844 } });
    const techApi = apiOf(technician.context, base);
    await techApi("POST", `/work-orders/${order.id}/transitions`, { action: "start", expected_status: "assigned" });
    await techApi("POST", `/work-orders/${order.id}/transitions`, { action: "complete", expected_status: "in_progress", result_summary: "Vazamento corrigido na conexão.", outcome: "resolved" });

    const dispatcher = await signedIn(users.dispatcherA, "**/dashboard");
    const page = dispatcher.page;
    await page.goto(new URL(`/work-orders/${order.id}`, base).href);
    await page.locator("[data-status=completed]").waitFor();
    await page.getByRole("button", { name: "Reabrir" }).click();
    const dialog = page.getByRole("dialog", { name: "Reabrir ordem" });
    await dialog.getByRole("button", { name: "Reabrir" }).click();
    await dialog.getByText("Informe o motivo.").first().waitFor();
    await dialog.getByLabel("Motivo").fill("Vazamento persiste");
    await dialog.getByRole("button", { name: "Reabrir" }).click();
    await page.locator("[data-status=in_progress]").waitFor();
    await page.getByRole("region", { name: "Histórico" }).getByText(/reabriu a ordem/).first().waitFor();
    await page.getByRole("region", { name: "Histórico" }).getByText("Motivo: Vazamento persiste").first().waitFor();

    await technician.page.goto(new URL(`/work-orders/${order.id}`, base).href);
    const bar = technician.page.getByRole("toolbar", { name: "Ações da ordem em campo" });
    await bar.getByRole("button", { name: "Concluir" }).waitFor();
    await bar.getByRole("button", { name: "Pausar" }).waitFor();
  });

  test("a change at the same moment is handled on the screen: the Dispatcher cancels an order that the Technician has just started, sees that it changed, and reloads (E2E 12, US-WO-23)", async () => {
    const stamp = Date.now();
    const owner = await signedIn(users.ownerA, "**/dashboard");
    const api = apiOf(owner.context, base);
    const references = await orderReferences(api, stamp, "Conflito");
    const { mine: technicianA } = await technicianProfiles(api);
    const order = await makeOrder(api, references, "Ordem E2E para o conflito de transição.", technicianA);

    const dispatcher = await signedIn(users.dispatcherA, "**/dashboard");
    const page = dispatcher.page;
    await page.goto(new URL(`/work-orders/${order.id}`, base).href);
    await page.locator("[data-status=assigned]").waitFor();
    await page.waitForLoadState("networkidle");

    // the Technician starts it while the Dispatcher still sees "Atribuída"
    const technician = await signedIn(users.technicianA, "**/my-work", { viewport: { width: 390, height: 844 } });
    await apiOf(technician.context, base)("POST", `/work-orders/${order.id}/transitions`, { action: "start", expected_status: "assigned" });

    await page.getByRole("button", { name: "Mais ações" }).click();
    await page.getByRole("menuitem", { name: "Cancelar ordem" }).click();
    const dialog = page.getByRole("alertdialog");
    await dialog.getByLabel(/Justificativa/).fill("Cliente desistiu do serviço.");
    await dialog.getByRole("button", { name: "Cancelar ordem" }).click();

    // 409: nothing was cancelled, the dialog says the order changed and offers to reload
    await dialog.getByText(/mudou enquanto você o via/).waitFor();
    await dialog.getByRole("button", { name: "Recarregar" }).click();
    await page.locator("[data-status=in_progress]").waitFor();
    assert.equal(await page.locator("[data-status=cancelled]").count(), 0);
    await page.getByRole("button", { name: "Concluir" }).waitFor();
  });

  // ---- comments, attachments and materials in the real browser (E2E 8, US-WO-25, 27 to 31 and delivery in the real browser) ----

  // A 1 x 1 PNG and a tiny PDF: real bytes with the signatures that the verification of the object reads
  const PNG = Buffer.from("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==", "base64");
  const PDF = Buffer.from("%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");

  /** An order of the Technician that is already being worked on, made by the API (the references are fictitious and removed by `make e2e-cleanup`). */
  async function fieldOrder(label) {
    const owner = await signedIn(users.ownerA, "**/dashboard");
    const api = apiOf(owner.context, base);
    const references = await orderReferences(api, Date.now(), label);
    const { mine: technicianA } = await technicianProfiles(api);
    const order = await makeOrder(api, references, `Ordem E2E (${label}) para comentários, anexos e materiais.`, technicianA);
    await api("POST", `/work-orders/${order.id}/transitions`, { action: "start", expected_status: "assigned" });

    return { owner, api, order };
  }

  /** Waits until the list of the order says that every attachment is decided (the worker verified them). */
  async function attachmentsDecided(api, orderId, count) {
    for (let i = 0; i < 60; i += 1) {
      const list = await api("GET", `/work-orders/${orderId}/attachments`);
      if (list.length >= count && list.every((item) => item.stage === "available" || item.stage === "rejected")) return list;
      await new Promise((resolve) => setTimeout(resolve, 1000));
    }
    throw new Error("the attachments were not verified in 60 s (is the queue worker running? make ps)");
  }

  test("the Technician, on a phone, attaches a photo and a PDF to his order, comments and registers a material; the Dispatcher sees and downloads them; another company reaches none of it; a closed order is read only (E2E 8, US-WO-25, 27 to 31, US-SEC-04, US-WO-24)", async () => {
    const { api, order } = await fieldOrder("Anexos");
    const technician = await signedIn(users.technicianA, "**/my-work", { viewport: { width: 390, height: 844 } });
    const page = technician.page;
    await page.goto(new URL(`/work-orders/${order.id}`, base).href);
    const attachments = page.getByRole("region", { name: /Anexos/ });
    await attachments.waitFor();
    await page.waitForLoadState("networkidle");

    // a photo and a PDF, chosen like the chooser of the phone does it: sent straight to the storage, then verified by the worker
    await page.getByTestId("file-Adicionar arquivo").setInputFiles({ name: "foto da caixa.png", mimeType: "image/png", buffer: PNG });
    await attachments.getByText(/Disponível ·/).first().waitFor({ timeout: 45_000 });
    await page.getByTestId("file-Adicionar arquivo").setInputFiles({ name: "laudo.pdf", mimeType: "application/pdf", buffer: PDF });
    await attachments.getByRole("link", { name: "Baixar PDF" }).waitFor({ timeout: 45_000 });
    // the thumbnail is the <img> of the authorized endpoint, with the cookie of the session: it loaded
    await page.waitForFunction(() => {
      const img = document.querySelector('img[alt="Miniatura de foto da caixa.png"]');
      return img instanceof HTMLImageElement && img.complete && img.naturalWidth === 1;
    });
    // 44 px targets on the phone
    const heights = await page.evaluate(() => ["Adicionar arquivo", "Tirar foto", "Comentar", "Adicionar material"].map((name) => Math.round([...document.querySelectorAll("button")].find((b) => b.textContent.trim() === name).getBoundingClientRect().height)));
    assert.deepEqual(heights, [44, 44, 44, 44]);

    // a comment (the focus stays in the field and the screen says so)
    await page.getByLabel("Novo comentário").fill("Cheguei ao local.\nA <b>câmara</b> está sem gás.");
    await page.getByRole("button", { name: "Comentar" }).click();
    await page.getByText("Cheguei ao local.", { exact: false }).first().waitFor();
    assert.equal(await page.evaluate(() => document.querySelectorAll("b").length), 0, "the markup of a comment is text");

    // a material, with no field for the cost (the Technician has no finance.view)
    await page.getByRole("button", { name: "Adicionar material" }).click();
    const dialog = page.getByRole("dialog", { name: "Adicionar material" });
    assert.equal(await dialog.getByLabel(/Custo unitário/).count(), 0);
    await dialog.getByLabel("Descrição").fill("Gás R410A");
    await dialog.getByLabel("Quantidade").fill("2,5");
    await dialog.getByLabel(/Unidade/).fill("kg");
    await dialog.getByRole("button", { name: "Salvar material" }).click();
    await page.getByRole("region", { name: /Materiais/ }).getByText("Gás R410A").waitFor();
    await page.getByRole("region", { name: /Materiais/ }).getByText(/2,5 kg/).waitFor();
    assert.ok((await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)) <= 0, "no horizontal scroll on the phone");

    // the Dispatcher, in another browser, sees all of it and downloads the PDF
    const dispatcher = await signedIn(users.dispatcherA, "**/dashboard");
    const office = dispatcher.page;
    await office.goto(new URL(`/work-orders/${order.id}`, base).href);
    await office.getByRole("region", { name: /Comentários/ }).getByText("Cheguei ao local.", { exact: false }).waitFor();
    assert.match(await office.getByRole("region", { name: /Comentários/ }).innerText(), /Técnico/);
    await office.waitForFunction(() => {
      const img = document.querySelector('img[alt="Miniatura de foto da caixa.png"]');
      return img instanceof HTMLImageElement && img.complete && img.naturalWidth === 1;
    });
    const [download] = await Promise.all([office.waitForEvent("download"), office.getByRole("link", { name: "Baixar PDF" }).click()]);
    assert.equal(download.suggestedFilename(), "laudo.pdf");
    const { readFile } = await import("node:fs/promises");
    assert.deepEqual(await readFile(await download.path()), PDF);
    const materials = await office.getByRole("region", { name: /Materiais/ }).innerText();
    assert.match(materials, /Gás R410A/);
    assert.doesNotMatch(materials, /R\$/, "the Dispatcher has no finance.view: no cost");

    // another company: the same URLs are 404 for the API and the <img> does not load
    const list = await api("GET", `/work-orders/${order.id}/attachments`);
    const photo = list.find((item) => item.content_type === "image/png");
    const stranger = await signedIn(users.adminB, "**/dashboard");
    const url = new URL(`/api/v1/work-orders/${order.id}/attachments/${photo.id}/content`, base).href;
    assert.equal((await stranger.context.request.get(url, { failOnStatusCode: false })).status(), 404);
    const loaded = await stranger.page.evaluate(
      (src) =>
        new Promise((resolve) => {
          const img = new Image();
          img.onload = () => resolve(true);
          img.onerror = () => resolve(false);
          img.src = src;
        }),
      url,
    );
    assert.equal(loaded, false, "the image of another company must not load");

    // the order is closed: read only on the screen and on the API
    await api("POST", `/work-orders/${order.id}/transitions`, { action: "complete", expected_status: "in_progress", result_summary: "Serviço executado e testado em campo.", outcome: "resolved" });
    await api("POST", `/work-orders/${order.id}/transitions`, { action: "close", expected_status: "completed" });
    await office.reload();
    await office.getByRole("region", { name: /Anexos/ }).getByText(/só é possível consultar/).waitFor();
    for (const name of ["Adicionar arquivo", "Tirar foto", "Comentar", "Adicionar material"]) {
      assert.equal(await office.getByRole("button", { name }).count(), 0, `${name} must not be offered on a closed order`);
    }
    assert.equal(await office.getByRole("button", { name: /^Remover/ }).count(), 0);
    await office.getByRole("region", { name: /Anexos/ }).getByRole("link", { name: "Baixar PDF" }).waitFor();
    const refused = await dispatcher.context.request.post(new URL(`/api/v1/work-orders/${order.id}/comments`, base).href, {
      data: { body: "Tarde demais." },
      headers: { "X-XSRF-TOKEN": decodeURIComponent((await dispatcher.context.cookies()).find((c) => c.name === "XSRF-TOKEN").value), Accept: "application/json" },
      failOnStatusCode: false,
    });
    assert.equal(refused.status(), 409);
    assert.equal((await refused.json()).code, "work_order_locked");
  });

  test("in the real browser: the PUT goes straight to the storage with the CORS of the bucket (and fails from another origin), <img> and the PDF come from the authorized endpoint with the headers of the proxy, HEAD works, and nothing is served without a session", async () => {
    const { owner, api, order } = await fieldOrder("Provas");
    const page = owner.page;
    await page.goto(new URL(`/work-orders/${order.id}`, base).href);
    await page.waitForLoadState("networkidle");
    const xsrf = async () => decodeURIComponent((await owner.context.cookies()).find((c) => c.name === "XSRF-TOKEN").value);

    const ask = async (name, type, size) =>
      (await owner.context.request.post(new URL(`/api/v1/work-orders/${order.id}/attachments`, base).href, {
        data: { filename: name, content_type: type, size_bytes: size },
        headers: { "X-XSRF-TOKEN": await xsrf(), Accept: "application/json", "Idempotency-Key": randomUUID() },
      }).then(async (response) => (await response.json()).data));
    const confirm = (id) => api("POST", `/work-orders/${order.id}/attachments/${id}/confirm`);

    // 1. the PUT of the browser, from the origin of the app, straight to the storage: the preflight of the CORS rule passes and the answer is readable
    const photo = await ask("prova.png", "image/png", PNG.length);
    const put = await page.evaluate(
      async ({ upload, bytes }) => {
        const response = await fetch(upload.url, { method: "PUT", headers: { "Content-Type": upload.headers["Content-Type"] }, body: new Uint8Array(bytes) });
        return { status: response.status, ok: response.ok };
      },
      { upload: photo.upload, bytes: [...PNG] },
    );
    assert.deepEqual(put, { status: 200, ok: true });
    await confirm(photo.attachment.id);

    // 2. the same kind of PUT from ANOTHER origin (127.0.0.1 is not in the CORS rule): the browser refuses it before it is sent, and nothing is stored
    const stolen = await ask("outra-origem.png", "image/png", PNG.length);
    const other = await session(base);
    await other.page.goto("http://127.0.0.1:8088/login");
    const blocked = await other.page.evaluate(
      async ({ upload, bytes }) => {
        try {
          await fetch(upload.url, { method: "PUT", headers: { "Content-Type": upload.headers["Content-Type"] }, body: new Uint8Array(bytes) });
          return "sent";
        } catch (error) {
          return `blocked: ${error instanceof TypeError}`;
        }
      },
      { upload: stolen.upload, bytes: [...PNG] },
    );
    assert.equal(blocked, "blocked: true");
    assert.ok(other.problems.some((line) => /blocked by CORS policy/.test(line)), "Chromium reports the CORS refusal");
    await confirm(stolen.attachment.id);

    // 3. a PDF through the same path
    const pdf = await ask("laudo.pdf", "application/pdf", PDF.length);
    const putPdf = await page.evaluate(async ({ upload, bytes }) => (await fetch(upload.url, { method: "PUT", headers: { "Content-Type": upload.headers["Content-Type"] }, body: new Uint8Array(bytes) })).status, { upload: pdf.upload, bytes: [...PDF] });
    assert.equal(putPdf, 200);
    await confirm(pdf.attachment.id);

    const decided = await attachmentsDecided(api, order.id, 3);
    const byName = Object.fromEntries(decided.map((item) => [item.original_filename, item]));
    assert.equal(byName["prova.png"].stage, "available");
    assert.equal(byName["laudo.pdf"].stage, "available");
    // what the other origin tried never reached the storage: the verification found no object
    assert.equal(byName["outra-origem.png"].stage, "rejected");
    assert.equal(byName["outra-origem.png"].rejection_reason, "size_mismatch");

    const contentUrl = (item) => new URL(`/api/v1/work-orders/${order.id}/attachments/${item.id}/content`, base).href;

    // 4. <img src> with the cookie of the session loads, in the page of the app
    const image = await page.evaluate(
      (src) =>
        new Promise((resolve) => {
          const img = new Image();
          img.onload = () => resolve({ loaded: true, width: img.naturalWidth });
          img.onerror = () => resolve({ loaded: false, width: 0 });
          img.src = src;
        }),
      contentUrl(byName["prova.png"]),
    );
    assert.deepEqual(image, { loaded: true, width: 1 });

    // 5. the headers of the delivery, by GET and by HEAD (what the browser and a proxy see): the type of the DATABASE, no sniffing, a sandbox, no store, nothing of the storage
    for (const method of ["GET", "HEAD"]) {
      const response = await owner.context.request.fetch(contentUrl(byName["prova.png"]), { method, failOnStatusCode: false, maxRedirects: 0 });
      assert.equal(response.status(), 200, method);
      const headers = response.headers();
      assert.equal(headers["content-type"], "image/png", method);
      assert.equal(headers["x-content-type-options"], "nosniff", method);
      assert.match(headers["content-security-policy"] ?? "", /sandbox/, method);
      assert.match(headers["cache-control"] ?? "", /no-store/, method);
      assert.match(headers["cache-control"] ?? "", /private/, method);
      assert.equal(headers["content-disposition"], undefined, `${method}: an image is shown, not downloaded`);
      for (const leaked of ["x-accel-redirect", "etag", "x-amz-request-id", "server-timing"]) assert.equal(headers[leaked], undefined, `${method} must not carry ${leaked}`);
      assert.ok(!Object.keys(headers).some((name) => name.startsWith("x-amz-")), `${method}: no header of the storage`);
      if (method === "GET") assert.deepEqual(await response.body(), PNG);
    }

    // 6. the PDF by a top-level navigation: it downloads, with its own name, and is never rendered in the page of the app
    const [download] = await Promise.all([page.waitForEvent("download"), page.evaluate((href) => { window.location.href = href; }, contentUrl(byName["laudo.pdf"]))]);
    assert.equal(download.suggestedFilename(), "laudo.pdf");
    const pdfHeaders = (await owner.context.request.fetch(contentUrl(byName["laudo.pdf"]), { method: "HEAD" })).headers();
    assert.equal(pdfHeaders["content-type"], "application/pdf");
    assert.match(pdfHeaders["content-disposition"], /^attachment; filename=/);
    assert.equal(pdfHeaders["x-content-type-options"], "nosniff");

    // 7. an attachment that is not available is a 404, and so is a visit without a session (401 first)
    assert.equal((await owner.context.request.get(contentUrl(byName["outra-origem.png"]), { failOnStatusCode: false })).status(), 404);
    const anonymous = await session(base);
    assert.equal((await anonymous.context.request.get(contentUrl(byName["prova.png"]), { failOnStatusCode: false })).status(), 401);
    const raw = await fetch(contentUrl(byName["prova.png"]), { redirect: "manual" });
    assert.equal(raw.status, 401);

    // the objects of this test leave the bucket now (the order stays for `make e2e-cleanup`)
    for (const item of decided) await api("DELETE", `/work-orders/${order.id}/attachments/${item.id}`);

    // the page of the other origin also tried the hot reload socket of the dev server, which refuses it: noise of `next dev`, not of the app
    assert.ok(other.problems.every((line) => /CORS policy|WebSocket connection to 'ws:\/\/127\.0\.0\.1:8088\/_next\/hmr/.test(line)), `unexpected: ${other.problems.join(" | ")}`);
    other.problems.length = 0;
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
