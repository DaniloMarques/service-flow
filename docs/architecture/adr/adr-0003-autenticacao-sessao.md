# ADR-0003: Autenticação e sessão (Sanctum SPA, origem única, sessão em Redis, expiração e "lembrar-me")

- **Status:** Aceita
- **Relacionados:** ADR-0002 (vínculo ativo e tenant), ADR-0004 (Redis), ADR-0008 (domínio e deploy), ADR-0013 (frontend e SSR), ADR-0016 (senhas)

## Contexto

Requisitos:

- Sanctum no modo SPA (cookie de sessão + CSRF), front e API sob o mesmo domínio registrável, sem tokens em `localStorage`; tokens pessoais só se surgir integração externa (hoje nenhum caso de uso).
- **BR-USR-09:** cookie `HttpOnly`, `Secure`, `SameSite`; inatividade de 2 h, limite absoluto de 12 h, "lembrar-me" estende a sessão até 30 dias (limite absoluto de 30 dias nessa sessão; sem "lembrar-me" vale o limite de 12 h); aviso 2 minutos antes do fim; "Continuar conectado" renova só a inatividade.
- **BR-USR-06/07/08, BR-TEN-10:** desativar vínculo vale na hora; trocar senha encerra as demais sessões; credencial inválida, e-mail inexistente e sem vínculo ativo devolvem a mesma resposta.
- **BR-SEC-02/07, NFR-SEC-05/06/15;** identidade global; cadastro com e-mail existente continua 422.
- **Documentação oficial do Sanctum 13.x:** o modo SPA exige que SPA e API compartilhem o mesmo domínio de topo (podem estar em subdomínios diferentes); fluxo `GET /sanctum/csrf-cookie`, depois `X-XSRF-TOKEN`; `statefulApi()`; sessão expirada pode devolver 401 ou 419. A documentação não cobre SSR do Next.js chamando a API, cookies via `rewrites` do Next nem `localhost` em portas diferentes. No Laravel 13 o middleware `PreventRequestForgery` verifica `Sec-Fetch-Site` (só em HTTPS) e recai no token.

Detalhes em [`../auth-authz.md`](../auth-authz.md) e [`../sequences.md`](../sequences.md) §1.

## Opções consideradas

### Mecanismo

**A. Sanctum SPA (sessão em cookie + CSRF).** Prós: sem token acessível ao JavaScript (XSS não rouba credencial); revogação imediata no servidor; suportado oficialmente para SPA em repositório separado. Contras: exige mesmo domínio de topo ou origem única; CSRF a tratar no cliente; sem cliente nativo ou terceiro (sem necessidade hoje).

**B. Sanctum com tokens pessoais guardados no navegador.** Prós: funciona entre domínios diferentes. Contras: token em armazenamento legível por JavaScript expõe a credencial a XSS; revogação e expiração dependem de implementação própria.

**C. JWT ou OAuth2 (Passport).** Prós: padrão para integrações de terceiros. Contras: complexidade sem caso de uso; mesmos problemas de armazenamento no navegador; invalidação por vínculo desativado exige lista de revogação.

**D. Sessão gerida pelo Next.js (por exemplo uma biblioteca de autenticação no servidor Next) com Laravel como servidor de recursos.** Prós: SSR nativo. Contras: duplica autenticação, quebra o princípio de que o backend é dono de autenticação e autorização.

### Origem e domínio

**A1. Origem única via proxy (adotada).** `https://app.exemplo.com/` vai para o Next.js; `/api` e `/sanctum` vão para o Laravel, roteados por caminho no proxy de borda. Local: `http://localhost:8088` pelo Compose. Prós: sem CORS; cookie sem `Domain` (host-only) e prefixo `__Host-` possível; mesmo desenho em local e produção; elimina o ponto não confirmado "localhost com portas diferentes". Contras: o proxy precisa rotear por caminho (exige Nginx ou equivalente com essa capacidade no deploy); URLs de API relativas; o fallback `rewrites` do Next tem comportamento de cookies não documentado.

**A2. Subdomínios (`app.` e `api.`).** Prós: deploys independentes. Contras: CORS com credenciais, cookie com `Domain=.exemplo.com` mais amplo, requisições cross-origin (same-site) que exigem leitura manual do cookie `XSRF-TOKEN`; exige domínio próprio (custo); provedores gratuitos com subdomínios do próprio provedor podem não formar um domínio registrável comum.

### Armazenamento da sessão

**S1. Redis (adotada; implementação Valkey).** Prós: TTL nativo para inatividade; leitura rápida em toda requisição; sem tabela e sem limpeza. Contras: perder o Redis desloga todos (sem perda de dados); se o Redis for gerenciado sem persistência, reinícios derrubam sessões; depende do ADR-0004.

**S2. Banco (`sessions` no PostgreSQL).** Prós: sobrevive a reinício do Redis; consultável. Contras: uma leitura e escrita por requisição; limpeza periódica; tabela global sem `company_id`.

**S3. Arquivo ou cookie criptografado.** Contras: arquivo não escala para mais de uma instância; cookie de sessão com o payload no cliente impede revogação imediata.

### "Lembrar-me" e limite absoluto

**R1 (adotada).** "Lembrar-me" substitui o limite absoluto de 12 h por até 30 dias: a sessão criada com "lembrar-me" tem limite absoluto de 30 dias, restabelecida por um cookie de aparelho sem pedir a senha. **R2 (rejeitada).** Manter 12 h também com "lembrar-me" tornaria a opção inócua. **R3 (complemento).** Reautenticação recente para ações sensíveis (trocar senha, alterar papéis, convidar) com "lembrar-me" ativo, evolução futura.

## Decisão

Consolida `auth-authz.md` §6 e `system-design.md` §2.2:

1. **Mecanismo:** Sanctum SPA com cookie de sessão e CSRF (A). Nenhum token emitido na v1. Guard `web`, login por rota própria `POST /api/v1/auth/login`, regeneração do ID da sessão ao autenticar.
2. **Origem:** única via proxy de borda (A1) em local, staging e produção. Roteamento por caminho no proxy (Nginx ou equivalente), não por `rewrites` do Next. Subdomínios (A2) ficam como alternativa se o provedor do ADR-0008 não permitir roteamento por caminho.
3. **Sessão em Redis** (S1), banco lógico próprio, `noeviction` (ADR-0004). A sessão guarda o usuário autenticado, `active_company_id`, `auth_started_at`, `absolute_expires_at`, `remember`, `remember_token_id` e `password_fingerprint`. Vínculo `company_user` revalidado por chave primária a cada requisição (a desativação vale na próxima chamada, sem varrer sessões, BR-USR-06).
4. **Expiração:** inatividade de 2 h (TTL renovado a cada requisição autenticada); limite absoluto de 12 h verificado por middleware sobre `auth_started_at`; aviso de 2 minutos no cliente com temporizador local, **sem polling** (consultar a API renovaria a inatividade); `POST /auth/session/keep-alive` renova só a inatividade.
5. **"Lembrar-me":** opção **R1**: com "lembrar-me" a sessão pode ser restabelecida sem senha por até 30 dias (limite absoluto de 30 dias); o limite de 12 h vale só para sessões sem "lembrar-me". A inatividade de 2 h segue valendo para a sessão no servidor. O token de "lembrar-me" é revogado no logout e na troca de senha.
6. **Cookies:** `HttpOnly`, `Secure` (exceto HTTP local), `SameSite=Lax`; prefixo `__Host-` no cookie de sessão em origem única. Cookie `XSRF-TOKEN` legível pelo JavaScript; mutação sem token dá 419; o cliente renova o cookie e repete uma vez.
7. **Credencial inválida:** `422 invalid_credentials` (e não 401), para não colidir com a interpretação de "sessão expirada" da interface. Mesma resposta e tempo comparável para e-mail inexistente, senha errada e sem vínculo ativo.
8. **Troca de senha** encerra as demais sessões: cada sessão guarda uma impressão da senha (HMAC do hash atual), conferida a cada requisição.
9. **Verificação de ponta a ponta:** login, `GET /sanctum/csrf-cookie` atrás do proxy, `X-XSRF-TOKEN`, 419 e 401, "lembrar-me" de 30 dias, `__Host-` e a chamada autenticada pelo servidor do Next (ADR-0013) precisam ser verificados contra a stack do Compose (`make verify-auth`, `make test-e2e`).
10. 2FA fica fora da v1 (BR-SEC-11); a verificação de e-mail no cadastro é evolução futura.

## Consequências

**Positivas**

- Sem credencial legível por JavaScript; revogação imediata; mesmo comportamento em todos os ambientes.
- Rate limit, CSRF e sessão no mesmo conjunto de middlewares, com a precedência de erros 429, 419, 401, 404, 403, 409, 422.
- O mesmo cookie atende o portal do cliente numa versão futura.

**Negativas**

- O deploy precisa de roteamento por caminho e de HTTPS (verificação `Sec-Fetch-Site` só funciona em HTTPS).
- Sessão em Redis cria dependência: sem Redis, ninguém autentica (NFR-REL-11 prevê erro padronizado e health check).
- "Lembrar-me" convive com o limite de 12 h conforme BR-USR-09. Os valores de 2 h, 12 h e 30 dias são parâmetros iniciais de produto.

**Riscos**

- Comportamento de SSR e de `rewrites` não documentado pelo Sanctum. Mitigação: testes de ponta a ponta e ADR-0013.
- Fixação de sessão e CSRF mal configurados (BR-SEC-07). Mitigação: teste de configuração de cookie em produção e teste 419.
- Roubo de cookie por XSS: mitigado por `HttpOnly`, CSP e escape do React, mas não eliminado.

## Notas de implementação

- "Lembrar-me" é por aparelho: tabela global `user_remember_tokens`, um token por aparelho, válido por 30 dias a partir da emissão (limite também garantido por `CHECK` no banco), no lugar do *recaller* padrão com `remember_token`.
- Cookies com prefixo `__Host-` conforme o esquema (HTTPS, ou HTTP no ambiente local).
- Toda resposta autenticada traz os cabeçalhos `X-Session-*` com os instantes de expiração.
- A ordem dos middlewares é fixada em uma lista de prioridade própria (429 antes de 419 e 401). Senhas com Argon2id.
- A guarda SSR e o listener interno do Nginx estão descritos no ADR-0013.

## Referências

- BR-USR-06/07/08/09, BR-TEN-10, BR-SEC-02/07/11. NFR-SEC-05/06/15.
- Laravel: [Sanctum 13.x](https://laravel.com/docs/13.x/sanctum), [CSRF 13.x](https://laravel.com/docs/13.x/csrf).
- [`../auth-authz.md`](../auth-authz.md) §4 a §8; [`../sequences.md`](../sequences.md) §1; [`../system-design.md`](../system-design.md) §2.2.
