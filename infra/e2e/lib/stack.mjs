// Helpers shared by the SSR guard checks (HTTP level) and the browser flows. Everything talks to the RUNNING stack through
// the real proxy (http://localhost:8088, https://localhost:8443) from a throwaway container on the host network.
// Only fictitious seed users (make seed): companies A and B, one user per role.
import { createDecipheriv } from "node:crypto";
import net from "node:net";

export const env = {
  http: process.env.STACK_HTTP_URL ?? "http://localhost:8088",
  https: process.env.STACK_HTTPS_URL ?? "https://localhost:8443",
  password: process.env.SEED_USER_PASSWORD ?? "",
  appKey: process.env.APP_KEY ?? "",
  valkeyPort: Number(process.env.VALKEY_PORT ?? 6391),
  sessionDb: Number(process.env.REDIS_SESSION_DB ?? 2),
  limiterDb: Number(process.env.REDIS_LIMITER_DB ?? 4),
  mailpit: process.env.MAILPIT_URL ?? "http://localhost:8026",
};

export const schemes = [
  ["http", env.http],
  ["https", env.https],
];

/** Minimal Valkey client (RESP2): enough for KEYS, DEL, PTTL and the limiter reset. */
export async function valkey(db, ...command) {
  return new Promise((resolve, reject) => {
    const socket = net.connect(env.valkeyPort, "127.0.0.1");
    const send = (...parts) =>
      socket.write(`*${parts.length}\r\n${parts.map((p) => `$${Buffer.byteLength(String(p))}\r\n${p}\r\n`).join("")}`);
    let buffer = Buffer.alloc(0);
    let step = 0;
    socket.on("error", reject);
    socket.on("connect", () => send("SELECT", db));
    socket.on("data", (chunk) => {
      buffer = Buffer.concat([buffer, chunk]);
      if (step === 0) {
        if (!buffer.includes("\r\n")) return;
        buffer = Buffer.alloc(0);
        step = 1;
        send(...command);
        return;
      }
      const parsed = parseReply(buffer);
      if (parsed === null) return;
      socket.end();
      resolve(parsed.value);
    });
  });
}

function parseReply(buf, offset = 0) {
  const lineEnd = buf.indexOf("\r\n", offset);
  if (lineEnd === -1) return null;
  const type = String.fromCharCode(buf[offset]);
  const line = buf.toString("utf8", offset + 1, lineEnd);
  const next = lineEnd + 2;
  if (type === "+" || type === "-") return { value: line, end: next };
  if (type === ":") return { value: Number(line), end: next };
  if (type === "$") {
    const length = Number(line);
    if (length === -1) return { value: null, end: next };
    if (buf.length < next + length + 2) return null;
    return { value: buf.toString("utf8", next, next + length), end: next + length + 2 };
  }
  if (type === "*") {
    const count = Number(line);
    const items = [];
    let cursor = next;
    for (let i = 0; i < count; i += 1) {
      const item = parseReply(buf, cursor);
      if (item === null) return null;
      items.push(item.value);
      cursor = item.end;
    }
    return { value: items, end: cursor };
  }
  throw new Error(`Unexpected RESP type ${type}`);
}

/** Cookie jar of one visitor (the browser's part, done by hand so that each Set-Cookie can be inspected). */
export class Visitor {
  constructor(base) {
    this.base = base;
    this.cookies = new Map();
  }

  get cookieHeader() {
    return [...this.cookies].map(([name, value]) => `${name}=${value}`).join("; ");
  }

  cookie(name) {
    return this.cookies.get(name) ?? null;
  }

  async fetch(path, { method = "GET", headers = {}, body, withCookies = true } = {}) {
    const response = await fetch(new URL(path, this.base), {
      method,
      redirect: "manual",
      headers: { ...(withCookies && this.cookies.size ? { cookie: this.cookieHeader } : {}), ...headers },
      body,
    });
    for (const line of response.headers.getSetCookie()) {
      const [pair, ...attributes] = line.split(";");
      const [name, ...rest] = pair.split("=");
      const value = rest.join("=");
      const expired = attributes.some((a) => /^\s*max-age=0\s*$/i.test(a)) || value === "deleted";
      if (expired) this.cookies.delete(name.trim());
      else this.cookies.set(name.trim(), value);
    }
    return response;
  }

  xsrf() {
    const raw = this.cookie("XSRF-TOKEN");
    return raw ? decodeURIComponent(raw) : "";
  }

  async csrf() {
    const response = await this.fetch("/sanctum/csrf-cookie", { headers: { accept: "application/json" } });
    if (response.status !== 204) throw new Error(`csrf-cookie answered ${response.status}`);
  }

  async api(method, path, json, extraHeaders = {}) {
    const headers = { accept: "application/json", ...extraHeaders };
    if (json !== undefined) headers["content-type"] = "application/json";
    if (method !== "GET") headers["x-xsrf-token"] = this.xsrf();
    return this.fetch(`/api/v1${path}`, { method, headers, body: json === undefined ? undefined : JSON.stringify(json) });
  }

  async login(email, password = env.password, remember = false) {
    await this.csrf();
    const response = await this.api("POST", "/auth/login", { email, password, remember });
    if (response.status !== 200) throw new Error(`login ${email} answered ${response.status}: ${await response.text()}`);
    await this.csrf();
    return (await response.json()).data;
  }

  async logout() {
    await this.api("POST", "/auth/logout");
  }

  sessionCookieName() {
    for (const name of ["__Host-serviceflow_session", "serviceflow_session"]) if (this.cookies.has(name)) return name;
    return null;
  }

  /** The id of the server side session behind the cookie (the cookie is encrypted with APP_KEY, Laravel format). */
  sessionId() {
    return sessionIdFromCookie(this.cookie(this.sessionCookieName()));
  }

  async sessionKeys() {
    return valkey(env.sessionDb, "KEYS", `*${this.sessionId()}`);
  }

  /** Removes the session from Valkey: what the server does when the 2 h of inactivity pass. */
  async expireSession() {
    const keys = await this.sessionKeys();
    if (keys.length === 0) throw new Error("session not found in Valkey");
    for (const key of keys) await valkey(env.sessionDb, "DEL", key);
  }

  /** Remaining life of the session in Valkey, in milliseconds */
  async sessionTtlMs() {
    const [key] = await this.sessionKeys();
    return valkey(env.sessionDb, "PTTL", key);
  }
}

export function sessionIdFromCookie(rawValue) {
  const payload = JSON.parse(Buffer.from(decodeURIComponent(rawValue), "base64").toString("utf8"));
  const key = Buffer.from(env.appKey.replace(/^base64:/, ""), "base64");
  const decipher = createDecipheriv("aes-256-cbc", key, Buffer.from(payload.iv, "base64"));
  const plain = Buffer.concat([decipher.update(Buffer.from(payload.value, "base64")), decipher.final()]).toString("utf8");
  return plain.slice(plain.indexOf("|") + 1);
}

export const users = {
  ownerA: "owner.a@example.test",
  adminA: "administrator.a@example.test",
  dispatcherA: "dispatcher.a@example.test",
  technicianA: "technician.a@example.test",
  ownerB: "owner.b@example.test",
  adminB: "administrator.b@example.test",
  technicianB: "technician.b@example.test",
};

/** The login limiter (5 per minute per e-mail and IP, 20 per IP) would stop a long run: empty only its logical database. */
export async function resetLimiter() {
  await valkey(env.limiterDb, "FLUSHDB");
}

export const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * The e-mail that Mailpit (the local SMTP of the stack) received for an address, waiting for the worker to send it.
 * Returns the plain text of the newest one: the invitation link is in it.
 */
export async function mailTo(address, { timeoutMs = 30_000 } = {}) {
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    const search = await fetch(`${env.mailpit}/api/v1/search?query=${encodeURIComponent(`to:${address}`)}`);
    const { messages = [] } = await search.json();
    if (messages.length > 0) {
      const message = await (await fetch(`${env.mailpit}/api/v1/message/${messages[0].ID}`)).json();
      return { subject: message.Subject, text: message.Text, to: message.To.map((a) => a.Address) };
    }
    await sleep(500);
  }
  throw new Error(`no e-mail to ${address} arrived in Mailpit within ${timeoutMs} ms`);
}
