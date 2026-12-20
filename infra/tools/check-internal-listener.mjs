// Check from the allowed side: run INSIDE the web container (make check-internal-listener), the only caller the
// internal listener of the proxy (proxy:8081) serves. Only GET /api/v1/auth/me exists there; a forged X-Forwarded-For
// counts for nothing; a missing or invalid X-Forwarded-Proto or -Host is a 400, not a 500.
import assert from "node:assert/strict";
import { test } from "node:test";

const base = "http://proxy:8081";
const good = { "x-forwarded-proto": "https", "x-forwarded-host": "localhost:8443", accept: "application/json" };
const call = (method, path, headers = good, body) => fetch(base + path, { method, headers, body, redirect: "manual" });

test("GET /api/v1/auth/me reaches the API (401 without a session)", async () => {
  const response = await call("GET", "/api/v1/auth/me");
  assert.equal(response.status, 401);
  assert.match(response.headers.get("content-type") ?? "", /problem\+json/);
});

test("a missing, empty or invalid forwarded proto or host is 400", async () => {
  for (const headers of [
    { "x-forwarded-host": "localhost:8443" },
    { "x-forwarded-proto": "", "x-forwarded-host": "localhost:8443" },
    { "x-forwarded-proto": "javascript", "x-forwarded-host": "localhost:8443" },
    { "x-forwarded-proto": "https" },
    { "x-forwarded-proto": "https", "x-forwarded-host": "" },
  ]) {
    assert.equal((await call("GET", "/api/v1/auth/me", headers)).status, 400, JSON.stringify(headers));
  }
});

test("any other method on /auth/me is 403", async () => {
  for (const method of ["POST", "PATCH", "PUT", "DELETE"]) {
    const body = method === "DELETE" ? undefined : "{}";
    assert.equal((await call(method, "/api/v1/auth/me", { ...good, "content-type": "application/json" }, body)).status, 403, method);
  }
});

test("every other route is 404, and ten logins with forged addresses are never served", async () => {
  for (const path of ["/", "/api/v1/auth/login", "/api/v1/auth/me/password", "/sanctum/csrf-cookie", "/api/health/ready", "/_storage/x/y", "/_proxy/health"]) {
    assert.equal((await call("GET", path)).status, 404, `GET ${path}`);
  }
  for (let i = 1; i <= 10; i += 1) {
    const response = await call(
      "POST",
      "/api/v1/auth/login",
      { ...good, "x-forwarded-for": `198.51.100.${i}`, "content-type": "application/json" },
      JSON.stringify({ email: "bypass.probe@example.test", password: "whatever password 12" }),
    );
    assert.equal(response.status, 404, `login attempt ${i}`);
  }
});
