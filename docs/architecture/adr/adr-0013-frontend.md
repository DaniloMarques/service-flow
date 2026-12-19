# ADR-0013: Frontend (Next.js App Router, organização por funcionalidades, cliente de API, estado e SSR com cookie de sessão)

- **Status:** Aceita
- **Relacionados:** ADR-0003 (sessão e CSRF), ADR-0010 (contrato da API), ADR-0012 (versões), ADR-0007 (testes)

## Contexto

- O Next.js cuida de interface, navegação, formulários, componentes, estado de interface, consumo da API e controle de sessão no frontend; **não duplica regras críticas de negócio**; organização por funcionalidade (`auth`, `dashboard`, `customers`, `work-orders`, `technicians`, `services` e outras) separando componentes genéricos dos de domínio.
- **Base de UI:** shadcn/ui (Radix) mais Tailwind, ícones Lucide, tokens do design system como fonte única das variáveis CSS, só tema claro no MVP; UI pt-BR com i18n e `en` pronto; fuso e moeda por empresa.
- **Autenticação (ADR-0003):** cookie de sessão `HttpOnly` mais `X-XSRF-TOKEN`; 401 vai ao login com retorno à página; 419 renova o CSRF e repete uma vez; 429 mostra `Retry-After` sem perder o formulário; 409 mostra "Recarregar"; 422 mostra erros por campo; 404 e 403 usam as páginas SCR-23 e SCR-24. Aviso de sessão 2 minutos antes do fim, sem polling.
- **SSR e Sanctum:** o Sanctum não documenta chamadas do servidor do Next à API; o servidor do Next não tem os cookies do navegador por padrão; o comportamento de cookies via `rewrites` não é documentado. Resolver as páginas protegidas no servidor repassando o cookie (SSR) ou buscar os dados autenticados só em componentes de cliente é a escolha deste ADR.
- **NFR:** NFR-PERF-11 (LCP < 2,5 s, CLS < 0,1, INP < 200 ms como alvos), NFR-A11Y-01 a 08, NFR-USA-01 (loading, vazio e erro em toda tela de dados), NFR-MNT-04 (TypeScript `strict`, sem `any`), NFR-SEC-06 (sem `localStorage` para credenciais), BR-PER-01 (permissão na UI não é controle).

## Opções consideradas

### Onde buscar dados autenticados

**D-A. Tudo em componentes de cliente (Client Components) com cache de consultas.** Prós: o navegador já tem o cookie; sem repasse de cookie no servidor; comportamento igual ao Sanctum documentado; simples de testar. Contras: tela vazia ou *skeleton* no primeiro carregamento; "flash" do estado de sessão se a guarda de rota for só no cliente.

**D-B. Server Components e SSR repassando o cookie ao Laravel por rede interna.** Prós: guarda de rota e primeiro conteúdo resolvidos no servidor; sem "flash". Contras: **comportamento não documentado** com Sanctum; o servidor do Next não pode gravar `Set-Cookie` durante a renderização de um Server Component, então rotação de cookie e regeneração de sessão feitas pela API em uma chamada de SSR não chegam ao navegador (e cada chamada de SSR renova a inatividade); duas fontes de erro de autenticação (servidor e cliente); mais difícil de testar e de depurar; cabeçalhos de IP e `request_id` precisam ser repassados.

**D-C. Híbrido.** Servidor só para **guarda de acesso e bootstrap da sessão** (`GET /auth/me` com o cookie repassado, sem `Set-Cookie`), definindo o estado inicial e evitando o "flash"; dados de negócio (listas, detalhes) em Client Components com cache de consultas. Prós: mínimo uso do caminho não documentado; ganha a experiência de guarda sem depender de SSR para tudo; reversível (pode crescer para D-B depois, com testes). Contras: duas maneiras de falar com a API (servidor e cliente); exige teste de ponta a ponta.

### Biblioteca de estado de servidor

**S-A. TanStack Query.** Prós: padrão de mercado para cache, revalidação, *retry*, estados de loading e erro, invalidação por chave; chaves podem incluir a empresa ativa. Contras: dependência a mais; precisa acompanhar React 19 e Next 16.
**S-B. SWR.** Prós: mais simples. Contras: menos recursos de invalidação e mutação.
**S-C. Somente `fetch` do Next com cache nativo.** Prós: zero dependência. Contras: o cache nativo do servidor combina mal com dados autenticados e por tenant (risco de dado de uma empresa em cache de outra); mutações e estados de UI ficam manuais.

### Cliente de API e contrato

**C-A. Cliente próprio fino sobre `fetch`**, com tipos gerados do OpenAPI. Prós: controle total de CSRF, 401/419/429/409/422, `Idempotency-Key` e `request_id`; nenhuma dependência de cliente HTTP. Contras: manter o código de tratamento.
**C-B. Axios.** Prós: a documentação do Sanctum o cita com `withXSRFToken` automático. Contras: dependência extra; em origem única o ganho é pequeno.
**C-C. Cliente totalmente gerado do OpenAPI.** Contras: ferramentas sem suporte ao TypeScript 7; pouco controle do tratamento transversal.

### Organização

**O-A. Por funcionalidade (`features/<módulo>` com `index` público) e `shared/` sem conhecimento de domínio** (`system-design.md` §4).
**O-B. Por tipo técnico (`components`, `hooks`, `services`).** Contras: mistura domínios e dificulta fronteiras.

## Decisão

1. **Estrutura:** O-A. Rotas do App Router em `app/` como camada fina com grupos `(public)`, `(app)` e, numa versão futura, `(portal)`; `features/<módulo>` com um `index` público (um módulo só importa de outro pelo `index`); `shared/ui` (primitives shadcn/Radix), `shared/patterns` (PageHeader, DataTable, EmptyState, ErrorState, ConfirmDialog, StatusBadge), `shared/api-client`, `shared/session`, `shared/i18n`, `shared/format`. `shared` não importa `features`. A regra de fronteira é verificada por lint (`no-restricted-imports` no ESLint, ADR-0014).
2. **Dados autenticados: D-C (híbrido).** O servidor do Next só resolve guarda de acesso e bootstrap da sessão (`GET /auth/me`) repassando o cookie por rede interna e **nunca** repassando `Set-Cookie` de volta; dados de negócio em Client Components. Login, `csrf-cookie`, 419, 401, "lembrar-me", guarda no servidor, chamada interna e repasse de `request_id` precisam de teste de ponta a ponta.
3. **Estado:** S-A (TanStack Query) para estado de servidor, com chave que inclui a empresa ativa (descartar todo o cache ao trocar de empresa ou fazer logout); filtros e paginação das listas na URL; estado de interface local ao componente; **sem store global de domínio**. Sem cache do `fetch` do servidor para dados de tenant.
4. **Cliente de API: C-A.** `shared/api-client` com `credentials: include`, busca do cookie CSRF antes da primeira mutação e `X-XSRF-TOKEN` manual; tratamento transversal de 401 (login com retorno à página), 419 (renova e repete uma vez), 429 (`Retry-After` sem perder o formulário), 409 (aviso "Recarregar"), 422 (erros por campo), 403 e 404 (páginas de erro); `Idempotency-Key` gerada no formulário e **reutilizada** em reenvio; `X-Request-Id` registrado para suporte. Tipos de requisição e resposta gerados do OpenAPI com `openapi-typescript`.
5. **Formulários:** React Hook Form com validação por schema (Zod); a validação do cliente é conveniência e **nunca** substitui a do servidor. Mensagens do catálogo i18n. Perda de rede preserva o texto digitado.
6. **Sessão e permissões na UI:** `shared/session` guarda usuário, empresa ativa, papel, permissões e instantes de expiração recebidos de `GET /auth/me`; o aviso de 2 minutos usa temporizador local, sem polling. `can('work_orders.assign')` oculta ou desabilita ações; **não é controle**. A API é a barreira (BR-PER-01).
7. **UI:** shadcn/Radix mais Tailwind e Lucide; tokens do design system como única fonte das variáveis CSS; só tema claro no MVP; toda tela de dados com loading, vazio e erro (NFR-USA-01); acessibilidade conforme NFR-A11Y; datas no fuso da empresa e moeda por empresa, **sem calcular totais nem prazo "atrasado"** no cliente (valores já vêm calculados do backend).
8. **Segurança:** nenhuma credencial em `localStorage` ou `sessionStorage` (NFR-SEC-06); CSP em modo *report-only* no MVP; nenhum uso de HTML bruto sem sanitização.
9. **Versões:** Next.js 16 (Active LTS), React como declarado pelo Next, TypeScript conforme ADR-0012.

## Consequências

**Positivas**

- Experiência sem "flash" de sessão com o mínimo de superfície não documentada.
- Cliente de API único: tratamento consistente de todos os erros do contrato (ADR-0010).
- Fronteiras por funcionalidade verificáveis.
- Reversível para SSR mais amplo.

**Negativas**

- Primeiro carregamento de listas com *skeleton* (dados em cliente).
- Duas formas de chamar a API (servidor para guarda e bootstrap, cliente para dados).
- Mais dependências: TanStack Query, React Hook Form, Zod e gerador de tipos.

**Riscos**

- SSR autenticado sem suporte documentado: mitigado por testes de ponta a ponta e pelo escopo mínimo do servidor.
- Cache de uma empresa aparecer em outra (troca de empresa numa versão futura): mitigado pela chave com empresa e descarte total ao trocar.
- Divergência de contrato front e API: mitigada por tipos gerados e teste de contrato (NFR-MNT-09).
- Atualizações de shadcn/Radix e das bibliotecas precisam acompanhar React 19 e Next 16.

## Notas de implementação

- A guarda SSR fica em `proxy.ts`, que chama `GET /auth/me` por um listener interno do Nginx (porta 8081, não publicada no host), restrito a essa rota e à rede do Compose, repassando cookie, `request_id` e `X-Forwarded-*`. A origem pública vem de `WEB_PUBLIC_ORIGINS`.
- O resultado segue ao layout no cabeçalho `x-sf-session`, assinado com HMAC (`<json>.<hmac>`, chave gerada a cada partida do `web`); o Nginx apaga cabeçalhos `x-sf-*` vindos de fora.
- O *prefetch* é pulado pelo `matcher`, `cacheComponents` fica desligado e há telas próprias para sessão expirada e revogada.

## Referências

- NFR-PERF-11, NFR-A11Y-01 a 08, NFR-USA-01, NFR-MNT-04, NFR-SEC-06. BR-PER-01.
- [`../system-design.md`](../system-design.md) §4; [`../auth-authz.md`](../auth-authz.md) §6 e §7.
