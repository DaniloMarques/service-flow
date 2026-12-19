# ADR-0018: Versões fixadas no MVP (atualização do ADR-0012) e geração de UUID v7

- **Status:** Aceita
- **Relacionados:** ADR-0004 (Valkey), ADR-0009 (UUID v7), ADR-0012 (versões, atualizado por este), ADR-0013 (frontend), ADR-0014 (módulos)

## Contexto

O ADR-0012 definiu a stack e mandou conferir cada número com `composer show`, `npm view` e `docker manifest` no dia da fixação. Este ADR registra o que foi **instalado e roda** dentro de contêineres (o PHP e o Node do host não são usados). Os números saem de `php -v`, `composer show`, `npm ls`, `npm view`, `docker manifest inspect` e do próprio contêiner.

## Versões instaladas (major.minor e patch) e como são fixadas

### Backend e infraestrutura

| Componente | Instalado | Fixação | Observação |
|---|---|---|---|
| PHP | 8.5.14 (NTS, Alpine) | imagem `php:8.5-fpm-alpine` (tag de major.minor, confirmada por `docker manifest inspect`) | OPcache já vem compilado no PHP 8.5: não se instala (`docker-php-ext-install opcache` falha) |
| Extensões | pdo_pgsql, pcntl, intl, bcmath, zip, Zend OPcache, **redis 6.3.0 (phpredis)** | `ARG PHPREDIS_VERSION=6.3.0` em `infra/php/Dockerfile`, via `pecl bundle` | phpredis 6.3.0 é a estável mais nova no PECL (6.4.0 só RC) e compila no PHP 8.5 |
| Composer | 2.11.4 | `COPY --from=composer:2` | tag de major |
| Laravel | 13.48.0 | `composer.lock` (`^13.17` no `composer.json`) | |
| Sanctum | 4.5.0 | `composer.lock` | suporte ao Laravel 13 confirmado pela instalação |
| Pest | 5.4.0 (PHPUnit 13.4.7), pest-plugin-laravel 5.0.1 | `composer.lock` | Pest 5 exige PHP 8.4 ou superior: atendido pelo 8.5 |
| Pint | 1.33.0 | `composer.lock` | |
| Larastan / PHPStan | 3.16.0 (nível 6) | `composer.lock` | Roda no Laravel 13 |
| PostgreSQL | 18.7 | imagem `postgres:18-alpine` | `uuidv7()` presente (ver abaixo) |
| Valkey | **8.1.13** (`valkey_version`, protocolo `redis_version:7.2.4`) | imagem `valkey/valkey:8-alpine` | **Escolha deliberada:** a linha mais nova é a 9.2.2 (`9-alpine`); a linha 8 é mantida. Trocar para 9 é mudar a tag e rodar os testes de `ValkeyTest` |
| Nginx | 1.31.11 | imagem `nginx:1-alpine` | |
| Mailpit | v1.35.1 | imagem `axllent/mailpit:v1.35` | `mailpit readyz` funciona como healthcheck |
| Docker Compose | v2.36.2 (a do host) | n/a | O arquivo não usa `version:` e usa só recursos do Compose v2 |

### Frontend

| Componente | Instalado | Fixação |
|---|---|---|
| Node.js | 24.24.0 (LTS "Krypton"), npm 11.21.3 | imagem `node:24-alpine`, `.nvmrc` (24), `engines` (`node >=24 <25`, `npm >=11`) |
| Next.js | 16.5.3 | `package.json` exato e `package-lock.json` |
| React / React DOM | 19.3.1 | exato |
| **TypeScript** | **5.9.3** | exato (`"typescript": "5.9.3"`) |
| ESLint | 10.17.0 | `package-lock.json` |
| eslint-config-next / typescript-eslint | 16.5.3 / 8.76.0 | idem |
| Prettier, plugin Tailwind | 3.10.3, 0.8.1 | idem |
| Tailwind CSS, `@tailwindcss/turbopack` | 4.3.5 | exato (o `create-next-app` trouxe 4.3.3; atualizado) |
| Vitest | 5.1.2 (exige Node `^22.12 \|\| ^24 \|\| >=26`) | idem |
| Testing Library | react 16.3.3, dom 10.4.2, jest-dom 8.0.0, user-event 14.6.15 | idem; peers aceitam React 19 |
| jsdom, `@vitejs/plugin-react` | 31.3.0, 6.3.1 | idem |
| shadcn CLI, radix-ui, lucide-react | 4.24.1, 1.9.1, 1.94.0 | idem; preset `radix-nova`, base neutral, ícones Lucide |
| `cn` | 0.5.2 | dependência que o shadcn 4 passou a usar no lugar de clsx mais tailwind-merge; mantida pelo próprio shadcn (`shadcn-ui/cn`) |

Também fixados em `package.json`: React Hook Form 7.94.0, Zod 4.6.7, TanStack Query 5.108.9 e openapi-typescript 7.13.0. Playwright roda em contêiner nos testes E2E (ver `Makefile`).

## Versão do TypeScript

Resultado de `npm view`:

| Pacote | Peer de TypeScript |
|---|---|
| typescript-eslint 8.76.0 | `>=4.8.4 <6.1.0` |
| eslint-config-next 16.5.3 | `>=4.8.4 <6.1.0` |
| openapi-typescript 7.13.0 | `^5.x` |
| Next.js 16.5.3 | mínimo 5.1 (sem peer rígido) |

O TypeScript 7.1.2 (última estável) fica fora do que o typescript-eslint aceita. O TypeScript 6.0.x satisfaz o ESLint mas **viola o peer do openapi-typescript**. A única linha aceita por todos é a **5.x**: fixado o **5.9.3** (última 5.x). Quando o openapi-typescript declarar suporte a 6 ou 7, abrir ADR de atualização.

## Gerador de OpenAPI (testado, não adotado)

Teste feito em esqueleto Laravel 13 com `composer require`, execução e remoção; nenhum dos dois pacotes ficou instalado.

- **Scramble 0.13.55:** instalou em Laravel 13.48 e `php artisan scramble:export` gerou um documento OpenAPI 3.1.2 com as duas rotas de health. **Funciona.**
- **L5-Swagger 12.0.1** (com swagger-php 7.15.0): instalou e o comando `l5-swagger:generate` executa; falhou apenas com "Document is missing info", por não haver anotações. **Instala e roda**, mas exige anotações no código.

**Nada foi adotado.** O contrato continua sendo `docs/architecture/api/openapi/openapi.yaml`. Para comparar contrato e código no futuro (NFR-MNT-09), o Scramble é o candidato com menos atrito (sem anotações).

## Licença do Valkey

O arquivo `COPYING` do ramo `unstable` de `valkey-io/valkey` começa com "BSD 3-Clause License", "Copyright (c) 2024-present, Valkey contributors" e "Copyright (c) 2006-2020, Redis Ltd.". Confirma **BSD 3-Clause**.

## UUID v7

Verificado por testes Pest (`tests/Unit/UuidV7Test.php`) e por `psql` no contêiner:

- O `HasUuids` do Laravel 13.48 usa `Str::uuid7()`: a versão do UUID é 7, o timestamp embutido é o da geração e 2000 IDs gerados em sequência já saem em ordem lexicográfica (a biblioteca Ramsey é monotônica dentro do mesmo milissegundo).
- No PostgreSQL 18.7, `uuidv7()` existe, devolve o tipo nativo `uuid`, versão 7, é crescente dentro da mesma sessão (1000 valores) e aceita deslocamento (`uuidv7(interval)`). `uuid_extract_version` e `uuid_extract_timestamp` existem.
- A ordenação do PostgreSQL sobre UUIDs gerados pela aplicação é idêntica à ordenação da aplicação (comparação bytewise do tipo `uuid`), então `ORDER BY id` serve de desempate estável.

A **aplicação gera** o UUID v7 (`HasUuids`), como o ADR-0009 define, porque o ID é necessário antes do `INSERT` (storage, idempotência, jobs, cadastro atômico de empresa). O banco **não** é a fonte do ID; as chaves primárias declaram `DEFAULT uuidv7()` como rede de segurança para inserções fora da aplicação (seeds, `psql`).

## Conexão com o Valkey

`tests/Feature/ValkeyTest.php` cobre: phpredis (`\Redis`) conecta ao Valkey (`server_name` igual a `valkey`); SET/GET com TTL expira; AOF ligado e `maxmemory-policy` igual a `noeviction`; cinco conexões lógicas separadas (default, cache, sessão, fila, limiter; bancos 0 a 4 em desenvolvimento e 10 a 14 nos testes); contador do `RateLimiter` vai ao banco do limiter; `Cache::flush()` não apaga fila nem sessão. `REDIS_QUEUE_RETRY_AFTER=360` (maior que o timeout de 300 s mais folga) está no `.env.example`.

## Observações

1. **TypeScript 5.9.3**, e não "a major mais nova" (ver acima).
2. **Valkey 8.1.13** por escolha deliberada, embora exista a linha 9.
3. **OPcache** não é instalado por extensão no PHP 8.5.
4. **Docker Compose v2.36.2** em vez de v5.x (sem uso de recursos exclusivos da v5).

## Consequências

**Positivas**

- Versões reproduzíveis: `composer.lock`, `package-lock.json`, `.nvmrc`, `engines` e imagens com tag de major (ou major.minor).
- Larastan e Scramble funcionam no Laravel 13.

**Negativas**

- TypeScript fica uma major atrás até o ecossistema (openapi-typescript, typescript-eslint) acompanhar.
- Tags de major nas imagens (`nginx:1-alpine`, `valkey/valkey:8-alpine`) mudam de patch sem aviso ao reconstruir; o digest não está fixado. Fixar digests é evolução futura.

## Referências

- NFR-PORT-02.
- [`adr-0012-versoes-da-stack.md`](adr-0012-versoes-da-stack.md).
- Fontes: `composer show`, `npm view`, `docker manifest inspect`, https://pecl.php.net/rest/r/redis/allreleases.xml, https://raw.githubusercontent.com/valkey-io/valkey/unstable/COPYING.
