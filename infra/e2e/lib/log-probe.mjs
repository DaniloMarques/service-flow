// The requests of check-log-redaction that need a SESSION: the pages and the API reached by a signed in person carry
// search terms, and the development server of Next and the proxy must write none of them. Without a session the guard
// redirects before the page is served, so the unauthenticated probe of the Makefile never saw these lines.
// Usage: node log-probe.mjs <marker>. Only the fictitious seed user of company A. Prints how many requests answered.
import { Visitor, env, users } from "./stack.mjs";

const mark = process.argv[2];
if (!mark) throw new Error("usage: log-probe.mjs <marker>");

const visitor = new Visitor(env.http);
await visitor.login(users.ownerA);

const pages = [
  `/customers?search=${mark}-page-search`,
  `/customers?search=${mark}-page-search&type=company&sort=-created_at`,
  `/services?search=${mark}-services`,
  `/technicians?search=${mark}-technicians`,
  `/users?search=${mark}-users`,
  `/customers?document=${mark}-doc&q=${mark}-q`,
];
const api = [
  `/api/v1/customers?search=${mark}-api-search`,
  `/api/v1/services?search=${mark}-api-services`,
  `/api/v1/users?search=${mark}-api-users`,
];

let answered = 0;
for (const path of [...pages, ...api]) {
  const response = await visitor.fetch(path, {
    headers: { accept: path.startsWith("/api") ? "application/json" : "text/html" },
  });
  await response.arrayBuffer();
  answered += 1;
  if (response.status >= 500) throw new Error(`${path.split("?")[0]} answered ${response.status}`);
}
await visitor.logout();
console.log(`log probe with a session: ${answered} requests`);
