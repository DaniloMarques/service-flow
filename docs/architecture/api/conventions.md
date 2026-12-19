# Convenções da API REST `/api/v1`: ServiceFlow

> Convenções da API REST do ServiceFlow no MVP. O contrato completo está em [`openapi/openapi.yaml`](openapi/openapi.yaml). Complementam este documento `auth-authz.md`, `multi-tenancy.md`, `sequences.md`, `data-model.md` e `async-cache-files.md`, em `docs/architecture/`.

## 1. Princípios

1. **API única, versionada e de primeira parte:** REST sobre JSON em `/api/v1`, consumida pelo Next.js na mesma origem (proxy). Sem GraphQL, sem RPC genérico.
2. **O tenant nunca vem do cliente:** não há `company_id` em rota, query, corpo ou cabeçalho; a empresa vem da sessão e do vínculo `company_user` ativo, revalidado a cada requisição (BR-TEN-02, BR-TEN-10).
3. **Negar por padrão:** toda rota exige autenticação e permissão declaradas, exceto a lista pública fechada (BR-PER-01): `GET /sanctum/csrf-cookie`, `POST /auth/login`, `POST /auth/register-company`, `POST /auth/forgot-password`, `POST /auth/reset-password`, `GET /invitations/{token}`, `POST /invitations/{token}/accept`, mais os health checks fora de `/api/v1` (`async-cache-files.md` §6.4). Esta lista é a do OpenAPI (operações com `security: []` ou só `csrfHeader`) e a da auditoria de rotas.
4. **A UI esconde, a API decide:** `GET /auth/me` expõe as permissões para a interface montar menus, mas toda checagem real é do backend.
5. **Contrato testável:** o OpenAPI é validado no CI e um teste de contrato compara rotas e documentação (NFR-MNT-09). Descrição de operação não basta: cada uma traz regra de negócio, permissão, escopo do técnico, erros e histórias.

## 2. Recursos, nomes e formatos de dados

### 2.1 Nomes

| Item | Convenção | Exemplo |
|---|---|---|
| Recursos | Substantivo no plural, `kebab-case`, em inglês | `/service-categories`, `/customers` |
| Campos JSON e parâmetros de query | `snake_case`, em inglês | `trade_name`, `include_archived` |
| Hierarquia | Aninhar só quando o filho não existe sem o pai e a permissão é a do pai | `/customers/{customer_id}/addresses` |
| Recursos de referência global | Fora de `/companies` | `/permissions` |
| Empresa atual | Recurso fixo `current`, nunca o id | `/companies/current` |
| Booleanos | Prefixo que lê como pergunta | `is_active`, `has_logo`, `include_archived` |
| Instantes | Sufixo `_at` | `archived_at`, `expires_at` |
| Datas de calendário | Sufixo `_on` | `installed_on` |
| Enums | `snake_case` minúsculo, valores em inglês; rótulo vem do i18n da interface | `in_progress`, `individual` |

**Recursos de cliente aninhados:** endereços e equipamentos ficam em `/customers/{customer_id}/...`, e não como recursos de topo, porque pertencem a um único cliente (BR-CUS-10), a autorização é a do cliente e o aninhamento torna impossível referenciar o recurso de outro cliente por engano.

### 2.2 Verbos e ações

| Situação | Uso | Resposta |
|---|---|---|
| Ler coleção ou item | `GET` | `200` |
| Criar | `POST` na coleção | `201` com o recurso e `Location` |
| Alterar parte | `PATCH` com JSON parcial: campo ausente não muda; `null` limpa só campos anuláveis | `200` com o recurso |
| Substituir valor único | `PUT` em sub-recurso (`/users/{id}/role`, `/auth/me/password`) | `200` ou `204` |
| Ação de domínio com regra própria | `POST` em sub-recurso de verbo: `.../archive`, `.../deactivate`, `.../reactivate`, `.../resend`, `.../revoke`, `.../document/reveal` | `200` com o recurso, ou `204` |
| "Excluir" na interface | `DELETE`. Só contatos de cliente (soft delete, BR-CUS-07) | `204` |
| "Arquivar" na interface | `POST .../archive` (soft delete com pré-condição) | `204` |

Regras: não existe exclusão física pela API (BR-CUS-13). `archive` devolve `204` (a consulta seguinte mostra `archived_at`); `deactivate` e `reactivate` devolvem o recurso atualizado. **No MVP nada arquivado é restaurável pela aplicação**; `POST .../restore` de cliente é evolução futura (US-CUS-10) e **não consta** do OpenAPI, para respeitar BR-PER-11 (sem rota antes de a funcionalidade existir).

### 2.3 Identificadores

UUID v7 em todas as tabelas de domínio (`data-model.md` §1.1); `format: uuid` no OpenAPI. Sem `bigint` exposto. Ordenar por `id` só serve de desempate estável. O número legível da ordem (`OS-AAAA-NNNNNN`) é um atributo, não um identificador de rota.

### 2.4 Datas e horas

- **Instante:** string RFC 3339 em **UTC** com sufixo `Z` (`2026-12-18T14:30:00Z`), `format: date-time` (BR §0.1). Entrada com deslocamento (`-03:00`) é aceita e normalizada para UTC.
- **Data de calendário:** `AAAA-MM-DD` (`installed_on`), sem fuso, sem conversão (`data-model.md` §1.2).
- O fuso da empresa (`companies.timezone`) **nunca** altera o que a API devolve: só a interface formata para exibição. Trocar o fuso não muda nenhum instante (BR-TEN-13). O ano de `OS-AAAA-...` é calculado no fuso da empresa no servidor (BR-WO-03).
- Precisão: segundos (o banco guarda microssegundos; eventos que precisam de ordem fina usam o `id`).

### 2.5 Dinheiro e quantidades

- **Dinheiro é string decimal** com ponto e duas casas (`"180.00"`), na moeda da empresa; nunca número JSON (evita `float`). Entrada aceita string com 0 a 2 casas; número JSON ou mais de 2 casas dá `422`. Máximo 9.999.999.999,99.
- **Quantidade** (materiais, BR-WO-44): string decimal com até 3 casas (`DECIMAL(10,3)`, BR-WO-44).
- A moeda não é repetida em cada valor; vem de `company.currency_code` (`/auth/me`, `/companies/current`). Campos monetários são **omitidos** da resposta (ausentes, não `null`) para quem não tem `finance.view` (BR-PER-07, BR-SVC-07). Cálculo e arredondamento (*half-up*) só no servidor; total ou custo enviado pelo cliente é rejeitado ou recalculado (BR-SEC-09, NFR-SEC-13).

### 2.6 CPF/CNPJ e dados sensíveis

| Situação | Comportamento | Regra |
|---|---|---|
| Resposta padrão | `document_masked` (CPF `***.***.789-**`, CNPJ `**.***.678/0001-**`) e `has_document`; **nunca** o documento em claro | BR-CUS-09 |
| Lista de clientes | Não traz documento nem mascarado | `data-model.md` §7.10 |
| Revelar | `POST /customers/{id}/document/reveal` com `customers.view_sensitive` (Owner, Administrator); `Cache-Control: no-store`. No MVP sem evento de auditoria; numa versão futura grava `customer.document_revealed` | BR-PER-12 |
| Buscar por documento | `POST /customers/search` com o documento **no corpo**; busca exata por hash cego; nunca por trecho | BR-CUS-04 |
| Entrada | `document` no corpo, com ou sem máscara; letras aceitas (CNPJ alfanumérico, BR-CUS-03) | BR-CUS-02 |
| Erros e logs | Nunca repetem o documento; `409` devolve o `existing_customer_id`, não o número | BR-CUS-04, BR-SEC-04 |
| Technician | Campo ausente, nem mascarado (e sem `GET /customers`) | BR-PER-06 |

**Query string é registrada em log de acesso.** Por isso documento e token não vão em query. `GET /invitations/{token}` leva o token no caminho (lista pública de `auth-authz.md` §1). O proxy escreve o log de acesso com um `log_format` próprio (`sf`) em que `/reset-password/<token>` e `/invitations/<token>` viram `[redacted]` e os valores de `email=` e `search=` também, e o `Referer` não é registrado; o servidor de desenvolvimento do Next não registra as requisições desses caminhos (`next start`, produção, não registra requisições). `Referrer-Policy: same-origin` evita vazamento (NFR-SEC-07). `make check-log-redaction` verifica isso (requisição com token, e-mail e `search` fictícios e `grep` nos logs do proxy e do `web`). **Limite conhecido:** o `error_log` do Nginx cita a linha da requisição em erro de upstream; em produção deve ir a um destino com a mesma proteção do log de acesso. O token de redefinição, além disso, nasce dentro do worker e não passa por payload nem por log, e o redator de logs da aplicação troca por `[redacted]` as chaves sensíveis em qualquer profundidade (`token`, `password`, `email`, `document`, cookies, chaves de storage e URLs assinadas).

### 2.7 Campos que o cliente nunca informa (BR-SEC-01, BR-TEN-02)

`company_id`, `id`, `created_at`, `updated_at`, `created_by`, `archived_at`, `deleted_at`, `status` de ordem, `number`, totais e custos de linha, `*_at` de marcos, `assigned_*`, `joined_at`, `email_delivery_mode`, `currency_locked`. Qualquer propriedade fora do schema de escrita responde `422` com erro `field_not_allowed` no campo (os schemas usam `additionalProperties: false`). A API rejeita em vez de ignorar em silêncio, porque torna o teste de mass assignment (US-SEC-11) e o de `company_id` forjado (US-SEC-03) determinísticos e evita o cliente achar que gravou algo. BR-TEN-02 aceita "ignorar ou rejeitar (422)"; A criação de ordem rejeita `technician_id` e `scheduled_at`. Referência a ID de outro tenant **no corpo** é `422 invalid_reference` (BR-TEN-05), nunca `404`; ID **na rota** de outro tenant é `404` (BR-TEN-04).

### 2.8 Permissões na API

- `GET /auth/me` devolve `permissions` como objeto `código -> escopo` (`all`, `own`, `portal`), só com as permissões **efetivas na versão atual** (BR-PER-11). Exemplo: `{"customers.view": "all", "work_orders.view": "own"}`. Vem da matriz versionada (BR-PER-03).
- `GET /roles` e `GET /permissions` (somente leitura, `users.view`) alimentam a aba "Papéis e permissões". Não existe CRUD de papéis (BR-PER-02).
- Cada operação do OpenAPI declara `x-required-permission` e `x-allowed-roles` (a matriz de `business-rules.md` §3.2 é a fonte) e, quando há escopo, o texto "Escopo do Technician".
- Permissão com escopo `own` filtra **na consulta**: listagem do Technician traz só o que é dele e item alheio dá `404` antes de qualquer `403` (`auth-authz.md` §9.1).

## 3. Respostas e erros

### 3.1 Formato de sucesso: envelope `data`

**Decisão:** todo sucesso com corpo usa envelope.

```json
{ "data": { "id": "0193a5c2-...", "name": "Climatização" } }
```

```json
{ "data": [ { "id": "..." } ],
  "meta":  { "page": 1, "per_page": 25, "total": 58, "last_page": 3, "from": 1, "to": 25 },
  "links": { "first": "/api/v1/customers?per_page=25&page=1", "last": "...", "prev": null, "next": "/api/v1/customers?per_page=25&page=2" } }
```

| Critério | Envelope `data` | Corpo "nu" |
|---|---|---|
| Evolução sem quebra | Pode ganhar `meta`, `links`, `included` depois | Qualquer metadado quebra o formato |
| Laravel | É o padrão de `JsonResource` e `paginate()` | Exige desligar o `wrap` |
| Cliente tipado | Tipos gerados do OpenAPI ficam regulares | Coleção e item têm formas diferentes |
| Custo | 1 nível a mais | Nenhum |

Regras: `204` não tem corpo; ações sem retorno útil (`archive`, `logout`, troca de senha) usam `204`; `202` (`forgot-password`) devolve `{"data":{"status":"accepted"}}`. Erros **não** usam envelope (3.2).

### 3.2 Formato de erro: Problem Details (RFC 9457)

`Content-Type: application/problem+json`. Membros padrão: `type`, `title`, `status`, `detail`, `instance`. Extensões do ServiceFlow: **`code`** (estável, `snake_case`), **`request_id`** (igual a `X-Request-Id`) e, no `422`, **`errors`** por campo. Atende NFR-REL-05 (código HTTP, código de erro estável, mensagem, `request_id`, erros por campo, sem *stack trace*).

```json
{
  "type": "urn:serviceflow:problem:validation_failed",
  "title": "Dados inválidos",
  "status": 422,
  "detail": "Um ou mais campos são inválidos.",
  "instance": "/api/v1/customers",
  "code": "validation_failed",
  "request_id": "01JFA2K9X4Q7M3T8V5B6N0ZRWD",
  "errors": {
    "document": [ { "code": "document_invalid", "message": "O documento informado é inválido." } ],
    "email":    [ { "code": "contact_required", "message": "Informe e-mail ou telefone." } ]
  }
}
```

| Decisão | Justificativa |
|---|---|
| RFC 9457 em vez de formato próprio | Padrão do IETF, ferramentas conhecem `application/problem+json`, e já separa o que é do HTTP do que é nosso |
| `type` como `urn:serviceflow:problem:{code}` | Não há site público para hospedar páginas de problema; a RFC aceita qualquer URI. Se um dia existir documentação pública, troca-se por URL sem mudar `code` |
| `code` estável, `title` por código, `detail` por ocorrência | A interface decide e traduz por `code` (i18n); `detail` é fallback legível, nunca contém CPF/CNPJ, senha, token nem dado de outro tenant (BR-SEC-04) |
| `errors` com `code` + `message` por campo | Laravel entrega só texto por padrão; um *handler* único mapeia a regra de validação para o código (tabela 3.5). Custo: um mapa de regras para códigos |
| Chave de campo | Nome do campo do corpo; aninhado com ponto e índice (`specialties.1`, `address.postal_code`); erro geral de linha no campo `_` não é usado |
| Língua | `detail` e `message` seguem `Accept-Language` (`pt-BR` ou `en`), padrão `pt-BR`. O cliente nunca depende do texto |
| Sem vazamento | `404` não diz se o recurso existe em outro tenant; `500` não traz detalhe interno (NFR-REL-05) |

Extensões por tipo de erro (todas opcionais e aditivas):

| Extensão | Em que erros | Conteúdo |
|---|---|---|
| `errors` | `422` | Mapa campo para lista de `{code, message}` |
| `blocking_orders`, `blocking_orders_total` | `409` de arquivamento ou desativação bloqueado (BR-CUS-12, BR-TEC-03) | Até 50 itens `{id, number, status}` e o total |
| `existing_customer_id`, `existing_archived` | `409 customer_document_duplicate` (BR-CUS-05) | Cliente já existente na própria empresa; uma versão futura acrescenta `restorable` |
| `retry_after_seconds` | `429` | Igual ao cabeçalho `Retry-After` |

### 3.3 Cabeçalhos de resposta comuns

`X-Request-Id` em **toda** resposta (sucesso e erro); `Cache-Control: no-store` em respostas autenticadas (BR-TEN-09); `X-Content-Type-Options: nosniff` e demais cabeçalhos de segurança são definidos no proxy (NFR-SEC-07). Respostas autenticadas incluem `X-Session-Idle-Expires-At` e `X-Session-Absolute-Expires-At` para o temporizador do aviso de sessão (`auth-authz.md` §6.1). Ambos são RFC 3339 em UTC com `Z`; `AttachSessionHeaders` os põe em toda resposta cuja requisição tem usuário autenticado na sessão, **sem filtrar por rota nem status** (junto de `Cache-Control: no-store, private`); o instante de inatividade se move a cada requisição e o absoluto nunca; a resposta que encerra a sessão (logout, `401`) não os traz. O corpo de `GET /auth/me`, do login e do `keep-alive` repete os instantes e acrescenta `remember`. Cabeçalhos de segurança do proxy no MVP: `X-Content-Type-Options: nosniff`, `Referrer-Policy: same-origin`, `X-Frame-Options: DENY` e `X-Request-Id` em toda resposta; CSP da aplicação e HSTS não fazem parte do MVP; sem `X-Powered-By`.

### 3.4 Catálogo de `code` (HTTP)

Os códigos são parte do contrato: nunca reaproveitados nem renomeados dentro da `v1`. Os das ordens de serviço estão na seção 16.1.

| `code` | HTTP | Quando |
|---|---|---|
| `unauthenticated` | 401 | Sem sessão |
| `session_expired` | 401 | Inatividade (2 h) ou limite absoluto vencido: 12 h, ou 30 dias na sessão com "lembrar-me" (BR-USR-09) |
| `session_revoked` | 401 | Vínculo desativado, senha trocada em outra sessão (BR-USR-06, BR-USR-07) |
| `forbidden` | 403 | Falta a permissão (BR-PER-09) |
| `owner_protected` | 403 | Tentativa de rebaixar, desativar ou alterar o Owner por quem não é ele (BR-TEN-12) |
| `role_hierarchy_violation` | 403 | Administrator agindo sobre Administrator ou sobre papel fora do seu alcance (BR-USR-03) |
| `invitation_role_not_allowed` | 403 | Convite para papel que o convidante não pode atribuir (BR-USR-03) |
| `field_forbidden` | 403 | Campo que exige permissão que o ator não tem, ex.: `reference_price` sem `finance.view`; reutilizado por `unit_cost` de material, `visibility=customer` de comentário e anexo, e `technician_id` no painel |
| `not_found` | 404 | Rota ou recurso inexistente, de outro tenant ou fora da visibilidade (BR-TEN-04) |
| `method_not_allowed` | 405 | Método não suportado em rota existente (ex.: criar papel, BR-PER-02) |
| `document_not_found` | 404 | Revelar documento de cliente que não tem documento |
| `customer_document_duplicate` | 409 | CPF/CNPJ já existe na empresa, inclusive arquivado (BR-CUS-05) |
| `customer_has_open_orders` | 409 | Arquivar com ordens não terminais (BR-CUS-12) |
| `customer_archived` | 409 | Alterar filhos ou dados de cliente arquivado |
| `asset_serial_duplicate` | 409 | Número de série repetido no cliente (BR-CUS-10) |
| `service_category_name_taken` | 409 | Nome de categoria repetido (BR-SVC-01) |
| `service_name_taken` | 409 | Nome de serviço repetido (BR-SVC-02) |
| `service_category_has_active_services` | 409 | Arquivar categoria com serviços ativos |
| `service_archived` | 409 | Editar serviço arquivado |
| `technician_has_active_orders` | 409 | Desativar, arquivar ou tirar o papel de técnico com ordens `assigned`, `scheduled`, `in_progress` ou `waiting` (BR-TEC-03) |
| `technician_profile_exists` | 409 | Segundo perfil para o mesmo usuário |
| `technician_already_active`, `technician_already_inactive` | 409 | Reativar ativo, desativar inativo |
| `technician_role_mismatch` | 409 | Reativar o perfil de um usuário que já não tem o papel de técnico (BR-TEC-01) |
| `user_already_member` | 409 | Convidar membro ativo da própria empresa (BR-USR-11) |
| `user_already_active`, `user_already_inactive` | 409 | Reativar ativo, desativar inativo |
| `owner_cannot_be_deactivated` | 409 | O próprio Owner tenta se desativar (BR-TEN-12) |
| `cannot_deactivate_self` | 409 | Ninguém desativa a si mesmo |
| `invitation_already_accepted` | 409 | Reenviar ou revogar convite aceito (US-TEN-08) |
| `invitation_account_conflict` | 409 | Aceite por conta já vinculada a outra empresa na v1, só ao dono do e-mail (BR-USR-11) |
| `currency_locked` | 409 | Trocar moeda com valores registrados (BR-TEN-13) |
| `invitation_invalid` | 410 | Token de convite inexistente, **malformado**, expirado, usado ou substituído, sem distinguir (BR-USR-02) |
| `payload_too_large` | 413 | Corpo acima de 1 MB (NFR-PERF-07). Verificado pelo `Content-Length` antes da sessão; **acima de 2 MB** (`client_max_body_size 2m` do Nginx) quem responde é o próprio Nginx, com um `413` que **não** é `problem+json` |
| `unsupported_media_type` | 415 | Corpo que não é `application/json` |
| `csrf_token_mismatch` | 419 | Token CSRF ausente ou inválido (BR-SEC-07) |
| `validation_failed` | 422 | Falha de validação, com `errors` |
| `invalid_credentials` | 422 | Login ou aceite com senha errada, e-mail inexistente ou sem vínculo (BR-USR-08) |
| `reset_token_invalid` | 422 | Token de redefinição inválido, expirado ou usado, **e também e-mail inexistente** no `POST /auth/reset-password`: a mesma resposta nos dois casos, para não enumerar contas (US-TEN-03, BR-USR-08) |
| `idempotency_key_reuse` | 422 | Mesma chave com payload diferente (BR-WO-04) |
| `rate_limited` | 429 | Limite excedido, com `Retry-After` (BR-SEC-02) |
| `internal_error` | 500 | Erro inesperado |
| `service_unavailable` | 503 | Dependência fora (Redis), sem corromper dados (NFR-REL-11) |

### 3.5 Catálogo de `code` de campo (dentro de `errors`)

| `code` | Regra de validação de origem | Observação |
|---|---|---|
| `required` | obrigatório ausente | |
| `invalid_format` | formato, tipo ou padrão | CEP, UF, decimal |
| `invalid_choice` | valor fora do enum | |
| `too_short`, `too_long` | tamanho de texto ou lista | |
| `out_of_range` | faixa numérica | duração de 5 a 1440 |
| `email_invalid`, `email_taken` | e-mail | `email_taken` só no cadastro de empresa |
| `password_too_short`, `password_too_common`, `password_compromised` | política BR-USR-07 | a mensagem fala da senha digitada, nunca de terceiros |
| `current_password_invalid` | troca de senha | |
| `document_invalid`, `document_type_mismatch` | CPF/CNPJ (BR-CUS-02/03) | sem repetir o valor |
| `contact_required` | e-mail ou telefone obrigatório (BR-CUS-01) | |
| `primary_required`, `primary_replacement_required` | contato principal (BR-CUS-07) | |
| `invalid_reference` | ID do corpo inexistente, de outro tenant ou de outro cliente (BR-TEN-05, BR-CUS-10) | |
| `reference_inactive` | ID do corpo que existe na empresa mas não pode ser usado agora: cliente arquivado, serviço inativo ou arquivado (BR-CUS-12, BR-SVC-03, `422` na criação de ordem e na troca do serviço ou do cliente) | o campo diz qual |
| `date_before_created` | prazo manual anterior à criação da ordem (BR-WO-16), na criação (anterior a agora) e na edição (anterior a `created_at`) | |
| `upload_invalid` | envio de logotipo expirado ou divergente | |
| `field_not_allowed` | propriedade fora do schema ou de sistema (2.7) | |

## 4. Paginação

Toda coleção é paginada (NFR-PERF-06). Padrão 25, máximo 100; `per_page` acima de 100 responde `422` em vez de limitar em silêncio. Nenhuma resposta passa de 100 itens.

| Tela ou coleção | Estilo | Por quê |
|---|---|---|
| Lista de clientes (SCR-14), técnicos (SCR-18), serviços (SCR-17), usuários, convites, **lista de ordens (SCR-08)**, filhos de cliente | **Deslocamento** (`page`, `per_page`) com `total` | As telas mostram "Página 1 de 3", "1 a 25 de 42" e "Por página [25]" (SCR-08); o volume de referência (20 mil ordens) cabe em `COUNT` com índice por tenant |
| Linha do tempo da ordem, comentários, **colunas do Quadro** (SCR-09) e, numa versão futura, log de notificações e audit log | **Cursor** (`cursor`, `limit`) sem total (no Quadro, `total` por coluna) | Listas append-only que só crescem; a interface rola ou "carrega mais"; o `COUNT` e o deslocamento ficam caros e instáveis com inserções |
| Papéis e permissões (`GET /roles`, `GET /permissions`) | **Sem paginação**, coleção limitada (5 papéis; catálogo semeado) | Exceção explícita e marcada com `x-bounded-collection`; nunca passa de 100 itens; exceção a NFR-PERF-06 |

`PageMeta`: `page`, `per_page`, `total`, `last_page`, `from`, `to`. `PageLinks`: `first`, `last`, `prev`, `next` (caminhos relativos, `null` quando não há). `CursorMeta`: `limit`, `has_more`, `next_cursor`, `prev_cursor` (opacos). O parâmetro do cursor é `limit` (ADR-0010 item 4), não `per_page`; padrão 25, máximo 100, acima disso `422`. Ordenação padrão é sempre determinística com `id` como desempate, para a página não repetir nem pular itens. Custos: o `total` exige um `COUNT` por requisição; se o `COUNT` pesar em clientes ou ordens, a evolução é o cursor com total aproximado, sem mudar `meta` (campo `total` opcional).

## 5. Filtros e ordenação

- **Filtros** são parâmetros de query planos, sem `filter[...]`: `search` (busca por trecho, sem diferenciar maiúsculas; nome definido no ADR-0010 item 5), `status`, `type`, `role`, `category_id`, `include_archived`, `include_inactive`. Cada operação lista os seus no OpenAPI. Várias opções no mesmo filtro, quando existirem, vão separadas por vírgula (`status=open,assigned`), definido em parâmetros com `style: form, explode: false`.
- **Arquivados e inativos ficam de fora por padrão** (BR-SVC-03, BR-CUS-12); `include_archived=true` e `include_inactive=true` os incluem. Clientes arquivados continuam acessíveis por id para o histórico.
- **`search` é busca por trecho** (`ILIKE` com índice trigrama, `data-model.md` §1.7). Tem mínimo de 2 caracteres em clientes. **Documento não é filtro de query:** só `POST /customers/search` (2.6).
- **Ordenação:** `sort=campo` ou `sort=-campo`, lista separada por vírgula, **lista de campos permitidos por operação** (nunca coluna arbitrária). Campo fora da lista responde `422`. Prioridade de ordem ordena pelo peso numérico e número de ordem por `number_seq`, não pela string (`data-model.md` §5.1).
- Parâmetro desconhecido na query é **ignorado** (diferente do corpo, 2.7), para não quebrar links antigos e *prefetch*. Parâmetro conhecido com valor inválido responde `422`.

## 6. Validação

1. Toda entrada passa por Form Request com lista de campos permitidos (BR-SEC-01, NFR-SEC-04); validação só no servidor conta, a do cliente é conforto.
2. `Content-Type: application/json` obrigatório em corpo (senão `415`); corpo acima de 1 MB dá `413` (NFR-PERF-07).
3. Textos são puros, sem HTML (BR-SEC-05); a API não sanitiza e a interface escapa na saída. Espaços nas pontas são removidos; string vazia em campo anulável vira `null`.
4. Normalização antes de validar e gravar: e-mail em minúsculas (BR-USR-01, BR-CUS-06), telefone em dígitos com DDI, CEP em 8 dígitos, documento sem máscara (BR-CUS-02).
5. `422` traz **todos** os erros que puder detectar de uma vez (`errors`), não só o primeiro.
6. Validação de referência: todo ID no corpo é checado contra `company_id` do contexto e, onde o modelo exige, contra o mesmo cliente (BR-TEN-05, BR-CUS-11); falha dá `422 invalid_reference`.
7. A validação de **formato** (Form Request) vem antes do `409` de **unicidade**, que só o banco consegue conferir sobre valores bem formados. O `409` de **estado** (transição de ordem) vem **antes** do `422` dos campos específicos da ação: o Form Request só valida formato básico e a Action trava a linha, confere o estado e só então valida os campos da ação (7.2).

## 7. Status HTTP e precedência

### 7.1 Tabela de status

| Status | Uso | Corpo |
|---|---|---|
| `200` | Leitura, alteração, ação com retorno | envelope `data` |
| `201` | Criação, com `Location` | envelope `data` |
| `202` | Aceito para processamento assíncrono (redefinição de senha, resposta neutra) | `data.status` |
| `204` | Sem retorno útil (`logout`, `archive`, `DELETE`, troca de senha) | nenhum |
| `302` | Só no **fallback** do ADR-0006 (URL pré-assinada direta), não usado no desenho adotado: `GET /companies/current/logo` e `GET .../attachments/{id}/content`. No desenho adotado ambos respondem `200` com o corpo entregue pelo Nginx via `X-Accel-Redirect` | nenhum |
| `401` | Sem sessão válida (inclui expirada e vínculo desativado) | problem |
| `403` | Visível, mas sem permissão | problem |
| `404` | Inexistente, de outro tenant ou fora da visibilidade | problem |
| `405` | Método não suportado em rota existente | problem |
| `409` | Conflito de estado ou unicidade | problem |
| `410` | Link de convite inválido | problem |
| `413`, `415` | Corpo grande demais, tipo de mídia | problem |
| `419` | CSRF | problem |
| `422` | Validação, credencial inválida, token de redefinição inválido | problem |
| `429` | Rate limit, com `Retry-After` | problem |
| `500`, `503` | Erro inesperado, dependência fora | problem |

Não existem `400` (usa-se `422`) nem `406` (o servidor força JSON, sem redirecionar). Rota inexistente dá `404`; método não suportado em rota existente (ex.: `POST /roles`, BR-PER-02) dá `405` com o cabeçalho `Allow` e `code=method_not_allowed`.

### 7.2 Precedência (`auth-authz.md` §10)

Ordem em que as condições são avaliadas; a primeira que falha é a resposta:

**429 → 419 → 401 → 404 → 403 → 409 → 422**

- O `429` vem primeiro. O `419` entra logo depois e antes do `401` por vir do middleware de CSRF, que roda antes da sessão (`auth-authz.md` §10).
- **Coleção sem recurso na rota:** não há `404` possível; falta de permissão é direto `403` (ex.: Technician em `GET /customers`).
- **Recurso na rota:** `404` (tenant e visibilidade) antes de `403` (permissão). Technician que fecha ordem alheia recebe `404`; que fecha a própria ordem em `in_progress` recebe `403`.
- **Login:** credencial inválida é `422 invalid_credentials`, **não** `401`, para a interface não tratá-la como sessão expirada. Senha correta depois de excesso de tentativas é `429`.
- **Aceite de convite:** token inválido é `410`; senha atual errada de conta existente é `422 invalid_credentials`; conflito de empresa é `409`, só depois de a senha provar a posse do e-mail.
- **`409` e `422`:** para **estado** (transição de ordem), o `409` vem antes: a API trava a linha, confere o estado e só então valida os campos da ação. Para **unicidade** (documento, nome de serviço, número de série), o banco só consegue conferir valores já bem formados; portanto vale **`422` de formato antes de `409` de unicidade**. Exemplo: documento mal formado e duplicado responde `422`.
- Falha de rede, `500` e `503` não entram na ordem.
- A ordem `429`, `419`, `401` é garantida por uma lista de prioridade de middleware própria, também atrás do Nginx e com `X-Forwarded-For` forjado. **Consequência:** uma mutação enviada depois que o servidor perdeu a sessão recebe `419`, não `401` (o token CSRF não confere com a sessão nova); o cliente renova o cookie e repete **uma** vez, e a repetição recebe `401 unauthenticated`.

## 8. Cabeçalhos, CSRF e cookies (Sanctum SPA)

### 8.1 Requisição

| Cabeçalho | Quando | Regra |
|---|---|---|
| `Accept: application/json` | Sempre | Sem ele o Laravel pode redirecionar em erro; o servidor força JSON mesmo assim (documentação do Sanctum) |
| `Content-Type: application/json` | Com corpo | Senão `415` |
| `X-XSRF-TOKEN` | Toda requisição `POST`, `PUT`, `PATCH`, `DELETE`, **inclusive as públicas** (login, cadastro, esqueci a senha, aceite) | Valor URL-decodificado do cookie `XSRF-TOKEN`; ausente ou inválido: `419` |
| `Origin` ou `Referer` | Enviado pelo navegador | O Sanctum exige um dos dois em requisições do SPA; origem fora da lista de confiança perde a sessão |
| `X-Request-Id` | Opcional | Aceito se tiver até 64 caracteres `[A-Za-z0-9._-]`; senão a API gera (NFR-OBS-01) |
| `Accept-Language` | Opcional | `pt-BR` ou `en` para as mensagens de erro |
| `Idempotency-Key` | **Obrigatório** em `POST /work-orders` (BR-WO-04); **opcional** no pedido de URL de upload de anexo e em `POST /customers` (ADR-0010 item 6); ignorado nas demais operações | Seção 10 |

### 8.2 Sequência e cookies

1. `GET /sanctum/csrf-cookie` (fora de `/api/v1`, `204`): define o cookie `XSRF-TOKEN`. Repetir depois de `419`, login, logout e troca de senha (o token é regenerado). O OpenAPI usa um `servers` no nível do caminho para essa rota.
2. `POST /api/v1/auth/login` com `X-XSRF-TOKEN`: define o cookie de sessão (guard `web`).
3. Chamadas seguintes: cookies automáticos (`credentials: 'include'` ou mesma origem) mais `X-XSRF-TOKEN` nas mutações.
4. `419`: o cliente renova o cookie e repete **uma** vez.

| Cookie | Atributos | Legível por JS |
|---|---|---|
| Sessão (`serviceflow_session`; em HTTPS `__Host-serviceflow_session`) | `HttpOnly`, `SameSite=Lax`, `Path=/`, sem `Domain`; `Secure` no HTTPS. O prefixo `__Host-` **é usado em HTTPS** e acompanha o esquema da requisição (modo `auto`; `strict` em produção; `plain` é o fallback sem prefixo). Vida de 30 dias, maior que a sessão do servidor, para distinguir `session_expired` de `unauthenticated` | não |
| `XSRF-TOKEN` | `SameSite=Lax`, `Secure` no HTTPS; precisa ser legível para o cliente copiar para o cabeçalho; regenerado no login, no logout e na troca de senha | sim |
| "Lembrar-me" (`serviceflow_remember`; em HTTPS `__Host-serviceflow_remember`) | `id.segredo` cifrado, `HttpOnly`, `SameSite=Lax`, dura até o `expires_at` do token. Estende a sessão até 30 dias **da emissão** (sem ele vale 12 h). O token fica no servidor, **um por aparelho** (`user_remember_tokens`), **sem rotação a cada uso**: o logout apaga só o do aparelho, e a troca ou a redefinição de senha apagam todos (BR-USR-09). O `remember_token` do Laravel não é usado | não |

Sem token de API no navegador, nada em `localStorage` (BR-SEC-07); o OpenAPI declara `sessionCookie` e `csrfHeader` como `securitySchemes` (`apiKey` em cookie e em cabeçalho; o OpenAPI 3.1 não tem tipo próprio para cookie de sessão). Tokens pessoais do Sanctum não são emitidos (nenhum caso de uso). CORS: origem única via proxy, sem CORS; com subdomínios, lista de origens e credenciais (`auth-authz.md` §7).

**Detalhes do fluxo:** a rota do cookie CSRF é `GET /sanctum/csrf-cookie` (`204`); o middleware de CSRF do Laravel 13 (`PreventRequestForgery`, que também aceita `Sec-Fetch-Site: same-origin`, declarado pelo navegador) convive com o fluxo por token do Sanctum, e o contrato continua mandando `X-XSRF-TOKEN` em toda mutação (`419` sem ele); a origem declarada (`Origin` ou `Referer`) fora da lista de domínios também dá `419` (`EnsureTrustedOrigin`); o mesmo comportamento vale atrás do proxy em HTTP (8088) e HTTPS (8443), e `X-Forwarded-Proto` decide o nome e o `Secure` dos cookies.

### 8.3 Sessão

Instantes de expiração chegam no login, em `GET /auth/me`, em `POST /auth/session/keep-alive` e nos cabeçalhos de toda resposta autenticada. O cliente **não** faz polling: qualquer requisição autenticada renova a inatividade. `keep-alive` renova só a inatividade; o limite absoluto (12 h, ou 30 dias com "lembrar-me") não se renova. `401` carrega `session_expired` ou `session_revoked` (ou `unauthenticated` quando o navegador já descartou o cookie; a interface trata os três do mesmo modo).

## 9. Rate limits (BR-SEC-02)

Valores iniciais, configuráveis por variável de ambiente, contadores em Redis (Valkey; `auth-authz.md` §12). Excesso: `429` com `Retry-After` (segundos) e `retry_after_seconds` no corpo; o limite é avaliado antes de qualquer outra checagem. Cabeçalhos `X-RateLimit-Limit` e `X-RateLimit-Remaining` são informativos; o cliente só depende de `Retry-After`.

| Grupo (`x-rate-limit-group`) | Limite | Chave | Operações |
|---|---|---|---|
| `login` | 5/min por e-mail+IP; 20/min por IP; atraso de 15 min após 10 falhas em 15 min | e-mail normalizado + IP | `POST /auth/login`; a verificação de senha em `POST /invitations/{token}/accept` conta no mesmo contador |
| `password-reset` | 3/h por e-mail; 10/h por IP | e-mail, IP | `POST /auth/forgot-password` |
| `register-company` | 5/h por IP | IP | `POST /auth/register-company` |
| `invitation-accept` | 10/min por IP | IP | `GET /invitations/{token}`, `POST /invitations/{token}/accept` |
| `invitation-send` | 50/h por empresa (avaliado após a sessão) | `company_id` | `POST /invitations`, `POST /invitations/{id}/resend` (somam) |
| `customer-search` | 10/min e 60/h por usuário (vale **além** do `api-authenticated`; o documento inválido conta; o excesso é logado com usuário e empresa, nunca com o documento) | `user_id` (avaliado após o tenant) | `POST /customers/search`, e `POST /customers` e `PATCH /customers/{id}` **quando o corpo traz `document`** (somam) |
| `upload-url` | 30/min por usuário | `user_id` | `POST /companies/current/logo/upload-url` e `.../confirm` |
| `api-authenticated` | 120/min por usuário | `user_id` | todas as demais operações autenticadas (vale **além** do limite específico) |
| `api-anonymous` | 60/min por IP | IP | `GET /sanctum/csrf-cookie`, `POST /auth/reset-password` |

BR-SEC-02 não fixa limite para `POST /auth/reset-password`; vale 10/h por IP, igual ao limite por IP da solicitação. O limite da decisão de orçamento (10/min por usuário) passa a valer com os orçamentos, numa versão futura. Limites **por empresa** (`invitation-send`) só podem ser avaliados depois da autenticação, quando o `TenantContext` existe: a ordem real é 429 por IP e usuário, 401, depois o 429 por empresa. Atrás de proxy, os proxies confiáveis precisam estar configurados para o IP real contar (`auth-authz.md` §12: o Nginx substitui `X-Forwarded-For` pelo endereço real do par).

## 10. Idempotência

- **Escopo (BR-WO-04):** `Idempotency-Key` com escopo `(company_id, user_id, rota)` mais hash SHA-256 do corpo canônico, válida por 24 h. Mesma chave e mesmo payload devolvem a **resposta original gravada** (mesmo status e corpo do primeiro sucesso, guardados em `idempotency_keys`, `data-model.md` §5.2) com o cabeçalho `Idempotency-Replayed: true`; mesma chave com payload diferente dá `422 idempotency_key_reuse`; a mesma chave de outro usuário ou empresa é uma chave nova e nunca devolve recurso alheio.
- **Onde vale:** **obrigatório** apenas em `POST /work-orders` (o cliente gera o UUID ao abrir o formulário e o reenvia em retentativa por rede ou `429`); cabeçalho ausente: `422 idempotency_key_required`. **Opcional** em `POST /work-orders/{id}/attachments` (pedido de URL de upload) e em `POST /customers` (impede duplicidade por duplo clique; com a chave, repetir o pedido de upload devolve a resposta original gravada, isto é, o mesmo anexo, sem criar outro `pending`). O mecanismo é a linha `idempotency_keys` gravada na mesma transação do fato (`data-model.md` §5.2, ADR-0010).
- **Demais operações:** declaram `x-idempotency: not_applicable`. A repetição de `POST` de cadastro (convite) é tratada por regra de negócio: convite repetido ao mesmo e-mail é reenvio (`data-model.md` §5.4). Nas criações sem a chave, a interface desabilita o botão durante o envio.
- `PUT`, `PATCH` e `DELETE` são idempotentes por semântica; `POST` de ação repetido devolve `409` (estado já aplicado), sem efeito duplo.

## 11. Concorrência e controle de versão

| Escopo | MVP | Versão futura |
|---|---|---|
| Edição de campos (clientes, serviços, técnicos, empresa, ordem) | **Última gravação vence** (BR-WO-32); sem `ETag`, sem `If-Match`, sem `lock_version` nas respostas; cada edição de ordem grava `field_updated` antes/depois | Campo `lock_version` (inteiro) em recursos editáveis; cliente envia `If-Match: "<lock_version>"`; versão antiga: `409 stale_version`; falta do cabeçalho onde é exigido: `428 precondition_required` |
| Transições de ordem (`POST /work-orders/{id}/transitions`) e reatribuir, reagendar | Controle de **estado**: `expected_status` no corpo; estado diferente: `409 invalid_status_transition`; só uma de duas requisições simultâneas vence (BR-WO-32) | Mantém |
| Decisão de orçamento | n/a | Versão do orçamento no corpo, `409` se desatualizada (BR-QUO-04) |
| Unicidade e limites (documento, serial, nome, 30 anexos) | Garantidos por índice único ou trava de linha; conflito vira `409` com código próprio | Mantém |

O estado de interface "versão desatualizada" de SCR-28 e SCR-32 pertence ao portal (evolução futura), não ao MVP. `409` é o status também para versão desatualizada (BR §0.1, "versão desatualizada"), e não `412`, para a interface ter um só tratamento de conflito; `428` é o único status novo e só existe quando o `If-Match` for exigido. A resposta de recurso editável numa versão futura incluirá `ETag` com o mesmo valor, mas as respostas continuam `no-store`.

## 12. Versionamento e compatibilidade

- **Versão na URL:** `/api/v1`. `v1` vale até a v2 ser necessária; não há versão por cabeçalho nem por data. O único consumidor é o frontend do próprio projeto, implantado junto; ainda assim o contrato é tratado como público para os tipos gerados do OpenAPI não quebrarem.
- **Mudanças compatíveis** (permitidas dentro da `v1`): novo endpoint, novo campo opcional na requisição, novo campo na resposta, novo valor de `code` de erro, novo filtro. **Regra para o cliente:** ignorar campos desconhecidos na resposta e tratar enum desconhecido de forma segura (mostrar o valor cru).
- **Mudanças incompatíveis** (exigem `v2` ou período de depreciação): remover ou renomear campo, endpoint ou `code`; mudar tipo, formato ou significado; tornar opcional em obrigatório; mudar status HTTP de um caso. Valores novos de enum são **tratados como compatíveis** só porque o cliente deve tolerá-los (por isso o enum de `Permission.phase` e dos status de ordem aparece como "pode crescer" no OpenAPI).
- **Depreciação:** cabeçalhos `Deprecation` e `Sunset` (RFC 9745 e RFC 8594) por pelo menos uma versão, mais registro na documentação da API.
- **Versões futuras:** rotas e campos de funcionalidades futuras não existem antes delas (BR-PER-11). Recursos previstos (equipes, agenda, orçamentos, portal `/portal/*`, planos) entram como caminhos novos, sem alterar os atuais.
- Os schemas de **resposta** aceitam campos adicionais; os de **requisição** são fechados (`additionalProperties: false`, 2.7).

## 13. Documentação, geração e testes de contrato

- O OpenAPI é **escrito à mão** e é o contrato. Nenhum gerador a partir do código é usado: Scramble e L5-Swagger foram testados no Laravel 13 e não adotados (ADR-0018).
- O arquivo é um OpenAPI 3.1 válido, com todas as `$ref` resolvidas, exemplos válidos contra os schemas e `operationId` único; cada operação traz `x-user-stories`, `x-required-permission` e as respostas de erro. `make check-openapi` valida o documento e todos os exemplos.
- Os testes de contrato comparam as rotas implementadas com as operações do arquivo (NFR-MNT-09) e validam respostas contra os schemas; os testes de isolamento (BR-TEN-16) usam o mesmo arquivo como referência.
- No ambiente local, o contrato é servido como documentação navegável (Redoc) em `/api/dev/docs`.
- Os tipos TypeScript do frontend são gerados do OpenAPI (`make api-types`, `openapi-typescript` 7.13.0, que exige TypeScript 5.x, ADR-0018).

## 14. Componentes compartilhados

Tudo abaixo está em `components` de `openapi.yaml`; operações novas (inclusive as futuras) **referenciam por `$ref`, não redefinem**.

| Tipo | Nomes |
|---|---|
| Respostas de erro | `Unauthenticated` (401), `Forbidden` (403), `NotFound` (404), `CsrfMismatch` (419), `ValidationFailed` (422), `TooManyRequests` (429), `PayloadTooLarge` (413), `ServerError` (500), `ServiceUnavailable` (503). Para `409` e para `422` específicos, definir resposta inline com `application/problem+json`, schema `Problem` (ou `ValidationProblem`, `BlockedByOrdersProblem`) e exemplo |
| Schemas de erro | `Problem`, `ValidationProblem`, `FieldError`, `BlockedByOrdersProblem`, `WorkOrderConflictProblem`, `DuplicateDocumentProblem`, `RateLimitProblem` |
| Paginação | Parâmetros `Page`, `PerPage`, `Cursor`, `Limit`; schemas `PageMeta`, `PageLinks`, `CursorMeta`, `BoardColumnMeta`. Lista nova: `XListResponse` = `{data: [X], meta: PageMeta, links: PageLinks}`; item novo: `XResponse` = `{data: X}` |
| Outros | Parâmetros `IdempotencyKey`, `IdempotencyKeyRequired`, `RequestIdHeader`, `AcceptLanguage`; cabeçalhos `XRequestId`, `RetryAfter`, `Location`, `SessionIdleExpiresAt`, `SessionAbsoluteExpiresAt`; schemas `RoleKey`, `Phase`, `PermissionScope`, `BlockingOrder` |
| Segurança | `sessionCookie` e `csrfHeader`; operação autenticada de mutação usa `security: [{sessionCookie: [], csrfHeader: []}]` |
| Extensões por operação | `x-required-permission`, `x-allowed-roles`, `x-user-stories`, `x-business-rules`, `x-rate-limit-group`, `x-idempotency` (`not_applicable`, `optional` ou `required`), `x-phase` |
| Esqueleto de descrição | Resumo da regra; **Permissão exigida**; **Escopo do Technician**; **Multi-tenancy**; **Regras de negócio**; **Rate limit**; **Idempotency-Key**; **Histórias atendidas** |
| IDs | `format: uuid`; instantes `format: date-time` em UTC; dinheiro como string com `pattern`; enums em `snake_case` |

**Regras que ligam as ordens aos demais recursos:**

1. Histórico de ordens do cliente e do técnico: `GET /customers/{customer_id}/work-orders` e `GET /technicians/{technician_id}/work-orders` (com `relation` atual ou anterior), além dos filtros `customer_id` e `technician_id` em `GET /work-orders`. `Customer.active_orders_count` e `Technician.active_orders_count` continuam sendo contagens derivadas.
2. `BlockedByOrdersProblem.blocking_orders[].status` usa o enum `WorkOrderStatus`.
3. `PATCH /work-orders/{id}` nunca altera status, técnico, `scheduled_at`, duração, número (BR-WO-25); as ações usam `expected_status` (BR-WO-32).
4. Criação de ordem rejeita `technician_id`, `scheduled_at` e `company_id` com `422 field_not_allowed`, pela regra 2.7.
5. Material com `unit_cost` sem `finance.view`: `403 field_forbidden` (BR-WO-44).
6. Anexos e logotipo compartilham `PresignedUpload` (**PUT pré-assinado**, ADR-0006) e o ciclo `pending`, `available`, `rejected` (`async-cache-files.md` §4). O logotipo usa verificação síncrona.

## 15. Decisões de contrato e limites do MVP

**Autenticação, convites e usuários**

- O aceite de convite por conta existente é **uma** chamada, com a senha atual no corpo, sem login prévio (o login recusaria quem só tem vínculo inativo).
- Revogar um convite pendente (`POST /invitations/{id}/revoke`) apaga a linha e grava `invitation.revoked`.
- O link de redefinição de senha leva o e-mail na query (`?email=`), porque o corpo da redefinição exige token e e-mail (SCR-04).
- Reativar usuário exige `users.manage`, sem novo convite e sem consultar outras empresas. Com mais de um vínculo ativo, o login usa o mais recente por `joined_at`.
- Desativar um técnico desativa o vínculo do usuário na mesma transação; arquivar implica desativar (BR-TEC-03).
- Tirar o papel `technician` de quem tem ordens ativas responde `409` com a lista; sem ordens ativas, o perfil de técnico é desativado.

**Cadastros e empresa**

- Contato de cliente exige e-mail ou telefone; o `type` do cliente é imutável; cliente arquivado não é editável.
- Arquivar o endereço principal deixa o cliente sem principal até que outro seja marcado.
- Arquivar categoria com serviços ativos responde `409`.
- Revelar o documento usa `POST`, para a resposta não ser cacheada nem repetida por prefetch (BR-PER-12).
- O logotipo é confirmado de forma síncrona (tamanho e assinatura binária), sem estado `pending`, e é entregue pelo Nginx via `X-Accel-Redirect`; o limite é de 10 MB.
- O onboarding (`GET /companies/current/onboarding`) é uma leitura derivada dos dados; "Fazer depois" não é persistido.
- `email_delivery_mode`, campo somente leitura de `/companies/current`, indica o modo de demonstração do e-mail (US-NOT-02).

**Ordens de serviço**

- Há uma **rota única de mudança de status**: `POST /work-orders/{id}/transitions` com `action` e `expected_status` (ADR-0010). Reatribuir, reagendar e resultado têm rota própria (E01, E02, E04).
- Toda ordem devolvida traz `allowed_actions` (estado e permissão do usuário atual), para a interface não reimplementar a matriz.
- `GET /work-orders` separa as abas por `view` (`all`, `overdue`, `no_due_date`; para o Technician, `active` e `completed`); a busca do cabeçalho é `GET /work-orders?search=`, sem endpoint de busca global.
- O Quadro usa `GET /work-orders/board` (colunas com total e primeiros cartões) e `GET /work-orders/board/{status}` (cursor); o Technician recebe `403`.
- `POST .../attachments/{id}/confirm` responde `202` sem tocar o storage: a rejeição de arquivo ausente ou divergente fica com o job. O anexo traz `stage` derivado (`uploading`, `verifying`, `available`, `rejected`).
- O painel é um só `GET /dashboard`, com `from` e `to` como datas inclusivas no fuso da empresa; o Technician que envia `technician_id` recebe `403 field_forbidden`.
- Comentários vêm em ordem cronológica crescente e o histórico, do mais recente ao mais antigo, ambos por cursor.

**Limites de entrada**

- Senha com até 128 caracteres; até 20 especialidades por técnico.
- `internal_notes` do cliente e `instructions` do serviço até 5.000 caracteres; `description` do serviço até 2.000.
- Motivos de ações até 1.000 caracteres, resumo do resultado até 5.000, descrição de material até 255; quantidade como string com até 3 casas.

**Fora do MVP**

- Preferências por usuário (o perfil edita só o nome), verificação de e-mail no cadastro e reautenticação recente para ações sensíveis.
- Notificações não têm endpoint: há só o e-mail de convite e o de redefinição, e os únicos reflexos na API são o `delivery_status` do convite e o `email_delivery_mode` da empresa.
- Não há permissão específica para o histórico por ordem (vale `work_orders.view`, US-WO-33).
- Remover comentário (US-WO-26) e restaurar cliente (US-CUS-10) não constam do OpenAPI.

## 16. Ordens de serviço, anexos, materiais, histórico e painel

### 16.1 Códigos das ordens (complementam os catálogos 3.4 e 3.5)

| `code` | HTTP | Quando |
|---|---|---|
| `invalid_status_transition` | 409 | Status atual diferente de `expected_status`, par `(action, status)` fora da matriz de 18 transições (inclui T19, que é evolução futura) ou repetição de transição já aplicada (BR-WO-T00, BR-WO-32). Corpo: `current_status`, `expected_status`, `action`, `allowed_actions` |
| `work_order_locked` | 409 | Escrita em ordem `closed` ou `cancelled`: campos, atribuição, agenda, comentário, anexo, material, transição (BR-WO-31) |
| `action_not_allowed_in_status` | 409 | Ação que não muda status em estado que não a admite: reatribuir fora de `assigned`, `scheduled`, `waiting`; reagendar fora de `scheduled`; resultado em `open`, `assigned`, `scheduled`; material fora de `in_progress`, `waiting`, `completed` (BR-WO-22, BR-WO-44, BR-WO-E04) |
| `field_not_editable` | 409 | `PATCH` de campo que o status atual não permite (BR-WO-30). Corpo: `fields`, `current_status` |
| `attachment_not_pending` | 409 | Confirmar anexo já confirmado, `available` ou `rejected` |
| `idempotency_key_required` | 422 | `POST /work-orders` sem `Idempotency-Key` |

Códigos de campo: `reference_inactive` (técnico inativo, serviço inativo, cliente arquivado em ID do corpo), `date_in_past` (agendar mais de 5 minutos no passado, BR-WO-23), `date_before_created` (prazo anterior à criação, BR-WO-16), `limit_reached` (31º anexo, BR-WO-42), `too_short` (resumo ou justificativa curtos), `out_of_range` (quantidade, tamanho, produto acima do teto).

### 16.2 Transições T01 a T18 em uma rota

`POST /work-orders/{id}/transitions` recebe `action` e `expected_status`. O `expected_status` junto da `action` determina o código da transição, o que resolve as ações que levam a destinos diferentes:

| `action` | Origem (`expected_status`) para destino | Código |
|---|---|---|
| `assign` | `open` para `assigned` | T01 |
| `schedule` | `assigned` para `scheduled` | T03 |
| `unassign` | `assigned` para `open`; `scheduled` para `open` | T04; T09 |
| `unschedule` | `scheduled` para `assigned` | T08 |
| `start` | `assigned` para `in_progress`; `scheduled` para `in_progress` | T05; T07 |
| `pause` | `in_progress` para `waiting` | T11 |
| `resume` | `waiting` para `in_progress` | T14 |
| `reschedule_visit` | `waiting` para `scheduled` | T15 |
| `complete` | `in_progress` para `completed` | T12 |
| `close` | `completed` para `closed` | T17 |
| `reopen` | `completed` para `in_progress` | T18 |
| `cancel` | `open`, `assigned`, `scheduled`, `in_progress`, `waiting` para `cancelled` | T02, T06, T10, T13, T16 |

Os 64 pares origem x destino de BR-WO-T00 são testados por `(action, expected_status)`: o corpo é um `oneOf` discriminado por `action` no OpenAPI, e qualquer par fora da tabela é `409 invalid_status_transition`. Ações sem mudança de status (E01 reatribuir, E02 reagendar, E04 resultado, E03 editar) usam `POST .../reassign`, `POST .../reschedule`, `PUT .../result` e `PATCH`. Nenhuma delas muda o status.

### 16.3 Escopo do Technician nas rotas da ordem

| Rota | Comportamento |
|---|---|
| `GET /work-orders` | Só ordens com atribuição atual a ele; `view=active` (padrão) e `completed`; canceladas fora das duas abas; `view=all`, `overdue`, `no_due_date` dão `422` |
| `GET /work-orders/board`, `POST /work-orders`, `PATCH`, ações de agenda e atribuição | `403` (não tem a permissão ou o escopo `all`); ordem alheia: `404` antes |
| `GET /work-orders/{id}` e filhos | Só próprias; `404` em alheia ou depois da reatribuição; cancelada continua legível ao responsável |
| `transitions` | Só `start`, `pause`, `resume`, `complete` em ordens próprias; demais ações: `403` |
| Comentário, anexo, material | `work_orders.comment`, `attach`, `materials` com escopo `own`; sempre `internal`; sem custo |
| Cliente dentro da ordem | Nome, telefone, contato sem e-mail, endereço, equipamento; nunca CPF/CNPJ, observações internas ou valores (BR-PER-06, BR-PER-07) |
| `GET /dashboard` | `scope=own`, sem filtro de técnico, contagens só como texto |

### 16.4 Nomes de endpoint

| Tema | Nome adotado |
|---|---|
| Cadastro de empresa | `POST /auth/register-company` |
| Convites | `/invitations` (`POST`, `GET`), `/invitations/{id}/resend`, `/invitations/{id}/revoke`; `GET /invitations/{token}`, `POST /invitations/{token}/accept`. A revogação é `POST`, e não `DELETE /invitations/{id}`, para não colidir com `GET /invitations/{token}` |
| Atribuir | `POST /work-orders/{id}/transitions` com `action=assign` |
| Anexos | `POST /work-orders/{id}/attachments` (pedido de URL), `POST .../attachments/{attachment_id}/confirm`, `GET .../attachments/{attachment_id}/content` |
| Recursos de cliente | Aninhados em `/customers/{id}/addresses` e `/assets` |
| Busca por texto | `search` |
| Paginação por cursor | `cursor` e `limit` |
