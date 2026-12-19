// `make verify-auth-browser`: drives a REAL headless Chromium (Alpine package, installed at run time inside a
// throwaway node:24-alpine container) through the Chrome DevTools Protocol. No npm dependencies: Node 24 has WebSocket.
// It signs in with fetch() from the page, as the SPA does, and reads the cookie jar of the browser itself, so the
// __Host- prefix is judged by a browser and not by curl (curl does not enforce cookie prefixes). Fictitious seed user only.
import { spawn } from 'node:child_process';

const targets = JSON.parse(process.env.TARGETS); // { http: 'http://localhost:8088', https: 'https://localhost:8443' }
const email = process.env.EMAIL;
const password = process.env.PASSWORD;

const chromium = spawn('chromium', [
  '--headless=new', '--no-sandbox', '--disable-gpu', '--ignore-certificate-errors', '--remote-debugging-port=9222',
  '--user-data-dir=/tmp/profile', 'about:blank',
], { stdio: 'ignore' });

async function waitForBrowser() {
  for (let i = 0; i < 60; i++) {
    try { const r = await fetch('http://127.0.0.1:9222/json/version'); if (r.ok) return await r.json(); } catch {}
    await new Promise((r) => setTimeout(r, 500));
  }
  throw new Error('Chromium did not start');
}

class Cdp {
  constructor(url) { this.ws = new WebSocket(url); this.id = 0; this.pending = new Map(); this.ready = new Promise((res) => this.ws.addEventListener('open', res)); this.ws.addEventListener('message', (e) => { const m = JSON.parse(e.data); if (m.id && this.pending.has(m.id)) { this.pending.get(m.id)(m); this.pending.delete(m.id); } }); }
  async send(method, params = {}, sessionId) { await this.ready; const id = ++this.id; const p = new Promise((res) => this.pending.set(id, res)); this.ws.send(JSON.stringify({ id, method, params, sessionId })); const r = await p; if (r.error) throw new Error(method + ': ' + JSON.stringify(r.error)); return r.result; }
}

const version = await waitForBrowser();
const browser = new Cdp(version.webSocketDebuggerUrl);
const report = {};

for (const [scheme, base] of Object.entries(targets)) {
  const { browserContextId } = await browser.send('Target.createBrowserContext');
  const { targetId } = await browser.send('Target.createTarget', { url: base + '/', browserContextId });
  const { sessionId } = await browser.send('Target.attachToTarget', { targetId, flatten: true });
  const page = (method, params) => browser.send(method, params, sessionId);
  await page('Page.enable');
  await page('Network.enable');
  await new Promise((r) => setTimeout(r, 1500));

  const evaluate = async (expression) => { const r = await page('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true }); if (r.exceptionDetails) throw new Error(JSON.stringify(r.exceptionDetails)); return r.result.value; };

  const flow = await evaluate(`(async () => {
    const out = {};
    const csrf = await fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' });
    out.csrfStatus = csrf.status;
    const token = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');
    out.xsrfReadableByJs = token.length > 0;
    out.sessionCookieVisibleToJs = /serviceflow_session/.test(document.cookie);
    const login = await fetch('/api/v1/auth/login', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': token }, body: JSON.stringify({ email: ${JSON.stringify(email)}, password: ${JSON.stringify(password)} }) });
    out.loginStatus = login.status;
    const me = await fetch('/api/v1/auth/me', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
    out.meStatus = me.status;
    out.meEmail = me.ok ? (await me.json()).data.user.email : null;
    // The prefix rules, applied by the browser itself
    document.cookie = '__Host-probe=1; path=/';
    out.hostProbeWithoutSecureStored = /__Host-probe/.test(document.cookie);
    document.cookie = '__Host-probe2=1; path=/; secure';
    out.hostProbeWithSecureStored = /__Host-probe2/.test(document.cookie);
    return out;
  })()`);

  const { cookies } = await page('Network.getCookies', { urls: [base + '/'] });
  flow.cookiesInTheBrowserJar = cookies.filter((c) => /serviceflow|XSRF|__Host-probe/.test(c.name)).map((c) => ({ name: c.name, secure: c.secure, httpOnly: c.httpOnly, sameSite: c.sameSite, path: c.path, domain: c.domain, hostOnly: !c.domain.startsWith('.') }));
  report[scheme] = flow;
  await browser.send('Target.closeTarget', { targetId });
}

console.log(JSON.stringify(report, null, 2));
chromium.kill();
process.exit(0);
