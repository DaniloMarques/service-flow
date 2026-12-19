// proof (make verify-ssr-guard): the hybrid SSR guard of the Next.js server, through the real Nginx on HTTP (8088) and
// HTTPS (8443), with a real session in Valkey. No browser: plain HTTP requests with a hand made cookie jar, so every
// header the Next.js server sends back can be inspected (above all: no Set-Cookie coming from the API).
// Fictitious seed users only. Every visitor signs out at the end, so nothing is left behind.
import assert from "node:assert/strict";
import { afterEach, beforeEach, describe, test } from "node:test";

import { env, resetLimiter, schemes, sleep, users, valkey, Visitor } from "../lib/stack.mjs";

const visitors = [];
function visitor(base) {
  const created = new Visitor(base);
  visitors.push(created);
  return created;
}

beforeEach(resetLimiter);
afterEach(async () => {
  for (const v of visitors.splice(0)) {
    try {
      // A fresh CSRF token first: a session that was expired or restored has a new token, and a logout without it
      // would answer 419 and leave the "lembrar-me" device token of the account behind
      await v.csrf();
      await v.logout();
    } catch {
      // the session may be gone already
    }
  }
});

// Next.js answers a flight request that lacks the cache busting `_rsc` value with a 307 to the same path plus the
// value; the browser always sends it. Follow that one step the way a client would.
async function rscFetch(v, path, extra = {}) {
  const headers = { rsc: "1", accept: "text/x-component", ...extra };
  let response = await v.fetch(path, { headers });
  if (response.status === 307 && /_rsc/.test(response.headers.get("location") ?? "")) {
    await response.text();
    response = await v.fetch(response.headers.get("location"), { headers });
  }
  return response;
}

const noSetCookie = (response, label) =>
  assert.deepEqual(response.headers.getSetCookie(), [], `${label}: the response carries Set-Cookie`);

for (const [scheme, base] of schemes) {
  describe(`SSR guard over ${scheme} (${base})`, () => {
    test("a valid session renders the shell in the HTML of the server, with no Set-Cookie and the request id forwarded", async () => {
      const v = visitor(base);
      await v.login(users.ownerA);
      const id = `guard-${scheme}-${Date.now()}`;

      const response = await v.fetch("/dashboard", { headers: { accept: "text/html", "x-request-id": id } });
      const html = await response.text();

      assert.equal(response.status, 200);
      assert.match(html, /<h1[^>]*>Painel<\/h1>/, "the page title is in the server HTML");
      assert.match(html, /aria-label="Navegação principal"/, "the navigation is in the server HTML");
      assert.match(html, /Empresa Demo A/, "the company is in the server HTML");
      assert.match(html, /Owner a/, "the user menu is in the server HTML");
      assert.doesNotMatch(html, /Carregando|Skeleton/i);
      noSetCookie(response, "protected page");
      assert.match(response.headers.get("cache-control") ?? "", /no-store|private/);
      assert.equal(response.headers.get("x-request-id"), id, "Nginx keeps the id it was given");
      assert.equal(response.headers.get("x-sf-guard-request-id"), id, "the API echoed the id that the guard forwarded");
      if (scheme === "https") assert.equal(v.sessionCookieName(), "__Host-serviceflow_session");
      else assert.equal(v.sessionCookieName(), "serviceflow_session");
    });

    test("a client navigation (RSC request) with a valid session is answered without Set-Cookie", async () => {
      const v = visitor(base);
      await v.login(users.ownerA);

      const response = await rscFetch(v, "/account");
      const body = await response.text();

      assert.equal(response.status, 200);
      assert.match(response.headers.get("content-type") ?? "", /text\/x-component/);
      assert.match(body, /Meu perfil/);
      noSetCookie(response, "RSC");
    });

    test("without a session the guard redirects to the login with the way back, before any protected HTML", async () => {
      const v = visitor(base);

      const response = await v.fetch("/dashboard?tab=1&_rsc=zzz");
      assert.equal(response.status, 307);
      assert.equal(response.headers.get("location"), `${base}/login?next=${encodeURIComponent("/dashboard?tab=1")}`);
      assert.doesNotMatch(await response.text(), /<html|Painel|Navegação principal/, "no protected HTML in the redirect");
      noSetCookie(response, "redirect");

      const login = await (await v.fetch("/login")).text();
      assert.match(login, /Entrar na sua conta/);
    });

    test("a visitor with no session cookie is redirected without the API starting a session nobody can use", async () => {
      const before = (await valkey(env.sessionDb, "DBSIZE")) ?? 0;
      const anonymous = visitor(base);
      for (let i = 0; i < 5; i += 1) {
        const response = await anonymous.fetch("/dashboard");
        assert.equal(response.status, 307);
        await response.text();
      }
      const after = await valkey(env.sessionDb, "DBSIZE");
      assert.equal(after, before, "anonymous guard calls must not create sessions in Valkey");
    });

    test("an expired session goes to the expired screen, and it says so", async () => {
      const v = visitor(base);
      await v.login(users.ownerA);
      await v.expireSession();

      const response = await v.fetch("/account");
      assert.equal(response.status, 307);
      assert.equal(response.headers.get("location"), `${base}/session-expired?next=%2Faccount`);
      noSetCookie(response, "expired redirect");

      const screen = await v.fetch("/session-expired?next=%2Faccount");
      const html = await screen.text();
      assert.equal(screen.status, 200);
      assert.match(html, /Sua sessão terminou/);
      assert.doesNotMatch(html, /Sua sessão foi encerrada/);
      noSetCookie(screen, "expired screen");

      // The 401 `session_expired` is answered once for a cookie (the API then keeps a fresh session under the same
      // id): the next request with the same cookie is a plain `unauthenticated`, and the login screen is the answer.
      const again = await v.fetch("/account");
      assert.equal(again.headers.get("location"), `${base}/login?next=%2Faccount`);
    });

    test("a revoked session (password changed elsewhere) goes to the revoked screen, a different one", async () => {
      const original = env.password;
      const temporary = "guard-temporary-Password-4417";
      const other = visitor(base);
      const mine = visitor(base);
      await mine.login(users.adminB);
      await other.login(users.adminB);

      try {
        await other.csrf();
        const change = await other.api("PUT", "/auth/me/password", { current_password: original, password: temporary });
        assert.equal(change.status, 204, await change.text());
        await other.csrf();

        const response = await mine.fetch("/account");
        assert.equal(response.status, 307);
        assert.equal(response.headers.get("location"), `${base}/session-revoked?next=%2Faccount`);
        noSetCookie(response, "revoked redirect");

        const screen = await mine.fetch("/session-revoked?next=%2Faccount");
        const html = await screen.text();
        assert.match(html, /Sua sessão foi encerrada/);
        assert.doesNotMatch(html, /Sua sessão terminou/);
      } finally {
        // Put the seed password back (the session that changed it is still valid)
        const restore = await other.api("PUT", "/auth/me/password", { current_password: temporary, password: original });
        assert.equal(restore.status, 204, "the seed password must be restored");
      }
    });

    test("/login with a session goes to the home of the role, or to a safe next path", async () => {
      const owner = visitor(base);
      await owner.login(users.ownerA);
      const technician = visitor(base);
      await technician.login(users.technicianA);

      assert.equal((await owner.fetch("/login")).headers.get("location"), `${base}/dashboard`);
      assert.equal((await technician.fetch("/login")).headers.get("location"), `${base}/my-work`);
      assert.equal((await owner.fetch("/login?next=%2Faccount")).headers.get("location"), `${base}/account`);
      for (const evil of ["//evil.example", "https://evil.example", "/\t/evil.example", "/\\evil.example"]) {
        const response = await owner.fetch(`/login?next=${encodeURIComponent(evil)}`);
        assert.equal(response.headers.get("location"), `${base}/dashboard`, `next=${evil} must be dropped`);
      }
    });

    test("the screens of the role: the technician is sent to his home, 403 and 404 stay inside the shell", async () => {
      const technician = visitor(base);
      await technician.login(users.technicianA);

      const home = await technician.fetch("/");
      assert.equal(new URL(home.headers.get("location"), base).href, `${base}/my-work`);

      const forbidden = await technician.fetch("/settings/users");
      const forbiddenHtml = await forbidden.text();
      assert.match(forbiddenHtml, /Sem permissão/);
      assert.match(forbiddenHtml, /aria-label="Navegação principal"/, "the shell stays");

      const missing = await technician.fetch("/does-not-exist");
      const missingHtml = await missing.text();
      assert.equal(missing.status, 404);
      assert.match(missingHtml, /Página não encontrada/);
      assert.doesNotMatch(missingHtml, /Usuários/, "no menu item the role cannot see");
    });

    test("the session header cannot be forged by a client", async () => {
      const anonymous = visitor(base);
      const forged = Buffer.from(
        JSON.stringify({ me: { user: { id: "x", name: "Intruso", email: "x@x" }, membership: { role_key: "owner" } }, serverNow: Date.now() }),
      ).toString("base64url");
      const noCookie = await anonymous.fetch("/dashboard", { headers: { "x-sf-session": forged } });
      assert.equal(noCookie.status, 307, "a forged header does not replace the session");

      const v = visitor(base);
      await v.login(users.ownerA);
      const html = await (await v.fetch("/dashboard", { headers: { "x-sf-session": forged } })).text();
      assert.match(html, /Owner a/);
      assert.doesNotMatch(html, /Intruso/);
    });

    test("the guard call renews the inactivity time on the server; a prefetch does not (effect documented in)", async () => {
      const v = visitor(base);
      await v.login(users.ownerA);

      const afterLogin = await v.sessionTtlMs();
      assert.ok(afterLogin > 7_100_000, `fresh session of 2 h in Valkey, got ${afterLogin} ms`);

      await sleep(3000);
      const aged = await v.sessionTtlMs();
      assert.ok(aged <= afterLogin - 2500, "time passes with no request");

      const prefetch = await v.fetch("/dashboard?_rsc=abc", { headers: { rsc: "1", "next-router-prefetch": "1" } });
      await prefetch.text();
      const afterPrefetch = await v.sessionTtlMs();
      assert.ok(afterPrefetch <= aged, `a prefetch must not renew the session (was ${aged}, now ${afterPrefetch})`);

      const navigation = await v.fetch("/dashboard");
      await navigation.text();
      const afterNavigation = await v.sessionTtlMs();
      assert.ok(afterNavigation >= afterPrefetch + 2500, `a navigation renews it (was ${afterPrefetch}, now ${afterNavigation})`);
      assert.ok(afterNavigation > 7_100_000);
    });

    test("with remember me, a session lost to inactivity is restored by the guard in silence, still without Set-Cookie", async () => {
      const v = visitor(base);
      await v.login(users.ownerA, env.password, true);
      assert.ok(v.cookie(scheme === "https" ? "__Host-serviceflow_remember" : "serviceflow_remember"), "the device cookie exists");
      await v.expireSession();

      const response = await v.fetch("/dashboard");
      assert.equal(response.status, 200);
      assert.match(await response.text(), /<h1[^>]*>Painel<\/h1>/);
      noSetCookie(response, "restored session");
    });
  });
}
