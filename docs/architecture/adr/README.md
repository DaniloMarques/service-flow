# Architecture Decision Records (ADRs) do ServiceFlow

Decisões de arquitetura do ServiceFlow. Cada arquivo traz contexto, opções consideradas, decisão e consequências.

## Status possíveis

| Status | Significado |
|---|---|
| **Aceita** | Decisão em vigor |
| **Substituída** | Trocada por um ADR posterior |

## Índice

Os ADRs ficam em `docs/architecture/adr/`, não em `docs/adr/`.

| ADR | Título | Status | Decisão resumida |
|---|---|---|---|
| [0001](adr-0001-monolito-modular.md) | Monólito modular em vez de microserviços | Aceita | Backend Laravel modular, front Next.js, um banco |
| [0002](adr-0002-multi-tenancy.md) | Estratégia multi-tenant | Aceita | Banco compartilhado, `company_id`, FKs compostas, **mais RLS** com papéis `sf_owner`, `sf_app`, `sf_maintenance` |
| [0003](adr-0003-autenticacao-sessao.md) | Autenticação e sessão | Aceita | Sanctum SPA, origem única via proxy, sessão em Redis, 2 h e 12 h, "lembrar-me" até 30 dias, `422 invalid_credentials` |
| [0004](adr-0004-uso-de-redis.md) | Uso de Redis (e Valkey) | Aceita | Valkey padrão (Redis 8 aceitável), protocolo comum, uma instância, bancos lógicos, `noeviction`, AOF |
| [0005](adr-0005-processamento-assincrono.md) | Processamento assíncrono | Aceita | Fila Redis, 4 filas, jobs idempotentes por estado, sem Horizon no MVP |
| [0006](adr-0006-storage-de-arquivos.md) | Storage de arquivos | Aceita | Storage S3 compatível local (SeaweedFS), PUT pré-assinado com assinador próprio, entrega pelo endpoint da API com `X-Accel-Redirect` |
| [0007](adr-0007-estrategia-de-testes.md) | Estratégia de testes | Aceita | Pirâmide com PostgreSQL real, ISO e ARQ bloqueantes, E2E essenciais no PR |
| [0008](adr-0008-estrategia-de-deploy.md) | Estratégia de deploy | Aceita | Compose, CI no GitHub Actions, restrições da arquitetura; provedor em evolução futura |
| [0009](adr-0009-identificadores-uuid-v7.md) | Identificadores | Aceita | UUID v7 em todas as tabelas de domínio |
| [0010](adr-0010-estilo-da-api.md) | Estilo da API, erros, paginação, idempotência e concorrência | Aceita | REST `/api/v1`, erro RFC 9457, paginação híbrida, idempotência no PostgreSQL, rota única de transições com `expected_status` |
| [0011](adr-0011-auditoria-e-historico.md) | Auditoria e histórico | Aceita | `audit_logs` e histórico de status append-only, IP em tabela separada com purge de 90 dias, eventos de autenticação só em logs |
| [0012](adr-0012-versoes-da-stack.md) | Versões da stack | Aceita | PHP 8.5, Laravel 13, Node 24, Next 16, PostgreSQL 18 |
| [0013](adr-0013-frontend.md) | Frontend | Aceita | App Router, `features/` mais `shared/`, cliente `fetch` próprio, TanStack Query, SSR híbrido (servidor só para guarda e bootstrap) |
| [0014](adr-0014-estrutura-de-modulos-e-fronteiras.md) | Estrutura de módulos e fronteiras | Aceita | `app/Modules`, escrita só pela Action do dono, testes de arquitetura |
| [0015](adr-0015-dados-sensiveis-e-chaves.md) | Dados sensíveis e chaves | Aceita | `encrypted` mais HMAC por tenant, chave do HMAC separada da `APP_KEY`, em cofre fora do repositório |
| [0016](adr-0016-politica-de-senhas-vazadas.md) | Política de senhas vazadas | Aceita | Lista local mais consulta externa opcional com *fail-open* |
| [0017](adr-0017-observabilidade.md) | Observabilidade | Aceita | Logs JSON, `request_id`, `live` e `ready`; error tracking em evolução futura |
| [0018](adr-0018-versoes-fixadas-fase-3.md) | Versões fixadas e UUID v7 | Aceita | PHP 8.5.14, Laravel 13.48, Node 24.24, Next 16.5.3, TypeScript 5.9.3, PostgreSQL 18.7, Valkey 8.1.13; UUID v7 gerado pela aplicação |

## Mapa de dependências entre ADRs

- Isolamento: 0002 liga 0003 (vínculo ativo), 0004 (chaves de cache), 0005 (jobs), 0006 (prefixo no storage), 0011 (papéis e imutabilidade) e 0008 (papéis de banco e pooler).
- Origem única e HTTPS: 0003 liga 0008 (roteamento por caminho), 0006 (proxy para `nosniff`) e 0013 (SSR híbrido).
- Redis: 0004 liga 0003 (sessão), 0005 (fila), 0008 (instância e bancos lógicos).
- Contrato: 0010 liga 0009 (IDs e cursor), 0013 (cliente de API) e 0011 (linha do tempo).

## Convenções

- Escritos em pt-BR; termos técnicos, tabelas, colunas e endpoints em inglês.
- `docs/architecture/api/conventions.md` e o OpenAPI são a fonte do contrato; em divergência com o ADR-0010, eles prevalecem.

## Como acrescentar um ADR

Arquivo `adr-NNNN-titulo-curto.md` com: Status, Contexto (requisitos relacionados), Opções consideradas (mínimo 2, com prós e contras reais), Decisão, Consequências (positivas, negativas, riscos) e Referências. Atualizar este índice. Um ADR aceito não se edita no mérito: cria-se outro que o **substitui** e o status do antigo passa a "Substituída".
