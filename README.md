# ServiceFlow

Multi-tenant SaaS for field service work orders: a company registers its customers, assigns technicians and follows each work order from request to closing.

This is a portfolio MVP. It runs locally with Docker; it is not deployed and is not meant for production use.

## What it does

- **Work orders:** list, board and detail, with a status workflow (assign, start, pause, complete, close, cancel), rescheduling, reassignment and a timeline of who changed what.
- **In the field:** the technician sees only their own orders, on a mobile layout, and adds comments, photos or PDFs and materials.
- **Registers:** customers with addresses and equipment, service catalog, technicians, users, roles and e-mail invitations.
- **Dashboard:** open, in progress, completed and overdue orders, scoped to the company and to the role of the user.

## Engineering highlights

- **Tenant isolation in two layers:** application scoping plus forced PostgreSQL row level security, with separate database roles for the owner, the application and maintenance.
- **Authorization on the server:** permissions per role and per record; a test walks every registered API route and fails if a route has no classification.
- **Files:** direct upload with a signed URL, content verification by magic bytes, delivery only after an authorization check (Nginx `X-Accel-Redirect`).
- **Contract first:** an OpenAPI 3.1 document, checked against the routes, the examples and the TypeScript types of the web app.
- **Tests:** more than 1,300 API tests (including concurrency with real processes), more than 700 web tests and end to end flows in a real Chromium.

## Stack

- **API:** Laravel 13 on PHP 8.5 (Sanctum SPA sessions, Pest, Pint, Larastan), modular monolith.
- **Web:** Next.js 16 on Node 24 LTS, React 19, Tailwind 4, TypeScript.
- **Data:** PostgreSQL 18, Valkey 8 (session, cache, queues, rate limits), S3 compatible storage (SeaweedFS locally).
- **Edge:** one Nginx origin for web and API.

Versions: [ADR-0018](docs/architecture/adr/adr-0018-versoes-fixadas-fase-3.md).

## Run it

Requires Docker with Compose v2, `make` and `git`. No PHP or Node on the host.

```sh
cp .env.example .env   # fake development values only
# If `id -u` is not 1000, set APP_UID and APP_GID in .env to `id -u` and `id -g`
make up                # installs dependencies, builds, starts and migrates
make seed              # two fictitious companies and their users
make seed-demo         # customers, technicians and work orders, so the screens are not empty
```

Open <http://localhost:8088>. The password of every seeded user is `SEED_USER_PASSWORD` in `.env`.

| Role | Company A | Company B |
|---|---|---|
| Owner | `owner.a@example.test` | `owner.b@example.test` |
| Administrator | `administrator.a@example.test` | `administrator.b@example.test` |
| Dispatcher | `dispatcher.a@example.test` | `dispatcher.b@example.test` |
| Technician | `technician.a@example.test` | `technician.b@example.test` |

E-mails (invitations, password reset) are captured by Mailpit at <http://localhost:8026>. Optional HTTPS on <https://localhost:8443>: `make certs && make up`.

`make seed-demo-reset` removes only the demonstration data.

## Test

```sh
make lint          # Pint, Larastan, ESLint, Prettier, tsc, design tokens and API types in sync
make test          # Pest (API) and Vitest (web)
make ci            # the same sequence as the GitHub Actions workflow, inside containers
make verify-all    # every end to end proof (storage, delivery, cookies, queues, real Chromium)
```

`make help` lists every command.

## Out of scope

Scheduling with conflict detection, teams, SLA, customer portal, quotes, notifications of status changes, reports, billing and subscriptions, and everything related to running in production (deployment, monitoring, backup, load testing). None of them is implemented.

## Documentation

In Portuguese: [development guide](docs/development.md), [business rules](docs/product/business-rules.md), [architecture](docs/architecture/) and [API contract](docs/architecture/api/openapi/openapi.yaml).
