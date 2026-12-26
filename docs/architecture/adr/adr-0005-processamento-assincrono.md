# ADR-0005: Processamento assíncrono (filas, jobs idempotentes, retentativas, Horizon)

- **Status:** Aceita
- **Relacionados:** ADR-0002 (jobs e tenant), ADR-0004 (Redis), ADR-0006 (verificação de anexos), ADR-0017 (observabilidade)

## Contexto

- O MVP depende de Redis e filas para e-mail de convite e redefinição de senha, verificação de anexos e jobs de manutenção. A notificação de mudança de status e as demais notificações são evolução futura.
- **NFR-PERF-09:** ação que envia e-mail ou verifica arquivo usa fila; a resposta HTTP não aguarda. **NFR-REL-01/02/11:** retentativas limitadas, `failed_jobs`, degradação controlada quando o provedor de e-mail cai.
- **BR-NOT-04/05/06/07/12, BR-SEC-08, BR-TEN-07, BR-WO-33:** outbox na mesma transação do fato; ciclo de vida da notificação; até 5 retentativas com *backoff* exponencial e *jitter*; `dedup_key`; job sem `company_id` falha; nenhum job altera `work_orders.status`.
- **Semântica de entrega:** filas com Redis entregam **pelo menos uma vez**. "Exatamente uma vez" não existe; o desenho precisa ser idempotente por estado (BR-SEC-08).
- **Limite de risco conhecido (BR-NOT-07):** se o processo cair entre "enviar o e-mail" e "marcar `sent`", pode haver e-mail duplicado.
- Detalhes: [`../async-cache-files.md`](../async-cache-files.md) §1; [`../sequences.md`](../sequences.md) §4.

## Opções consideradas

### Motor da fila

**A. Fila Redis do Laravel (`queue:work`).** Prós: já na stack (ADR-0004); baixa latência; suporta retentativas, *backoff*, `failed_jobs`, filas nomeadas e prioridade por ordem de consumo. Contras: entrega *at-least-once*; perda possível entre commit e despacho (coberta por varredura); depende da persistência do Redis.

**B. Fila no banco (driver `database`).** Prós: despacho na mesma transação (dispensa a varredura entre commit e despacho); sem Redis para jobs. Contras: polling constante no PostgreSQL; contenção entre workers; não escala bem com muitos jobs.

**C. Broker externo (SQS, RabbitMQ, etc.).** Prós: recursos de mensageria. Contras: serviço extra, possível custo e operação; sem requisito que justifique (volume do MVP é de dezenas de e-mails por hora).

### Supervisão e painel

**H1. `queue:work` simples (um processo `worker` no Compose, reinicialização pelo Compose).** Prós: nenhum pacote a mais; superfície de ataque menor; sem painel que mostre payloads. Contras: sem painel de métricas; acompanhamento por contagem de `failed_jobs`, tamanho das filas e logs; precisa de `queue:restart` a cada deploy.

**H2. Laravel Horizon.** Pacote oficial gratuito, exige Redis (documentação do Horizon 13.x: "Horizon requires Redis"). Prós: painel de vazão, tempo de execução e falhas; balanceamento automático de processos por fila; tags; métricas com `horizon:snapshot`; configuração em código. Contras: o painel exibe jobs de **todas as empresas** (payloads com `company_id` e ids), o que pede uma restrição de acesso muito restrito e tensiona BR-TEN-14 (sem acesso transversal por usuário); os metadados ocupam memória do Redis (política `noeviction`); troca `queue:work` por um supervisor próprio; mais um componente a manter atualizado; benefício pequeno com um único worker.

**H3. Painel próprio mínimo.** Contras: trabalho sem valor para o MVP; descartado.

## Decisão

1. **Fila Redis (A)** com quatro filas nomeadas e **um worker** no MVP, consumo em ordem `notifications`, `files`, `default`, `maintenance`. Jobs de manutenção e varreduras vêm do scheduler (uma instância, `php artisan schedule:work` no container `scheduler`, que dispara as tarefas a cada minuto).

   | Fila | Jobs (MVP) | Tentativas | Backoff | Timeout |
   |---|---|---|---|---|
   | `notifications` | `SendInvitationEmail`, `SendPasswordResetMail` | 5 | cerca de 1 min, 5 min, 30 min, 2 h, 6 h, com *jitter* (BR-NOT-06) | 30 s |
   | `files` | `VerifyAttachment` | 3 | 30 s, 2 min, 10 min (NFR-REL-01) | 60 s |
   | `default` | jobs de domínio futuros | 3 | crescente | 60 s |
   | `maintenance` | limpezas e varreduras | 3 | crescente | 300 s |

   O tempo de reserva (`retry_after`) deve ser maior que o maior timeout (300 s mais folga), senão o job é entregue duas vezes enquanto ainda roda.
2. **Regras de todo job** (BR-SEC-08, BR-TEN-07): `company_id` obrigatório no despacho e no construtor; contexto de tenant restaurado e limpo em `try/finally` por *job middleware*; **sem `SerializesModels`** em jobs de tenant (ids no payload, relê dentro do contexto); despacho `afterCommit`; idempotente por **estado** (reler a linha, `UPDATE ... WHERE status IN (...)` condicional); `request_id` de origem no payload; erro permanente (endereço inválido, assinatura de arquivo inválida) não retenta; nenhum job muda `work_orders.status`.
3. **Outbox na mesma transação** para notificações (`notifications` com `dedup_key` único por `(company_id, dedup_key)`); a varredura que fecharia a janela entre commit e despacho é evolução futura (`async-cache-files.md` §2). Reenvio de convite gera novo token (o token em claro não é recuperável).
4. **Token de convite** viaja só no payload cifrado do job, nunca no log nem na linha `notifications`. O payload do job é cifrado.
5. **Idempotência e numeração no PostgreSQL**, nunca no Redis.
6. **Horizon: não adotar no MVP (H1).** Reavaliar numa versão futura junto de NFR-OBS-05 (métricas): se for adotado, o painel fica restrito à rede interna ou a uma permissão de operador sem exposição pública, e a memória do Redis é dimensionada para os metadados. O acompanhamento do MVP é por contagem de `failed_jobs`, tamanho das filas, `heartbeat` e logs.
7. **Retentativa manual** por `queue:retry` (seguro porque os jobs são idempotentes); poda de `failed_jobs` com mais de 30 dias.

## Consequências

**Positivas**

- Pipeline único para e-mail, anexos e manutenção; versões futuras reaproveitam o mesmo (lembretes, notificações de status).
- Falha de provedor de e-mail não bloqueia a operação (NFR-REL-11).
- Sem painel público de jobs: menor superfície de dados entre tenants.

**Negativas**

- Sem painel visual de filas no MVP; diagnóstico por comandos e logs.
- Risco residual aceito de e-mail duplicado na janela entre envio e marcação `sent` (BR-NOT-07).
- Um worker: sem paralelismo; jobs lentos atrasam os demais (revisar numa versão futura).
- `failed_jobs` guarda payload por até 30 dias (inclui o token cifrado do convite).

**Riscos**

- Job sem contexto ou com entidade de outro tenant (R-04): mitigado por `TenantAwareJob`, ISO-41/42/43 e ARQ-07.
- Job duplicado por `retry_after` curto: mitigado pela regra do item 1.
- Perda de jobs com reinício do Redis sem AOF: mitigado por AOF (ADR-0004) e varreduras.
- Fila única por tipo pode fazer um tenant atrapalhar os outros numa versão futura: limite por tenant (`RateLimited` ou `WithoutOverlapping` com chave `t:{company_id}:`).

## Referências

- BR-NOT-01/04/05/06/07/11/12, BR-SEC-08, BR-TEN-07, BR-WO-33. NFR-PERF-09, NFR-REL-01/02/11, NFR-OBS-05.
- [`../async-cache-files.md`](../async-cache-files.md); [`../multi-tenancy.md`](../multi-tenancy.md) §5; [`../sequences.md`](../sequences.md) §4.
- Documentação do Horizon 13.x: https://laravel.com/docs/13.x/horizon.
