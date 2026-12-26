# Guia de desenvolvimento

Ambiente local do ServiceFlow. Tudo roda em contêineres Docker; o PHP e o Node do host **não** são usados (o projeto exige PHP 8.5 e Node 24, ADR-0018).

## Pré-requisitos

- Docker com o plugin Compose v2 (testado com Docker 28 e Compose 2.36).
- `make` e `git`.
- Usuário do host com UID 1000 (os contêineres rodam como 1000:1000 para que os arquivos do repositório continuem seus). Se o seu UID for outro, ajuste `APP_UID` e `APP_GID` no `.env`.
- **Disco:** o ambiente completo ocupa cerca de 3 GB (imagens Docker em torno de 1,6 GB, das quais 0,8 GB são do SeaweedFS, `apps/web/node_modules` cerca de 0,7 GB, `apps/api/vendor` cerca de 0,2 GB, mais volumes). Verifique `df -h /` e `docker system df` antes de começar e não deixe o livre abaixo de 1,2 GB. Nunca use `docker system prune` ou `docker volume prune` se você tem contêineres de outros projetos na mesma máquina.

## Primeira execução

```sh
make up
```

O comando cria o `.env` a partir do `.env.example` (valores falsos, só para desenvolvimento), instala as dependências que faltam (Composer e npm, dentro de contêineres), constrói as imagens, sobe os serviços e espera que fiquem saudáveis (cerca de 2 minutos na primeira vez). Depois abra <http://localhost:8088>: sem sessão vai ao login. Rode `make seed` e entre com `owner.a@example.test` (senha em `SEED_USER_PASSWORD`); o Painel mostra os indicadores das ordens (vazios até haver ordens: `make seed-demo` cria dados de demonstração).

## Comandos make

| Comando | O que faz |
|---|---|
| `make up` | Sobe tudo (constrói imagens, instala dependências que faltam) |
| `make down` | Para e remove os contêineres (os volumes de dados ficam) |
| `make ps` / `make logs ARGS="api"` | Estado e logs dos serviços |
| `make api-shell` / `make web-shell` | Shell dentro dos contêineres `api` e `web` |
| `make composer ARGS="require vendor/pacote"` | Composer na API |
| `make artisan ARGS="route:list"` | Artisan na API (o contêiner `api` **sem** as credenciais de `sf_owner`, `sf_maintenance` e do seed; para um comando que precise delas: `docker compose run --rm api-tools php artisan ...`) |
| `make npm ARGS="install zod"` | npm no web |
| `make test` | Pest (API) e Vitest (web) |
| `make lint` | Pint `--test`, Larastan, ESLint, Prettier `--check` e `tsc --noEmit` |
| `make fmt` | Formata PHP (Pint) e web (Prettier) |
| `make migrate` | Roda as migrations como `sf_owner` (`artisan migrate --database=pgsql_owner`) no serviço descartável `api-tools`, que é o único com a credencial do dono; o `make up` já faz |
| `make seed` | Cria as empresas fictícias A e B com um usuário por papel (só em `APP_ENV=local`) |
| `make seed-demo` | Cria os dados de demonstração (clientes, serviços, técnicos e cerca de 29 ordens por empresa, com atrasadas e concluídas) pelas Actions reais; só em `local`, idempotente; requer `make seed` |
| `make seed-demo-reset` | Apaga só o que `make seed-demo` criou (caminho de manutenção, como `e2e-cleanup`) |
| `make fresh` | Apaga o volume do PostgreSQL, recria, migra e semeia (perde os dados locais) |
| `make db-roles` | Reaplica o script de papéis do PostgreSQL (idempotente) em um volume que já existe |
| `make certs` | Cria o certificado autoassinado (só `openssl`, em contêiner) e liga o HTTPS na porta 8443; depois, `make up` |
| `make storage-prepare` | Cria o *bucket* privado (se faltar) e aplica o CORS de `PUT` da origem do app; idempotente, o `make up` já faz |
| `make verify-storage` | Verifica o storage (assinador de PUT, motor S3 real, *worker* real, CORS, host público): `tests/Feature/Files` na rede do Compose e o grupo `storage` a partir do host na porta 8334; termina com `make check-frontend-secrets` e `make check-api-secrets` |
| `make verify-delivery` | Verifica a entrega por `X-Accel-Redirect` atrás do Nginx, em HTTP e HTTPS: liga a rota de prova só durante a rodada (recria o `api` com `FILES_POC_ROUTES=true` e depois sem); exige `make up` e `make certs` |
| `make check-frontend-secrets` | Confere que o contêiner `web` não recebe segredo de banco ou storage e que os fontes do web não os citam |
| `make check-api-secrets` | Confere que `api`, `queue` e `scheduler` em execução não têm a senha do superusuário, de `sf_owner`, de `sf_maintenance` nem a do seed; roda dentro de `verify-storage` e do `ci-stack` |
| `make check-internal-listener` | Chama o listener interno do proxy (8081) de dentro do contêiner `web`: só `GET /auth/me` responde, os outros caminhos dão 404, os outros métodos 403, cabeçalhos `X-Forwarded-*` ausentes ou inválidos dão 400; roda dentro de `verify-auth` |
| `make check-log-redaction` | Faz requisições com token e e-mail fictícios e confere que nenhum aparece no log do proxy nem no do web |
| `make verify-auth` | Verifica sessão, CSRF e cookies contra `http://localhost:8088` e `https://localhost:8443` (HTTP real, atrás do Nginx); exige `make up` e `make certs` |
| `make verify-auth-browser` | O mesmo fluxo com um Chromium real *headless* (contêiner descartável com o pacote `chromium` do Alpine) |
| `make verify-queues` | Verifica o worker, do agendador e do e-mail de redefinição no Mailpit contra a pilha em execução (cerca de 2 minutos) |
| `make verify-ssr-guard` | Verifica a guarda SSR híbrida do Next.js por requisições atrás do Nginx, em HTTP e HTTPS; exige `make up` e `make certs` |
| `make test-e2e-essential` | O subconjunto essencial do `test-e2e` que roda em todo pull request (login com o cookie `__Host-` no HTTPS, sair, página protegida sem sessão, sessão expirada), cerca de 40 s; é o filtro por nome de `flows.test.mjs` |
| `make test-e2e` | Fluxos do frontend em um Chromium real (login, shell, sair, sessão expirada e revogada, aviso de sessão, teclado, responsivo) em HTTP e HTTPS; contêiner descartável com `chromium` do Alpine e `playwright-core` (cerca de 1 a 2 minutos para instalar, nada fica na imagem nem no host) |
| `make e2e-fixtures` | Cria no banco de desenvolvimento as **pessoas** que os fluxos de ordens precisam: um perfil de técnico para `technician.a` e um segundo técnico que nunca entra (`infra/tools/e2e-fixtures.sql`). As ordens, os clientes e os serviços dos fluxos nascem pela API e pelas telas. O `test-e2e` o chama no início (depois de limpar) |
| `make e2e-cleanup` | Remove do banco de desenvolvimento o que o `test-e2e` deixa (a pessoa fictícia `e2e.invite.*@example.test`, o vínculo, o convite, as linhas do *outbox*, os eventos de auditoria, o cliente, o serviço e as ordens `E2E ...`, os dois técnicos das *fixtures*, as chaves de idempotência, e devolve o contador de números ao que era) e **as mensagens do Mailpit endereçadas a `e2e.invite.*`** (a busca é por destinatário e a remoção por id: mensagem de outra pessoa fica). O próprio `test-e2e` o chama no início e no fim |
| `make tokens` / `make api-types` | Regera `apps/web/app/tokens.css` (de `docs/design/tokens.json`) e `apps/web/shared/api-client/schema.d.ts` (do OpenAPI); o `make lint` confere se estão em dia |
| `make check-docs` | Confere a tipografia (nenhum caractere U+2014) e os links relativos entre os arquivos Markdown (contêiner `node:24-alpine`) |
| `make check-openapi` | Valida o `openapi.yaml` (OpenAPI 3.1, `openapi-spec-validator`) e **todos os exemplos** contra seus esquemas (`jsonschema` Draft 2020-12); contêiner `python:3.13-alpine` que instala o validador a cada rodada (cerca de 20 s) |
| `make redoc-vendor` | Baixa de novo `infra/redoc/redoc.standalone.js` (versão fixada, `sha256` conferido) com o pacote npm oficial em contêiner descartável; só para atualizar o Redoc |
| `make build-web` | `next build` de produção em contêiner descartável, com `tmpfs` sobre `.next` (não estraga o cache do servidor de desenvolvimento em execução) |
| `make ci` | A mesma sequência do `ci.yml`: `check-docs`, `check-openapi`, `lint-api`, `test-api`, `lint-web`, `test-web`, `build-web` e `ci-stack` (`make up`, `certs`, `verify-auth`, `verify-ssr-guard`, `verify-storage`, `verify-delivery`, `verify-queues`, `check-log-redaction`, `test-e2e-essential`); para no primeiro erro e imprime um resumo com os tempos |
| `make verify-all` | Todas as verificações da pilha, em ordem (`verify-storage`, `verify-delivery`, `verify-auth`, `verify-auth-browser`, `verify-ssr-guard`, `verify-queues`, `test-e2e`, `check-log-redaction`); para no primeiro erro e imprime um resumo com os tempos; exige `make up` e `make certs` |
| `make queue-failed` / `make queue-retry` | Lista os jobs que falharam / reenvia todos (os jobs são idempotentes) |
| `make queue-restart` | Reinicia o worker e o agendador depois de mudar código que eles usam |
| `make schedule-list` | Mostra as tarefas agendadas |
| `make heartbeat` | Idade das marcas do agendador e do worker (`/api/health/ready` precisa das duas, válidas por 3 minutos) |

`make test-api`, `make test-web`, `make lint-api` e `make lint-web` rodam só um lado.

## Banco de dados: papéis, migrations e seed

O PostgreSQL tem três papéis (criados por `infra/postgres/init/02-create-roles.sh` na primeira subida do volume; senhas de desenvolvimento no `.env.example`):

| Papel | Conexão Laravel | Quem usa | Observação |
|---|---|---|---|
| `sf_owner` | `pgsql_owner` | `make migrate` e a preparação do banco de teste | Dono dos objetos; sujeito ao RLS (`FORCE`). Credencial só no serviço `api-tools` (`make migrate`, `seed`, `test-api`), nunca nos contêineres em execução |
| `sf_app` | `pgsql` (padrão) | Web, fila e **todos os testes** | Sem `BYPASSRLS`, não é dono, só os `GRANT` mínimos |
| `sf_maintenance` | `maintenance` | Dono das funções de limpeza entre empresas; a conexão é usada pelos testes para ler contagens | `BYPASSRLS`; uso restrito por teste de arquitetura. Credencial só no serviço `api-tools` |

O superusuário do contêiner (`POSTGRES_USER`) só roda os scripts de `infra/postgres/init`; a aplicação nunca o usa. **Ambiente dos contêineres:** `api`, `queue` e `scheduler` recebem uma lista explícita de variáveis de runtime (`x-api-env` no `docker-compose.yml`), sem `POSTGRES_*`, `SF_*`, `DB_OWNER_*`, `DB_MAINTENANCE_*` e `SEED_USER_PASSWORD`. Uma variável nova do `.env.example` que a API precise em runtime deve ser acrescentada a essa lista. O serviço `api-tools` (perfil `tools`, não sobe com `make up`) acrescenta as credenciais de dono e de manutenção e a senha do seed e serve às migrations, ao seed e aos testes.

- **Migrations** rodam sempre como `sf_owner` (`make migrate`). `sf_app` não faz DDL.
- **RLS:** toda tabela de tenant tem política por `company_id = current_setting('app.company_id')`. O contexto é definido por `App\Modules\Tenancy\TenantContext` (middleware `tenant` nas rotas, `TenantAwareJob` nos jobs) e limpo no início e no fim de requisição, job e comando. **Sem contexto, as consultas devolvem zero linhas.** Se uma consulta "some" em desenvolvimento, confira o contexto.
- **Banco de teste:** `serviceflow_test`. O primeiro teste de cada execução recria o schema como `sf_owner` (`migrate:fresh`, recusado se o nome do banco não terminar em `_test`). Testes que precisam de commit (concorrência, papéis) limpam por `TRUNCATE` via `sf_owner`.
- **Seed de desenvolvimento** (`make seed`): empresas "Empresa Demo A" e "Empresa Demo B" (`is_demo`), cada uma com `owner`, `administrator`, `dispatcher` e `technician`. E-mails fictícios `<papel>.<a|b>@example.test` (por exemplo `owner.a@example.test`); a senha é o valor de `SEED_USER_PASSWORD` do `.env`. O seeder recusa rodar fora de `local`.
- **Seed de demonstração** (`make seed-demo`): dados realistas **à parte** do seed de desenvolvimento, para o painel (SCR-07) e a lista de ordens terem o que mostrar. Em cada uma das duas empresas cria 12 clientes (com contato, endereço e, em alguns, equipamento), 7 serviços em 3 categorias, 3 técnicos (o `technician.<a|b>` do seed mais dois novos, `demo.tecnico*@example.test`) e cerca de 29 ordens em todos os status, prioridades e datas: **7 atrasadas** (prazo já vencido), 3 ativas sem prazo, concluídas no mês e no mês anterior, canceladas (a empresa B tem menos ordens, para os painéis diferirem). Tudo passa pelas Actions reais (`CreateCustomer`, `CreateWorkOrder`, `TransitionWorkOrder`...): nada é `INSERT` que fure as regras. Como uma ordem não nasce com prazo no passado, cada ordem é criada **no instante do passado** em que deveria ter sido (o relógio do processo é movido com `Carbon::setTestNow` e sempre devolvido), com o prazo depois desse instante e já vencido hoje. Só em `APP_ENV=local` (recusa outro ambiente), idempotente por empresa (quem já tem os clientes de demonstração é deixado em paz) e exige o `make seed` antes. Não entra em `make seed`, `make fresh` nem em `make ci`.
- **Desfazer a demonstração** (`make seed-demo-reset`): apaga **só** o que o seed de demonstração criou e deixa o seed de desenvolvimento (2 empresas, 8 usuários, 8 vínculos, contadores zerados). Reconhece o que é dele por marcas: clientes com e-mail `@demo.example.test` (suas ordens, contatos, endereços e equipamentos vão junto), categorias com `sort_order` 777 (e seus serviços), técnicos com telefone `551190000nnnn` e as pessoas `demo.tecnico*@example.test`. Recusa rodar (e não remove nada) se uma ordem que não é da demonstração usa um serviço ou técnico dela. Roda como superusuário do contêiner do banco (`infra/tools/seed-demo-reset.sql`), com `session_replication_role = replica` só naquela transação: a aplicação não pode apagar evento de auditoria nem ordem (BR-AUD-04), então o desfazer usa o mesmo caminho de manutenção de `infra/tools/e2e-cleanup.sql`. O `make test-e2e` roda o painel sobre a demonstração (`make test-e2e-dashboard`: semeia, testa e desfaz, qualquer que seja o resultado).
- **Permissões:** a matriz fica em `apps/api/config/rbac.php` (fonte do catálogo, das concessões por papel e do teste de paridade); o escopo vigente vem de `RBAC_PHASE` (o padrão, definido em `config/serviceflow.php`, é o do MVP). Rotas protegidas usam `->middleware(['auth', 'tenant', 'permission:work_orders.close'])`.

## Autenticação, sessão e HTTPS local

Detalhes: `docs/architecture/auth-authz.md`. Decisão: `docs/architecture/adr/adr-0003-autenticacao-sessao.md`. Resumo para quem desenvolve:

- **Fluxo do cliente** (`docs/architecture/api/conventions.md` §8): `GET /sanctum/csrf-cookie`, ler o cookie `XSRF-TOKEN` e enviá-lo em `X-XSRF-TOKEN` em toda mutação, `POST /api/v1/auth/login`. Em `419`, renovar o cookie e repetir **uma** vez. Repetir o `csrf-cookie` depois de login, logout e troca de senha (o token muda).
- **Endpoints de autenticação** (todos no OpenAPI, validados por teste): `csrf-cookie`, `auth/login`, `auth/logout`, `auth/me` (GET e PATCH), `auth/me/password`, `auth/register-company`, `auth/forgot-password`, `auth/reset-password`, `auth/session/keep-alive`. A troca de empresa ativa não é exposta na v1.
- **Testar à mão** (HTTP local, usuários do `make seed`, senha em `SEED_USER_PASSWORD`):

  ```sh
  curl -s -c jar -o /dev/null http://localhost:8088/sanctum/csrf-cookie
  T=$(grep XSRF jar | awk '{print $7}' | python3 -c "import sys,urllib.parse;print(urllib.parse.unquote(sys.stdin.read().strip()))")
  curl -s -b jar -c jar -H "X-XSRF-TOKEN: $T" -H "Content-Type: application/json" -H "Accept: application/json" \
       -d '{"email":"owner.a@example.test","password":"<SEED_USER_PASSWORD>"}' http://localhost:8088/api/v1/auth/login
  ```

- **Cookies:** em HTTP local o cookie da sessão é `serviceflow_session`; em HTTPS (8443) é `__Host-serviceflow_session` com `Secure`. `SESSION_COOKIE_MODE` (`auto`, `strict` em produção, `plain` como fallback sem prefixo). O navegador só aceita `__Host-` com `Secure`, por isso o HTTP local não o usa.
- **Sessão:** Valkey, 2 h de inatividade (`SESSION_LIFETIME=120`), 12 h absolutas, ou 30 dias com "lembrar-me" (tabela `user_remember_tokens`, um token por aparelho). `GET /auth/me` e as respostas autenticadas trazem `session.idle_expires_at`, `session.absolute_expires_at` e `session.remember` (e os cabeçalhos `X-Session-*`).
- **Domínios aceitos pelo Sanctum** (`SANCTUM_STATEFUL_DOMAINS`): `localhost` e `127.0.0.1` nas portas 8088 e 8443. Um `Origin` ou `Referer` fora da lista numa escrita dá `419`. Chamadas de leitura sem `Origin` (curl, servidor do Next) funcionam.
- **Limites de taxa** (BR-SEC-02), em Valkey (banco 4), ajustáveis por variável (`RATE_LOGIN_EMAIL_IP`, `RATE_LOGIN_IP`, `RATE_RESET_EMAIL`...). **Se você estourar o limite do login em desenvolvimento**, espere um minuto ou esvazie só o banco dos limitadores: `docker compose exec valkey valkey-cli -n 4 flushdb`.
- **Senhas:** Argon2id (`HASH_DRIVER`, `ARGON_MEMORY`, `ARGON_TIME`), no mínimo 12 caracteres, lista local de senhas comuns (`apps/api/resources/passwords/common.txt`). A consulta externa de senhas vazadas (`PASSWORDS_CHECK_PWNED`) fica **desligada**: enviaria a um terceiro um prefixo de 5 caracteres do hash. Hashes bcrypt existentes continuam conferindo e são refeitos em Argon2id no login.
- **E-mail de redefinição:** o worker envia para o Mailpit (<http://localhost:8026>); o link aponta para `APP_URL/reset-password/<token>?email=...` (a tela é do frontend).
- **Eventos de autenticação** vão para o log JSON (`auth.login.succeeded`, `auth.login.failed`, `auth.logout`, `auth.password.changed`, `auth.password_reset.*`, `auth.session.ended`, `auth.rate_limited`) com `request_id`, `user_id`, `company_id` e IP, nunca e-mail, senha ou token. Nada vai para `audit_logs`.

## Filas, agendador e saúde

- Quatro filas, consumidas nesta ordem: `notifications`, `files`, `default`, `maintenance`. Tentativas, *timeout* e *backoff* de cada uma ficam em `config/serviceflow.php` (classe `App\Support\Queue\QueueProfile`); o *backoff* tem *jitter* de 20%. `REDIS_QUEUE_RETRY_AFTER` precisa ser maior que o maior *timeout* (300 s); o padrão é 360.
- Um job novo usa o trait `UsesQueueProfile` (e `TenantAwareJob` se tocar dados de empresa). Job que carrega segredo no payload implementa `ShouldBeEncrypted` e usa `RedactsJobFailures` (a exceção que vai para `failed_jobs` sai sem o segredo). Classe nova de job "sem tenant" exige entrar na lista fechada do teste ARQ-07.
- O agendador (`schedule:work`, contêiner `scheduler`) roda `routes/console.php` a cada minuto, com `onOneServer`: marca `heartbeat:scheduler` e despacha `HeartbeatJob`, que o worker executa e marca `heartbeat:worker`. `GET /api/health/ready` devolve `503` (problema RFC 9457) se qualquer uma das marcas faltar (validade de 3 minutos). Logo depois de `make up` o `ready` pode dar 503 por até um minuto, até a primeira marca.
- Depois de mudar código de job ou de agendamento: `make queue-restart`.

## Frontend: tokens, cliente de API, guarda SSR e sessão

Decisão: `docs/architecture/adr/adr-0013-frontend.md`.

**Estrutura de `apps/web`** (ADR-0013, fronteira imposta por ESLint):

```
app/                  rotas finas: (public) login, signup, invite/[token], forgot-password, reset-password/[token],
                      session-expired, session-revoked, service-unavailable; (app) layout com shell e telas internas
                      (dashboard, my-work, account, customers, work-orders...) e o catch-all, que responde 403 ou 404
                      dentro do shell
proxy.ts              guarda de acesso: GET /auth/me por navegação, redireciona sem "flash"
features/<modulo>/    uma pasta por funcionalidade (auth, account, shell, customers, work-orders...), cada uma com
                      index.ts público (não importe de dentro de outro módulo)
shared/ui             componentes nos tokens (Button, Input, Checkbox, Alert, Card, Dialog, Sheet, Toast...)
shared/patterns       PageHeader, StatusPage, Brand, erros de formulário (FormProblemAlert, useFormFeedback)
shared/api-client     cliente tipado (navegador), server.ts (só guarda e bootstrap), schema.d.ts gerado
shared/session        provider, temporizador e aviso de sessão, config do aviso
shared/i18n           textos pt-BR (chaves tipadas), mensagens por code de erro
scripts/              generate-tokens.mjs
```

- **Tokens:** `docs/design/tokens.json` é a fonte. `make tokens` gera `app/tokens.css` (bloco `@theme` do Tailwind 4; `color.status.in_progress.bg` vira `--color-status-in-progress-bg`, utilitário `bg-status-in-progress-bg`; estilos de texto viram `type-heading-lg`, `type-body-md`...). Não use hex em componente. O `make lint` falha se o arquivo estiver desatualizado.
- **Tipos da API:** `make api-types` gera `shared/api-client/schema.d.ts` do `openapi.yaml` (openapi-typescript 7.13, TypeScript 5.9). Use `api.get("/auth/me")`, `api.post("/auth/login", { body })` de `@/shared/api-client`: caminho, corpo e resposta são tipados pelo contrato. Erros chegam como `ApiError` (`status`, `code`, `requestId`, `fieldErrors`, `retryAfterSeconds`). O cliente cuida de `X-XSRF-TOKEN`, de repetir **uma** vez após 419, de `Retry-After` e de reportar 401 ao shell.
- **Formulários:** React Hook Form com Zod (`zodResolver`); o hook `useFormFeedback` liga resumo de erros, foco, erros de campo do 422 (por `code`) e o banner de erro geral. A validação do cliente é conveniência.
- **Guarda SSR:** `proxy.ts` chama `GET /auth/me` no listener **interno** do Nginx (`API_INTERNAL_URL=http://proxy:8081`, só na rede do Compose, nunca publicado), com o cookie do visitante, o `X-Request-Id` e o `X-Forwarded-*` do Nginx público (é por isso que o cookie `__Host-` do HTTPS é lido). Sem sessão: `307` para `/login`, `/session-expired` ou `/session-revoked` com `?next=` (só caminho interno). Com sessão: o resultado vai ao layout em um cabeçalho de requisição (`x-sf-session`, sempre redefinido, **assinado com HMAC** por uma chave gerada a cada partida do contêiner `web`, `WEB_SESSION_SIGNING_KEY`, e apagado também pelo Nginx na borda; um cabeçalho sem assinatura válida é ignorado). O redirecionamento usa as origens de `WEB_PUBLIC_ORIGINS`, nunca o `Host` da requisição. O listener 8081 serve só `GET /api/v1/auth/me` e não confia no `X-Forwarded-For` de quem chama. Nada da API volta ao navegador como `Set-Cookie`. **Cada navegação renova a inatividade da sessão** (o `GET /auth/me` do contrato renova); prefetch não passa pelo proxy (`matcher` com `missing`), e os links do shell usam `prefetch={false}`. Página nova que mostre dado de empresa **não** lê o cabeçalho: busca na API em componente de cliente.
- **Aviso de sessão:** `shared/session/config.ts`. Por padrão, com "lembrar-me" não há aviso de inatividade, só 2 minutos antes dos 30 dias, sem "Continuar conectado". Para manter o aviso de 2 h também com "lembrar-me", troque `rememberMe: "absolute_only"` por `rememberMe: "idle_and_absolute"` em `SESSION_WARNING`; nada no servidor muda. Os testes de `session-warning.test.tsx` cobrem os dois casos.
- **Telas de sessão:** `/session-expired` e `/session-revoked` são telas distintas, com aviso próprio, que trazem o formulário de login; depois de entrar o usuário volta à página de origem (`?next=`, só caminho relativo interno).
- **Testes:** `make test-web` (Vitest, Testing Library, axe-core, relógio simulado). Os testes reais atrás do Nginx ficam em `infra/e2e` (`ssr-guard/` por requisições HTTP, `browser/` em Chromium); usam só os usuários do `make seed`, saem de cada sessão e o teste de troca de senha devolve a senha do seed.
- **Mailpit e senha:** o link de "esqueci a senha" leva ao `/reset-password/<token>?email=...`; a tela precisa dos dois.

## Contrato da API em desenvolvimento: Redoc local

Com `APP_ENV=local` a API serve o `openapi.yaml` renderizado pelo Redoc em **`http://localhost:8088/api/dev/docs`** (e em `https://localhost:8443/api/dev/docs`). Não há CDN: a página, o contrato e o pacote do Redoc (`infra/redoc/redoc.standalone.js`, Redoc 3.4.1, licença MIT, `sha256` em `infra/redoc/VENDORED.txt`) vêm de arquivos locais, e uma política `Content-Security-Policy` (`default-src 'self'`) recusa qualquer pedido externo (o Redoc tenta carregar um selo de uma CDN; a política o bloqueia). As três rotas (`/api/dev/docs`, `.../openapi.yaml`, `.../redoc.js`) ficam fora de `/api/v1`, **só existem em `local`** (`AppServiceProvider::devDocsAllowed`; em `testing`, `staging` e `production` não há rota) e servem apenas esses três arquivos fixos. O serviço `api` monta `infra/redoc` somente leitura em `/var/www/redoc`. Teste: `tests/Feature/Docs/ApiDocsTest.php`.

## Padrões de listas, idempotência, auditoria e cache

Peças comuns às rotas e telas; cada uma tem testes.

- **Rotas e contrato:** o **nome da rota é o `operationId`** do OpenAPI (`login`, `listCustomers`...). `tests/Feature/Contract/RouteConformanceTest.php` compara toda rota de `/api/v1` ao contrato (método, caminho, `operationId`, `security`, permissão). O arquivo `apps/api/tests/Support/openapi-not-implemented.php` lista as operações do contrato sem rota e hoje está vazio; o teste exige que a lista seja exata. Para conferir uma resposta real de um teste: `OpenApiContract::assertOperation($response, 'listCustomers')` (status declarado, tipo de conteúdo, cabeçalhos, **sem cabeçalho não declarado**, corpo contra o esquema).
- **Listas:** `App\Support\Http\Listing` (`ListRequest` e `PagedResponse` para listas por deslocamento; `CursorRequest` e `CursorResponse` para linha do tempo, comentários e colunas do quadro). No frontend, `shared/patterns` (`DataTable`, `Pagination`, `useListState`, `FilterMenu`, `StatusBadge`...).
- **Idempotência:** `RunIdempotently` (módulo Tenancy) sobre a tabela `idempotency_keys`; o frontend usa `useIdempotencyKey`.
- **Auditoria:** `RecordAuditEvent` (módulo Audit), só com eventos do catálogo `AuditCatalog`.
- **Cache e storage:** só por `TenantCache` e `StorageKey`; o teste de arquitetura reprova `Cache::`, `Redis::` e o literal `'companies/` fora deles.

## Convites, e-mail e empresa

- **Convite de ponta a ponta no ambiente local:** o Owner convida em `/settings/users`; a API grava a linha em `notifications` na transação do convite e o *worker* (`queue`) envia o e-mail pela fila `notifications` ao Mailpit (<http://localhost:8026>). O link é `APP_URL/invite/<token>` (SCR-05, pública). Depois de mudar código que o *worker* usa (o job `SendInvitationEmail`), rode `make queue-restart`.
- **Modo de demonstração:** com `MAIL_MAILER=log` (ou `array`) o convite fica `sent_mock` na lista e a empresa responde `email_delivery_mode: demo` (aviso em SCR-21). Nesse modo o driver `log` grava a mensagem inteira, link incluso, no log da aplicação: só existe sem provedor e nunca em produção.
- **Falha de envio:** um erro `5xx` do SMTP ou um endereço malformado é permanente (uma tentativa, "Falha no envio", o Owner reenvia); o resto tenta até 5 vezes com *backoff*. O token nunca aparece em `failed_jobs`, no log do *worker* nem no log do proxy.
- **Limpeza:** `php artisan invitations:prune` (diário no agendador) apaga convites vencidos ou aceitos há mais de 30 dias; `make e2e-cleanup` apaga o que o E2E de convite cria.
- **Logotipo:** SCR-21 envia o arquivo direto ao storage por um PUT pré-assinado e a API confere o objeto na confirmação; a leitura (`GET /api/v1/companies/current/logo`) passa pela API e pelo `X-Accel-Redirect`. Só JPEG, PNG e WebP até 10 MB.

## Clientes e CPF/CNPJ

- **Chave do hash cego do documento:** `DOCUMENT_HASH_KEY` (separada da `APP_KEY`). O `.env.example` traz um valor **fictício** de desenvolvimento; um `.env` antigo precisa da linha `DOCUMENT_HASH_KEY=` (copie do `.env.example`) e os contêineres `api`, `queue` e `scheduler` precisam ser recriados (`docker compose up -d api queue scheduler`) para recebê-la. Sem ela a criação de cliente com documento responde 500 (a mensagem cita só o nome da variável). Em produção a chave fica em cofre, fora do repositório; perdê-la inutiliza a busca e a unicidade por documento (os documentos continuam legíveis com a `APP_KEY`).
- **Tabelas:** `make migrate` cria `customers`, `customer_contacts`, `customer_addresses` e `customer_assets` e a extensão `pg_trgm` (como `sf_owner`).
- **Telas:** `/customers`, `/customers/new`, `/customers/[id]` e `/customers/[id]/edit`.
- **E2E:** `make test-e2e` cria um cliente fictício `E2E Cliente <timestamp> Ltda` e o `make e2e-cleanup` (chamado no fim) apaga o cliente, as partes, os eventos de auditoria e a chave de idempotência dele.

## Catálogo e técnicos

Módulos `Catalog` (categorias e serviços) e `Workforce` (perfis de técnico), sem variável de ambiente nova. O perfil de técnico é de um usuário que já tem o papel Technician (convide em Usuários e depois crie o perfil em Técnicos); desativar o técnico e desativar o usuário são a mesma ação. `Workforce\Contracts\TechnicianOrderGuard` lê as ordens por meio de `WorkOrders\Support\OrdersOfTechnicians`. O cenário E2E "creates a category and a service" cria dados fictícios (`E2E Categoria`, `E2E Serviço`, `e2e.invite.*`) que o `make e2e-cleanup` remove; a mensagem do convite fica no Mailpit e se apaga pela API dele (`DELETE /api/v1/messages` com os `IDs`).

## Storage de arquivos e entrega

Decisão: `docs/architecture/adr/adr-0006-storage-de-arquivos.md`.

- **Motor:** SeaweedFS 4.58 (`weed mini`, serviço `storage`, volume `serviceflow_storage-data`), com dois *buckets* privados: `serviceflow` (desenvolvimento) e `serviceflow-test` (testes automatizados, nunca o de desenvolvimento). O `make up` cria o *bucket* e o CORS (`php artisan storage:prepare`). Credenciais falsas em `AWS_ACCESS_KEY_ID` e `AWS_SECRET_ACCESS_KEY` do `.env.example`. Um `.env` antigo precisa do bloco "Object storage" do `.env.example` (copie as linhas `AWS_*`, `STORAGE_*` e `FILES_POC_ROUTES`).
- **Dois endereços:** `AWS_ENDPOINT=http://storage:8333` (API, *worker*, Nginx, dentro do Compose) e `STORAGE_PUBLIC_ENDPOINT=http://localhost:8334` (o navegador). A URL de `PUT` é assinada para o endereço público; assinar para um e enviar para o outro dá 403.
- **Código** (`app/Modules/Files`, depende só de `Tenancy`): `ObjectStore` (única porta ao storage: `presignPut`, `head`, `firstBytes`, `delete`), `PutSigner` (assina `content-type` e `content-length`), `AttachmentVerifier` e o job `VerifyAttachment` (fila `files`), `AttachmentDelivery` (resposta de `X-Accel-Redirect`), `AttachmentRepository` (interface implementada sobre `work_order_attachments`).
- **Como usar:** pedir upload = montar a chave `companies/{company_id}/work-orders/{id}/attachments/{uuid}` no servidor e chamar `ObjectStore::presignPut($key, $contentType, $size)` (o cliente envia exatamente esse `Content-Type` e esse corpo); depois da confirmação, `VerifyAttachment::dispatch($companyId, $attachmentId, $requestId)`; para baixar, autorizar (tenant, visibilidade, permissão) e devolver `AttachmentDelivery::response($registro)`. Nenhum código fora de `ObjectStore` fala com o S3.
- **Nginx:** `location /_storage/` (`infra/nginx/snippets/app.conf`) é `internal`: só a API a alcança, por `X-Accel-Redirect`; o cliente recebe 404. O host `storage:8333` do Nginx precisa ser o de `AWS_ENDPOINT`. Recriou o contêiner `storage`? Rode `docker compose restart proxy`.
- **Rota de prova** (`/api/v1/poc/attachments/{id}/content`, tabela `tests_attachments`): só com `FILES_POC_ROUTES=true`, nunca em produção. `make verify-delivery` liga e desliga sozinho; em desenvolvimento normal fica **desligada**.
- **Testes do módulo:** `tests/Feature/Files` precisam do `storage` de pé (o `make test-api` o sobe por dependência do `api`). Cada teste apaga os objetos que criou do *bucket* de testes.
- **Disco `local` do Laravel:** não é servido por rota nenhuma (`serve => false`).
- **Segredos:** o contêiner `web` não tem `env_file`; só recebe o que está listado em `environment:` no `docker-compose.yml`. Variáveis para o navegador seriam `NEXT_PUBLIC_*`, nunca credenciais.

## Portas (no host, só em 127.0.0.1)

| Serviço | Porta | Observação |
|---|---|---|
| Proxy Nginx (origem única) | 8088 | `/api` e `/sanctum` vão para o Laravel, o resto para o Next.js |
| Proxy HTTPS | 8443 | opcional: responde só depois de `make certs` (certificado autoassinado, o navegador pede para aceitar) |
| Next.js direto | 3100 | só desenvolvimento; use a 8088 |
| Listener interno do proxy | 8081 | **não publicado** no host: o servidor do Next (`API_INTERNAL_URL`) o usa, mas qualquer contêiner da sub-rede fixa `172.30.123.0/24` do Compose o alcança (o gateway, que é o host, é recusado); serve só `GET /api/v1/auth/me` |
| PostgreSQL | 5452 | usuário e senha de desenvolvimento no `.env` |
| Valkey | 6391 | bancos lógicos: 0 geral e marcas de saúde, 1 cache, 2 sessão, 3 fila, 4 limitadores de taxa (testes: 10 a 14) |
| Mailpit SMTP / interface | 1026 / 8026 | |
| Storage S3 local (SeaweedFS) | 8334 | o navegador faz o `PUT` pré-assinado aqui (CORS); a API e o Nginx usam `storage:8333` dentro da rede do Compose |

Essas portas foram escolhidas para não colidir com outros projetos locais (8000, 5432, 5433, 6379, 6380, 3306, 1025 e 8025 são evitadas). Mude no `.env` se precisar.

## Estrutura do repositório

```
apps/api/        Laravel 13 (PHP 8.5): API, fila, scheduler
apps/web/        Next.js 16 (Node 24): interface
infra/nginx/     proxy de origem única (HTTP; HTTPS opcional gerado por make certs, ignorado pelo git)
infra/php/       imagem da API, php.ini e php-fpm
infra/node/      imagem do web
infra/postgres/  scripts de inicialização do banco: banco de teste e papéis (apenas desenvolvimento)
infra/tools/     verificação com Chromium real (make verify-auth-browser), validação do OpenAPI, verificação de documentos e execução de passos da CI
infra/e2e/       testes do frontend atrás do Nginx: ssr-guard (requisições HTTP) e browser (Chromium); make verify-ssr-guard e make test-e2e
docs/            guia de desenvolvimento, estudo de caso, arquitetura, regras de negócio, design (tokens e marca) e screenshots
.github/         workflows da CI, dependabot e modelo de pull request
docker-compose.yml, Makefile, .env.example
```

Serviços do Compose: `proxy`, `api` (php-fpm), `queue` (`queue:work`), `scheduler` (`schedule:work`), `web`, `postgres`, `valkey`, `storage` (SeaweedFS), `mailpit`. `api`, `queue` e `scheduler` usam a mesma imagem.

Os arquivos de `apps/api` e `apps/web` são montados nos contêineres: editar no host vale na hora (o Next recarrega sozinho). Após mudar PHP, o `php-fpm` já pega a mudança (OPcache revalida); o worker e o scheduler são processos longos: rode `docker compose restart queue scheduler` depois de mudar o código que eles usam.

## Convenções de código

- **Idiomas:** documentação e mensagens de commit em pt-BR; código, identificadores, rotas, tabelas e colunas em inglês; comentários de código raros, curtos e em inglês.
- **Sem travessão (o traço longo)** em documentos, comentários ou mensagens: use vírgula, dois-pontos, ponto ou parênteses.
- **Backend:** PSR-12 via Pint (preset Laravel), Larastan nível 6. Estrutura de módulos do ADR-0014 (`app/Modules/<Modulo>`); transversais (health, request id, logs) ficam em `app/Http` e `app/Support`. UUID v7 gerado pela aplicação (`HasUuids`). Erros de API em RFC 9457, sucesso no envelope `data` (`docs/architecture/api/conventions.md`).
- **Frontend:** TypeScript `strict`, sem `any`, organização `app/` (rotas finas), `features/<modulo>` (com `index.ts` público) e `shared/` (ADR-0013). Formatação por Prettier, lint por ESLint.
- **Testes:** um teste real por comportamento; banco e Valkey reais (não simulados). Os testes da API usam o banco `serviceflow_test` e os bancos lógicos 10 a 14 do Valkey, então não tocam nos dados de desenvolvimento. Rodam como `sf_app`, para o RLS valer. Pastas: `tests/Feature` (isolamento, RBAC, concorrência), `tests/Arch` (schema e código), `tests/Support` (cenários, processos paralelos).
- **Módulos do backend** (`app/Modules`, ADR-0014): `Tenancy` (contexto, contador, jobs de tenant), `Identity` (usuários, vínculos, papéis, permissões, autenticação, sessão, middlewares), `Audit`, `Files` (storage S3, verificação de anexos, entrega; só depende de `Tenancy`, fora do código de prova em `Files/Poc`). `Tenancy` não depende dos outros. Controllers finos chamam uma Action; Form Requests estendem `App\Support\Http\ApiRequest` (propriedade fora do esquema é `422 field_not_allowed`); todo erro de `/api` e `/sanctum` é problema RFC 9457 pelo `ProblemRenderer`.
- **Testes da pilha** (`apps/api/tests/Stack`, configuração `phpunit.stack.xml`): HTTP real contra os contêineres em execução, rodados por `make verify-storage`, `verify-delivery`, `verify-auth` e `verify-queues` (não entram no `make test`). **Testes de contrato:** as respostas dos endpoints são validadas contra `docs/architecture/api/openapi/openapi.yaml` (montado só leitura em `/var/www/docs`) por `tests/Support/OpenApiContract.php`. O cliente de teste em processo, `tests/Support/Browser.php`, guarda cookies, envia `X-XSRF-TOKEN` e esquece o estado do framework entre requisições, como um processo novo do PHP-FPM faria.

## Branches e commits (sugestão)

- Branch curta por pacote ou história: `feat/<assunto>`, `fix/<assunto>`, `docs/<assunto>`, `chore/<assunto>`.
- Commits pequenos no estilo Conventional Commits, em pt-BR: `feat: adiciona rota de health`, `fix: corrige ordem dos middlewares`, `docs: atualiza o guia de desenvolvimento`, `chore: atualiza dependências`.
- Rode `make lint` e `make test` antes de commitar.

## Lint e testes

```sh
make lint     # Pint --test, Larastan, ESLint, Prettier --check, tsc --noEmit, tokens e tipos da API em dia
make test     # Pest (200+ testes de API, incluindo concorrência real, worker real e sessões reais) e Vitest
make fmt      # aplica Pint e Prettier
```

Os testes da API precisam de PostgreSQL e Valkey de pé; o `make test-api` sobe os dois sozinho quando faltam.

## Solução de problemas

- **502 depois de `make up`:** o Nginx guarda o IP do `api` ao iniciar; recriar o contêiner `api` exige reiniciar o proxy (`make up` já faz isso; manualmente, `docker compose restart proxy`).
- **`role "sf_app" does not exist` ou `password authentication failed`:** o volume do PostgreSQL é anterior ao script de papéis. `make db-roles` aplica os papéis, ou `make fresh` recria tudo.
- **Consulta devolve zero linhas ou "new row violates row-level security policy":** falta o contexto de tenant (ou ele é de outra empresa). No `tinker`, use `app(App\Modules\Tenancy\TenantContext::class)->set($companyId)`.
- **`storage` não fica saudável ou `502` ao baixar anexo:** `make logs ARGS="storage"`; recriou o `storage`, reinicie o proxy (`docker compose restart proxy`), que guarda o IP do upstream. Se os *buckets* sumiram (volume novo), `make storage-prepare`.
- **`403 SignatureDoesNotMatch` no `PUT` de teste:** o `Host`, o `Content-Type` e o `Content-Length` precisam ser exatamente os assinados (o `Host` é o de `STORAGE_PUBLIC_ENDPOINT`).
- **Porta ocupada:** troque a porta no `.env` e rode `make down && make up`.
- **`https://localhost:8443` não conecta:** o HTTPS é opcional; rode `make certs` e `make up`. O navegador mostra um aviso do certificado autoassinado (aceite para desenvolver).
- **`429` no login em desenvolvimento:** limite de 5 tentativas por minuto por e-mail e IP; veja "Autenticação" acima para esvaziar os limitadores.
- **`401 session_revoked` logo depois de trocar a senha:** esperado, as outras sessões e aparelhos lembrados terminam; entre de novo.
- **`/api/health/ready` dá 503 depois de `make up`:** falta a primeira marca do agendador ou do worker (até 1 minuto); `make heartbeat` mostra a idade de cada uma. Se persistir, `make logs ARGS="queue scheduler"`.
- **`make up` demora ou o `web` fica "unhealthy":** a primeira compilação do Next é lenta; espere até 1 minuto e rode `make logs ARGS="web"`.
- **502 em `/api` logo após subir:** o `api` ainda não ficou saudável; `make ps` mostra o estado.
- **Erro de permissão em arquivos do repositório:** algum contêiner rodou como root. Confira `APP_UID` e `APP_GID` no `.env` e rode comandos só por `make` ou `docker compose`.
- **Dependências desatualizadas depois de trocar de branch:** `make composer ARGS="install"` e `make npm ARGS="ci"`.
- **Banco quebrado ou com dados velhos:** `make fresh` (apaga os dados de desenvolvimento).
- **Disco cheio:** veja `docker system df` e `df -h /`. Para liberar só o que é do ServiceFlow: `make down`, depois `docker image rm serviceflow-api:dev serviceflow-web:dev`; os volumes `serviceflow_postgres-data` e `serviceflow_valkey-data` só devem ser removidos se você aceita perder os dados locais. Não use `prune` global.
- **Imagens `<none>` de reconstruções antigas:** são camadas soltas do próprio projeto; remova por ID com `docker image rm <id>`.

## CI (GitHub Actions) e verificação local

Cada job do workflow chama os mesmos alvos `make` que você roda local, todos dentro de contêineres; `make ci` roda a sequência completa em um comando.

| Job do `ci.yml` | O que roda | Alvos `make` |
|---|---|---|
| `docs` | Tipografia e links relativos | `check-docs` |
| `openapi` | Contrato OpenAPI 3.1 e exemplos | `check-openapi` |
| `api` | PostgreSQL 18, Valkey 8 e SeaweedFS pelo Compose (papéis criados por `infra/postgres/init`), Pint, Larastan nível 6, migrations como `sf_owner`, Pest como `sf_app` | `lint-api`, `migrate`, `storage-prepare`, `test-api` |
| `web` | ESLint, Prettier, `tsc`, tokens e tipos gerados, Vitest, `next build` | `lint-web`, `test-web`, `build-web` |
| `stack` | `make up`, HTTPS local, as verificações atrás do proxy, o log sem token e os E2E essenciais no Chromium | `up`, `certs`, `verify-auth`, `verify-ssr-guard`, `verify-storage`, `verify-delivery`, `verify-queues`, `check-log-redaction`, `test-e2e-essential` |
| `stack-full` (manual) | `make verify-all`, inclusive os cookies em Chromium real e **todos** os fluxos ponta a ponta; só em `workflow_dispatch` com `full` marcado | `verify-all` |

- **Disparo:** `pull_request`, `push` na `main` e manual. `concurrency` cancela a rodada anterior de um mesmo pull request (na `main` as rodadas terminam). `permissions: contents: read`. Sem segredos: só os valores falsos do `.env.example`; o `.env` é criado na própria rodada, com `APP_UID` e `APP_GID` do usuário do runner.
- **Cache:** `apps/api/vendor` (chave: hash do `composer.lock`) e `apps/web/node_modules` (hash do `package-lock.json`). Com o cache restaurado, `make` pula a instalação (o alvo é o arquivo e o `.env` é pré-requisito só de ordem). As imagens Docker (PHP 8.5 compila `intl` e `phpredis`) são construídas sem cache de camadas; é a parte mais lenta de cada job.
- **Actions fixadas por SHA** com a versão em comentário (`actions/checkout` v7, `actions/cache` v6). O Dependabot (`.github/dependabot.yml`) atualiza `composer`, `npm`, `docker`, `docker-compose` e `github-actions` toda segunda, agrupando minor e patch; majors de runtime e serviços (PHP, Node, PostgreSQL, Valkey, Nginx) ficam de fora porque a versão é decisão de ADR (0012, 0018).
- **Antes de abrir um pull request:** `make lint`, `make test` e, se mexeu em Docker, Nginx, sessão, storage ou frontend, `make ci`. O modelo de pull request (`.github/pull_request_template.md`) traz o checklist (testes, tipografia, ADR, migrations como `sf_owner`, RLS).

### `make ci` e `make verify-all`

```sh
make ci           # docs, openapi, lint e testes da API, lint, testes e build do web, e a pilha com as verificações atrás do proxy
make verify-all   # todas as verificações da pilha, inclusive o Chromium real e o test-e2e
```

Os dois param no **primeiro erro** e terminam com um resumo (alvo, resultado, tempo e a última linha de contagem de cada passo). `make ci` mexe na pilha local (`make up`, `make certs`, recria `api` e `proxy` durante `verify-delivery`); os dados de desenvolvimento são mantidos, mas o `make seed` das verificações restaura as senhas dos usuários do seed.

**Como interpretar uma falha:**

1. Ache o passo no resumo (`FAILED`) e o trecho dele no topo da saída: o alvo roda como comando normal, então `make <alvo>` repete só aquele passo.
2. `check-docs`: a saída lista `arquivo:linha` de cada caractere U+2014 e de cada link quebrado.
3. `check-openapi`: lista os exemplos que não validam, com o caminho no documento e o primeiro erro de esquema.
4. `lint-*` e `test-*`: os mesmos alvos de sempre. Um teste de API que falha só na CI quase sempre é diferença de ambiente (UID do runner, ordem de serviços, relógio); veja `docker compose logs` (a CI imprime as últimas 200 linhas de cada serviço quando falha).
5. `verify-*` e `test-e2e` precisam da pilha de pé e saudável (`make ps`); depois de recriar `api` ou `storage`, reinicie o proxy (`docker compose restart proxy`). `verify-queues` espera as marcas do agendador e leva cerca de 2 minutos.

### Problemas conhecidos

- **Aviso de peers do ESLint 10:** o projeto usa ESLint 10.17.0, mas `eslint-plugin-import` 2.32.0, `eslint-plugin-jsx-a11y` 6.10.2 e `eslint-plugin-react` 7.37.5 (trazidos pelo `eslint-config-next` 16.5.3) declaram peer de ESLint só até a 9. `npm ls eslint` mostra `invalid` nessas linhas e a instalação pode imprimir avisos de peer, mas `npm ci` instala e `make lint-web` passa. Não use `--force` nem `--legacy-peer-deps` sem decidir (mexe na árvore do lockfile); o aviso some quando esses plugins ampliarem o peer.
- **Disco:** a pilha, as imagens e os caches de CI local ocupam alguns GB. Rode `df -h /` antes de `make ci` e pare abaixo de 1,2 GB livres. `make test-e2e` e `make verify-auth-browser` baixam o Chromium do Alpine (cerca de 320 MB) para dentro de contêineres descartáveis, sem deixar imagem.
- **Camadas Docker antigas:** cada reconstrução de `serviceflow-api:dev` ou `serviceflow-web:dev` deixa a imagem anterior como `<none>:<none>` (134 MB e 172 MB). Veja `docker images -f dangling=true` e remova só as do projeto, por ID (`docker image rm <id>`). Nunca `docker system prune` nem `docker volume prune` se há outros projetos na máquina.
- **`make install` refaz o `composer install`:** o alvo `apps/api/vendor/autoload.php` depende do `.env`; se o `.env` é mais novo que o `autoload.php`, o Composer roda de novo (sai com "Nothing to install"). É só tempo.
- **Pilha viva durante a CI local:** `make ci` e `make verify-all` rodam contra os contêineres de desenvolvimento. Se algum serviço está quebrado, comece por `make ps`.

## Relação com a documentação

Arquitetura: `docs/architecture/system-design.md`, `multi-tenancy.md`, `auth-authz.md`, `data-model.md`, `sequences.md` e `async-cache-files.md`. Contrato da API: `docs/architecture/api/conventions.md` e `api/openapi/openapi.yaml`. Regras de negócio: `docs/product/business-rules.md`. Decisões: `docs/architecture/adr/` (versões fixadas no ADR-0018).

## Ordens de serviço

Módulo `WorkOrders` (`apps/api/app/Modules/WorkOrders`) e `apps/web/features/work-orders`; nenhuma variável de ambiente nem dependência própria. A migration `create_work_orders_tables` cria `work_orders`, `work_order_assignments` e `work_order_status_history`: rode `make migrate` em um banco existente. Os testes de API criam ordens com `Tests\Support\Orders` (referências e criação pelas Actions; `Orders::inStatus` insere uma ordem em um status quando o teste precisa forçar uma coluna, e `Tests\Support\Flow` leva uma ordem a qualquer status pelas transições reais). Os testes de concorrência (`pest --group=concurrency`) rodam sobre `work_orders` reais. Os planos do `EXPLAIN` da busca saem de `EXPLAIN_OUT=/var/www/html/storage/logs/work-orders-explain.txt` no `WorkOrderSearchPlanTest`. O E2E de ordens precisa dos perfis de técnico de `make e2e-fixtures` (o `test-e2e` os cria e os remove).

### Workflow das ordens de serviço

Sem variável de ambiente nem dependência própria. A migration `require_history_for_status_changes` cria o gatilho adiado que exige a linha do histórico para cada mudança de status: rode `make migrate` em um banco existente. A matriz das 18 transições está em `App\Modules\WorkOrders\Support\Workflow` (a única fonte; `WorkflowMatrixTest` a compara com o `business-rules.md`, o `data-model.md`, o `conventions.md`, o contrato e o `CHECK` do banco). Os testes de API levam uma ordem a um status com `Tests\Support\Flow::order($tenant, $fixtures, 'in_progress', $technician)` e fazem uma ação com `Flow::do`. As corridas com processos PHP reais (`WorkflowRaceTest`) usam `tests/Support/order-worker.php`, que também roda as Actions do workflow; o arquivo leva cerca de dois minutos. Em um teste dentro de `DatabaseTransactions` o gatilho adiado só dispara com `SET CONSTRAINTS ALL IMMEDIATE`.

## Comentários, anexos e materiais das ordens

A migration `create_work_order_comments_attachments_materials` cria três tabelas e uma função do `sf_maintenance`: rode `make migrate` em um banco existente. Nenhuma dependência própria.

- **O fluxo do anexo**: `POST .../attachments` (URL assinada de 10 min), o navegador envia o arquivo **direto** ao storage (`localhost:8334`, com o CORS do *bucket*), `POST .../confirm`, e o *worker* (`queue`, fila `files`) verifica o objeto. Sem o *worker* o anexo fica "Verificando" (`make ps`; `make queue-restart` depois de mudar código do job).
- **Limpeza:** `attachments:cleanup` roda de hora em hora no agendador (`make schedule-list`); `php artisan attachments:cleanup` enfileira um job por empresa. Prazos em `config/serviceflow.php` (`files.cleanup`).
- **Cuidado com o storage local.** O motor tem 9 volumes de 1 GB e só devolve o espaço de objetos apagados depois de um *vacuum*: regravar e apagar muito em pouco tempo esgota os volumes do *bucket* (`Not enough data nodes found`, tudo que grava objeto passa a dar `500`). Regras para quem escreve teste: apague os objetos que criou (`StorageProbe::track` e `StorageProbe::cleanup`), use arquivos de centenas de bytes, não faça laços de gravação sem pausa. Se o ambiente travar: `make storage-vacuum` (e, em último caso, `docker compose restart storage proxy`).
- **O E2E grava no *bucket* de desenvolvimento** (`serviceflow`): `make e2e-cleanup` apaga os objetos dos anexos das ordens dos clientes "E2E Cliente %" (`infra/tools/e2e-bucket-prefixes.sql` e `e2e-bucket-cleanup.php`, executado dentro do contêiner `api`) antes de apagar as linhas, e desfaz o bloqueio de moeda que um custo de material deixou. O *bucket* dos testes automatizados (`serviceflow-test`) é limpo por cada teste.
- **Nginx:** `HEAD` no endpoint de conteúdo funciona porque a `location /_storage/` busca o objeto com `GET` (`proxy_method GET`); depois de mudar o snippet, `docker compose exec proxy nginx -s reload`.
