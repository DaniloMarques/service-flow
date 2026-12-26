# ADR-0011: Auditoria e histórico (`audit_logs` append-only, histórico de status e dados de IP separados)

- **Status:** Aceita
- **Relacionados:** ADR-0002 (papéis de banco, RLS), ADR-0009 (IDs v7 e desempate), ADR-0010 (cursor da linha do tempo), ADR-0015 (dados sensíveis)

## Contexto

- **BR-AUD-01:** gravação **na mesma transação** do fato; falha ao gravar desfaz a mudança. **BR-AUD-02:** eventos de ordem, cliente (e, por outras fontes, usuário, convite, técnico, serviço, empresa). **BR-AUD-03:** IP e user agent em eventos de segurança. **BR-AUD-04:** registros imutáveis, sem dado sensível em claro. **BR-AUD-05:** campos financeiros só a quem tem `finance.view`. **BR-AUD-06:** retenção de 5 anos (**sem validação jurídica**). **BR-SEC-13:** IP e user agent por 90 dias. **BR-WO-21, BR-WO-31, BR-WO-41:** atribuições e comentários imutáveis; ordem fechada ou cancelada somente leitura.
- **NFR-OBS-07:** 100% das ações de BR-AUD auditadas, inclusive papel e desativação. **NFR-PRIV-01, NFR-SEC-13.**
- Ordens não são excluídas (cancelam); Dispatcher sem `finance.view` no MVP; "última gravação vence" com `field_updated` antes/depois.
- **Conflito entre requisitos:** o IP no evento (BR-AUD-03), a retenção de 90 dias (BR-SEC-13), a imutabilidade (BR-AUD-04) e os 5 anos (BR-AUD-06) não cabem no mesmo registro sem uma separação.
- **Sem eventos de autenticação por tenant no MVP**: login e falhas vão ao log estruturado por 90 dias.
- Detalhes: [`../data-model.md`](../data-model.md) §6 e §7.19.

## Opções consideradas

### Estrutura dos registros

**A. Três repositórios (BR-AUD-01):** `work_order_status_history` (uma linha por transição, tipada), `work_order_assignments` (intervalos de atribuição) e `audit_logs` (genérico, com `event_type` e `changes jsonb`). Prós: o histórico de status é tipado, tem `CHECK` dos 18 pares permitidos e alimenta o tempo de execução; `audit_logs` cobre o resto sem uma tabela por evento. Contras: a linha do tempo da ordem é a **união** de duas tabelas ordenada por `occurred_at` (desempate: status primeiro, depois `id`); mais um mecanismo para entender.

**B. Tabela única de eventos da ordem (`work_order_events`).** Prós: linha do tempo sem união. Contras: perde o tipo forte do histórico de status; contraria BR-AUD-01 (que separa os dois); reservada como alternativa se a união se mostrar cara na medição (NFR-PERF-02).

**C. Pacote de terceiros de auditoria de modelos (observadores automáticos).** Prós: menos código no início. Contras: grava tudo o que muda, sem controle do que é sensível (CPF/CNPJ, custos), sem separar o financeiro, sem garantir a mesma transação nem imutabilidade por privilégio de banco; mal alinhado ao tenant. Rejeitado.

**D. Evento assíncrono para um serviço de auditoria (fila).** Contras: viola BR-AUD-01 (mesma transação) e permite perder evento. Rejeitado.

### Imutabilidade

**M1. Só na aplicação.** Contras: um bug ou SQL cru altera registros.
**M2. Trigger `BEFORE UPDATE OR DELETE` mais privilégios do papel `sf_app` limitados a `SELECT` e `INSERT`.** Prós: o banco recusa mesmo com bug; a retenção usa o papel `sf_maintenance` (auditado). Contras: depende dos papéis de banco do ADR-0002; testes precisam do papel certo; o trigger também afeta migrations de correção (exige o papel dono).
**M3. Assinatura ou encadeamento de hash dos registros (tamper-evident).** Prós: evidência de adulteração por quem tem acesso ao banco. Contras: complexidade sem requisito; fora do escopo da v1.

### IP e user agent

**IP-A. No próprio evento.** Contras: força reter o IP por 5 anos ou violar BR-AUD-04 ao apagar em 90 dias.
**IP-B. Tabela separada `audit_log_client_data` (1:1 opcional) com purge de 90 dias** feito pelo papel de manutenção, deixando o evento íntegro. Prós: reconcilia BR-AUD-03, BR-SEC-13, BR-AUD-04 e BR-AUD-06. Contras: uma tabela e um job a mais; a única exceção à imutabilidade.

### Campos financeiros

**F-A. Filtrar por lista de chaves na saída.** Contras: depende de lista mantida; fácil esquecer um campo novo.
**F-B. Coluna separada `restricted_changes`, devolvida só com `finance.view`** (a coluna nem é selecionada para os demais). Prós: isolamento estrutural. Contras: duas colunas de mudança para ler e testar.

### Particionamento

Tabela comum no MVP; reavaliar numa versão futura com `EXPLAIN`. Particionamento por mês em `occurred_at` fica como alternativa se `audit_logs` crescer (5 anos de retenção), com a ressalva de que a purga por empresa passaria por todas as partições.

## Decisão

Consolida `data-model.md` §6:

1. **Opção A:** três repositórios. `work_order_status_history` com `transition_code` e `CHECK` dos 18 pares (uma versão futura acrescenta T19 por migração); `work_order_assignments` fecha intervalos, não apaga; `audit_logs` para todo o resto. Linha do tempo = união ordenada por `occurred_at` com desempate definido e paginação por cursor `(occurred_at, id)`.
2. **Gravação síncrona na mesma transação** do fato (BR-AUD-01); o instante é capturado uma vez por transação. A notificação (outbox) também nasce na transação; só o despacho do job é após o commit.
3. **Imutabilidade M2:** trigger de exceção em `audit_logs`, `work_order_status_history`, `notification_attempts`; limitação de colunas atualizáveis em `work_order_assignments`; `forbid_column_update()` em colunas imutáveis de `work_orders`; trigger que bloqueia `UPDATE` em ordem `closed` ou `cancelled` (exceto papel de manutenção, para anonimização). Privilégios do `sf_app` limitados a `SELECT` e `INSERT` nessas tabelas. Os privilégios seguem os papéis do ADR-0002; se um dia o RLS for abandonado, manter os triggers e usar um papel de aplicação com privilégios restritos de qualquer forma.
4. **IP e user agent: IP-B.** `audit_log_client_data` com purge de 90 dias pelo papel de manutenção; o evento permanece por 5 anos. Decisão de orçamento: IP e user agent ficam na própria `quote_approvals`, pelo prazo do orçamento (BR-SEC-13).
5. **Campos financeiros: F-B** (`restricted_changes`). `changes` guarda `campo` mapeado a `{old, new}`; campos sensíveis (CPF/CNPJ e hash, e-mail e telefone pessoais, observações internas, senha, tokens) entram só como `{"changed": true}`, por lista de negação em código e teste de arquitetura que falha se um campo novo sensível for auditado em claro.
6. **Catálogo de eventos:** adotado o catálogo de `data-model.md` §6.3, que **amplia** BR-AUD-02 (usuário, convite, técnico, serviço, empresa, cliente criado e atualizado) conforme NFR-OBS-07, US-TEN-04 e US-TEC-02, refletido em BR-AUD-02 (`business-rules.md`), incluindo `attachment_added` gravado quando o anexo fica `available`.
7. **Eventos de autenticação** ficam só em log estruturado (90 dias) no MVP, não em `audit_logs` (sem tenant). Numa versão futura pode-se decidir se algum evento de segurança vira registro auditável com `company_id` do vínculo ativo.
8. **Retenção:** 5 anos para `audit_logs` (BR-AUD-06, sem validação jurídica); purga pelo `sf_maintenance`; anonimização de cliente substitui valores pessoais mantendo o evento.
9. **Nada de pacotes de auditoria automática** (opção C).

## Consequências

**Positivas**

- Histórico imutável pelo banco, não só pela aplicação; pista confiável de quem fez o quê.
- Conciliação limpa entre IP de 90 dias e evento de 5 anos.
- Isolamento estrutural dos valores financeiros.

**Negativas**

- Linha do tempo exige união de duas tabelas e desempate; custo de consulta a medir (NFR-PERF-02).
- Triggers e privilégios dependem dos papéis de banco (ADR-0002) e complicam migrations de correção e testes.
- `audit_logs` será a maior tabela (1 a 3 linhas por transição, 5 anos).

**Riscos**

- Retenções de 5 anos, 90 dias e 180 dias **sem validação jurídica**, necessária antes de uso real.
- Campo sensível novo auditado em claro (mitigado pela lista de negação e pelo teste).
- Evento mal ordenado quando vários são gerados no mesmo microssegundo (mitigado pelo desempate e por IDs v7 em sequência).
- Papel de manutenção usado para apagar registros fora da retenção (mitigado porque os processos em execução não têm a credencial, e por teste de arquitetura, R-09).

## Referências

- BR-AUD-01 a 06, BR-SEC-13, BR-WO-21/31/41. NFR-OBS-07, NFR-PRIV-01.
- [`../data-model.md`](../data-model.md) §6; [`../multi-tenancy.md`](../multi-tenancy.md) §4.3.
