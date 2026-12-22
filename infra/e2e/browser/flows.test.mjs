// make test-e2e: the user flows of the frontend in a REAL Chromium, through the real Nginx, on HTTP (8088) and HTTPS
// (8443, `__Host-` cookies). Fictitious seed users only (companies A and B). Every context signs out when its test
// ends, and the one test that changes a password puts the seed password back (even when it fails).
import assert from "node:assert/strict";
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

    // the profile: data and the explanatory empty history, then the status is changed and back
    await owner.page.getByRole("heading", { level: 1, name: person }).waitFor();
    await owner.page.getByRole("heading", { name: "Nenhuma ordem atendida" }).waitFor();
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
