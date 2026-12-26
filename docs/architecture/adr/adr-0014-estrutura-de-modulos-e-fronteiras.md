# ADR-0014: Estrutura de módulos do backend e regras de dependência entre módulos

- **Status:** Aceita
- **Relacionados:** ADR-0001 (monólito modular), ADR-0002 (tenant), ADR-0007 (testes de arquitetura), ADR-0013 (fronteiras do frontend)

## Contexto

- Organizar por domínio ou módulo, sem abstrações desnecessárias; domínios previstos: Identity, Tenancy, Customers, Catalog, Workforce, WorkOrders, Scheduling, Quotes, Notifications, Reporting, Billing, Audit; usar Actions e Services, Policies, Form Requests, Resources, Events e Jobs quando agregarem clareza; evitar classes genéricas sem responsabilidade clara.
- **NFR-MNT-10:** regras de dependência entre módulos verificadas por teste de arquitetura; "módulos só dependem de interfaces públicas dos demais"; a regra exata (por exemplo se Controllers acessam Eloquent diretamente) é definida neste ADR.
- **`system-design.md` §3:** grafo de dependências (Tenancy e Audit como fundação; WorkOrders depende de Customers, Catalog e Workforce; Notifications e Reporting nos extremos); chamadas entre módulos; Scheduling, Quotes e Billing só em versões futuras (no MVP o agendamento é `scheduled_at` dentro de WorkOrders).
- **Multi-tenancy:** o `TenantContext`, `BelongsToTenant`, `TenantAwareJob`, `TenantCache` e `StorageKey` são pontos únicos de acesso ao tenant e pertencem à fundação.

## Opções consideradas

### Estrutura de pastas

**A. `app/Modules/<Modulo>/...` (camadas dentro do módulo: Actions, Models, Policies, Http, Events, Jobs).** Prós: tudo de um domínio junto; fronteira visível; fácil de aplicar regra "módulo só vê API pública". Contras: foge do layout padrão do Laravel (exige configurar autoload, descoberta de migrations, Policies e comandos); alguns pacotes assumem `app/Models`.
**B. Layout padrão do Laravel por tipo (`app/Models`, `app/Http/Controllers`, ...) com subpastas por domínio.** Prós: convenção do framework e do ecossistema. Contras: fronteira por módulo é só convenção; o acoplamento é invisível.
**C. Pacotes Composer por módulo.** Contras: complexidade desproporcional (ver ADR-0001, opção D).
**D. `app/Domain/<Modulo>` com Models no módulo e camada HTTP em `app/Http/<Modulo>` ou `app/Api/<Modulo>`.** Prós: separa domínio de transporte (importante se algum dia houver outra entrada, como um console). Contras: duas árvores para navegar.

### Regra de dependência

**R-1.** Um módulo só usa **Actions, DTOs, eventos, enums e contratos públicos** de outro; nunca escreve nos Models dele. Prós: preserva invariantes (por exemplo apenas `WorkOrders` escreve em `work_orders`). Contras: leitura entre módulos fica burocrática se tudo passar por Action.
**R-2.** Sem regra, só revisão. Contras: erosão certa.
**R-3.** R-1 com **leitura direta permitida** de Models de módulos "abaixo" na hierarquia (por exemplo WorkOrders lê `customers` por relação) e **escrita só pela Action** do dono. Prós: pragmática; evita DTOs triviais. Contras: acopla a forma do Model.

### Controllers e Eloquent

**C-1.** Controllers finos: chamam uma Action e devolvem um Resource, **sem** acessar Eloquent. Leituras via *query objects* ou Actions de consulta do módulo.
**C-2.** Controllers podem usar Eloquent diretamente para leitura simples. Contras: regras de visibilidade (tenant, "próprias" do Technician) escapam do ponto único.

## Decisão

1. **Estrutura:** **A (`app/Modules/<Modulo>`)**, módulos por domínio; Scheduling, Quotes e Billing só nascem em versões futuras (sem pasta vazia antes). Dentro do módulo, só as camadas que agregam clareza: `Actions`, `Models`, `Policies`, `Http` (Controllers, Requests, Resources), `Events`, `Jobs`, `Enums`, `Queries` quando necessário. Autoload, descoberta de Policies e de migrations configurados no esqueleto do projeto; se algum pacote exigir `app/Models`, usar a opção B para ele e registrar a exceção.
2. **Dependência: R-3.** Leitura de Models de módulos mais fundamentais é permitida; **escrita só pela Action do módulo dono**; quando um módulo mais fundamental precisa de algo de um de cima, ele declara um contrato que o de cima implementa (por exemplo `CustomerOrderGuard`, implementado por WorkOrders). Não há eventos de domínio no MVP. Dependências permitidas seguem o grafo de `system-design.md` §3.1; qualquer aresta nova exige atualizar o diagrama e o teste.
3. **Controllers: C-1.** Sem Eloquent direto; um caso de uso por Action (`CreateWorkOrder`, `TransitionWorkOrder`, `ReassignWorkOrder`); leituras por *query objects* que partem de Models com escopo de tenant e visibilidade (isso mantém o RLS e o escopo como redes de segurança, ADR-0002).
4. **Fundação (`Tenancy`, `Audit`)** expõe `TenantContext`, `BelongsToTenant`, `TenantAwareJob`, `TenantCache` e o registro de eventos de auditoria; nenhum outro módulo reimplementa essas peças. `TenantProvisioner` e `RegisterCompany` ficam em **Identity** (escrevem `roles` e `role_permissions`; Identity usa Tenancy, nunca o contrário). O módulo **Files** reúne storage e entrega de arquivos, inclusive `StorageKey`.
5. **Verificação:** testes de arquitetura (Pest) no CI para: dependências entre módulos conforme o grafo; Controllers sem Eloquent; escrita em Model só dentro do módulo dono; jobs de tenant sem `SerializesModels`; `Cache::` e `Redis::` só por `TenantCache`; sem classes genéricas sem responsabilidade (`Helper`, `Manager` sem nome de domínio). Violações bloqueiam o merge (ADR-0007).
6. **Frontend:** regra equivalente por lint de fronteira (ADR-0013).
7. **Revisão:** se a erosão ocorrer (muitas exceções à regra), reavaliar a opção C (pacotes) em novo ADR.

## Consequências

**Positivas**

- Fronteiras visíveis e testáveis; invariantes de cada tabela protegidos por um único escritor.
- Extração futura de um módulo é possível sem reescrever (ADR-0001).
- Controllers finos e uma Action por caso de uso facilitam testes e o 409 antes do 422 (`auth-authz.md` §11).

**Negativas**

- Configuração inicial do layout fora do padrão; risco de incompatibilidade com ferramentas que assumem `app/Models`.
- R-3 é pragmática, não pura: leitura direta acopla à forma dos Models.
- Manutenção do grafo e do teste de arquitetura.

**Riscos**

- Teste de arquitetura impreciso (falsos positivos) levando a exceções em excesso.
- Ferramenta de teste de arquitetura sem suporte a versões novas do Laravel ou do Pest.

## Notas de implementação

- O grafo em vigor é o de [`../system-design.md`](../system-design.md) §3.1, verificado por `apps/api/tests/Arch/CodeTest.php` (ARQ-11), junto das regras de controllers sem Eloquent, cache só por `TenantCache` e chaves de objeto só por `StorageKey`.

## Referências

- NFR-MNT-10.
- [`../system-design.md`](../system-design.md) §3; [`../multi-tenancy.md`](../multi-tenancy.md) §3; [`../async-cache-files.md`](../async-cache-files.md) §8.3.
