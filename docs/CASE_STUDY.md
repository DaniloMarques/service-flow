# ServiceFlow: case study

ServiceFlow is a multi-tenant SaaS for field service work orders: a company registers customers and technicians, opens work orders, and follows each one from request to closing. It is a portfolio MVP: it runs locally with Docker, is not deployed and has never had real users. Screenshots are in the [README](../README.md#screenshots).

## The problem

A small maintenance company (air conditioning, electrical, plumbing) usually runs its day on chat messages and spreadsheets. The office does not know which visits are late, the technician does not have the address and the history at hand, and nobody can tell afterwards who changed what.

The product has two audiences with different needs:

- **The office** (owner, administrator, dispatcher) works on a desktop: dashboard, list, board, assignment, scheduling.
- **The technician** works on a phone, on site: only their own orders, one main action at a time, comments, photos and materials.

## Scope

It is an MVP on purpose. Conflict detection in scheduling, SLA, customer portal, quotes, billing and everything about running in production were left out.

## Architecture

- **Modular monolith** in Laravel, with a separate Next.js web app behind one Nginx origin.
- **PostgreSQL** as the source of truth, **Valkey** for sessions, cache, queues and rate limits, **S3 compatible storage** for files.
- **Contract first:** the OpenAPI 3.1 document is checked against the routes and the examples, and the TypeScript types of the web app are generated from it.

The reasons behind each choice are written down as [architecture decision records](architecture/adr/README.md).

## Four decisions worth explaining

### 1. Tenant isolation in two layers

All companies share one database. Every tenant table has `company_id`, foreign keys are composite (`company_id`, `id`), and the application scopes every query. On top of that, PostgreSQL row level security is **forced**, and the application connects with a role that cannot bypass it. A query that forgets the scope returns nothing instead of another company's data.

The cost is real: flows that start without a company (sign in, accepting an invitation) need their own narrow path.

### 2. The workflow is one table, enforced three times

The order lifecycle has 8 statuses and 18 allowed transitions, declared in a single place in the code. Actions, policies, the `allowed_actions` sent to the web app and the tests all read from it. The database is the last barrier: a constraint trigger refuses a status change that does not write its history row in the same transaction.

The web app never decides what is allowed. It shows the buttons the API lists.

### 3. Concurrency is part of the feature

Two people act on the same order all the time. Transitions send the status the person saw (`expected_status`) and lock the row, order numbers come from a counter instead of `MAX() + 1`, and creating an order requires an idempotency key. These are tested with real parallel processes, not mocks.

### 4. Files never go through the application, and are never public

The browser uploads straight to storage with a short signed URL. A queued job checks size, type and magic bytes before the file becomes available. Downloads go through the API, which authorizes and then hands delivery to Nginx (`X-Accel-Redirect`).

## Bugs worth telling

Some problems passed the first test suite and only showed up when trying to break the application on purpose:

| Problem | What happened | Fix |
|---|---|---|
| Forged session header | A request with a prefetch header skipped the Next.js guard, and the page rendered an invented identity (the API still refused the data) | The header is now signed, and an unsigned one is ignored |
| Masked tax ID recovered | A role that only sees `***.456.789-**` could find the full number through the exact search, in 126 requests | A separate, low rate limit for that search |
| Personal data in logs | A database error wrote the SQL with its values, including phone numbers, to the log | Database errors are logged without values |
| Deadlocks | Two screens locked the same two rows in opposite order: 9 errors in 36 parallel requests | One lock order everywhere |
| Write after losing access | A technician could still write to an order reassigned a moment earlier: visibility was checked before the transaction only | Visibility is checked again with the row locked |

## Testing

- About 1,400 API tests (Pest), including concurrency with real processes and a test that fails if any registered route has no authorization classification.
- About 750 web tests (Vitest and Testing Library).
- End to end flows in a real Chromium, through the real Nginx, over HTTP and HTTPS.
- GitHub Actions runs linting, static analysis, the contract checks, the tests and the essential flows.

One lesson from CI: tests with fixed dates passed for weeks and then failed on their own when the date went by. The web suite now runs with a fixed clock.

## Limitations

- Not deployed: no production hardening, monitoring, backup or load testing.
- Scheduling does not detect conflicts.
- Accessibility was checked with automated tools and keyboard tests in Chromium. There were no tests with screen readers, Firefox or Safari.
- The interface is in Brazilian Portuguese only.
