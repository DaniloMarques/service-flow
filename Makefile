# ServiceFlow development commands. Everything runs in containers (docker compose).
# Extra arguments: make artisan ARGS="route:list", make npm ARGS="install zod".

COMPOSE   ?= docker compose
RUN_API   = $(COMPOSE) run --rm -T api
RUN_WEB   = $(COMPOSE) run --rm -T web
ARGS     ?=

.DEFAULT_GOAL := help
.PHONY: help up down ps logs api-shell web-shell composer artisan npm install test test-api test-web lint lint-api lint-web fmt migrate seed fresh db-roles certs storage-prepare verify-storage verify-delivery check-frontend-secrets verify-auth verify-auth-browser verify-ssr-guard test-e2e tokens api-types verify-queues queue-failed queue-retry queue-restart schedule-list heartbeat

help: ## List the available commands
	@grep -E '^[a-z0-9-]+:.*## ' $(MAKEFILE_LIST) | awk -F':.*## ' '{printf "  %-14s %s\n", $$1, $$2}'

.env:
	cp .env.example .env

apps/api/vendor/autoload.php: .env
	$(RUN_API) composer install --no-interaction

apps/web/node_modules/.bin/next: .env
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
	$(RUN_API) vendor/bin/pest tests/Feature/Files/AttachmentDeliveryTest.php
	FILES_POC_ROUTES=true $(COMPOSE) up -d --no-deps --force-recreate --wait api
	$(COMPOSE) restart proxy
	@rc=0; $(call RUN_STACK_TESTS,delivery) || rc=$$?; \
	FILES_POC_ROUTES=false $(COMPOSE) up -d --no-deps --force-recreate --wait api; $(COMPOSE) restart proxy; \
	echo "proof route switched off again"; exit $$rc

verify-storage: ## Proof: signed PUT, real engine, worker, public host, CORS (in the Compose network and from the host port)
	$(COMPOSE) up -d --wait storage
	$(MAKE) storage-prepare
	$(RUN_API) vendor/bin/pest tests/Feature/Files
	$(call RUN_STACK_TESTS,storage)
	$(MAKE) check-frontend-secrets

check-frontend-secrets: ## The web container receives no storage or database secret and the web sources name none
	@leaks=$$($(COMPOSE) exec -T web env | grep -E '^(AWS_|STORAGE_|APP_KEY|DB_|POSTGRES_|SF_|REDIS_PASSWORD|SEED_)' | sed 's/=.*/=.../' || true); \
	if [ -n "$$leaks" ]; then echo "The web container has secrets:"; echo "$$leaks"; exit 1; fi; \
	hits=$$(grep -rEl "AWS_SECRET|AWS_ACCESS|STORAGE_PUBLIC|X-Amz-|s3://" apps/web --include=*.ts --include=*.tsx --include=*.mjs --include=*.mts --exclude=schema.d.ts --exclude-dir=node_modules --exclude-dir=.next || true); \
	if [ -n "$$hits" ]; then echo "Web sources that name storage secrets:"; echo "$$hits"; exit 1; fi; \
	echo "web container environment and web sources: no storage or database secret"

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
		node:24-alpine $(1)
endef

verify-ssr-guard: ## Proof: the SSR guard of the Next.js server through the real proxy, HTTP and HTTPS (needs make up, make certs and make seed)
	@test -f $(CERT_DIR)/localhost.crt || { echo "Run 'make certs' and 'make up' first (HTTPS is part of the proof)."; exit 1; }
	$(MAKE) seed
	$(call RUN_E2E,node --test --test-concurrency=1 /e2e/ssr-guard/ssr-guard.test.mjs,--user "$$(id -u):$$(id -g)")

# Real Chromium (Alpine package) driven by playwright-core, both installed inside the throwaway container: nothing stays
# on the host or in an image. Playwright's own browsers are not used (they are over 1 GB).
PLAYWRIGHT_VERSION ?= 1.66.1

test-e2e: ## End to end flows in a real Chromium: login, shell, logout, expired and revoked sessions, warning, keyboard, responsive
	@test -f $(CERT_DIR)/localhost.crt || { echo "Run 'make certs' and 'make up' first (HTTPS is part of the proof)."; exit 1; }
	$(MAKE) seed
	$(call RUN_E2E,sh -c 'apk add --no-cache chromium font-inter >/dev/null 2>&1 && mkdir -p /tmp/pw && cd /tmp/pw && npm i --no-audit --no-fund playwright-core@$(PLAYWRIGHT_VERSION) >/dev/null 2>&1 && cp -r /e2e /tmp/pw/e2e && node --test --test-concurrency=1 e2e/browser/flows.test.mjs',)

tokens: ## Regenerate apps/web/app/tokens.css from docs/design/tokens.json
	$(RUN_WEB) npm run tokens

api-types: ## Regenerate the typed API client schema from docs/architecture/api/openapi/openapi.yaml
	$(RUN_WEB) npm run api:types

verify-queues: ## Proof against the running worker, scheduler and Mailpit (takes about 2 minutes)
	@test -f $(CERT_DIR)/localhost.crt || { echo "Run 'make certs' and 'make up' first."; exit 1; }
	$(MAKE) seed
	$(COMPOSE) restart queue scheduler
	$(call RUN_STACK_TESTS,queues)

test-api: ## Pest (needs postgres and valkey, started on demand)
	$(RUN_API) vendor/bin/pest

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

migrate: ## Run migrations as sf_owner (the runtime role sf_app cannot do DDL)
	$(RUN_API) php artisan migrate --database=pgsql_owner --force

seed: ## Create the fictitious development data (companies A and B, local only)
	$(RUN_API) php artisan db:seed --force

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
