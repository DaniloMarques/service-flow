# ADR-0015: Proteção de dados sensíveis (CPF/CNPJ criptografado com hash cego) e gestão de chaves

- **Status:** Aceita
- **Relacionados:** ADR-0002 (RLS e busca), ADR-0011 (auditoria sem dado sensível), ADR-0008 (segredos no deploy)

## Contexto

- **BR-CUS-02 a 05, BR-CUS-09:** CPF/CNPJ validado por dígito verificador; armazenado **criptografado** (cast `encrypted`) mais hash cego (HMAC) para unicidade e busca exata dentro do tenant; exibido mascarado por padrão; revelar exige `customers.view_sensitive` (o evento de auditoria da revelação é evolução futura, BR-CUS-09). Mesmo documento pode existir em empresas diferentes, com hashes diferentes (ISO-28: o HMAC inclui o tenant).
- **BR-SEC-04, NFR-OBS-02, NFR-PRIV-02:** documento nunca em log, nem em erro de validação; segredos fora do banco e do repositório; senha com hash do framework (NFR-SEC-15).
- **Retenção e LGPD:** retenção e anonimização são evolução futura, **sem validação jurídica**.
- **`data-model.md` §10:** classes S1 (segredo), S2 (pessoal), S3 (financeiro restrito), S4 (negócio interno); rotação indicada por `document_hash_version`.
- **Backup (`async-cache-files.md` §7):** perder a `APP_KEY` torna os documentos criptografados **irrecuperáveis**.

## Opções consideradas

**A. Criptografia de aplicação (cast `encrypted` do Laravel, baseada na `APP_KEY`) mais coluna de hash cego (HMAC com chave separada).** Prós: nenhuma extensão; funciona com qualquer PostgreSQL; chave fora do banco; busca exata por hash e unicidade no tenant; suportada pelo framework. Contras: não permite busca parcial (aceito: só busca exata por documento, SCR-11); perder a chave perde os dados; a rotação exige recriptografar em lote.

**B. Criptografia no banco (`pgcrypto`).** Prós: dentro do banco. Contras: a chave trafega em consultas e pode aparecer em logs do PostgreSQL; menos portátil; complica o RLS e o ORM.

**C. Só criptografia de disco e de backup, sem criptografia de coluna.** Prós: simples. Contras: não protege contra leitura por quem acessa o banco ou um dump.

**D. Criptografia determinística (permite busca por igualdade direta).** Contras: vaza igualdade entre linhas e entre tenants; o HMAC por tenant resolve o mesmo problema com menos exposição.

**Chaves: uma só (`APP_KEY` para tudo) ou separadas?**
- **K-1.** Uma chave: simples; perder ou rotacionar a `APP_KEY` afeta criptografia, sessão e cookies ao mesmo tempo.
- **K-2.** Chave do HMAC (hash cego) **distinta** da `APP_KEY`: permite rotacionar uma sem perder a outra; mais um segredo a guardar.

## Decisão

1. **Opção A:** `document_encrypted` com o cast `encrypted` (AES do framework); `document_hash` = HMAC-SHA-256 do documento normalizado (sem máscara, em maiúsculas), com **chave dedicada** (`DOCUMENT_HASH_KEY`) e **escopo por tenant** (a entrada do HMAC inclui o `company_id`); `UNIQUE (company_id, document_hash)` incluindo arquivados (BR-CUS-05). `document_hash_version` registra a versão da chave.
2. **Chaves K-2:** `APP_KEY` e `DOCUMENT_HASH_KEY` são distintas, ambas guardadas em **cofre fora do repositório** e fora do banco, em cópia separada do backup do banco; **perder a `APP_KEY` torna os documentos irrecuperáveis**. O procedimento de guarda e de restauração é evolução futura.
3. **Rotação:** o Laravel permite listar chaves anteriores para leitura (`APP_PREVIOUS_KEYS`); a rotação do HMAC exige recalcular `document_hash` em lote com `document_hash_version` (job de manutenção, por tenant). Procedimento de rotação escrito antes da produção.
4. **Exibição:** máscara por padrão em API e logs; valor em claro só em resposta a ação explícita de revelar, com `customers.view_sensitive`; **nunca** em log, erro, cache, notificação, auditoria (`{"changed": true}`) nem payload de job (ADR-0011, ADR-0005).
5. **Teste de erro 500:** provoca falha com payload sensível e confere que o log não contém o documento (BR-SEC-04).
6. **Demais dados pessoais** (nome, e-mail, telefone, endereço): sem criptografia de coluna no MVP; protegidos por acesso por permissão, tenant e retenção (`data-model.md` §10). Reavaliar numa versão futura com a validação jurídica.

## Consequências

**Positivas**

- Dump do banco sozinho não revela documentos; unicidade e busca exata continuam possíveis.
- Rotação independente das chaves; mesmo documento em empresas diferentes não é correlacionável.

**Negativas**

- Sem busca parcial por documento; ordenação e filtro só por igualdade.
- Perda de chave é perda de dados (risco operacional que precisa de cofre e procedimento).
- Um segredo a mais para gerenciar em cada ambiente.

**Riscos**

- Vazamento ou perda de `APP_KEY` ou `DOCUMENT_HASH_KEY` (mitigação: cofre, cópia separada, teste de restauração que inclui a chave).
- Normalização de documento inconsistente gera hashes divergentes (mitigação: função única de normalização, testada).
- O procedimento de rotação precisa ser exercitado antes de produção.

## Referências

- BR-CUS-02 a 05, BR-CUS-09, BR-SEC-04. NFR-PRIV-02, NFR-OBS-02, NFR-SEC-15.
- [`../data-model.md`](../data-model.md) §7.10 e §10; [`../async-cache-files.md`](../async-cache-files.md) §7; [`../multi-tenancy.md`](../multi-tenancy.md) §12 (ISO-28).
