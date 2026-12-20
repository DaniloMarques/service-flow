## O que muda e por quê

<!-- Uma ou duas frases. Cite a regra de negócio (BR-...) quando houver. -->

## Como testar

<!-- Comandos make e o que esperar. -->

## Checklist

- [ ] `make lint` e `make test` passam (e `make ci` quando mexe em Docker, Nginx, sessão ou storage).
- [ ] Teste novo para cada comportamento novo (banco e Valkey reais, nada simulado no que importa).
- [ ] Documentação sem links quebrados (`make check-docs`).
- [ ] Decisão de arquitetura nova ou alterada: ADR criado ou atualizado em `docs/architecture/adr/`.
- [ ] Migrations rodam como `sf_owner` (`make migrate`) e os testes como `sf_app`; nenhuma migration usa `sf_app`.
- [ ] Tabela nova de empresa: `company_id`, RLS forçada, política por `app.company_id` e teste de isolamento entre empresas.
- [ ] Mudança de API: `openapi.yaml` atualizado, `make check-openapi` e `make api-types` em dia.
- [ ] Mudança de tokens de design: `make tokens` em dia.
- [ ] Sem segredo no código nem nos logs; só valores falsos em `.env.example`.
