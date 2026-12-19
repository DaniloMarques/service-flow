# ADR-0010: Estilo da API, formato de erros, paginação, idempotência e controle de concorrência

- **Status:** Aceita
- **Relacionados:** ADR-0003 (sessão, CSRF, 401, 419), ADR-0005 (jobs), ADR-0009 (IDs), ADR-0011 (auditoria), ADR-0013 (cliente de API)

## Contexto

- **Contrato:** API REST versionada em `/api/v1` com convenção de nomes, formato de resposta e de erro, paginação, filtros, ordenação, validação, autenticação, autorização, rate limits, idempotência e versionamento; OpenAPI com parâmetros, erros, autenticação e exemplos, mantido sincronizado. Documentação gerada não substitui explicar regras de negócio e permissões.
- **NFR-REL-05:** 100% das respostas de erro em um único formato JSON, com código HTTP, código de erro estável, mensagem, `request_id` e erros por campo em 422; sem *stack trace*; formato exato definido neste ADR. **NFR-OBS-01:** `request_id` em `X-Request-Id` e no corpo.
- **Precedência de erros (`business-rules.md` §0.1):** **429, 401, 404, 403, 409, 422** (`auth-authz.md` §10), com o `419` (CSRF) logo depois do `429` e `422` de formato antes de `409` de unicidade (`conventions.md` §7.2). Referência a recurso de outro tenant no corpo é 422; no caminho da rota, 404.
- **NFR-PERF-06/07:** toda coleção paginada, padrão 25 e máximo 100 por página; corpo de requisição até 1 MB (413); resposta de lista de 25 itens até 200 KB; compressão habilitada.
- **BR-WO-04:** `Idempotency-Key` em `POST /work-orders`, escopo `(company_id, user_id, rota)` mais hash do payload, validade de 24 h, payload diferente dá 422 `idempotency_key_reuse`. **BR-WO-32, NFR-REL-04:** transições com `expected_status` no corpo; diferença dá 409 sem gravar nada; duas transições simultâneas, uma vence. Edições de campo no MVP: última gravação vence, com `field_updated` antes/depois; `lock_version` numa versão futura.
- **BR-WO-31:** ordem fechada ou cancelada responde 409 `work_order_locked` a escritas.
- Cálculos de dinheiro só no backend, `DECIMAL(12,2)`; UTC na API, fuso da empresa na apresentação. **BR-SEC-01:** nunca aceitar `company_id`, `status`, `number`, totais, `*_at` do cliente (NFR-SEC-04).
- **Pontos em aberto antes deste ADR:** rotas dedicadas (`/assign`) ou `/transitions` com `action`; código para token reutilizado (410 ou 422); `per_page` acima de 100 (limitar ou 422, NFR-PERF-06).

## Opções consideradas

### Formato de erro

**E-A. JSON próprio de envelope fixo:** `{ "error": { "code", "message", "request_id", "errors": { campo: [...] } } }`. Prós: simples; fácil de tipar e testar. Contras: formato não padronizado fora do projeto.

**E-B. RFC 9457 (`application/problem+json`) com membros de extensão** `code`, `request_id` e `errors` (`{ type, title, status, detail, code, request_id, errors }`). Prós: padrão da IETF; cliente e ferramentas genéricas o reconhecem; atende todos os campos de NFR-REL-05; é um padrão consagrado. Contras: o Laravel não o emite nativamente (exige um *exception handler* próprio, igual ao envelope próprio); tipo de mídia diferente pede cuidado no cliente.

**E-C. Formato nativo do Laravel (`message` e `errors`).** Contras: sem código estável nem `request_id`; não cumpre NFR-REL-05.

### Paginação

**P-A. Por deslocamento (`page`, `per_page`) com total.** Prós: telas com número de página e total (SCR-08, SCR-14 usam páginas de 25); simples. Contras: custo de `COUNT` em listas grandes; páginas instáveis com inserções concorrentes; `OFFSET` profundo é lento.

**P-B. Por cursor (`cursor`, `limit`).** Prós: estável e eficiente para linhas do tempo (`(occurred_at, id)`, `data-model.md` §6.1) e "Carregar mais" do Quadro; sem `COUNT`. Contras: sem salto para a página N nem total barato.

**P-C. Híbrida:** deslocamento nas listas com contador e navegação por páginas; cursor em linha do tempo, notificações e colunas do Quadro.

### Idempotência

**I-A. Linha em `idempotency_keys` no PostgreSQL, inserida na **mesma transação** da criação** (`data-model.md` §5.2). Prós: atômica com o fato; rollback remove a chave; sem Redis. Contras: a segunda requisição concorrente espera a primeira pelo índice único (aceitável para criações).

**I-B. Chave no Redis com TTL.** Prós: rápido. Contras: perder o Redis ou falhar entre o commit e o registro duplica a ordem; não atômico com o fato. Rejeitado.

**I-C. Sem idempotência, só prevenção na interface.** Contras: reenvio por 429 ou queda de rede cria ordem duplicada. Rejeitado (BR-WO-04).

### Concorrência de edição

**C-A. `expected_status` no corpo nas transições; "última gravação vence" nas edições no MVP; `lock_version` numa versão futura.**
**C-B. `ETag` e `If-Match` (412 ou 428) em toda escrita desde o MVP.** Prós: padrão HTTP. Contras: amplia o escopo do MVP; o `If-Match` não substitui `expected_status`, que é semântica de domínio.
**Numa versão futura**, `lock_version` pode ser corpo ou `If-Match`; decidir então.

### Ações da ordem

**R-A. Um endpoint de transição com `action`:** `POST /work-orders/{id}/transitions` (`action`, `expected_status`, campos da ação). **R-B. Rotas dedicadas** (`/assign`, `/schedule`, `/start`, `/complete`...). BR-WO-T00 pede um endpoint de transição explícito.

## Decisão

Conforme `api/conventions.md`, que é a fonte do contrato (em caso de divergência, ela e o OpenAPI prevalecem):

1. **Estilo:** REST em JSON, prefixo `/api/v1`, recursos no plural em `kebab-case` (`/work-orders`, `/customers`), com recursos que só existem sob um pai **aninhados** (`/customers/{id}/addresses`, `/customers/{id}/assets`, `/customers/{id}/contacts`), campos em `snake_case` (igual ao banco, sem camada de mapeamento), IDs em UUID (ADR-0009), instantes em ISO 8601 UTC com `Z`, datas de calendário (`valid_until`) como `YYYY-MM-DD`. Coleção e item embrulhados em `data`; `meta` e `links` na paginação (padrão dos Resources do Laravel).
2. **Dinheiro:** sempre string decimal (`"120.50"`), nunca número JSON, para não perder precisão no JavaScript; o cliente não calcula totais (BR-SEC-09). Campos financeiros são **omitidos** (não nulos) sem `finance.view`.
3. **Erro: E-B (RFC 9457) com extensões** `code` estável (por exemplo `invalid_credentials`, `invalid_status_transition`, `work_order_locked`, `idempotency_key_reuse`, `session_expired`), `request_id` e `errors` por campo (422). Mapeamento: 401 sessão ausente ou expirada (`session_expired`); 419 CSRF; 403 sem permissão; 404 inexistente, de outro tenant ou fora da visibilidade (nunca revela existência); 409 estado divergente ou ordem travada; 422 validação e referência de outro tenant no corpo; 429 com `Retry-After`; 413 corpo acima de 1 MB; 5xx sem detalhes. Precedência 429, 419, 401, 404, 403, 409 (estado), 422 (formato antes de 409 de unicidade), implementada como em `auth-authz.md` §11.
4. **Paginação: P-C (híbrida).** Listas de negócio (`/work-orders`, `/customers`, `/technicians`, `/services`, `/users`): `page` e `per_page` (padrão 25, máximo 100), `meta` com total e `links`. Linha do tempo da ordem, comentários, notificações e colunas do Quadro: cursor opaco com **`cursor` e `limit`** (não `per_page`; padrão 25, máximo 100), desempate por `id` (ADR-0009). Coleções limitadas e semeadas, `GET /roles` e `GET /permissions`, não paginam (exceção explícita, `x-bounded-collection`, nunca acima de 100 itens; NFR-PERF-06 atualizada). `per_page` acima de 100 responde **422** (explícito, em vez de silenciosamente limitar); ordenação com whitelist por recurso; ordem estável com desempate por `id`. Nunca devolver mais de 100 itens por resposta.
5. **Filtros e ordenação:** parâmetros simples por campo (`status=open`, `technician_id=...`), **`search`** para busca textual, `sort=-created_at` (prefixo `-` para decrescente), sempre com **whitelist**; filtro por ID de outro tenant devolve lista vazia ou 422, indistinguível de ID inexistente (ISO-30).
6. **Idempotência: I-A.** Cabeçalho `Idempotency-Key` (UUID gerado no formulário e **reutilizado** em reenvio) **obrigatório somente em `POST /work-orders`** (ausência: `422 idempotency_key_required`); **opcional** no pedido de URL de upload de anexo (`POST /work-orders/{id}/attachments`) e em `POST /customers` (duplo clique); as demais operações a ignoram (`x-idempotency: not_applicable`); aplicável também a orçamentos numa versão futura. Escopo `(company_id, user_id, rota)` mais hash do payload, validade de 24 h; mesma chave e mesmo payload devolvem a **resposta original gravada** (mesmo status e corpo do primeiro sucesso) com o cabeçalho `Idempotency-Replayed: true`; payload diferente dá 422 `idempotency_key_reuse`. O mecanismo é a linha `idempotency_keys` inserida na mesma transação (`data-model.md` §5.2). O cabeçalho `Idempotency-Key` segue o rascunho da IETF, ainda não RFC. Decisões por semântica (aprovação de orçamento) não exigem a chave.
7. **Concorrência:** C-A. Transições: `expected_status` no **corpo**; `SELECT ... FOR UPDATE`, comparação, histórico e auditoria na mesma transação; divergência dá 409 `invalid_status_transition`; ordem fechada ou cancelada dá 409 `work_order_locked`. Edições: última gravação vence com `field_updated`. `lock_version` entra numa versão futura (corpo ou `If-Match`, decidir então). Numeração por `INSERT ... ON CONFLICT DO UPDATE` em `company_counters` (`data-model.md` §5.1).
8. **Ações da ordem: R-A** como padrão (`POST /work-orders/{id}/transitions` com `action`), porque um único endpoint concentra a matriz de 18 transições, o 409 e o `expected_status`. Ações que não mudam status (reatribuir, reagendar, editar, atualizar resultado) ficam em rotas próprias ou `PATCH`. Token de convite inválido (inexistente, **malformado**, expirado, usado ou substituído): **`410 invitation_invalid`** único, para não permitir sondagem (BR-USR-02). Nomes de endpoint: `/auth/register-company`, `/invitations` (`GET /invitations/{token}`, `POST /invitations/{token}/accept`, `POST /invitations/{id}/resend|revoke`) e transições por `POST /work-orders/{id}/transitions` com `action=assign` (sem `/assign`).
9. **Versionamento:** `/api/v1` só recebe mudanças compatíveis (campos novos, endpoints novos). Mudança incompatível cria `/api/v2` e um período de coexistência documentado. A API é consumida só pelo front do projeto, o que reduz o custo do contrato.
10. **Documentação:** o contrato é o `openapi.yaml`, mantido à mão e validado no CI (NFR-MNT-09), com teste de contrato rota a rota, exemplos, erros e permissões por endpoint. Geradores (Scramble, L5-Swagger) foram testados e não adotados (ADR-0018). Tipos do front gerados do OpenAPI (ADR-0013).
11. **Cabeçalhos:** `Accept: application/json` obrigatório; `X-Request-Id` na resposta; `Cache-Control: no-store` nas respostas autenticadas; limites de taxa devolvem `Retry-After`.

## Consequências

**Positivas**

- Contrato único e testável para erros, paginação e idempotência; o cliente de API trata cada classe de erro de forma uniforme (ADR-0013).
- Atomicidade da idempotência e da numeração (sem lacunas por rollback).
- Cursor onde a ordem temporal importa; deslocamento onde a interface precisa de páginas numeradas.

**Negativas**

- Duas formas de paginação para manter e documentar.
- Handler de erro próprio (RFC 9457) em vez do padrão do framework.
- Última gravação vence nas edições do MVP aceita perda de edição concorrente até a chegada do `lock_version`.

**Riscos**

- Divergência futura entre este ADR e `api/conventions.md` (mitigada: `conventions.md` prevalece).
- 409 antes de 422 exige disciplina: o Form Request só valida formato e a Action valida campos da ação depois do estado (`auth-authz.md` §11); testado por transição.
- Chave de idempotência reutilizada pelo cliente em ações diferentes (mitigado pelo hash do payload).
- `COUNT` de totais caro em listas grandes (mitigado por índices iniciados em `company_id` e medição numa versão futura).

## Referências

- BR §0.1, BR-WO-04, BR-WO-31, BR-WO-32, BR-SEC-01. NFR-REL-04, NFR-REL-05, NFR-OBS-01, NFR-PERF-06, NFR-PERF-07, NFR-MNT-09, NFR-SEC-04.
- [`../auth-authz.md`](../auth-authz.md) §10 a §12; [`../sequences.md`](../sequences.md) §2; [`../data-model.md`](../data-model.md) §5.1; [`../async-cache-files.md`](../async-cache-files.md) §4.
- RFC 9457 (Problem Details for HTTP APIs); rascunho IETF "The Idempotency-Key HTTP Header Field" (ainda não RFC).
