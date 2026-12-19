# ADR-0004: Uso de Redis (cache, filas, sessão, rate limit) e escolha entre Redis 8 e Valkey

- **Status:** Aceita
- **Relacionados:** ADR-0003 (sessão), ADR-0005 (filas), ADR-0008 (deploy), ADR-0002 (chaves de cache com tenant)

## Contexto

- PostgreSQL como banco; Redis para cache, filas e rate limit. O MVP depende de Redis e filas (e-mail de convite, verificação de anexos, limpezas).
- **Usos previstos:** fila (4 filas), cache do dashboard (TTL de 60 s no máximo, só se medido, NFR-PERF-10), matriz de permissões em cache curto, contadores de rate limit (BR-SEC-02), sessões (ADR-0003), travas do scheduler (`onOneServer`) e chave de `heartbeat` (NFR-REL-06).
- **Não usar Redis para:** idempotência e numeração de ordens (ficam no PostgreSQL por atomicidade com o fato); autorização entre requisições (BR-USR-06); qualquer dado que não possa ser perdido.
- **NFR-REL-11:** com Redis fora, a API devolve erro padronizado e o *readiness* acusa. **NFR-PORT-04:** serviços externos atrás de interfaces; trocar de provedor exige só configuração.
- **Licenciamento (conforme os repositórios oficiais):** Redis Open Source 8.0 em diante é tri-licenciado (RSALv2, SSPLv1 ou AGPLv3, à escolha); as linhas 7.4 a 7.8 são RSALv2 ou SSPLv1; 7.2 e anteriores são BSD. Valkey: o repositório oficial indica **BSD-3-Clause**, projeto sob LF Projects, nascido como fork do Redis antes da mudança de licença. Versões consideradas: Redis 8.12.2 e Valkey 9.2.2.
- Nada aqui é aconselhamento jurídico. Para uso como serviço separado, sem modificar o código do servidor e sem oferecê-lo a terceiros como serviço, nenhuma das três licenças do Redis 8 parece impor obrigação ao código da aplicação, mas isso não tem validação jurídica.

## Opções consideradas

### Opção A: Redis 8.x (Redis Open Source)

- Prós: referência do protocolo; documentação e suporte do Laravel mais maduros; é o nome mais conhecido do mercado; as bibliotecas `phpredis` e `predis` o suportam.
- Contras: licenciamento mais complexo (escolher entre AGPLv3, SSPLv1 e RSALv2 e entender as obrigações de cada); provedores gerenciados gratuitos podem oferecer só versões 7.x sob outras licenças; mudou de licença duas vezes.

### Opção B: Valkey 9.x

- Prós: licença permissiva (BSD-3-Clause) e governança neutra (Linux Foundation); protocolo e comandos usados pelo Laravel (listas, hashes, TTL, `SETNX`, scripts Lua dos limiters) vêm do Redis OSS; a página do Horizon na documentação do Laravel 13 menciona Valkey.
- Contras: compatibilidade com `phpredis` precisa ser coberta por teste; menos material de terceiros específico; divergência futura de recursos em relação ao Redis 8 (nenhum recurso exclusivo é necessário aqui).

### Opção C: Redis 7.2 (última linha BSD)

- Prós: licença permissiva.
- Contras: linha antiga, sem política de suporte clara; adotar versão envelhecida contraria a regra de não fixar o que já está em fim de ciclo.

### Opção D: sem Redis (drivers `database` do Laravel para fila, cache, sessão e rate limit)

- Prós: um serviço a menos; jobs na mesma transação dos dados (outbox mais simples); nenhum risco de licença; backup único.
- Contras: carga de escrita contínua no PostgreSQL (polling de jobs, limiters, sessão por requisição); sem TTL nativo; rate limit por IP em tabela é mais lento; perde o argumento de portfólio e inviabiliza o Horizon se vier a ser adotado.

## Decisão

1. **Manter Redis como serviço de fila, cache, sessão e rate limit**, com o driver `redis` do Laravel e **apenas comandos comuns do protocolo**, para permitir trocar a implementação por configuração (NFR-PORT-04). Nenhum módulo do Redis Stack nem recurso exclusivo do Redis 8.
2. **Implementação padrão: Valkey** no Compose e em qualquer alvo self-hosted. Motivo: licença permissiva, sem análise de obrigações. Redis 8 continua uma opção válida e igualmente gratuita. Fila com retentativas e `retry_after`, sessão, limiter, AOF e `phpredis` precisam de teste contra o motor escolhido.
3. **Uma instância**, **bancos lógicos separados** (fila, cache, sessão) com prefixos por aplicação e ambiente, política **`noeviction`** e persistência **AOF** ligadas. Limpar o cache só atinge o banco do cache. Se o cache crescer, separar em outra instância com `allkeys-lru`.
4. **Regras de uso:** toda chave de cache de dado de tenant começa por `t:{company_id}:` e passa por `TenantCache` (BR-TEN-09, ARQ-06); cache só com TTL, invalidação documentada e medição que o justifique; nada de CPF/CNPJ, URL pré-assinada nem autorização entre requisições em cache; idempotência e numeração no PostgreSQL.
5. **Ressalva para a versão futura:** muitos Redis gerenciados gratuitos expõem só um banco lógico e podem não oferecer AOF. Se o provedor escolhido for assim, usar prefixos por função e uma instância própria para a fila, ou rodar o Redis ou Valkey junto da aplicação.

## Consequências

**Positivas**

- Um único serviço atende quatro necessidades; custo zero.
- Troca de implementação por configuração (mesmo protocolo); licença sem ambiguidade com Valkey.
- Fila durável e cache descartável sem interferência (bancos lógicos, `noeviction`).

**Negativas**

- Mais um serviço para operar e vigiar (memória, persistência, health check).
- Com `noeviction`, memória cheia faz as escritas falharem (erro em vez de descarte). Exige monitorar uso de memória.
- Sessões e jobs dependem da persistência AOF para sobreviver a reinício; sem ela, reinício desloga todos e perde jobs não processados (os jobs críticos têm varreduras de recuperação, `async-cache-files.md` §2).

**Riscos**

- Divergência de comportamento Valkey versus Redis em recurso usado pelo Laravel (baixo; mitigado pelos testes).
- Bancos lógicos não existem em Redis Cluster nem em alguns serviços gerenciados (mitigado pelo item 5 da decisão).
- Mudança de licença futura da implementação escolhida (mitigado pelo uso do protocolo comum).

## Notas de implementação

- Versão em uso: Valkey 8.1.13 (ADR-0018), com bancos lógicos separados para sessão, fila, cache e limiter.

## Referências

- NFR-PERF-10, NFR-REL-06, NFR-REL-11, NFR-PORT-04; BR-SEC-02, BR-TEN-09.
- [`../async-cache-files.md`](../async-cache-files.md) §1 a §3; [`../multi-tenancy.md`](../multi-tenancy.md) §6.
- Fontes: https://github.com/redis/redis (README, licença), https://github.com/valkey-io/valkey (licença BSD-3-Clause, LF Projects), https://laravel.com/docs/13.x/horizon.
