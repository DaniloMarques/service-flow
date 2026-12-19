# ADR-0017: Observabilidade (logs estruturados, `request_id`, health checks) e error tracking adiado

- **Status:** Aceita
- **Relacionados:** ADR-0003 (401 e 429), ADR-0005 (jobs), ADR-0008 (health check pós-deploy), ADR-0010 (`request_id` no erro), ADR-0015 (redação)

## Contexto

- Logs estruturados, métricas, error tracking e health checks. A ferramenta de error tracking é evolução futura (Sentry plano gratuito ou alternativa), com logging estruturado como alternativa; **NFR-OBS-06:** se não houver opção dentro do orçamento, documentar a limitação.
- **NFR-OBS-01 a 05, NFR-OBS-07:** logs JSON com instante UTC, nível, mensagem e `request_id`; mesmo ID em `X-Request-Id` e no corpo de erro; sem e-mail, nome ou dado pessoal (apenas ids); redação de `password`, `token`, documento, `authorization` e cookies; produção em `info` ou acima; métricas de latência, 5xx, filas e `failed_jobs` numa versão futura.
- **NFR-REL-06:** health checks (processo vivo, banco, Redis, storage, worker e scheduler), queda detectável em até 30 s (alvo). **BR-SEC-04, BR-SEC-12:** sem dado sensível em log; logs retidos por 90 dias (sem validação jurídica).
- Detalhes: [`../async-cache-files.md`](../async-cache-files.md) §6.

## Opções consideradas

### Logs

**L-A. JSON em stdout, coletado pelo Docker ou pela plataforma.** Prós: simples, portátil, sem agente no MVP. Contras: busca e retenção dependem do coletor escolhido numa versão futura.
**L-B. Arquivos em disco com rotação.** Contras: mais operação; menos compatível com containers.
**L-C. Serviço externo de logs desde o MVP.** Contras: custo potencial e dado saindo do ambiente; sem requisito no MVP.

### Error tracking (decisão adiada)

**T-A. Sentry (plano gratuito).** Prós: referência de mercado; SDKs para Laravel e Next.js. Contras: plano gratuito com limites; envia dados a terceiro (exige as mesmas redações e atenção a dado pessoal).
**T-B. Alternativa de código aberto compatível com o SDK, auto-hospedada.** Prós: sem envio a terceiro; custo em operação própria. Contras: mais um serviço para manter.
**T-C. Só logs estruturados mais `failed_jobs`.** Prós: custo zero, já cobre o MVP. Contras: sem agrupamento de erros nem alertas.

### Health checks

**H-A. Dois endpoints:** `live` (processo vivo) e `ready` (dependências), com detalhe só autenticado ou em rede interna. **H-B. Um endpoint único.** Contras: mistura vida e prontidão; reinícios desnecessários quando uma dependência cai.

## Decisão

1. **Logs: L-A.** JSON em stdout com `timestamp` UTC, `level`, `message`, `request_id`, `env`; contexto por middleware com `company_id` e `user_id` (apenas ids, nunca e-mail ou nome); em jobs, nome, `job_id`, tentativa e `request_id` de origem. Redação no logger de `password`, `token`, `document`, `authorization`, cookies e do corpo de requisições de autenticação; teste que provoca erro 500 com payload sensível e confere o log. 5xx como `error`; 4xx esperados não são `error`.
2. **`request_id`:** aceito do proxy quando válido, senão gerado pela API; devolvido em `X-Request-Id` e no corpo dos erros (ADR-0010); repassado nas chamadas do servidor do Next e nos jobs.
3. **Health checks: H-A.** `GET /api/health/live` (público, resposta mínima) e `GET /api/health/ready` (banco, Redis, storage, worker via chave de `heartbeat` com TTL de 3 min gravada pelo scheduler, e scheduler; `200` ou `503` com resumo; detalhe só autenticado ou em rede interna). Sem versões, hosts nem mensagens de erro no público. Usados pelo Compose e pelo CD (ADR-0008).
4. **Error tracking:** **evolução futura**. Até lá, logs estruturados mais `failed_jobs` e contagem de filas. Numa versão futura, avaliar T-A e T-B atrás de uma interface fina e com as mesmas regras de redação; se nenhuma opção couber no orçamento, adotar T-C e documentar a limitação (NFR-OBS-06).
5. **Métricas:** latência por rota (p50 e p95), taxa de 5xx, tamanho das filas e `failed_jobs`, saúde do banco e do Redis; ferramenta a escolher sem custo obrigatório (painel do framework, exportador de métricas ou métricas derivadas dos logs). Horizon só se adotado numa versão futura (ADR-0005).
6. **Retenção de logs** de 90 dias sem dado sensível (sem validação jurídica).

## Consequências

**Positivas**

- Rastreabilidade ponta a ponta por `request_id`; suporte e depuração sem dado pessoal em log.
- Custo zero no MVP; troca de ferramenta de error tracking sem mudar o código de domínio.

**Negativas**

- Sem agrupamento de erros nem alertas enquanto não houver ferramenta de error tracking.
- Busca e retenção de logs dependem do provedor.
- Dois endpoints de saúde para manter e proteger.

**Riscos**

- Dado sensível vazar em log por campo novo não coberto pela redação (mitigado por lista de negação e teste).
- Endpoint `ready` expor detalhe de infraestrutura (mitigado por restrição de acesso).

## Referências

- NFR-OBS-01 a 07, NFR-REL-06, NFR-REL-11. BR-SEC-04, BR-SEC-12.
- [`../async-cache-files.md`](../async-cache-files.md) §6; [`../system-design.md`](../system-design.md) §2.1.
