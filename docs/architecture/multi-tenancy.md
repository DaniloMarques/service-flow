# Estratégia multi-tenant: ServiceFlow

> Estratégia de isolamento multi-tenant de ponta a ponta, incluindo o *Row Level Security* (RLS) do PostgreSQL e os casos de teste de isolamento. Complementa [`data-model.md`](data-model.md) (onde o tenant aparece no schema), [`auth-authz.md`](auth-authz.md) (sessão, papéis, ordem das checagens) e [`async-cache-files.md`](async-cache-files.md) (filas, cache e arquivos).
> Requisitos: BR-TEN-01 a BR-TEN-16, BR-PER-04, BR-SEC-01/02/08, BR-NOT-04/07/12; US-SEC-01 a US-SEC-13; NFR-SEC-01/02/03, NFR-PERF-10.

## 1. Objetivo e princípios

**Regra crítica (BR-TEN-01..16):** nenhuma consulta, endpoint, job, exportação, arquivo, cache ou relatório pode expor dados de outra empresa.

Princípios que guiam as decisões abaixo:

1. **Tenant vem do contexto autenticado**, nunca do cliente (BR-TEN-02).
2. **Defesa em camadas, nenhuma suficiente sozinha** (BR-TEN-03): escopo global **e** Policies **e** restrições do banco **e** testes. O escopo global não deve ser a única barreira.
3. **Falhar fechado:** sem contexto de tenant, consultas retornam zero linhas ou lançam exceção, nunca "tudo".
4. **Recurso de outra empresa é indistinguível de inexistente** (404, BR-TEN-04).
5. **O que não tem tenant é lista curta, explícita e testada** (seção 3.4).
6. **Simples primeiro:** monólito, um banco, um schema. Sem pacote de terceiros de tenancy.

## 2. Modelo de isolamento escolhido

**Banco compartilhado, schema único, coluna `company_id NOT NULL`** em toda tabela do tenant (BR-TEN-01). Alternativas avaliadas:

| Critério | Compartilhado + `company_id` (**adotado**) | Schema por tenant | Banco por tenant |
|---|---|---|---|
| Custo operacional (Docker Compose, um servidor, "nada pago") | Mínimo: uma migration, um backup | Migrations rodam N vezes; catálogo cresce; `search_path` por requisição | Um banco por empresa: conexão, backup e migração por tenant; inviável em um único servidor pequeno |
| Isolamento forte | Lógico (escopo, FK composta, RLS) | Melhor (permissão por schema) | Máximo |
| Consulta entre tenants (maintenance, métricas) | Trivial | Difícil | Muito difícil |
| Tabelas globais (`users`, `permissions`, `plans`) | Naturais | Exigem schema `public` compartilhado | Exigem banco central |
| Identidade global com vínculos N:N | Natural | Complica (usuário fora do schema do tenant) | Complica |
| Restaurar **uma** empresa de um backup | Difícil (restauração seletiva por `company_id`) | Possível | Fácil |
| Risco de vazamento por esquecer o filtro | **Alto, mitigado por camadas** | Baixo | Mínimo |
| Escala para milhares de tenants pequenos | Boa | Ruim | Muito ruim |

Justificativa: o produto é um SaaS pequeno em modo de portfólio, com tenants numerosos e pequenos, identidade global e custo zero. O ponto fraco (esquecer o filtro) é exatamente o que as camadas das seções 3 e 4 e os testes da seção 12 atacam. **Caminho de saída:** como toda tabela de tenant tem `company_id`, um tenant grande pode ser extraído para outro banco no futuro por exportação filtrada, sem mudar o modelo. Restaurar uma empresa isolada de um backup **não** é suportado na v1 (risco R-12).

## 3. Resolução do tenant e camadas de defesa

```mermaid
flowchart TD
    R["Requisição autenticada"] --> A["Sessão válida e vínculo company_user ativo (401)"]
    A --> T["TenantContext: company_id e user_id da sessão"]
    T --> B["Route binding com escopo de tenant e visibilidade (404)"]
    B --> P["Policy: tenant do recurso, permissão, escopo próprias (403)"]
    P --> X["Action: referencias do mesmo tenant (422), estado (409)"]
    X --> Q["Consulta: escopo global Eloquent"]
    Q --> D["Banco: FK composta, unique com company_id, RLS, CHECK"]
```

Ordem e códigos de erro: `auth-authz.md` §10 e §11 (429, 401, 404, 403, 409, 422).

### 3.1 Contexto de tenant

- **Fonte:** a sessão guarda `active_company_id` (e o início da autenticação). **Toda** requisição revalida o vínculo `company_user` ativo (PK composta, uma leitura) e só então cria o `TenantContext` (`auth-authz.md` §6). Sem vínculo ativo: 401. O vínculo desativado vale na próxima requisição (BR-USR-06, BR-TEN-10).
- **`TenantContext`** (módulo Tenancy, registrado como `scoped`: uma instância por requisição e, no worker, por job): objeto com escopo de requisição (`company_id`, `user_id`, papel), que espelha o tenant na sessão do banco (`set_config`). É a **única** fonte do tenant para escopos, Policies, `creating` de modelos, chaves de cache, chaves de storage e payload de jobs. Nenhum código lê `company_id` de `Request`.
- **Entrada do cliente:** `company_id` em corpo, query ou cabeçalho **nunca** é usado. Form Requests não o listam entre os campos permitidos (BR-SEC-01); campo presente é ignorado ou gera 422 (BR-TEN-02). Os modelos de tenant não têm `company_id` em `$fillable`.
- **Sem contexto:** consultar um modelo de tenant sem `TenantContext` **lança exceção** (falha fechado). Não existe "modo sem filtro" implícito.
- **Route model binding:** a resolução do `{id}` da rota passa pelo escopo de tenant (e pela visibilidade do papel, BR-PER-04); fora disso, 404 antes de qualquer Policy.

### 3.2 Escopo global do Eloquent

- Trait `BelongsToTenant`: (a) escopo global (`TenantScope`) com `where company_id = TenantContext::id()`; (b) no `creating`, preenche `company_id` do contexto e **recusa** valor diferente já atribuído; (c) `company_id` nunca é atribuível em massa (imutabilidade no banco: `data-model.md` §1.6).
- **Sem modo sem filtro:** o que escapa do escopo (`withoutGlobalScope(s)`, `DB::table`, SQL cru) só pode aparecer em classes de uma lista mantida no teste de arquitetura, cada uma com a razão (ARQ-05, `auth-authz.md` §10).
- **Pontos cegos do escopo global**, que as demais camadas cobrem: `DB::table(...)`, SQL cru, `DB::select`, junções e subconsultas escritas à mão, `update`/`delete` em massa por Query Builder, `withoutGlobalScopes()`, agregações de relatório. Regras: (1) consultas de tenant usam Eloquent ou *query objects* que partem de modelos com o escopo; (2) `DB::table`/SQL cru em tabelas de tenant só em classes listadas; (3) o RLS (seção 4) fecha o que escapar.

### 3.3 Policies

- Toda Policy de modelo de tenant compara primeiro `$model->company_id` com `TenantContext::id()` e só depois permissão e escopo "próprias" (`role_permissions.scope`, BR-PER-04). Teste que **desliga o escopo global** confirma que a Policy ainda nega (BR-TEN-03).
- Negar por padrão: rota sem política declarada falha o teste de auditoria de rotas (BR-PER-01, US-SEC-13).
- Recurso fora do tenant ou da visibilidade: **404**; recurso visível sem permissão: **403** (BR-TEN-04, BR §0.1).

### 3.4 Tabelas globais e o acesso a `users`

Lista fechada (`data-model.md` §4.2): `users`, `user_remember_tokens` (um token por aparelho, lido no reingresso antes de haver tenant), `permissions`, `password_reset_tokens`, `failed_jobs`, `sessions` (não existe: a sessão está no Valkey) e, numa versão futura, `plans`; `companies` é a própria raiz. Regras:

1. Modelos globais não usam `BelongsToTenant`; o ARQ-04 exige `BelongsToTenant` em todo modelo cuja tabela tem `company_id`. O `Arch/SchemaTest` compara as tabelas do schema `public` com uma lista escrita no teste e confere a ausência de RLS em `users`, `permissions`, `password_reset_tokens` e `failed_jobs`; ele **não lê** `data-model.md` §4.2, então a tabela do documento e a lista do teste se atualizam juntas.
2. **`users` é o caso delicado:** contém e-mail e nome de pessoas de todas as empresas e está fora do escopo de tenant. Regras de acesso: (a) leitura de `users` **só** por (i) fluxos de autenticação e aceite de convite, por e-mail ou token, e (ii) junção a partir de `company_user` da empresa ativa para exibir nome e e-mail de colegas; (b) nenhuma rota lista `users` sem a junção; (c) teste de arquitetura impede `User::query()` fora de classes listadas (ARQ-05: `AccountDirectory`, `SignUpCompany`, `RestoreRememberedSession`, `SendPasswordResetMail` e demais, cada um com a razão); (d) resposta nunca informa se um e-mail existe fora da empresa (BR-USR-11, BR-USR-08). O RLS não cobre `users` no desenho padrão (seção 4.2): é um risco residual (R-07).
3. `permissions` é somente leitura para a aplicação (`GRANT SELECT`).

### 3.5 Chaves estrangeiras e unicidade no banco

Detalhadas em `data-model.md` §1.5: toda FK entre tabelas de tenant é composta `(company_id, id)`; invariantes "mesmo cliente" (endereço, contato, equipamento da ordem) também compostas; unicidades sempre prefixadas por `company_id`. Efeito: mesmo um bug de aplicação não consegue gravar referência entre tenants (BR-TEN-05, US-SEC-03). **Importante:** as verificações de integridade referencial do PostgreSQL **ignoram o RLS** (executam com privilégio do dono da tabela), então a FK composta continua sendo a defesa contra referência cruzada mesmo com RLS ligado.

## 4. Row Level Security (RLS) do PostgreSQL (adotado)

### 4.1 Avaliação

**O que é.** Políticas por tabela que o próprio banco aplica a todo `SELECT`, `INSERT`, `UPDATE`, `DELETE` do papel da aplicação. Exemplo para o tenant:

```sql
ALTER TABLE customers ENABLE ROW LEVEL SECURITY;
ALTER TABLE customers FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON customers
  USING      (company_id = nullif(current_setting('app.company_id', true), '')::uuid)
  WITH CHECK (company_id = nullif(current_setting('app.company_id', true), '')::uuid);
```

A aplicação grava o tenant na sessão do banco com `set_config('app.company_id', :id, false)` ao criar o `TenantContext`. Sem configuração, a expressão resulta em `NULL` e a política nega tudo (falha fechado).

| Aspecto | Avaliação |
|---|---|
| **O que ganha** | Fecha os pontos cegos do escopo global (SQL cru, `DB::table`, relatórios, `withoutGlobalScopes()`, bug em *query object*, consulta de job). Protege contra erro de **quem escreve a próxima consulta** |
| **O que não resolve** | Permissão **dentro** do tenant (papel, "próprias"): continua sendo Policy. Referência cruzada (FK ignora RLS): continua sendo FK composta. Tabelas globais (`users`). Vazamento por unicidade global (`users.email`, `token_hash`) |
| **Custo de implementação** | Papéis de banco separados (seção 4.3); um helper de migration que cria a política junto com a tabela; contexto definido em toda entrada (requisição, job, comando); testes executados com o papel não privilegiado; revisão de cada fluxo pré-tenant (seção 4.4). A manutenção contínua é pequena (uma linha por tabela nova, verificada por teste) |
| **Custo de desempenho** | A condição extra usa `company_id`, coluna inicial de todos os índices; `current_setting` é estável e pode ser avaliado uma vez por consulta. Avaliar com `EXPLAIN` (NFR-PERF-08), em especial se os operadores de busca parcial (`pg_trgm`) continuam usando o índice com a política ativa, por causa das regras de operadores não *leakproof* sob RLS |
| **Risco operacional** | (1) **Vazamento de contexto** entre requisições ou jobs em conexão reaproveitada: mitigado por reset no início e no fim de cada requisição e job (4.4), e por falha fechada. (2) **Pooler em modo transação** (PgBouncer): `set_config(..., false)` não é seguro; exigiria `SET LOCAL` dentro de transação em toda operação. O MVP não usa pooler externo (Docker Compose, processo por requisição). (3) **Superusuário e dono da tabela ignoram o RLS** (o dono, a menos de `FORCE`): a aplicação nunca conecta como esses papéis. (4) Depuração mais difícil: consulta "vazia" por falta de contexto parece bug de dados |
| **Impacto em testes** | A suíte roda com o papel `sf_app`, não com superusuário, senão o RLS não é exercitado; os testes de concorrência já exigem conexões reais (`async-cache-files.md` §8.4). Testes com PostgreSQL real, não SQLite |
| **Interação com Eloquent** | Redundante com o escopo global, de propósito. As duas camadas devem concordar; se discordarem, o teste de isolamento acusa |

### 4.2 Decisão

**RLS adotado como defesa em profundidade desde o MVP, em todas as tabelas de tenant**, com **uma política única** por tabela (`company_id = tenant do contexto`, `USING` e `WITH CHECK`), `FORCE ROW LEVEL SECURITY`, e papel de aplicação sem `BYPASSRLS`. Motivos: (a) a aplicação tem exatamente um critério de isolamento, simples de expressar em uma política; (b) o custo cresce com o número de tabelas e fluxos, e é mínimo enquanto o sistema é pequeno (instalar depois é muito mais caro); (c) o objetivo do projeto inclui demonstrar segurança de multi-tenancy; (d) o escopo global continua existindo, então o RLS é a rede de segurança, não o mecanismo principal.

**Alternativa sem RLS (recuo):** manter só escopo global, Policies, FKs compostas e os testes de arquitetura. É a saída caso um provedor ou pooler impeça papéis ou contexto de sessão. Nesse caso os testes **ISO-33 a ISO-40** (seção 12.4) e **ARQ-03** saem da lista e os testes ARQ de "SQL cru fora de classes listadas" (ARQ-05) passam a ser **obrigatórios** em vez de complementares.

**Escopo do RLS:**

| Tabela ou grupo | Política |
|---|---|
| Todas as tabelas de tenant (`data-model.md` §4.1) | `company_id = app.company_id` (USING e WITH CHECK) |
| `companies` | `id = app.company_id`; o cadastro define o contexto com o id gerado **antes** do `INSERT` |
| `company_user` | `company_id = app.company_id` **ou** `user_id = app.user_id` (o login precisa listar os vínculos da própria conta antes de haver empresa ativa); `WITH CHECK` só por `company_id` |
| `users`, `user_remember_tokens`, `permissions`, `password_reset_tokens`, `failed_jobs` | Sem RLS (globais; `sessions` não existe). Mitigação de `users`: seção 3.4. Política opcional para `users`: `id = app.user_id` **ou** existe `company_user` da empresa ativa para o usuário (custo de subconsulta por linha, avaliar numa versão futura) |
| `invitations` | Política padrão por tenant. O aceite de convite (sem tenant) usa a função da seção 4.4 |
| `audit_logs`, `work_order_status_history`, `notification_attempts`, `audit_log_client_data` | Política padrão por tenant **mais** privilégios que só permitem `SELECT` e `INSERT` ao `sf_app` (`data-model.md` §6.4) |

### 4.3 Papéis de banco e privilégios

| Papel | Quem usa | Privilégios | RLS |
|---|---|---|---|
| `sf_owner` | Somente migrations (CI e deploy), seed e preparação dos testes (serviço `api-tools`, conexão `pgsql_owner`) | Dono dos objetos, DDL. Pode assumir `sf_maintenance` (`GRANT sf_maintenance TO sf_owner WITH INHERIT FALSE, SET TRUE`) só para transferir a propriedade de uma função `SECURITY DEFINER` (4.4); isso não é poder novo, pois o dono já pode desligar o RLS das próprias tabelas | Dono; `FORCE` nas tabelas de tenant. **Sob `FORCE` a política vale também para o dono**: sem contexto, `sf_owner` enxerga **zero linhas** de tabela de tenant (por isso os testes "como `sf_owner`" definem o contexto, ISO-23) |
| `sf_app` | Processos web e workers (conexão `pgsql`) | `SELECT/INSERT/UPDATE/DELETE` nas tabelas de tenant, **exceto** append-only (`SELECT, INSERT`); `SELECT` em `permissions`; sem DDL; sem `BYPASSRLS`; não é dono | Aplicado |
| `sf_maintenance` | Dono das funções `SECURITY DEFINER` que precisam ver todas as empresas (4.4 e 5.3). A conexão `maintenance` do Laravel existe, mas os processos em execução não a usam: hoje só os testes a usam | `BYPASSRLS`; privilégios concedidos tabela a tabela nas migrations; retenção e anonimização por este papel são evolução futura (`data-model.md` §1.8) | Ignora |

**Credenciais em execução:** `api`, `queue` e `scheduler` recebem só a credencial do `sf_app` (lista explícita `x-api-env` no Compose, sem `env_file`); as de `sf_owner`, `sf_maintenance` e do superusuário existem só no serviço `api-tools` (perfil `tools`, nunca sobe com `make up`) e `make check-api-secrets` reprova se uma delas aparecer no ambiente de um contêiner em execução. O processo web nunca precisa de credencial `BYPASSRLS`.

O papel de manutenção é o **único** modo "sem tenant" do banco. Os processos em execução não têm a credencial dele: chegam a esse modo só pelas funções `SECURITY DEFINER` de escopo fixo que o `sf_app` pode executar (`auth_find_invitation`, `prune_old_invitations`, `prune_expired_idempotency_keys` e `attachment_cleanup_companies`). O teste de arquitetura ARQ-05 lista as classes que podem chamá-las. Em desenvolvimento e teste, os mesmos papéis existem (script de criação do banco no Docker Compose), para que o RLS seja exercitado desde o início.

### 4.4 Fluxos sem tenant (pré-tenant) e como convivem com o RLS

| Fluxo | Problema | Solução |
|---|---|---|
| **Cadastro de empresa** (BR-TEN-11) | Cria a empresa antes de existir tenant | O id da empresa é gerado em memória; o contexto é definido com esse id; `INSERT` em `companies` passa a política (`WITH CHECK id = contexto`); o resto da transação é normal |
| **Login** | Lê `users` (global) e depois os vínculos da conta | `users` sem RLS; `company_user` permite `user_id = app.user_id`; ao escolher a empresa ativa, o contexto passa a ser o tenant |
| **Aceite de convite** (rota pública, token) | Busca `invitations` por `token_hash`, sem saber o tenant | Função `SECURITY DEFINER` mínima, `auth_find_invitation(token_hash char(64))`, **dona de `sf_maintenance`** (papel com `BYPASSRLS`), que devolve só as colunas necessárias para um token exato; o `sf_app` só ganha `EXECUTE`, e depois da chamada o contexto é definido com o `company_id` retornado. A dona não pode ser `sf_owner`: com `FORCE ROW LEVEL SECURITY` a função executa com os direitos do dono e a política vale também para ele, então sem contexto de tenant ela devolveria zero linhas. A receita (executada como `sf_owner` pela migration de `invitations`) tem três custos: (a) `GRANT SELECT` na tabela lida ao `sf_maintenance`; (b) `SET ROLE sf_maintenance` para transferir a propriedade (`ALTER FUNCTION ... OWNER TO sf_maintenance`), possível por causa do `GRANT sf_maintenance TO sf_owner WITH INHERIT FALSE, SET TRUE` do script de papéis; (c) `GRANT CREATE ON SCHEMA public` ao novo dono, concedido e revogado na própria migration. Foi rejeitado usar a conexão `maintenance` no processo web, porque poria a credencial `BYPASSRLS` no ambiente do PHP-FPM, e também uma política especial em `invitations`. O `RolesAndPrivilegesTest` exercita a receita sobre uma tabela de teste. Risco: `GRANT ... WITH SET` e `BYPASSRLS` podem não existir em um provedor gerenciado (alternativas: credencial própria só desse caminho ou política especial) |
| **Redefinição de senha** | Tabela global, sem tenant | Sem RLS; fluxo por e-mail, sem contexto. Exceção explícita à regra de `company_id` obrigatório dos jobs (seção 5.2) |
| **Health check** | Sem dados de tenant | Não consulta tabelas de tenant (`GET /api/health/live` e `ready`: banco, Valkey, marcas do worker e do agendador) |
| **Reingresso por "lembrar-me"** | Lê `user_remember_tokens` e `users` antes de haver tenant | Tabela global sem RLS, acessada só por `RememberTokens`, pela PK mais comparação em tempo constante (4.2 de `data-model.md`); depois o vínculo ativo é lido pela ramificação "própria conta" da política de `company_user` e o contexto passa a ser o tenant |
| **Guarda SSR do Next.js** | O servidor do Next chama `GET /api/v1/auth/me` com o cookie da requisição, sem tenant próprio | Pelo **listener interno 8081** do Nginx, nunca publicado: serve **só** `GET /api/v1/auth/me` (outro caminho é 404, outro método 403), só à sub-rede fixa do Compose `172.30.123.0/24` e **nunca ao gateway** (`172.30.123.1`, o lado do host da ponte); não confia em `X-Forwarded-For` de quem chama (o `/auth/me` é limitado por usuário, nunca por IP); `X-Forwarded-Proto` e `X-Forwarded-Host` são obrigatórios (400 sem eles). O tenant continua vindo da sessão (`active_company_id`) e do vínculo relido, nunca do chamador |
| **Webhook do provedor de pagamento** (evolução futura) | Chega sem tenant | Verifica assinatura e grava `subscription_events` por chave externa; resolve a empresa e só então define o contexto |
| **Jobs de manutenção** | Varrem todas as empresas | Função `SECURITY DEFINER` de escopo fixo, ou despacho de um job por empresa com contexto (seção 5.3) |

**Ciclo do contexto no banco**: (1) no **início** de toda requisição, job e comando, `RESET` do contexto (falha fechado); (2) ao criar o `TenantContext`, `set_config('app.company_id', ...)` e `set_config('app.user_id', ...)` com `is_local = false`; (3) no **fim** (middleware terminável, `finally` do job), `RESET`. Como cada requisição PHP-FPM abre sua conexão, e o worker é processo longo, os passos (1) e (3) são o que impede herança de tenant (seção 12, ISO-43).

**Na prática** (`TenantContext`): `set_config(..., false)` (nível de sessão) para `app.company_id` e `app.user_id`; `RESET` no início e no fim de cada requisição (middleware `tenant`, com `finally` e `terminate`), de cada job (eventos `JobProcessing`, `JobProcessed`, `JobFailed` e `JobExceptionOccurred`, mais `Queue::looping`) e de cada comando (`CommandStarting`); o job de tenant restaura o contexto em um *job middleware* (`RestoreTenantContext`) e o limpa em `finally`. Se o `RESET` falhar, a conexão é descartada (uma nova sessão começa limpa). Perder a conexão (reconexão) perde o contexto e **falha fechado** ("linhas sumiram" ou violação de política; o diagnóstico exige saber disso). O estado pré-tenant de uma conta (só `app.user_id`) usa `runAsAccount`. Sem pooler, `SET LOCAL` não é necessário (R-16). **Testes:** o de controle é o do worker (`TenantContextLifecycleTest`, conexão longa, vazamento forçado); o teste atrás do Nginx com login real e 120 requisições alternadas (`TenantCycleStackTest`) serve de **regressão**, porque o PDO do PHP-FPM não é persistente e cada requisição já abre outra sessão do banco.

## 5. Jobs, eventos e filas

Regras gerais de job (company_id obrigatório, contexto restaurado e limpo, ids no payload, `afterCommit`, idempotência por estado, `request_id`): `async-cache-files.md` §1.2. Aqui, o que vale para o isolamento:

### 5.1 Jobs

- Classe base `TenantAwareJob` (módulo Tenancy): o construtor exige `company_id` (UUID válido; despachar sem ele lança exceção **no despacho**) e um *job middleware* `RestoreTenantContext`: (1) cria o `TenantContext` (e o contexto do banco, 4.4); (2) valida que a empresa existe; (3) executa; (4) limpa o contexto em `finally`.
- **Não usar `SerializesModels` em jobs de tenant:** a base usa o trait `Illuminate\Bus\Queueable`, **não** o `Illuminate\Foundation\Queue\Queueable`, porque no Laravel 13 o trait da Foundation **inclui** `SerializesModels` (o ISO-49 cobre). O Laravel reidrata os modelos ao desserializar, **antes** dos middlewares do job, quando o contexto ainda não existe (o escopo falharia fechado ou, pior, haveria exceção confusa). O job leva **ids** e relê os registros dentro do contexto. Isso também implementa "payload mínimo".
- O job relê a entidade pelo escopo do tenant: id que não pertence ao tenant resulta em registro não encontrado, tratado como **erro permanente** (marca estado final, sem retentativa, sem processar).
- Fila única por tipo (`notifications`, `files`, `default`, `maintenance`; um worker as consome nessa ordem), **não** por tenant. Perfis de tentativas, *timeout* e *backoff*: `async-cache-files.md` §1.1. Suficiente para o MVP; se uma empresa gerar carga que atrapalhe as demais (por exemplo com exportações e lembretes, evolução futura), a saída é um limite por tenant no job (`RateLimited` com chave `t:{company_id}:...` ou `WithoutOverlapping` por tenant).

### 5.2 Notificações e chamadas entre módulos

- Não há eventos de domínio no MVP: os módulos se chamam por Actions e contratos (`system-design.md` §3.1). A Action que origina o fato grava a auditoria (`RecordAuditEvent`) e o outbox (`QueueInvitationEmail`) na mesma transação.
- Notificação (outbox, `data-model.md` §7.24): a linha `queued` nasce na transação do fato e o despacho só ocorre após o `commit` (BR-NOT-04). O destinatário é **sempre** resolvido dentro do tenant; destinatário de outro tenant falha (BR-NOT-12). `dedup_key` inclui `company_id`, e a unicidade é `(company_id, dedup_key)`.
- **Exceção explícita à regra de `company_id` obrigatório:** o e-mail de redefinição de senha **não** tem tenant (conta global, BR-USR-08). O job `SendPasswordResetMail` (e a limpeza de tokens de redefinição) é a **única** exceção de domínio, declarada numa lista fechada de classes "sem tenant" verificada pelo teste ARQ-07 e registrada na regra 1 de `async-cache-files.md` §1.2. A lista é um array no próprio `Arch/CodeTest` (não existe uma interface `NoTenantJob`) e tem duas classes: `SendPasswordResetMail` e `HeartbeatJob` (a marca de vida do worker, que não toca tabela alguma). Toda outra classe `ShouldQueue` precisa estender `TenantAwareJob`. Essas classes: (a) levam só `user_id` e `request_id` no payload; (b) rodam com o contexto do banco **vazio** (o RLS não devolve linha de tenant, falha fechado) e leem apenas tabelas globais (`users`, `password_reset_tokens`); (c) nunca tocam tabela de tenant nem `notifications` (que tem `company_id` e `dedup_key` de tenant); (d) têm idempotência própria por estado do token. Nenhuma outra classe pode ser "sem tenant".

### 5.3 Tarefas agendadas

Duas categorias: (a) **por tenant**: o comando agendado descobre as empresas e despacha **um job por empresa**, cada um com contexto; é o caso da limpeza de anexos (`attachments:cleanup`); lembretes e vencimento de orçamentos são evolução futura; (b) **globais de limpeza** (convites e chaves de idempotência vencidos): o comando chama uma função `SECURITY DEFINER` que apaga só as linhas vencidas e devolve a contagem (`async-cache-files.md` §2).

### 5.4 Rate limit

Contadores em Redis (Valkey) chaveados por tenant quando o limite é por empresa (ex.: 50 convites por hora por empresa, BR-SEC-02): chave `t:{company_id}:rl:invitations`. Limites por IP ou por e-mail são globais e não carregam dado de tenant.

## 6. Cache

Regras completas em `async-cache-files.md` §3; aqui as de isolamento:

- **Toda chave de cache de dado de tenant** começa por `t:{company_id}:` (BR-TEN-09). Chaves de usuário: `t:{company_id}:u:{user_id}:...`. Chaves realmente globais (se existirem) começam por `g:` e ficam em lista.
- Acesso ao cache **somente** por um wrapper `TenantCache`, que lê o `TenantContext` e monta o prefixo; chamadas diretas a `Cache::` ou `Redis::` fora do wrapper e de uma lista de classes falham o teste de arquitetura (ARQ-06).
- Dashboard: a chave inclui o **escopo de visibilidade** (`all` ou `u:{user_id}` para o Technician) e o hash de filtros e período, para que usuários do mesmo tenant com visibilidades diferentes não compartilhem resultado (BR-DASH-00).
- Permissões: a chave carrega `role_id` e a versão da matriz; **o vínculo ativo e o papel de cada requisição não são cacheados entre requisições** (desativação imediata, BR-USR-06).
- Cache HTTP: respostas autenticadas com `Cache-Control: no-store` (`auth-authz.md` §7); nenhum cache compartilhado (CDN, proxy) para a API.
- Bancos lógicos de Redis separados para fila, cache e sessão (`async-cache-files.md` §3.3); limpar o cache não apaga a fila.

## 7. Arquivos (anexos, logotipo, exportações)

| Regra | Detalhe |
|---|---|
| Prefixo | Toda chave começa por `companies/{company_id}/` (BR-TEN-08). Anexos: `companies/{company_id}/work-orders/{work_order_id}/attachments/{uuid}`; logotipo: `.../branding/{uuid}`; exportações: `.../exports/{uuid}` |
| Quem monta a chave | **Somente o servidor**, a partir de ids do banco e do `TenantContext`. Nome de arquivo, caminho ou chave vindos do cliente nunca entram. `../`, barras e nomes originais são irrelevantes porque a chave não os contém |
| Credenciais | O prefixo **não** é uma fronteira de permissão: a aplicação usa um único conjunto de credenciais para o bucket. A fronteira é a verificação na aplicação: antes de emitir qualquer URL pré-assinada (envio ou download) ou apagar um objeto, `assert str_starts_with($key, "companies/{$ctx}/")` e a linha do anexo é carregada pelo escopo do tenant (a chave nunca é aceita do cliente) |
| Privacidade | Bucket privado; nenhum objeto público; sem listagem para a aplicação além do necessário (purge por prefixo é do papel de manutenção); download pelo endpoint da API, que checa tenant, visibilidade e estado a cada pedido e entrega com `X-Accel-Redirect` (US-SEC-04, BR-TEN-08) |
| Envio | Pedir URL exige acesso à ordem (404 de outro tenant); URL de PUT pré-assinado restrita a chave, tipo e tamanho declarados; `pending`/`rejected`/removido nunca baixável (404) |
| Encerramento da empresa (evolução futura) | Remoção por prefixo `companies/{company_id}/` (BR-SEC-12), executada pelo papel de manutenção, depois do purge das tabelas |
| Residual | Com a entrega por `X-Accel-Redirect` não há URL "portadora" (a reatribuição vale na próxima chamada). Só no fallback do ADR-0006 (URL pré-assinada direta, não usado) a URL de 5 min seria portadora e não revogável |

## 8. Exportações e relatórios (e consultas do dashboard no MVP)

- Consultas de relatório e dashboard partem dos **mesmos modelos com escopo** (ou de *query objects* que o aplicam); SQL cru de relatório entra na lista de classes revisadas e conta com o RLS como rede de segurança.
- Exportação (US-DSH-10, evolução futura): job `TenantAwareJob` na fila `default`, gera o arquivo em `companies/{company_id}/exports/{uuid}`, registra em `report_exports` (tenant, usuário, tipo, expiração); download por endpoint da API com checagem de autorização a cada pedido (mesma entrega dos anexos); arquivo apagado na expiração. O conteúdo respeita a visibilidade de quem pediu (BR-DASH-00a, BR-PER-07: sem coluna financeira sem `finance.view`).
- Agregações do dashboard e filtros por período convertem datas do fuso da empresa para intervalos UTC antes de consultar (`data-model.md` §8).

## 9. Migrations e seeds

### 9.1 Migrations de schema

- **Uma** execução de migration atende todos os tenants (schema único). Rodam com o papel `sf_owner`, no CI e no deploy; nunca com o papel da aplicação.
- O helper `App\Support\Database\Rls` **habilita e força o RLS com a política padrão** e concede os privilégios ao `sf_app`; a migration de cada tabela de tenant o chama. Uma tabela de tenant sem `company_id`, FK composta ou política é pega pelos testes ARQ-01, ARQ-02 e ARQ-03.
- Migrations destrutivas seguem NFR-REL-10 (passo explícito, nunca automático em produção; expandir e contrair).

### 9.2 Migrations de dados (BR-TEN-15)

Qualquer migration que altere **dados** de tenant itera **todas** as empresas: lê os ids de `companies` (conexão `maintenance`), e para cada uma define o contexto, executa em transação própria, registra o resultado e é **idempotente e retomável** (pode ser reexecutada). Exemplos de evolução futura: (a) inserir em `role_permissions` as concessões das novas permissões para todos os papéis semeados (BR-PER-11); (b) acrescentar `company_settings` com defaults para empresas existentes; (c) T19 e novos `CHECK` de `work_order_status_history`. Teste: aplicar em dois tenants e conferir que ambos mudam e nada se mistura (BR-TEN-15).

### 9.3 Seeds

| Tipo | Quando roda | Regras |
|---|---|---|
| **Sistema** | Em toda instalação (migration/seeder idempotente) | Catálogo `permissions` a partir do arquivo versionado da matriz (BR-PER-03); upsert, nunca apaga |
| **Por tenant** | No cadastro da empresa e em migrações de dados para empresas existentes | `TenantProvisioner` (módulo Identity): 5 papéis, `role_permissions` conforme o **escopo vigente** (`config('serviceflow.rbac_phase')`, cujo padrão é o do MVP), linha do contador `work_order` (BR-TEN-11). Mesma classe usada pelo cadastro, pelo seeder e pelos testes |
| **Demonstração** | Só em `local`, por comando explícito | Empresas fictícias com `is_demo = true` (o seeder de desenvolvimento cria duas, A e B, para exercitar o isolamento à mão), dados determinísticos (NFR-PORT-03), claramente identificados; **nenhum** seed de produção cria dado de tenant (BR-TEN-15) |

Teste de paridade matriz × banco (BR-PER-03) roda contra a empresa criada pelo `TenantProvisioner` no escopo vigente.

## 10. Onboarding de nova empresa

Cadastro público (US-TEN-01, BR-TEN-11): **uma transação**, tudo ou nada.

```mermaid
sequenceDiagram
    participant U as Visitante
    participant API as API Laravel
    participant PG as PostgreSQL
    U->>API: POST /auth/register-company (empresa, nome, e-mail, senha)
    API->>API: rate limit 5 por hora por IP, valida e normaliza e-mail, politica de senha
    API->>PG: BEGIN
    API->>PG: gera company_id, define contexto do banco
    API->>PG: INSERT companies (padroes BRL, America/Sao_Paulo, pt-BR)
    API->>PG: INSERT users (e-mail unico global)
    API->>PG: INSERT company_user (owner, ativo)
    API->>PG: TenantProvisioner: INSERT roles x5, role_permissions, company_counters
    API->>PG: COMMIT
    API->>U: sessao iniciada com empresa ativa e redireciona para onboarding
```

Pontos de atenção:

- Violação de unicidade de `users.email` desfaz tudo e vira 422 (risco de enumeração aceito).
- Falha em qualquer etapa (inclusive o `TenantProvisioner`) desfaz a empresa, o usuário e o vínculo (teste da BR-TEN-11).
- **O cadastro não grava `audit_logs`:** a ação `RegisterCompany` (módulo **Identity**, ao lado do `TenantProvisioner`) é atômica (empresa, papéis, concessões, contador, conta do Owner e vínculo em uma transação; o teste ISO-67 injeta falha depois dos papéis e confere zero empresas e zero usuários); o evento de autenticação do cadastro vai só para o log estruturado.
- **Sem verificação de e-mail** no cadastro (evolução futura); o onboarding (SCR-06) é só interface, não cria dado de domínio.
- Depois do commit, a sessão nasce com `active_company_id` da nova empresa; o contexto do banco é limpo no fim da requisição.
- Empresa de demonstração: mesmo `TenantProvisioner`, mais o seeder de dados (seção 9.3).

## 11. Suporte e administração da plataforma

**Existe super-admin? Não.** BR-TEN-14 ("não existe papel de super-admin da plataforma com acesso transversal a dados de tenants na v1; suporte, se necessário, por acesso à infraestrutura e fora do escopo da aplicação"), US-SEC-13 critério 3 e o critério de `acceptance-criteria.md` ("não existe rota ou permissão de super-admin transversal") confirmam. Consequências para o desenho:

| Necessidade | Como é atendida | Observação |
|---|---|---|
| Ajudar cliente que perdeu o acesso | Recuperação de senha por e-mail (US-TEN-03). Se o Owner perdeu o e-mail, **não há** caminho na aplicação | Exige procedimento manual de suporte, com verificação de identidade fora do sistema |
| Corrigir dado de um tenant | Acesso direto ao banco por operador, com papel `sf_maintenance` ou `sf_owner`, fora da aplicação | Registrar quem, quando e o quê; evitar mudar dado de cliente sem pedido dele |
| Catálogo de planos e permissões | Por migration/seeder no deploy, **sem tela** | `plans` é global e somente leitura para tenants |
| Métricas da plataforma | Agregados sem dado pessoal (contagens por tabela, filas, erros) via logs e métricas (NFR-OBS-05), sem tela por tenant | Não identificar empresa nem usuário em métrica |
| Encerrar empresa (evolução futura) | Job de purge ordenado após carência de 30 dias (BR-SEC-12) | Exportação antes da exclusão também é evolução futura (US-SEC-14) |
| Personificar usuário ("login como") | **Não existe** | Se um dia existir, exigirá trilha de auditoria |
| Transferência de propriedade | Evolução futura (`company.transfer_ownership`), só o Owner | US-BIL-07 |

## 12. Testes de isolamento

Alinhados a `business-rules.md` §13.1; detalham, em casos concretos, a lista resumida de `async-cache-files.md` §8.2 e §8.3. Convenções: "A" e "B" são empresas distintas com dados semeados; "usuário A" tem o papel indicado; todo teste de **escrita** confirma também que **nada** mudou em B (linha, `audit_logs`, `work_order_status_history`, fila, storage); respostas de 404 não revelam existência. Escopo = MVP ou evolução futura ("futuro").

### 12.1 HTTP: recurso de outra empresa (BR-TEN-04, BR-TEN-16)

| ID | Caso concreto | Esperado | Escopo |
|---|---|---|---|
| ISO-01 | Owner A: `GET /customers/{id de B}` | 404, corpo sem dado de B | MVP |
| ISO-02 | Owner A: `PATCH /customers/{B}` e `POST /customers/{B}/archive` | 404; cliente B inalterado, sem evento | MVP |
| ISO-03 | Owner A: revelar documento (`customers.view_sensitive`) do cliente B | 404; nenhum valor no corpo | MVP |
| ISO-04 | Contatos, endereços e equipamentos de B: `GET`, `PATCH`, `DELETE` por id (e pela rota do cliente de A com id filho de B) | 404 em todos | MVP |
| ISO-05 | Serviços e categorias de B: `GET`, `PATCH`, inativar, arquivar | 404 | MVP |
| ISO-06 | Técnicos de B: `GET`, `PATCH`, desativar, arquivar | 404 | MVP |
| ISO-07 | Ordem de B: `GET` detalhe, histórico, comentários, anexos, materiais | 404 | MVP |
| ISO-08 | Ordem de B: `PATCH` | 404; ordem B inalterada; 0 linhas novas em `audit_logs` | MVP |
| ISO-09 | Ordem de B: as 18 transições (T01 a T18), parametrizado | 404; `status` de B igual; 0 linhas em `work_order_status_history` | MVP |
| ISO-10 | `POST /work-orders/{B}/transitions` com `action=assign` e técnico de A | 404; sem atribuição criada | MVP |
| ISO-11 | Comentar, anexar (pedir URL), registrar material, remover anexo ou material na ordem de B | 404; 0 linhas e 0 objetos novos | MVP |
| ISO-12 | Baixar anexo de B por id (US-SEC-04) | 404; nenhum conteúdo entregue | MVP |
| ISO-13 | Usuários: `PATCH` de papel e desativar membro de B | 404 | MVP |
| ISO-14 | Convites: reenviar convite de B; listar convites | 404; lista contém só A | MVP |
| ISO-15 | `PATCH /companies/current`: não existe rota com id de empresa; a edição afeta só a empresa ativa | Só A muda; B inalterada | MVP |
| ISO-16 | `GET /dashboard` com dados distintos em A e B | Totais de A; nenhum total de B | MVP |
| ISO-17 | Customer A: ordem, orçamento e anexo do cliente B, mesma empresa e empresas distintas | 404 | futuro |

### 12.2 `company_id` forjado e referências cruzadas (BR-TEN-02, BR-TEN-05, US-SEC-03)

| ID | Caso concreto | Esperado | Escopo |
|---|---|---|---|
| ISO-18 | `POST /customers` com `company_id` de B no corpo | Registro criado em A (campo ignorado) ou 422; **nada** em B | MVP |
| ISO-19 | Cabeçalho `X-Company-Id: B` e query `?company_id=B` em qualquer GET e POST | Ignorados; dados de A | MVP |
| ISO-20 | `POST /work-orders` com `number`, `status`, `source`, `created_by`, `company_id` (BR-SEC-01) | Ignorados ou 422; ordem nasce `open`, `source=staff`, número do contador | MVP |
| ISO-21 | `POST /work-orders` com `customer_id`, `address_id`, `contact_id`, `asset_id`, `service_id` ou `technician_id` de B | 422 em cada caso | MVP |
| ISO-22 | `POST /work-orders` com `contact_id` ou `asset_id` de **outro cliente da mesma empresa** (BR-CUS-11) | 422 | MVP |
| ISO-23 | SQL direto como `sf_owner` **com o contexto do banco definido** (`FORCE` aplica a política ao dono): inserir ordem de A apontando para cliente de B | Violação da FK composta | MVP |
| ISO-24 | SQL direto: ordem com `address_id` de outro cliente da mesma empresa; ativo com `installation_address_id` de outro cliente | Violação da FK `(company_id, customer_id, id)` | MVP |
| ISO-25 | SQL direto: `company_user` com `role_key` inexistente na empresa; `technicians.user_id` sem vínculo na empresa; `created_by` de membro de outra empresa | Violação de FK | MVP |
| ISO-26 | SQL direto: convite com `role_key = 'owner'`; segundo vínculo `owner` na mesma empresa | Violação de `CHECK` e de índice único parcial | MVP |

### 12.3 Listas, busca e unicidade (BR-TEN-06)

| ID | Caso concreto | Esperado | Escopo |
|---|---|---|---|
| ISO-27 | `GET /customers?search=<nome de cliente de B>` e busca exata pelo documento de um cliente de B | 0 resultados | MVP |
| ISO-28 | Mesmo CPF/CNPJ cadastrado em A e em B | Ambos 201; `document_hash` diferentes (BR-CUS-04); duplicar em A: 409 | MVP |
| ISO-29 | Mesmo nome de serviço, mesma categoria e mesmo `number_seq` em A e B | Permitido; duplicar em A: 409 | MVP |
| ISO-30 | `GET /work-orders?customer_id={B}` e `?technician_id={B}` | 422 ou lista vazia, sem diferença observável de id inexistente | MVP |
| ISO-31 | Totais, contagem de páginas e cursores de paginação | Só dados de A; cursor emitido por B é inválido | MVP |
| ISO-32 | Combobox de cliente, técnico e serviço (SCR-11) | Só opções de A | MVP |

### 12.4 Banco e RLS (RLS adotado; seção 4)

| ID | Caso concreto | Esperado | Escopo |
|---|---|---|---|
| ISO-33 | Como `sf_app`, sem contexto: `SELECT` em toda tabela de tenant; `INSERT` | 0 linhas; `INSERT` negado | MVP |
| ISO-34 | Contexto A: `DB::table('work_orders')->count()` e `UPDATE work_orders SET priority='high'` sem `WHERE` | Conta e altera só linhas de A; B intacta | MVP |
| ISO-35 | Contexto A: `INSERT` com `company_id` de B | Violação da política (`WITH CHECK`) | MVP |
| ISO-36 | Contexto A, `withoutGlobalScopes()` ativo, buscar registro de B | RLS devolve vazio; Policy também nega (BR-TEN-03) | MVP |
| ISO-37 | `sf_app` tenta `UPDATE` e `DELETE` em `audit_logs`, `work_order_status_history`; o dono tenta via trigger | Negado (privilégio e trigger) (BR-AUD-04) | MVP |
| ISO-38 | Consulta aos catálogos: toda tabela com coluna `company_id` tem RLS **habilitado, forçado** e política; tabelas sem `company_id` ⊂ lista de exceções (3.4 e 4.2) | Passa | MVP, contínuo |
| ISO-39 | `sf_app` não é superusuário, não é dono, sem `BYPASSRLS` | Passa | MVP |
| ISO-40 | `company_user`: com `app.user_id` e sem empresa, só vínculos da própria conta; nunca de outro usuário | Passa | MVP |

### 12.5 Jobs, eventos, notificações (BR-TEN-07)

| ID | Caso concreto | Esperado | Escopo |
|---|---|---|---|
| ISO-41 | Despachar job de tenant sem `company_id` (ou inválido) | Exceção no despacho; se chegar ao worker, falha sem processar e vai a `failed_jobs` | MVP |
| ISO-42 | Job com `company_id` A e id de entidade de B | Registro não encontrado, erro permanente, nenhum efeito | MVP |
| ISO-43 | Mesmo processo de worker: job de A, depois job de B, depois job com exceção | Contexto correto em cada um; vazio entre eles (inclusive após exceção) | MVP |
| ISO-44 | Reprocessar o mesmo job (retentativa, reentrega, `queue:retry`) | Mesmo estado final, 1 e-mail, 1 linha `sent` | MVP |
| ISO-45 | Listener recebe evento com `companyId` diferente do contexto (quando houver eventos de domínio) | Exceção | futuro |
| ISO-46 | Notificação com destinatário de outro tenant (BR-NOT-12) | Falha, sem envio | MVP |
| ISO-47 | `dedup_key` igual em A e B | Ambos registrados (unicidade por `(company_id, dedup_key)`) | MVP |
| ISO-48 | Tarefa agendada por tenant: falha na empresa A | B processada normalmente; falha registrada com `company_id` | futuro |
| ISO-49 | Jobs de tenant não usam `SerializesModels` | Teste de arquitetura | MVP |
| ISO-79 | Job de redefinição de senha (exceção "sem tenant", 5.2) com contexto do banco vazio; outra classe "sem tenant" fora da lista | O job só lê `users` e `password_reset_tokens` e não toca tabela de tenant; a classe fora da lista falha ARQ-07 | MVP |

### 12.6 Cache, rate limit e sessão

| ID | Caso concreto | Esperado | Escopo |
|---|---|---|---|
| ISO-50 | Dashboard com mesmo filtro e período em A e B | Resultados distintos; chaves começam por `t:{company_id}:` | MVP |
| ISO-51 | Owner e Technician da mesma empresa pedem o dashboard | Escopos distintos, sem compartilhar chave (BR-DASH-00) | MVP |
| ISO-52 | Mudar a matriz de papéis ou o papel de um vínculo em A | Nenhum efeito em B; cache de A atualizado | MVP |
| ISO-53 | Esgotar "50 convites por hora" em A | B continua enviando (limite por empresa) | MVP |
| ISO-54 | Vínculo desativado, sessão aberta (BR-USR-06) | 401 na próxima requisição; a mesma conta, ativa em outra empresa, continua válida | MVP |
| ISO-55 | Conta com vínculos em A e B (seletor): empresa ativa A | Só dados de A; trocar para B exige vínculo ativo; sem vínculo, 404 sem revelar B | futuro |

### 12.7 Arquivos (BR-TEN-08, US-SEC-04)

| ID | Caso concreto | Esperado | Escopo |
|---|---|---|---|
| ISO-56 | Pedir URL de envio para ordem de B | 404; nenhuma linha, nenhum objeto | MVP |
| ISO-57 | Cliente envia chave, caminho ou nome com `../` ou prefixo de B | Ignorado: chave montada no servidor | MVP |
| ISO-58 | Linha de anexo adulterada com `storage_key` de B | A asserção de prefixo falha; nada é assinado nem entregue | MVP |
| ISO-59 | Baixar anexo `pending`, `rejected` ou removido; PUT com URL de envio expirada | 404 ou negado | MVP |
| ISO-60 | Logotipo e exportação de B | Só acessível ao tenant dono | MVP / futuro |
| ISO-61 | Purge por prefixo da empresa A | Remove só `companies/{A}/`; objetos de B intactos | futuro |
| ISO-80 | Arquivo poliglota (começa com `FF D8 FF` ou `%PDF-`) enviado por PUT com `Content-Type: text/html`, depois baixado | Nunca entregue como `text/html`: `Content-Type` do banco, `nosniff`, `Content-Security-Policy: sandbox`, `attachment` fora de imagem | MVP |
| ISO-81 | Acesso direto do cliente à `location` interna do Nginx usada pelo `X-Accel-Redirect` | 404; só o proxy a alcança | MVP |

### 12.8 Identidade e convites (BR-USR-11)

| ID | Caso concreto | Esperado | Escopo |
|---|---|---|---|
| ISO-62 | Convidar e-mail inexistente e e-mail com conta em B | Resposta idêntica em status, corpo e formato; tempo comparável | MVP |
| ISO-63 | Convidar membro ativo da própria empresa | 409 (dado da própria empresa) | MVP |
| ISO-64 | Token de convite de A | Cria vínculo só em A; reutilizado ou expirado: rejeitado | MVP |
| ISO-65 | Aceite por conta com vínculo ativo em outra empresa (v1) | Recusado só ao dono do e-mail, sem criar vínculo, convidante vê "pendente" | MVP |
| ISO-66 | `GET /users` como A; busca por e-mail de usuário que só existe em B | Só membros de A; não encontrado | MVP |
| ISO-67 | Cadastro de empresa com falha injetada na semeadura | Nenhum `companies`, `users`, `company_user` persistido (BR-TEN-11) | MVP |

### 12.9 Autorização dentro do tenant

| ID | Caso concreto | Esperado | Escopo |
|---|---|---|---|
| ISO-68 | Technician A abre, lista, comenta, anexa ou transiciona ordem de outro técnico | 404; após reatribuição, o antigo perde acesso; ordens fechadas e canceladas continuam visíveis ao atual | MVP |
| ISO-69 | Technician: `GET /customers`; resposta de ordem sem `document`, sem `internal_notes`, sem valores | 403; campos omitidos | MVP |
| ISO-70 | Technician e Dispatcher (MVP) chamam `POST /invitations`, `PATCH /companies/current`, `POST /customers/{id}/archive` (a API não tem `DELETE` de cliente), `POST /services` | 403 | MVP |
| ISO-71 | Administrator altera outro Administrator, o Owner ou assinatura | 403 | MVP / futuro |
| ISO-72 | Upload inválido: `.exe`, `.svg`, 11 MB, falso `.jpg` | 422 ou `rejected`; nunca baixável | MVP |
| ISO-73 | Excesso de requisições em login, reset, convite, upload | 429 com `Retry-After` | MVP |
| ISO-74 | Total ou custo forjado: custo de material e, numa versão futura, total de orçamento | Recalculado ou rejeitado | MVP / futuro |
| ISO-75 | Webhook duplicado | 1 efeito, duas respostas 2xx | futuro |

### 12.10 Concorrência e numeração

| ID | Caso concreto | Esperado | Escopo |
|---|---|---|---|
| ISO-76 | 50 criações paralelas em A e 50 em B ao mesmo tempo | A: 1 a 50 consecutivos; B: 1 a 50; sem lacunas | MVP |
| ISO-77 | Mesma `Idempotency-Key` usada por usuário de A e usuário de B | Ordens distintas, sem vazamento | MVP |
| ISO-78 | Mesma chave e mesmo payload no mesmo usuário; mesma chave com payload diferente | Mesma ordem; 422 `idempotency_key_reuse` | MVP |

### 12.11 Testes de arquitetura (CI, bloqueantes)

| ID | Verificação | Fonte |
|---|---|---|
| ARQ-01 | Toda tabela do schema tem `company_id NOT NULL` com FK, **exceto** a lista fechada de globais (3.4 e 4.2) | BR-TEN-01 |
| ARQ-02 | Toda FK entre tabelas de tenant é composta com `company_id`; toda unicidade de negócio inclui `company_id`, exceto as globais listadas | BR-TEN-05/06 |
| ARQ-03 | RLS ligado, forçado e com política em toda tabela de tenant | seção 4 |
| ARQ-04 | Todo modelo de tenant usa `BelongsToTenant`; nenhum usa `$guarded = []` | BR-SEC-01 |
| ARQ-05 | `withoutTenant`, `withoutGlobalScopes`, `DB::table`/SQL cru em tabela de tenant e `User::query()` só em classes da lista | seção 3 |
| ARQ-06 | `Cache::` e `Redis::` só pelo `TenantCache` ou classes da lista; chaves com prefixo `t:` | BR-TEN-09 |
| ARQ-07 | Todo job de tenant estende `TenantAwareJob` e não usa `SerializesModels`; os jobs "sem tenant" (redefinição de senha) estão numa lista fechada (5.2) | BR-TEN-07 |
| ARQ-08 | Toda rota tem autenticação, tenant e permissão no middleware (exceto as públicas do contrato); rota sem classificação (pública, autenticada ou permissão) falha o CI, e a classificação é provada por HTTP (401, 403, 404) em `RouteAuthorizationMatrixTest` | BR-PER-01, BR-TEN-16 |
| ARQ-09 | Não existe rota nem permissão "super" ou transversal a tenants | BR-TEN-14, US-SEC-13 |
| ARQ-10 | Chaves de storage geradas só por `StorageKey` e sempre com o prefixo do tenant | BR-TEN-08 |
| ARQ-11 | Os módulos dependem uns dos outros só pelo grafo de `system-design.md` §3.1 | ADR-0014 |
| ARQ-12 | Controllers não usam Eloquent nem o banco: chamam uma Action ou um *query object* | ADR-0014 |

O ARQ-05 procura `withoutGlobalScope(s)`, `DB::table`, `DB::select`, `DB::insert`, `DB::update`, `DB::delete`, `DB::statement`, `DB::unprepared`, `DB::connection(` e `User::query()` e só deixa passar as classes listadas, cada uma com a razão. Outras regras de arquitetura verificadas (ADR-0014): `Tenancy` não depende de `Identity` nem de `Audit`; `Audit` não depende de `Identity`; o módulo `Files` depende só de `Tenancy`; nenhuma rota serve o disco local; o Pest roda em ordem aleatória e o Eloquent lança erro em carregamento preguiçoso fora de produção.

## 13. Riscos

| ID | Risco | Impacto | Mitigação | Residual |
|---|---|---|---|---|
| R-01 | Consulta sem escopo (SQL cru, `DB::table`, `withoutGlobalScopes`) | Vazamento entre tenants | Lista de classes, ARQ-05, RLS, ISO-34/36 | Baixo com RLS; médio sem |
| R-02 | Contexto de tenant herdado por outra requisição ou job (conexão ou processo reaproveitado) | Vazamento | Reset no início e no fim, falha fechado, ISO-43 | Baixo |
| R-03 | Tabela nova sem `company_id`, FK composta ou política | Furo permanente | Helper de migration, ARQ-01/02/03 | Baixo |
| R-04 | Job sem contexto ou com entidade de outro tenant | Vazamento ou efeito errado | `TenantAwareJob`, sem `SerializesModels`, ISO-41/42 | Baixo |
| R-05 | Cache compartilhado | Vazamento | `TenantCache`, ARQ-06, ISO-50/51 | Baixo |
| R-06 | Chave de storage montada com dado do cliente | Acesso a arquivo alheio | Chave só no servidor, asserção de prefixo, ISO-57/58 | Baixo |
| R-07 | `users` global lido sem junção | Enumeração e vazamento de nome ou e-mail | Seção 3.4, ARQ-05, ISO-66 | Médio (RLS não cobre) |
| R-08 | Aplicação conectada com papel privilegiado (dono, superusuário, `BYPASSRLS`) | Anula o RLS | ISO-39, script de criação de papéis | Baixo |
| R-09 | Papel de manutenção usado fora do escopo | Acesso transversal | Credencial fora dos processos em execução; funções `SECURITY DEFINER` de escopo fixo, com as classes chamadoras listadas no ARQ-05 | Médio (é acesso transversal por natureza) |
| R-10 | Migration de dados que esquece tenants antigos | Dado inconsistente | Helper de iteração, ARQ-11 | Baixo |
| R-11 | Vizinho barulhento (um tenant satura fila ou banco) | Degradação para todos | Limites por tenant, rate limit, paginação, índices; medição numa versão futura | Médio, sem SLA (NFR §11) |
| R-12 | Restaurar apenas uma empresa de um backup | Não suportado | Backup lógico em formato que permita restauração seletiva (`async-cache-files.md` §7); restaurar uma empresa seria um procedimento manual | Aceito para a v1 |
| R-13 | Enumeração de e-mail pelo cadastro público | Revela contas | Aceito; rate limit de 5 por hora por IP | Aceito |
| R-14 | Operador de suporte altera dado direto no banco | Sem trilha na aplicação | Procedimento, log de comandos, ausência de super-admin (BR-TEN-14) | Médio |
| R-15 | Índice parcial ou de busca parcial perde desempenho sob RLS | Lentidão | Medir com `EXPLAIN`; alternativa de política por função leakproof ou coluna de busca separada | A medir |
| R-16 | Pooler em modo transação introduzido depois | Contexto de sessão deixa de ser seguro | Documentar; migrar para `SET LOCAL` por transação antes de adotar pooler | Baixo enquanto não houver pooler |
