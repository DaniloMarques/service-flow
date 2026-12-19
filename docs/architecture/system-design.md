# System design: ServiceFlow

> Arquitetura do ServiceFlow: contexto, containers, componentes e deploy (o ERD está em [`data-model.md`](data-model.md)). Monólito modular: Laravel (API REST `/api/v1`) + Next.js (TypeScript), PostgreSQL, Redis-compatível (Valkey) e storage S3-compatível.
> Elementos marcados como "futuro" são evolução posterior ao MVP e aparecem só como estrutura.
> Nomenclatura: o serviço Redis-compatível é o **Valkey**; código, driver do Laravel e variáveis de ambiente continuam `redis`/`REDIS_*`. O storage local é **S3 compatível (SeaweedFS)**.
> As versões fixadas de PHP, Laravel, Node, Next.js etc. estão no [ADR-0018](adr/adr-0018-versoes-fixadas-fase-3.md).

## 0. Índice

| # | Diagrama | Seção |
|---|---|---|
| 1 | Contexto | 1 |
| 2 | Containers (e domínio/cookies) | 2 |
| 3 | Componentes do backend (módulos, camadas de uma requisição) | 3 |
| 4 | Componentes do frontend | 4 |
| 5 | Deploy (local e alvo genérico) | 5 |
| 6 | ERD | [`data-model.md`](data-model.md) |
| 7 | Sequências (autenticação, criação/atribuição, conclusão, notificação, orçamento) | [`sequences.md`](sequences.md) |

Documentos irmãos: [`auth-authz.md`](auth-authz.md) (autenticação e autorização) e [`async-cache-files.md`](async-cache-files.md) (filas, cache, arquivos, observabilidade, backup, testes).

---

## 1. Diagrama de contexto

Mostra o ServiceFlow como caixa única, quem o usa e com quais sistemas externos ele conversa. Customer e pagamento são evolução futura; no MVP os atores são Owner, Administrator, Dispatcher e Technician.

```mermaid
flowchart LR
    subgraph atores["Pessoas"]
        owner["Owner e Administrator<br/>empresa, usuários, cadastros"]
        disp["Dispatcher<br/>cria, atribui, agenda e fecha ordens"]
        tech["Technician<br/>executa ordens em campo, no celular"]
        cust["Customer<br/>portal: solicitações e orçamentos"]
    end

    sf["ServiceFlow<br/>aplicação web + API REST<br/>multiempresa"]

    subgraph ext["Sistemas externos"]
        mail["Provedor de e-mail<br/>Mailpit no ambiente local<br/>transacional real numa versão futura"]
        s3["Storage S3-compatível<br/>SeaweedFS local<br/>produção decidida numa versão futura"]
        pay["Provedor de pagamento<br/>modo de teste, atrás de abstração<br/>(evolução futura)"]
    end

    owner -->|"HTTPS: navegador"| sf
    disp -->|"HTTPS: navegador"| sf
    tech -->|"HTTPS: navegador móvel"| sf
    cust -->|"HTTPS: /portal"| sf
    sf -->|"SMTP: convites, redefinição de senha"| mail
    mail -.->|"e-mail com link"| owner
    mail -.->|"e-mail com link"| cust
    sf <-->|"URLs pré-assinadas e acesso interno"| s3
    tech -->|"upload direto de anexos (PUT pré-assinado)"| s3
    sf <-->|"checkout e webhooks assinados"| pay
```

- Todo usuário humano usa o navegador; não há aplicativo nativo nem modo offline.
- O **envio** de arquivos vai do navegador ao storage por PUT pré-assinado, sem passar pela API (BR-WO-42). A **entrega** (download e logotipo) passa pelo endpoint da API, que autoriza a cada pedido e responde com `X-Accel-Redirect`; o Nginx busca o objeto no storage e acrescenta `nosniff` (ADR-0006).
- O e-mail do MVP cobre convite e redefinição de senha (BR-NOT-01, BR-USR-08). Notificações de ordem e lembretes são evolução futura.
- Sem provedor real configurado, o modo `log`/mock é **identificado** como tal, nunca simulado como real (BR-NOT-11).

---

## 2. Diagrama de containers

"Container" aqui = processo ou serviço executável separado. O proxy reverso é o único ponto exposto.

```mermaid
flowchart TB
    browser["Navegador<br/>páginas Next.js e componentes de cliente"]

    subgraph borda["Borda"]
        proxy["Proxy reverso<br/>Nginx ou equivalente<br/>TLS, cabeçalhos de segurança, X-Request-Id"]
    end

    subgraph app["Aplicação (monólito modular)"]
        web["Next.js (TypeScript)<br/>UI, rotas, i18n<br/>SSR só de guarda e bootstrap da sessão<br/>sem regra de negócio"]
        api["Laravel API<br/>/api/v1, Sanctum SPA<br/>regras, Policies, workflow"]
        worker["Workers de fila<br/>queue:work: e-mail, verificação de anexos, manutenção"]
        sched["Scheduler<br/>schedule:work (dispara a cada minuto)<br/>jobs de manutenção"]
    end

    subgraph dados["Dados e serviços de apoio"]
        pg[("PostgreSQL<br/>dados, failed_jobs, idempotency_keys")]
        redis[("Valkey (protocolo Redis)<br/>filas, cache, rate limit, sessões")]
        s3[("Storage S3 compatível<br/>SeaweedFS local<br/>anexos privados")]
        mailpit["Mailpit (local)<br/>SMTP + caixa de entrada web"]
    end

    browser -->|"HTTPS: páginas e /api"| proxy
    proxy -->|"/"| web
    proxy -->|"/api e /sanctum"| api
    browser -.->|"HTTPS: upload por PUT pré-assinado"| s3
    proxy -->|"X-Accel-Redirect: entrega de anexos"| s3
    web -->|"SSR híbrido: só GET /auth/me, listener interno 8081 do proxy, repassa o cookie"| proxy
    api --> pg
    api --> redis
    api -->|"presign, HEAD, delete"| s3
    api -->|"enfileira jobs"| redis
    worker -->|"consome filas"| redis
    worker --> pg
    worker -->|"verifica anexos"| s3
    worker -->|"SMTP"| mailpit
    sched -->|"dispara jobs e comandos"| redis
    sched --> pg
```

### 2.1 Responsabilidades

| Container | Responsável por | Não faz |
|---|---|---|
| Next.js | Interface, navegação, formulários, estado de interface, consumo da API, controle de sessão no navegador (a sessão em si vive no backend). **SSR híbrido (ADR-0013):** o servidor do Next só resolve guarda de acesso e bootstrap da sessão (`GET /auth/me` com o cookie repassado, sem devolver `Set-Cookie`); dados de negócio vêm de componentes de cliente | Regra crítica de negócio, cálculo de totais, decisão de autorização (só oculta o que a API já nega) |
| Laravel API | Regras de negócio, autenticação, autorização, multi-tenancy, persistência, validação, workflow, jobs e eventos, notificações, integrações | Renderizar telas |
| Worker | Executar jobs (envio de e-mail, verificação de anexo, limpezas). Mesmo código e imagem da API, comando diferente (`queue:work redis --queue=notifications,files,default,maintenance`). No Compose o serviço se chama `queue` | Aceitar requisições HTTP |
| Scheduler | Disparar tarefas periódicas (ver `async-cache-files.md` §2) com `schedule:work`, que avalia o agendamento a cada minuto. Uma única instância | Processar jobs |
| PostgreSQL | Fonte da verdade; contadores de numeração, idempotência, `failed_jobs` | Cache nem fila (Redis) |
| Valkey (protocolo Redis) | Filas, cache com TTL, contadores de rate limit, sessão | Dado que não possa ser perdido (idempotência e numeração ficam no PostgreSQL) |
| Storage S3 compatível (SeaweedFS local) | Bytes dos anexos, privado, chaves `companies/{company_id}/...` (BR-TEN-08) | Metadados (ficam no PostgreSQL) |
| Mailpit | Capturar e-mails no ambiente local | Entrega real |
| Proxy | TLS, cabeçalhos de segurança (NFR-SEC-07), `X-Request-Id`, roteamento `/` × `/api`, entrega de anexos por `X-Accel-Redirect` com `nosniff`, **listener interno 8081** só para `GET /api/v1/auth/me` da guarda SSR, log de acesso que redige tokens e dados pessoais | Regras de aplicação |

### 2.2 Domínio, cookies e CSRF

O frontend e a API ficam sob o **mesmo domínio registrável**, com Sanctum no modo SPA (cookie de sessão + CSRF, sem token em `localStorage`). Foi **adotada a opção A (origem única via proxy)**; a opção B fica como alternativa se o provedor não permitir roteamento por caminho.

| Opção | Como fica | Prós | Contras |
|---|---|---|---|
| **A. Origem única via proxy** **(adotada)** | `https://app.exemplo.com/` → Next.js; `https://app.exemplo.com/api` e `/sanctum` → Laravel. Local: `http://localhost:8088` com o proxy do Compose (HTTPS opcional em `https://localhost:8443`, depois de `make certs`) | Sem CORS; cookie sem `Domain` (host-only) e prefixo `__Host-` possível; CSRF mais simples; mesmo desenho local e em produção | Proxy precisa rotear por caminho; URLs de API relativas |
| B. Subdomínios | `app.exemplo.com` (Next.js) e `api.exemplo.com` (Laravel), cookie com `Domain=.exemplo.com`, CORS com lista de origens e `credentials`, `SANCTUM_STATEFUL_DOMAINS` | Deploys independentes | CORS com credenciais, cookie mais amplo, mais configuração para errar (BR-SEC-07) |

Parâmetros comuns (BR-USR-09, BR-SEC-07, NFR-SEC-06):

- Cookie de sessão: `HttpOnly`, `Secure` (exceto HTTP local), `SameSite=Lax`.
- Cookie `XSRF-TOKEN`: legível pelo JavaScript (é assim que o SPA devolve o token no cabeçalho `X-XSRF-TOKEN`), `Secure`, `SameSite=Lax`. Requisição mutável sem token → **419**.
- Em desenvolvimento, `localhost` em portas diferentes é o mesmo *site*, mas a origem única do Compose evita diferenças entre local e produção. Nada de credencial em `localStorage` ou `sessionStorage`.
- Detalhes do fluxo de login, CSRF e expiração: `auth-authz.md` §4-§7.
- O caminho da rota que emite o cookie CSRF é `/sanctum/csrf-cookie` (Sanctum 4.5; a rota do pacote foi desligada e registrada no grupo de middleware próprio). Nomes dos cookies por esquema (`__Host-` em HTTPS) e modos `auto`, `strict` e `plain`: `auth-authz.md` §6.1.

### 2.3 Fronteira de confiança

- O navegador é não confiável: preços, totais, `company_id`, status e número da ordem nunca vêm dele (BR-SEC-01, BR-SEC-09, BR-TEN-02).
- O tenant é sempre derivado da sessão autenticada (empresa ativa + vínculo ativo, BR-TEN-10), nunca de corpo, query ou cabeçalho.
- O storage só entrega bytes a quem a API autorizou: URL de envio pré-assinada de 10 min restrita à chave exata (BR-SEC-03); tipo e tamanho são exigidos na assinatura por um assinador próprio (`PutSigner`; o `aws-sdk-php` padrão não os assina) e o motor recusa divergência, e a barreira independente é o job `VerifyAttachment`, mais a entrega por endpoint da API com `X-Accel-Redirect`, autorizada a cada pedido (BR-TEN-08); a URL "portadora" de 5 min só existe no fallback do ADR-0006.

---

## 3. Componentes do backend

Organização por domínio/módulo, sem abstrações desnecessárias. Os módulos Scheduling (agenda), Quotes e Billing são evolução futura; no MVP o agendamento é `scheduled_at` + duração dentro de WorkOrders (BR-WO-23) e a permissão `schedule.manage` já vale.

### 3.1 Módulos e dependências

Seta cheia = "chama diretamente a API pública (Action/consulta) do módulo". Seta tracejada = evento de domínio (quem publica → quem escuta). A regra de dependência é verificada por teste de arquitetura (NFR-MNT-10, ADR-0014: um módulo só usa Actions, DTOs e eventos públicos de outro, não os Models dele para escrita).

```mermaid
flowchart TB
    subgraph fund["Fundação"]
        tenancy["Tenancy<br/>companies, company_counters,<br/>TenantContext, escopo global, TenantAwareJob"]
        audit["Audit<br/>audit_logs append-only"]
    end

    identity["Identity<br/>users, company_user, papéis e permissões,<br/>TenantProvisioner e RegisterCompany,<br/>login, sessão, aparelhos lembrados, senha, convites"]
    files["Files<br/>storage S3, assinador de PUT,<br/>VerifyAttachment, entrega X-Accel-Redirect"]
    customers["Customers<br/>clientes, contatos, endereços, equipamentos"]
    catalog["Catalog<br/>categorias e serviços"]
    workforce["Workforce<br/>technicians (futuro: equipes, disponibilidade)"]
    workorders["WorkOrders<br/>ordens, workflow, atribuições, histórico,<br/>comentários, anexos, materiais"]
    notifications["Notifications<br/>outbox, canais, retentativas"]
    reporting["Reporting<br/>dashboard, relatórios"]

    subgraph futuro["Evolução futura"]
        scheduling["Scheduling<br/>conflitos, bloqueios"]
        quotes["Quotes<br/>orçamentos, aprovação, pagamentos manuais"]
        billing["Billing<br/>planos, assinaturas, webhooks"]
    end

    identity --> tenancy
    files --> tenancy
    workorders --> files
    workorders --> identity
    customers --> tenancy
    catalog --> tenancy
    workforce --> identity
    workforce --> tenancy
    workorders --> customers
    workorders --> catalog
    workorders --> workforce
    workorders --> tenancy
    workorders --> audit
    customers --> audit
    identity --> audit
    reporting --> workorders
    reporting --> identity
    notifications --> tenancy
    scheduling --> workorders
    scheduling --> workforce
    quotes --> workorders
    quotes --> audit
    billing --> tenancy

    workorders -.->|"eventos de domínio"| notifications
    identity -.->|"convite criado, senha a redefinir"| notifications
    quotes -.->|"decisão registrada"| notifications
```

| Módulo | Entidades principais (modelo completo no ERD) | Regras-chave | Escopo |
|---|---|---|---|
| Tenancy | `companies`, `company_counters` (contadores por empresa); `TenantContext`, `BelongsToTenant`, escopo global, `TenantAwareJob` | BR-TEN-01..16; contexto do tenant e RLS | MVP |
| Identity | `users`, `company_user`, `roles`, `permissions`, `role_permissions` (matriz de `config/rbac.php`), `user_remember_tokens`, tokens de redefinição, `invitations`; ações `RegisterCompany` (signup atômico) e `TenantProvisioner` (semeia papéis, concessões e contador) | BR-USR-01..11; BR-PER-02/03/11; Owner único (BR-TEN-12); signup atômico (BR-TEN-11); e-mail global; resposta neutra (BR-USR-08/11) | MVP |
| Files | Sem tabela própria (a tabela de anexos é `work_order_attachments`, atrás da interface `AttachmentRepository`); `PutSigner`, `ObjectStore`, `AttachmentVerifier`, job `VerifyAttachment`, `AttachmentDelivery`, comando `storage:prepare` | BR-WO-42/43, BR-SEC-03, BR-TEN-08 | MVP |
| Customers | `customers`, `customer_contacts`, `customer_addresses`, `customer_assets` | BR-CUS-01..16; CPF/CNPJ criptografado + hash cego | MVP |
| Catalog | `service_categories`, `services` | BR-SVC-01..07 | MVP |
| Workforce | `technicians` (perfil operacional); futuro: `teams`, `team_members`, `technician_availability`, `availability_blocks` | BR-TEC-01..04 | MVP / futuro |
| WorkOrders | `work_orders`, `work_order_assignments`, `work_order_status_history`, `work_order_comments`, `work_order_attachments`, `work_order_materials`; implementa as portas `CustomerOrderGuard` (Customers) e `TechnicianOrderGuard` (Workforce) e lê o usuário e as permissões de Identity (ARQ-11) | BR-WO-*, matriz T01..T18, numeração e idempotência | MVP |
| Scheduling | `schedule_blocks`, conflitos | BR-SCH-* | futuro |
| Quotes | `quotes`, `quote_items`, `quote_approvals`, `payments` | BR-QUO-* | futuro |
| Notifications | `notifications` (outbox + log), preferências | BR-NOT-01/04..07/11/12 (MVP: convite); BR-NOT-02/03/08/09 | MVP / futuro |
| Reporting | Consultas agregadas (sem tabelas próprias no MVP) | BR-DASH-00..04; BR-DASH-05..10 | MVP / futuro |
| Billing | `plans`, `subscriptions`, `subscription_events`, `webhook_endpoints`, `webhook_deliveries` | BR-SEC-10, BR-QUO-18 | futuro |
| Audit | `audit_logs` (e `work_order_status_history`, que fica em WorkOrders) | BR-AUD-01..06 | MVP |

### 3.2 Camadas de uma requisição

Só as camadas que agregam clareza. A ordem dos passos materializa a precedência de erros (detalhes em `auth-authz.md` §10).

```mermaid
flowchart LR
    req["Requisição HTTP"] --> mw["Middleware<br/>429, sessão e 401,<br/>TenantContext"]
    mw --> bind["Route model binding<br/>escopo de tenant e visibilidade<br/>404"]
    bind --> pol["Policy ou permissão<br/>403"]
    pol --> fr["Form Request<br/>campos permitidos e formato<br/>422 de formato"]
    fr --> act["Action<br/>transação, estado, 409,<br/>validação de domínio, 422"]
    act --> model["Models Eloquent<br/>PostgreSQL"]
    act --> ev["Events<br/>afterCommit"]
    ev --> job["Jobs na fila<br/>Redis"]
    act --> res["Resource<br/>omite campos sem permissão"]
    res --> resp["Resposta JSON"]
```

| Camada | Papel | Regra de projeto |
|---|---|---|
| Controller | Fino: recebe, chama uma Action, devolve Resource | Sem regra de negócio |
| Form Request | `authorize()` delega à Policy; `rules()` só com campos permitidos (BR-SEC-01) | Nunca aceita `company_id`, `status`, `number`, totais, `*_at` (NFR-SEC-04). Nas transições, a validação dos campos específicos da ação acontece na Action **depois** da checagem de estado, para que 409 preceda 422 |
| Policy | Autorização por permissão + propriedade (próprias do Technician); sempre confere `company_id` do recurso (BR-TEN-03) | Negar por padrão (BR-PER-01) |
| Action | Um caso de uso por classe (`CreateWorkOrder`, `TransitionWorkOrder`, `AssignTechnician`...). Dona da transação, do `SELECT ... FOR UPDATE`, do evento de histórico e do outbox (BR-AUD-01, BR-NOT-04) | Falha em qualquer passo desfaz tudo (NFR-REL-03) |
| Resource | Serialização por papel: omite `unit_cost`, `reference_price`, totais, CPF/CNPJ em claro quando não permitidos (BR-PER-06/07, BR-CUS-09) | Omitir o campo, não só escondê-lo na UI |
| Events/Listeners | Domínio publica fato; Audit grava de forma **síncrona na mesma transação**; Notifications só registra no outbox (também na transação) e despacha o job após o commit | Listener de fila nunca decide regra |
| Jobs | Trabalho assíncrono idempotente, com `company_id` no payload (BR-TEN-07, BR-SEC-08) | Ver `async-cache-files.md` §1 |
| Enums/Value Objects | Status da ordem e matriz de transições em um único lugar; dinheiro em decimal exato | Matriz testada por parametrização dos 64 pares (BR-WO-T00) |

As pastas por módulo ficam em `app/Modules/<Modulo>` (ADR-0014).

---

## 4. Componentes do frontend

Organização por funcionalidade, separando componentes genéricos de interface dos de domínio. Base visual: padrões do Polaris com implementação própria em Radix/shadcn + Tailwind + Lucide. Só tema claro no MVP.

```mermaid
flowchart TB
    subgraph rotas["app/ (rotas Next.js, camada fina)"]
        pub["(public): login, cadastro, convite, senha"]
        priv["(app): dashboard, ordens, clientes, técnicos, serviços, configurações"]
        portal["(portal) futuro: solicitações, orçamentos"]
    end

    subgraph features["features/ (módulos de funcionalidade)"]
        f_auth["auth"]
        f_acc["account"]
        f_shell["shell"]
        f_on["onboarding"]
        f_dash["dashboard"]
        f_cust["customers"]
        f_wo["work-orders"]
        f_tech["workforce"]
        f_svc["catalog"]
        f_set["company, users, invite"]
        f_sys["system-status"]
    end

    subgraph shared["shared/ (sem conhecimento de domínio)"]
        ui["ui: primitives Radix/shadcn<br/>Button, Dialog, Table, Form..."]
        patterns["patterns: PageHeader, DataTable, EmptyState,<br/>ErrorState, ConfirmDialog, StatusBadge"]
        apic["api-client: fetch, CSRF, erros, tipos do OpenAPI"]
        sess["session: usuário, empresa, permissões, expiração"]
        i18n["i18n: catálogo pt-BR"]
        fmt["format: data no fuso da empresa, moeda, máscaras"]
    end

    rotas --> features
    features --> shared
    f_cust --> f_wo
    f_tech --> f_wo
```

| Tema | Decisão de projeto |
|---|---|
| **Módulos** | Uma pasta por funcionalidade: `auth`, `account`, `shell`, `onboarding`, `dashboard`, `customers`, `work-orders`, `workforce`, `catalog`, `company`, `users`, `invite`, `system-status`. Cada módulo expõe só um `index` público; um módulo só importa de outro pelo `index` (por exemplo, `customers` e `workforce` usam componentes de `work-orders`). Regra verificada por lint de fronteira (ESLint com `no-restricted-imports`; `shared` não importa `features`, e uma feature só é importada pelo `index`). Agenda, relatórios, portal do cliente e cobrança são evolução futura. |
| **UI genérica × domínio** | `shared/ui` e `shared/patterns` não importam nada de `features/`. Componentes de domínio (`WorkOrderStatusBadge`, `TransitionDialog`, `CustomerPicker`) vivem na feature e compõem `shared`. Primitives de Radix/shadcn ficam no repositório; tokens do design system são a fonte única das variáveis CSS. |
| **Cliente de API** | Um único cliente em `shared/api-client` (mais `server.ts`, só para a guarda e o bootstrap no servidor): `credentials: same-origin`, busca o cookie CSRF antes da primeira mutação e reenvia `X-XSRF-TOKEN`; trata 419 (renova CSRF e repete uma vez), 401 (vai ao login com retorno à página), 429 (aviso com `Retry-After` sem perder o formulário), 409 (aviso "Recarregar"), 422 (erros por campo), 404/403 (páginas SCR-23/SCR-24). Envia `Idempotency-Key` na criação de ordem e a **reutiliza** em reenvio. Tipos gerados do OpenAPI com `openapi-typescript` 7.13.0 (`schema.d.ts` versionado; a CI falha se o contrato mudou sem regerar), sem `openapi-fetch`. |
| **Estado** | Estado de servidor em uma biblioteca de cache de consultas (TanStack Query 5.108.9, ADR-0013, usado de forma enxuta: o `me` da sessão e o estado de envio dos formulários), chaves incluindo a empresa ativa para não misturar dados ao trocar de empresa. Filtros e paginação das listas na URL. Estado de interface local ao componente. Sem store global de domínio. |
| **Formulários** | React Hook Form 7.94.0 com Zod 4.6.7; a validação do cliente é conveniência e espelha a do servidor, que prevalece. Mensagens vêm do catálogo i18n (NFR-USA-02/04). Perda de rede preserva o texto digitado. |
| **Sessão** | A sessão vive no cookie `HttpOnly`; o navegador não vê token. Após login, `GET /auth/me` entrega usuário, empresa ativa, papel, lista de permissões e instantes de expiração; `shared/session` mantém isso em memória. **SSR híbrido (ADR-0013):** o servidor do Next só faz a guarda de acesso das páginas protegidas e o bootstrap da sessão (`GET /auth/me`, cookie repassado por rede interna, **nunca** devolvendo `Set-Cookie`), para evitar "flash" de conteúdo; listas e detalhes de negócio são buscados por componentes de cliente com a biblioteca de cache de consultas. A chamada vai pelo listener interno 8081 do Nginx, o resultado segue ao layout em um cabeçalho de requisição **assinado com HMAC** (chave gerada a cada partida do `web`) e o redirecionamento usa as origens públicas configuradas, nunca o `Host`. O aviso de sessão (NFR-A11Y-08) usa os instantes de expiração e **não** consulta a API por polling (consultar renovaria a inatividade; ver `auth-authz.md` §6). |
| **Permissões na UI** | Um `can('work_orders.assign')` esconde ou desabilita ações; **não é controle** (BR-PER-01). A API segue sendo a barreira. Teste de permissões na UI não substitui o do backend. |
| **Datas e moeda** | Instantes chegam em UTC e são exibidos no fuso da empresa (NFR-A11Y-07); o front nunca calcula totais nem prazo "atrasado" (BR-WO-14 vem calculado do backend). |
| **Acessibilidade e estados** | Toda tela de dados implementa loading, vazio e erro (NFR-USA-01); foco devolvido ao gatilho ao fechar diálogos; ver NFR-A11Y-01..08. |

---

## 5. Diagrama de deploy

Dois cenários: **local** (Docker Compose, reprodutível em máquina limpa, NFR-PORT-01) e **alvo de produção genérico**. O provedor e o custo de produção não são escolhidos aqui (ADR-0008).

### 5.1 Local (Docker Compose)

Definido em `docker-compose.yml` (projeto `serviceflow`, nomes de contêiner com o prefixo `serviceflow-`). O diagrama mostra os serviços reais.

```mermaid
flowchart TB
    dev["Navegador do desenvolvedor"]

    subgraph compose["Docker Compose (uma máquina, rede 172.30.123.0/24)"]
        proxy["proxy<br/>Nginx<br/>:8088 HTTP, :8443 HTTPS opcional<br/>:8081 listener interno (não publicado)"]
        web["web<br/>Next.js dev<br/>:3000 interno, :3100 só dev"]
        api["api<br/>Laravel PHP-FPM<br/>:9000 interno"]
        queue["queue<br/>php artisan queue:work"]
        sched["scheduler<br/>php artisan schedule:work"]
        pg[("postgres<br/>volume postgres-data<br/>:5452 no host")]
        valkey[("valkey<br/>AOF, noeviction<br/>:6391 no host")]
        storage[("storage<br/>SeaweedFS 4.58, weed mini<br/>volume storage-data, S3 :8334 no host")]
        mailpit["mailpit<br/>SMTP :1026, UI :8026"]
        tools["api-tools (perfil tools)<br/>migrations, seed e testes<br/>só sob demanda"]
    end

    dev -->|"http://localhost:8088"| proxy
    dev -.->|"PUT pré-assinado: http://localhost:8334"| storage
    dev -.->|"UI de e-mails: :8026"| mailpit
    proxy --> web
    proxy --> api
    web -->|"GET /auth/me pelo listener 8081"| proxy
    api --> pg
    api --> valkey
    api -->|"endpoint interno storage:8333"| storage
    proxy -->|"X-Accel-Redirect: entrega de anexos"| storage
    queue --> pg
    queue --> valkey
    queue --> storage
    queue --> mailpit
    sched --> valkey
    tools --> pg
```

Pontos de atenção do local:

- Serviços do Compose: `proxy`, `web`, `api`, `queue` (o worker), `scheduler`, `postgres`, `valkey`, `storage`, `mailpit` e, sob o perfil `tools` (nunca sobe com `make up`), `api-tools`. **Não existe `storage-init`**: os dois buckets (`serviceflow` e `serviceflow-test`) são criados na partida do motor (`-bucket`) e a política de CORS (só `PUT`) é aplicada por `make storage-prepare` (`php artisan storage:prepare`, idempotente, chamado também por `make up`). Health checks em todos; volumes persistentes; `.env.example` completo sem segredos reais; migration, seed, teste, lint e build documentados em [`../development.md`](../development.md). Portas do host, todas em `127.0.0.1`: 8088, 8443, 3100, 5452, 6391, 8334, 1026 e 8026.
- **Credenciais por serviço:** `api`, `queue` e `scheduler` recebem uma lista explícita de variáveis de runtime (sem `env_file`), só com a credencial do `sf_app`; `web` não recebe nenhum segredo (só `API_INTERNAL_URL`, `WEB_PUBLIC_ORIGINS` e a chave de assinatura do cabeçalho de sessão, gerada a cada partida); as credenciais de dono, de manutenção e do superusuário só existem em `api-tools` e no `postgres`.
- **Envio ao storage (PUT pré-assinado):** a URL pré-assinada é usada pelo navegador, então o host assinado é o público (`http://localhost:8334`, `STORAGE_PUBLIC_ENDPOINT`), enquanto a API e o worker falam com `storage:8333`. O envio **vai direto à porta 8334 e não passa pelo Nginx**; por isso o bucket tem CORS de `PUT` para `http://localhost:8088` e `https://localhost:8443`. *Path-style* confirmado. O assinador próprio (`PutSigner`) assina `content-type` e `content-length`, e o SeaweedFS recusa divergência com `403 SignatureDoesNotMatch`.
- **Entrega pelo proxy:** o download e o logotipo passam pelo endpoint da API, que autoriza e responde com `X-Accel-Redirect` para a `location /_storage/` **`internal`** do Nginx; o Nginx busca o objeto no storage com o `Host` interno (`storage:8333`) usando um GET pré-assinado de 30 s que viaja só dentro do cabeçalho (o Nginx não calcula SigV4), não repassa nenhum cabeçalho nem corpo do cliente e **impõe** `Content-Type` igual ao gravado no banco, `Content-Disposition: attachment` fora de imagem, `X-Content-Type-Options: nosniff` e `Content-Security-Policy: sandbox`. Vale em HTTP e HTTPS; o fallback do ADR-0006 não é usado. A rota de prova, ligada por `FILES_POC_ROUTES`, nunca fica ativa em produção.
- Mesma imagem para `api`, `queue`, `scheduler` e `api-tools`; só o comando muda.
- Valkey (serviço `valkey`, imagem `valkey/valkey:8-alpine`) com persistência (AOF), `noeviction` e 16 bancos lógicos, mesmo local, para a fila sobreviver a reinício.
- O guia de desenvolvimento é [`../development.md`](../development.md), escrito para Linux (Docker 28, Compose 2.36); o uso em Windows (Docker Desktop/WSL2) não é coberto (NFR-PORT-01).

### 5.2 Alvo de produção (genérico, sem provedor)

```mermaid
flowchart TB
    users["Usuários<br/>navegadores"]

    subgraph edge["Borda"]
        lb["Proxy reverso com TLS (HTTPS)<br/>certificado gerenciado<br/>cabeçalhos de segurança"]
    end

    subgraph runtime["Aplicação (containers, sem orquestrador pesado)"]
        web["web: Next.js"]
        api["api: Laravel<br/>(1 ou mais instâncias)"]
        worker["worker: queue:work<br/>(1 ou mais)"]
        sched["scheduler<br/>(exatamente 1)"]
    end

    subgraph managed["Serviços de dados"]
        pg[("PostgreSQL gerenciado ou hospedado<br/>backup diário, restauração testada")]
        redis[("Valkey (protocolo Redis)<br/>persistência para a fila")]
        obj[("Storage S3-compatível<br/>bucket privado, versionamento ou cópia")]
    end

    subgraph ops["Operação"]
        smtp["Provedor de e-mail transacional"]
        logs["Logs estruturados centralizados"]
        track["Error tracking"]
        ci["GitHub Actions: CI e CD<br/>staging após merge, produção com aprovação"]
        bkp["Backup do PostgreSQL e dos arquivos<br/>destino fora do host"]
    end

    users -->|"HTTPS"| lb
    lb --> web
    lb --> api
    users -.->|"PUT pré-assinado (envio)"| obj
    lb -.->|"X-Accel-Redirect (entrega)"| obj
    web --> api
    api --> pg
    api --> redis
    api --> obj
    worker --> pg
    worker --> redis
    worker --> obj
    worker --> smtp
    sched --> redis
    pg --> bkp
    obj --> bkp
    api -.-> logs
    worker -.-> logs
    api -.-> track
    ci -.->|"deploy, migrations, health check"| runtime
```

- Ambientes: local, staging/demo e produção. Staging reaproveita o desenho com menos recursos.
- O deploy deve ser simples e proporcional: sem Kubernetes. A forma de hospedar (VPS com Compose, PaaS etc.) não é definida aqui.
- O `scheduler` (`schedule:work`, que dispara a cada minuto) deve ter **uma só instância** (ou usar bloqueio no Valkey com `onOneServer`) para não duplicar tarefas.
- Migrations em produção: nunca destrutivas e automáticas (NFR-REL-10); health check pós-deploy (NFR-DEP-04); rollback documentado (NFR-DEP-05).
- Sem alta disponibilidade, sem multi-região, sem PITR na v1 (NFR §11): RPO alvo 24 h, RTO alvo 2 h, ambos **alvos a medir** (NFR-REL-07/08).
- Após cada deploy, reiniciar os workers (`queue:restart`) para que o código novo e o estado em memória sejam recarregados.

---

## 6. Rastreabilidade resumida

| Elemento | Origem |
|---|---|
| Monólito modular, sem microserviços | ADR-0001 |
| Sanctum SPA, cookie + CSRF, mesmo domínio | BR-USR-09, BR-SEC-07, NFR-SEC-06 |
| Banco compartilhado + `company_id` + escopo global + Policies + testes | BR-TEN-01..16 |
| PostgreSQL, Redis-compatível (Valkey), storage S3 compatível (SeaweedFS local) | ADR-0004, ADR-0006 |
| Mailpit local, provedor real depois, modo `log` identificado | BR-NOT-11 |
| Jobs de manutenção e convite dependem de fila | ADR-0005 |
| Envio por PUT pré-assinado, entrega pelo endpoint da API com `X-Accel-Redirect` | BR-WO-42, BR-SEC-03 |
| Origem única via proxy, sessão em Redis | ADR-0003 |
| RLS do PostgreSQL com três papéis | ADR-0002 |
| SSR híbrido no frontend | ADR-0013 |
| UI Radix/shadcn + Tailwind + Lucide, base Polaris | ADR-0013 |
| Provedor de deploy adiado | ADR-0008 |
| Error tracking adiado | ADR-0017 |
