# ADR-0012: Versões da stack (PHP, Laravel, Node, Next.js, PostgreSQL e demais)

- **Status:** Aceita
- **Relacionados:** ADR-0003 (Sanctum), ADR-0004 (Redis ou Valkey), ADR-0006 (storage), ADR-0007 (ferramentas de teste), ADR-0013 (frontend)

## Contexto

- Usar versões estáveis e compatíveis, conferidas na documentação oficial, fixadas e registradas (NFR-PORT-02).

## Opções consideradas

### Linha de cada componente (resumo)

| Componente | Opção recomendada | Alternativa | Pró da recomendada | Contra ou ressalva |
|---|---|---|---|---|
| PHP | **8.5** (suporte ativo até 31 dez 2027, segurança até 31 dez 2029) | 8.4 (suporte ativo termina em 31 dez 2026) ou 8.6 (1 mês de vida) | 8.5 é a versão dos exemplos do Laravel 13; atende Pest 5 (PHP 8.4 ou superior) | Exige extensões e imagens Docker compatíveis com a 8.5 |
| Laravel | **13.x** (`^13.0`, correções até Q3 2027, segurança até 17 mar 2028) | 12.x (correções de bugs encerradas em 13 ago 2026) | Linha atual com suporte mais longo | Larastan e Scramble sem declaração explícita de suporte na data |
| Sanctum | **4.x** (4.5.0) | n/a | Suporte ao Laravel 13 desde 4.3.1 | SSR do Next.js e cookies via `rewrites` não documentados |
| Node.js | **24 LTS** | 26 LTS (compatibilidade de Vitest, Playwright e ESLint incerta); 22 LTS | LTS ativo, compatível com Next 16 (Node 20.9 ou superior) | Acompanhar o calendário de EOL |
| Next.js | **16.x** (Active LTS; 16.5.3) | 15.x (Maintenance LTS, segurança até 31 jan 2027) | App Router, Turbopack padrão, TypeScript 5.1 ou superior | Exige compatibilidade de shadcn/ui, React Hook Form e Testing Library |
| React | Versão declarada pelo Next 16 | n/a | Evita divergência com o React embutido no App Router | Declarar `react` e `react-dom` no `package.json` |
| TypeScript | **Major que Next, typescript-eslint e openapi-typescript suportarem** (hoje 7.1.2 é a última estável; última 6.x é 6.0.3) | TS 7 | Evita quebra de lint e tipos | typescript-eslint não aceita TS 7 |
| PostgreSQL | **18** (18.7; fim de suporte em 14 nov 2030) | 17 (8 nov 2029); 19.0 (1 mês) | Maturidade e suporte longo; Laravel 13 suporta PostgreSQL 10 ou superior | Traz `uuidv7()` (ADR-0009) |
| Redis ou Valkey | Ver ADR-0004 (Valkey padrão, Redis 8 aceitável) | Redis 8.12.2; Valkey 9.2.2 | Licença permissiva (Valkey) | Cliente `phpredis` |
| Storage S3 compatível local | Ver ADR-0006 (SeaweedFS; alternativa Garage); **MinIO descartado** | n/a | Mantido e gratuito | Ver ADR-0006 |
| Mailpit | 1.35.x | n/a | Padrão local de captura de e-mail | n/a |
| Docker Compose | v5.x | n/a | Plugin padrão | Campo `version:` obsoleto |
| Tailwind CSS | 4.x | n/a | Vem no `create-next-app` | n/a |
| Pest, PHPUnit | Pest 5 (PHP 8.4 ou superior) | PHPUnit | Ambos são suportados | n/a |
| Vitest, Playwright | 5.x e 1.66.x | n/a | Padrão do ecossistema | Exigem Node compatível |
| Pint, PHPStan, Larastan | 1.33, 2.4, 3.16 | n/a | Estático do ecossistema | Larastan depende de suporte ao Laravel 13 |
| ESLint, Prettier, typescript-eslint | 10.x, 3.10, 8.76 | Biome (citado pelo Next) | Padrão | Depende da major do TypeScript |
| OpenAPI | Scramble ou L5-Swagger 12 (decidir por teste) | n/a | L5-Swagger 12 declara Laravel `^12.1 || ^13.0` | Scramble sem declaração explícita na data |

### Política de atualização

**P-1. Fixar o que for estável e com suporte restante de pelo menos cerca de 3 meses de vida da versão e atualizar patches de segurança.** Prós: previsível; evita versões recém-lançadas (PostgreSQL 19.0, PHP 8.6, Node 27 alpha). Contras: abre mão de recursos novos por alguns meses.
**P-2. Sempre a versão mais recente.** Contras: ferramentas ainda sem suporte, sem patches de maturidade.

## Decisão

1. **Adotar a coluna "Opção recomendada"** da tabela como ponto de partida: PHP 8.5, Laravel 13, Sanctum 4.x, Node 24 LTS, Next.js 16, PostgreSQL 18, Pest 5, Tailwind 4, Vitest e Playwright nas majors listadas.
2. **Regra de fixação (P-1):** versões exatas em `composer.lock` e no lockfile do gerenciador Node; major e minor registrados em ADR de atualização (ADR-0018); `.nvmrc` e `engines`; imagens Docker com tag de major e patch; **conferir cada número com `composer show` e `npm view` no dia da fixação**. Não adotar versão com menos de cerca de 3 meses de vida.
3. **TypeScript:** só se fixa a major compatível com Next, typescript-eslint e openapi-typescript (ver ADR-0018).
4. **Compatibilidade antes da adoção:** rodar Larastan e o gerador de OpenAPI em um esqueleto Laravel 13; fixar PHP 8.5 na imagem e no CI para satisfazer Laravel 13 e Pest 5.
5. **Demais dependências** (React Hook Form, Zod, shadcn/ui e Radix, Testing Library, Nginx, GitHub Actions, imagens Docker oficiais, extensões PHP como `phpredis` e `pdo_pgsql`) seguem a mesma regra.
6. **Atualizações** de segurança e patches entram por PR com CI; mudança de major exige ADR.

## Consequências

**Positivas**

- Linhas com suporte longo (Laravel 13 até 2028, PHP 8.5 até 2029, PostgreSQL 18 até 2030, Next 16 como Active LTS).
- Decisão rastreável a fontes oficiais.

**Negativas**

- Trabalho de conferência e de provas de compatibilidade a cada fixação.

**Riscos**

- TypeScript 7 fora do que o ecossistema aceita; SSR do Next com Sanctum sem documentação; origem única dependente do provedor.
- Versões escolhidas envelhecem: conferir periodicamente.

## Notas de implementação

- As versões exatas instaladas estão no [ADR-0018](adr-0018-versoes-fixadas-fase-3.md); onde os números divergirem, vale o ADR-0018.

## Referências

- NFR-PORT-02.
- Fontes: php.net, laravel.com/docs/13.x, nextjs.org, nodejs.org, postgresql.org e os repositórios dos projetos.
