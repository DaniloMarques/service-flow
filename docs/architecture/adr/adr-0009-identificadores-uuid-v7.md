# ADR-0009: Identificadores (UUID v7 ou bigint)

- **Status:** Aceita
- **Relacionados:** ADR-0002 (FKs compostas), ADR-0006 (chave do storage), ADR-0010 (API e paginação), ADR-0011 (auditoria), ADR-0012 (versões)

## Contexto

- IDs não devem permitir enumeração fácil nem revelar volume; a defesa de verdade é o escopo de tenant, não o sigilo do ID (BR-TEN-04: recurso de outra empresa dá 404).
- O número legível `OS-AAAA-NNNNNN` é separado do ID técnico, sequencial por empresa e imutável. O ID não precisa ser legível.
- **BR-TEN-05:** toda FK entre tabelas de tenant é composta `(company_id, id)`, então o tamanho da chave se repete em cada índice e FK.
- **Fluxos que precisam do ID antes do `INSERT`:** chave de storage (`.../attachments/{uuid}`, ADR-0006), URL pré-assinada, idempotência, jobs com `company_id` (ADR-0005), contexto de tenant do cadastro de empresa (`multi-tenancy.md` §4.4).
- **Exceções já definidas** (`data-model.md` §1.1): `permissions.code`, `failed_jobs`, `password_reset_tokens.email`, `company_counters (company_id, name)`, `company_user (company_id, user_id)`.
- Volume de referência: DEMO-M, cerca de 20 mil ordens; o custo de índice é irrelevante nessa escala.

## Opções consideradas

### Opção A: `uuid` versão 7 em todas as tabelas de domínio

- Prós: não adivinhável e sem contador global (não revela volume entre tenants); ordenável no tempo, com boa localidade de índice (UUID v4 seria ruim); tipo nativo `uuid` do PostgreSQL (16 bytes); gerável na aplicação antes do `INSERT` (idempotência, jobs, storage); suporte do Laravel por `HasUuids` e colunas `uuid`.
- Contras: índices e FKs compostas cerca de 50% maiores que `bigint` (par `(company_id, id)` de 32 bytes contra 24); o prefixo temporal **revela o instante de criação** do registro a quem vê o ID (informação de baixo risco aqui, mas existe); duas gerações no mesmo milissegundo não são estritamente ordenadas entre processos (a paginação por cursor precisa de desempate); depuração e leitura manual mais difíceis.

### Opção B: `bigint` identity

- Prós: menor e mais rápido; legível; ordenação estrita.
- Contras: sequencial e enumerável; contador global revela quantas ordens a plataforma tem; a geração depende do banco (não dá para criar o ID antes do `INSERT`); o IDOR passa a depender só do escopo (ainda é a defesa correta, mas sem defesa extra).

### Opção C: `bigint` interno mais UUID público

- Prós: eficiência interna e ID público opaco.
- Contras: duas chaves em toda tabela; risco de vazar a chave interna; mais joins mentais e mapeamentos; FKs compostas ainda mais complexas. Rejeitada em `data-model.md` §1.1.

### Opção D: ULID

- Prós: ordenável e opaco. Contras: sem tipo nativo no PostgreSQL (`char(26)` ou conversão); menos usado no ecossistema Laravel; sem vantagem sobre o UUID v7, que tem tipo nativo.

### Opção E: UUID v4

- Contras: aleatório, fragmenta índices B-tree, pior desempenho de escrita; sem vantagem. Rejeitada.

## Decisão

Opção A: `uuid` versão 7 como chave primária de todas as tabelas de domínio, **gerado pela aplicação** (`HasUuids`); as chaves primárias também declaram `DEFAULT uuidv7()` no PostgreSQL 18, para inserções fora da aplicação. Nenhum `bigint` autoincremento é exposto ao cliente.

Regras:

- O número legível da ordem (`OS-AAAA-NNNNNN`) continua sendo o identificador de negócio para o usuário; o ID técnico aparece só em rotas e payloads da API.
- Ordenar por **`number_seq`** quando a ordem for de negócio, nunca pela string do número nem pelo UUID.
- Paginação por cursor usa o par `(campo de ordenação, id)` com o `id` como desempate (ADR-0010).
- Autorização nunca usa o ID como segredo: toda leitura passa por escopo de tenant e Policy (ADR-0002).
- Exceções com chave natural ou fixa: as listadas em `data-model.md` §1.1.
- Colunas de ID em testes usam fábricas que geram v7 válidos; o ID da empresa do cadastro é gerado em memória antes do `INSERT` (ADR-0002).

## Consequências

**Positivas**

- Sem enumeração por contador e sem vazamento de volume entre empresas.
- ID gerável antes da gravação; simplifica idempotência, jobs, storage e o cadastro atômico de empresa.
- Boa localidade de índice e tipo nativo.

**Negativas**

- Índices e FKs maiores (aceito para o volume de referência).
- O ID revela o instante de criação do registro; quem precisar esconder isso não deve expor o ID (hoje nenhum requisito pede).
- Menos legível em depuração.

**Riscos**

- Versão do PostgreSQL ou do Laravel sem geração de v7 (mitigado: geração na aplicação com biblioteca; coberta por teste, ADR-0018).
- Colisão ou desempate de cursor mal tratado (mitigado por teste de paginação com IDs gerados no mesmo milissegundo).

## Referências

- BR-TEN-04, BR-TEN-05, BR-WO-03.
- [`../data-model.md`](../data-model.md) §1.1.
