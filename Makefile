# ServiceFlow development commands. Everything runs in containers (docker compose).
# Extra arguments: make artisan ARGS="route:list", make npm ARGS="install zod".

COMPOSE   ?= docker compose
RUN_API   = $(COMPOSE) run --rm -T api
# Same container as RUN_API plus the credentials of sf_owner and sf_maintenance and the seed password: the one
# explicit path for migrations, the seed and the tests that connect as those roles. The running api never has them.
RUN_TOOLS = $(COMPOSE) run --rm -T api-tools
RUN_WEB   = $(COMPOSE) run --rm -T web
ARGS     ?=

.DEFAULT_GOAL := help
.PHONY: help up down ps logs api-shell web-shell composer artisan npm install test test-api test-web lint lint-api lint-web fmt migrate seed seed-demo seed-demo-reset fresh db-roles certs storage-prepare verify-storage verify-delivery check-frontend-secrets verify-auth verify-auth-browser verify-ssr-guard test-e2e test-e2e-dashboard e2e-fixtures e2e-cleanup test-e2e-essential check-log-redaction tokens api-types check-api-secrets check-internal-listener verify-queues queue-failed queue-retry queue-restart schedule-list heartbeat check-docs check-openapi build-web redoc-vendor ci ci-stack verify-all

help: ## List the available commands
	@grep -E '^[a-z0-9-]+:.*## ' $(MAKEFILE_LIST) | awk -F':.*## ' '{printf "  %-14s %s\n", $$1, $$2}'

.env:
	cp .env.example .env

# .env is order-only: a freshly copied .env (CI) must not make a restored vendor or node_modules look outdated
apps/api/vendor/autoload.php: | .env
	$(RUN_API) composer install --no-interaction

apps/web/node_modules/.bin/next: | .env
	$(RUN_WEB) npm ci

install: apps/api/vendor/autoload.php apps/web/node_modules/.bin/next ## Install PHP and Node dependencies (only when missing)

CERT_DIR = infra/nginx/certs

# Self signed certificate for https://localhost:8443 (development only), made with the openssl of the API image.
# Optional: without it the proxy serves HTTP only. The generated files are ignored by git.
$(CERT_DIR)/localhost.crt:
	docker run --rm --user "$$(id -u):$$(id -g)" --entrypoint openssl -v "$(CURDIR)/$(CERT_DIR):/certs" serviceflow-api:dev \
		req -x509 -newkey rsa:2048 -nodes -sha256 -days 825 -keyout /certs/localhost.key -out /certs/localhost.crt \
		-subj "/CN=localhost" -addext "subjectAltName=DNS:localhost,DNS:proxy,IP:127.0.0.1"
	chmod 600 $(CERT_DIR)/localhost.key
	cp infra/nginx/https.conf.template infra/nginx/https/https.conf

certs: $(CERT_DIR)/localhost.crt ## Create the self signed certificate and enable HTTPS on port 8443 (run make up afterwards)
	@echo "HTTPS enabled: run 'make up' (or 'docker compose restart proxy') to load it. Browser: https://localhost:$$(grep -E '^PROXY_HTTPS_PORT=' .env | cut -d= -f2)"

up: .env install ## Build and start the whole stack, waiting for healthy services
	$(COMPOSE) up -d --build --wait --wait-timeout 240
	$(MAKE) migrate
	$(MAKE) storage-prepare
	@# nginx resolves the upstream IPs at start: restart it so a recreated api container is found again
	$(COMPOSE) restart proxy
	@echo "ServiceFlow: http://localhost:$$(grep -E '^PROXY_HTTP_PORT=' .env | cut -d= -f2)"

down: ## Stop the containers (data volumes are kept)
	$(COMPOSE) down

ps: ## Show the service status
	$(COMPOSE) ps

logs: ## Follow the logs (make logs ARGS="api")
	$(COMPOSE) logs -f --tail=100 $(ARGS)

api-shell: ## Shell inside the API container
	$(COMPOSE) exec api sh

web-shell: ## Shell inside the web container
	$(COMPOSE) exec web sh

composer: ## Run composer (make composer ARGS="require vendor/pkg")
	$(COMPOSE) run --rm api composer $(ARGS)

artisan: ## Run artisan (make artisan ARGS="route:list")
	$(COMPOSE) run --rm api php artisan $(ARGS)

npm: ## Run npm in apps/web (make npm ARGS="install zod")
	$(COMPOSE) run --rm web npm $(ARGS)

test: test-api test-web ## Run backend and frontend tests

# The stack tests (apps/api/tests/Stack) talk to the running containers over real HTTP and use the development Valkey.
# They run in a throwaway container on the host network, so localhost:8088 and localhost:8443 are the real ports.
define RUN_STACK_TESTS
	docker run --rm --network host --user "$$(id -u):$$(id -g)" --env-file .env \
		-e STACK_CA_FILE=/certs/localhost.crt -v "$(CURDIR)/$(CERT_DIR):/certs:ro" \
		-e STACK_HTTP_URL=http://localhost:$$(grep -E '^PROXY_HTTP_PORT=' .env | cut -d= -f2) \
		-e STACK_HTTPS_URL=https://localhost:$$(grep -E '^PROXY_HTTPS_PORT=' .env | cut -d= -f2) \
		-e STACK_INTERNAL_URL=http://172.30.123.2:8081 \
		-e DB_HOST=127.0.0.1 -e DB_PORT=$$(grep -E '^POSTGRES_PORT=' .env | cut -d= -f2) \
		-e REDIS_HOST=127.0.0.1 -e REDIS_PORT=$$(grep -E '^VALKEY_PORT=' .env | cut -d= -f2) \
		-e AWS_ENDPOINT=http://localhost:$$(grep -E '^STORAGE_S3_PORT=' .env | cut -d= -f2) \
		-e STORAGE_PUBLIC_ENDPOINT=http://localhost:$$(grep -E '^STORAGE_S3_PORT=' .env | cut -d= -f2) \
		-v "$(CURDIR)/apps/api:/var/www/html" -w /var/www/html serviceflow-api:dev \
		vendor/bin/pest -c phpunit.stack.xml --group=$(1)
endef

verify-auth: ## Proof against the real proxy: http://localhost:8088 and https://localhost:8443 (needs make up and make certs)
	@test -f $(CERT_DIR)/localhost.crt || { echo "Run 'make certs' and 'make up' first (HTTPS is part of the proof)."; exit 1; }
	$(MAKE) seed
	$(call RUN_STACK_TESTS,auth)
	$(MAKE) check-internal-listener

verify-auth-browser: ## Cookies and CSRF with a real headless Chromium (pulls the Alpine chromium package into a throwaway container)
	@test -f $(CERT_DIR)/localhost.crt || { echo "Run 'make certs' and 'make up' first."; exit 1; }
	$(MAKE) seed
	docker run --rm --network host -v "$(CURDIR)/infra/tools:/work:ro" \
		-e TARGETS='{"http":"http://localhost:'$$(grep -E '^PROXY_HTTP_PORT=' .env | cut -d= -f2)'","https":"https://localhost:'$$(grep -E '^PROXY_HTTPS_PORT=' .env | cut -d= -f2)'"}' \
		-e EMAIL=owner.a@example.test -e PASSWORD="$$(grep -E '^SEED_USER_PASSWORD=' .env | cut -d= -f2)" \
		node:24-alpine sh -c 'apk add --no-cache chromium >/dev/null 2>&1 && node /work/browser-cookie-check.mjs'

# The proof route of the delivery is switched on only while the proof runs (FILES_POC_ROUTES, off by default).
# The api container is recreated with it, and recreated again without it, whatever the result of the tests.
verify-delivery: ## Proof: X-Accel-Redirect delivery through the real proxy (turns the proof route on for the run; needs make up and make certs)
	@test -f $(CERT_DIR)/localhost.crt || { echo "Run 'make certs' and 'make up' first (HTTPS is part of the proof)."; exit 1; }
	$(MAKE) seed
	$(RUN_TOOLS) vendor/bin/pest tests/Feature/Files/AttachmentDeliveryTest.php
	FILES_POC_ROUTES=true $(COMPOSE) up -d --no-deps --force-recreate --wait api
	$(COMPOSE) restart proxy
	@rc=0; $(call RUN_STACK_TESTS,delivery) || rc=$$?; \
	FILES_POC_ROUTES=false $(COMPOSE) up -d --no-deps --force-recreate --wait api; $(COMPOSE) restart proxy; \
	echo "proof route switched off again"; exit $$rc

verify-storage: ## Proof: signed PUT, real engine, worker, public host, CORS (in the Compose network and from the host port)
	$(COMPOSE) up -d --wait storage
	$(MAKE) storage-prepare
	$(RUN_TOOLS) vendor/bin/pest tests/Feature/Files
	$(call RUN_STACK_TESTS,storage)
	$(MAKE) check-frontend-secrets check-api-secrets

check-frontend-secrets: ## The web container receives no storage or database secret and the web sources name none
	@envdump=$$($(COMPOSE) exec -T web env) || { echo "The web service is not running: nothing was checked (run make up)"; exit 1; }; \
	leaks=$$(echo "$$envdump" | grep -E '^(AWS_|STORAGE_|APP_KEY|DB_|POSTGRES_|SF_|REDIS_PASSWORD|SEED_)' | sed 's/=.*/=.../' || true); \
	if [ -n "$$leaks" ]; then echo "The web container has secrets:"; echo "$$leaks"; exit 1; fi; \
	hits=$$(grep -rEl "AWS_SECRET|AWS_ACCESS|STORAGE_PUBLIC|X-Amz-|s3://" apps/web --include=*.ts --include=*.tsx --include=*.mjs --include=*.mts --exclude=schema.d.ts --exclude-dir=node_modules --exclude-dir=.next || true); \
	if [ -n "$$hits" ]; then echo "Web sources that name storage secrets:"; echo "$$hits"; exit 1; fi; \
	echo "web container environment and web sources: no storage or database secret"

check-api-secrets: ## The running api, queue and scheduler hold no superuser, sf_owner, sf_maintenance or seed credential
	@for service in api queue scheduler; do \
		envdump=$$($(COMPOSE) exec -T $$service env) || { echo "The $$service service is not running: nothing was checked (run make up)"; exit 1; }; \
		leaks=$$(echo "$$envdump" | grep -E '^(POSTGRES_|SF_|DB_OWNER|DB_MAINTENANCE|SEED_)' | sed 's/=.*/=.../' || true); \
		if [ -n "$$leaks" ]; then echo "The $$service container has credentials it must not have:"; echo "$$leaks"; exit 1; fi; \
	done; \
	echo "api, queue and scheduler environments: no superuser, owner, maintenance or seed credential"

check-log-redaction: ## Requests with a fictitious token, e-mail, search, login return path and document leave none of them in the proxy or web logs, with and without a session
	@mark=logcheck$$(date +%s); \
	for path in "reset-password/$$mark-token?email=$$mark%40example.test" "invitations/$$mark-invite" "invite/$$mark-link" "api/v1/invitations/$$mark-api" "customers?search=$$mark-search" \
		"login?next=%2Fcustomers%3Fsearch%3D$$mark-next" "customers?document=$$mark-doc&q=$$mark-q" "login?next=%2Fwork-orders%3Fsearch%3D$$mark-next2"; do \
		$(COMPOSE) exec -T web wget -q -O /dev/null "http://proxy/$$path" 2>/dev/null || true; \
	done; \
	$(call RUN_E2E,node /e2e/lib/log-probe.mjs $$mark,--user "$$(id -u):$$(id -g)") || { echo "the probe with a session failed (it needs make up and make seed)"; exit 1; }; \
	sleep 2; logs=$$($(COMPOSE) logs --no-color --since 2m proxy web 2>&1); \
	leaks=$$(echo "$$logs" | grep -c "$$mark" || true); \
	shown=$$(echo "$$logs" | grep -cE 'reset-password/\[redacted\]\?email=\[redacted\]|invitations/\[redacted\]|invite/\[redacted\]|search=\[redacted\]|next=\[redacted\]|document=\[redacted\]' || true); \
	if [ "$$leaks" != "0" ] || [ "$$shown" -lt 12 ]; then echo "log redaction failed: $$leaks lines with the fictitious values, $$shown redacted lines (12 expected)"; echo "$$logs" | grep "$$mark" | head -5; exit 1; fi; \
	echo "proxy and web logs: 0 lines with the fictitious token, e-mail, search, return path or document, with and without a session; $$shown redacted lines in the proxy log"

check-internal-listener: ## The internal listener of the proxy (8081) from the web container: only GET /auth/me, 400 on bad forwarded headers
	$(COMPOSE) exec -T web node --input-type=module - < infra/tools/check-internal-listener.mjs

# Frontend proofs. Throwaway containers on the host network: localhost:8088 and localhost:8443 are the real ports.
# The seeded users (make seed) are the only accounts used; each test signs out and the password test restores it.
define RUN_E2E
	docker run --rm --network host $(2) -v "$(CURDIR)/infra/e2e:/e2e:ro" -v "$(CURDIR)/$(CERT_DIR):/certs:ro" \
		-e NODE_EXTRA_CA_CERTS=/certs/localhost.crt \
		-e STACK_HTTP_URL=http://localhost:$$(grep -E '^PROXY_HTTP_PORT=' .env | cut -d= -f2) \
		-e STACK_HTTPS_URL=https://localhost:$$(grep -E '^PROXY_HTTPS_PORT=' .env | cut -d= -f2) \
		-e SEED_USER_PASSWORD="$$(grep -E '^SEED_USER_PASSWORD=' .env | cut -d= -f2-)" \
		-e APP_KEY="$$(grep -E '^APP_KEY=' .env | cut -d= -f2-)" \
		-e VALKEY_PORT=$$(grep -E '^VALKEY_PORT=' .env | cut -d= -f2) \
		-e REDIS_SESSION_DB=$$(grep -E '^REDIS_SESSION_DB=' .env | cut -d= -f2) \
		-e REDIS_LIMITER_DB=$$(grep -E '^REDIS_LIMITER_DB=' .env | cut -d= -f2) \
		-e MAILPIT_URL=http://localhost:$$(grep -E '^MAILPIT_UI_PORT=' .env | cut -d= -f2) \
		node:24-alpine $(1)
endef

verify-ssr-guard: ## Proof: the SSR guard of the Next.js server through the real proxy, HTTP and HTTPS (needs make up, make certs and make seed)
	@test -f $(CERT_DIR)/localhost.crt || { echo "Run 'make certs' and 'make up' first (HTTPS is part of the proof)."; exit 1; }
	$(MAKE) seed
	$(call RUN_E2E,node --test --test-concurrency=1 /e2e/ssr-guard/ssr-guard.test.mjs,--user "$$(id -u):$$(id -g)")

# Real Chromium (Alpine package) driven by playwright-core, both installed inside the throwaway container: nothing stays
# on the host or in an image. Playwright's own browsers are not used (they are over 1 GB).
PLAYWRIGHT_VERSION ?= 1.66.1

# The essential subset of the pull request (ADR-0007 item 9): login with the `__Host-` cookie in a real Chromium over
# HTTPS and HTTP, logout, a protected page without a session, and the expired session screens. Same file, a name filter.
E2E_FILTER ?=
ESSENTIAL_E2E = login, shell|without a session redirects|expired session

test-e2e-essential: ## The essential end to end flows of the pull request (login, logout, expired session, __Host- in HTTPS): a subset of test-e2e
	$(MAKE) test-e2e E2E_FILTER='--test-name-pattern="$(ESSENTIAL_E2E)"'

test-e2e: ## End to end flows in a real Chromium: login, shell, logout, expired and revoked sessions, warning, keyboard, responsive, customers, catalog, work orders
	@test -f $(CERT_DIR)/localhost.crt || { echo "Run 'make certs' and 'make up' first (HTTPS is part of the proof)."; exit 1; }
	$(MAKE) seed
	$(MAKE) e2e-cleanup
	$(MAKE) e2e-fixtures
	@rc=0; $(call RUN_E2E,sh -c 'apk add --no-cache chromium font-inter >/dev/null 2>&1 && mkdir -p /tmp/pw && cd /tmp/pw && npm i --no-audit --no-fund playwright-core@$(PLAYWRIGHT_VERSION) >/dev/null 2>&1 && cp -r /e2e /tmp/pw/e2e && node --test --test-concurrency=1 $(E2E_FILTER) e2e/browser/flows.test.mjs',) || rc=$$?; \
	$(MAKE) e2e-cleanup; \
	$(if $(E2E_FILTER),,$(MAKE) test-e2e-dashboard || rc=$$?;) exit $$rc

# The panel (SCR-07) over the demonstration data: seeded before, undone after, whatever the result. A second part of test-e2e, so the flows above run on an empty company as they always did.
test-e2e-dashboard: ## End to end flows of the panel in a real Chromium over the demonstration data (runs make seed-demo before and make seed-demo-reset after)
	@test -f $(CERT_DIR)/localhost.crt || { echo "Run 'make certs' and 'make up' first (HTTPS is part of the proof)."; exit 1; }
	$(MAKE) seed
	$(MAKE) seed-demo
	@rc=0; $(call RUN_E2E,sh -c 'apk add --no-cache chromium font-inter >/dev/null 2>&1 && mkdir -p /tmp/pw && cd /tmp/pw && npm i --no-audit --no-fund playwright-core@$(PLAYWRIGHT_VERSION) >/dev/null 2>&1 && cp -r /e2e /tmp/pw/e2e && node --test --test-concurrency=1 e2e/browser/dashboard.test.mjs',) || rc=$$?; \
	$(MAKE) seed-demo-reset; exit $$rc

# The people the flows of the Technician need (a profile for technician.a and a second technician); the orders are made by the flows themselves, through the real workflow.
# Everything it writes is marked and removed by e2e-cleanup, which `make test-e2e` runs after the flows, whatever their result.
e2e-fixtures: ## Create the fictitious technician profiles that the work order flows assign orders to (removed by make e2e-cleanup)
	$(COMPOSE) exec -T postgres sh -c 'psql -v ON_ERROR_STOP=1 -q -U "$$POSTGRES_USER" -d "$$POSTGRES_DB"' < infra/tools/e2e-fixtures.sql

# The invitation, customer, catalog and work order flows create fictitious records (e2e.invite.*@example.test, "E2E Cliente", "E2E Categoria", "E2E Serviço", their orders) in company A. The development database must end clean:
# this removes the person, the link, the invitation, the e-mail outbox rows and the audit events of those invitations, the orders and the counter. It runs as the
# container superuser with the triggers off, because the audit rows are append only for every application role.
e2e-cleanup: ## Clean what the browser flows created: people, invitations, orders, their files in the bucket and the e-mails of e2e.invite.*@example.test
	@# The files of the attachments first (the prefixes come from the orders that are about to go), then the rows
	@prefixes="$$($(COMPOSE) exec -T postgres sh -c 'psql -At -v ON_ERROR_STOP=1 -U "$$POSTGRES_USER" -d "$$POSTGRES_DB"' < infra/tools/e2e-bucket-prefixes.sql)" && \
		$(COMPOSE) exec -T -e E2E_PREFIXES="$$prefixes" api php /dev/stdin < infra/tools/e2e-bucket-cleanup.php
	$(COMPOSE) exec -T postgres sh -c 'psql -v ON_ERROR_STOP=1 -q -U "$$POSTGRES_USER" -d "$$POSTGRES_DB"' < infra/tools/e2e-cleanup.sql
	@# Mailpit: only the invitations sent to e2e.invite.* (the search is by recipient and the removal by id)
	@docker run --rm --network host -e MAILPIT_URL=http://localhost:$$(grep -E '^MAILPIT_UI_PORT=' .env | cut -d= -f2) \
		-v "$(CURDIR)/infra/tools:/tools:ro" node:24-alpine node /tools/e2e-mailpit-cleanup.mjs

# The storage engine reuses the space of deleted objects only after a vacuum: a run that writes and deletes many objects can fill the 9 volumes of 1 GB
# of the local engine ("Not enough data nodes found"). This asks the engine to compact now; harmless when there is nothing to do.
storage-vacuum: ## Ask the local storage engine (SeaweedFS) to reclaim the space of deleted objects
	$(COMPOSE) exec -T storage wget -q -O - 'http://localhost:9333/vol/vacuum?garbageThreshold=0.0001' >/dev/null && echo "vacuum requested"

tokens: ## Regenerate apps/web/app/tokens.css from docs/design/tokens.json
	$(RUN_WEB) npm run tokens

api-types: ## Regenerate the typed API client schema from docs/architecture/api/openapi/openapi.yaml
	$(RUN_WEB) npm run api:types

verify-queues: ## Proof against the running worker, scheduler and Mailpit (takes about 2 minutes)
	@test -f $(CERT_DIR)/localhost.crt || { echo "Run 'make certs' and 'make up' first."; exit 1; }
	$(MAKE) seed
	$(COMPOSE) restart queue scheduler
	$(call RUN_STACK_TESTS,queues)

test-api: ## Pest (needs postgres and valkey, started on demand), with the owner and maintenance credentials of the test path
	$(RUN_TOOLS) vendor/bin/pest

test-web: ## Vitest
	$(RUN_WEB) npm test

lint: lint-api lint-web ## Pint, Larastan, ESLint, Prettier and tsc, all in check mode

lint-api:
	$(RUN_API) vendor/bin/pint --test
	$(RUN_API) vendor/bin/phpstan analyse --no-progress --memory-limit=512M

lint-web:
	$(RUN_WEB) npm run lint
	$(RUN_WEB) npm run format:check
	$(RUN_WEB) npm run typecheck
	$(RUN_WEB) npm run tokens:check
	$(RUN_WEB) npm run api:types:check

fmt: ## Format PHP (Pint) and the web app (Prettier)
	$(RUN_API) vendor/bin/pint
	$(RUN_WEB) npm run format

storage-prepare: ## Create the private bucket(s) if missing and apply the CORS rule (PUT from the app origin); idempotent
	$(RUN_API) php artisan storage:prepare

migrate: ## Run migrations as sf_owner (credentials injected into this one run only; the runtime role sf_app cannot do DDL)
	$(RUN_TOOLS) php artisan migrate --database=pgsql_owner --force

seed: ## Create the fictitious development data (companies A and B, local only)
	$(RUN_TOOLS) php artisan db:seed --force

seed-demo: ## Create realistic demonstration data (customers, services, technicians, about 30 orders per company) in the two seeded companies; local only, idempotent, by the real actions
	$(RUN_TOOLS) php artisan db:seed --class='Database\Seeders\DemoSeeder' --force

# What the demonstration seeder made is recognised by its markers (customers with an e-mail at demo.example.test, categories with sort_order 777, technicians with a phone 551190000nnnn)
# and removed as the container superuser with the append-only triggers off, as e2e-cleanup does: the audit events of those records are append only for every application role.
seed-demo-reset: ## Remove only what make seed-demo created, leaving the development seed (2 companies, 8 users) and nothing else
	$(COMPOSE) exec -T postgres sh -c 'psql -v ON_ERROR_STOP=1 -q -U "$$POSTGRES_USER" -d "$$POSTGRES_DB"' < infra/tools/seed-demo-reset.sql

db-roles: ## Re-apply the PostgreSQL roles script (idempotent) on an existing volume
	$(COMPOSE) exec -T postgres sh /docker-entrypoint-initdb.d/02-create-roles.sh

queue-failed: ## List failed jobs
	$(RUN_API) php artisan queue:failed

queue-retry: ## Retry all failed jobs (jobs are idempotent)
	$(RUN_API) php artisan queue:retry all

queue-restart: ## Ask the worker to restart after a code change (it exits and compose starts it again)
	$(RUN_API) php artisan queue:restart
	$(COMPOSE) restart queue scheduler

schedule-list: ## Show the scheduled tasks and their next run
	$(RUN_API) php artisan schedule:list

heartbeat: ## Show the age of the scheduler and worker heartbeats (health/ready needs both, valid for 3 minutes)
	@now=$$(date +%s); db=$$(grep -E '^REDIS_DB=' .env | cut -d= -f2); prefix=$$(grep -E '^REDIS_PREFIX=' .env | cut -d= -f2); \
	for who in scheduler worker; do \
		v=$$($(COMPOSE) exec -T valkey valkey-cli -n $$db --raw get "$${prefix}heartbeat:$$who"); \
		if [ -z "$$v" ]; then echo "$$who: no heartbeat"; else echo "$$who: $$((now - v))s ago"; fi; \
	done

fresh: ## Recreate the PostgreSQL database (deletes its data volume), then migrate and seed
	$(COMPOSE) stop postgres
	$(COMPOSE) rm -f postgres
	docker volume rm serviceflow_postgres-data
	$(COMPOSE) up -d --wait postgres
	$(MAKE) migrate
	$(MAKE) seed

# ---- CI reproduction (docs/development.md, .github/workflows/ci.yml) ----
# Every check runs in a throwaway or compose container: nothing but docker, make and sh is needed on the host.

check-docs: ## Typography of the text files and relative links between documents
	docker run --rm --user "$$(id -u):$$(id -g)" -v "$(CURDIR):/repo:ro" -w /repo node:24-alpine node infra/tools/check-docs.mjs

check-openapi: ## Validate openapi.yaml (OpenAPI 3.1) and every example in it against its schema (installs the validator in a throwaway container)
	docker run --rm --user "$$(id -u):$$(id -g)" -e HOME=/tmp -e PIP_CACHE_DIR=/tmp/pip-cache -v "$(CURDIR):/repo:ro" -w /repo python:3.13-alpine \
		sh -c 'pip install -q --no-warn-script-location openapi-spec-validator==0.9.0 jsonschema==4.26.0 pyyaml==6.0.5 referencing==0.37.0 2>&1 | grep -v notice; python infra/tools/validate-openapi.py'

# The build runs with a tmpfs over .next, so it never overwrites the cache of the running dev server.
build-web: ## next build in a throwaway container (production build check)
	docker run --rm --user "$$(id -u):$$(id -g)" --tmpfs /app/.next:rw,mode=1777 -e NEXT_TELEMETRY_DISABLED=1 \
		-v "$(CURDIR)/apps/web:/app" -v "$(CURDIR)/docs:/docs:ro" -w /app serviceflow-web:dev npm run build

# Third party bundle of the local API documentation page, fetched with the official npm package in a throwaway container.
REDOC_VERSION ?= 3.4.1
REDOC_SHA256 ?= 3854cedacebee5db4ac3cfb44e00d2383d9d191dcf2a2a12cd12f2c905677f15

redoc-vendor: ## Re-fetch infra/redoc/redoc.standalone.js (pinned version, checksum verified) with the npm package in a throwaway container
	docker run --rm --user "$$(id -u):$$(id -g)" -e HOME=/tmp -v "$(CURDIR)/infra/redoc:/out" -w /tmp node:24-alpine \
		sh -c 'npm pack redoc@$(REDOC_VERSION) --silent >/dev/null 2>&1 && tar xzf redoc-$(REDOC_VERSION).tgz package/bundles/redoc.standalone.js package/LICENSE && \
		echo "$(REDOC_SHA256)  package/bundles/redoc.standalone.js" | sha256sum -c - && cp package/bundles/redoc.standalone.js package/LICENSE /out/'

ci-stack: ## The "stack" job of the CI: up, certs, the real-proxy checks, the log check and the essential end to end flows
	$(MAKE) up
	$(MAKE) certs
	$(MAKE) up
	$(MAKE) verify-auth verify-ssr-guard verify-storage verify-delivery verify-queues check-log-redaction
	$(MAKE) test-e2e-essential

ci: .env install ## Same sequence as .github/workflows/ci.yml (docs, openapi, api, web, stack), stops at the first failure, prints times
	@infra/tools/run-steps.sh ci check-docs check-openapi lint-api test-api lint-web test-web build-web ci-stack

verify-all: .env install ## Every check in order (stack, browser, e2e); needs make up and make certs; stops at the first failure
	@infra/tools/run-steps.sh verify-all verify-storage verify-delivery verify-auth verify-auth-browser verify-ssr-guard verify-queues test-e2e check-log-redaction
