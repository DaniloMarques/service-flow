# ADR-0016: Política de senhas e recusa de senhas comuns ou vazadas

- **Status:** Aceita
- **Relacionados:** ADR-0003 (autenticação), ADR-0007 (testes sem internet)

## Contexto

- **BR-USR-07:** mínimo de 12 caracteres, sem regras de composição obrigatória, recusa de senhas comuns ou vazadas; troca de senha encerra as demais sessões. **NFR-SEC-15:** senha só com hash do framework. **BR-SEC-04:** nada de senha em log.
- **NFR-MNT-06:** nenhum teste depende de internet.
- Onde vale: cadastro de empresa, aceite de convite (conta nova), redefinição e troca de senha.
- O framework oferece validação de senha "não comprometida" por consulta com k-anonimato.

## Opções consideradas

**A. Lista local de senhas comuns.** Prós: offline, determinística, sem custo, sem dado saindo do servidor, testes simples. Contras: cobertura limitada; a lista precisa de manutenção.

**B. Consulta a serviço público de senhas vazadas por k-anonimato (envia só um prefixo do hash).** Prós: cobertura enorme, gratuito, não envia a senha. Contras: dependência externa na rota de cadastro e troca; falha de rede; testes exigem *mock*; política de uso do serviço a conferir.

**C. A sempre ativa, mais B opcional, ligada por variável de ambiente, com *fail-open*** (se o serviço cair, aceita e registra aviso). Prós: piso garantido offline; cobertura ampla quando possível; testes determinísticos (B desligada em teste e local). Contras: duas camadas a manter.

**D. Só o mínimo de 12 caracteres.** Contras: não cumpre BR-USR-07.

## Decisão

Opção C, como em `auth-authz.md` §13:

1. Lista local **sempre** ativa; consulta externa por k-anonimato ativada por variável de ambiente (`PASSWORDS_CHECK_PWNED`, desligada por padrão; a ligar em produção e demonstração).
2. *Fail-open* com aviso em log estruturado (sem a senha nem o e-mail) se o serviço externo falhar.
3. Mensagem de erro específica ("senha comum ou vazada"), que não revela dado de terceiros.
4. Nenhuma senha em log ou erro; hash do framework.
5. Teste unitário com *mock* da consulta externa; nenhum teste usa a internet.

## Consequências

**Positivas**

- Piso de segurança garantido mesmo offline; cobertura ampla quando a consulta está ligada; custo zero.

**Negativas**

- Dependência opcional de serviço externo em produção (com *fail-open*, a política pode ser contornada se o serviço estiver fora).
- Lista local precisa de atualização ocasional.

**Riscos**

- Mudança ou indisponibilidade do serviço externo (mitigado pelo *fail-open* e pela lista local).
- Envio do prefixo do hash a terceiro: baixo, mas é tratamento de dado e deve constar na documentação de privacidade.

## Referências

- BR-USR-07, BR-SEC-04. NFR-SEC-15, NFR-MNT-06.
- [`../auth-authz.md`](../auth-authz.md) §13.
