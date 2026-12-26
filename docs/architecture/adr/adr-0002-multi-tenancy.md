# ADR-0002: Estratégia multi-tenant (banco compartilhado, `company_id`, FKs compostas e RLS)

- **Status:** Aceita
- **Relacionados:** ADR-0003 (sessão e vínculo ativo), ADR-0004 (cache), ADR-0005 (jobs), ADR-0006 (storage), ADR-0008 (deploy e pooler), ADR-0009 (IDs), ADR-0011 (auditoria)

## Contexto

Regra crítica (BR-TEN-01 a BR-TEN-16): nenhuma consulta, endpoint, job, exportação, arquivo, cache ou relatório pode expor dados de outra empresa. O ponto de partida é um banco compartilhado com coluna `company_id`, e os escopos globais ajudam, mas não devem ser a única barreira de segurança.

Requisitos:

- Banco compartilhado mais `company_id`, escopo global **e** Policies **e** testes de isolamento; chaves compostas com `company_id`; sem pacotes de terceiros de tenancy salvo justificativa.
- Identidade global (`users` com e-mail único) e vínculos N:N em `company_user`; `users` fica fora do escopo de tenant.
- **BR-TEN-02/03/04/05/07/08/09/14/15/16:** tenant vem só do contexto autenticado; Policy independente do escopo; recurso alheio dá 404; FKs impedem referência cruzada; jobs, arquivos e cache com tenant; sem super-admin; migrations de dados percorrem todos os tenants; testes de isolamento obrigatórios.
- **NFR-SEC-01/02/03, NFR-PERF-08/10;** NFR-REL-10 (migrations não destrutivas).
- Custo zero, um servidor pequeno, Docker Compose, sem pooler externo no MVP.

Detalhes completos em [`../multi-tenancy.md`](../multi-tenancy.md); este ADR registra a escolha e o custo-benefício do RLS.

## Opções consideradas

### Opção A: banco compartilhado, `company_id`, escopo global + Policies + FKs compostas + testes (sem RLS)

- Prós: o mais simples; sem papéis de banco extras; sem contexto de sessão no banco; funciona com qualquer pooler e qualquer PostgreSQL gerenciado; menos coisas para depurar ("consulta vazia" nunca é culpa do banco).
- Contras: o isolamento de consultas depende de a aplicação passar sempre pelo escopo. Os pontos cegos são SQL cru, `DB::table`, `withoutGlobalScopes()`, agregações de relatório e *query objects* escritos à mão; só teste de arquitetura os cobre. Um erro futuro de quem escreve a próxima consulta pode vazar dados sem que o banco proteja.

### Opção B: Opção A mais RLS em todas as tabelas de tenant (adotada)

Uma política por tabela (`company_id = app.company_id`, `USING` e `WITH CHECK`), `FORCE ROW LEVEL SECURITY`, aplicação conectada com papel sem `BYPASSRLS` e que não é dono das tabelas; contexto gravado com `set_config` ao criar o `TenantContext`.

- Prós: o banco recusa o que a aplicação esquecer de filtrar, inclusive SQL cru e relatórios; falha fechado (sem contexto, zero linhas); evidência forte de isolamento; o custo cresce com o número de tabelas, então instalar cedo é barato e instalar depois é caro.
- Contras (reais):
  - **Papéis de banco:** `sf_owner` (migrations), `sf_app` (aplicação) e `sf_maintenance` (dono das funções de limpeza entre empresas, com `BYPASSRLS`). Exige que o PostgreSQL de produção permita criar papéis e atribuir privilégios (a conferir no provedor escolhido, ADR-0008).
  - **Ciclo do contexto:** `RESET` no início e no fim de cada requisição e job; worker é processo longo, então um erro aqui vaza tenant entre jobs (mitigado por teste ISO-43).
  - **Incompatível com pooler em modo transação** (por exemplo PgBouncer ou um pooler obrigatório de provedor gerenciado) enquanto o contexto usar `set_config(..., false)`; exigiria `SET LOCAL` dentro de transação em toda operação (risco R-16).
  - **Testes** precisam rodar como `sf_app`, não como superusuário, senão o RLS não é exercitado.
  - **Desempenho:** a condição extra usa `company_id` (coluna inicial de todos os índices), mas pode afetar o uso de índice `pg_trgm` por causa de operadores não *leakproof*; ver as notas de implementação (R-15).
  - **Não resolve** permissão dentro do tenant (papel, "próprias"), referência cruzada (a FK ignora o RLS, por isso a FK composta continua necessária) nem a tabela global `users` (risco residual R-07).
  - Manutenção pequena por tabela nova, verificada por teste ARQ-03.

### Opção C: schema por tenant

- Prós: isolamento por permissão de schema; restauração por tenant mais fácil.
- Contras: migrations rodam N vezes; `search_path` por requisição; identidade global com vínculos N:N obriga um schema público compartilhado e complica FKs; consultas entre tenants (manutenção, métricas) ficam difíceis; escala mal para muitos tenants pequenos.

### Opção D: banco por tenant

- Prós: isolamento máximo; restauração e exclusão de um tenant triviais.
- Contras: inviável em um servidor pequeno e sem custo (uma conexão, um backup e uma migration por tenant); identidade global e catálogo `permissions` exigem banco central; sem FKs entre bancos.

## Decisão

1. **Adotar o modelo base:** banco compartilhado, schema único, `company_id NOT NULL` em toda tabela de tenant, FKs compostas `(company_id, id)`, unicidades sempre com `company_id`, escopo global (`BelongsToTenant`), Policies que conferem o tenant do recurso, `TenantContext` como única fonte do tenant, testes de isolamento ISO-* e de arquitetura ARQ-* bloqueantes no CI.
2. **Adotar RLS como defesa em profundidade desde o MVP**, com política única por tabela de tenant e os três papéis de banco (`sf_owner`, `sf_app`, `sf_maintenance`). O escopo global continua existindo: o RLS é a rede de segurança, não o mecanismo principal. A decisão é honesta quanto ao ganho: o requisito de isolamento já é atendido pela Opção A com testes; o RLS acrescenta uma garantia do banco contra erro futuro e contra consulta crua, ao custo descrito acima.
3. **Critério de saída:** o RLS depende de (a) papéis e `FORCE RLS` funcionando no PostgreSQL alvo, inclusive no provedor de produção (ADR-0008); (b) nenhum pooler em modo transação no caminho; (c) desempenho aceitável dos índices de busca (`pg_trgm`). Se o provedor ou o pooler impedir, **recuar para a Opção A**, tornando os testes ARQ-05 (SQL cru fora de classes listadas) obrigatórios em vez de complementares e retirando ISO-33 a ISO-40 e ARQ-03 da lista. A migração de A para B é possível depois (a política é um `ALTER TABLE`), mas cara, porque exige o ciclo de contexto em toda entrada.
4. **Sem super-admin da plataforma** (BR-TEN-14): suporte por acesso à infraestrutura, com papel `sf_maintenance` ou `sf_owner`, fora da aplicação.
5. **Fluxos sem tenant** (cadastro de empresa, login, aceite de convite, redefinição de senha, webhooks de versão futura, manutenção) convivem com o RLS conforme `multi-tenancy.md` §4.4. A **redefinição de senha** é a **exceção explícita** à regra de `company_id` obrigatório nos jobs: a conta é global e o job fica numa lista fechada de classes "sem tenant" (`multi-tenancy.md` §5.2 e `async-cache-files.md` §1.2).
6. **Caminho de saída:** como toda tabela de tenant tem `company_id`, um tenant grande pode ser extraído para outro banco por exportação filtrada. Restaurar uma empresa isolada de um backup não é suportado na v1 (R-12).

## Consequências

**Positivas**

- Isolamento em quatro camadas independentes: escopo, Policy, FK composta e RLS, cada uma com teste próprio.
- Falha fechada em todas as camadas (sem contexto, sem linhas ou exceção).
- Argumento forte de portfólio para segurança multi-tenant.

**Negativas**

- Complexidade operacional: três papéis, scripts de criação no Compose, helper `Schema::createTenantTable(...)`.
- Depuração mais difícil quando o contexto falta.
- Restrição de infraestrutura: PostgreSQL com papéis e sem pooler em modo transação.
- Procedimentos manuais de suporte (sem painel).

**Riscos**

- Vazamento de contexto em conexão reaproveitada (R-02). Mitigação: `RESET` em início e fim, teste ISO-43.
- Aplicação conectada com papel privilegiado anula o RLS (R-08). Mitigação: ISO-39 e script de papéis.
- Papel de manutenção é acesso transversal por natureza (R-09). Mitigação: a credencial não existe nos processos em execução, e o acesso passa só por funções `SECURITY DEFINER` de escopo fixo.
- Introdução tardia de pooler quebra o contexto (R-16). Mitigação: documentar em ADR-0008 e migrar para `SET LOCAL` antes de adotar pooler.

## Notas de implementação

- Papéis `sf_owner`, `sf_app` e `sf_maintenance` criados no Compose; RLS com `FORCE` nas tabelas de tenant. As credenciais de execução (`api`, `queue`, `scheduler`) usam só o `sf_app`.
- Como o `FORCE` vale também para o dono das tabelas, os fluxos que precisam ler antes de haver tenant (por exemplo o aceite de convite) usam funções `SECURITY DEFINER` pertencentes ao `sf_maintenance`.
- A tabela global `user_remember_tokens` (ADR-0003) fica fora do RLS.
- Sob RLS, o índice trigrama (`pg_trgm`) da busca de clientes não é usado pelo planejador; a busca filtra por `company_id` e é aceitável no volume de referência.

## Referências

- BR-TEN-01 a 16. NFR-SEC-01/02/03.
- [`../multi-tenancy.md`](../multi-tenancy.md) §2 a §4; [`../data-model.md`](../data-model.md) §1.5.
- PostgreSQL: documentação oficial de Row Security Policies.
