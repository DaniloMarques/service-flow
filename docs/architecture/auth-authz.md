# Autenticação e autorização: ServiceFlow

> Autenticação, sessão, CSRF, permissões, precedência de erros, limites de taxa e política de senhas (BR-USR, BR-TEN, BR-PER, BR-SEC; NFR-SEC). Complementa [`sequences.md`](sequences.md) (fluxo de login em sequência) e [`system-design.md`](system-design.md).

## 1. Princípios

1. Autenticação por **sessão em cookie** (Sanctum SPA) com CSRF; sem token em `localStorage` (BR-SEC-07). Tokens pessoais do Sanctum só se surgir integração externa, com escopos documentados (não há caso de uso, nada é emitido).
2. O **tenant vem só do contexto autenticado** (empresa ativa + vínculo ativo), nunca do corpo, da query ou de cabeçalho (BR-TEN-02).
3. **Negar por padrão:** toda rota `/api/v1` precisa de autenticação e autorização declaradas, exceto a lista explícita de rotas públicas (BR-PER-01).
4. **Defesa em camadas** (BR-TEN-03): escopo global de tenant, Policies e testes de isolamento. O escopo global nunca é a única barreira.
5. A UI esconde o que a API nega, mas a API decide.

Rotas públicas (lista fechada, testada por auditoria de rotas): `GET csrf-cookie`, `POST auth/login`, `POST auth/register-company`, `POST auth/forgot-password`, `POST auth/reset-password`, `GET invitations/{token}` (validação), `POST invitations/{token}/accept`, health checks mínimos.

---

## 2. Cadastro de empresa (BR-TEN-11)

```mermaid
sequenceDiagram
    autonumber
    participant Nav as Navegador
    participant API as Laravel API
    participant PG as PostgreSQL

    Nav->>API: POST /api/v1/auth/register-company (empresa, nome, e-mail, senha)
    Note over API: Limiter 5 cadastros/h por IP (BR-SEC-02). 429 antes de tudo.
    API->>API: valida formato, política de senha (seção 13), e-mail único global
    alt e-mail já cadastrado ou senha recusada
        API-->>Nav: 422 (enumeração é risco aceito)
    end
    API->>PG: BEGIN
    API->>PG: INSERT companies (fuso e moeda padrão, idioma)
    API->>PG: INSERT users (senha com hash do framework)
    API->>PG: semeia os 5 papéis da empresa e role_permissions a partir da matriz versionada
    API->>PG: INSERT company_user (papel Owner, ativo)
    API->>PG: cria contadores da empresa (ordens)
    API->>PG: COMMIT
    API->>API: inicia sessão (regenera ID) com empresa ativa
    API-->>Nav: 201 e redirecionamento ao onboarding (SCR-06)
```

- Falha em qualquer etapa desfaz tudo (BR-TEN-11).
- A matriz de permissões fica em um arquivo de configuração versionado; o seeder e o teste de paridade leem o mesmo arquivo (BR-PER-03).
- Permissões de evolução futura existem no catálogo, mas não são concedidas antes de a funcionalidade existir (BR-PER-11).
- **Limitação:** não há **verificação do e-mail** no cadastro. Como o e-mail é único global e o cadastro com e-mail existente é rejeitado (BR-USR-01), alguém pode registrar o e-mail de terceiros e impedi-lo de criar a própria conta. Em demonstração com dados fictícios o risco é baixo; a verificação de e-mail é evolução futura, recomendada antes de um deploy público.

---

## 3. Convite e aceite (BR-USR-02/03/11)

```mermaid
flowchart TD
    A["POST /invitations (users.manage)"] --> B{"Papel permitido ao convidante?"}
    B -->|"403"| X["Recusa"]
    B -->|"sim"| C{"Já é membro ativo desta empresa?"}
    C -->|"409"| X
    C -->|"não"| D["Cria convite: token só como hash, 7 dias, invalida o anterior"]
    D --> E["Resposta neutra 201: idêntica para e-mail novo, existente ou de outra empresa"]
    D --> F["E-mail assíncrono (sequences.md seção 4)"]
    F --> G["Convidado abre o link"]
    G --> H{"Token válido?"}
    H -->|"inexistente, malformado, expirado, usado ou substituído (410 invitation_invalid)"| I["Mensagem: peça novo convite"]
    H -->|"válido, conta nova"| J["Informa nome e define senha (política da seção 13)"]
    H -->|"válido, conta existente"| K["Informa a senha atual no próprio aceite, sem login prévio"]
    K --> L{"Vínculo ativo em outra empresa? (UI v1)"}
    L -->|"sim"| M["Recusa visível só ao dono do e-mail, sem criar vínculo"]
    L -->|"não"| N["Cria company_user com o papel do convite"]
    J --> N
    N --> O["Sessão com a empresa ativa e destino por papel"]
```

Regras de implementação:

- **Token:** 32 bytes aleatórios criptograficamente seguros, armazenado só como hash, uso único, validade 7 dias. Reenviar invalida o anterior (BR-USR-02).
- **Resposta neutra (BR-USR-11):** mesmo status, corpo e tempo para e-mail sem conta ou com conta/vínculo em outra empresa. O trabalho síncrono é idêntico nos dois casos (grava convite e outbox); a diferença só aparece no conteúdo do e-mail e no aceite, para o dono do e-mail. Teste de feature compara as duas respostas.
- **Conflito só no aceite:** o convidante vê "pendente" ou "expirado" (BR-USR-11). Convidar membro ativo da própria empresa é `409` (dado da própria empresa).
- **Aceite de conta existente** exige provar a posse da conta com a senha atual, enviada na mesma chamada de aceite (`POST /invitations/{token}/accept`, sem login prévio), e não redefine a senha. Senha errada: `422 invalid_credentials`. Aceite rate-limited a 10/min por IP (BR-SEC-02).
- **Token inválido** (inexistente, malformado, expirado, usado ou substituído): sempre `410 invitation_invalid`, sem distinguir os casos (BR-USR-02), para não permitir sondagem.
- **Limites de papel (BR-USR-03):** Owner convida Administrator, Dispatcher, Technician; Administrator convida Dispatcher e Technician; ninguém convida Owner; Customer só numa versão futura (BR-USR-04). Customer exige `customer_id`.
- Convites expirados ou aceitos há mais de 30 dias são apagados fisicamente por job (BR-USR-05; `async-cache-files.md` §2).
- O token em claro nunca é logado nem vai na linha `notifications` (`sequences.md`).
- **Ameaça considerada:** `GET /invitations/{token}` devolve `account_exists` a quem tem o token; como o token prova a posse do e-mail, o risco é aceitável.

---

## 4. Login

Diagrama completo em [`sequences.md` §1.1](sequences.md). Resumo das decisões:

| Aspecto | Decisão |
|---|---|
| Sequência | `GET csrf-cookie`, depois `POST auth/login`; cookie de sessão emitido pelo Laravel (guard `web` com Sanctum no modo SPA) |
| Anti fixação | O ID da sessão e o token CSRF são regenerados no login e no reingresso (`SessionManager::open`) |
| Resposta de erro | Credencial inválida, e-mail inexistente e usuário sem vínculo ativo devolvem a **mesma** resposta e tempo comparável (BR-USR-08). Quando o e-mail não existe, confere-se um hash fictício, feito uma vez e compartilhado entre os processos pelo cache. Código HTTP: `422 invalid_credentials` |
| Limites | 5/min por e-mail+IP, 20/min por IP, atraso de 15 min após 10 falhas em 15 min (BR-SEC-02) |
| Destino pós-login | Owner, Administrator, Dispatcher: dashboard (SCR-07). Technician: minhas ordens (SCR-12) |
| Registro | Eventos de autenticação (sucesso, falha, logout, troca de senha) **não** vão para `audit_logs`, só para **logs estruturados**, com `user_id` (quando existe), `request_id` e IP, nunca e-mail nem senha, retidos por 90 dias (BR-SEC-04, BR-SEC-12). O IP e o user agent de BR-AUD-03 ficam em `audit_log_client_data` (purge de 90 dias) nos eventos que entram em `audit_logs`; o evento `customer.document_revealed` e a decisão de orçamento (`quote_approvals`, BR-SEC-13) são evolução futura |
| Hash de senha | **Argon2id** (o bcrypt trunca a 72 bytes e o contrato aceita 128 caracteres), parâmetros padrão do Laravel (64 MiB, 4 passadas; ajustáveis por `ARGON_*`); hashes de outro algoritmo ainda conferem e são refeitos no login seguinte. Nunca texto (NFR-SEC-15) |
| 2FA | Recomendado para Owner/Administrator, não obrigatório na v1 (BR-SEC-11) |

---

## 5. Recuperação de senha (BR-USR-07/08)

```mermaid
sequenceDiagram
    autonumber
    participant Nav as Navegador
    participant API as Laravel API
    participant PG as PostgreSQL
    participant Q as Fila (notifications)

    Nav->>API: POST /auth/forgot-password (email)
    Note over API: Limiter 3/h por e-mail e 10/h por IP
    API->>Q: um job com user_id (ou nulo) e request_id, sempre o mesmo trabalho síncrono
    Q->>PG: no worker, se o e-mail existe: cria o token (hash, validade 1 h) e envia o e-mail
    API-->>Nav: 202 resposta idêntica para e-mail existente ou não
    Nav->>API: POST /auth/reset-password (token, email, nova senha)
    API->>API: valida token (1 h, uso único) e política de senha
    alt token inválido, expirado ou usado
        API-->>Nav: 422 reset_token_invalid (mesma resposta para token inválido e e-mail inexistente, volta a SCR-03)
    end
    API->>PG: atualiza o hash da senha e password_changed_at
    API->>PG: apaga todos os tokens de aparelho (user_remember_tokens)
    API->>API: as demais sessões deixam de coincidir com a impressão da senha
    API-->>Nav: 200 (volta ao login)
```

- Vale para usuários com vínculo em qualquer empresa (a identidade é global). Usuário sem vínculo ativo redefine a senha, mas continua sem poder entrar (login recusa).
- **Encerrar as demais sessões:** cada sessão guarda uma **impressão da senha** (HMAC-SHA256 do hash atual com a `APP_KEY`); a troca ou a redefinição muda o hash, e as outras sessões passam a responder `401 session_revoked` na requisição seguinte, sem enumerar sessões. A sessão em uso na **troca logado** recebe a impressão nova, novos IDs de sessão e de CSRF; a **redefinição não abre sessão** (volta ao login). Em ambos os casos **todos** os tokens de aparelho "lembrar-me" da conta são apagados (inclusive o do aparelho em uso, na troca) e o cookie de lembrar é expirado (BR-USR-07).
- Tokens de redefinição expirados são limpos pelo comando agendado diário `auth:clear-resets` (o do Laravel); os tokens de aparelho vencidos, por `auth:prune-remember-tokens`.
- **Enumeração (BR-USR-08):** o broker de senha do Laravel distingue usuário inexistente de token inválido; a API deve **mapear os dois para o mesmo `422 reset_token_invalid`**. Em `forgot-password` o trabalho síncrono **é o mesmo** para e-mail existente ou não: uma consulta de conta e um despacho; o token é **criado dentro do worker** (`SendPasswordResetMail`, fila `notifications`), então não passa por payload nem por log, e o job com `user_id` nulo não faz nada. Limites: 3/h por e-mail e 10/h por IP no `forgot-password`; 10/h por IP no `reset-password`, além do `api-anonymous` (60/min).
- **Sem tenant (exceção explícita):** a conta é global, então o job `SendPasswordResetMail` e a limpeza de tokens não têm `company_id`; ficam na lista fechada de jobs "sem tenant" (`async-cache-files.md` §1.2, `multi-tenancy.md` §5.2).

---

## 6. Sessão (BR-USR-09)

| Parâmetro | Valor | Origem | Implementação |
|---|---|---|---|
| Inatividade | 2 h | BR-USR-09 | A sessão vive no Valkey (banco lógico de sessão) com TTL de 120 min (`SESSION_LIFETIME`), renovado a cada requisição autenticada |
| Limite absoluto | 12 h desde o login (30 dias da **emissão** com "lembrar-me") | BR-USR-09 | Um **instante** gravado na sessão (`absolute_expires_at`), não um relógio recalculado: 12 h do login, ou o `expires_at` do token de aparelho. O middleware `EnforceSessionLimits` compara a cada requisição; ao vencer, encerra a sessão e responde `401 session_expired`. "Continuar conectado" **não** renova este limite |
| "Lembrar-me" | Estende a sessão até 30 dias da emissão do token; sem ele vale o limite de 12 h | BR-USR-09 | **Mecanismo no servidor, por aparelho**, no lugar do recaller do Laravel: tabela global `user_remember_tokens` (`data-model.md` §7.26) com `issued_at` e `expires_at` (`CHECK` de 30 dias no banco). Ver "Reingresso" abaixo |
| Aviso | 2 min antes do fim | NFR-A11Y-08 | Temporizador no cliente com `idle_expires_at`, `absolute_expires_at` e `remember`, que vêm no login, em `GET /auth/me`, em `POST /auth/session/keep-alive` e nos cabeçalhos `X-Session-*` (seção 6.1). Botão "Continuar conectado" só na inatividade; perto do limite absoluto só pede para salvar e entrar de novo. Com "lembrar-me" o padrão é não avisar por inatividade, só perto do limite absoluto (constante `SESSION_WARNING.rememberMe`) |
| Keep-alive | `POST /auth/session/keep-alive` | BR-USR-09 | Renova só a inatividade |
| Armazenamento | Valkey (driver de sessão) | ADR-0003 | TTL nativo; perder o Valkey desloga todos, sem perda de dados. Chaves da sessão: `active_company_id`, `auth_started_at`, `absolute_expires_at`, `remember`, `remember_token_id`, `password_fingerprint` |
| Vínculo ativo | Reavaliado em **toda** requisição | BR-TEN-10, BR-USR-06 | Consulta por chave primária composta de `company_user` no middleware `tenant`; desativação vale na hora (`401 session_revoked`, e a sessão é encerrada) sem varrer sessões. Nada de cache entre requisições para esta checagem |

### 6.1 Cookies, nomes por esquema e cabeçalhos `X-Session-*`

- **Cookies** (`CookiePolicy`): `SESSION_COOKIE_MODE=auto` (padrão local): em **HTTPS** o cookie de sessão é `__Host-serviceflow_session` e o de "lembrar-me" `__Host-serviceflow_remember`, ambos `Secure`; em **HTTP local** (porta 8088) os nomes são `serviceflow_session` e `serviceflow_remember`, sem `Secure` (o navegador recusa `__Host-` sem `Secure`, então o prefixo acompanha o esquema da requisição). `strict` (produção, só HTTPS) força prefixo e `Secure`; `plain` nunca usa o prefixo (**fallback documentado** se um cliente ou provedor recusar `__Host-`). Todos têm `Path=/`, nenhum tem `Domain` (condições do `__Host-`), `HttpOnly` (exceto `XSRF-TOKEN`, que o JavaScript lê) e `SameSite=Lax`. Verificado em um Chromium real por `make verify-auth-browser`.
- **O cookie de sessão dura 30 dias** (`SESSION_COOKIE_LIFETIME`, 43200 min), bem mais que o TTL de 2 h da sessão no servidor, de propósito: uma requisição depois das 2 h ainda traz o cookie, e o servidor distingue `session_expired` (cookie presente, sessão sumida) de `unauthenticated` (nunca entrou ou o navegador descartou o cookie). O cookie vale um ID de 40 caracteres aleatórios, cifrado.
- **Cabeçalhos** `X-Session-Idle-Expires-At` e `X-Session-Absolute-Expires-At` (RFC 3339 UTC): o middleware `AttachSessionHeaders` os põe em **toda resposta cuja requisição tem usuário autenticado na sessão**, sem filtrar por rota nem por status (junto de `Cache-Control: no-store, private`), e portanto não aparecem na resposta que encerra a sessão (logout, `401`). O instante de inatividade se move a cada requisição; o absoluto nunca. O corpo de `GET /auth/me` e do login traz os mesmos dois instantes mais `remember`.

### 6.2 Reingresso por aparelho lembrado

- Sem usuário na sessão e com o cookie de lembrar presente, `RestoreRememberedSession` procura o token pelo `id` (UUID), compara o SHA-256 do segredo em tempo constante e confere `expires_at`. Válido e com vínculo ativo: abre **nova sessão** (IDs de sessão e CSRF regenerados) cujo `auth_started_at` é o `issued_at` do token e cujo limite absoluto é o `expires_at` dele: **os 30 dias nunca se renovam** por voltar. Token vencido: `session_expired`; token desconhecido (revogado) ou conta sem vínculo ativo (a linha é apagada): `session_revoked`. O cookie de lembrar inválido é expirado na resposta.
- **Sem rotação do segredo a cada uso** (evita corrida entre requisições paralelas do navegador); o segredo troca por novo login. Risco aceito e mitigado por `HttpOnly`, `Secure` e vida de 30 dias.
- Logout apaga só a linha do aparelho; troca ou redefinição de senha apaga todas as linhas da conta; até 10 aparelhos por usuário (os mais antigos saem); linhas vencidas ficam 7 dias e depois saem por `auth:prune-remember-tokens`, para que "vencido" e "revogado" sigam distintos.
- Desativar o vínculo derruba a sessão (BR-USR-06) e o reingresso também exige vínculo ativo; a ação de desativar também apaga os tokens de aparelho da conta.

Pontos delicados:

- **Não consultar a API em polling** para saber quanto falta: qualquer requisição autenticada renova a inatividade. O cliente usa os instantes já recebidos. Pelo mesmo motivo o `GET /auth/me` da guarda SSR renova a inatividade a cada navegação.
- Sem "lembrar-me" valem 2 h de inatividade e 12 h absolutas; com "lembrar-me" a sessão é restabelecida pelo token de aparelho por até 30 dias da emissão (limite absoluto de 30 dias nessa sessão). Exigir reautenticação recente nas ações de maior risco (trocar senha, alterar papéis, convidar) é evolução futura.
- Troca de senha encerra as demais sessões (BR-USR-07) pela impressão da senha (seção 5). Desativar o vínculo derruba a sessão na empresa (BR-USR-06).
- **Mutação depois que o servidor perdeu a sessão responde `419`, não `401`:** a precedência 429, 419, 401 faz o token CSRF, que não confere com a sessão nova, vir antes da autenticação. O cliente renova o cookie CSRF e repete uma vez, e a repetição recebe `401 unauthenticated` (o `session_expired` é respondido uma vez por cookie); dentro do shell, o cliente trata esse `unauthenticated` como sessão expirada.
- Cookies: `HttpOnly`, `Secure`, `SameSite=Lax` (BR-USR-09); o prefixo `__Host-` é usado **em HTTPS** (seção 6.1).

---

## 7. CSRF, CORS e cabeçalhos

| Item | Decisão | Fonte |
|---|---|---|
| CSRF | Modo SPA do Sanctum: o cliente obtém o cookie `XSRF-TOKEN` antes da primeira mutação e o envia em `X-XSRF-TOKEN`. Sem token ou token inválido: `419`. Usa um grupo de middleware `stateful` próprio (sessão e CSRF valem sempre, sem depender de `Origin`/`Referer`; a regra do Sanctum entra como `EnsureTrustedOrigin`: origem declarada fora da lista de domínios também é `419`). O Laravel 13 (`PreventRequestForgery`) também aceita `Sec-Fetch-Site: same-origin`, declarado pelo navegador; clientes que não são navegador seguem obrigados ao token | BR-SEC-07 |
| Renovação | O cliente de API trata `419` renovando o cookie e repetindo **uma** vez | system-design.md §4 |
| CORS | Origem única: sem CORS. Com subdomínios: lista de origens permitidas e credenciais; origem fora da lista não recebe cabeçalhos permissivos | BR-SEC-07 |
| Troca de empresa e login | Regenerar token CSRF e ID da sessão | boas práticas |
| Cabeçalhos | Definidos no proxy (`infra/nginx/snippets/app.conf`): `X-Content-Type-Options: nosniff`, `Referrer-Policy: same-origin` e `X-Frame-Options: DENY` em toda resposta, mais `X-Request-Id`; na entrega de anexos também `Content-Security-Policy: sandbox`. CSP (report-only), `frame-ancestors` e HSTS são evolução futura, para quando houver domínio e TLS reais. O Next.js não anuncia `X-Powered-By` | NFR-SEC-07 |
| Cache | Respostas autenticadas da API com `Cache-Control: no-store, private` (`AttachSessionHeaders`) | BR-TEN-09 |

---

## 8. Troca de empresa ativa

O modelo e a sessão já suportam vários vínculos (BR-TEN-10), mas a **UI da v1 opera com uma empresa** e não tem seletor.

- **Sessão:** guarda `active_company_id`, sempre validado contra vínculo ativo a cada requisição. É a interface `ActiveCompanyResolver` (módulo Identity) ligada a `SessionActiveCompanyResolver`, que lê `active_company_id` da sessão; o middleware `tenant` (`ApplyTenantContext`) a usa e **relê o vínculo em `company_user` a cada requisição**: sem vínculo ativo a sessão termina na hora (`401 session_revoked`) e o contexto do banco é limpo. `company_id` em cabeçalho, query ou corpo nunca escolhe o tenant (ISO-19).
- **Login com vários vínculos ativos** (não ocorre na UI da v1): o desenho previa o último acesso, que exigiria um valor guardado que a v1 não tem. Vale o único vínculo ativo e, com vários, **o mais recente por `joined_at`**, tanto no login quanto no reingresso por aparelho lembrado (`AccountDirectory::defaultCompanyId`).
- **Endpoint `POST /auth/active-company`** (`company_id`): evolução futura, **não exposto na v1**. Quando existir: valida o vínculo ativo (404 se não houver, para não revelar empresas), regenera o ID da sessão e o token CSRF, recarrega papel e permissões da nova empresa e responde com o novo contexto. O cliente descarta todo o cache de consultas (chaves incluem a empresa).
- **Customer em várias prestadoras**: é o primeiro uso real; o portal precisará do seletor então.
- Nenhum cache de permissões ou dados atravessa a troca de empresa (`async-cache-files.md` §3, chaves com `company_id`).

---

## 9. Modelo RBAC

```mermaid
flowchart LR
    users["users<br/>identidade global, e-mail único"] --- cu["company_user<br/>PK (company_id, user_id)<br/>status, role_key, customer_id (Customer)"]
    companies["companies"] --- cu
    cu -->|"1 papel por vínculo"| roles["roles<br/>5 papéis de sistema por empresa"]
    roles --- rp["role_permissions"]
    rp --- perms["permissions<br/>catálogo global"]
    cfg["Matriz versionada<br/>(config, fonte do seeder e do teste de paridade)"] -.->|"gera"| rp
```

- **Papéis:** Owner, Administrator, Dispatcher, Technician, Customer, semeados **por empresa**. Não há CRUD de papéis na v1 (BR-PER-02): não existe "permissão explícita" concedida caso a caso a um Administrator.
- **Fonte da verdade:** matriz da `business-rules.md` §3.2. O seeder lê um arquivo de configuração versionado; um teste compara matriz e banco (BR-PER-03). A coluna de fase por papel é aplicada na semeadura (ex.: Dispatcher recebe `finance.view` só numa versão futura).
- **Catálogo global:** `permissions` é tabela global (sem `company_id`) e deve constar na lista de exceções do teste de schema (BR-TEN-01).
- **Um papel por vínculo:** simplifica a matriz e a UI. Se um dia for preciso mais de um, a alternativa é uma tabela `user_roles`.
- **Owner único e protegido** (BR-TEN-12): não pode ser removido, desativado ou rebaixado. Admin não gerencia outros Admins nem o Owner (BR-USR-03, BR-PER-10).
- **Permissões de evolução futura** existem no catálogo, sem rota nem efeito (BR-PER-11).
- **Sem super-admin da plataforma** (BR-TEN-14).

### 9.1 Escopo "próprias" do Technician (BR-PER-04)

- Vê somente ordens cuja **atribuição atual** é o seu `technician_id`; numa versão futura também as de equipes das quais é membro.
- Aplicado em **consulta**, não só em Policy: o route model binding e as listagens usam um escopo de visibilidade (`visibleTo($user)`), então ordem alheia dá `404` antes de qualquer `403`. A Policy repete a checagem (defesa em camadas).
- Perde o acesso ao ser desatribuído ou reatribuído; mantém leitura de ordem fechada ou cancelada enquanto for o técnico atual.
- Dados do cliente só dentro das ordens visíveis, sem CPF/CNPJ nem observações internas (BR-PER-06). Sem `GET /customers`: `403`.
- Valores monetários omitidos da resposta sem `finance.view` (BR-PER-07).
- Dashboard do Technician: só indicadores próprios, sem ranking (BR-DASH-*).

### 9.2 Customer do portal (BR-PER-08)

- Usuário com papel Customer vinculado a **um** `customer_id` por vínculo.
- Acessa **somente** rotas `/api/v1/portal/*`, em grupo de middleware próprio que exige papel Customer e injeta o escopo `customer_id`. Rotas internas não dão permissão alguma ao Customer (`portal.*` e `quotes.approve` apenas).
- Resources do portal são **distintos** dos internos (sem notas internas, custos, histórico interno, telefone do técnico).
- Recurso de outro cliente: `404` (NFR-PRIV-06).
- Rate limit e CSRF idênticos ao restante.

---

## 10. Onde cada checagem acontece

```mermaid
flowchart TD
    R["Requisição"] --> M1["1. Middleware: rate limit<br/>429"]
    M1 --> M2["2. Middleware: CSRF (419) e sessão<br/>inatividade, limite absoluto, vínculo ativo<br/>401"]
    M2 --> M3["3. Middleware: TenantContext<br/>company_id e papel vêm da sessão"]
    M3 --> M4["4. Route model binding<br/>escopo de tenant + visibilidade do papel<br/>404"]
    M4 --> M5["5. Policy ou permissão<br/>permissão + propriedade<br/>403"]
    M5 --> M6["6. Action<br/>transação, FOR UPDATE, estado esperado<br/>409"]
    M6 --> M7["7. Validação de domínio e dos campos da ação<br/>422"]
    M7 --> OK["Efeito + histórico + outbox<br/>na mesma transação"]
```

| Camada | O que verifica | Falha |
|---|---|---|
| Rate limit (Redis) | Contadores por usuário, IP, e-mail, empresa | 429 + `Retry-After` |
| CSRF | Token do cookie × cabeçalho | 419 |
| Sessão | Existência, inatividade, 12 h, vínculo `company_user` ativo | 401 |
| TenantContext | Define `company_id` ativo; nada vem do cliente | n/a |
| Escopo global (Eloquent) | Toda consulta de modelo tenant-owned filtra por `company_id` | Resultado vazio |
| Route binding | Registro no tenant **e** visível ao papel | 404 |
| Policy | Permissão do papel + propriedade ("próprias") + `company_id` do recurso | 403 |
| Form Request | Campos permitidos (mass assignment), formato | 422 |
| Action | Estado da ordem (`expected_status`), regras do workflow, referências do mesmo tenant | 409 / 422 |
| Resource | Omite campos sem permissão (financeiro, documento) | n/a |
| Banco | FKs compostas `(company_id, id)`, índices únicos com `company_id`, índice parcial de atribuição atual | Violação de constraint (nunca deveria aflorar ao usuário) |
| Job | `company_id` obrigatório no payload, restaura contexto, falha sem ele (BR-TEN-07) | `failed_jobs` |

**Ordem real dos middlewares de uma rota protegida (`bootstrap/app.php`):** limitador por IP e e-mail (`429`), tamanho e tipo do corpo (`413`, `415`), cookies, sessão, origem confiável e CSRF (`419`), reingresso do aparelho lembrado, limites da sessão, `auth` (`401`), limitador por usuário (`429`), `tenant`, ligação de rota (`404`), `permission` (`403`), ação (`409`, `422`). O `429` por empresa (`limit-company`) vem depois do `tenant`. A ordem padrão do Laravel 13 põe o limitador **depois** da sessão e do CSRF, o contrário da precedência da seção 11, por isso `bootstrap/app.php` define a lista de prioridade própria e o grupo `stateful`; a ordem é verificada por teste da ordem resolvida e por requisições reais atrás do Nginx (`PrecedenceTest`, `make verify-auth`).

Regras gerais:
- `company_id` enviado pelo cliente é ignorado ou rejeitado (`422`) (BR-TEN-02).
- Escopo global **mais** Policy: um teste desliga o escopo global e confirma que a Policy ainda nega (BR-TEN-03).
- Uso de "sem escopo de tenant" só em classes de sistema listadas (jobs de manutenção entre empresas); teste de arquitetura falha se aparecer em outro lugar.

---

## 11. Precedência de erros

Ordem: **429, 419, 401, 404, 403, 409, 422** (o `419` do CSRF entra logo depois do `429`; o `422` de **formato** vem antes do `409` de unicidade e o `422` dos **campos da ação** vem depois do `409` de estado). O `429` é decidido antes de todas.

| Exemplo (BR §0.1) | Resposta | Por quê |
|---|---|---|
| Technician fecha a ordem de **outro** técnico | 404 | Fora da visibilidade vem antes da permissão |
| Technician fecha a **própria** ordem `in_progress` | 403 | Permissão vem antes do estado |
| Dispatcher fecha ordem `in_progress` | 409 | Estado antes de validação |
| Dispatcher conclui ordem de `open` com `result_summary` curto | 409 | Estado antes de 422 |
| Transição válida com `result_summary` curto | 422 | |
| Sessão expirada e payload inválido | 401 | |
| Muitas tentativas de login com senha correta | 429 | |

Pontos de implementação (o comportamento padrão do Laravel exige cuidado):

1. **404 antes de 403:** o binding com escopo de tenant e de visibilidade roda antes da autorização; o `ModelNotFoundException` vira `404` com formato padrão.
2. **409 antes de 422:** o Form Request normal valida **antes** do controlador, o que daria `422` antes de `409`. Por isso, nas ações da ordem o Form Request só valida formato básico (campos permitidos, tipos) e a Action faz: trava a ordem, confere estado e `expected_status` (`409`), e só então valida os campos específicos da ação (`422`). Um teste parametrizado por transição cobre a matriz (BR-WO-T00).
3. **429 primeiro:** o limiter fica no início do grupo de middleware. No Laravel 13 a ordem padrão põe o limitador depois de `StartSession`; a lista de prioridade própria de `bootstrap/app.php` o coloca antes, e o `429` chega antes do `419` e do `401`, inclusive com `X-Forwarded-For` forjado na borda.
4. Erro de referência a recurso de outro tenant **no corpo** (ex.: `address_id` alheio) é `422` (BR-TEN-05), não `404`; o `404` vale para IDs na rota.
5. Formato único de erro com `code` estável e `request_id` (NFR-REL-05); o `404` nunca revela se o registro existe em outro tenant.

---

## 12. Rate limits (BR-SEC-02, valores iniciais)

Contadores em Redis, configuráveis por variável de ambiente; excesso retorna `429` com `Retry-After` (NFR-SEC-05).

| Alvo | Limite | Chave |
|---|---|---|
| Login | 5/min por e-mail+IP; 20/min por IP; atraso de 15 min após 10 falhas em 15 min | e-mail normalizado + IP |
| Solicitar redefinição de senha | 3/h por e-mail; 10/h por IP | e-mail, IP |
| Cadastro de empresa | 5/h por IP | IP |
| Aceite/verificação de convite | 10/min por IP | IP |
| Envio de convites | 50/h por empresa | `company_id` |
| URL de upload | 30/min por usuário | `user_id` |
| Decisão de orçamento | 10/min por usuário | `user_id` |
| API autenticada | 120/min por usuário | `user_id` |
| API anônima | 60/min por IP | IP |

Observações: o perfil da suíte de carga precisa respeitar estes limites (NFR §0.3); respostas `429` durante a medição invalidam a rodada. Aplicação atrás de proxy exige configurar os proxies confiáveis para que o IP real seja usado: `TRUSTED_PROXIES=*` só dentro da rede do Compose (em produção, o valor do balanceador), e o Nginx público **substitui** `X-Forwarded-For` pelo `$remote_addr`, então um valor forjado pelo cliente não conta (`make verify-auth`). Os limitadores ficam em `RateLimits` e `config/serviceflow.php`, todos ajustáveis por variável de ambiente; o bloqueio do login (15 min depois de 10 falhas em 15 min) vale mesmo com a senha certa. O limite de decisão de orçamento é evolução futura. As chaves nunca guardam o e-mail em claro (hash). O listener interno do Nginx (porta 8081, guarda SSR) **não** confia em `X-Forwarded-For` de quem chama e só serve `GET /auth/me`, que é limitado por usuário, nunca por IP.

---

## 13. Política de senhas e senhas vazadas (BR-USR-07)

Mínimo de 12 caracteres, sem regras de composição obrigatória, recusa de senhas comuns ou vazadas, e a troca de senha encerra as demais sessões (BR-USR-07). A recusa segue a opção C abaixo (ADR-0016).

| Opção | Funcionamento | Prós | Contras |
|---|---|---|---|
| A. Lista local | Arquivo com senhas mais comuns (ex.: dezenas de milhares), checado localmente | Offline, determinístico, sem custo, sem dado saindo do servidor, testes simples | Cobertura limitada; precisa manter a lista |
| B. API com k-anonimato | Consulta de prefixo de hash de 5 caracteres a um serviço público de senhas vazadas (o framework tem validação pronta) | Cobertura enorme, gratuito, não envia a senha | Dependência externa na rota de cadastro/troca; falha de rede; testes precisam de mock |
| **C. A + B opcional** **(adotada)** | Lista local **sempre** ativa; consulta externa ativada por variável de ambiente (desligada por padrão), com *fail-open* (se o serviço cair, aceita e registra aviso) | Garante piso mesmo offline; cobertura ampla quando possível; testes determinísticos | Duas camadas para manter |

- Onde vale: cadastro de empresa, aceite de convite (conta nova), redefinição e troca de senha.
- Mensagem de erro específica ("senha comum ou vazada") não revela dado de terceiros (é sobre a senha digitada).
- Nada de senha em log (BR-SEC-04).
- Implementação: mínimo de 12 e máximo de 128 caracteres, sem regra de composição; lista local de **3.295** senhas comuns de 12 ou mais caracteres (`resources/passwords/common.txt`, substituível por `serviceflow.passwords.common_list`) mais padrões óbvios (repetição de uma unidade curta, sequência reta); a lista é **bem menor** que as "dezenas de milhares" da opção A, e a cobertura ampla depende da camada externa. A consulta externa por k-anonimato (`PASSWORDS_CHECK_PWNED`) fica **desligada por padrão** em todos os ambientes, com *fail-open* e aviso sem dados; ligá-la em produção e na demo é decisão operacional (envia o prefixo de 5 caracteres do hash a um terceiro, o que a política de privacidade deve informar). Códigos de campo: `password_too_short`, `password_too_common`, `password_compromised`.
