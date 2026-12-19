# ADR-0008: Estratégia de deploy (genérica; provedor e custo em evolução futura)

- **Status:** Aceita
- **Relacionados:** ADR-0002 (papéis de banco e pooler), ADR-0003 (origem única e HTTPS), ADR-0004 (Redis), ADR-0006 (storage), ADR-0007 (CI), ADR-0017 (health checks)

## Contexto

- **Requisitos de deploy:** ambientes local, staging/demo e produção; GitHub Actions; deploy automático para staging após merge, produção por aprovação ou processo documentado; migrations com cuidado; health check pós-deploy; rollback documentado; segredos fora de logs; deploy simples e proporcional, **sem Kubernetes**; PostgreSQL gerenciado ou hospedado com backup; HTTPS; backup e restauração.
- Provedor de hospedagem, domínio, storage de produção, e-mail transacional e error tracking são evolução futura. Nada pago sem necessidade; preferir plano gratuito ou baixo custo.
- **NFR-DEP-01 a 07, NFR-REL-06 a 10, NFR-PORT-04:** CI bloqueante; CD com health check e migrations controladas; rollback exercitado em staging; infraestrutura versionada; RPO 24 h e RTO 2 h como alvos a medir; sem alta disponibilidade, multi-região nem PITR na v1; migrations de produção nunca destrutivas e automáticas.
- Desenho de deploy: [`../system-design.md`](../system-design.md) §5.

### Restrições que as outras decisões impõem ao deploy

| Restrição | Origem | Efeito ao escolher o provedor |
|---|---|---|
| Front e API na mesma origem (ou domínio registrável) e HTTPS | ADR-0003 | Exige roteamento por caminho no proxy de borda, ou um domínio próprio para subdomínios (custo) |
| Processos de longa duração: API, `worker` (uma ou mais instâncias) e `scheduler` (exatamente uma) | ADR-0005 | Exclui hospedagem somente "serverless"; precisa de containers persistentes ou de uma VM |
| Redis ou Valkey com persistência (AOF) e bancos lógicos, ou instância própria para a fila | ADR-0004 | Verificar o que o provedor oferece (um banco lógico, persistência) |
| PostgreSQL com criação de papéis (`sf_owner`, `sf_app`, `sf_maintenance`) e **sem pooler em modo transação** no caminho da aplicação (por causa do RLS) | ADR-0002, R-16 | Eliminar planos de PostgreSQL gerenciado que imponham pooler transacional ou impeçam `CREATE ROLE` e `FORCE ROW LEVEL SECURITY` |
| Storage S3-compatível com URL pré-assinada de PUT, bucket privado; proxy Nginx com `X-Accel-Redirect` para a entrega com `nosniff` (E3) | ADR-0006 | Cabeçalhos e roteamento de `/<bucket>/` precisam ser possíveis na borda |
| Backup do PostgreSQL fora do host e restauração testada; backup ou versionamento dos arquivos | NFR-REL-07/08/09 | Verificar retenção e custo de backup |
| Migrations destrutivas só por passo explícito; `queue:restart` após deploy | NFR-REL-10, async-cache-files §2 | Pipeline com passo manual aprovado para migrations destrutivas |

## Opções consideradas (genéricas, sem escolher provedor)

Custos e limites de planos gratuitos precisam ser levantados no momento da escolha.

### Opção 1: um servidor (VPS ou máquina virtual) com Docker Compose

Mesma pilha do ambiente local em um host, proxy Nginx na frente, certificado gerenciado.
- Prós: reproduz o ambiente local e o diagrama de deploy; controle de proxy (origem única, `nosniff`, `X-Accel-Redirect`), papéis de PostgreSQL, Redis com AOF e storage self-hosted sem restrição; custo previsível (uma máquina); a documentação de operação fica simples.
- Contras: operação por nossa conta (atualizações, backup, segurança do host, monitoramento); ponto único de falha (aceito, sem HA na v1); o custo é de uma máquina e de um domínio, a levantar.

### Opção 2: PaaS de containers (aplicação, worker e scheduler como serviços) com PostgreSQL e Redis gerenciados do mesmo provedor ou de terceiros

- Prós: menos operação; deploy por integração com o repositório; certificados e domínio simples.
- Contras: planos gratuitos costumam limitar tempo ativo, memória e persistência; PostgreSQL e Redis gerenciados podem impor pooler transacional, um único banco lógico e limites de papéis (conflita com ADR-0002 e ADR-0004); roteamento por caminho e cabeçalhos podem ser limitados; custo cresce rápido com worker, scheduler e banco sempre ativos; risco de dependência do provedor.

### Opção 3: frontend e backend em provedores diferentes (por exemplo front em plataforma própria de Next.js e API em outro serviço)

- Prós: cada parte no ambiente mais adequado; planos gratuitos para o front.
- Contras: **fere a origem única do ADR-0003** (cookie de sessão e CSRF entre origens exigem domínio comum e CORS com credenciais); SSR do Next chamando a API por rede pública; dois pipelines; o domínio próprio provavelmente é obrigatório (custo).

### Opção 4: orquestrador (Kubernetes e equivalentes)

- Contras: operação desproporcional. **Descartada.**

## Decisão

Parte genérica:

1. **Ambientes:** local (Compose), staging/demo e produção, todos com o mesmo conjunto de containers e a mesma imagem para `api`, `worker` e `scheduler`. Staging reaproveita o desenho com menos recursos.
2. **CI/CD no GitHub Actions** (NFR-DEP-01 e 04): em PR, formatação, lint, análise estática, testes backend e frontend, build, migrations do zero, auditoria de dependências, varredura de segredos e E2E essenciais (ADR-0007). Quando houver provedor: após o merge, deploy automático para staging, `queue:restart`, migrations não destrutivas, health check `ready` pós-deploy (falha marca o deploy como falho e aciona o rollback documentado). Produção por aprovação manual no GitHub Actions ou procedimento documentado. Segredos só nos *secrets* do provedor e do CI.
3. **Migrations:** executadas com o papel `sf_owner`, nunca com `sf_app`; destrutivas só por passo explícito (expandir e contrair); backup recente antes de cada migration em produção.
4. **Rollback:** imagens versionadas (tag por commit) permitem voltar a versão anterior; rollback do banco só por restauração do backup ou migration reversa planejada. Runbook e exercício de rollback em staging são evolução futura (NFR-DEP-05).
5. **Critérios de escolha do provedor:** atender às restrições da tabela acima; custo mensal total (hospedagem, banco, Redis, storage, domínio, backup) dentro do teto definido; HTTPS; ter plano gratuito ou baixo custo; possibilidade de reproduzir a stack a partir do repositório (NFR-DEP-07).
6. **Nenhum provedor, domínio ou custo é escolhido aqui.** As opções 1 a 3 são comparadas, com preço atual, quando houver deploy público.

## Consequências

**Positivas**

- A arquitetura fica independente do provedor, com as restrições explícitas para evitar retrabalho.
- Pipeline reutilizável em qualquer provedor (build de imagem, testes, migrations, health check).

**Negativas**

- Adiar a escolha pode revelar restrições tarde (por exemplo um provedor sem roteamento por caminho). Mitigação: autenticação com proxy, RLS e storage já rodam no Compose com Nginx e dão a lista de requisitos.
- Sem HA e sem PITR na v1: qualquer falha do host é indisponibilidade até a restauração (RTO alvo de 2 h, a medir).

**Riscos**

- Plano gratuito indisponível ou insuficiente para worker e scheduler persistentes (custo).
- Banco gerenciado sem papéis ou com pooler obrigatório inviabiliza o RLS (recuo previsto em ADR-0002).
- Domínio próprio pode ser necessário para HTTPS com origem única e e-mail transacional (custo).
- Credenciais de produção vazarem em logs de CI (NFR-DEP-06).

## Referências

- NFR-DEP-01 a 07, NFR-REL-06 a 10, NFR-PORT-01/04.
- [`../system-design.md`](../system-design.md) §5; [`../async-cache-files.md`](../async-cache-files.md) §6 e §7; [`../multi-tenancy.md`](../multi-tenancy.md) §4 e §13 (R-16).
