# Diagramas de sequência: ServiceFlow

> Diagramas dos principais fluxos do ServiceFlow (o quinto é evolução futura). Complementa [`system-design.md`](system-design.md). Cada fluxo traz pré-condições, regras citadas, diagrama e erros relevantes.
> Os endpoints seguem o contrato de `api/conventions.md` e do OpenAPI: `/auth/register-company`, `/invitations`, transições por `POST /work-orders/{id}/transitions` com `action`.
> Precedência de erros: `429` antes de todas; depois `419` (CSRF), `401, 404, 403, 409, 422`. O `422` de **formato** (Form Request) vem antes do `409` de unicidade; o `422` dos **campos específicos da ação** vem depois do `409` de estado. Todo erro devolve o formato padrão com `request_id` (NFR-REL-05).
> Legenda de participantes: **Nav** = navegador (Next.js); **Proxy** = proxy reverso; **API** = Laravel; **PG** = PostgreSQL; **Redis** = Valkey (protocolo Redis); **S3** = storage S3 compatível local (SeaweedFS 4.58); **Worker** = processo de fila.

## Índice

| # | Fluxo | Escopo | Seção |
|---|---|---|---|
| 1 | Autenticação (login, requisição autenticada, expiração, logout, rate limit) | MVP | 1 |
| 2 | Criação e atribuição de ordem | MVP | 2 |
| 3 | Conclusão de ordem (anexos e transição) | MVP | 3 |
| 4 | Notificação assíncrona (MVP: convite) | MVP | 4 |
| 5 | Aprovação de orçamento (portal do cliente) | Evolução futura | 5 |

---

## 1. Autenticação

**Pré-condições**
- Usuário com conta (`users`) e ao menos um vínculo `company_user` ativo (BR-TEN-10).
- Sanctum no modo SPA: cookie de sessão + CSRF, origem única via proxy (`system-design.md` §2.2).

**Regras citadas:** BR-USR-07/08/09, BR-TEN-02/10, BR-SEC-02/04/07, BR-USR-06, NFR-SEC-06, NFR-SEC-15.

### 1.1 Login

```mermaid
sequenceDiagram
    autonumber
    participant Nav as Navegador
    participant API as Laravel API
    participant Redis
    participant PG as PostgreSQL

    Nav->>API: GET /sanctum/csrf-cookie
    API-->>Nav: 204, Set-Cookie XSRF-TOKEN (rota `/sanctum/csrf-cookie` no grupo `stateful`)

    Nav->>API: POST /api/v1/auth/login (email, password, remember) com X-XSRF-TOKEN
    API->>Redis: limiter: 5/min por email+IP, 20/min por IP, atraso após 10 falhas em 15 min
    alt limite excedido
        API-->>Nav: 429 + Retry-After (antes de qualquer outra checagem)
    end
    API->>API: valida CSRF (sem token: 419) e formato dos campos
    API->>PG: busca user por email normalizado (minúsculas)
    API->>API: compara hash da senha (hash fictício se o e-mail não existe)
    alt credenciais inválidas
        API->>Redis: incrementa contador do limiter
        API-->>Nav: 422 invalid_credentials (mensagem genérica)
    end
    API->>PG: busca vínculos company_user ativos do user
    alt nenhum vínculo ativo
        API-->>Nav: 422 invalid_credentials (mesma resposta, BR-USR-08)
    end
    API->>API: regenera o ID da sessão (anti fixação)
    API->>Redis: grava sessão: user_id, active_company_id, auth_started_at, absolute_expires_at, remember, remember_token_id, password_fingerprint
    opt remember = true
        API->>PG: INSERT em user_remember_tokens (um por aparelho, 30 dias, só o hash do segredo)
    end
    API->>API: log estruturado login.succeeded (user_id, request_id e IP, sem e-mail), nada em audit_logs no MVP
    API-->>Nav: 200 user, empresa ativa, papel, permissões, idle_expires_at, absolute_expires_at
    Note over Nav,API: Set-Cookie de sessão HttpOnly, SameSite=Lax (`__Host-` e Secure em HTTPS; nome simples em HTTP local).<br/>Nenhum token em localStorage (BR-SEC-07).
    Nav->>Nav: Owner, Admin, Dispatcher vão a SCR-07. Technician vai a SCR-12.
```

Notas:
- O `422 invalid_credentials` evita colidir com o `401` que a interface trata como "sessão expirada".
- **Eventos de autenticação** (sucesso e falha de login, logout, troca de senha) vão **só para logs estruturados** no MVP, não para `audit_logs` (BR-AUD-03 limita IP e user agent a eventos de segurança, que no MVP ficam em log por 90 dias).
- Falhas de login vão ao log sem e-mail e sem senha (BR-SEC-04, NFR-OBS-02), só IP, `request_id` e contagem.
- Com "lembrar-me" o limite absoluto da sessão é de 30 dias, restabelecida pelo cookie `serviceflow_remember` (um token por aparelho na tabela `user_remember_tokens`, `RestoreRememberedSession`; não é o *recaller* do Laravel); sem ele valem 2 h de inatividade e 12 h absolutas (BR-USR-09).
- Se o usuário tiver mais de um vínculo ativo (possível no modelo, não na UI da v1), a empresa ativa é o vínculo ativo mais recente por `joined_at` (um "último acesso" exigiria valor guardado). Ver `auth-authz.md` §8.
- A ordem "429 antes de CSRF" exige registrar o limiter antes dos middlewares da sessão (no Laravel 13 o `429` vem antes do `419`).

### 1.2 Requisição autenticada e expiração

```mermaid
sequenceDiagram
    autonumber
    participant Nav as Navegador
    participant API as Laravel API
    participant Redis
    participant PG as PostgreSQL

    Nav->>API: GET /api/v1/work-orders (cookie de sessão)
    API->>Redis: limiter: 120/min por usuário, 60/min por IP anônimo
    alt excedido
        API-->>Nav: 429 + Retry-After
    end
    API->>Redis: carrega sessão (TTL de inatividade 2 h)
    alt sessão ausente ou expirada por inatividade
        API-->>Nav: 401 session_expired
    end
    alt agora maior que auth_started_at + 12 h (sem lembrar-me) ou + 30 dias (com lembrar-me)
        API->>Redis: apaga a sessão
        API-->>Nav: 401 session_expired
    end
    API->>PG: vínculo company_user (active_company_id) ainda ativo?
    alt vínculo desativado ou removido (BR-USR-06)
        API->>Redis: apaga a sessão
        API-->>Nav: 401
    end
    API->>API: define TenantContext(company_id) e carrega permissões do papel
    API->>PG: consulta com escopo de tenant e visibilidade
    API-->>Nav: 200 + X-Request-Id + cabeçalhos X-Session-Idle-Expires-At e X-Session-Absolute-Expires-At
    Note over Nav: Em 401: vai a SCR-01 com retorno à página.<br/>Em 419: renova o CSRF e repete uma vez.
```

### 1.3 Aviso de sessão e "Continuar conectado"

```mermaid
sequenceDiagram
    autonumber
    participant Nav as Navegador
    participant API as Laravel API
    participant Redis

    Note over Nav: Temporizador local usa idle_expires_at e absolute_expires_at.<br/>Não há polling: consultar a API renovaria a inatividade.
    Nav->>Nav: faltam 2 min para o fim
    alt fim por inatividade
        Nav->>Nav: mostra aviso com "Continuar conectado"
        Nav->>API: POST /api/v1/auth/session/keep-alive
        API->>Redis: renova o TTL de inatividade
        API-->>Nav: 200 novos instantes de expiração
    else perto do limite absoluto de 12 h
        Nav->>Nav: aviso sem o botão: salvar o trabalho e entrar de novo
    end
    Note over Nav,API: Qualquer chamada normal à API também renova a inatividade,<br/>mas nunca o limite absoluto (BR-USR-09).
```

### 1.4 Logout

```mermaid
sequenceDiagram
    autonumber
    participant Nav as Navegador
    participant API as Laravel API
    participant Redis

    Nav->>API: POST /api/v1/auth/logout (com X-XSRF-TOKEN)
    API->>Redis: invalida a sessão e regenera o token CSRF
    API->>PG: apaga a linha de user_remember_tokens do aparelho (os outros aparelhos continuam)
    API-->>Nav: 204, Set-Cookie expirando sessão e lembrar-me
    Nav->>Nav: limpa o cache de consultas e vai a SCR-01
```

**Erros relevantes**

| Código | Quando | Regra |
|---|---|---|
| 419 | Mutação sem token CSRF válido | BR-SEC-07, NFR-SEC-06 |
| 422 `invalid_credentials` | Senha errada, e-mail inexistente ou sem vínculo ativo (mesma resposta e tempo comparável) | BR-USR-08 |
| 429 + `Retry-After` | Login, reset, API geral | BR-SEC-02 |
| 401 `session_expired` | Inatividade 2 h ou limite absoluto (12 h, ou 30 dias com "lembrar-me") | BR-USR-09 |
| 401 `session_revoked` | Vínculo desativado ou troca de senha em outra sessão | BR-USR-06/07 |

---

## 2. Criação e atribuição de ordem

**Pré-condições**
- Sessão válida; permissão `work_orders.create` (criar) e `work_orders.assign` (atribuir): Owner, Administrator, Dispatcher (matriz §3.2).
- Cliente existe, está ativo e tem endereço; serviço ativo (BR-WO-01, BR-SVC-03, BR-CUS-12).
- A criação **não** aceita técnico nem data (BR-WO-01); atribuir (T01) e agendar (T03) são ações posteriores.

**Regras citadas:** BR-WO-01, BR-WO-03, BR-WO-04, BR-WO-20/21, BR-WO-T01, BR-WO-32, BR-TEN-02/05, BR-TEC-03, BR-AUD-01/02, BR-SEC-01, NFR-REL-03, NFR-REL-04.

### 2.1 Criar ordem (com Idempotency-Key)

```mermaid
sequenceDiagram
    autonumber
    participant Nav as Navegador
    participant API as Laravel API
    participant PG as PostgreSQL

    Nav->>API: POST /api/v1/work-orders + Idempotency-Key (UUID gerado no formulário)
    Note over API: Middleware: limiter (429), sessão (401), TenantContext,<br/>Policy work_orders.create (403)
    API->>API: Form Request: campos permitidos e formato (company_id, status, number ignorados ou 422)
    alt formato inválido
        API-->>Nav: 422 erros por campo (inclui technician_id ou scheduled_at enviados)
    end
    API->>PG: BEGIN
    API->>PG: DELETE idempotency_keys da mesma chave se expires_at venceu (chave vencida conta como inexistente)
    API->>PG: INSERT idempotency_keys (company_id, user_id, rota, chave, hash do payload) ON CONFLICT DO NOTHING
    alt 0 linhas inseridas (chave viva existe, a transação espera o commit da outra se em curso)
        API->>PG: SELECT da linha existente (segundo comando, já commitada)
        alt mesmo hash de payload
            API->>PG: ROLLBACK
            API-->>Nav: 201 resposta original gravada (status e corpo do 1o sucesso) + Idempotency-Replayed true, sem nova ordem
        else payload diferente
            API->>PG: ROLLBACK
            API-->>Nav: 422 idempotency_key_reuse
        end
    end
    API->>PG: valida IDs do tenant: cliente (não arquivado), endereço, contato, equipamento do cliente, serviço ativo
    alt referência inválida
        API->>PG: ROLLBACK (a chave some junto, a repetição revalida)
        API-->>Nav: 422 erros por campo
    end
    API->>PG: INSERT company_counters ON CONFLICT DO UPDATE RETURNING (trava a linha do contador e incrementa, data-model 5.1)
    Note over API,PG: Número OS-AAAA-NNNNNN: ano no fuso da empresa,<br/>sequência contínua sem reinício anual
    API->>PG: INSERT work_orders (status open, source staff, created_by, due_at opcional)
    API->>PG: INSERT audit_logs work_order.created (mesma transação)
    API->>PG: UPDATE idempotency_keys com o status, o corpo da resposta e o ID da ordem
    API->>PG: COMMIT
    API-->>Nav: 201 WorkOrderResource (number, status open) + Location
    Note over API: Evento WorkOrderCreated despachado após o commit.<br/>Sem listeners de notificação no MVP.
```

Notas:
- A linha de idempotência é inserida **dentro da mesma transação da ordem**, logo depois do `BEGIN` e antes do contador, e confirmada junto com ela: se qualquer passo falhar, o `ROLLBACK` remove a chave e a repetição começa do zero (não existe chave sem resposta gravada). **Chave vencida e ainda não apagada pelo job** (`expires_at` no passado) é tratada como inexistente: o `DELETE` condicional do começo da transação a substitui por uma nova. Em READ COMMITTED, o `INSERT ... ON CONFLICT DO NOTHING` que não insere deixa a leitura da linha existente como **segundo comando** (um `INSERT` simples com violação abortaria a transação). Duas requisições simultâneas com a mesma chave serializam no índice único do PostgreSQL: a segunda espera e depois **devolve a resposta original gravada** (mesmo status e corpo do primeiro sucesso), com o cabeçalho `Idempotency-Replayed: true` (`api/conventions.md` §10). Obrigatório só em `POST /work-orders`; opcional no pedido de URL de upload e em `POST /customers`. O escopo e o mecanismo são os de `data-model.md` §5.2.
- A chave vale 24 h (BR-WO-04); limpeza em job horário (`async-cache-files.md` §2).
- Reenvio por 429 ou falha de rede usa a **mesma** chave.
- Rollback em qualquer passo desfaz a ordem, o contador e o histórico, sem lacuna na numeração (NFR-REL-03).
- Referência a ID de outro tenant devolve `422` (BR-TEN-05), não `404`, porque o ID vem no corpo.

### 2.2 Atribuir técnico (T01)

```mermaid
sequenceDiagram
    autonumber
    participant Nav as Navegador
    participant API as Laravel API
    participant PG as PostgreSQL

    Nav->>API: POST /api/v1/work-orders/{id}/transitions (action assign, technician_id, expected_status open)
    Note over API: Rota única de transições: action assign é a T01.<br/>429, 401 e TenantContext como no fluxo anterior.
    API->>PG: route binding: ordem no tenant e visível ao usuário
    alt ordem inexistente ou de outra empresa
        API-->>Nav: 404
    end
    API->>API: Policy work_orders.assign
    alt sem permissão
        API-->>Nav: 403
    end
    API->>PG: BEGIN
    API->>PG: SELECT ordem FOR UPDATE
    alt ordem fechada ou cancelada (avaliada primeiro, mesmo com expected_status diferente)
        API->>PG: ROLLBACK
        API-->>Nav: 409 work_order_locked
    end
    alt status diferente de expected_status ou transição fora da matriz
        API->>PG: ROLLBACK
        API-->>Nav: 409 invalid_status_transition (nada gravado, sem evento)
    end
    API->>PG: valida técnico: mesmo tenant, ativo, não arquivado
    alt técnico inválido
        API->>PG: ROLLBACK
        API-->>Nav: 422 (BR-WO-20, BR-TEC-03)
    end
    API->>PG: INSERT work_order_assignments (assigned_at, assigned_by, unassigned_at nulo)
    API->>PG: UPDATE work_orders status assigned
    API->>PG: INSERT work_order_status_history (open para assigned, ator, motivo)
    API->>PG: INSERT audit_logs event assigned
    API->>PG: COMMIT
    API-->>Nav: 200 WorkOrderResource
    Note over API: Evolução futura: o mesmo commit registra a notificação no outbox (BR-NOT-02).<br/>O índice parcial único garante no máximo 1 atribuição atual (BR-WO-21).
```

**Erros relevantes**

| Código | Situação | Regra |
|---|---|---|
| 404 | Ordem de outra empresa ou fora da visibilidade | BR-TEN-04, BR-PER-04 |
| 403 | Sem `work_orders.assign` (ex.: Technician) | BR-PER-09 |
| 409 `invalid_status_transition` | Status atual diferente do esperado; duas ações simultâneas (só uma vence); repetir a ação já aplicada | BR-WO-T00, BR-WO-32 |
| 409 `work_order_locked` | Ordem fechada ou cancelada | BR-WO-31 |
| 422 | Campos ausentes, técnico inativo ou de outro tenant, cliente arquivado, serviço inativo, payload com `technician_id` na criação, `Idempotency-Key` reutilizada com outro payload | BR-WO-01/20, BR-TEC-03, BR-WO-04 |
| 429 | Excesso de requisições | BR-SEC-02 |

---

## 3. Conclusão de ordem

**Pré-condições**
- Ordem em `in_progress` com atribuição atual ao Technician autenticado (ou usuário com `work_orders.update`).
- Permissão `work_orders.update_status` (Technician: apenas ordens próprias).
- Evidência **não** é obrigatória na conclusão do MVP (US-WO-18); o parâmetro `require_evidence_on_completion` é evolução futura.

**Regras citadas:** BR-WO-T12, BR-WO-E04, BR-WO-32, BR-WO-34, BR-WO-14, BR-WO-31, BR-WO-42, BR-WO-43, BR-SEC-03, BR-AUD-01, BR-PER-04, NFR-SEC-08.

### 3.1 Anexo por URL pré-assinada (antes ou durante a execução)

```mermaid
sequenceDiagram
    autonumber
    participant Nav as Navegador
    participant API as Laravel API
    participant PG as PostgreSQL
    participant S3 as Storage S3 compatível
    participant Redis
    participant Worker

    Nav->>API: POST /work-orders/{id}/attachments (nome, tipo, tamanho, visibilidade)
    Note over API: 429 (30/min por usuário), 401, 404 (ordem visível ao técnico), 403 work_orders.attach.<br/>Visibilidade customer exige work_orders.comment_public (BR-WO-43)
    API->>API: 409 se a ordem está fechada ou cancelada (BR-WO-31)
    API->>API: 422 se tipo fora de JPEG, PNG, WebP, PDF, tamanho acima de 10 MB ou mais de 30 anexos
    API->>PG: INSERT attachment status pending, chave companies/{company_id}/work-orders/{id}/attachments/{uuid}
    API->>API: pré-assina PUT da chave exata com o assinador próprio (`PutSigner`), expira em 10 min; Content-Type e Content-Length entram na assinatura
    API-->>Nav: 201 attachment_id + url + cabeçalhos do upload
    Nav->>S3: PUT direto com os cabeçalhos devolvidos (sem passar pela API)
    alt storage recusa (URL expirada, tamanho ou tipo divergente: 403 SignatureDoesNotMatch)
        S3-->>Nav: 4xx
        Nav->>Nav: erro e "tentar novamente" (nova URL)
    end
    S3-->>Nav: 204
    Nav->>API: POST /work-orders/{id}/attachments/{aid}/confirm
    API->>PG: marca confirmed_at (continua pending: "em verificação")
    API->>Redis: despacha VerifyAttachment(company_id, aid) após o commit
    API-->>Nav: 202 status pending
    Redis-->>Worker: job
    Worker->>PG: restaura TenantContext(company_id), carrega o anexo
    Worker->>S3: HEAD (tamanho real) e leitura dos primeiros bytes (magic bytes)
    alt tamanho e assinatura compatíveis com o tipo declarado
        Worker->>PG: status available + audit attachment_added (só aqui, quando fica available)
    else divergente (ex.: .jpg com conteúdo executável)
        Worker->>S3: remove o objeto
        Worker->>PG: status rejected com motivo
    end
    Nav->>API: GET anexo (consulta de estado, a cada poucos segundos, com limite)
    API-->>Nav: available ou rejected
    Nav->>API: GET /work-orders/{id}/attachments/{aid}/content (anexo available)
    API-->>Nav: 200 com X-Accel-Redirect para o Nginx, que recebe um GET pré-assinado de 30 s (tenant, visibilidade e estado checados a cada pedido)
    Note over API,S3: O Nginx busca o objeto e impõe Content-Type do banco, nosniff, CSP sandbox e attachment fora de imagem
```

Regras do anexo: `pending` e `rejected` nunca são baixáveis (404, BR-WO-42). Uploads `pending` sem confirmação são removidos após 24 h. Mecanismo: **PUT pré-assinado** portátil (ADR-0006), não POST com `content-length-range`; como o PUT não limita faixa, a verificação pós-upload (tamanho real e assinatura binária) é obrigatória. O `aws-sdk-php` padrão **não assina** `Content-Type` nem `Content-Length`; o assinador próprio `PutSigner` assina os dois e faz o motor recusar tipo ou tamanho divergente. Mesmo assim o limite real é o do job (tamanho real, assinatura binária e tipo; objeto reprovado é apagado) e o tipo servido na entrega vem do banco. Entrega pelo endpoint da API com `X-Accel-Redirect`. Detalhes em `async-cache-files.md` §4.

### 3.2 Concluir (T12)

```mermaid
sequenceDiagram
    autonumber
    participant Nav as Navegador (Technician)
    participant API as Laravel API
    participant PG as PostgreSQL

    Nav->>API: POST /work-orders/{id}/transitions (action complete, expected_status in_progress, result_summary, outcome)
    Note over API: 429, 401, TenantContext
    API->>PG: route binding com escopo de visibilidade (só ordens atribuídas a ele)
    alt ordem de outro técnico ou de outra empresa
        API-->>Nav: 404
    end
    API->>API: Policy work_orders.update_status com atribuição atual
    alt sem permissão
        API-->>Nav: 403
    end
    API->>PG: BEGIN, SELECT ordem FOR UPDATE
    alt status diferente de in_progress ou expected_status, ou ordem travada
        API->>PG: ROLLBACK
        API-->>Nav: 409 (nada gravado)
    end
    API->>API: valida result_summary (10 a 5000 caracteres) e outcome (resolved, partially_resolved, unresolved)
    alt resultado inválido
        API->>PG: ROLLBACK
        API-->>Nav: 422 por campo (texto digitado preservado na UI)
    end
    API->>PG: UPDATE work_orders status completed, completed_at agora (UTC), result_summary, outcome
    API->>PG: INSERT work_order_status_history (in_progress para completed, ator, outcome)
    API->>PG: COMMIT
    API-->>Nav: 200 WorkOrderResource
    Note over API: completed_late é derivado (completed_at maior que due_at, BR-WO-14).<br/>Tempo de execução vem dos intervalos do histórico (BR-DASH-05).<br/>Evento WorkOrderCompleted após o commit. Evolução futura: notificar o contato (BR-NOT-02).
```

Notas:
- Concluir é um **botão explícito** com `expected_status`. Em `in_progress` e `waiting`, "Atualizar resultado" salva rascunho sem mínimo e `outcome` opcional (BR-WO-E04) e grava `result_updated`.
- Anexos ainda `pending` na hora da conclusão **não** bloqueiam (sem exigência de evidência no MVP). Numa versão futura, com `require_evidence_on_completion`, a transição exige 1 anexo `available`.
- Fechar (T17, `work_orders.close`) e reabrir (T18) seguem o mesmo padrão: `SELECT ... FOR UPDATE`, `expected_status`, histórico na mesma transação. Depois de `closed`, qualquer escrita devolve `409 work_order_locked` (BR-WO-31).
- Nenhum job altera `work_orders.status` (BR-WO-33).

**Erros relevantes**

| Código | Situação | Regra |
|---|---|---|
| 404 | Technician abre ordem que não é dele | BR-PER-04 |
| 403 | Ação sem permissão (ex.: Technician tentando fechar a própria ordem) | BR-PER-09, exemplo em BR §0.1 |
| 409 | Status não é `in_progress`; duas transições simultâneas; ordem travada | BR-WO-32, BR-WO-31 |
| 422 | `result_summary` curto ou `outcome` ausente | BR-WO-T12 |
| 422 (upload) | Tipo, tamanho ou limite de 30 anexos | BR-WO-42 |
| 429 | Pedidos de URL de upload em excesso | BR-SEC-02 |

---

## 4. Notificação assíncrona (MVP: convite de usuário)

**Pré-condições**
- Usuário com `users.manage` (Owner, Administrator) convidando um papel permitido: Owner convida Administrator, Dispatcher e Technician; Administrator, só Dispatcher e Technician; ninguém convida Owner (BR-USR-03).
- Redis (Valkey) e worker no ar. Provedor de e-mail: Mailpit local.

**Regras citadas:** BR-NOT-01, BR-NOT-04..07, BR-NOT-11/12, BR-USR-02/05/11, BR-TEN-07, BR-SEC-08, NFR-REL-01/02, NFR-SEC-12.

No MVP só existem e-mails de convite e de redefinição de senha. O restante do catálogo (BR-NOT-02) é evolução futura e reaproveita exatamente este pipeline.

```mermaid
sequenceDiagram
    autonumber
    participant Nav as Navegador (Admin)
    participant API as Laravel API
    participant PG as PostgreSQL
    participant Redis
    participant Worker
    participant Mail as Mailpit (SMTP)

    Nav->>API: POST /api/v1/invitations (email, role)
    Note over API: 429 por IP e usuário, 401, TenantContext, 403 users.manage e limites de papel, 429 do limite por empresa (50/h, que só existe depois de a sessão identificar a empresa)
    API->>PG: já é membro ativo desta empresa?
    alt sim
        API-->>Nav: 409 (dado da própria empresa, BR-USR-11)
    end
    API->>PG: BEGIN
    API->>API: gera token aleatório, guarda só o hash, validade 7 dias
    API->>PG: convite pendente do mesmo e-mail e empresa? Se sim, UPDATE da mesma linha (novo token_hash e expires_at, o anterior deixa de valer). Se não, INSERT invitations (índice único parcial company_id e email onde accepted_at é nulo)
    API->>PG: INSERT notifications (queued, dedup_key único)
    API->>PG: COMMIT
    API->>Redis: despacha SendInvitationEmail(company_id, notification_id) na fila notifications, após o commit
    API-->>Nav: 201 resposta neutra (igual para e-mail novo, existente ou em outra empresa)

    Redis-->>Worker: entrega o job
    Worker->>PG: restaura TenantContext(company_id), carrega a notificação
    alt já sent ou cancelled (reentrega ou replay)
        Worker-->>Redis: ack sem enviar (idempotência)
    end
    Worker->>PG: UPDATE status sending WHERE status em queued ou retrying
    Worker->>PG: convite ainda pendente e não substituído?
    alt substituído, aceito ou expirado
        Worker->>PG: notificação cancelled
    end
    Worker->>Mail: envia o e-mail (idioma da empresa, link com o token)
    alt sucesso
        Worker->>PG: status sent, registra tentativa
    else erro transitório (timeout, 4xx temporário)
        Worker->>PG: status retrying, attempts + 1, erro sanitizado
        Worker->>Redis: release com backoff exponencial + jitter (até 5 tentativas)
    else erro permanente (endereço inválido)
        Worker->>PG: status failed (sem retentativa)
    end
    alt tentativas esgotadas
        Worker->>PG: status failed + registro em failed_jobs
    end
    Note over Nav,PG: SCR-20 mostra "falha no envio" e permite reenviar (novo token, link anterior invalidado)
```

Notas:
- **Outbox (BR-NOT-04):** a linha `notifications` nasce na mesma transação do convite; rollback do convite elimina a notificação. O job só é despachado após o commit.
- **Perda entre commit e despacho:** se o processo cair nesse intervalo, o convite fica `queued` sem job, e o administrador reenvia (novo token). Reenviar é a única via porque o token em claro não é recuperável do banco (BR-USR-02, hash apenas). Uma varredura agendada que marque essas notificações como `failed` é evolução futura.
- **Token no job:** o e-mail precisa do token em claro, mas o banco só guarda o hash. O token viaja no payload do job **criptografado** (`ShouldBeEncrypted`) e jamais no log nem na linha `notifications`. Também fica em `failed_jobs` até a poda (30 dias), e o convite expira em 7 dias.
- **Idempotência (BR-NOT-07):** `dedup_key` único, mais a guarda de estado (`sent` não reenvia) e a atualização condicional `queued para sending`. A janela entre "enviar" e "marcar enviado" é risco aceito: processar o mesmo job 2 vezes pode gerar 2 e-mails se o processo cair exatamente aí.
- **Falha do provedor não bloqueia o convite** (BR-NOT-01, NFR-REL-11).
- **Isolamento (BR-NOT-12, BR-TEN-07):** job sem `company_id` válido falha sem processar; destinatário resolvido dentro do tenant.
- **Retentativas (BR-NOT-06):** aprox. 1 min, 5 min, 30 min, 2 h, 6 h. Outros jobs (verificação de anexo): 3 tentativas (NFR-REL-01).
- A redefinição de senha segue o mesmo pipeline (fila `notifications`), com limites de 3/h por e-mail e 10/h por IP (BR-SEC-02), resposta neutra (BR-USR-08) e token com validade de 1 h.

**Erros e estados relevantes**

| Situação | Resultado | Regra |
|---|---|---|
| Papel não permitido ao convidante | 403 | BR-USR-03 |
| Membro ativo da mesma empresa | 409 | BR-USR-11 |
| Token de convite inválido (inexistente, malformado, expirado, usado ou substituído) | `410 invitation_invalid` (código único, sem distinguir os casos) | BR-USR-02 |
| E-mail inexistente × existente em outra empresa | Resposta idêntica (status, corpo, tempo comparável) | BR-USR-08/11 |
| Excesso de convites | 429 | BR-SEC-02 |
| Provedor fora do ar | Convite criado, notificação `retrying` e depois `failed`, reenvio disponível | BR-NOT-01/06 |
| Job reprocessado | 1 só e-mail | BR-NOT-07 |

---

## 5. Aprovação de orçamento

**Pré-condições**
- Evolução futura: portal do cliente, orçamentos e a permissão `quotes.approve` do Customer.
- Orçamento em `sent`, da ordem de um cliente ao qual o usuário de portal está vinculado (`customer_id`).
- O diagrama usa `version` conforme BR-QUO-04.

**Regras citadas:** BR-QUO-02/03/04/05/06/07/15, BR-PER-08, BR-TEN-04, BR-SEC-02 (10/min), BR-AUD-03, BR-NOT-02/04, BR-USR-09, NFR-PRIV-06.

```mermaid
sequenceDiagram
    autonumber
    participant Nav as Navegador (Customer)
    participant API as Laravel API
    participant PG as PostgreSQL
    participant Redis
    participant Worker

    Nav->>API: GET /api/v1/portal/quotes/{id}
    Note over API: Rotas /portal separadas. 429, 401, TenantContext,<br/>papel Customer com customer_id do vínculo
    API->>PG: orçamento no tenant E no customer_id do usuário
    alt orçamento de outro cliente ou inexistente
        API-->>Nav: 404 (BR-PER-08)
    end
    API-->>Nav: 200 itens, total e version calculados no servidor (sem campos internos)

    Nav->>API: POST /portal/quotes/{id}/decision (decision, version, reason opcional)
    Note over API: Limiter 10/min por usuário (BR-SEC-02).<br/>Policy quotes.approve (403 se ausente).<br/>Total e valores enviados pelo cliente são ignorados (BR-QUO-15)
    API->>PG: BEGIN, SELECT orçamento FOR UPDATE
    alt já decidido com a mesma decisão e a mesma version
        API->>PG: ROLLBACK
        API-->>Nav: 200 resultado original (sem novo registro nem nova notificação, BR-QUO-07)
    end
    alt status diferente de sent (decidido de outra forma, cancelado, expirado) ou valid_until vencida
        API->>PG: ROLLBACK
        API-->>Nav: 409 (a primeira decisão prevalece)
    end
    alt version diferente da atual
        API->>PG: ROLLBACK
        API-->>Nav: 409 (cliente vê o orçamento atual, BR-QUO-04)
    end
    API->>API: valida decision e reason (tamanho)
    alt inválido
        API->>PG: ROLLBACK
        API-->>Nav: 422
    end
    API->>PG: INSERT quote_approvals (usuário, instante UTC, decisão, version, total do servidor, IP, user-agent)
    API->>PG: UPDATE quotes status approved ou rejected
    API->>PG: INSERT audit_logs (quote_approved ou quote_rejected)
    API->>PG: INSERT notifications (Dispatcher ou Owner da ordem, BR-NOT-02), outbox
    API->>PG: COMMIT
    API->>Redis: despacha o job de notificação após o commit
    API-->>Nav: 200 decisão registrada
    Redis-->>Worker: envia o e-mail (mesmo pipeline da seção 4)
```

Notas:
- A decisão é **imutável** (`approved` para `rejected` não existe; reverter é cancelar e criar novo orçamento, BR-QUO-06/09).
- A validade (`valid_until`) é conferida **no momento da decisão**, não só pelo job diário de expiração (BR-QUO-05).
- A decisão em nome do cliente (`quotes.record_decision`, Owner/Administrator, BR-QUO-08) é uma rota interna distinta, com canal e justificativa obrigatórios, e gera evento "registrado pela empresa".
- Idempotência por semântica (mesma decisão, mesma versão), sem `Idempotency-Key` obrigatório. Se o cabeçalho for preferido, o mecanismo da seção 2 já serve.
- Sem exposição de dados internos ao Customer: comentários `internal`, custos, histórico interno (NFR-PRIV-06).
- IP e user-agent são dado de segurança com retenção do prazo do orçamento (BR-SEC-13).

**Erros relevantes**

| Código | Situação | Regra |
|---|---|---|
| 404 | Orçamento de outro cliente ou empresa | BR-PER-08 |
| 403 | Papel sem `quotes.approve` em rota do portal | BR-PER-01 |
| 409 | `version` desatualizada, orçamento já decidido de outra forma, cancelado, expirado | BR-QUO-04/06/07 |
| 422 | Decisão inválida ou motivo acima do limite | BR-SEC-01 |
| 429 | 10 decisões por minuto por usuário | BR-SEC-02 |
