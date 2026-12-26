# ADR-0007: Estratégia de testes

- **Status:** Aceita
- **Relacionados:** ADR-0002 (testes de isolamento), ADR-0005 (jobs), ADR-0006 (upload), ADR-0008 (CI/CD), ADR-0012 (ferramentas), ADR-0014 (testes de arquitetura)

## Contexto

- **Cobertura pedida:** backend com testes unitários de regras, integração, API, Policies, workflow, jobs e eventos, notificações, isolamento multi-tenant, upload e idempotência; frontend com componentes, formulários e estados loading/vazio/erro, permissões na UI sem substituir o backend; fluxos E2E, incluindo tentativa de acesso a dados de outro tenant; lint, formatador, análise estática, tipos, convenção de commits, template de PR, CI; "não reduzir qualidade para fazer o pipeline passar".
- **NFR-MNT-01 a 10, NFR-DEP-01/02/03:** 100% das regras críticas com caso feliz e de erro; 100% das transições (permitidas e proibidas); cobertura mínima de 80% no domínio e 70% nos módulos de lógica do front (alvos); testes em ordem aleatória e independentes de internet; suíte em até 10 min e E2E essenciais em até 15 min (alvos); PR com pipeline de até 15 min (alvo); mesmos comandos localmente e no CI; todos os valores são **alvos de projeto a validar por medição**.
- **BR-WO-32:** 409 antes de 422; concorrência de transições; `Idempotency-Key`; concorrência da numeração (50 criações paralelas por empresa) exige conexões reais em paralelo, o que impede rodar dentro de transação revertida por teste.
- Ferramentas: Pest 5 exige PHP 8.4 ou superior; Vitest 5.x, Playwright, Pint 1.33, PHPStan 2.4, Larastan 3.16, ESLint 10 e typescript-eslint 8.76 (que não aceita TypeScript 7).
- Detalhes: [`../async-cache-files.md`](../async-cache-files.md) §8; [`../multi-tenancy.md`](../multi-tenancy.md) §12.

## Opções consideradas

### Banco usado nos testes de backend

**A. PostgreSQL real (serviço no CI e no Compose), com o papel não privilegiado `sf_app` quando o RLS for adotado.** Prós: exercita `FOR UPDATE`, índices parciais, FKs compostas, `CHECK`, triggers, colunas geradas e RLS; fiel à produção. Contras: mais lento que SQLite; exige serviço no CI.

**B. SQLite em memória.** Prós: rápido. Contras: não suporta (ou comporta-se diferente em) índices parciais, colunas geradas, triggers de imutabilidade, RLS, `pg_trgm`, `ON CONFLICT` com travas; os testes mais importantes (isolamento, concorrência, numeração) perderiam valor. Rejeitado.

### Isolamento entre testes

**I1. Transação revertida por teste (`RefreshDatabase`/equivalente).** Rápido, mas impossível para testes de concorrência.
**I2. Truncamento ou recriação por teste.** Lento, adequado a poucos testes.
**Combinação adotada:** I1 para a maioria; I2 em um grupo próprio (concorrência, numeração, idempotência paralela).

### Framework de teste do backend

**Pest 5.** Prós: sintaxe concisa; plugin de arquitetura (`arch`); paralelismo; o Laravel o usa nos exemplos. Contras: exige PHP 8.4 ou superior (satisfeito pelo PHP 8.5).
**PHPUnit puro.** Prós: padrão estável. Contras: mais verboso; sem `arch` nativo (precisa de outra ferramenta, por exemplo PHPArkitect).

### E2E e frontend

**Vitest + Testing Library + Playwright**. Alternativas (Jest, Cypress) não trazem vantagem clara.

### E2E no pull request

**E-1.** Todos os E2E em todo PR. Prós: cobertura máxima. Contras: pode estourar NFR-DEP-03.
**E-2.** Subconjunto essencial no PR (login, criar e atribuir ordem, acesso a outro tenant) e o conjunto completo na branch principal ou à noite. Prós: respeita o tempo; mantém o risco central coberto. Contras: regressões fora do subconjunto aparecem depois do merge.

## Decisão

1. **Pirâmide** (`async-cache-files.md` §8.1): muitos testes unitários e de arquitetura; a maior parte dos testes como feature e API contra **PostgreSQL real**; poucos E2E; testes de componente e formulário no front.
2. **Backend:** Pest 5 com PostgreSQL 18 real. Testes executam como `sf_app`. Ordem aleatória. Grupo próprio `concurrency` com truncamento por teste, sem transação revertida.
3. **Testes de isolamento multi-tenant** ISO-01 a ISO-81 e testes de arquitetura ARQ-01 a ARQ-12 (`multi-tenancy.md` §12) **bloqueiam o merge**. Rota nova de tenant sem teste ISO falha o CI (ARQ-08). Um teste desliga o escopo global e confirma que a Policy ainda nega (BR-TEN-03).
4. **Testes de arquitetura:** rotas com autenticação e autorização, `company_id` em toda tabela de tenant, FK composta, `Cache::`/`Redis::` só por `TenantCache`, jobs com `company_id`, nenhum job altera `work_orders.status`, dependências entre módulos conforme ADR-0014, `preventLazyLoading` e contagem de queries por endpoint (NFR-PERF-05).
5. **Workflow:** matriz das 18 transições permitidas e dos 64 pares testados por parametrização (BR-WO-T00, NFR-MNT-01), incluindo precedência 404, 403, 409, 422.
6. **Jobs e notificações:** executar o mesmo job duas vezes e verificar o mesmo estado final e um só e-mail (BR-SEC-08); falha transitória e permanente; contexto de tenant limpo após exceção (ISO-43).
7. **Upload:** arquivos de teste gerados no próprio teste (`.exe`, `.svg`, 11 MB, falso `.jpg`); verificação de assinatura binária; `pending` e `rejected` nunca baixáveis. Testes de feature usam o *fake* do storage; testes de integração usam o motor real e o Mailpit no CI (ADR-0006).
8. **Frontend:** Vitest e Testing Library para componentes, formulários, estados loading/vazio/erro e permissões na UI; verificação automatizada de acessibilidade nas telas principais; sem texto fixo fora do catálogo i18n.
9. **E2E:** Playwright. **E-2:** no PR rodam os essenciais (`make test-e2e-essential`, no job `stack` do CI); o conjunto completo roda no job manual `stack-full` (`make verify-all`).
10. **Qualidade estática:** Pint, PHPStan/Larastan (nível inicial ≥ 6, subindo), ESLint, Prettier, `tsc --noEmit` com `strict`; commits convencionais; template de PR. Ferramenta sem suporte ao Laravel 13 ou ao TypeScript escolhido é substituída ou adiada com justificativa, **sem desligar regras para passar o pipeline**.
11. **Dados:** seeders determinísticos com duas empresas para os testes de isolamento e dados fictícios (NFR-PORT-03, NFR-PRIV-05). Nenhum teste depende da internet (a consulta externa de senhas vazadas é desligada em teste, ADR-0016).
12. **Desempenho:** suíte de carga pequena (k6 ou equivalente) sobre o volume DEMO-M, respeitando os rate limits, é evolução futura.
13. **Metas numéricas** (cobertura, tempo de suíte e de pipeline) são **alvos a validar por medição**, nunca resultados.

## Consequências

**Positivas**

- Os riscos mais caros (vazamento entre tenants, concorrência, imutabilidade, upload inseguro) têm teste automático bloqueante.
- Os testes cobrem as garantias do banco (FK composta, `CHECK`, RLS, triggers), não só o código.
- Mesmos comandos local e CI (NFR-DEP-02).

**Negativas**

- Suíte mais lenta que com SQLite; paralelismo exige banco por processo de teste.
- Grupo de concorrência sem transação por teste aumenta o tempo e a manutenção.
- Manutenção da matriz ISO/ARQ conforme o número de rotas cresce.

**Riscos**

- Estourar NFR-MNT-07 e NFR-DEP-03 (mitigado por paralelismo, E-2 e cache de dependências).
- Testes instáveis (concorrência, temporizadores) (mitigado por quarentena com issue em até 1 semana, NFR-MNT-06).
- Ferramentas sem suporte ao Laravel 13 ou ao TypeScript escolhido.

## Referências

- BR-WO-32, BR-WO-T00, BR-TEN-16. NFR-MNT-01 a 10, NFR-DEP-01 a 03, NFR-PERF-05.
- [`../async-cache-files.md`](../async-cache-files.md) §8; [`../multi-tenancy.md`](../multi-tenancy.md) §12.
