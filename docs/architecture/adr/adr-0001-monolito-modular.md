# ADR-0001: Monólito modular em vez de microserviços

- **Status:** Aceita
- **Relacionados:** ADR-0014 (estrutura de módulos), ADR-0005 (processamento assíncrono), ADR-0008 (deploy), ADR-0013 (frontend)

## Contexto

O ServiceFlow é um SaaS B2B multiempresa de gestão de ordens de serviço em campo, desenvolvido por uma pessoa, como projeto de portfólio, com custo zero ("não escolher serviços pagos sem necessidade").

Requisitos que condicionam a escolha:

- **Forma do sistema:** monólito modular, Laravel (API REST `/api/v1`) mais Next.js (TypeScript), sem microserviços: "não dividir em microserviços apenas para tornar o diagrama mais sofisticado".
- **Transações atômicas entre domínios:** criar ordem incrementa o contador da empresa, grava a ordem, o histórico, o `audit_logs` e a chave de idempotência na mesma transação (BR-WO-03, BR-AUD-01, NFR-REL-03). A atribuição escreve `work_order_assignments` e `work_orders.technician_id` juntas (`data-model.md` §5.6). Esses invariantes exigem uma única transação de banco.
- **Isolamento entre empresas** é imposto por FKs compostas, índices únicos com `company_id` e RLS num único banco (ADR-0002). Dividir o banco por serviço tornaria essas garantias impossíveis.
- **Operação por uma pessoa:** NFR-DEP-07 e NFR-PORT-01 pedem ambiente reproduzível com Docker Compose, sem passos manuais proíbe Kubernetes "apenas para demonstrar conhecimento".
- **Escala alvo:** DEMO-M, cerca de 20 mil ordens, 10 usuários virtuais. Sem requisito de escala independente por módulo, sem alta disponibilidade na v1.
- O projeto pede organização por domínio no backend e por funcionalidade no frontend.

## Opções consideradas

### Opção A: monólito modular (Laravel API + Next.js), um banco, mesma imagem para API, worker e scheduler

- Prós: transações locais em vez de sagas; um banco, um backup, um esquema de migrations; custo e operação mínimos; módulos com fronteiras explícitas permitem extrair um serviço depois se houver motivo medido; mesma imagem para `api`, `worker` e `scheduler` (`system-design.md` §2).
- Contras: as fronteiras entre módulos dependem de disciplina e de teste automático (não são impostas pela rede); um defeito de memória ou lentidão na API pode afetar todos os módulos; deploy único do backend (sem escalar só um módulo); acoplamento ao Laravel.

### Opção B: microserviços (por exemplo Identity, Work Orders, Notifications, Billing)

- Prós: escala e deploy independentes; fronteira imposta pela rede; demonstra um padrão popular.
- Contras: transações distribuídas ou consistência eventual onde hoje há uma transação (numeração sem lacunas, histórico atômico); multi-tenancy em vários bancos perde FKs compostas e RLS; observabilidade, autenticação entre serviços, versionamento de contratos e CI multiplicam o trabalho; custo de infraestrutura contraria "nada pago"; sem requisito que justifique.

### Opção C: monólito único Laravel com front acoplado (Inertia ou Livewire), sem Next.js

- Prós: um só deploy e uma só linguagem; sessão e CSRF triviais (mesma aplicação); menos configuração de cookie.
- Contras: abre mão de Next.js com TypeScript e de uma API REST documentada em OpenAPI; o portfólio perde a demonstração do contrato API e do frontend separado; a base visual (Radix/shadcn) é React.

### Opção D: monólito modular distribuído em pacotes Composer internos por módulo

- Prós: fronteira de dependência imposta pelo Composer (um módulo só vê o que declara).
- Contras: complexidade de repositório e versionamento sem ganho para uma equipe de uma pessoa; migrations e service providers por pacote; dificulta refatorar fronteiras no início, quando ainda mudam. Pode ser reavaliada se a fronteira por pastas erodir (ADR-0014).

## Decisão

Adotar a **Opção A**: um monólito modular no backend (Laravel, módulos por domínio), um frontend Next.js separado, PostgreSQL único, Redis, storage S3-compatível. Container `worker` e `scheduler` usam a mesma imagem da API (comando diferente). Fronteiras entre módulos verificadas por teste de arquitetura (ADR-0014, NFR-MNT-10). Nenhum microserviço no MVP nem nas versões futuras; se algum dia houver extração, ela exigirá um novo ADR com medição que a justifique.

"Monólito" aqui descreve o backend: o Next.js é um processo separado, fora do código Laravel, e comunica-se por HTTP com a API.

## Consequências

**Positivas**

- Transações de banco cobrem os invariantes críticos (numeração sem lacunas, histórico atômico, idempotência).
- Um banco com FKs compostas e RLS (ADR-0002) mantém o isolamento verificável.
- Ambiente local com poucos containers: `proxy`, `web`, `api`, `worker`, `scheduler`, `postgres`, `redis`, storage, `mailpit`.
- Reversível: como as ações de domínio são classes por caso de uso e os módulos se falam por Actions e contratos, extrair um módulo é possível sem reescrever o modelo.

**Negativas**

- Sem escala independente: o gargalo de um módulo (por exemplo um relatório pesado de versão futura) divide recursos com os demais. Mitigação: trabalho pesado em filas (NFR-PERF-09) e limites por tenant (`multi-tenancy.md` §5.1).
- A integridade das fronteiras depende de teste de arquitetura.
- Duas bases de código (API e web) com contrato por OpenAPI: risco de divergência de contrato (NFR-MNT-09 exige teste de contrato).

**Riscos**

- Erosão de fronteiras (módulos escrevendo nos Models uns dos outros). Mitigação: ADR-0014 e teste de arquitetura no CI.
- "Big ball of mud" se as regras de workflow vazarem para controllers. Mitigação: uma Action por caso de uso (`system-design.md` §3.2).

## Referências

- NFR-MNT-10, NFR-DEP-07, NFR-PORT-01.
- [`../system-design.md`](../system-design.md) §2 e §3.
