# Modelo de dados e ERD: ServiceFlow

> Schema do banco do MVP: decisões de modelagem, ERD, dicionário de dados, índices e retenção. Entidades de versões futuras aparecem só em nível de estrutura (seção 9). Regras de negócio citadas (BR-*) estão em [`business-rules.md`](../product/business-rules.md).
> Estratégia de isolamento entre empresas, RLS, jobs, cache e testes: ver [`multi-tenancy.md`](multi-tenancy.md). Este documento define **onde** o tenant aparece no schema; aquele define **como** é aplicado.

## 0. Como ler

- **Tipos** em PostgreSQL. "Nulo": `N` = `NOT NULL`, `S` = aceita `NULL`.
- **Tenant** = linha pertencente a uma empresa (`company_id NOT NULL`, BR-TEN-01). **Global** = sem `company_id` (seção 4.2, lista fechada de exceções).
- Rastreabilidade: cada tabela cita as regras que a justificam (matriz completa na seção 11).
- Nomes de tabelas e colunas em inglês, `snake_case`, tabelas no plural (convenção do Laravel).
- Este documento **não é migration**: o schema é criado pelas migrations em `apps/api/database/migrations/`.

## 1. Decisões transversais de modelagem

### 1.1 Tipo de identificador

**Decisão:** chave primária `uuid` (versão 7, ordenável no tempo) em todas as tabelas de domínio, gerada pela aplicação. Não existe `bigint` autoincremento exposto ao cliente.

| Critério | UUID v7 | `bigint` identity | ULID |
|---|---|---|---|
| IDOR e enumeração (BR-TEN-04) | IDs não adivinháveis; ainda assim a defesa é o escopo, não o sigilo | Sequencial: revela volume e permite varredura | Igual ao UUID |
| Vazamento de volume entre tenants | Nenhum | Contador global revela quantas ordens a plataforma tem | Nenhum |
| Tipo nativo no PostgreSQL | `uuid` (16 bytes), com operadores e índices nativos | `bigint` (8 bytes) | Sem tipo nativo (`char(26)` ou conversão) |
| Localidade de índice | Boa (prefixo temporal); UUID v4 seria ruim | Ótima | Boa |
| Tamanho de índices e FKs compostas `(company_id, id)` | 32 bytes por par | 24 bytes | 42 bytes em texto |
| Geração antes do `INSERT` (idempotência, jobs, URLs pré-assinadas, chave de storage) | Sim | Não (depende do banco) | Sim |
| Suporte do Laravel | `HasUuids` e colunas `uuid` | Padrão | Suporte existe, menos usado |

**Geração ([ADR-0018](adr/adr-0018-versoes-fixadas-fase-3.md)):** a aplicação gera o UUID v7 (`HasUuids` do Laravel 13, `Str::uuid7()`), porque o id é necessário antes do `INSERT` (storage, idempotência, jobs, cadastro atômico), e **toda PK `uuid` também declara `DEFAULT uuidv7()`** (função nativa do PostgreSQL 18, tipo `uuid`) como rede de segurança para inserções fora da aplicação (seed, `psql`). O banco **não** é a fonte do id.

Custo aceito: índices cerca de 50% maiores que `bigint`. Para o volume de referência (DEMO-M: 20 mil ordens) é irrelevante. Alternativa rejeitada: `bigint` interno mais UUID público (duas chaves em toda tabela, mais joins mentais e mais risco de vazar a chave interna).

**Exceções com chave natural ou fixa** (todas globais ou de catálogo): `permissions.code` (catálogo semeado, estável, referenciado por código na matriz BR §3.2); `failed_jobs.id` (tabela do Laravel, `bigserial`, mais a coluna `uuid` única; implementada assim) e, se o driver de sessão for `database`, `sessions.id` (a tabela `sessions` **não** existe: a sessão está no Valkey); `password_reset_tokens.email` (tabela do Laravel); `company_counters (company_id, name)`; `company_user (company_id, user_id)` (BR-TEN-10 exige PK composta); `role_permissions (company_id, role_id, permission_code)`; `audit_log_client_data.audit_log_id` (PK 1:1 com o evento).

### 1.2 Instantes, datas e fuso

- Todo instante é `timestamptz(6)` armazenado em UTC (BR §0.1). A conexão do banco fixa `timezone = 'UTC'`; o fuso da empresa (`companies.timezone`, IANA) só afeta apresentação, agrupamento por dia (dashboard BR-DASH-00) e o ano do número da ordem (BR-WO-03).
- Precisão 6 (microssegundos) em tabelas de evento (`occurred_at`) para ordenar eventos da mesma transação. O padrão `timestamps()` do Laravel pode usar precisão menor: por isso usa-se `timestampsTz(6)`: toda coluna de instante das migrations é `timestamptz(6)` com `useCurrent()` onde há default; as três conexões do Laravel fixam `timezone = UTC`. O Eloquent grava `Y-m-d H:i:s` e cortaria os microssegundos: `audit_logs.occurred_at` usa `$dateFormat = 'Y-m-d H:i:s.u'` no modelo `AuditLog`, porque o desempate do cursor `(occurred_at, id)` depende deles (teste `AuditLogOrderingTest`).
- **Exceções ao UTC (valores de calendário, não instantes):** `quotes.valid_until` (`date`, comparado por data no fuso da empresa, BR-QUO-05), `customer_assets.installed_on` (`date`) e, numa versão futura, `working_hours.start_time`/`end_time` (`time`, horário local da empresa, BR-SCH-07/08).
- Colunas padrão de tenant: `created_at N default now()`, `updated_at N default now()` (a aplicação grava; o default é rede de segurança). Tabelas append-only não têm `updated_at` (as demais exceções estão nas convenções da seção 7).

### 1.3 Dinheiro e quantidades

- Dinheiro: `numeric(12,2)` (máx. 9.999.999.999,99, igual ao teto de BR-QUO-14), moeda única por empresa (`companies.currency_code`). **Nunca** `float`/`real`/`double precision`, nem `money`.
- Quantidade: `numeric(10,3)`. Percentual: `numeric(5,2)` com `CHECK` entre 0 e 100.
- Arredondamento: o `round(numeric, 2)` do PostgreSQL arredonda "metade para longe de zero"; para valores não negativos isso é exatamente *half-up* (BR-WO-44, BR-QUO-13). Por isso o custo da linha de material é uma **coluna gerada** (`GENERATED ALWAYS AS ... STORED`): o banco impede que um total divergente seja gravado, mesmo por bug. Colunas geradas não podem referenciar outras geradas; expressões repetidas são aceitas.
- Valores negativos só se algum dia existirem estornos como linha própria; hoje estorno é `voided_at` (BR-QUO-16), então todos os `CHECK` são `>= 0` ou `> 0`.

### 1.4 Exclusão: soft delete, RESTRICT e hard delete

| Situação | Política | Tabelas |
|---|---|---|
| Entidade com histórico referenciada por ordens | **Soft delete** (`deleted_at timestamptz(6)`), UI "arquivar" | `customers`, `customer_contacts`, `customer_addresses`, `customer_assets`, `service_categories`, `services`, `technicians`, `work_order_attachments`, `work_order_materials` |
| Vínculo de usuário com a empresa | **Desativação** (`company_user.status = 'inactive'`), a conta global e o vínculo permanecem (BR-USR-06) | `company_user` |
| Ordens | **Sem exclusão e sem `deleted_at`**: o equivalente é cancelar | `work_orders` |
| FK que protege integridade | `NO ACTION` (equivale a RESTRICT, ver nota) | todas as FKs entre tabelas de tenant |
| Linha filha que só existe com o pai | `ON DELETE CASCADE` | `role_permissions`, `technician_specialties`, `notification_attempts`, `audit_log_client_data` (e `quote_items` numa versão futura) |
| Dado de baixo valor e temporário | **Hard delete** por job | `invitations` expirados ou aceitos há mais de 30 dias (BR-USR-05), `idempotency_keys` vencidas, `password_reset_tokens`, anexos `pending` órfãos (linha e objeto), sessões expiradas |
| Encerramento da empresa (BR-SEC-12) | Job de purge ordenado e em lotes (evolução futura); **não** `ON DELETE CASCADE` a partir de `companies` | todas as tabelas de tenant |

**Nota sobre `NO ACTION` × `RESTRICT`:** no PostgreSQL, `NO ACTION` é verificado no fim do comando e `RESTRICT` imediatamente; ambos impedem o `DELETE` do pai com filhos (BR-CUS-13). Usar `NO ACTION` mantém o efeito de `RESTRICT` e deixa o job de purge da empresa remover pais e filhos no mesmo comando. As FKs para `companies` são `NO ACTION` de propósito: um `DELETE FROM companies` acidental falha em vez de apagar o tenant inteiro em cascata (a alternativa, `CASCADE`, seria mais simples e mais perigosa).

**Unicidade com soft delete.** Cada unicidade abaixo indica se vale "entre ativos" (índice parcial `WHERE deleted_at IS NULL`) ou "incluindo arquivados" (sem `WHERE`). Exemplo decisivo: o documento do cliente é único **incluindo arquivados** (BR-CUS-05); o nome de serviço é único **só entre não arquivados** (BR-SVC-01/02).

### 1.5 Chaves estrangeiras compostas para impedir referência entre tenants (BR-TEN-05)

Padrão em toda tabela de tenant:

1. `PRIMARY KEY (id)` e `UNIQUE (company_id, id)` (a segunda existe só para ser alvo de FK; custo: um índice extra por tabela).
2. Toda FK para outra tabela de tenant é composta: `FOREIGN KEY (company_id, parent_id) REFERENCES parent (company_id, id)`. O banco recusa uma ordem da empresa A que aponte para cliente da empresa B, mesmo que a aplicação tenha bug.
3. **Invariantes mais fortes** onde a regra de negócio pede "mesmo cliente" (BR-CUS-11, BR-WO-01): `customer_addresses`, `customer_contacts` e `customer_assets` têm também `UNIQUE (company_id, customer_id, id)`, e `work_orders` referencia `(company_id, customer_id, address_id)`, `(company_id, customer_id, contact_id)` e `(company_id, customer_id, asset_id)`. Assim o banco garante que endereço, contato e equipamento da ordem pertencem ao cliente da ordem.
4. FK opcional (`contact_id`, `asset_id`, ...) usa `MATCH SIMPLE` (padrão): se qualquer coluna da FK for `NULL`, a FK não é verificada, o que é o comportamento desejado para referência opcional.
5. **`ON DELETE SET NULL` em FK composta** anularia também `company_id` (que é `NOT NULL`). O PostgreSQL 15+ aceita `ON DELETE SET NULL (coluna)`; como o modelo quase não exclui nada, adota-se `NO ACTION` em todas e evita-se o recurso.
6. Autoria: `created_by`, `closed_by`, `author_user_id` etc. referenciam `company_user (company_id, user_id)`, o que prova que o autor era membro da empresa. Como usuários nunca são excluídos fisicamente (BR-USR-06), a FK é segura.
7. **Exceções** (sem FK composta): `company_id` isolado para `companies(id)`; polimórficos (`audit_logs.entity_id`, `notifications.subject_id`, `idempotency_keys.resource_id`), cuja integridade é de aplicação e coberta por teste; `users`, que é global.

Todo `FOREIGN KEY` recebe índice na coluna filha começando por `company_id`, **exceto** quando já coberto por outro índice (indicado na tabela). O PostgreSQL não cria índice para FK automaticamente.

### 1.6 CHECKs, enums e imutabilidade

- **Enums como `varchar` + `CHECK (col IN (...))`**, não `CREATE TYPE ... ENUM` nem coluna `smallint` mágica: acrescentar valor numa versão futura é um `ALTER TABLE ... DROP/ADD CONSTRAINT` (transacional e rápido) e o valor lido no SQL é legível. A lista canônica de valores vive em um único lugar no código (enum PHP) e um teste compara com os `CHECK` do banco.
- `CHECK` só para invariantes **locais à linha** e estáveis (faixas, formatos, combinações). Regras entre linhas (um principal por cliente, máximo de 30 anexos, soma de pagamentos) usam índice único parcial, trava de linha ou validação de aplicação com teste.
- **Imutabilidade:** uma função de trigger genérica `forbid_column_update()` (colunas passadas como argumento) protege `company_id`, `number_seq`, `number_year`, `created_at`, `created_by` e `source` em `work_orders` (BR-WO-30: "nunca editáveis") e as colunas fixas de `work_order_assignments`, `work_order_attachments` e `work_order_materials`; `forbid_append_only_change()` protege o conteúdo das tabelas append-only (`work_order_status_history`, `work_order_comments`, `audit_logs`, `notification_attempts`). Além do trigger, o papel de banco da aplicação não recebe `UPDATE`/`DELETE` nas tabelas append-only (ver `multi-tenancy.md` §4.3). Trigger é defesa em profundidade, não substitui a camada da aplicação.

Em `audit_logs` o trigger é `BEFORE UPDATE OR DELETE` e em `audit_log_client_data` só `BEFORE UPDATE`. `forbid_append_only_change()` recusa o `UPDATE` sempre e recusa o `DELETE` exceto quando `session_user = 'sf_maintenance'` (retenção; `session_user` e não `current_user`, porque o `DELETE` em cascata roda como dono).

### 1.7 Extensões do PostgreSQL

| Extensão | Uso | Custo |
|---|---|---|
| `pg_trgm` | Busca parcial por nome/e-mail/telefone de cliente e nome de serviço (`ILIKE '%x%'`), US-CUS-08, SCR-14 | Contrib oficial, gratuita; índice GIN maior que B-tree |
| `btree_gist` | Somente versão futura, se a agenda usar *exclusion constraint* (BR-SCH-04) | Contrib oficial; decisão adiada (seção 9.2) |
| `unaccent` | **Não adotada** no MVP: exigiria função imutável própria para indexar; busca sem acento fica como melhoria | n/a |
| `citext` | **Não adotada**: e-mail é normalizado em minúsculas pela aplicação e protegido por `CHECK`; unicidade sem diferenciar maiúsculas em nomes usa índice por `lower(...)` | n/a |

### 1.8 Contexto de execução do banco (resumo; detalhes em `multi-tenancy.md`)

Três papéis de banco: `sf_owner` (dono dos objetos, só migrations), `sf_app` (aplicação web e workers: sem `BYPASSRLS`, sem `UPDATE`/`DELETE` em tabelas append-only) e `sf_maintenance` (dono das funções `SECURITY DEFINER` de limpeza entre empresas; a retenção por este papel é evolução futura). Este documento assume essa separação nas colunas "Imutabilidade".

**Criação dos papéis (`infra/postgres/init/02-create-roles.sh`; `Rls::grantToApp` nas migrations):** os papéis são criados pelo script de inicialização do contêiner (`sf_owner` e `sf_app` sem `BYPASSRLS`, `sf_maintenance` com `BYPASSRLS`, nenhum superusuário), `sf_owner` é dono do banco e do schema `public`, e `PUBLIC` perde tudo. Conexões do Laravel: `pgsql` (`sf_app`, runtime e testes), `pgsql_owner` (`sf_owner`, só migrations) e `maintenance` (`sf_maintenance`, usada hoje só pelos testes). Privilégios do `sf_app` nas tabelas de tenancy, identidade, auditoria e filas, mínimos e verificados por teste (`has_table_privilege`), sem `TRUNCATE`, `REFERENCES`, `TRIGGER` nem `DEFAULT PRIVILEGES`:

| Tabela | `sf_app` | `sf_maintenance` |
|---|---|---|
| `companies` | `SELECT, INSERT, UPDATE` (sem `DELETE`: remover tenant é o job de versão futura) | `SELECT` |
| `users`, `company_user`, `company_counters` | `SELECT, INSERT, UPDATE` (sem `DELETE`) | n/a |
| `roles`, `role_permissions`, `password_reset_tokens`, `user_remember_tokens` | `SELECT, INSERT, UPDATE, DELETE` | n/a |
| `permissions` | `SELECT` | n/a |
| `audit_logs`, `audit_log_client_data` | `SELECT, INSERT` | `SELECT, DELETE` |
| `failed_jobs` | `SELECT, INSERT, DELETE` e `USAGE, SELECT` na sequência `failed_jobs_id_seq` | n/a |

`sf_maintenance` não tem `UPDATE` em lugar nenhum (se uma versão futura precisar de `UPDATE` de anonimização, decide-se então). Para transferir a propriedade de funções `SECURITY DEFINER`, `sf_owner` recebe `GRANT sf_maintenance TO sf_owner WITH INHERIT FALSE, SET TRUE` (ver `multi-tenancy.md` §4.4). Em execução, os processos `api`, `queue` e `scheduler` só têm a credencial do `sf_app`; as credenciais de dono e de manutenção existem só no serviço `api-tools` (migrations, seed, testes).

## 2. Convenções por tabela

Cada tabela da seção 7 segue: (a) colunas; (b) PK/FKs com política `ON DELETE`; (c) unicidades; (d) índices e o padrão de consulta que os justifica; (e) `CHECK`s; (f) soft delete, sensibilidade e retenção; (g) rastreabilidade. Onde uma tabela não lista "índices", vale só a PK e o `UNIQUE (company_id, id)`.

## 3. ERD

### 3.1 Visão geral (MVP e evolução futura)

Os rótulos das relações de versões futuras começam por "futuro". A legenda abaixo separa as tabelas do MVP das de evolução futura. Atributos ficam nos diagramas por domínio.

```mermaid
erDiagram
    COMPANIES ||--o{ COMPANY_USER : "vincula"
    USERS ||--o{ COMPANY_USER : "participa"
    USERS ||--o{ USER_REMEMBER_TOKENS : "aparelhos lembrados"
    COMPANIES ||--o{ ROLES : "semeia"
    ROLES ||--o{ ROLE_PERMISSIONS : "concede"
    PERMISSIONS ||--o{ ROLE_PERMISSIONS : "catalogo"
    COMPANIES ||--o{ INVITATIONS : "convida"
    COMPANIES ||--o{ CUSTOMERS : "atende"
    CUSTOMERS ||--o{ CUSTOMER_CONTACTS : "tem"
    CUSTOMERS ||--o{ CUSTOMER_ADDRESSES : "tem"
    CUSTOMERS ||--o{ CUSTOMER_ASSETS : "possui"
    COMPANIES ||--o{ SERVICE_CATEGORIES : "organiza"
    SERVICE_CATEGORIES ||--o{ SERVICES : "agrupa"
    COMPANY_USER ||--o| TECHNICIANS : "perfil operacional"
    TECHNICIANS ||--o{ TECHNICIAN_SPECIALTIES : "declara"
    CUSTOMERS ||--o{ WORK_ORDERS : "solicita"
    SERVICES ||--o{ WORK_ORDERS : "tipo"
    TECHNICIANS ||--o{ WORK_ORDERS : "atribuida a"
    WORK_ORDERS ||--o{ WORK_ORDER_ASSIGNMENTS : "historico de atribuicao"
    WORK_ORDERS ||--o{ WORK_ORDER_STATUS_HISTORY : "transicoes"
    WORK_ORDERS ||--o{ WORK_ORDER_COMMENTS : "comentarios"
    WORK_ORDERS ||--o{ WORK_ORDER_ATTACHMENTS : "anexos"
    WORK_ORDERS ||--o{ WORK_ORDER_MATERIALS : "materiais"
    COMPANIES ||--o{ AUDIT_LOGS : "audita"
    COMPANIES ||--o{ NOTIFICATIONS : "envia"
    COMPANIES ||--o{ IDEMPOTENCY_KEYS : "protege"
    COMPANIES ||--o{ COMPANY_COUNTERS : "numera"
    COMPANIES ||--o| COMPANY_SETTINGS: "futuro parametros"
    TECHNICIANS ||--o{ TEAM_MEMBERS: "futuro"
    TEAMS ||--o{ TEAM_MEMBERS: "futuro"
    TECHNICIANS ||--o{ AVAILABILITY_BLOCKS: "futuro"
    WORK_ORDERS ||--o{ QUOTES: "futuro orcamentos"
    QUOTES ||--o{ QUOTE_ITEMS: "futuro"
    QUOTES ||--o{ QUOTE_APPROVALS: "futuro"
    QUOTES ||--o{ PAYMENTS: "futuro registro manual"
    COMPANIES ||--o{ WEBHOOK_ENDPOINTS: "futuro"
    WEBHOOK_ENDPOINTS ||--o{ WEBHOOK_DELIVERIES: "futuro"
    PLANS ||--o{ SUBSCRIPTIONS: "futuro"
    COMPANIES ||--o{ SUBSCRIPTIONS: "futuro"
    SUBSCRIPTIONS ||--o{ SUBSCRIPTION_EVENTS: "futuro"
```

**Legenda.** MVP: `companies`, `users`, `company_user`, `permissions`, `roles`, `role_permissions`, `company_counters`, `audit_logs`, `audit_log_client_data`, `user_remember_tokens` (global, 7.26), `invitations`, `idempotency_keys`, `notifications`, `notification_attempts`, `customers`, `customer_contacts`, `customer_addresses`, `customer_assets`, `service_categories`, `services`, `technicians`, `technician_specialties`, `work_orders`, `work_order_assignments`, `work_order_status_history`, `work_order_comments`, `work_order_attachments`, `work_order_materials` e as tabelas de infraestrutura do Laravel (`password_reset_tokens`, `failed_jobs`; `sessions` **não existe**: o driver de sessão é o Valkey, ver 5.5). Evolução futura: `company_settings`, `teams`, `team_members`, `working_hours`, `availability_blocks`, `quotes`, `quote_items`, `quote_approvals`, `payments`, `notification_preferences`, `customer_attachments`, `report_exports`, `plans`, `subscriptions`, `subscription_events`, `webhook_endpoints`, `webhook_deliveries`. Retenção e anonimização futuras não exigem tabela nova (seção 9.5).

### 3.2 Identity e Tenancy

```mermaid
erDiagram
    COMPANIES {
        uuid id PK
        varchar name
        varchar locale
        char currency_code
        varchar timezone
        timestamptz currency_locked_at
        boolean is_demo
    }
    USERS {
        uuid id PK
        varchar email UK
        varchar name
        varchar password
        timestamptz email_verified_at
    }
    COMPANY_USER {
        uuid company_id PK
        uuid user_id PK
        varchar role_key FK
        uuid customer_id FK
        varchar status
    }
    USER_REMEMBER_TOKENS {
        uuid id PK
        uuid user_id FK
        char token_hash
        timestamptz issued_at
        timestamptz expires_at
        timestamptz last_used_at
    }
    ROLES {
        uuid id PK
        uuid company_id FK
        varchar key UK
        boolean is_system
    }
    PERMISSIONS {
        varchar code PK
        varchar phase
        varchar module
    }
    ROLE_PERMISSIONS {
        uuid company_id PK
        uuid role_id PK
        varchar permission_code PK
        varchar scope
    }
    INVITATIONS {
        uuid id PK
        uuid company_id FK
        varchar email
        varchar role_key FK
        char token_hash UK
        timestamptz expires_at
        timestamptz accepted_at
    }
    COMPANY_COUNTERS {
        uuid company_id PK
        varchar name PK
        bigint last_value
    }
    IDEMPOTENCY_KEYS {
        uuid id PK
        uuid company_id FK
        uuid user_id FK
        varchar route
        varchar key
        char request_hash
        smallint response_status
        jsonb response_body
        timestamptz expires_at
    }
    COMPANIES ||--o{ COMPANY_USER : "possui vinculos"
    USERS ||--o{ COMPANY_USER : "tem vinculos"
    USERS ||--o{ USER_REMEMBER_TOKENS : "aparelhos lembrados"
    COMPANIES ||--o{ ROLES : "papeis semeados"
    ROLES ||--o{ ROLE_PERMISSIONS : "concede"
    PERMISSIONS ||--o{ ROLE_PERMISSIONS : "referencia"
    ROLES ||--o{ COMPANY_USER : "papel do vinculo"
    COMPANIES ||--o{ INVITATIONS : "emite"
    COMPANIES ||--o{ COMPANY_COUNTERS : "contadores"
    COMPANY_USER ||--o{ IDEMPOTENCY_KEYS : "chaves do usuario"
```

### 3.3 Customers e Catalog

```mermaid
erDiagram
    CUSTOMERS {
        uuid id PK
        uuid company_id FK
        varchar type
        varchar name
        varchar trade_name
        text document_encrypted
        char document_hash UK
        varchar email
        varchar phone
        text internal_notes
        timestamptz deleted_at
    }
    CUSTOMER_CONTACTS {
        uuid id PK
        uuid company_id FK
        uuid customer_id FK
        varchar name
        varchar email
        varchar phone
        boolean is_primary
        timestamptz deleted_at
    }
    CUSTOMER_ADDRESSES {
        uuid id PK
        uuid company_id FK
        uuid customer_id FK
        varchar label
        varchar street
        varchar city
        char state
        char postal_code
        boolean is_primary
        timestamptz deleted_at
    }
    CUSTOMER_ASSETS {
        uuid id PK
        uuid company_id FK
        uuid customer_id FK
        varchar asset_type
        varchar serial_number
        uuid installation_address_id FK
        timestamptz deleted_at
    }
    SERVICE_CATEGORIES {
        uuid id PK
        uuid company_id FK
        varchar name
        boolean is_active
        timestamptz deleted_at
    }
    SERVICES {
        uuid id PK
        uuid company_id FK
        uuid category_id FK
        varchar name
        smallint estimated_duration_minutes
        numeric reference_price
        boolean is_active
        timestamptz deleted_at
    }
    CUSTOMERS ||--o{ CUSTOMER_CONTACTS : "contatos"
    CUSTOMERS ||--o{ CUSTOMER_ADDRESSES : "enderecos"
    CUSTOMERS ||--o{ CUSTOMER_ASSETS : "equipamentos"
    CUSTOMER_ADDRESSES |o--o{ CUSTOMER_ASSETS : "instalado em"
    SERVICE_CATEGORIES ||--o{ SERVICES : "servicos"
```

### 3.4 Workforce

```mermaid
erDiagram
    COMPANY_USER {
        uuid company_id PK
        uuid user_id PK
        varchar role_key
        varchar status
    }
    TECHNICIANS {
        uuid id PK
        uuid company_id FK
        uuid user_id FK
        varchar phone
        boolean is_active
        timestamptz deleted_at
    }
    TECHNICIAN_SPECIALTIES {
        uuid id PK
        uuid company_id FK
        uuid technician_id FK
        varchar name
    }
    TEAMS {
        uuid id PK
        uuid company_id FK
        varchar name
    }
    TEAM_MEMBERS {
        uuid company_id PK
        uuid team_id PK
        uuid technician_id PK
    }
    WORKING_HOURS {
        uuid id PK
        uuid company_id FK
        uuid technician_id FK
        smallint weekday
        time start_time
        time end_time
    }
    AVAILABILITY_BLOCKS {
        uuid id PK
        uuid company_id FK
        uuid technician_id FK
        varchar block_type
        timestamptz starts_at
        timestamptz ends_at
    }
    COMPANY_USER ||--o| TECHNICIANS : "perfil operacional"
    TECHNICIANS ||--o{ TECHNICIAN_SPECIALTIES : "especialidades"
    TEAMS ||--o{ TEAM_MEMBERS: "futuro membros"
    TECHNICIANS ||--o{ TEAM_MEMBERS: "futuro equipes"
    TECHNICIANS ||--o{ WORKING_HOURS: "futuro horario"
    TECHNICIANS ||--o{ AVAILABILITY_BLOCKS: "futuro bloqueios"
```

### 3.5 WorkOrders

```mermaid
erDiagram
    WORK_ORDERS {
        uuid id PK
        uuid company_id FK
        bigint number_seq UK
        smallint number_year
        varchar number
        uuid customer_id FK
        uuid address_id FK
        uuid contact_id FK
        uuid asset_id FK
        uuid service_id FK
        uuid technician_id FK
        varchar status
        varchar priority
        text description
        timestamptz due_at
        timestamptz scheduled_at
        smallint estimated_duration_minutes
        text result_summary
        varchar outcome
    }
    WORK_ORDER_ASSIGNMENTS {
        uuid id PK
        uuid company_id FK
        uuid work_order_id FK
        uuid technician_id FK
        timestamptz assigned_at
        timestamptz unassigned_at
    }
    WORK_ORDER_STATUS_HISTORY {
        uuid id PK
        uuid company_id FK
        uuid work_order_id FK
        varchar from_status
        varchar to_status
        varchar transition_code
        uuid actor_user_id FK
        timestamptz occurred_at
        text reason
    }
    WORK_ORDER_COMMENTS {
        uuid id PK
        uuid company_id FK
        uuid work_order_id FK
        uuid author_user_id FK
        text body
        varchar visibility
    }
    WORK_ORDER_ATTACHMENTS {
        uuid id PK
        uuid company_id FK
        uuid work_order_id FK
        varchar storage_key UK
        varchar status
        varchar visibility
        timestamptz deleted_at
    }
    WORK_ORDER_MATERIALS {
        uuid id PK
        uuid company_id FK
        uuid work_order_id FK
        varchar description
        numeric quantity
        numeric unit_cost
        numeric line_cost
        timestamptz deleted_at
    }
    AUDIT_LOGS {
        uuid id PK
        uuid company_id FK
        varchar entity_type
        uuid entity_id
        varchar event_type
        uuid actor_user_id
        timestamptz occurred_at
        jsonb changes
        jsonb restricted_changes
    }
    AUDIT_LOG_CLIENT_DATA {
        uuid audit_log_id PK
        uuid company_id FK
        inet ip
        text user_agent
    }
    NOTIFICATIONS {
        uuid id PK
        uuid company_id FK
        varchar type
        varchar status
        char dedup_key UK
        varchar subject_type
        uuid subject_id
    }
    NOTIFICATION_ATTEMPTS {
        uuid id PK
        uuid company_id FK
        uuid notification_id FK
        timestamptz attempted_at
        varchar outcome
    }
    WORK_ORDERS ||--o{ WORK_ORDER_ASSIGNMENTS : "historico de atribuicao"
    WORK_ORDERS ||--o{ WORK_ORDER_STATUS_HISTORY : "historico de status"
    WORK_ORDERS ||--o{ WORK_ORDER_COMMENTS : "comentarios"
    WORK_ORDERS ||--o{ WORK_ORDER_ATTACHMENTS : "anexos"
    WORK_ORDERS ||--o{ WORK_ORDER_MATERIALS : "materiais"
    AUDIT_LOGS ||--o| AUDIT_LOG_CLIENT_DATA : "IP e user agent"
    NOTIFICATIONS ||--o{ NOTIFICATION_ATTEMPTS : "tentativas"
```

### 3.6 Versões futuras (estrutura prevista)

```mermaid
erDiagram
    WORK_ORDERS ||--o{ QUOTES : "orcamentos"
    QUOTES ||--o{ QUOTE_ITEMS : "itens"
    QUOTES ||--o{ QUOTE_APPROVALS : "decisoes por versao"
    QUOTES ||--o{ PAYMENTS : "pagamentos manuais"
    COMPANIES ||--|| COMPANY_SETTINGS : "parametros operacionais"
    COMPANIES ||--o{ TEAMS : "equipes"
    TEAMS ||--o{ TEAM_MEMBERS : "membros"
    TECHNICIANS ||--o{ AVAILABILITY_BLOCKS : "bloqueios"
    COMPANIES ||--o{ WEBHOOK_ENDPOINTS : "endpoints"
    WEBHOOK_ENDPOINTS ||--o{ WEBHOOK_DELIVERIES : "entregas"
    PLANS ||--o{ SUBSCRIPTIONS : "planos"
    COMPANIES ||--o{ SUBSCRIPTIONS : "assinatura"
    SUBSCRIPTIONS ||--o{ SUBSCRIPTION_EVENTS : "eventos do provedor"
```

## 4. Inventário e tabelas globais

### 4.1 Tabelas do MVP

Os volumes de referência (conjunto DEMO-M, empresa principal) são premissas de projeto, não medições.

| Tabela | Domínio | Tenant | Soft delete | Append-only | Volume DEMO-M |
|---|---|---|---|---|---|
| `companies` | Tenancy | raiz (o `id` é o tenant) | não | não | 2 |
| `users` | Identity | **global** | não | não | 20 (na empresa principal) |
| `user_remember_tokens` | Identity | **global** (sem RLS, ver 4.2) | não (hard delete: logout, troca de senha, poda) | não | no máximo 10 por usuário |
| `company_user` | Identity | sim | desativação (`status`) | não | 20 |
| `permissions` | Identity | **global** | não | não | 48 (catálogo da matriz BR §3.2, `config/rbac.php`) |
| `roles` | Identity | sim | não | não | 5 por empresa |
| `role_permissions` | Identity | sim | não | não | cerca de 120 por empresa no MVP |
| `company_counters` | Tenancy | sim | não | não | 1 a 2 por empresa |
| `audit_logs` | Auditoria | sim | não | **sim** | cresce com o uso (ver 6.7) |
| `audit_log_client_data` | Auditoria | sim | não | **sim** (exceto purge de 90 dias) | pequeno |
| `invitations` | Identity | sim | hard delete (BR-USR-05) | não | dezenas |
| `idempotency_keys` | Plataforma | sim | hard delete após 24 h | não | transitório |
| `notifications` | Notificações | sim | retenção 180 dias | não | dezenas (só convites no MVP) |
| `notification_attempts` | Notificações | sim | com a notificação | **sim** | pequeno |
| `customers` | Customers | sim | sim | não | 5.000 |
| `customer_contacts` | Customers | sim | sim | não | cerca de 5.000 |
| `customer_addresses` | Customers | sim | sim | não | 8.000 |
| `customer_assets` | Customers | sim | sim | não | milhares |
| `service_categories` | Catalog | sim | sim | não | poucas |
| `services` | Catalog | sim | sim | não | 30 |
| `technicians` | Workforce | sim | sim | não | 50 |
| `technician_specialties` | Workforce | sim | não | não | cerca de 100 |
| `work_orders` | WorkOrders | sim | **não** (cancela-se) | não | 20.000 |
| `work_order_assignments` | WorkOrders | sim | não | quase (só fecha a atribuição) | cerca de 25.000 |
| `work_order_status_history` | WorkOrders | sim | não | **sim** | 100.000 (inclui eventos) |
| `work_order_comments` | WorkOrders | sim | versão futura (BR-WO-41) | **sim** | 40.000 |
| `work_order_attachments` | WorkOrders | sim | sim | não | 10.000 |
| `work_order_materials` | WorkOrders | sim | sim | não | milhares |

Infraestrutura do Laravel, todas **globais**: `password_reset_tokens`, `failed_jobs` (7.25). Cache, fila e sessão usam o Valkey, sem tabela: `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches` e `personal_access_tokens` **não existem** (o teste `Arch/SchemaTest` garante a ausência).

**Tabelas de domínio que o MVP não cria** (evolução futura; BR-SVC-06; um teste de arquitetura garante a ausência): `service_materials`, `work_order_checklist_items`, `teams`, `team_members`, `technician_availability`/`working_hours`, `availability_blocks`, `schedule_blocks`, `appointments`, `quotes`, `quote_items`, `quote_approvals`, `payments`, `webhook_endpoints`, `webhook_deliveries`, `plans`, `subscriptions`, `subscription_events`, `customer_attachments`. No MVP, `technician_specialties` (BR-TEC-02, lista simples) cumpre o papel de um `technician_skills`.

### 4.2 Tabelas globais (exceções a BR-TEN-01)

BR-TEN-01 exige que a lista de exceções esteja no ERD. É esta, fechada; o teste de arquitetura de schema (`Arch/SchemaTest`, ARQ-01) falha se surgir tabela sem `company_id NOT NULL` fora dela. **Alcance do teste:** ele compara as tabelas do schema `public` sem `company_id` com uma lista fechada escrita no próprio teste (`users`, `permissions`, `password_reset_tokens`, `user_remember_tokens`, `failed_jobs`, `companies` e `migrations`), e o teste "global tables stay without RLS" só confere `users`, `permissions`, `password_reset_tokens` e `failed_jobs`; **nenhum teste lê este documento**. Quem acrescentar uma tabela global atualiza este quadro e a lista do teste juntos.

| Tabela | Por que é global | Como o acesso é limitado |
|---|---|---|
| `users` | Identidade única entre empresas (BR-TEN-10) | Só se lê usuário por login, aceite de convite, ou por junção a partir de `company_user` da empresa ativa (nome e e-mail de colegas). Nenhuma listagem de `users` sem a junção (ver `multi-tenancy.md` §3.4) |
| `user_remember_tokens` | Um token por aparelho da **conta**, lido no reingresso, **antes** de existir tenant, então uma política por `company_id` ou por `app.user_id` não teria de onde tirar o valor | Só a classe `RememberTokens` toca a tabela, sempre pela chave primária (UUID v7) mais a comparação em tempo constante do SHA-256 do segredo; o segredo (32 bytes) nunca é gravado, só o hash; não existe listagem; `CHECK` no banco limita a vida a 30 dias da emissão. É o caso limite aceito do reingresso sem tenant, protegido por desenho e por teste |
| `permissions` | Catálogo do sistema, igual para todas as empresas (BR-TEN-01 cita-o como exemplo) | Somente leitura para a aplicação |
| `sessions` (opcional) | Só se o driver for `database`; **não existe** (sessão no Valkey) | n/a |
| `password_reset_tokens` | Reset é da conta, antes de haver empresa ativa (BR-SEC-12: 1 h) | Acesso pelo broker de senha do framework; o token é criado dentro do worker (`SendPasswordResetMail`), então não passa por payload nem por log |
| `failed_jobs` | Tabela operacional do Laravel (payload contém `company_id`) | Uso interno de operação; **não** é fonte da tela de falhas do cliente (esta lê `notifications`). O payload dos jobs com token é cifrado e a exceção registrada não carrega segredo (`ShouldBeEncrypted` e `RedactsJobFailures`) |
| `plans` (evolução futura) | Catálogo comercial da plataforma | Somente leitura para tenants |
| `companies` | É a própria raiz do tenant: a política é `id = tenant atual` | RLS e escopo pela chave `id` |

Casos limite documentados: o **aceite de convite** busca `invitations` por `token_hash` antes de haver tenant (rota pública); o **webhook de provedor** (evolução futura) busca a assinatura por id externo. Ambos usam um caminho explícito e auditado "sem tenant", descrito em `multi-tenancy.md` §4.4 (no aceite de convite: função `SECURITY DEFINER` **dona de `sf_maintenance`**; com dona `sf_owner` ela devolveria zero linhas sob `FORCE`). O **reingresso por "lembrar-me"** é o terceiro caso limite: lê `user_remember_tokens` e `users` antes de haver tenant.

## 5. Mecanismos que o modelo suporta

### 5.1 Numeração `OS-AAAA-NNNNNN` por empresa (BR-WO-03)

**Estrutura.** `company_counters (company_id, name, last_value)`, PK `(company_id, name)`. A ordem guarda `number_seq bigint` (contador), `number_year smallint` (ano de criação **no fuso da empresa**, calculado pela aplicação) e `number varchar(32)` **coluna gerada** `'OS-' || number_year || '-' || CASE WHEN number_seq > 999999 THEN number_seq::text ELSE lpad(number_seq::text, 6, '0') END` (o `lpad` sozinho trunca acima de 6 dígitos). `UNIQUE (company_id, number_seq)` e `UNIQUE (company_id, number)`.

**Incremento (um único comando atômico):**

```sql
INSERT INTO company_counters (company_id, name, last_value)
VALUES (:company_id, 'work_order', 1)
ON CONFLICT (company_id, name)
DO UPDATE SET last_value = company_counters.last_value + 1, updated_at = now()
RETURNING last_value;
```

O `ON CONFLICT DO UPDATE` trava a linha do contador até o fim da transação (equivale ao `SELECT ... FOR UPDATE` de BR-WO-03, mas sem passo extra). Consequências:

- **Sem lacunas por rollback:** se a criação falhar depois do incremento, o incremento é desfeito junto (diferente de `SEQUENCE`, que queima números). Isso sustenta "números consecutivos" em NFR-REL-03 e AC-WO-01.
- **Serialização por empresa:** duas criações simultâneas da mesma empresa esperam uma pela outra; empresas diferentes não interferem. Para minimizar o tempo de trava, o incremento é o **último passo antes do `INSERT` da ordem** dentro da transação (depois de validar referências e inserir a chave de idempotência).
- A linha do contador é semeada no cadastro da empresa (`last_value = 0`, BR-TEN-11); o `ON CONFLICT` cobre a ausência.
- O ano não reinicia o contador. **O `lpad` do PostgreSQL trunca** (`lpad('1234567', 6, '0')` = `123456`), então a expressão usa `CASE WHEN number_seq > 999999 THEN number_seq::text ELSE lpad(number_seq::text, 6, '0') END`: acima de 999999 o sufixo ganha dígitos, sem colisão (BR-WO-03, regex `\d{6,}`). Teste obrigatório com `number_seq` 100000, 999999, 1000000 e 1000001 no mesmo ano (sem violar `UNIQUE (company_id, number)`). **Ordenar por `number_seq`**, nunca pela string (a ordem lexicográfica erra quando os dígitos passam de 6).
- Mudar o fuso da empresa não renumera (o ano ficou gravado).
- Imutável: trigger de `forbid_column_update()` sobre `number_seq` e `number_year`; a coluna gerada não é atualizável.
- Alternativas rejeitadas: `SEQUENCE` por empresa (DDL por tenant, lacunas por rollback), `MAX(number_seq)+1` (condição de corrida), *advisory lock* (equivalente, menos visível no schema).
- A versão futura reutiliza o mecanismo com `name = 'quote'` (`ORC-AAAA-NNNNNN`, BR-QUO-01).

### 5.2 Idempotência (BR-WO-04)

Tabela `idempotency_keys` (dicionário em 7.9). Fluxo de `POST /work-orders`:

1. A aplicação calcula `request_hash` = SHA-256 do corpo canônico validado (campos ordenados, sem o próprio cabeçalho).
2. Dentro da **mesma transação** da criação (depois do `BEGIN` e da validação de formato, antes do contador), `DELETE` condicional de uma linha da mesma chave **já vencida** (`expires_at <= now()`, ainda não apagada pelo job) e `INSERT ... ON CONFLICT DO NOTHING` da chave `(company_id, user_id, route, key)` com `resource_type`/`resource_id` ainda nulos. A chave é confirmada **junto** com a ordem; nunca antes.
3. Se o `INSERT` não inserir linha (conflito com a restrição única; a segunda requisição concorrente espera a primeira confirmar ou desfazer, em READ COMMITTED): **segundo comando** lê a linha existente (um `INSERT` simples com violação abortaria a transação). `request_hash` igual → devolve a **resposta original gravada** (status e corpo do primeiro sucesso, de `response_status` e `response_body`) com o cabeçalho `Idempotency-Replayed: true` (`api/conventions.md` §10); `request_hash` diferente → `422 idempotency_key_reuse`. Como o escopo inclui o `user_id`, quem repete é quem criou, então o corpo gravado já respeita a visibilidade dele.
4. Ao criar a ordem, a aplicação preenche `resource_*`, `response_status` e `response_body` na mesma transação. Rollback remove a chave: não há estado "em processamento" persistido e o cliente pode repetir (BR-WO-04 não define o caso concorrente).
5. Expiração: `expires_at = created_at + 24 h`; um job horário apaga as vencidas. Enquanto o job não rodou, a linha vencida ainda ocupa o `UNIQUE`: por isso o passo 2 a remove antes do `INSERT` (**chave vencida é tratada como inexistente ao ler e é substituída**).

Isolamento: o escopo `(company_id, user_id, route)` garante que a mesma chave em outro usuário ou empresa seja uma chave distinta (teste de isolamento de BR-WO-04). A tabela é genérica: além de `POST /work-orders` (obrigatória), aceita a chave opcional no pedido de URL de upload e em `POST /customers` e, numa versão futura, outras criações. O corpo gravado vive só 24 h e nunca contém CPF/CNPJ em claro (a resposta de cliente traz só `document_masked`).

### 5.3 Anexos e estados (BR-WO-42, BR-SEC-03)

Estados persistidos em `work_order_attachments.status`: `pending`, `available`, `rejected`; remoção é `deleted_at` (BR-WO-43). Os rótulos da UI (SCR-10/13) mapeiam assim:

| Rótulo da UI | `status` | `confirmed_at` | `deleted_at` | Baixável |
|---|---|---|---|---|
| Enviando | `pending` | nulo | nulo | não |
| Verificando | `pending` | preenchido | nulo | não |
| Disponível | `available` | preenchido | nulo | sim, pelo endpoint da API |
| Recusado (com motivo) | `rejected` | preenchido | nulo | não |
| Removido | qualquer | qualquer | preenchido | não |

Fluxo e responsabilidade de cada passo:

1. **Pedir URL:** API valida tipo (JPEG, PNG, WebP, PDF), tamanho declarado (1 a 10.485.760 bytes), limite de 30 anexos não removidos por ordem e permissão; gera `id` (UUID v7) e `storage_key = companies/{company_id}/work-orders/{work_order_id}/attachments/{attachment_id}` (só UUIDs, o último é o próprio `id` do anexo, formato de `async-cache-files.md` §4.1; o nome original **nunca** entra na chave, BR-SEC-03); insere a linha `pending`; devolve URL de PUT pré-assinado de 10 min restrita à chave exata; o `aws-sdk-php` padrão não assina `Content-Type` nem `Content-Length`, mas o **assinador próprio** (`PutSigner`) assina os dois e o motor local recusa divergência com `403`, então tipo e tamanho declarados valem no PUT; o job de verificação continua sendo a barreira independente.
2. **Enviar** direto ao storage (fora da API).
3. **Confirmar:** grava `confirmed_at`, enfileira a verificação.
4. **Job de verificação:** lê o tamanho real e a assinatura binária (*magic bytes*) e confere o tipo permitido (a barreira real de tamanho e tipo; o objeto reprovado é apagado); marca `available` com `verified_size_bytes` ou `rejected` com `rejection_reason` (`invalid_type`, `size_mismatch`, `too_large`, `signature_mismatch`). Idempotente (BR-SEC-08): reexecutar não altera o estado final.
5. **Limpeza:** job apaga linha e objeto de anexos `pending` sem `confirmed_at` há mais de 24 h (BR-WO-42).
6. **Limite de 30 por ordem:** não é expresso em `CHECK`. A API trava a linha da ordem (`SELECT ... FOR UPDATE`) ao emitir a URL, contando os anexos não removidos, para impedir que duas requisições simultâneas passem de 30. A confirmação não precisa recontar.
7. O objeto de um anexo removido (`deleted_at`) é apagado do storage na própria remoção; se a chamada falhar, a limpeza horária (`attachments:cleanup`, `async-cache-files.md` §2) tenta de novo. Anexos `rejected` têm o objeto apagado pelo job de verificação e a linha mantida.

O caminho de leitura nunca expõe `storage_key` ao cliente: a API checa tenant, visibilidade e estado a cada pedido e entrega o arquivo com `X-Accel-Redirect` (BR-TEN-08, US-SEC-04). O mecanismo de upload é **PUT pré-assinado** (ADR-0006) e a entrega é feita pelo endpoint da API com `X-Accel-Redirect` (`async-cache-files.md` §4); o tamanho real é gravado na verificação.

### 5.4 Convites e vínculos N:N (BR-USR-02, BR-USR-11)

- O convite vive em `invitations` e **não** cria `company_user` até o aceite. Estado derivado: `pendente` (`accepted_at IS NULL` e `expires_at > now()`), `aceito`, `expirado`. "Falha no envio" vem da `notifications` mais recente do convite (`subject_type='invitation'`), não de coluna própria.
- O token tem 256 bits de entropia, é entregue só por e-mail, e o banco guarda `token_hash` = SHA-256 em hexadecimal (`char(64)`, único). Hash simples basta porque o token já é aleatório de alta entropia (não é senha).
- **Reenviar rotaciona** `token_hash` e `expires_at` na **mesma linha** (invalida o token anterior, BR-USR-02). Convidar de novo um e-mail que já tem convite pendente executa o mesmo caminho de reenvio e devolve a mesma resposta neutra (BR-USR-11); o índice único parcial `(company_id, email) WHERE accepted_at IS NULL` (`email` já é gravado em minúsculas por `CHECK`, então equivale a `lower(email)`) garante no máximo um convite pendente por e-mail e empresa.
- **Resposta neutra:** a existência de `users.email` em outra empresa nunca é consultada na criação do convite. Convidar membro **ativo da própria empresa** consulta `company_user` ligado a `users` dentro do tenant (409, dado da própria empresa).
- **Aceite:** usa busca por `token_hash` sem tenant (caminho público), então fixa o tenant com `invitations.company_id`. Conta nova: cria `users` (e `email_verified_at`, pois o convite prova a posse do e-mail) e `company_user`. Conta existente: exige login com a senha atual e cria `company_user`, ou **reativa** o vínculo `inactive` da mesma empresa se existir (caso do ex-membro). Restrição de uma empresa para papéis internos na v1 é regra de aceite na aplicação, **não** do schema: a PK `(company_id, user_id)` já suporta várias empresas. Uma alternativa defensiva, índice único parcial `(user_id) WHERE status='active' AND role_key <> 'customer'`, foi **rejeitada** porque exigiria uma migração para remover quando houver seletor de empresa.
- **Empresa ativa:** a sessão guarda `active_company_id`; **toda requisição** revalida o vínculo (`SELECT 1 FROM company_user WHERE company_id = ? AND user_id = ? AND status = 'active'`, acerto de PK; implementado no middleware `tenant`, `ApplyTenantContext`). Sem vínculo ativo, 401 `session_revoked` (BR-TEN-10). Com vários vínculos ativos o login e o reingresso abrem o **mais recente por `joined_at`**: um "último acesso" exigiria um valor guardado que a v1 não tem. Isso torna a desativação de usuário imediata sem precisar localizar sessões. Na troca futura de empresa (seletor), a sessão apenas muda `active_company_id` depois de revalidar o vínculo.

### 5.5 Sessões (armazenamento; fluxo em `auth-authz.md`)

`auth-authz.md` §6 adota o driver de sessão **Redis** (implementação Valkey; banco lógico próprio). Este modelo é compatível e **não cria a tabela `sessions`**, porque nada no domínio precisa localizar sessões por usuário ou por empresa:

- **Desativar o vínculo** (BR-USR-06) vale na próxima requisição, pois o vínculo `company_user` é revalidado por chave primária a cada requisição (5.4), sem varrer sessões.
- **Trocar a senha encerra as demais sessões** (BR-USR-07) por uma **impressão da senha** guardada na sessão (HMAC-SHA256 do hash atual com a `APP_KEY`, chave `password_fingerprint`): a troca ou a redefinição muda o hash, e as outras sessões deixam de coincidir (`session_revoked`); a sessão em uso recebe a impressão nova. Não se usa o middleware de "sessão autenticada pelo hash da senha" do framework. `users.password_changed_at` é gravado na troca e na redefinição.
- A empresa ativa (`active_company_id`) e o início da autenticação (`auth_started_at`, limite absoluto) ficam no payload da sessão, junto de `absolute_expires_at`, `remember`, `remember_token_id` e `password_fingerprint`. O limite absoluto é um instante gravado: 12 h do login, ou a vida do token de aparelho (30 dias da **emissão**) com "lembrar-me".
- **"Lembrar-me":** uma linha por aparelho em `user_remember_tokens` (7.26), não o `users.remember_token` do Laravel (um valor por usuário: um logout derrubaria todos os aparelhos).

Se um dia se optar pelo driver `database` (sessão sobrevive a reinício do Redis; custo: uma leitura indexada por requisição e limpeza periódica), usa-se a tabela padrão do Laravel (`id`, `user_id`, `ip_address`, `user_agent`, `payload`, `last_activity`), global, sem `company_id`. Consequência com Redis: perder o Redis desloga todos (sem perda de dados) e não há tela "sessões ativas" (fora de escopo).

### 5.6 Atribuição atual denormalizada

`work_orders.technician_id` é a **atribuição atual**, espelho da linha aberta de `work_order_assignments` (`unassigned_at IS NULL`). Ele é mantido porque a visibilidade do Technician (BR-PER-04), a lista filtrada por técnico (SCR-08), "Minhas ordens" (SCR-12) e o painel (BR-DASH-01..04) consultam isso em quase toda requisição; a alternativa (junção com a linha aberta) é mais cara e repete a regra em cada consulta. Custo: duas fontes que precisam concordar. Mitigação: (a) toda mudança de atribuição passa por **uma** Action que escreve as duas dentro da transação, com a ordem travada; (b) índice único parcial garante uma única atribuição aberta por ordem; (c) teste de propriedade compara `work_orders.technician_id` com a linha aberta; (d) uma *constraint trigger* deferida pode, numa versão futura, fazer a mesma verificação no banco. O histórico (`work_order_assignments`) continua sendo a fonte para BR-TEC-04.

### 5.7 Transição de status e concorrência (BR-WO-32, NFR-REL-04)

Cada transição é uma transação: (1) `SELECT ... FROM work_orders WHERE company_id = ? AND id = ? FOR UPDATE`; (2) compara `status` com `expected_status` (BR-WO-32), senão 409; (3) valida pré-condições; (4) atualiza a ordem; (5) insere **exatamente uma** linha em `work_order_status_history`; (6) insere eventos acompanhantes em `audit_logs`; (7) confirma. Duas transições simultâneas serializam na trava de linha; a segunda lê o status novo, difere de `expected_status` e recebe 409, com um único evento (AC de BR-WO-32). Edições de campo no MVP seguem "última gravação vence" com `field_updated` antes/depois; `lock_version` entra numa versão futura.

## 6. Histórico, auditoria e imutabilidade

### 6.1 Dois repositórios (BR-AUD-01)

| Repositório | O que guarda | Granularidade | Quem consulta |
|---|---|---|---|
| `work_order_status_history` | **Uma linha por transição de status** da ordem (as 18 do MVP) | Fixa, tipada | Linha do tempo da ordem; cálculo de tempo de execução (BR-DASH-05) |
| `work_order_assignments` | Intervalos de atribuição (quem, desde quando, até quando, por que terminou) | Fixa, tipada | Histórico do técnico (BR-TEC-04), visibilidade |
| `audit_logs` | Todo o resto: eventos de ordem que não mudam o status (reatribuir, reagendar, editar campos, resultado, comentário, anexo, material, reabertura), eventos de cliente, usuários, convites, configurações | Genérica (`event_type`, `changes jsonb`) | Linha do tempo (junto com a anterior); audit log geral da empresa (US-WO-34) |

**Linha do tempo da ordem** (SCR-10, US-WO-33) = união ordenada de `work_order_status_history` e `audit_logs` (`entity_type='work_order' AND entity_id = :id`) por `occurred_at`. Eventos da mesma transação compartilham o **mesmo `occurred_at`** (a aplicação captura o instante uma vez); o desempate é: linha de `work_order_status_history` primeiro, depois eventos de `audit_logs` por `id` (UUID v7 gerados em sequência na mesma requisição). Paginação por cursor `(occurred_at, id)`. Se a união se mostrar cara na medição (NFR-PERF-02), a alternativa é uma tabela única `work_order_events`; hoje se segue BR-AUD-01 (duas tabelas).

### 6.2 Transições (18 no MVP) como restrição do banco

`work_order_status_history` carrega `transition_code` e um `CHECK` com os 18 pares permitidos (matriz BR §7.6.2), de modo que um par proibido jamais é gravado, mesmo que a camada de aplicação tenha bug. A versão futura acrescenta T19 por migração.

| Código | De → Para | Código | De → Para |
|---|---|---|---|
| T01 | `open` → `assigned` | T10 | `scheduled` → `cancelled` |
| T02 | `open` → `cancelled` | T11 | `in_progress` → `waiting` |
| T03 | `assigned` → `scheduled` | T12 | `in_progress` → `completed` |
| T04 | `assigned` → `open` | T13 | `in_progress` → `cancelled` |
| T05 | `assigned` → `in_progress` | T14 | `waiting` → `in_progress` |
| T06 | `assigned` → `cancelled` | T15 | `waiting` → `scheduled` |
| T07 | `scheduled` → `in_progress` | T16 | `waiting` → `cancelled` |
| T08 | `scheduled` → `assigned` | T17 | `completed` → `closed` |
| T09 | `scheduled` → `open` | T18 | `completed` → `in_progress` |

Ações que **não** mudam status (E01 reatribuir, E02 reagendar, E03 editar, E04 resultado) não geram linha em `work_order_status_history`; geram evento em `audit_logs`. A criação da ordem (`open`) também não tem transição: o evento `work_order.created` fica em `audit_logs` e o início do ciclo de vida é `work_orders.created_at`.

### 6.3 Catálogo de eventos de `audit_logs` (MVP)

`event_type` no formato `<entity_type>.<evento>`. Colunas comuns em 7.20. Além dos eventos de ordem, o catálogo cobre usuário, convite, técnico, serviço, empresa e cliente, exigidos por NFR-OBS-07, US-TEN-04 e US-TEC-02.

| `entity_type` | `event_type` | Origem | Observações |
|---|---|---|---|
| `work_order` | `created`, `assigned`, `reassigned`, `unassigned`, `scheduled`, `rescheduled`, `unscheduled`, `field_updated`, `priority_changed`, `due_at_changed`, `result_updated`, `reopened` | BR-AUD-02, BR-WO-10/16 | `changes` guarda antes/depois dos campos |
| `work_order` | `comment_added`, `attachment_added`, `attachment_removed`, `material_added`, `material_updated`, `material_removed` | BR-AUD-02 | Custos de material vão em `restricted_changes` |
| `customer` | `archived` | BR-AUD-02 | Documento nunca em `changes`; o evento `document_revealed` é evolução futura (BR-CUS-09) |
| `customer` | `created`, `updated` | BR-CUS-08 (alterações de endereço no audit), US-CUS-04 | Campos sensíveis só como `changed: true` |
| `company` | `settings_updated` | US-TEN-04 critério 5 | Fuso, moeda, idioma |
| `user` | `role_changed`, `deactivated`, `reactivated` | NFR-OBS-07, US-TEN-09/10 | `entity_id` = `user_id`, tenant = empresa do vínculo |
| `invitation` | `created`, `resent`, `accepted`, `revoked` | US-TEN-06/07/08 | Sem token; `revoked` é gravado ao revogar (`POST /invitations/{id}/revoke`), que apaga a linha do convite mas mantém o evento |
| `technician` | `created`, `updated`, `deactivated`, `archived` | US-TEC-02/03 | |
| `service` | `created`, `updated`, `archived` | auditoria de cadastros | Preço de referência em `restricted_changes` |

Eventos de autenticação (login, falha, logout, troca de senha) **não** pertencem a um tenant e não entram em `audit_logs` no MVP; ficam só em logs estruturados (NFR-OBS-01, retenção 90 dias, BR-SEC-12).

### 6.4 Imutabilidade (BR-AUD-04, BR-WO-21, BR-WO-31, BR-WO-41)

| Tabela | Regra | Mecanismo |
|---|---|---|
| `audit_logs`, `work_order_status_history`, `notification_attempts` | Nenhum `UPDATE` ou `DELETE` | Trigger `BEFORE UPDATE OR DELETE` levanta exceção; `sf_app` sem esses privilégios; a retenção usa `sf_maintenance` |
| `work_order_comments` | Append-only no MVP (BR-WO-41); numa versão futura, só marca remoção lógica | Trigger permite, numa versão futura, apenas `UPDATE` de `deleted_at`, `deleted_by`, `delete_reason` |
| `work_order_assignments` | Linha criada uma vez; só pode ser atualizada para fechar (`unassigned_at`, `unassigned_by`, `end_reason`) | Trigger limita as colunas atualizáveis e proíbe `DELETE` |
| `work_orders` fechada/cancelada | Somente leitura (BR-WO-31, 409 `work_order_locked`) | Validação na aplicação em **todo** endpoint de escrita da ordem e filhos; trigger de segurança em `work_orders` bloqueia `UPDATE` quando `OLD.status IN ('closed','cancelled')`, exceto pelo papel `sf_maintenance` (anonimização, BR-CUS-16) |
| `work_orders`: `company_id`, `number_*`, `created_*`, `source` | Nunca mudam (BR-WO-30) | `forbid_column_update()` |

### 6.5 Dados sensíveis nos eventos (BR-AUD-04, BR-SEC-04)

- `changes jsonb` é um mapa `campo → {old, new}`. Campos da lista de **negação** por entidade (CPF/CNPJ e hash, e-mail e telefone pessoais, observações internas, `password`, tokens) entram só como `{"changed": true}`. A lista vive em código e um teste de arquitetura impede que um campo novo sensível seja auditado em claro.
- `restricted_changes jsonb` carrega **somente** campos financeiros (`unit_cost`, `line_cost`, `reference_price`, e numa versão futura valores de orçamento e pagamento). A API devolve essa coluna **somente a quem tem `finance.view`** (BR-AUD-05); para os demais, a coluna nem é selecionada. A separação em colunas torna o filtro estrutural, em vez de depender de uma lista de chaves aplicada na saída.
- Retenção do audit log: 5 anos (BR-AUD-06, sem validação jurídica). Ao anonimizar um cliente (BR-CUS-16), os eventos permanecem com valores pessoais substituídos.

### 6.6 IP e user agent

BR-AUD-03 grava IP e user agent em eventos de segurança; BR-SEC-13 limita-os a 90 dias; BR-AUD-06 retém o evento por 5 anos; BR-AUD-04 proíbe `UPDATE`. Para atender às quatro, IP (`inet`) e user agent ficam em `audit_log_client_data` (1:1 opcional com `audit_logs`), tabela com o **único** purge permitido (90 dias, papel `sf_maintenance`; o job é evolução futura), enquanto o evento em `audit_logs` fica íntegro. A decisão de orçamento guarda IP e user agent na própria `quote_approvals`, com o prazo do orçamento (BR-SEC-13).

### 6.7 Volume e crescimento

Cada transição gera 1 linha em `work_order_status_history` e 1 a 3 em `audit_logs`. Com 5 anos de retenção, `audit_logs` é a maior tabela. Plano: no MVP, tabela comum com os índices de 7.20; reavaliar numa versão futura com `EXPLAIN` (NFR-PERF-08). Se necessário, particionamento declarativo por mês em `occurred_at` (a PK passa a incluir `occurred_at`; `audit_logs` é alvo de uma única FK composta, a de `audit_log_client_data` para `(company_id, id)` (7.20); particionar exigiria mudar essa FK, por exemplo carregando `occurred_at` na tabela lateral) e remoção por partição. Não adotado agora: a purga por empresa (BR-SEC-12) precisaria percorrer partições.

## 7. Dicionário de dados (MVP)

Convenções: `created_at timestamptz(6) N default now()` e `updated_at timestamptz(6) N default now()` existem na maioria das tabelas e não são repetidas abaixo. Exceções: as append-only, `idempotency_keys`, `user_remember_tokens`, `password_reset_tokens` e `work_order_attachments` não têm `updated_at`; `permissions`, `role_permissions`, `technician_specialties` e `work_order_assignments` não têm nenhuma das duas; `company_counters` tem só `updated_at`. Toda tabela de tenant tem `id uuid N` (PK), `company_id uuid N` (FK `companies(id)`, `NO ACTION`) e `UNIQUE (company_id, id)`; só as exceções são descritas. `deleted_at` é sempre `timestamptz(6) S`.

### 7.1 `companies` (raiz do tenant)

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | uuid | N | gerado | PK; é o `company_id` das demais tabelas |
| `name` | varchar(150) | N | | BR-TEN-13, US-TEN-04 |
| `phone` | varchar(30) | S | | |
| `address` | varchar(500) | S | | Texto livre da empresa sem estrutura |
| `locale` | varchar(10) | N | `'pt-BR'` | `CHECK (locale IN ('pt-BR','en'))` |
| `currency_code` | char(3) | N | `'BRL'` | `CHECK (currency_code ~ '^[A-Z]{3}$')`; lista de moedas aceitas é regra de aplicação (`config/serviceflow.php`, `currencies`) |
| `timezone` | varchar(64) | N | `'America/Sao_Paulo'` | Nome IANA, validado na aplicação |
| `logo_storage_key` | varchar(512) | S | | Chave `companies/{company_id}/branding/{uuid}` (`async-cache-files.md` §4.1); só imagens JPEG, PNG ou WebP |
| `logo_content_type` | varchar(50) | S | | |
| `logo_etag` | varchar(100) | S | | ETag do objeto do logotipo conferido no envio |
| `currency_locked_at` | timestamptz(6) | S | | Preenchido, na mesma transação, quando o primeiro `unit_cost` de material é gravado; bloqueia troca de moeda (BR-TEN-13) |
| `is_demo` | boolean | N | `false` | Seed de demonstração (BR-TEN-15) |
| `closure_requested_at` | timestamptz(6) | S | | versão futura: início da carência de 30 dias (BR-SEC-12) |

- **PK:** `id` (`DEFAULT uuidv7()`). **FKs:** nenhuma. **Único:** nenhum (o nome da empresa não é único).
- **CHECK:** `locale`, formato de `currency_code`.
- **RLS:** `id = app.company_id` (o cadastro gera o id em memória e define o contexto antes do `INSERT`); `sf_app` sem `DELETE`; `sf_maintenance` só `SELECT` (1.8).
- **Sensível:** `phone` e `address` são dados da empresa, não pessoais de cliente. Retenção: BR-SEC-12 (exclusão após carência).
- **Rastreio:** BR-TEN-01, BR-TEN-11, BR-TEN-13, BR-TEN-15, US-TEN-01, US-TEN-04.

### 7.2 `users` (**global**)

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | uuid | N | gerado | PK |
| `email` | varchar(254) | N | | Normalizado em minúsculas e sem espaços pela aplicação |
| `name` | varchar(150) | N | | Nome da pessoa; o perfil do técnico o herda (BR-TEC-02) |
| `password` | varchar(255) | N | | Hash **Argon2id** (o bcrypt trunca a 72 bytes e o contrato aceita 128 caracteres); nunca em claro (NFR-SEC-15). Hash de outro algoritmo ainda confere e é refeito no login seguinte |
| `email_verified_at` | timestamptz(6) | S | | Preenchido no aceite de convite; o cadastro de empresa não verifica o e-mail (evolução futura) |
| `remember_token` | varchar(100) | S | | **Sem uso**. Coluna padrão do Laravel mantida e sempre `NULL`; o "lembrar-me" de 30 dias (BR-USR-09) vive em `user_remember_tokens` (7.26), porque este valor é um só por usuário e um logout em um aparelho derrubaria todos. A troca e a redefinição de senha a zeram por simetria |
| `password_changed_at` | timestamptz(6) | S | | Auditoria e invalidação de sessões (BR-USR-07) |
| `last_login_at` | timestamptz(6) | S | | Gravado em cada login bem-sucedido |

- **Único:** `UNIQUE (email)` (global, BR-USR-01); `CHECK (email = lower(email))`. `sf_app`: `SELECT, INSERT, UPDATE` (sem `DELETE`).
- **Sem soft delete e sem exclusão física** na v1: a desativação é do **vínculo** (BR-USR-06). Eliminação do titular é evolução futura.
- **Sensível:** `email` (dado pessoal), `password` (hash). Nunca em logs (BR-SEC-04). O acesso a `users` é restrito (4.2).
- **Rastreio:** BR-USR-01, BR-USR-07, BR-USR-08, BR-TEN-10, US-TEN-01/02/11.

### 7.3 `company_user` (vínculo N:N)

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `company_id` | uuid | N | | PK (1/2); FK `companies(id)` |
| `user_id` | uuid | N | | PK (2/2); FK `users(id)` `NO ACTION` |
| `role_key` | varchar(30) | N | | Papel único do vínculo; FK composta `(company_id, role_key)` → `roles(company_id, key)` |
| `customer_id` | uuid | S | | Só para papel `customer` (BR-USR-04), usado pelo portal (evolução futura); FK composta `(company_id, customer_id)` → `customers`, acrescentada pela migration de `customers` |
| `status` | varchar(10) | N | `'active'` | `CHECK IN ('active','inactive')` |
| `invited_by` | uuid | S | | FK composta `(company_id, invited_by)` → `company_user` |
| `joined_at` | timestamptz(6) | N | `now()` | Aceite do convite ou criação da empresa |
| `deactivated_at` | timestamptz(6) | S | | |
| `deactivated_by` | uuid | S | | FK composta `(company_id, deactivated_by)` → `company_user` |

- **PK:** `(company_id, user_id)` (BR-TEN-10). Sem coluna `id`; `UNIQUE (company_id, user_id)` é a própria PK e serve de alvo das FKs de autoria.
- **Um papel por vínculo:** o produto trata "o papel" no singular (BR-USR-03, US-TEN-09). Se um dia houver vários papéis por vínculo, cria-se `company_user_roles` e `role_key` vira o papel principal.
- **Único parcial (Owner único, BR-TEN-12):** `UNIQUE (company_id) WHERE role_key = 'owner'`.
- **CHECKs:** `(role_key = 'customer') = (customer_id IS NOT NULL)`; `(status = 'inactive') = (deactivated_at IS NOT NULL)`.
- **RLS:** `USING (company_id = app.company_id OR user_id = app.user_id)` e `WITH CHECK (company_id = app.company_id)`: o login lista os vínculos da própria conta antes de haver empresa ativa (`multi-tenancy.md` §4.2). `sf_app`: `SELECT, INSERT, UPDATE` (sem `DELETE`). As colunas `created_at` e `updated_at` existem.
- **Índices:** `(user_id) WHERE status = 'active'` (descobrir empresas do usuário no login e, numa versão futura, o seletor); `(company_id, role_key, status)` (listagem de usuários, banner de técnicos sem perfil em SCR-18).
- **Soft delete:** desativação (`status`). A linha nunca é apagada pela aplicação; o vínculo inativo preserva a autoria em histórico e audit (BR-USR-06).
- **Rastreio:** BR-TEN-10, BR-TEN-12, BR-USR-03/04/06, BR-PER-02, US-TEN-07/09/10.

### 7.4 `permissions` (**global**, catálogo)

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `code` | varchar(100) | N | | **PK natural**, ex.: `work_orders.close` |
| `module` | varchar(40) | N | | Agrupa a matriz na UI (SCR-20) |
| `phase` | varchar(2) | N | | `CHECK IN ('F4','F5','F6')`: versão em que passa a ter efeito (BR-PER-11); `F4` é o MVP, `F5` e `F6` são versões futuras |
| `description_key` | varchar(120) | N | | Chave de i18n |

- Semeada por migration/seeder a partir de um **arquivo de configuração versionado** que é também a fonte do teste de paridade matriz × banco (BR-PER-03). O catálogo inteiro (inclusive as de versões futuras) existe desde o MVP (BR-PER-11); permissão de versão futura não tem rota nem efeito. São 48 permissões em `apps/api/config/rbac.php`, sincronizadas pela migration `sync_permission_catalog` (upsert, nunca apaga); `sf_app` só `SELECT` (`INSERT` e `DELETE` dão 42501).
- **Rastreio:** BR-PER-01/02/03/11, BR §3.2, US-TEN-12.

### 7.5 `roles`

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `key` | varchar(30) | N | | `owner`, `administrator`, `dispatcher`, `technician`, `customer` (BR-PER-02) |
| `name` | varchar(60) | N | | Nome técnico em inglês; rótulos de UI vêm de i18n |
| `is_system` | boolean | N | `true` | Todos `true` no MVP; papéis customizados estão fora |

- **Único:** `UNIQUE (company_id, key)` (alvo da FK de `company_user` e `invitations`).
- **CHECK:** `key ~ '^[a-z_]{3,30}$'` (sem lista fixa, para permitir papéis customizados depois sem migração destrutiva).
- Semeada por empresa, na transação do signup (BR-TEN-11), pelo `TenantProvisioner` (que fica no módulo **Identity**, não em Tenancy). Cinco linhas por empresa.
- **Rastreio:** BR-PER-02, BR-TEN-11, US-TEN-12.

### 7.6 `role_permissions`

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `company_id` | uuid | N | | PK (1/3) |
| `role_id` | uuid | N | | PK (2/3); FK composta `(company_id, role_id)` → `roles(company_id, id)` `ON DELETE CASCADE` |
| `permission_code` | varchar(100) | N | | PK (3/3); FK `permissions(code)` `NO ACTION` |
| `scope` | varchar(10) | N | `'all'` | `CHECK IN ('all','own','portal')`: traduz "✔", "✔ (próprias)" e "✔ (portal)" da matriz |

- **PK:** `(company_id, role_id, permission_code)`. Sem `id`.
- Concessões de versões futuras são inseridas só pela migration da versão correspondente (BR-PER-11); essa migration percorre todas as empresas existentes (BR-TEN-15, `multi-tenancy.md` §9). A semeadura por empresa grava só as concessões cuja versão não é posterior à vigente, `config('serviceflow.rbac_phase')` (padrão `F4`, o MVP).
- Cache: não há cache entre requisições; o `PermissionChecker` memoriza as concessões do papel só durante a requisição.
- **Rastreio:** BR-PER-03, BR-PER-11, BR §3.2, US-TEN-12.

### 7.7 `company_counters`

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `company_id` | uuid | N | | PK (1/2) |
| `name` | varchar(30) | N | | PK (2/2); `CHECK IN ('work_order','quote')` (`quote` numa versão futura) |
| `last_value` | bigint | N | `0` | `CHECK (last_value >= 0)` |
| `updated_at` | timestamptz(6) | N | `now()` | |

- Uso e justificativa em 5.1. Sem `id` nem `UNIQUE (company_id, id)` (não é alvo de FK) e **sem `created_at`** (só `updated_at`). O `TenantProvisioner` semeia a linha `work_order` com `last_value = 0`; a ação `NextCounterValue` do módulo Tenancy faz o incremento atômico de 5.1. `sf_app`: `SELECT, INSERT, UPDATE`. **Rastreio:** BR-WO-03, NFR-REL-03.

### 7.8 `invitations`

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `email` | varchar(254) | N | | Normalizado; `CHECK (email = lower(email))` |
| `role_key` | varchar(30) | N | | FK composta `(company_id, role_key)` → `roles`; `CHECK (role_key IN ('administrator','dispatcher','technician'))` no MVP (BR-USR-03; `customer` entra numa versão futura, `owner` nunca) |
| `customer_id` | uuid | S | | Evolução futura: convite de usuário de portal (BR-USR-04); `CHECK ((role_key = 'customer') = (customer_id IS NOT NULL))` |
| `token_hash` | char(64) | N | | SHA-256 hex do token (5.4) |
| `expires_at` | timestamptz(6) | N | | `created_at + 7 dias` (BR-USR-02) |
| `last_sent_at` | timestamptz(6) | S | | Último disparo (criação ou reenvio) |
| `created_by` | uuid | N | | FK composta `(company_id, created_by)` → `company_user` |
| `accepted_at` | timestamptz(6) | S | | |
| `accepted_user_id` | uuid | S | | FK `users(id)`; quem aceitou |

- **Únicos:** `UNIQUE (token_hash)` (global: a busca do aceite é por hash, sem tenant); `UNIQUE (company_id, email) WHERE accepted_at IS NULL` (um convite pendente por e-mail e empresa).
- **Índices:** `(company_id, created_at DESC)` (SCR-20, aba "Convites"); `(expires_at)` e `(accepted_at) WHERE accepted_at IS NOT NULL` (job de limpeza global, BR-USR-05).
- **Hard delete:** job remove convites expirados ou aceitos há mais de 30 dias (BR-USR-05).
- **Sensível:** `email` (PII, 30 dias após fim de uso); `token_hash` nunca é exibido nem logado. O token em claro existe só no e-mail.
- **Rastreio:** BR-USR-02/03/05/11, BR-NOT-01, US-TEN-06/07/08.

### 7.9 `idempotency_keys`

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `user_id` | uuid | N | | FK composta `(company_id, user_id)` → `company_user` |
| `route` | varchar(100) | N | | Nome da rota, ex.: `work-orders.store` |
| `key` | varchar(255) | N | | Valor do cabeçalho `Idempotency-Key` (limite de 255) |
| `request_hash` | char(64) | N | | SHA-256 do corpo canônico |
| `response_status` | smallint | S | | Status a repetir (201) |
| `response_body` | jsonb | S | | Corpo da resposta original, repetido tal como foi gravado; vive 24 h; sem dado sensível em claro |
| `resource_type` | varchar(40) | S | | `work_order` |
| `resource_id` | uuid | S | | Referência sem FK (polimórfica) |
| `expires_at` | timestamptz(6) | N | | `created_at + 24 h` |

- **Único:** `UNIQUE (company_id, user_id, route, key)`.
- **Índice:** `(expires_at)` para o job de limpeza.
- Fluxo em 5.2. Hard delete por job. **Rastreio:** BR-WO-04, NFR-SEC-12, AC-WO-01-07.

### 7.10 `customers`

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `type` | varchar(10) | N | | `CHECK IN ('individual','company')` (BR-CUS-01) |
| `name` | varchar(200) | N | | Nome completo (PF) ou razão social (PJ) |
| `trade_name` | varchar(200) | S | | Só PJ |
| `document_encrypted` | text | S | | CPF/CNPJ criptografado (cast `encrypted`; o texto cifrado é longo, daí `text`) |
| `document_hash` | char(64) | S | | HMAC-SHA-256 hex, entrada `company_id` + documento normalizado (BR-CUS-04); chave do HMAC distinta da `APP_KEY` (`async-cache-files.md` §7) |
| `document_hash_version` | smallint | N | `1` | Versão da chave do HMAC, para rotação |
| `email` | varchar(254) | S | | Minúsculas (BR-CUS-06); não único |
| `phone` | varchar(20) | S | | Só dígitos com DDI (BR-CUS-06) |
| `internal_notes` | text | S | | Nunca exposto a Technician ou Customer (BR-CUS-14) |
| `search_text` | text | S | gerada | `GENERATED ALWAYS AS (lower(name \|\| ' ' \|\| coalesce(trade_name,'') \|\| ' ' \|\| coalesce(email,'') \|\| ' ' \|\| coalesce(phone,''))) STORED`; alvo do índice trigrama |
| `created_by` | uuid | N | | FK composta `(company_id, created_by)` → `company_user` |
| `anonymized_at` | timestamptz(6) | S | | Evolução futura (BR-CUS-16) |
| `deleted_at` | timestamptz(6) | S | | Arquivamento (BR-CUS-12) |

- **Únicos:** `UNIQUE (company_id, document_hash) WHERE document_hash IS NOT NULL` **incluindo arquivados** (BR-CUS-05); o `409` com `existing_archived=true` vem desta violação.
- **Índices:** `(company_id, name) WHERE deleted_at IS NULL` (lista ordenada por nome, SCR-14); `GIN (search_text gin_trgm_ops)` (busca parcial; sem `company_id` no índice, filtrado em seguida; se a medição numa versão futura exigir, `btree_gin` permite `(company_id, search_text)`); `(company_id, type) WHERE deleted_at IS NULL` não é criado (baixa seletividade, coberto pela lista).
- **CHECKs:** `(document_encrypted IS NULL) = (document_hash IS NULL)`; `email IS NULL OR email = lower(email)`; `email IS NOT NULL OR phone IS NOT NULL` (BR-CUS-01, mínimo de contato); `type = 'company' OR trade_name IS NULL`.
- **Busca por documento (SCR-14):** só igualdade, calculando o HMAC do valor digitado e comparando com `document_hash` (BR-CUS-04); nunca por trecho. O documento não vai à URL.
- **Máscara sem decifrar:** não se guarda o texto mascarado (CPF mascarado expõe 6 dos 11 dígitos; enfraqueceria a criptografia em vazamento de banco). A lista não exibe documento; só o detalhe decifra, para mascarar na resposta.
- **Soft delete:** arquivar só sem ordens não terminais (BR-CUS-12, validado com `work_orders (company_id, customer_id, status)`); sem restauração no MVP. **Sensível:** `document_*`, `email`, `phone`, `internal_notes`, `name` (dados pessoais): fora de logs e de `audit_logs.changes` (6.5). **Retenção:** enquanto referenciado por ordens; anonimização numa versão futura.
- **Rastreio:** BR-CUS-01..06/12/13/14/16, BR-TEN-06, US-CUS-01..04/08/09, NFR-PRIV-02.

### 7.11 `customer_contacts`

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `customer_id` | uuid | N | | FK composta `(company_id, customer_id)` → `customers` |
| `name` | varchar(150) | N | | |
| `role_title` | varchar(100) | S | | Cargo ou relação (BR-CUS-07) |
| `email` | varchar(254) | S | | Minúsculas |
| `phone` | varchar(20) | S | | Só dígitos |
| `is_primary` | boolean | N | `false` | |
| `deleted_at` | timestamptz(6) | S | | Arquiva se referenciado por ordem (BR-CUS-07) |

- **Únicos:** `UNIQUE (company_id, customer_id, id)` (alvo da FK da ordem); `UNIQUE (company_id, customer_id) WHERE is_primary AND deleted_at IS NULL` (no máximo um principal).
- "Exatamente um principal quando há contatos" é regra de aplicação (trava o cliente ao trocar o principal); o índice só impede dois.
- **CHECKs:** `email IS NULL OR email = lower(email)`; `email IS NOT NULL OR phone IS NOT NULL` (o contato exige ao menos um meio).
- **Índice:** `(company_id, customer_id) WHERE deleted_at IS NULL` (detalhe do cliente, SCR-15).
- **Sensível:** nome, e-mail, telefone (pessoais). **Rastreio:** BR-CUS-07, BR-WO-01, US-CUS-05.

### 7.12 `customer_addresses`

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `customer_id` | uuid | N | | FK composta → `customers` |
| `label` | varchar(60) | N | | Rótulo ("Sede") |
| `street` | varchar(200) | N | | Logradouro |
| `number` | varchar(20) | S | | |
| `complement` | varchar(100) | S | | |
| `district` | varchar(100) | S | | Bairro |
| `city` | varchar(100) | N | | |
| `state` | char(2) | N | | `CHECK (state ~ '^[A-Z]{2}$')` |
| `postal_code` | char(8) | N | | CEP só dígitos |
| `country` | char(2) | N | `'BR'` | |
| `access_notes` | text | S | | Observações de acesso |
| `is_primary` | boolean | N | `false` | |
| `deleted_at` | timestamptz(6) | S | | |

- **Únicos:** `UNIQUE (company_id, customer_id, id)`; `UNIQUE (company_id, customer_id) WHERE is_primary AND deleted_at IS NULL`.
- **CHECK:** `country <> 'BR' OR postal_code ~ '^[0-9]{8}$'` (BR-CUS-08).
- **Índice:** `(company_id, customer_id) WHERE deleted_at IS NULL`. A coluna "Cidade" da lista de clientes usa o endereço principal (índice parcial único acima).
- Alterações ficam no audit log e afetam a exibição de ordens antigas (sem *snapshot*, BR-CUS-08, limitação aceita).
- **Sensível:** endereço de pessoa física é dado pessoal. **Rastreio:** BR-CUS-08, BR-WO-01, US-CUS-06.

### 7.13 `customer_assets`

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `customer_id` | uuid | N | | FK composta → `customers` |
| `asset_type` | varchar(100) | N | | Tipo (ex.: "Split") |
| `brand` | varchar(100) | S | | |
| `model` | varchar(100) | S | | |
| `serial_number` | varchar(100) | S | | |
| `notes` | text | S | | |
| `installed_on` | date | S | | Data de calendário |
| `installation_address_id` | uuid | S | | FK composta `(company_id, customer_id, installation_address_id)` → `customer_addresses(company_id, customer_id, id)`: endereço do **mesmo cliente** |
| `deleted_at` | timestamptz(6) | S | | |

- **Únicos:** `UNIQUE (company_id, customer_id, id)`; `UNIQUE (company_id, customer_id, lower(serial_number)) WHERE serial_number IS NOT NULL AND deleted_at IS NULL` (BR-CUS-10).
- **Índice:** `(company_id, customer_id) WHERE deleted_at IS NULL`.
- **Rastreio:** BR-CUS-10/11, US-CUS-07.

### 7.14 `service_categories`

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `name` | varchar(100) | N | | |
| `sort_order` | integer | N | `0` | Ordenação manual opcional |
| `is_active` | boolean | N | `true` | |
| `deleted_at` | timestamptz(6) | S | | |

- **Único:** `UNIQUE (company_id, lower(name)) WHERE deleted_at IS NULL` (BR-SVC-01).
- Arquivar categoria com serviços ativos é recusado com `409 service_category_has_active_services`. **Rastreio:** BR-SVC-01, US-SVC-01/04.

### 7.15 `services`

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `category_id` | uuid | N | | FK composta → `service_categories` |
| `name` | varchar(150) | N | | |
| `description` | text | S | | |
| `estimated_duration_minutes` | smallint | N | `60` | `CHECK BETWEEN 5 AND 1440` (BR-SVC-02) |
| `reference_price` | numeric(12,2) | S | | `CHECK (reference_price >= 0)`; dado financeiro, omitido sem `finance.view` (BR-SVC-07) |
| `instructions` | text | S | | Texto livre para o técnico (BR-SVC-06) |
| `is_active` | boolean | N | `true` | Inativar é diferente de arquivar (BR-SVC-03) |
| `deleted_at` | timestamptz(6) | S | | |

- **Único:** `UNIQUE (company_id, lower(name)) WHERE deleted_at IS NULL` (BR-SVC-02).
- **Índices:** `(company_id, category_id) WHERE deleted_at IS NULL` (filtro por categoria, SCR-17). Busca por nome: volume pequeno (30 em DEMO-M), o índice único por `lower(name)` basta; sem trigrama.
- A duração e o preço são **sugestões**: a ordem copia a duração na criação (BR-SVC-05) e não guarda preço.
- **Rastreio:** BR-SVC-02..05/07, US-SVC-02..05.

### 7.16 `technicians` e `technician_specialties`

`technicians`:

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `user_id` | uuid | N | | FK composta `(company_id, user_id)` → `company_user(company_id, user_id)`: prova que o usuário é da empresa (BR-TEC-01). Que o papel é `technician` é regra de aplicação (validação no cadastro e ao trocar papel) |
| `phone` | varchar(20) | S | | Só dígitos |
| `is_active` | boolean | N | `true` | |
| `deleted_at` | timestamptz(6) | S | | |

- **Únicos:** `UNIQUE (company_id, user_id)` (um perfil por usuário por empresa). O nome vem de `users.name` pela junção.
- **Índices:** `(company_id, is_active) WHERE deleted_at IS NULL` (lista e seletor de atribuição, SCR-18).
- **Soft delete e desativação:** bloqueados com ordens `assigned`, `scheduled`, `in_progress` ou `waiting` (BR-TEC-03, consulta em `work_orders (company_id, technician_id, status)`).

`technician_specialties` (lista simples, BR-TEC-02):

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `technician_id` | uuid | N | | FK composta → `technicians` `ON DELETE CASCADE` |
| `name` | varchar(60) | N | | |

- **Único:** `UNIQUE (company_id, technician_id, lower(name))`. Escolha de tabela filha em vez de `text[]`: permite agregar e filtrar depois e evita lista opaca; custo, uma junção na lista de técnicos (carregada em lote). A versão futura (`technician_skills`, com validade e região) pode estender esta tabela ou criar outra: depende de regras ainda não definidas.
- **Rastreio:** BR-TEC-01..04, US-TEC-01..05.

### 7.17 `work_orders`

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `number_seq` | bigint | N | | Valor do contador (5.1); imutável |
| `number_year` | smallint | N | | Ano no fuso da empresa na criação; imutável |
| `number` | varchar(32) | S | gerada | `GENERATED ALWAYS AS ('OS-' \|\| number_year::text \|\| '-' \|\| CASE WHEN number_seq > 999999 THEN number_seq::text ELSE lpad(number_seq::text, 6, '0') END) STORED` |
| `customer_id` | uuid | N | | FK composta `(company_id, customer_id)` → `customers` |
| `address_id` | uuid | N | | FK composta `(company_id, customer_id, address_id)` → `customer_addresses` |
| `contact_id` | uuid | S | | FK composta `(company_id, customer_id, contact_id)` → `customer_contacts`; padrão = contato principal |
| `asset_id` | uuid | S | | FK composta `(company_id, customer_id, asset_id)` → `customer_assets` (BR-CUS-11) |
| `service_id` | uuid | N | | FK composta `(company_id, service_id)` → `services` (serviço ativo é regra de aplicação, BR-SVC-03) |
| `technician_id` | uuid | S | | Atribuição **atual**, denormalizada (5.6); FK composta → `technicians` |
| `status` | varchar(20) | N | `'open'` | `CHECK` com os 8 valores (BR §14) |
| `status_changed_at` | timestamptz(6) | N | `now()` | Instante da última mudança de status (banner "aguardando desde") |
| `priority` | varchar(10) | N | `'normal'` | `CHECK IN ('low','normal','high','urgent')` |
| `priority_weight` | smallint | S | gerada | `GENERATED ALWAYS AS (CASE priority WHEN 'low' THEN 1 WHEN 'normal' THEN 2 WHEN 'high' THEN 3 ELSE 4 END) STORED` (BR-WO-10) |
| `source` | varchar(10) | N | `'staff'` | `CHECK IN ('staff','portal')`; imutável |
| `description` | text | N | | `CHECK (char_length(description) BETWEEN 10 AND 5000)` (BR-WO-01) |
| `estimated_duration_minutes` | smallint | N | | `CHECK BETWEEN 5 AND 1440`; copiada do serviço na criação (BR-SVC-05) |
| `due_at` | timestamptz(6) | S | | Prazo manual (BR-WO-16); `CHECK (due_at IS NULL OR due_at >= created_at)` |
| `scheduled_at` | timestamptz(6) | S | | Janela `[scheduled_at, + duração)`; sem validação de conflito no MVP (BR-WO-23) |
| `waiting_reason` | varchar(20) | S | | `CHECK IN ('awaiting_customer','awaiting_parts','awaiting_access','awaiting_approval','other')` |
| `waiting_note` | text | S | | Obrigatória se `other` (regra de aplicação) |
| `result_summary` | text | S | | |
| `outcome` | varchar(20) | S | | `CHECK IN ('resolved','partially_resolved','unresolved')` |
| `first_started_at` | timestamptz(6) | S | | BR-WO-34 |
| `completed_at` | timestamptz(6) | S | | Limpo ao reabrir (BR-WO-T18) |
| `closed_at` | timestamptz(6) | S | | |
| `cancelled_at` | timestamptz(6) | S | | |
| `created_by` | uuid | N | | FK composta → `company_user`; imutável |
| `closed_by` | uuid | S | | FK composta → `company_user` |
| `cancelled_by` | uuid | S | | FK composta → `company_user` |
| `reopen_count` | integer | N | `0` | BR-WO-T18 |
| `reschedule_count` | integer | N | `0` | BR-WO-E02 |

- **Únicos:** `UNIQUE (company_id, number_seq)` e `UNIQUE (company_id, number)` (BR-WO-03, BR-TEN-06).
- **CHECKs de coerência de estado:**
  - `status <> 'waiting' OR waiting_reason IS NOT NULL`;
  - `status NOT IN ('completed','closed') OR (outcome IS NOT NULL AND char_length(result_summary) >= 10)` (T12, T17);
  - `(status = 'closed') = (closed_at IS NOT NULL)` e `(status = 'cancelled') = (cancelled_at IS NOT NULL)`;
  - `status <> 'scheduled' OR (scheduled_at IS NOT NULL AND technician_id IS NOT NULL)` (BR-WO-T03);
  - `status NOT IN ('assigned','scheduled','in_progress','waiting','completed','closed') OR technician_id IS NOT NULL` e `status <> 'open' OR technician_id IS NULL`. `cancelled` fica fora de ambas: a ordem cancelada conserva o técnico se já tinha e não tem se foi cancelada em `open`.
- **Triggers:** `forbid_column_update` em `company_id`, `number_seq`, `number_year`, `source`, `created_by`, `created_at`; bloqueio de `UPDATE` em `closed`/`cancelled` (6.4).
- **Índices** (detalhe e padrão de consulta na seção 8):

| Índice | Padrão de consulta |
|---|---|
| `UNIQUE (company_id, number_seq)` (varredura reversa para ordem decrescente) | Ordenação padrão e por número, busca por número (SCR-08) |
| `(company_id, status, number_seq DESC)` | Filtro por status, abas, contagens do painel (BR-DASH-01/02), colunas do Quadro (SCR-09) |
| `(company_id, technician_id, status, scheduled_at) WHERE technician_id IS NOT NULL` | Visibilidade e "Minhas ordens" (SCR-12), filtro por técnico, bloqueio de desativação (BR-TEC-03) |
| `(company_id, customer_id, number_seq DESC)` | Histórico do cliente (SCR-15), "ordens ativas" na lista de clientes, filtro por cliente, bloqueio de arquivamento (BR-CUS-12), verificação de uso de contato/endereço/equipamento (volume pequeno por cliente) |
| `(company_id, priority_weight DESC, number_seq DESC)` | Ordenar por prioridade (BR-WO-10) |
| `(company_id, due_at) WHERE due_at IS NOT NULL AND status IN ('open','assigned','scheduled','in_progress','waiting')` | Aba "Atrasadas" e contagem (BR-WO-14, BR-DASH-04), ordenar por prazo |
| `(company_id, status) WHERE due_at IS NULL AND status IN ('open','assigned','scheduled','in_progress','waiting')` | Aba e contador "Sem prazo" (BR-DASH-04) |
| `(company_id, scheduled_at) WHERE scheduled_at IS NOT NULL` | Ordenar por data agendada (US-SCH-01) |
| `(company_id, completed_at) WHERE completed_at IS NOT NULL` | Concluídas no período (BR-DASH-03) |

  Dez índices (contando os dois únicos de numeração) mais PK e `UNIQUE (company_id, id)`: é o ponto de maior custo de escrita do modelo. Os índices por prioridade, agendada e concluída são os mais candidatos a corte se a medição (NFR-PERF-03) mostrar escrita lenta. Índices parciais com `status IN (...)` usam apenas literais (um predicado com `now()` não é permitido; o corte "vencida" é aplicado na consulta sobre `due_at`).
- **Busca por texto** (SCR-08, "número ou cliente"): token numérico → `number_seq = :n`; texto → `customer_id IN (SELECT id FROM customers WHERE company_id = :c AND search_text ILIKE :q)` usando o índice trigrama de `customers`.
- **Sem soft delete e sem hard delete.** Referências a cliente, endereço, contato, equipamento e serviço são `NO ACTION` (BR-CUS-13).
- **Colunas de versão futura** (seção 9): `team_id`, `due_at_source`, `lock_version`, `origin_work_order_id`, `scheduled_end_at`.
- **Rastreio:** BR-WO-01/03/04/05/10/14/16/20..25/30..34, BR-TEN-05/06, BR-CUS-11/13, US-WO-01/03/04/06/07.

### 7.18 `work_order_assignments`

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `work_order_id` | uuid | N | | FK composta → `work_orders` |
| `technician_id` | uuid | N | | FK composta → `technicians` |
| `assigned_at` | timestamptz(6) | N | | |
| `assigned_by` | uuid | N | | FK composta → `company_user` |
| `unassigned_at` | timestamptz(6) | S | | |
| `unassigned_by` | uuid | S | | FK composta → `company_user` |
| `end_reason` | text | S | | Motivo da desatribuição ou reatribuição (T04, T09, E01) |

- **Único parcial:** `UNIQUE (company_id, work_order_id) WHERE unassigned_at IS NULL` (BR-WO-21: no máximo uma atribuição atual).
- **CHECKs:** `unassigned_at IS NULL OR unassigned_at >= assigned_at`; `(unassigned_at IS NULL) = (unassigned_by IS NULL)`.
- **Índices:** `(company_id, technician_id, assigned_at DESC)` (histórico do técnico, BR-TEC-04, SCR-19 e "Vínculo atual/anterior"); o índice único parcial cobre "atribuição aberta da ordem".
- **Cancelar não encerra a atribuição**; fechar também não. Só T04, T09 e E01 fecham a linha.
- **Rastreio:** BR-WO-21/22, BR-TEC-04, BR-PER-04, US-WO-08/09/10, US-TEC-05.

### 7.19 `work_order_status_history` (append-only)

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `work_order_id` | uuid | N | | FK composta → `work_orders` |
| `transition_code` | varchar(4) | N | | `T01` a `T18` (6.2); `T19` numa versão futura |
| `from_status` | varchar(20) | N | | |
| `to_status` | varchar(20) | N | | |
| `actor_user_id` | uuid | N | | FK composta → `company_user` (MVP não tem transição de sistema, BR-WO-33) |
| `actor_type` | varchar(10) | N | `'user'` | `CHECK IN ('user','customer','system')` (BR-AUD-03; `customer` e `system` só a partir de versão futura) |
| `occurred_at` | timestamptz(6) | N | | Instante UTC da transição |
| `reason` | text | S | | Obrigatório em cancelar, desatribuir, desagendar, reagendar visita, reabrir (BR §7.6.2) |
| `waiting_reason` | varchar(20) | S | | T11 |
| `note` | text | S | | Nota de fechamento, observação de pausa |
| `outcome` | varchar(20) | S | | T12 |
| `request_id` | varchar(64) | S | | Correlação (NFR-OBS-01) |

- Sem `updated_at` e sem `deleted_at`. **Imutável** (6.4).
- **CHECK de matriz:** `(transition_code, from_status, to_status) IN (...)` com os 18 pares de 6.2.
- **Índice:** `(company_id, work_order_id, occurred_at, id)` (linha do tempo, SCR-10/13). Para tempo de execução (BR-DASH-05), `(company_id, work_order_id, to_status, occurred_at)` será avaliado então.
- Cada transição gera **exatamente uma** linha (teste de BR-AUD-01).
- **Visibilidade:** `reason` e `note` são internos; para o Customer só status e agendamento (BR-AUD-05) via Resource.
- **Rastreio:** BR-AUD-01/03/05, BR-WO-T00..T18, US-WO-22/33, NFR-OBS-07.

### 7.20 `audit_logs` e `audit_log_client_data` (append-only)

`audit_logs`:

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `entity_type` | varchar(40) | N | | `work_order`, `customer`, `company`, `user`, ... (6.3) |
| `entity_id` | uuid | N | | Sem FK (polimórfica) |
| `event_type` | varchar(60) | N | | `<entity_type>.<evento>` |
| `actor_user_id` | uuid | S | | Nulo para sistema. Sem FK: preserva o evento mesmo se o vínculo for anonimizado |
| `actor_type` | varchar(10) | N | `'user'` | `CHECK IN ('user','customer','system')` |
| `occurred_at` | timestamptz(6) | N | | |
| `changes` | jsonb | S | | Mapa `campo → {old,new}`; sensíveis só `{"changed": true}` (6.5) |
| `restricted_changes` | jsonb | S | | Somente campos financeiros; API só devolve com `finance.view` |
| `reason` | text | S | | |
| `request_id` | varchar(64) | S | | |

- **`UNIQUE (company_id, id)`** (alvo de `audit_log_client_data`). Sem `updated_at`.
- **Índices:** `(company_id, entity_type, entity_id, occurred_at DESC)` (timeline por entidade). Para o audit log geral de versão futura (US-WO-34): `(company_id, occurred_at DESC)` e `(company_id, actor_user_id, occurred_at DESC)`, adicionados numa versão futura.
- **Gravação:** na mesma transação do fato (BR-AUD-01); falha ao gravar o evento desfaz a mudança.
- **Migration `create_audit_logs_tables`:** as duas tabelas têm RLS, o trigger `forbid_append_only_change()` (1.6) e privilégios `SELECT, INSERT` ao `sf_app` e `SELECT, DELETE` ao `sf_maintenance` (1.8). `audit_log_client_data` tem também `company_id` (FK `companies`) e o trigger cobre só `UPDATE`, porque o `DELETE` do purge de 90 dias já depende do privilégio. O escritor é a ação `RecordAuditEvent` do módulo Audit. O cadastro de empresa não grava `company.created` (o evento `auth.company.registered` vai só para o log, como os de autenticação).
- JSON aqui é adequado (mapa de campos de forma variável, não um relacionamento a normalizar). **Retenção:** 5 anos (BR-AUD-06, sem validação jurídica); purge por `sf_maintenance`.

`audit_log_client_data` (1:1 opcional):

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `company_id` | uuid | N | | |
| `audit_log_id` | uuid | N | | PK; FK composta `(company_id, audit_log_id)` → `audit_logs(company_id, id)` `ON DELETE CASCADE` |
| `ip` | inet | S | | |
| `user_agent` | text | S | | |
| `created_at` | timestamptz(6) | N | `now()` | Base do purge de 90 dias |

- **Índice:** `(created_at)` para o purge global. Racional em 6.6.
- **Rastreio:** BR-AUD-01..06, BR-SEC-13, NFR-OBS-07, NFR-PRIV-01, US-WO-33/34.

### 7.21 `work_order_comments` (append-only no MVP)

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `work_order_id` | uuid | N | | FK composta → `work_orders` |
| `author_user_id` | uuid | N | | FK composta → `company_user` |
| `body` | text | N | | Texto puro, `CHECK (char_length(body) BETWEEN 1 AND 5000)` (BR-WO-40, BR-SEC-05) |
| `visibility` | varchar(10) | N | `'internal'` | `CHECK IN ('internal','customer')`; `customer` exige `work_orders.comment_public` |
| `created_at` | timestamptz(6) | N | `now()` | Sem `updated_at` |

- **Índice:** `(company_id, work_order_id, created_at)`.
- **versão futura:** `deleted_at`, `deleted_by`, `delete_reason` para remoção lógica com motivo (BR-WO-41; o texto original permanece em `audit_logs`).
- **Rastreio:** BR-WO-40/41, BR-SEC-05, US-WO-25/26.

### 7.22 `work_order_attachments`

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `work_order_id` | uuid | N | | FK composta → `work_orders` |
| `uploaded_by` | uuid | N | | FK composta → `company_user` |
| `original_filename` | varchar(255) | N | | Só exibição; nunca no caminho (BR-SEC-03) |
| `content_type` | varchar(100) | N | | `CHECK IN ('image/jpeg','image/png','image/webp','application/pdf')` |
| `declared_size_bytes` | bigint | N | | `CHECK BETWEEN 1 AND 10485760` |
| `verified_size_bytes` | bigint | S | | Preenchido pelo job |
| `verified_etag` | varchar(100) | S | | ETag do objeto lido na verificação; a entrega compara com o storage |
| `storage_key` | varchar(512) | N | | `companies/{company_id}/work-orders/{work_order_id}/attachments/{id}` |
| `status` | varchar(10) | N | `'pending'` | `CHECK IN ('pending','available','rejected')` |
| `confirmed_at` | timestamptz(6) | S | | Diferencia "Enviando" de "Verificando" (5.3) |
| `rejection_reason` | varchar(30) | S | | `CHECK IN ('invalid_type','size_mismatch','too_large','signature_mismatch')` |
| `visibility` | varchar(10) | N | `'internal'` | `CHECK IN ('internal','customer')` (BR-WO-43) |
| `deleted_at` | timestamptz(6) | S | | Soft delete (BR-WO-43) |
| `deleted_by` | uuid | S | | FK composta → `company_user` |
| `object_removed_at` | timestamptz(6) | S | | Preenchido quando o objeto de um anexo removido sai do bucket; até lá a limpeza continua procurando |

- **Único:** `UNIQUE (storage_key)` (global).
- **CHECKs:** `(status = 'rejected') = (rejection_reason IS NOT NULL)`; `status <> 'available' OR (confirmed_at IS NOT NULL AND verified_size_bytes IS NOT NULL AND verified_etag IS NOT NULL)`; `(deleted_at IS NULL) = (deleted_by IS NULL)`.
- **Índices:** `(company_id, work_order_id) WHERE deleted_at IS NULL`; `(created_at) WHERE status = 'pending' AND confirmed_at IS NULL` (job global de órfãos de 24 h).
- **Rastreio:** BR-WO-42/43, BR-SEC-03, BR-TEN-08, US-WO-27..30, US-SEC-04, NFR-SEC-08.

### 7.23 `work_order_materials`

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `work_order_id` | uuid | N | | FK composta → `work_orders` |
| `description` | varchar(255) | N | | |
| `quantity` | numeric(10,3) | N | | `CHECK (quantity > 0)` |
| `unit` | varchar(20) | S | | |
| `unit_cost` | numeric(12,2) | S | | `CHECK (unit_cost >= 0)`; só quem tem `finance.view` informa e lê (BR-WO-44) |
| `line_cost` | numeric(12,2) | S | gerada | `GENERATED ALWAYS AS (round(quantity * unit_cost, 2)) STORED`; nulo se não há custo. `round` do `numeric` = half-up para valores não negativos (1.3) |
| `created_by` | uuid | N | | FK composta → `company_user`; "quem registra também remove" |
| `deleted_at` | timestamptz(6) | S | | Soft delete: preserva a rastreabilidade do custo; o evento `material_removed` guarda o snapshot em `restricted_changes` |

- **Índice:** `(company_id, work_order_id) WHERE deleted_at IS NULL`.
- Estados em que se pode escrever (`in_progress`, `waiting`, `completed`) e a coluna `restricted_changes` são regras de aplicação. Estouro de `line_cost` (numeric(12,2)) levanta erro do banco: a API valida os limites antes.
- Sem estoque, sem catálogo de materiais. Gravar o primeiro `unit_cost` aciona `companies.currency_locked_at`.
- **Rastreio:** BR-WO-44, BR-SEC-09, BR-PER-07, US-WO-31, NFR-SEC-13.

### 7.24 `notifications` e `notification_attempts` (mínimo para convites)

O **outbox** e a deduplicação (BR-NOT-01, BR-NOT-04, BR-NOT-07) são do MVP, para o e-mail de convite. O nome `notifications` coincide com a tabela do canal "database" do Laravel; este modelo **não** usa esse canal (sino oculto no MVP) e define a própria estrutura, evitando a migration padrão do framework.

`notifications`:

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `type` | varchar(60) | N | | `user_invitation` no MVP |
| `channel` | varchar(10) | N | `'email'` | `CHECK IN ('email')` no MVP |
| `recipient_email` | varchar(254) | N | | Dado pessoal; retenção 180 dias (BR-NOT-10) |
| `recipient_user_id` | uuid | S | | FK composta → `company_user` |
| `subject_type` | varchar(40) | S | | `invitation` (referência polimórfica, sem FK) |
| `subject_id` | uuid | S | | |
| `locale` | varchar(10) | N | | Idioma do destinatário ou da empresa |
| `dedup_key` | char(64) | N | | SHA-256 de (`company_id`, evento, entidade, versão/ocorrência, destinatário, canal) (BR-NOT-07) |
| `status` | varchar(10) | N | `'queued'` | `CHECK IN ('queued','sending','sent','retrying','failed','skipped','cancelled')` (BR-NOT-05) |
| `provider` | varchar(30) | S | | Driver que enviou; `log` identifica o modo demonstração (BR-NOT-11) |
| `attempts` | smallint | N | `0` | |
| `next_attempt_at` | timestamptz(6) | S | | |
| `sent_at` | timestamptz(6) | S | | |
| `last_error` | text | S | | Sanitizado, sem dado sensível (BR-NOT-05) |

- **Único:** `UNIQUE (company_id, dedup_key)` (job reprocessado não duplica).
- **Índices:** `(company_id, subject_type, subject_id, created_at DESC)` (estado do convite em SCR-20); `(company_id, created_at DESC)` (log de envios); `(created_at)` (retenção de 180 dias).
- **Outbox:** a linha `queued` é gravada na transação do fato e o job só é despachado após o `commit` (BR-NOT-04).
- E-mail de redefinição de senha **não** passa por esta tabela (global, sem tenant).

`notification_attempts`:

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `notification_id` | uuid | N | | FK composta → `notifications` `ON DELETE CASCADE` |
| `attempted_at` | timestamptz(6) | N | | |
| `outcome` | varchar(10) | N | | `CHECK IN ('sent','retryable','permanent')` |
| `error` | text | S | | Sanitizado |

- Sem `updated_at`. **Rastreio:** BR-NOT-01/04/05/06/07/11/12, BR-TEN-07, US-NOT-01/02, US-SEC-05/10.

### 7.25 Infraestrutura global do Laravel

| Tabela | Observações |
|---|---|
| `sessions` | **Não existe**: `auth-authz.md` usa o Valkey e a tabela só existiria com o driver `database` (o teste de schema confirma a ausência) |
| `password_reset_tokens` | `email` (PK, `varchar(254)`), `token` (hash), `created_at` (`timestamptz(6)`, nulo); validade 1 h (BR-SEC-12); limpeza diária pelo comando `auth:clear-resets`. `sf_app`: `SELECT, INSERT, UPDATE, DELETE` |
| `failed_jobs` | O ISO-41 exige falha registrada. Colunas do padrão do Laravel: `id` (`bigint` identity, não UUID), `uuid` (`varchar(255)`, único), `connection` (`text`), `queue` (`text`), `payload` (`text`), `exception` (`text`), `failed_at` (`timestamptz(6)`, padrão `now()`). Retenção 30 dias, poda diária por `queue:prune-failed --hours=720` (BR-SEC-12); contém dados no payload, tratar como sensível (nada de acesso por tenant). `sf_app`: `SELECT, INSERT, DELETE` e `USAGE, SELECT` na sequência `failed_jobs_id_seq` (a única sequência que `sf_app` pode usar) |
| `cache`, `jobs`, `job_batches` | **Não criadas** (cache e fila em Redis/Valkey) |

### 7.26 `user_remember_tokens` (**global**)

Um token por aparelho que escolheu "lembrar-me" (BR-USR-09). Ela substitui o recaller do Laravel (`users.remember_token`, um valor por usuário). Motivo da escolha e da ausência de RLS: 4.2.

| Coluna | Tipo | Nulo | Default | Notas |
|---|---|---|---|---|
| `id` | uuid | N | `uuidv7()` | PK; vai no cookie (`id.segredo`) |
| `user_id` | uuid | N | | FK `users(id)` `ON DELETE CASCADE` |
| `token_hash` | char(64) | N | | SHA-256 em hexadecimal do segredo (32 bytes aleatórios, nunca gravado). Comparado em tempo constante |
| `issued_at` | timestamptz(6) | N | | Emissão: o reingresso a herda como `auth_started_at` da nova sessão |
| `expires_at` | timestamptz(6) | N | | Fixado na emissão (`issued_at + 30 dias`) e **nunca renovado** |
| `last_used_at` | timestamptz(6) | S | | Atualizado a cada reingresso |
| `created_at` | timestamptz(6) | N | `now()` | |

- **CHECK:** `expires_at > issued_at AND expires_at <= issued_at + interval '30 days'`: o banco recusa uma linha que viole o limite de 30 dias.
- **Índices:** `(user_id)` e `(expires_at)` (poda). Sem `company_id`, sem RLS, sem `UNIQUE (company_id, id)`.
- **Privilégios:** `sf_app` `SELECT, INSERT, UPDATE, DELETE`.
- **Ciclo de vida:** até 10 aparelhos por usuário (`serviceflow.session.remember_max_devices`; os mais antigos saem na emissão); logout apaga só a linha do aparelho; troca ou redefinição de senha apaga **todas** as linhas da conta; o reingresso exige vínculo ativo e, se não há nenhum, apaga a linha. Linhas vencidas ficam 7 dias (`remember_grace_days`) e saem pelo comando agendado `auth:prune-remember-tokens`; nesse intervalo "vencido" (`session_expired`) se distingue de "revogado" (linha ausente, `session_revoked`). A desativação do usuário (`DeactivateUser`) também apaga os tokens da conta.
- **Sensível:** S1 (o hash do segredo dá acesso a uma sessão lembrada se o segredo vazar). Nunca em logs.
- **Rastreio:** BR-USR-06/07/09, US-TEN-02.

## 8. Padrões de consulta e índices

Princípio (NFR-PERF-08): todo índice composto começa por `company_id`, porque toda consulta do produto é filtrada pelo tenant. Índices parciais reduzem tamanho e escrita. Os índices desta tabela são os do dicionário (seção 7); aqui está a ligação com as telas. A validação por `EXPLAIN` no volume DEMO-M é evolução futura.

| Tela ou fluxo | Consulta típica | Tabelas | Índice usado |
|---|---|---|---|
| **A cada requisição autenticada** | Vínculo ativo da empresa da sessão (BR-TEN-10) | `company_user` | PK `(company_id, user_id)` |
| Carga de permissões | Mapa papel → permissão por empresa (cache por tenant) | `company_user`, `role_permissions` | PK `(company_id, role_id, permission_code)` |
| Login e escolha da empresa | Empresas ativas do usuário | `company_user` | `(user_id) WHERE status='active'` |
| SCR-07 Painel: abertas, em andamento | `COUNT(*) ... GROUP BY status` com `status IN (...)`; Technician: `AND technician_id = :me` | `work_orders` | `(company_id, status, number_seq)`; para técnico `(company_id, technician_id, status, scheduled_at)` |
| SCR-07 Painel: atrasadas e sem prazo | `due_at < :agora` entre status ativos; `due_at IS NULL` entre status ativos | `work_orders` | Índices parciais de prazo |
| SCR-07 Painel: concluídas no período | `completed_at >= :ini AND < :fim` (limites já convertidos de fuso para UTC) | `work_orders` | `(company_id, completed_at) WHERE completed_at IS NOT NULL` |
| SCR-08 Lista de ordens | Filtros status, prioridade, técnico, cliente; busca; ordenação por número, prioridade, agendada, prazo; página de 25 (máx. 100) | `work_orders` + `customers` + `technicians` + `users` + `services` | Índices por status, técnico, cliente, prioridade, agendada, prazo; nomes carregados em lote para a página (sem N+1, NFR-PERF-05) |
| SCR-09 Quadro | Uma consulta por coluna com `LIMIT` e "Carregar mais" | `work_orders` | `(company_id, status, number_seq)` |
| SCR-10 Detalhe | Ordem por id; comentários, anexos, materiais, histórico por `work_order_id` | filhas | `(company_id, work_order_id, ...)` de cada filha |
| SCR-11 Cliente no combobox | Busca por nome ou documento exato (HMAC) | `customers` | GIN trigrama; `UNIQUE (company_id, document_hash)` |
| SCR-12 Minhas ordens | Ordens do técnico por status e `scheduled_at` (Hoje, Próximas, Aguardando, Sem data, Concluídas) | `work_orders` | `(company_id, technician_id, status, scheduled_at)` |
| SCR-14 Lista de clientes | Ordenação por nome, busca parcial, "ordens ativas" por cliente da página, cidade do endereço principal | `customers`, `work_orders`, `customer_addresses` | `(company_id, name) WHERE deleted_at IS NULL`; GIN; `(company_id, customer_id, number_seq)`; índice único parcial do principal |
| SCR-15 Detalhe do cliente | Contatos, endereços, equipamentos, ordens paginadas | filhas de `customers`, `work_orders` | `(company_id, customer_id) WHERE deleted_at IS NULL`; `(company_id, customer_id, number_seq)` |
| SCR-17 Catálogo | Serviços por categoria, "mostrar inativos" | `services`, `service_categories` | `(company_id, category_id) WHERE deleted_at IS NULL` |
| SCR-18 e SCR-19 Técnicos | Lista com contagem de ordens atuais; histórico por técnico (atual e anterior) | `technicians`, `work_orders`, `work_order_assignments` | `(company_id, is_active)`; `(company_id, technician_id, status, scheduled_at)`; `(company_id, technician_id, assigned_at DESC)` |
| SCR-20 Usuários e convites | Vínculos por papel; convites por data e estado | `company_user`, `invitations`, `notifications` | `(company_id, role_key, status)`; `(company_id, created_at DESC)`; `(company_id, subject_type, subject_id, created_at DESC)` |
| Bloqueios de BR-CUS-12 e BR-TEC-03 | Existe ordem não terminal do cliente ou do técnico | `work_orders` | Índices por cliente e por técnico |
| Download de anexo | Anexo por id, tenant e visibilidade da ordem | `work_order_attachments` | PK |
| Job de retenção e limpeza (sem tenant, por lote) | Convites vencidos, chaves vencidas, anexos órfãos, `audit_log_client_data` antigos, notificações antigas | várias | Índices por data listados no dicionário |

Observação sobre **busca sem acento**: "Sao Paulo" não encontra "São Paulo" com `pg_trgm` puro. Se virar requisito, adiciona-se `unaccent` com função imutável própria e coluna `search_text` normalizada; a coluna gerada já centraliza o ponto de mudança.

Observação sobre **ordenação por nome**: a ordenação segue a *collation* do banco.

## 9. Versões futuras: entidades previstas (estrutura apenas)

Nada desta seção existe no schema do MVP. Colunas são o mínimo implicado pelas BR; onde falta regra, o texto diz o que depende de quê. Todas seguem as convenções da seção 1 (tenant, UUID, FKs compostas).

### 9.1 versão futura: parâmetros, equipes, agenda

| Tabela | Colunas principais | Regras | Depende de |
|---|---|---|---|
| `company_settings` (1:1 com `companies`, PK `company_id`) | `sla_enabled` (padrão `false`), `sla_hours_urgent/high/normal/low` (inteiros `> 0`; sugestão 4, 24, 72, 168), `require_evidence_on_completion` (`false`), `late_visit_tolerance_minutes` (15), `notify_customer_on_status` (`false`), `quote_default_validity_days` (15) | BR-WO-11/12/15, BR-WO-T12, BR-NOT-03, BR-QUO-05, US-TEN-05 | Colunas tipadas em vez de JSON ou chave-valor: o conjunto é pequeno, fechado e validável. A permissão que governa a tela não está definida (US-TEN-05) |
| `teams` | `name` (único por empresa entre ativas), `description`, `is_active`, `deleted_at` | US-TEC-06 | Regras de equipes ainda não definidas (US-TEC-06): exclusão de equipe com ordens, membro em várias equipes, líder |
| `team_members` | PK `(company_id, team_id, technician_id)` | BR-PER-04 (visibilidade por equipe) | Idem |
| `working_hours` | `technician_id` (**nulo = padrão da empresa**), `weekday` (0 a 6), `start_time`, `end_time` (`time`, horário local da empresa, exceção ao UTC), `CHECK (start_time < end_time)`; vários intervalos por dia permitidos | BR-SCH-07/08 | Nome `working_hours` (e não `technician_availability`) para não confundir com bloqueios |
| `availability_blocks` | `technician_id` (**nulo = toda a empresa**), `block_type` (`vacation`, `leave`, `training`, `other`), `starts_at`, `ends_at` (`CHECK ends_at > starts_at`), `reason`, `created_by` | BR-SCH-05/11 | A BR-SCH-05 trata `availability_blocks` e `schedule_blocks` como o mesmo conceito, logo **uma tabela** |
| `work_orders` (colunas novas) | `team_id` (atual), `due_at_source` (`manual`, `sla`), `lock_version` (integer, padrão 0), `origin_work_order_id` (FK composta, `CHECK <> id`), `scheduled_end_at` (instante fim da janela, mantido pela aplicação) | BR-WO-02/06/12/32, BR-SCH-01 | `lock_version`: BR-WO-32 |
| `work_order_assignments` (colunas novas) | `team_id`, `technician_id` passa a aceitar o responsável | BR-SCH-10 | Se a atribuição a equipe exige técnico responsável para agendar, mas não para atribuir, a regra de nulabilidade está em aberto |
| `notifications` (colunas novas) | `scheduled_for` (lembretes), `channel` ampliado | BR-NOT-02/09 | |
| `notification_preferences` | `(company_id, user_id, event_type, enabled)`; para cliente de portal, por vínculo | BR-NOT-08 | Eventos não desativáveis (convite, aprovação, segurança) |
| `customer_attachments` | Mesma forma de `work_order_attachments`, ligada a `customers` | US-CUS-11, BR-CUS-15 | Permissão e regra ainda não definidas |
| `report_exports` | `requested_by`, `type`, `filters` (tipado por tipo), `status`, `storage_key` (`companies/{company_id}/exports/...`), `expires_at` | US-DSH-10, BR-TEN-09 | Escopo dos relatórios |

### 9.2 Agenda: decisões que o modelo deixa em aberto

- **`appointments`/visitas.** Os documentos modelam **uma janela por ordem** (`scheduled_at` mais duração, `reschedule_count`) e preservam o passado em `work_order_status_history`/`audit_logs`. Por isso `appointments` **não é criada**. A tabela só faria sentido com uma entidade "visita" (várias por ordem, cada uma com resultado), que a BR atual não pede.
- **Conflito sob concorrência (BR-SCH-04).** Duas opções: (a) travar a linha do técnico (`SELECT ... FROM technicians ... FOR UPDATE`) e consultar sobreposição dentro da transação; (b) *exclusion constraint* `EXCLUDE USING gist (company_id WITH =, technician_id WITH =, tstzrange(scheduled_at, scheduled_end_at, '[)') WITH &&) WHERE (status IN ('scheduled','in_progress'))` (extensão `btree_gist`). A opção (b) **conflita** com o *override* de BR-SCH-06 (Owner/Admin forçam sobreposição) a menos que se acrescente uma coluna "ignorar conflito" ao predicado, o que esvazia a garantia. O desenho previsto é (a); (b) só se o override for descartado.
- **Coluna gerada de janela.** `timestamptz + interval` é `STABLE` (depende do fuso) e não pode ser coluna gerada; por isso `scheduled_end_at` é mantida pela aplicação junto de `scheduled_at` e da duração, com `CHECK (scheduled_end_at > scheduled_at)`.
- **Visibilidade por equipe** (BR-PER-04) adiciona uma condição `EXISTS` em `team_members` à Policy e às consultas de lista; índice `(company_id, technician_id)` em `team_members`.

### 9.3 versão futura: orçamentos

| Tabela | Colunas principais | Observações |
|---|---|---|
| `quotes` | `work_order_id` (FK composta), `number_seq` e `number` gerada (`ORC-AAAA-NNNNNN`, contador `quote`), `status` (`draft`, `sent`, `approved`, `rejected`, `expired`, `cancelled`), `version` (inteiro), `valid_until` (`date`), `subtotal`, `discount_type` (`fixed`, `percent`), `discount_value`, `discount_amount`, `total` (todos `numeric(12,2)`; percentuais `numeric(5,2)`), `sent_at`, `created_by` | Totais **calculados só no servidor** (BR-QUO-15) e gravados. `CHECK`: `total = subtotal - discount_amount`, `total >= 0`, `total <= 9999999999.99`, `discount_amount <= subtotal`. Índice único parcial: no máximo um `draft` ou `sent` por ordem (BR-QUO-01) |
| `quote_items` | `quote_id` (FK composta `ON DELETE CASCADE`), `position`, `description`, `quantity` `numeric(10,3) > 0`, `unit_price` `numeric(12,2) >= 0`, `discount_type`, `discount_value`, `gross_amount`, `discount_amount`, `net_amount` | Valores derivados gravados e conferidos por `CHECK` (`net = gross - discount`). Colunas geradas não podem referenciar outras geradas; repetir a expressão ou calcular na aplicação |
| `quote_approvals` | `quote_id`, `version`, `decision` (`approved`, `rejected`), `decided_by` (usuário de portal), `recorded_by` (quando registrado em nome do cliente, BR-QUO-08), `channel` (`portal`, `phone`, `email`, `in_person`, `other`), `total_at_decision`, `reason`, `justification`, `ip`, `user_agent`, `decided_at` | `UNIQUE (company_id, quote_id, version)`: a decisão é imutável e idempotente (BR-QUO-06/07). IP e user agent seguem o prazo do orçamento (BR-SEC-13). **Append-only** |
| `payments` | `quote_id`, `amount` `numeric(12,2) > 0`, `method` (`cash`, `pix`, `card`, `transfer`, `other`), `paid_at`, `note`, `recorded_by`, `voided_at`, `voided_by`, `void_reason` | Registro manual, sem dado de cartão (BR-QUO-16). "Soma não estornada <= total" por trava do orçamento. Situação de pagamento é **derivada** (BR-QUO-17), sem coluna |

**Versão do orçamento:** BR-QUO-02 diz que `sent → draft` incrementa `version`; BR-QUO-04 diz que "cada envio incrementa `version`". Os dois produzem numerações diferentes. Impacto no modelo: (A) só a coluna `version`, e o conteúdo de versões anteriores fica recuperável apenas pelo audit log; (B) tabela `quote_versions` (ou itens com `quote_version`) que congela itens e totais de cada versão enviada, necessária se o cliente precisar rever "o que eu aprovei". O ERD acima aceita A sem retrabalho e B com migração aditiva (nova tabela e FK em `quote_approvals`). `quote_approvals.version` e `total_at_decision` já bastam para provar o que foi aprovado em ambos.

**Pagamento:** `payments` (BR-QUO-16) é independente de provedor. Para recebimento online do orçamento (BR-QUO-18), acrescentam-se `provider`, `provider_payment_id` e `status` (`pending`, `succeeded`, `failed`) e relaxa-se a regra "só em orçamento aprovado e manual". BR-QUO-18 e US-BIL-02 não definem se o provedor cobre o orçamento do cliente ou só a assinatura do SaaS. Sem dado de cartão em nenhuma hipótese.

### 9.4 versão futura: plataforma comercial

Os limites e o ciclo de vida da assinatura não estão definidos em `business-rules.md` (US-BIL-03/04/05). Estrutura mínima:

| Tabela | Tenant | Colunas principais | Depende de |
|---|---|---|---|
| `plans` | **global** | `code` (único), `name`, `price` `numeric(12,2)`, `currency_code`, `billing_interval`, `provider_price_id`, `is_active` | Nomes, preços e limites indefinidos |
| `plan_limits` | global | `(plan_id, metric, limit_value)` linhas, em vez de colunas por limite | Quais limites existem (US-BIL-03); linhas para não fixar métricas agora |
| `subscriptions` | sim | `plan_id`, `status`, `provider`, `provider_customer_id`, `provider_subscription_id`, `current_period_start/end`, `trial_ends_at`, `cancel_at_period_end`, `cancelled_at`; índice único parcial: uma assinatura vigente por empresa | Regras de assinatura (status válidos, trial, cancelamento) |
| `subscription_events` | sim (nulo se o provedor não resolve a empresa) | `provider`, `provider_event_id`, `type`, `provider_occurred_at`, `payload`, `processed_at`; `UNIQUE (provider, provider_event_id)` | BR-SEC-10: um evento processado uma vez; evento fora de ordem não regride estado (comparação por `provider_occurred_at`) |
| `webhook_endpoints` | sim | `url`, `secret` (criptografado), `event_types` (tabela filha `webhook_endpoint_events`, não array), `is_active`, `created_by` | US-BIL-08: eventos publicados e payload indefinidos |
| `webhook_deliveries` | sim | `endpoint_id`, `delivery_key` (estável entre tentativas, BR-SEC-10), `event_type`, `payload`, `status`, `attempts`, `next_attempt_at`, `response_status`, `last_error`; `UNIQUE (company_id, endpoint_id, delivery_key)` | Política de retentativa de saída indefinida |

### 9.5 versão futura: retenção e anonimização

Colunas já previstas no MVP (nulas): `customers.anonymized_at`, `companies.closure_requested_at`. Jobs (usam `sf_maintenance`, em lotes e por tenant, `multi-tenancy.md` §5): purge de `audit_log_client_data` (90 dias), `notifications` (180 dias), `failed_jobs` (30 dias), `audit_logs` (5 anos), e exclusão física completa da empresa após a carência de 30 dias (inclusive objetos do storage por prefixo `companies/{company_id}/`). Inventário de dados pessoais (NFR-PRIV-01) parte da seção 10. Prazos **sem validação jurídica** (BR-SEC-12).

## 10. Dados sensíveis e retenção

Classificação: **S1** segredo (comprometimento dá acesso), **S2** dado pessoal ou sensível, **S3** dado financeiro restrito, **S4** dado de negócio interno. Retenções vêm de BR-SEC-12/13, BR-AUD-06 e BR-NOT-10, **sem validação jurídica**.

| Dado | Onde | Classe | Proteção | Em logs? | Retenção |
|---|---|---|---|---|---|
| Senha | `users.password` | S1 | Hash Argon2id do framework | Nunca | Enquanto a conta existir |
| Token de convite | e-mail; `invitations.token_hash` | S1 | Só o hash no banco | Nunca | Convite expirado ou aceito há 30 dias é apagado |
| Token de redefinição | `password_reset_tokens.token` (hash) | S1 | Hash, uso único; criado dentro do worker, fora de payload e log | Nunca (o log de acesso do Nginx redige `/reset-password/<token>`) | 1 h |
| Token de aparelho lembrado | cookie `serviceflow_remember` (`id.segredo`); `user_remember_tokens.token_hash` | S1 | Só o SHA-256 do segredo no banco; cookie cifrado, `HttpOnly`; sem rotação a cada uso | Nunca | 30 dias da emissão; linha vencida some em 7 dias |
| Sessão | Redis (ou `sessions.payload` se `database`) | S1/S2 | Cookie `HttpOnly`; payload não exibido | Nunca | Até expirar (2 h de inatividade; 12 h absolutas, ou 30 dias absolutos com "lembrar-me") |
| Chave de criptografia e do HMAC | variável de ambiente | S1 | Fora do banco e do repositório (BR-SEC-04) | Nunca | Rotação: `document_hash_version` |
| CPF/CNPJ | `customers.document_encrypted` e `document_hash` | S2 | Criptografia de aplicação mais HMAC cego; máscara por padrão; revelar exige `customers.view_sensitive` | **Nunca** (nem erro de validação, BR-SEC-04) | Enquanto o cliente existir; anonimização é evolução futura |
| Nome, e-mail, telefone do cliente e contatos | `customers`, `customer_contacts` | S2 | Acesso por permissão; Technician só via ordem (BR-PER-06) | Não | Idem |
| Endereço do cliente | `customer_addresses` | S2 | Idem | Não | Idem |
| Observações internas | `customers.internal_notes` | S2/S4 | Omitidas a Technician e Customer (BR-CUS-14) | Não | Idem |
| E-mail e nome do usuário | `users` | S2 | Acesso por junção com `company_user` | Não (apenas ids em log, NFR-OBS-03) | Conta existente |
| E-mail do destinatário | `notifications.recipient_email`, `invitations.email` | S2 | Tenant | Não | 180 dias (notificação); convite conforme BR-USR-05 |
| IP e user agent | `audit_log_client_data`, `quote_approvals` | S2 | Tabela separada, purge | Não | 90 dias; decisão de orçamento: prazo do orçamento (BR-SEC-13) |
| Custo unitário de material, preço de referência, totais | `work_order_materials`, `services`, `quotes` (evolução futura) | S3 | Omitidos da resposta sem `finance.view`; diferenças só em `restricted_changes` | Não | Com a ordem |
| Audit log | `audit_logs` | S4 (pode conter fragmentos pessoais) | Append-only; sensíveis só `changed: true` | n/a | 5 anos (BR-AUD-06) |
| Anexos (fotos, PDF) | storage `companies/{company_id}/...` | S2/S4 | Privado; entrega pelo endpoint da API com `X-Accel-Redirect` | Chave em log só como id | Com a ordem; exclusão da empresa remove o prefixo |
| `failed_jobs.payload` | `failed_jobs` | S2 | Operação apenas | Não | 30 dias |
| Chaves de idempotência | `idempotency_keys` | S4 | Tenant | Não | 24 h |

**Retenção e soft delete.** Arquivados (cliente, serviço, técnico) são mantidos enquanto referenciados por ordens (BR-SEC-12). Não há rotina de exclusão de registro arquivado sem ordens (evolução futura).

## 11. Matriz de rastreabilidade tabela → regra

| Tabela | BR | US | NFR |
|---|---|---|---|
| `companies` | BR-TEN-01/11/13/15, BR-SEC-12 | US-TEN-01, US-TEN-04 | n/a |
| `users` | BR-USR-01/07/08/09, BR-TEN-10 | US-TEN-01/02/03/11 | NFR-SEC-15 |
| `company_user` | BR-TEN-10/12, BR-USR-03/04/06, BR-PER-02 | US-TEN-07/09/10 | n/a |
| `permissions`, `roles`, `role_permissions` | BR-PER-01/02/03/11, BR-TEN-11, BR §3.2 | US-TEN-12, US-SEC-13 | NFR-SEC-03 |
| `company_counters` | BR-WO-03 | US-WO-01 | NFR-REL-03 |
| `invitations` | BR-USR-02/03/05/11, BR-NOT-01 | US-TEN-06/07/08 | n/a |
| `idempotency_keys` | BR-WO-04 | US-WO-01 | NFR-SEC-12 |
| `customers` | BR-CUS-01..06/12..14/16, BR-TEN-06, BR-PER-06/12 | US-CUS-01..04/08/09 | NFR-PRIV-02 |
| `customer_contacts` | BR-CUS-07 | US-CUS-05 | n/a |
| `customer_addresses` | BR-CUS-08 | US-CUS-06 | n/a |
| `customer_assets` | BR-CUS-10/11 | US-CUS-07 | n/a |
| `service_categories`, `services` | BR-SVC-01..05/07 | US-SVC-01..05 | n/a |
| `technicians`, `technician_specialties` | BR-TEC-01..04 | US-TEC-01..05 | n/a |
| `work_orders` | BR-WO-01/03/05/10/14/16/20..25/30..34, BR-CUS-11, BR-TEN-05 | US-WO-01/03..24/32/35 | NFR-REL-03/04, NFR-PERF-01/05 |
| `work_order_assignments` | BR-WO-21/22, BR-TEC-04, BR-PER-04 | US-WO-08/09/10, US-TEC-05 | n/a |
| `work_order_status_history` | BR-AUD-01/03/05, BR-WO-T00..T18, BR-WO-34 | US-WO-22/33 | NFR-OBS-07, NFR-MNT-01 |
| `audit_logs`, `audit_log_client_data` | BR-AUD-01..06, BR-SEC-13, BR-CUS-09 | US-WO-33/34, US-CUS-03 | NFR-OBS-07, NFR-PRIV-01 |
| `work_order_comments` | BR-WO-40/41, BR-SEC-05 | US-WO-25/26 | n/a |
| `work_order_attachments` | BR-WO-42/43, BR-SEC-03, BR-TEN-08 | US-WO-27..30, US-SEC-04 | NFR-SEC-08 |
| `work_order_materials` | BR-WO-44, BR-PER-07, BR-SEC-09 | US-WO-31 | NFR-SEC-13 |
| `notifications`, `notification_attempts` | BR-NOT-01/04/05/06/07/11/12, BR-TEN-07 | US-NOT-01/02, US-SEC-05/10 | NFR-REL-01/02 |
| `password_reset_tokens`, `failed_jobs` (e `sessions`, se `database`) | BR-USR-07/09, BR-SEC-12 | US-TEN-02/03 | NFR-REL-02 |
| `user_remember_tokens` | BR-USR-06/07/09, BR-SEC-07 | US-TEN-02, US-TEN-11 | n/a |
| versões futuras (seção 9) | BR-SCH, BR-QUO, BR-NOT-02/08/09, BR-SEC-10 | US-TEC-06/07, US-SCH, US-QUO, US-POR, US-BIL | n/a |
