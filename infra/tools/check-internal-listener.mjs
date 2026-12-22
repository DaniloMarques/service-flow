// Check from the allowed side: run INSIDE the web container (make check-internal-listener), the only caller the
// internal listener of the proxy (proxy:8081) serves. Only GET /api/v1/auth/me exists there; a forged X-Forwarded-For
// counts for nothing; a missing or invalid X-Forwarded-Proto or -Host is a 400, not a 500.
import assert from "node:assert/strict";
import { request } from "node:http";
import { test } from "node:test";

const base = "http://proxy:8081";
const good = { "x-forwarded-proto": "https", "x-forwarded-host": "localhost:8443", accept: "application/json" };
const call = (method, path, headers = good, body) => fetch(base + path, { method, headers, body, redirect: "manual" });

// The path exactly as written: fetch() would normalize dot segments before sending, and the point is what nginx does with them.
const raw = (path, headers = good) =>
  new Promise((resolve, reject) => {
    const req = request({ host: "proxy", port: 8081, method: "GET", path, headers }, (res) => {
      let body = "";
      res.on("data", (chunk) => (body += chunk));
      res.on("end", () => resolve({ status: res.statusCode, type: res.headers["content-type"] ?? "", body }));
    });
    req.on("error", reject);
    req.end();
  });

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

// nginx matches `location = /api/v1/auth/me` on the normalized path but used to hand PHP the raw URI of the client.
// Now PHP is told the matched route itself, so every spelling that nginx accepts is the same route as the plain one (a 401
// problem here, no session), and none can steer the framework to another path.
test("a path nginx normalizes to /auth/me reaches that route and nothing else", async () => {
  for (const path of [
    "//api/v1/auth/me",
    "/api/v1/auth//me",
    "/api/v1/auth/./me",
    "/api/v1/auth/x/../me",
    "/api/v1/auth/login/../me",
    "/api/v1/auth/%2e%2e/auth/me",
    "/api/v1/auth/me?next=/api/v1/auth/login",
  ]) {
    const answer = await raw(path);
    if (answer.status === 404 && !/problem\+json/.test(answer.type)) {
      // nginx itself refused to match it (an HTML 404): the same safe result as an unknown path
      continue;
    }
    assert.equal(answer.status, 401, `GET ${path}`);
    assert.match(answer.type, /problem\+json/, path);
    const problem = JSON.parse(answer.body);
    assert.match(problem.code, /^(unauthenticated|session_expired|session_revoked)$/, `${path} must be the auth/me route`);
    assert.equal(problem.instance, "/api/v1/auth/me", `${path} must be seen by the API as /api/v1/auth/me`);
  }
  assert.equal((await raw("/api/v1/auth/me")).status, 401);
});
