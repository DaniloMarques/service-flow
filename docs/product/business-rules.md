# Regras de negócio: ServiceFlow

> Regras de negócio do ServiceFlow: isolamento, permissões, cadastros, ordens de serviço, auditoria, notificações, indicadores e segurança.

## 0. Como ler este documento

### 0.1 Convenções

- **ID estável:** `BR-<MÓDULO>-<NN>`. Um ID nunca é reaproveitado; regra descartada recebe o status "revogada" e permanece listada. Transições de status usam `BR-WO-Tnn`.
- **Fase:** quando a regra passa a valer. `MVP` = entregue no MVP; `futuro` = evolução futura. A matriz 3.2 usa os códigos de `config/rbac.php`: `F3` e `F4` fazem parte do MVP; `F5` e `F6` são evolução futura.
- **Verificação:** o teste esperado, em uma linha. "Feature" = teste de feature/API; "Unit" = teste unitário; "E2E" = Playwright; "Arq" = teste de arquitetura/auditoria de código (ex.: auditoria de rotas).
- **Tempo:** todo instante é armazenado em UTC e exibido no fuso da empresa (padrão `America/Sao_Paulo`).
- **Respostas HTTP padrão (regra transversal):**
  - `404` quando o registro não existe **ou** está fora do tenant/da visibilidade do usuário (evita enumeração de IDs);
  - `403` quando o registro é visível, mas a ação exige permissão que o usuário não tem;
  - `409` para conflito de estado (transição inválida, ordem travada, conflito de agenda, versão desatualizada);
  - `422` para falha de validação (campo obrigatório ausente, formato inválido);
  - `429` para rate limit (com `Retry-After`).
- **Precedência de erros (regra transversal):** quando mais de uma condição se aplica, a resposta segue a ordem `401` (sem sessão) → `404` (tenant/visibilidade) → `403` (permissão) → `409` (estado/conflito) → `422` (validação de payload). O `429` é decidido antes de todas, pelo middleware de rate limit. Exemplos: Technician que tenta fechar a ordem de outro técnico recebe `404`; Technician que tenta fechar a própria ordem `in_progress` recebe `403` (permissão), não `409`; Dispatcher que fecha uma ordem `in_progress` recebe `409`.

### 0.2 Premissas

Idioma, moeda e fuso são configuráveis: moeda e fuso são atributos da empresa, com padrão `BRL` e `America/Sao_Paulo`, e a moeda tem sempre 2 casas decimais na v1. O recorte do MVP, a identidade global de usuários, o prazo manual e os privilégios do Dispatcher estão descritos nas regras abaixo.

---

## 1. Multi-tenancy e isolamento

**Regra crítica:** nenhuma consulta, endpoint, job, exportação ou arquivo pode permitir acesso a dados de outra empresa.

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-TEN-01 | Toda tabela de entidade pertencente à empresa possui `company_id NOT NULL` com FK para `companies`. Tabelas globais (ex.: catálogo de permissões do sistema) são listadas explicitamente na documentação do ERD. | Tenancy | MVP | Arq: teste que percorre o schema e falha se tabela fora da lista de exceções não tiver `company_id` NOT NULL. |
| BR-TEN-02 | O tenant é resolvido **exclusivamente** pelo contexto autenticado (sessão com a **empresa ativa** + vínculo `company_user` ativo). `company_id` informado em corpo, query ou cabeçalho é ignorado ou rejeitado (422), nunca usado para escolher o tenant. | Tenancy | MVP | Feature: `POST /customers` com `company_id` de outra empresa não grava na outra empresa e retorna 422 (ou grava na empresa do usuário, ignorando o campo). |
| BR-TEN-03 | Defesa em camadas: escopo global por tenant **e** Policies **e** testes de isolamento. O escopo global não é a única barreira. | Tenancy | MVP | Arq: toda Policy de modelo tenant-owned verifica `company_id` do recurso; teste que desativa o escopo global e confirma que a Policy ainda nega. |
| BR-TEN-04 | Recurso de outra empresa é indistinguível de recurso inexistente: retorna `404` em leitura, escrita, exclusão e ações (IDOR). Vale para todos os endpoints com ID na rota. | Tenancy | MVP | Feature (matriz): para cada recurso tenant-owned, usuário da Empresa A faz GET/PATCH/DELETE/ação em ID da Empresa B → 404 e nenhum efeito (caso 1 da §13.1). |
| BR-TEN-05 | Referências entre entidades devem pertencer ao mesmo tenant: ao criar/atualizar, todo ID referenciado (cliente, contato, endereço, ativo, serviço, técnico) é validado contra o `company_id` do contexto. FKs compostas `(company_id, id)` onde viável. | Tenancy | MVP | Feature: criar ordem com `address_id` de cliente da Empresa B → 422; teste de integridade no banco tenta FK cruzada → erro de constraint. |
| BR-TEN-06 | Unicidade é sempre **dentro do tenant** (índice único composto com `company_id`), salvo e-mail de usuário (BR-USR-01). | Tenancy | MVP | Feature: mesmo documento/nome de serviço/número de ordem pode existir em duas empresas, mas não duas vezes na mesma. |
| BR-TEN-07 | Jobs, listeners, notificações e eventos de domínio carregam `company_id` no payload e **restabelecem** o contexto de tenant ao executar. Job sem `company_id` válido falha sem processar. | Tenancy | MVP | Feature/Unit: despachar job sem tenant → falha e vai para `failed_jobs`; job com tenant A nunca lê dados do tenant B. |
| BR-TEN-08 | Arquivos: a chave no storage inclui `companies/{company_id}/...`; nenhum arquivo privado é público. O acesso ocorre somente pelo endpoint da API, que checa tenant e visibilidade a cada pedido e entrega com `X-Accel-Redirect` (URL temporária só no fallback do ADR-0006). | Tenancy | MVP | Feature: usuário da Empresa A pede download de anexo da Empresa B → 404; rota interna do proxy inacessível de fora. |
| BR-TEN-09 | Exportações, relatórios, cache e filas usam chaves/escopos que incluem `company_id` (ex.: `t:{company_id}:dashboard:...`). Nenhum cache é compartilhado entre tenants. | Tenancy | MVP | Unit/Feature: duas empresas com mesmo filtro obtêm resultados distintos; chave de cache sem prefixo de tenant falha em teste de arquitetura. |
| BR-TEN-10 | **Identidade global:** `users` tem e-mail único global; o vínculo com empresas é N:N em `company_user` (PK composta `(company_id, user_id)`), com papéis por empresa. A sessão carrega a **empresa ativa**, sempre validada contra um vínculo ativo. A UI da v1 opera com **uma** empresa por usuário (sem seletor de empresa); o modelo e a autenticação já suportam vínculos múltiplos (inclusive Customer de portal em várias prestadoras). O convite **não revela** se o e-mail já possui conta ou vínculo em outra empresa (BR-USR-11); o conflito só é tratado no aceite, para o dono do e-mail. | Tenancy | MVP | Feature: convidar e-mail inexistente e e-mail com vínculo em outra empresa devolve a **mesma** resposta (status, corpo e formato); teste de schema confirma PK composta em `company_user`; sessão cuja empresa ativa não tem mais vínculo ativo → 401. |
| BR-TEN-11 | Cadastro de empresa (signup) é atômico: cria `company`, usuário Owner, vínculo e **semeia os 5 papéis padrão** com suas permissões, todos na mesma transação. Falha em qualquer etapa desfaz tudo. | Tenancy | MVP | Feature: simular falha na semeadura de papéis → nenhum registro de empresa/usuário persistido. |
| BR-TEN-12 | Cada empresa tem **exatamente um Owner** na v1. O Owner não pode ser removido, desativado nem rebaixado por ninguém; transferência de propriedade fica fora do MVP. | Tenancy | MVP | Feature: Admin tenta remover/rebaixar Owner → 403; Owner tenta desativar a si mesmo → 409. |
| BR-TEN-13 | Configurações da empresa: nome, logotipo, endereço, telefone, idioma, moeda, fuso. Alterar o fuso muda só a apresentação (instantes são UTC). **Alterar a moeda é bloqueado** depois que existir qualquer valor monetário registrado. | Tenancy | MVP | Feature: trocar fuso reflete nas datas exibidas sem alterar o instante armazenado; trocar moeda com material com custo → 409. |
| BR-TEN-14 | Não existe papel de "super-admin da plataforma" com acesso transversal a dados de tenants na v1. Operação de suporte, se necessária, é por acesso à infraestrutura e fora do escopo da aplicação. | Tenancy | MVP | Arq: não há permissão/rota que dispense o escopo de tenant. |
| BR-TEN-15 | Migrations e seeds: migrations de dados iteram sobre **todos** os tenants; seeders de demonstração criam uma única empresa fictícia identificada como tal; nenhum seed de produção cria dados de tenant. | Tenancy | MVP | Unit: migration de dados aplicada em 2 tenants atualiza ambos e não mistura; seed de demo marca `is_demo=true`. |
| BR-TEN-16 | Teste de isolamento obrigatório e automatizado em CI: para cada endpoint tenant-owned existe ao menos um teste "Empresa A × Empresa B". Endpoint novo sem teste de isolamento não cumpre a Definition of Done. | Tenancy | MVP | Arq: lista de rotas × lista de testes de isolamento; rota ausente da lista falha o CI. |

---

## 2. Usuários, convites e sessões

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-USR-01 | E-mail de usuário é **único globalmente** (case-insensitive, normalizado) na identidade `users`. A unicidade vale para a conta, não para o vínculo: a mesma conta pode ter vínculos em várias empresas (BR-TEN-10). Cadastro público (signup) com e-mail já existente é rejeitado (422); a enumeração por esse caminho é risco residual aceito, mitigado por rate limit próprio do cadastro (BR-SEC-02). | Usuários | MVP | Feature: dois cadastros com `A@x.com` e `a@x.com` → segundo rejeitado; teste de modelo confirma que uma conta pode ter dois vínculos `company_user`. |
| BR-USR-02 | Convite vincula e-mail + papel + empresa. O token é gerado com entropia criptográfica, armazenado **apenas como hash**, é de uso único e expira em 7 dias. Reenviar invalida o token anterior. Se o e-mail já tem conta, o aceite exige autenticação com a senha existente e **não** redefine a senha (BR-USR-11). | Convites | MVP | Feature: token inválido (inexistente, **malformado**, expirado, já usado ou substituído por reenvio) → **410 `invitation_invalid`**, sempre o mesmo código, sem distinguir os casos; reenvio invalida o anterior; banco não contém token em claro. |
| BR-USR-03 | Convites não podem atribuir o papel Owner. Administrator só convida/gerencia Dispatcher, Technician e Customer (este numa versão futura); somente o Owner convida/gerencia Administrators. | Convites | MVP | Feature: Admin convida Admin → 403; Admin convida Technician → 201. |
| BR-USR-04 | Usuário com papel Customer só pode ser criado a partir de versão futura (portal) e é vinculado a **um** `customer` por vínculo `company_user`; a mesma identidade pode ter vínculos Customer em empresas distintas. Vários usuários de portal podem pertencer ao mesmo cliente PJ. | Convites | futuro | Feature: convite Customer sem `customer_id` → 422; antes de versão futura o papel Customer existe no seed mas não é convidável. |
| BR-USR-05 | Convites expirados ou aceitos há mais de 30 dias são removidos fisicamente. | Convites | MVP | Feature/Job: job de limpeza remove apenas convites elegíveis e preserva os válidos. |
| BR-USR-06 | Desativar usuário desativa o **vínculo** `company_user` na empresa (a identidade global e os vínculos em outras empresas são preservados): revoga imediatamente as sessões da empresa, impede login nela e mantém o registro (soft) para preservar autoria em histórico/audit. Usuário com ordens em andamento sob responsabilidade técnica segue BR-TEC-03. | Usuários | MVP | Feature: usuário desativado com sessão aberta recebe 401 na próxima requisição; a mesma conta continua válida em outra empresa (teste de modelo). |
| BR-USR-07 | Política de senha: mínimo de 12 caracteres, sem regras de composição obrigatória, recusa senhas comuns/vazadas conhecidas (mecanismo definido no ADR-0016). Troca de senha encerra as demais sessões. | Usuários | MVP | Unit/Feature: senha de 8 caracteres → 422; após trocar senha, sessão antiga → 401. |
| BR-USR-08 | Login, recuperação de senha e **criação de convite** respondem de forma genérica (sem revelar se o e-mail existe ou possui vínculo em outra empresa; ver BR-USR-11). | Usuários | MVP | Feature: login/reset/convite com e-mail inexistente e existente devolvem mesma resposta/mesmo formato e tempos comparáveis. |
| BR-USR-09 | Sessão por cookie seguro (HttpOnly, Secure, SameSite) com CSRF, guardando a empresa ativa (BR-TEN-10); expiração por inatividade de 2 h e absoluta de 12 h; **"lembrar-me" estende a sessão até 30 dias (limite absoluto de 30 dias nessa sessão); sem "lembrar-me" vale o limite de 12 h**. Aviso 2 minutos antes do fim; "Continuar conectado" só renova a inatividade, não o limite absoluto. | Sessões | MVP | Feature: sessão inativa por 2 h → 401; cookie sem flags Secure/HttpOnly em produção falha teste de configuração. |
| BR-USR-10 | Cada usuário vê/edita apenas o próprio perfil e preferências; alterar papel, ativar/desativar e convidar exige `users.manage` (matriz §3.2). | Usuários | MVP | Feature: Technician `PUT /users/{outro}/role` → 403; não existe rota para editar o perfil de outro usuário (`PATCH /auth/me` só edita o próprio). |
| BR-USR-11 | **Convite com resposta neutra:** `POST` de convite responde sempre igual (mesmo status, corpo e tempo comparável, e-mail enviado de forma assíncrona) para e-mail sem conta ou com conta/vínculo em outra empresa; nada revela se o e-mail já existe em outra empresa. Para e-mail sem conta o link de aceite define a senha; para e-mail com conta o link exige login. O conflito é tratado **só no aceite, para o dono do e-mail**: na v1 (UI de uma empresa), se a conta já tem vínculo ativo em outra empresa, o aceite é recusado ao dono do e-mail com mensagem própria e o convidante vê apenas "pendente"/"expirado". Convidar e-mail que já é membro ativo da **mesma** empresa → 409 (dado da própria empresa, sem vazamento entre tenants). Convites sujeitos a rate limit (BR-SEC-02). | Convites | MVP | Feature: convidar (a) e-mail inexistente e (b) e-mail existente em outra empresa devolve a **mesma** resposta; aceite (b) com conta já vinculada → recusado só ao dono do e-mail, sem criar vínculo; convidar membro da própria empresa → 409. |

---

## 3. Papéis e matriz de permissões

### 3.1 Regras gerais

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-PER-01 | Autorização é sempre validada no backend por Policy/permissão; ocultar botão no frontend não é controle. **Negar por padrão:** rota sem política declarada é rejeitada. | RBAC | MVP | Arq: teste percorre todas as rotas `/api/v1` e falha se alguma não tiver middleware de autenticação + autorização (exceto lista explícita de rotas públicas). |
| BR-PER-02 | Os cinco papéis (Owner, Administrator, Dispatcher, Technician, Customer) são **papéis de sistema semeados por empresa**, com permissões granulares; papéis customizados e edição de papéis pela UI ficam fora do MVP. Logo, não há concessão individual de permissões a um Administrator na v1. | RBAC | MVP | Feature: não existe endpoint de CRUD de papéis; seed cria os 5 papéis por empresa com a matriz abaixo. |
| BR-PER-03 | A matriz da seção 3.2 é a fonte da verdade. O seeder de papéis deve ser gerado a partir dela e coberto por teste que compara matriz × banco. | RBAC | MVP | Unit: teste lê a matriz (arquivo de configuração versionado) e confirma que cada `role_permissions` semeado coincide. |
| BR-PER-04 | **Visibilidade do Technician:** vê apenas ordens cuja atribuição **atual** é o seu `technician_id`; a partir de versão futura também ordens atribuídas a equipe da qual é membro. Ao ser desatribuído ou reatribuído, perde o acesso à ordem (o histórico/audit preserva sua autoria). Mantém acesso de leitura após fechamento e cancelamento enquanto for o técnico atual. | RBAC | MVP | Feature (caso 3 da §13.1): técnico A abre ordem de B → 404; após reatribuir de A para B, A recebe 404; ordens fechadas e canceladas continuam visíveis ao técnico responsável. |
| BR-PER-05 | Owner, Administrator e Dispatcher veem **todas** as ordens da empresa. | RBAC | MVP | Feature: listagem para esses papéis inclui ordens de todos os técnicos. |
| BR-PER-06 | Technician acessa dados de cliente/endereço/contato/equipamento **somente dentro das ordens que enxerga** (nome, telefone/contato, endereço de atendimento, equipamento). Não vê CPF/CNPJ (nem mascarado), observações internas do cliente, nem listagem geral de clientes. | RBAC | MVP | Feature: `GET /customers` como Technician → 403; `GET /work-orders/{id}` expõe só os campos permitidos do cliente; resposta não contém `document`. |
| BR-PER-07 | Technician **não** vê valores monetários (preço de referência do serviço, custo de materiais, orçamentos, totais) sem `finance.view`. No MVP, `finance.view` é de Owner e Administrator; o Dispatcher a recebe só numa versão futura. Campos monetários são omitidos da resposta (não apenas ocultos na UI) para quem não tem a permissão. | RBAC | MVP | Feature: resposta de ordem para Technician e Dispatcher (MVP) não contém `unit_cost`/`reference_price`/totais; usuário com `finance.view` concedido contém. |
| BR-PER-08 | **Customer:** vê apenas registros do seu `customer_id`; acessa a API somente por rotas `/portal`; não possui nenhuma permissão `work_orders.*`. Vê somente comentários com visibilidade `customer`, o status e agendamento da ordem, o nome do técnico (sem telefone/e-mail pessoal) e anexos que ele próprio enviou ou que foram marcados como visíveis ao cliente. Nunca vê notas internas, custos, histórico interno, outros clientes. | RBAC/Portal | futuro | Feature (caso 4 da §13.1): Customer A pede ordem/orçamento/anexo do Customer B por ID → 404; resposta ao Customer não contém campos internos. |
| BR-PER-09 | Ações administrativas exigem a permissão correspondente; usuário sem permissão recebe 403 (caso 5 da §13.1). Exemplos: convidar usuário, alterar configurações da empresa, excluir cliente, gerenciar serviços. | RBAC | MVP | Feature (caso 5 da §13.1): Technician/Dispatcher executa `POST /invitations`, `PATCH /companies/current`, `POST /customers/{id}/archive` (arquivar é a "exclusão" de cliente) → 403. |
| BR-PER-10 | Administrator não executa ações exclusivas do Owner: assinatura/plano (`billing.manage`), transferência de propriedade, alteração/remoção do Owner, gestão de outros Administrators (BR-USR-03). | RBAC | MVP / futuro | Feature: Admin chama endpoints de assinatura → 403; Admin altera papel de outro Admin → 403. |
| BR-PER-11 | Permissões `futuro`/`futuro` da matriz existem no catálogo desde o MVP (para estabilidade do seed), mas **não têm endpoint nem efeito** antes da fase indicada; concedê-las antes não produz acesso. Concessões marcadas "✔ (F5)" na matriz (ex.: `finance.view` e `quotes.*` do Dispatcher) só são semeadas ao papel a partir da versão futura. | RBAC | MVP | Arq: nenhuma rota antes da fase referencia permissão marcada `F5`/`F6`; teste: o Dispatcher semeado no MVP não possui `finance.view`. |
| BR-PER-12 | O dado sensível CPF/CNPJ em claro exige `customers.view_sensitive`. O evento de auditoria de cada revelação (BR-CUS-09, `customer.document_revealed`) passa a valer numa versão futura; no MVP a revelação é permitida sem evento (simplificação de US-CUS-03, risco aceito até lá). | RBAC | MVP / futuro | Feature: usuário sem a permissão recebe só a máscara; com a permissão recebe o claro; futuro: o evento `customer.document_revealed` é gravado. |

### 3.2 Matriz permissão × papel

Legenda: **✔** concedida; **-** não concedida; **✔ (próprias)** concedida com escopo restrito às ordens/registros do próprio usuário (BR-PER-04); **✔ (portal)** concedida somente em rotas `/portal` e restrita ao próprio cliente (BR-PER-08). Fase = fase em que a permissão passa a ter efeito. **✔ (F5)** = concedida ao papel somente a partir de versão futura. Na coluna Origem, "Spec" marca as permissões do conjunto base e "Acréscimo" as complementares.

| Permissão | Origem | Fase | Owner | Administrator | Dispatcher | Technician | Customer |
|---|---|---|:-:|:-:|:-:|:-:|:-:|
| `company.settings` | Spec | F4 | ✔ | ✔ | - | - | - |
| `company.transfer_ownership` | Acréscimo | F6 | ✔ | - | - | - | - |
| `billing.manage` (plano/assinatura) | Spec | F6 | ✔ | - | - | - | - |
| `webhooks.manage` | Acréscimo | F6 | ✔ | ✔ | - | - | - |
| `users.view` | Acréscimo | F4 | ✔ | ✔ | - | - | - |
| `users.manage` (convidar, papel, ativar/desativar) | Acréscimo | F4 | ✔ | ✔ (limites BR-USR-03) | - | - | - |
| `audit.view` (audit log geral da empresa; evolução futura; o histórico por ordem, US-WO-33, não depende desta permissão) | Acréscimo | F5 | ✔ | ✔ | - | - | - |
| `customers.view` | Spec | F4 | ✔ | ✔ | ✔ | (dados via ordem) | - |
| `customers.create` | Spec | F4 | ✔ | ✔ | ✔ | - | - |
| `customers.update` (inclui contatos e endereços) | Spec | F4 | ✔ | ✔ | ✔ | - | - |
| `customers.delete` (soft delete; restaurar: evolução futura) | Spec | F4 | ✔ | ✔ | - | - | - |
| `customers.assets` (criar/editar/arquivar equipamentos) | Acréscimo | F4 | ✔ | ✔ | ✔ | - | - |
| `customers.view_sensitive` (CPF/CNPJ em claro) | Acréscimo | F4 | ✔ | ✔ | - | - | - |
| `services.view` | Acréscimo | F4 | ✔ | ✔ | ✔ | ✔ | - |
| `services.manage` (categorias e serviços) | Acréscimo | F4 | ✔ | ✔ | - | - | - |
| `technicians.view` | Acréscimo | F4 | ✔ | ✔ | ✔ | ✔ (próprio perfil) | - |
| `technicians.manage` | Spec | F4 | ✔ | ✔ | - | - | - |
| `teams.manage` | Acréscimo | F5 | ✔ | ✔ | - | - | - |
| `work_orders.view` | Spec | F4 | ✔ | ✔ | ✔ | ✔ (próprias) | - |
| `work_orders.create` | Spec | F4 | ✔ | ✔ | ✔ | - | - |
| `work_orders.update` (editar campos permitidos) | Acréscimo | F4 | ✔ | ✔ | ✔ | - | - |
| `work_orders.assign` (atribuir, reatribuir, desatribuir) | Spec | F4 | ✔ | ✔ | ✔ | - | - |
| `work_orders.update_status` (iniciar, pausar, retomar, concluir) | Spec | F4 | ✔ | ✔ | ✔ | ✔ (próprias) | - |
| `work_orders.cancel` | Acréscimo | F4 | ✔ | ✔ | ✔ | - | - |
| `work_orders.close` | Spec | F4 | ✔ | ✔ | ✔ | - | - |
| `work_orders.reopen` (concluída → em execução) | Acréscimo | F4 | ✔ | ✔ | ✔ | - | - |
| `work_orders.comment` (comentário interno) | Acréscimo | F4 | ✔ | ✔ | ✔ | ✔ (próprias) | - |
| `work_orders.comment_public` (publicar comentário **ou anexo** visível ao cliente, BR-WO-40, BR-WO-43) | Acréscimo | F4 (efeito visível só na F5) | ✔ | ✔ | ✔ | - | - |
| `work_orders.attach` (enviar/remover os próprios anexos) | Acréscimo | F4 | ✔ | ✔ | ✔ | ✔ (próprias) | - |
| `work_orders.materials` (registrar materiais usados) | Acréscimo | F4 | ✔ | ✔ | ✔ | ✔ (próprias) | - |
| `finance.view` (preços, custos, totais) | Acréscimo | F4 | ✔ | ✔ | ✔ (F5) | - | - |
| `schedule.view` | Spec | F4 | ✔ | ✔ | ✔ | ✔ (próprias) | - |
| `schedule.manage` (agendar/reagendar/desagendar) | Spec | F4 (conflitos e agenda visual: F5) | ✔ | ✔ | ✔ | - | - |
| `schedule.manage_own` (bloqueios/disponibilidade próprios) | Acréscimo | F5 | ✔ | ✔ | ✔ | ✔ | - |
| `schedule.override` (forçar conflito, BR-SCH-06) | Acréscimo | F5 | ✔ | ✔ | - | - | - |
| `quotes.view` | Acréscimo | F5 | ✔ | ✔ | ✔ (F5) | - | ✔ (portal) |
| `quotes.manage` (criar, editar rascunho, enviar, cancelar) | Acréscimo | F5 | ✔ | ✔ | ✔ (F5) | - | - |
| `quotes.approve` (aprovar/rejeitar o próprio orçamento) | Acréscimo | F5 | - | - | - | - | ✔ (portal) |
| `quotes.record_decision` (registrar decisão em nome do cliente) | Acréscimo | F5 | ✔ | ✔ | - | - | - |
| `payments.manage` (registrar/estornar pagamento manual) | Acréscimo | F5 | ✔ | ✔ | - | - | - |
| `dashboard.view` | Acréscimo | F4 | ✔ | ✔ | ✔ | ✔ (apenas indicadores próprios) | - |
| `reports.view` | Spec | F5 | ✔ | ✔ | ✔ (sem financeiro) | - | - |
| `reports.export` | Acréscimo | F5 | ✔ | ✔ | - | - | - |
| `notifications.view` (log de envios/falhas) | Acréscimo | F5 | ✔ | ✔ | - | - | - |
| `portal.view` | Acréscimo | F5 | - | - | - | - | ✔ (portal) |
| `portal.requests.create` | Acréscimo | F5 | - | - | - | - | ✔ (portal) |
| `portal.comment` | Acréscimo | F5 | - | - | - | - | ✔ (portal) |
| `portal.attach` | Acréscimo | F5 | - | - | - | - | ✔ (portal) |

**Observações da matriz:**

1. **Dispatcher:** recebe `work_orders.close`, `work_orders.cancel` e `work_orders.reopen` já no MVP, por ser o "Operations Manager". `finance.view` e `quotes.*` só a partir da **versão futura**: no MVP o Dispatcher não vê preço de referência, custo de materiais nem totais (BR-PER-07) e não existem rotas de orçamento. O seeder aplica a coluna de fase por papel (BR-PER-11), e o teste de paridade (BR-PER-03) compara a matriz vigente na fase.
2. Permissões de Customer são exclusivamente `portal.*` e `quotes.approve`, para que nenhuma rota interna seja acessível ao papel (BR-PER-08).
3. `users.view` é concedida só a Owner/Admin; Dispatcher escolhe técnicos pela permissão `technicians.view`.
4. Permissões `F5`/`F6` estão no catálogo mas inativas antes da fase (BR-PER-11).

---

## 4. Clientes

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-CUS-01 | Cliente é pessoa física (`individual`) ou jurídica (`company`). PF: nome completo obrigatório. PJ: razão social obrigatória, nome fantasia opcional. Pelo menos um meio de contato (e-mail ou telefone) é obrigatório no cadastro. | Clientes | MVP | Feature: PF sem nome → 422; PJ sem razão social → 422; sem e-mail e sem telefone → 422. |
| BR-CUS-02 | CPF/CNPJ é opcional ("quando aplicável"), mas se informado deve ser válido: PF aceita somente CPF (11 dígitos), PJ somente CNPJ (14 caracteres). Valida dígitos verificadores; rejeita sequências repetidas (ex.: `111.111.111-11`). Máscara de entrada é removida antes de validar/armazenar. | Clientes | MVP | Unit: conjunto de CPFs/CNPJs válidos e inválidos (incl. dígitos repetidos, tamanho errado, tipo trocado). |
| BR-CUS-03 | O CNPJ alfanumérico da Receita Federal (vigência anunciada para 2026) deve ser aceito pelo validador: 14 caracteres, 12 primeiros alfanuméricos e 2 dígitos verificadores numéricos. | Clientes | MVP | Unit: casos de teste de CNPJ numérico e alfanumérico. |
| BR-CUS-04 | Armazenamento do documento: coluna criptografada (cast `encrypted`) + hash cego HMAC (chave de aplicação; entrada inclui `company_id` + documento normalizado) para unicidade e busca exata. Nunca em logs, URLs ou mensagens de erro. | Clientes | MVP | Feature: coluna do banco não contém o documento em claro; mesmo documento em duas empresas gera hashes diferentes; log de erro de validação não contém o documento. |
| BR-CUS-05 | Unicidade: um documento só pode existir uma vez por empresa, **incluindo clientes arquivados (soft-deleted)**. Ao tentar cadastrar documento de cliente arquivado, a API retorna 409. No MVP a resposta traz `existing_archived=true` (não há restauração disponível); `restorable=true` e o fluxo de restauração (US-CUS-10) passam a existir numa versão futura. | Clientes | MVP / futuro | Feature: duplicar documento → 409; duplicar documento de cliente arquivado → 409 com `existing_archived=true` (futuro: `restorable=true`); mesmo documento em outra empresa → 201. |
| BR-CUS-06 | E-mail do cliente: formato válido, normalizado em minúsculas, **não** único (várias pessoas/cadastros podem compartilhar). Telefone: normalizado (somente dígitos + DDI padrão do país da empresa). | Clientes | MVP | Unit: normalização de `(11) 99999-0000` e e-mails com maiúsculas. |
| BR-CUS-07 | Contatos (`customer_contacts`): nome, cargo/relação opcional, e-mail, telefone. Se houver contatos, exatamente **um** é principal; ao excluir o principal, a API exige escolher outro (ou o cliente fica sem contatos). Contato referenciado por ordem não é excluído fisicamente (arquivado). | Clientes | MVP | Feature: marcar segundo principal desmarca o anterior; excluir contato usado em ordem → arquivamento, ordem preservada. |
| BR-CUS-08 | Endereços (`customer_addresses`): rótulo, logradouro, número, complemento, bairro, cidade, UF (2 letras), CEP (8 dígitos), país padrão `BR`, observações de acesso. No máximo um endereço principal. Endereço referenciado por ordem não é excluído fisicamente (arquivado); alterações ficam no audit log e afetam a exibição de ordens antigas (limitação aceita). | Clientes | MVP | Feature: CEP inválido → 422; arquivar endereço de ordem existente mantém a ordem legível. |
| BR-CUS-09 | Exibição do documento é **mascarada por padrão**: CPF `***.***.789-**` (só os três últimos dígitos da base); CNPJ `**.***.678/0001-**`. Revelar em claro exige `customers.view_sensitive`; o evento auditável com ator e timestamp (`customer.document_revealed`) vale a partir de versão futura, no MVP a revelação não grava evento (simplificação do MVP). | Clientes | MVP / futuro | Feature: resposta padrão traz só a máscara; endpoint de revelação sem permissão → 403; com permissão → claro (futuro: grava `customer.document_revealed`). |
| BR-CUS-10 | Equipamentos (`customer_assets`): tipo, marca, modelo, número de série, observações, data de instalação opcional, endereço de instalação opcional (do mesmo cliente). Número de série, quando informado, é único por cliente entre ativos não arquivados. Pertencem a **um** cliente. | Clientes | MVP | Feature: serial duplicado no mesmo cliente → 409; mesmo serial em outro cliente → 201. |
| BR-CUS-11 | Equipamento usado em ordem deve pertencer ao **mesmo cliente** da ordem. | Clientes/OS | MVP | Feature: ordem do cliente X com ativo do cliente Y → 422. |
| BR-CUS-12 | **Exclusão:** cliente tem soft delete. Só pode ser arquivado se **não houver ordens não terminais** (`open`, `assigned`, `scheduled`, `in_progress`, `waiting`, `completed`), nesse caso 409 com a lista das ordens. Cliente arquivado some de listas/seleções e não aceita novas ordens, mas o histórico de ordens permanece legível; numa versão futura seus usuários de portal são desativados. **Restauração** (`customers.delete`, US-CUS-10) só numa versão futura: no MVP o arquivamento não é reversível pela aplicação, por isso exige confirmação (US-CUS-09). | Clientes | MVP / futuro | Feature: arquivar cliente com ordem aberta → 409; sem ordens abertas → 204 e ordens antigas continuam consultáveis; criar ordem para cliente arquivado → 422. |
| BR-CUS-13 | `RESTRICT` nas FKs que protegem integridade (ordem → cliente/endereço/contato/ativo): exclusão física é impossível por qualquer caminho de aplicação. | Clientes | MVP | Integração: tentar `DELETE` físico no banco de cliente com ordem → violação de FK. |
| BR-CUS-14 | Observações internas do cliente são visíveis apenas a quem tem `customers.view`; nunca ao Customer (portal) nem ao Technician (BR-PER-06). | Clientes | MVP | Feature: Technician e Customer não recebem `internal_notes`. |
| BR-CUS-15 | Histórico de ordens do cliente = listagem paginada de ordens do cliente, respeitando a visibilidade do usuário (BR-PER-04). Anexos no nível de cliente ("quando aplicável") ficam para uma versão futura. | Clientes | MVP / futuro | Feature: a aba "ordens" do cliente para Technician mostra só as próprias (ou 403 na rota de clientes). |
| BR-CUS-16 | Anonimização por solicitação do titular (LGPD): substitui nome, documento, e-mail, telefone e endereços por valores neutros, preservando as ordens e métricas com rótulo "Cliente anonimizado". Procedimento detalhado numa versão futura. | Clientes | futuro | Feature: após anonimizar, nenhum dado pessoal do cliente aparece em API/exports; contagens de ordens permanecem. |

---

## 5. Catálogo de serviços

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-SVC-01 | Categoria de serviço: nome obrigatório, único por empresa (sem diferenciar maiúsculas) entre não arquivadas; ordenação manual opcional; ativa/inativa. | Catálogo | MVP | Feature: nome duplicado `Ar` / `ar` → 409. |
| BR-SVC-02 | Serviço: categoria obrigatória, nome único por empresa (case-insensitive), descrição opcional, duração estimada em minutos (inteiro 5–1440, padrão 60), preço de referência opcional `DECIMAL(12,2) ≥ 0`, ativo/inativo, instruções em texto livre ("instruções ou checklist"). | Catálogo | MVP | Feature: duração 0 ou 1441 → 422; preço negativo → 422. |
| BR-SVC-03 | Serviço **inativo** não pode ser escolhido em novas ordens, mas ordens existentes o mantêm; pode ser reativado. | Catálogo | MVP | Feature: criar ordem com serviço inativo → 422; ordem antiga continua exibindo o serviço. |
| BR-SVC-04 | Exclusão: soft delete, permitida mesmo com ordens (o histórico preserva a referência). Serviço arquivado se comporta como inativo e some das seleções. | Catálogo | MVP | Feature: arquivar serviço com ordens → 204; ordens listam o nome do serviço arquivado. |
| BR-SVC-05 | A duração estimada e o preço de referência do serviço são apenas **sugestões**: a ordem copia a duração no momento da criação (editável); mudanças posteriores no catálogo **não** alteram ordens existentes. O preço de referência jamais compõe totais de orçamento automaticamente. | Catálogo | MVP | Feature: alterar duração do serviço não altera `estimated_duration_minutes` de ordem criada. |
| BR-SVC-06 | Checklist padrão e materiais sugeridos (`work_order_checklist_items`, `service_materials`) ficam **fora do MVP**. No MVP "instruções" é texto livre exibido ao técnico. | Catálogo | futuro | N/A no MVP; Arq: tabelas não criadas até a versão futura. |
| BR-SVC-07 | Preço de referência é dado financeiro: omitido para quem não tem `finance.view` (BR-PER-07). Technician vê nome, descrição e instruções. | Catálogo | MVP | Feature: Technician não recebe `reference_price`. |

---

## 6. Técnicos

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-TEC-01 | Técnico = `user` com papel Technician **+** registro em `technicians` (perfil operacional). Não existe técnico sem login. Criar o perfil exige usuário já existente (via convite com papel Technician) da mesma empresa. | Técnicos | MVP | Feature: criar `technician` sem `user_id` → 422; `user_id` de outra empresa → 422. |
| BR-TEC-02 | Perfil no MVP: nome (herdado do usuário), telefone, especialidades (lista simples) e ativo/inativo. Habilidades/certificações com validade, região de atendimento, horário de trabalho, disponibilidade e equipes entram numa versão futura. | Técnicos | MVP / futuro | Feature: campos da versão futura não existem na API do MVP. |
| BR-TEC-03 | Técnico **inativo** não pode receber atribuições. Desativar ou arquivar técnico com ordens em `assigned`, `scheduled`, `in_progress` ou `waiting` é bloqueado (409 com a lista); é preciso reatribuí-las antes. Técnico desativado perde o login (BR-USR-06). | Técnicos | MVP | Feature: desativar técnico com ordem `scheduled` → 409; após reatribuir → 204; atribuir ordem a técnico inativo → 422. |
| BR-TEC-04 | Histórico de ordens atendidas = ordens em que o técnico foi o responsável atual ou anterior (via `work_order_assignments`), respeitando BR-PER-04 para quem consulta. | Técnicos | MVP | Feature: Dispatcher vê histórico completo do técnico; Technician vê só ordens atualmente atribuídas a si. |

---

## 7. Ordens de serviço

### 7.1 Criação, campos e numeração

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-WO-01 | **Criação:** campos obrigatórios, cliente, endereço de atendimento (do cliente), serviço (ativo) e descrição do problema (mín. 10 e máx. 5.000 caracteres). Opcionais, contato (padrão: contato principal), equipamento (do mesmo cliente), prioridade (padrão `normal`), prazo manual (`due_at`, BR-WO-16) e duração estimada (copiada do serviço e editável na criação, 5 a 1.440 min; BR-SVC-05). Status inicial **sempre** `open`. No MVP a criação **não** aceita técnico nem data agendada: atribuir (T01) e agendar (T03) são ações posteriores (a criação atômica com atribuição/agendamento é BR-WO-02). O cliente não pode estar arquivado. | OS | MVP | Feature: criação sem serviço → 422; resposta sempre `status=open`; payload com `status=closed` é ignorado/422; payload com `technician_id` ou `scheduled_at` → 422. |
| BR-WO-02 | **Criação atômica com atribuição/agendamento (US-WO-02):** criação com técnico informado equivale a criar (`open`) + atribuir (T01): gera dois eventos no histórico (`created`, `assigned`) e o status final é `assigned`. Com técnico **e** data, equivale a criar + atribuir + agendar (T19), três eventos, status final `scheduled`. No MVP não existe: a ordem nasce `open` (BR-WO-01). | OS | futuro | Feature: criar com `technician_id` → status `assigned`, 2 eventos; falha na atribuição desfaz a criação inteira. |
| BR-WO-03 | **Numeração:** `OS-AAAA-NNNNNN`, sequencial **por empresa** por contador transacional (linha de contador do tenant bloqueada com `FOR UPDATE` na mesma transação da criação). `AAAA` = ano de criação no fuso da empresa. Único por `(company_id, number)`, imutável, nunca reutilizado, inclusive após cancelamento. O contador **não** reinicia a cada ano. Ao ultrapassar 999999, o sufixo passa a ter mais dígitos. | OS | MVP | Feature: 50 criações paralelas na mesma empresa → números distintos e consecutivos; duas empresas têm sequências independentes; regex `^OS-\d{4}-\d{6,}$`. |
| BR-WO-04 | **Idempotência de criação:** o `POST /work-orders` aceita o cabeçalho `Idempotency-Key`; repetir a mesma chave (por 24 h) devolve a ordem já criada sem gerar outra. **Escopo da chave: `(company_id, user_id, rota)` + hash do payload:** a mesma chave usada por outro usuário ou empresa é tratada como chave nova (nunca devolve a ordem alheia); a mesma chave com payload diferente → 422 `idempotency_key_reuse`. | OS | MVP | Feature: duas requisições com mesma chave e mesmo payload → 1 ordem, mesma resposta; mesma chave com payload diferente → 422; mesma chave em outro usuário/empresa → ordem distinta, sem vazamento (teste de isolamento). |
| BR-WO-05 | **Origem:** `source` ∈ `staff` (MVP) e `portal` (versão futura, quando o cliente abre solicitação). Solicitação do portal nasce `open`, sem técnico, com prioridade `normal` e `created_by` = usuário de portal; o cliente não define prioridade, prazo, técnico nem agenda. | OS | futuro | Feature: Customer envia `priority=urgent`/`technician_id` → ignorados/422. |
| BR-WO-06 | **Ordem de retrabalho/garantia:** ordem `closed` não é reaberta (BR-WO-T-FINAL); correção posterior se faz com **nova ordem** que referencia a original (`origin_work_order_id`, opcional). | OS | futuro | Feature: criar ordem com `origin_work_order_id` de outra empresa → 422; da mesma empresa → 201. |

### 7.2 Prioridade, prazo/SLA e atraso

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-WO-10 | **Escala de prioridade:** `low` (1), `normal` (2, padrão), `high` (3), `urgent` (4). Ordenação por prioridade usa o peso numérico. Mudar prioridade gera evento `priority_changed` com antes/depois. | OS | MVP | Feature: valor fora da escala → 422; ordenar por prioridade desc coloca `urgent` primeiro. |
| BR-WO-11 | **SLA automático por prioridade:** o SLA é opcional por empresa (`sla_enabled`, padrão `false`). Quando habilitado, a empresa configura horas de resolução por prioridade; sugestão inicial: `urgent` 4 h, `high` 24 h, `normal` 72 h, `low` 168 h. **No MVP não existe SLA automático**: o prazo é manual (BR-WO-16). | OS | futuro | Feature: com SLA desabilitado, `due_at` nasce nulo (ou manual); habilitado, preenche conforme prioridade. |
| BR-WO-12 | **Cálculo do prazo por SLA:** `due_at = created_at + horas_sla(prioridade)` em **horas corridas** (24×7; sem calendário de dias úteis na v1), em UTC. Calculado na criação. Se a prioridade mudar e `due_at_source = 'sla'`, recalcula a partir de `created_at`, o recálculo pode tornar a ordem atrasada instantaneamente, então a UI avisa antes de confirmar a mudança. Prazo manual (BR-WO-16) tem `due_at_source = 'manual'` e nunca é recalculado. Habilitar SLA depois **não** retroage a ordens existentes. | OS | futuro | Unit: criação às 10:00 UTC com `high`=24 h → `due_at` = +24 h; mudar para `urgent` recalcula (+4 h); prazo manual não muda ao trocar prioridade. |
| BR-WO-13 | O prazo **não pausa** quando a ordem fica em `waiting` na v1 (o tempo corre), seja manual (MVP) ou por SLA. Pausa por motivo de espera é evolução futura. | OS | MVP | Unit: ordem com 2 h em `waiting` mantém o mesmo `due_at`. |
| BR-WO-14 | **Definição exata de "ordem atrasada":** `status ∈ {open, assigned, scheduled, in_progress, waiting}` **e** `due_at IS NOT NULL` **e** `agora_utc > due_at` (com `due_at` manual no MVP, BR-WO-16, ou calculado por SLA numa versão futura). Ordens `completed`, `closed` e `cancelled` nunca estão atrasadas. Ordem sem prazo nunca é "atrasada". Ordem concluída depois do prazo é marcada `completed_late` (derivado: `completed_at > due_at`), usada no SLA. | OS | MVP | Unit: tabela de casos (status × due_at × agora) incl. `due_at == agora` (não atrasada) e `completed` com prazo vencido (não atrasada). |
| BR-WO-15 | **Visita não iniciada (derivado, secundário):** `status = scheduled` e `agora > scheduled_at + 15 min` é sinalizado como "visita atrasada" na lista e no painel, **sem** contar como "ordem atrasada" salvo se também passar do `due_at`. A tolerância de 15 min é configurável por empresa (parâmetros operacionais, US-TEN-05). | OS | futuro | Unit: `scheduled_at` há 16 min → sinalizada; há 10 min → não. |
| BR-WO-16 | **Prazo manual no MVP:** o `due_at` (instante UTC) é preenchido **manualmente** por ordem, na criação ou depois (`work_orders.create` / `work_orders.update`), sempre `≥ created_at`; é opcional. Não há cálculo por prioridade nem recálculo ao mudar a prioridade; cada alteração grava `due_at_changed` com antes/depois. "Atrasada" = BR-WO-14. Para que o indicador de atrasadas não fique sempre em 0, a UI de criação **destaca** o campo de prazo (sem torná-lo obrigatório), o dashboard exibe junto do indicador quantas ordens ativas estão **sem prazo** (BR-DASH-04) e o seed de demonstração cria ordens com prazos manuais, algumas vencidas. | OS | MVP | Unit: `due_at < created_at` → 422; mudar a prioridade não altera `due_at`; Feature: seed de demonstração produz ≥ 1 ordem atrasada e ≥ 1 ordem sem prazo; dashboard exibe o contador "sem prazo". |

### 7.3 Atribuição, reatribuição e agendamento

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-WO-20 | **Atribuição no MVP é a um técnico individual**. Atribuição a equipe e visibilidade por equipe entram numa versão futura. O técnico deve estar ativo, pertencer à mesma empresa e não estar arquivado (BR-TEC-03). | OS | MVP | Feature: atribuir técnico inativo/de outra empresa → 422. |
| BR-WO-21 | Existe no máximo **uma atribuição atual** por ordem. Cada atribuição/reatribuição/desatribuição grava linha em `work_order_assignments` (técnico, `assigned_at`, `assigned_by`, `unassigned_at`, motivo), histórico imutável. | OS | MVP | Integração: índice parcial único `(work_order_id) WHERE unassigned_at IS NULL`; reatribuir mantém 1 atual e N históricas. |
| BR-WO-22 | **Reatribuição** (trocar técnico sem mudar o status) é permitida em `assigned`, `scheduled` e `waiting`; exige `work_orders.assign` e **motivo**. Em `open` use atribuir (T01); em `in_progress` é proibida, primeiro pausar (T11), depois reatribuir; em `completed`/`closed`/`cancelled` é proibida. O técnico anterior perde o acesso (BR-PER-04). Em `scheduled`, o novo técnico é validado contra conflitos numa versão futura (BR-SCH-03). | OS | MVP | Feature: reatribuir em `in_progress` → 409; em `scheduled` mantém status e `scheduled_at`; técnico antigo recebe 404 depois. |
| BR-WO-23 | **Agendamento no MVP:** a ordem possui `scheduled_at` (instante UTC) e `estimated_duration_minutes` simples. **Não há validação de conflito de agenda, de horário de trabalho nem de bloqueios no MVP.** Agendar exige técnico atribuído (BR-WO-T03; no MVP atribuir e agendar são ações separadas, a composta T19 é evolução futura) e `scheduled_at ≥ agora − 5 min`. | OS | MVP | Feature: agendar duas ordens sobrepostas do mesmo técnico no MVP → ambas aceitas (sem erro 409); agendar no passado (> 5 min) → 422. |
| BR-WO-24 | **Agendamento numa versão futura:** a ordem passa a ter validação de conflito, horário de trabalho e bloqueios (módulo Agenda, seção 9). A semântica de campos do MVP é preservada (sem migração destrutiva). | OS/Agenda | futuro | Feature: após futuro, mesmos cenários do BR-WO-23 retornam 409 `schedule_conflict`. |
| BR-WO-25 | `scheduled_at` e a duração só mudam por ações explícitas de agenda (agendar, reagendar, desagendar). `PATCH` genérico da ordem não altera status, técnico, `scheduled_at`, `due_at` de SLA nem número. | OS | MVP | Feature: `PATCH /work-orders/{id}` com `status`, `technician_id`, `scheduled_at`, `number` → campos ignorados/422 (mass assignment). |

### 7.4 Edição de campos, imutabilidade e concorrência

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-WO-30 | **Campos editáveis por status** (permissão `work_orders.update`; "sim" = permitido): `customer_id`: só `open`; `address_id`, `contact_id`, `asset_id`, `service_id`: `open`, `assigned`, `scheduled`; `description`, `priority`, `due_at`: `open` a `waiting`; `result_summary`/`outcome`: em `in_progress`, `waiting` e `completed` (via conclusão/edição); `number`, `company_id`, `created_at`, `created_by`, `source`: **nunca**. Mudança de cliente em `open` limpa contato/endereço/equipamento (devem ser reinformados). | OS | MVP | Feature: tabela de testes campo × status; editar `customer_id` em `assigned` → 409; editar `number` → ignorado/422. |
| BR-WO-31 | **Imutabilidade após fechamento/cancelamento:** ordem `closed` ou `cancelled` é **somente leitura**: nenhum campo, atribuição, comentário, anexo ou material pode ser criado, alterado ou removido (409 `work_order_locked`). Únicas exceções: operações de sistema de retenção/anonimização (BR-CUS-16, BR-SEC-12). | OS | MVP | Feature: para cada endpoint de escrita da ordem, chamar em ordem `closed` e em `cancelled` → 409 `work_order_locked`. |
| BR-WO-32 | **Concorrência:** no MVP, as **transições** usam controle de estado (`expected_status` no corpo): se o estado atual diferir do esperado, retorna 409 e nada é gravado; duas transições simultâneas na mesma ordem resultam em **exatamente uma** bem-sucedida; repetir a mesma transição já aplicada retorna 409 (não duplica evento). O controle otimista de **edições** de campos (`lock_version`, 409 em versão desatualizada) entra numa versão futura (simplificação do MVP); no MVP, edições concorrentes seguem "última gravação vence", cada uma com `field_updated` antes/depois. | OS | MVP / futuro | Feature: duas requisições paralelas `start` e `cancel` na mesma ordem → uma 200 e uma 409; histórico tem 1 evento; futuro: edição com `lock_version` antigo → 409. |
| BR-WO-33 | **Sem transições automáticas:** o sistema nunca altera o status por conta própria (sem auto-fechamento, auto-cancelamento ou auto-início). "Atrasada" é um indicador derivado (BR-WO-14), não um status. | OS | MVP | Arq: nenhum job agendado altera `work_orders.status`. |
| BR-WO-34 | Marcos de tempo mantidos na ordem: `created_at`, `first_started_at` (primeira entrada em `in_progress`), `completed_at` (última conclusão; limpo ao reabrir, valor anterior permanece no histórico), `closed_at`, `cancelled_at`. Todos em UTC. | OS | MVP | Unit: ciclo criar→iniciar→concluir→reabrir→concluir atualiza `completed_at` para o último e mantém `first_started_at`. |

### 7.5 Comentários, anexos e materiais

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-WO-40 | **Comentários:** texto puro (sem HTML), 1–5.000 caracteres, com autor e instante. `visibility` ∈ `internal` (padrão) e `customer`. Comentário `customer` exige `work_orders.comment_public`; Technician posta apenas `internal`. No MVP não há portal, então todos são efetivamente internos; a visibilidade `customer` passa a ser exibida ao cliente numa versão futura. | OS | MVP / futuro | Feature: Technician envia `visibility=customer` → 403; Customer nunca recebe comentários `internal`. |
| BR-WO-41 | Comentários são **append-only**: não são editados e, no MVP, **também não são removidos** (US-WO-26 é evolução futura). Remoção lógica: só por quem tem `work_orders.update` (Owner, Administrator e Dispatcher, conforme a matriz §3.2), com motivo; gera evento `comment_deleted` e o texto original permanece no audit log. Comentários só podem ser criados em ordens não travadas (BR-WO-31). | OS | MVP / futuro | Feature: não existe `PATCH` nem `DELETE` de comentário no MVP; futuro: remoção grava `comment_deleted` com motivo; em ordem `closed` → 409. |
| BR-WO-42 | **Anexos:** JPEG, PNG, WebP e PDF; máx. 10 MB por arquivo; até 30 arquivos por ordem. Upload direto ao storage por **PUT pré-assinado**; download **pelo endpoint da API** (autorizado a cada pedido, `X-Accel-Redirect`). Fluxo: (1) cliente pede URL informando nome, tipo e tamanho (API valida); (2) envia ao storage; (3) confirma; (4) job verifica tamanho real e **assinatura binária (magic bytes)** e marca `available` ou `rejected`. Anexo `pending`/`rejected` nunca é baixável. **Estado visível "em verificação"** = `pending` com confirmação (`confirmed_at` preenchido), sem um quarto estado persistido (`sequences.md`). Anexos `pending` órfãos (upload não confirmado) são removidos por job de limpeza após 24 h. | OS | MVP | Feature: tipo `.exe` ou `.svg`/`.html` → 422; 11 MB → 422; arquivo com extensão `.jpg` mas conteúdo executável → `rejected`; baixar anexo `pending` → 404. |
| BR-WO-43 | Visibilidade do anexo: padrão `internal`. Marcar um anexo como `customer` exige `work_orders.comment_public`, **a mesma permissão do comentário visível ao cliente** (BR-WO-40); o Technician envia anexos apenas `internal` (opção mais restritiva). Cliente (portal, versão futura) vê só anexos `customer` ou enviados por ele. Quem anexa precisa ver a ordem (BR-PER-04). Remoção: o autor remove os próprios anexos; `work_orders.update` remove quaisquer (soft delete + evento). | OS | MVP / futuro | Feature: Technician marca anexo como `customer` → 403; Dispatcher marca → 200; Technician remove anexo de outro usuário → 403; Customer não lista anexo `internal`. |
| BR-WO-44 | **Materiais utilizados:** registro simples por ordem, descrição (obrigatória), quantidade `DECIMAL(10,3) > 0`, unidade opcional, custo unitário opcional `DECIMAL(12,2) ≥ 0`. Custo da linha = `round_half_up(quantidade × custo_unitário, 2)`. Não há estoque, baixa nem catálogo de materiais. Podem ser registrados em `in_progress`, `waiting` e `completed`; editáveis e removíveis até o fechamento. Em `scheduled`, inclusive após T15 (retorno de `waiting`), ficam somente leitura. Quem registra também remove (`work_orders.materials`; Technician só nas próprias ordens). O **custo unitário só é informado/editado e só é visível a quem tem `finance.view`** (no MVP, Owner e Administrator): Technician e Dispatcher registram descrição, quantidade e unidade. | OS | MVP | Unit: `2.5 × 10.05 = 25.125 → 25.13`; Feature: material em `open` → 409; Technician e Dispatcher (MVP) não recebem `unit_cost` e enviar `unit_cost` sem `finance.view` → 403/ignorado. |

### 7.6 Matriz de transições de status

**Regras gerais de transição:**

- **BR-WO-T00**: A mudança de status só ocorre por **ação de transição explícita** (endpoint dedicado, ex.: `POST /work-orders/{id}/transitions` com `action`), nunca por `PATCH` genérico. Qualquer par origem→destino não listado como permitido retorna **409 `invalid_status_transition`** e não grava nada. No MVP, **T19 não existe**: o par `open → scheduled` retorna 409; T15 `waiting → scheduled` integra o MVP. O teste dos 64 pares tem 18 pares permitidos no MVP e 19 a partir de versão futura. Campos obrigatórios ausentes: **422**. Permissão ausente: **403** (ou 404 se fora da visibilidade). Verificação: Feature, teste parametrizado sobre os 64 pares origem×destino (8×8) comparando com a tabela abaixo.
- Toda transição é **atômica** (status + efeitos + histórico na mesma transação) e grava evento (BR-AUD-01).
- "Próprias" = Technician só executa a ação em ordem cuja atribuição atual é ele.
- Estados terminais: `closed` e `cancelled` (BR-WO-T-FINAL). `completed` **não** é terminal.

#### 7.6.1 Grade origem × destino

Cada célula indica o ID da transição permitida, `-` para proibida, e "ev." para ações que não mudam o status (tratadas como eventos, seção 7.6.3).

| Origem \ Destino | open | assigned | scheduled | in_progress | waiting | completed | closed | cancelled |
|---|---|---|---|---|---|---|---|---|
| **open** | - | T01 | - (a ação composta atômica BR-WO-T19 só existe numa versão futura; ver BR-WO-02) | - | - | - | - | T02 |
| **assigned** | T04 | ev. reatribuir | T03 | T05 | - | - | - | T06 |
| **scheduled** | T09 | T08 | ev. reagendar / reatribuir | T07 | - | - | - | T10 |
| **in_progress** | - | - | - | - | T11 | T12 | - | T13 |
| **waiting** | - | - | T15 | T14 | ev. reatribuir | - | - | T16 |
| **completed** | - | - | - | T18 | - | - | T17 | - |
| **closed** | - | - | - | - | - | - | - | - |
| **cancelled** | - | - | - | - | - | - | - | - |

#### 7.6.2 Detalhe das transições permitidas

| ID | Origem → Destino (ação) | Permissão exigida | Pré-condições | Campos obrigatórios | Efeitos colaterais | Evento no histórico |
|---|---|---|---|---|---|---|
| BR-WO-T01 | `open` → `assigned` (atribuir) | `work_orders.assign` | Técnico ativo da empresa (BR-TEC-03); cliente não arquivado | `technician_id` | Cria atribuição atual (`assigned_at`, `assigned_by`); técnico passa a ver a ordem; futuro: notifica técnico (BR-NOT-02) | `status_changed` (open→assigned) + `assigned` |
| BR-WO-T02 | `open` → `cancelled` (cancelar) | `work_orders.cancel` | - | `reason` (mín. 10 caracteres) | `cancelled_at`, `cancelled_by`; futuro: cancela orçamentos em rascunho/enviados (BR-QUO-12); notifica cliente | `status_changed` (open→cancelled) com `reason` |
| BR-WO-T03 | `assigned` → `scheduled` (agendar) | `schedule.manage` | Técnico atribuído; `scheduled_at ≥ agora − 5 min`; duração estimada definida; futuro: sem conflito (BR-SCH-02..06) | `scheduled_at` | Define janela `[scheduled_at, + duração)`; futuro: notifica cliente e técnico, cria lembretes (BR-NOT-02, BR-NOT-09) | `status_changed` (assigned→scheduled) + `scheduled` |
| BR-WO-T04 | `assigned` → `open` (desatribuir) | `work_orders.assign` | - | `reason` | Encerra atribuição atual (`unassigned_at`); técnico perde acesso; futuro: notifica técnico | `status_changed` (assigned→open) + `unassigned` com `reason` |
| BR-WO-T05 | `assigned` → `in_progress` (iniciar) | `work_orders.update_status` (Technician: próprias) | Técnico atribuído; iniciar sem agendamento é permitido (atendimento imediato) | - | `first_started_at` (se nulo) = agora; abre intervalo de execução (BR-DASH-05) | `status_changed` (assigned→in_progress) |
| BR-WO-T06 | `assigned` → `cancelled` (cancelar) | `work_orders.cancel` | - | `reason` | Como T02; a atribuição atual é mantida | `status_changed` com `reason` |
| BR-WO-T07 | `scheduled` → `in_progress` (iniciar) | `work_orders.update_status` (Technician: próprias) | Técnico atribuído; não há exigência de horário (pode iniciar antes/depois do agendado) | - | Como T05; `scheduled_at` é preservado | `status_changed` (scheduled→in_progress) |
| BR-WO-T08 | `scheduled` → `assigned` (desagendar) | `schedule.manage` | - | `reason` | Limpa `scheduled_at` (valor anterior fica no histórico); futuro: libera a janela, cancela lembretes, notifica | `status_changed` (scheduled→assigned) + `unscheduled` com `reason` |
| BR-WO-T09 | `scheduled` → `open` (desatribuir) | `work_orders.assign` **e** `schedule.manage` | - | `reason` | Limpa técnico e `scheduled_at`; como T04 + T08 | `status_changed` (scheduled→open) + `unassigned` + `unscheduled` |
| BR-WO-T10 | `scheduled` → `cancelled` (cancelar) | `work_orders.cancel` | - | `reason` | Como T02; libera janela; futuro: cancela lembretes e notifica | `status_changed` com `reason` |
| BR-WO-T11 | `in_progress` → `waiting` (pausar) | `work_orders.update_status` (Technician: próprias) | - | `waiting_reason` ∈ {`awaiting_customer`, `awaiting_parts`, `awaiting_access`, `awaiting_approval`, `other`}; `note` obrigatória se `other` | Fecha intervalo de execução; abre intervalo de espera; SLA **não** pausa (BR-WO-13); futuro: libera a janela de agenda | `status_changed` (in_progress→waiting) com `waiting_reason`/`note` |
| BR-WO-T12 | `in_progress` → `completed` (concluir) | `work_orders.update_status` (Technician: próprias) | Atribuição atual definida. futuro: se a empresa habilitar `require_evidence_on_completion` (parâmetro operacional de versão futura, US-TEN-05; padrão `false`), exige ≥ 1 anexo `available` | `result_summary` (mín. 10 caracteres) e `outcome` ∈ {`resolved`, `partially_resolved`, `unresolved`} | `completed_at` = agora; fecha intervalo de execução; calcula `completed_late`; futuro: notifica cliente (BR-NOT-02) | `status_changed` (in_progress→completed) com `outcome` |
| BR-WO-T13 | `in_progress` → `cancelled` (cancelar) | `work_orders.cancel` | - | `reason` | Como T02; fecha intervalos abertos; materiais registrados permanecem | `status_changed` com `reason` |
| BR-WO-T14 | `waiting` → `in_progress` (retomar) | `work_orders.update_status` (Technician: próprias) | - | - | Fecha intervalo de espera; abre intervalo de execução; `waiting_reason` limpo (valor permanece no histórico) | `status_changed` (waiting→in_progress) |
| BR-WO-T15 | `waiting` → `scheduled` (reagendar nova visita; US-WO-17) | `schedule.manage` | Técnico atribuído; futuro: sem conflito | `scheduled_at`, `reason` | Fecha intervalo de espera; define nova janela; notifica | `status_changed` (waiting→scheduled) + `scheduled` com `reason` |
| BR-WO-T16 | `waiting` → `cancelled` (cancelar) | `work_orders.cancel` | - | `reason` | Como T13 | `status_changed` com `reason` |
| BR-WO-T17 | `completed` → `closed` (fechar) | `work_orders.close` | `result_summary` e `outcome` preenchidos; futuro: nenhum orçamento da ordem em `sent` | - (nota de fechamento opcional) | `closed_at`, `closed_by`; ordem passa a **somente leitura** (BR-WO-31); futuro: recalcula "valor aprovado" final | `status_changed` (completed→closed) |
| BR-WO-T18 | `completed` → `in_progress` (reabrir para retrabalho) | `work_orders.reopen` | Somente a partir de `completed` (nunca de `closed`) | `reason` | `completed_at` é limpo (valor anterior no histórico); `reopen_count` += 1; atribuição, `due_at` e resultado anteriores permanecem; nova execução abre novo intervalo; SLA volta a contar contra o mesmo `due_at` | `status_changed` (completed→in_progress) + `reopened` com `reason` |
| BR-WO-T-FINAL | **Terminais:** `closed` e `cancelled` não têm transições de saída e **não podem ser reabertos**. Para retomar trabalho, cria-se **nova ordem** (opcionalmente referenciando a original, BR-WO-06) ou duplica-se a ordem cancelada. | - | - | - | Qualquer tentativa → 409 `invalid_status_transition` | Tentativa rejeitada pode gerar log de segurança, não evento de ordem |
| BR-WO-T19 | Composta `open` → `scheduled` (atribuir+agendar atômico; evolução futura, US-WO-02) | `work_orders.assign` **e** `schedule.manage` | Pré-condições de T01 e T03 | `technician_id`, `scheduled_at` | Executa T01 e T03 em uma transação (se qualquer uma falhar, nada é gravado) | Dois eventos `status_changed` (open→assigned, assigned→scheduled) + `assigned` + `scheduled` |

**Verificação comum de T01–T19 (T19 a partir de versão futura):** Feature parametrizado por transição cobrindo (a) caminho feliz com evento gravado, (b) permissão ausente → 403, (c) campo obrigatório ausente → 422, (d) técnico não atribuído tentando ação em ordem de outro → 404, (e) origem incorreta → 409.

#### 7.6.3 Ações que não mudam o status (geram evento próprio)

| ID | Ação | Permitida em | Permissão | Obrigatório | Evento |
|---|---|---|---|---|---|
| BR-WO-E01 | Reatribuir técnico | `assigned`, `scheduled`, `waiting` (BR-WO-22) | `work_orders.assign` | `technician_id`, `reason` | `reassigned` (de→para) |
| BR-WO-E02 | Reagendar | `scheduled` | `schedule.manage` | `scheduled_at`, `reason`; futuro: sem conflito | `rescheduled` (antes/depois); `reschedule_count` += 1; futuro: notifica |
| BR-WO-E03 | Alterar prioridade/prazo/descrição/campos editáveis | conforme BR-WO-30 | `work_orders.update` | - | `field_updated` com antes/depois |
| BR-WO-E04 | Atualizar resultado | `in_progress`, `waiting`, `completed` | `work_orders.update_status` (próprias) ou `work_orders.update` | Em `completed`: `result_summary` (mín. 10 caracteres) e `outcome` obrigatórios; em `in_progress` e `waiting`: rascunho, sem mínimo e com `outcome` opcional | `result_updated` |

### 7.7 Diagrama do workflow

```mermaid
stateDiagram-v2
    [*] --> open : criar ordem
    open --> assigned : T01 atribuir
    open --> cancelled : T02 cancelar
    assigned --> open : T04 desatribuir
    assigned --> scheduled : T03 agendar
    assigned --> in_progress : T05 iniciar
    assigned --> cancelled : T06 cancelar
    assigned --> assigned : reatribuir
    scheduled --> assigned : T08 desagendar
    scheduled --> open : T09 desatribuir
    scheduled --> in_progress : T07 iniciar
    scheduled --> cancelled : T10 cancelar
    scheduled --> scheduled : reagendar ou reatribuir
    in_progress --> waiting : T11 pausar
    in_progress --> completed : T12 concluir
    in_progress --> cancelled : T13 cancelar
    waiting --> in_progress : T14 retomar
    waiting --> scheduled : T15 reagendar visita
    waiting --> cancelled : T16 cancelar
    waiting --> waiting : reatribuir
    completed --> closed : T17 fechar
    completed --> in_progress : T18 reabrir
    closed --> [*]
    cancelled --> [*]
```

---

## 8. Histórico e auditoria

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-AUD-01 | **Toda transição de status gera evento** em `work_order_status_history` (origem, destino, ator, instante UTC, motivo/dados da ação). Os demais eventos da ordem (tabela BR-AUD-02) são gravados em `audit_logs`. Evento e mudança de estado são gravados **na mesma transação**: sem evento, não há mudança. | Auditoria | MVP | Feature: forçar falha ao gravar o evento → status permanece inalterado; toda transição de teste produz exatamente 1 linha de histórico. |
| BR-AUD-02 | **Eventos registrados** (campos comuns na BR-AUD-03): `work_order.created`; `status_changed`; `assigned`; `reassigned`; `unassigned`; `scheduled`; `rescheduled`; `unscheduled`; `field_updated` (inclui `priority_changed` e `due_at_changed`); `result_updated`; `comment_added`; `comment_deleted` (evolução futura); `attachment_added` (gravado **quando o anexo fica `available`**, não no pedido da URL); `attachment_removed`; `material_added`; `material_updated`; `material_removed`; `reopened`; futuro: `quote_*`, `payment_*`, `customer_request_created`. Eventos de segurança de cliente: `customer.archived`; `customer.document_revealed` e `customer.restored` (ambos de versão futura). **Eventos de cadastros e administração (exigidos por NFR-OBS-07, US-TEN-04 e US-TEC-02; catálogo completo em `data-model.md` §6.3):** `user` (`role_changed`, `deactivated`, `reactivated`); `invitation` (`created`, `resent`, `accepted`, `revoked`); `company` (`settings_updated`); `technician` (`created`, `updated`, `deactivated`, `archived`); `customer` (`created`, `updated`); `service` (`created`, `updated`, `archived`). Eventos de autenticação (login, falha, logout, troca de senha) **não** entram em `audit_logs` no MVP: vão só para logs estruturados. | Auditoria | MVP / futuro | Feature: um teste por tipo de evento verifica que a ação correspondente grava a linha. |
| BR-AUD-03 | **Campos de cada evento:** `id`, `company_id`, `entity_type`/`entity_id` (ex.: `work_order`), `event_type`, `actor_user_id` (nulo para sistema), `actor_type` ∈ {`user`, `customer`, `system`}, `occurred_at` (UTC), `changes` (mapa `campo → {old, new}` para eventos de edição; `from_status`/`to_status` para transições), `reason` (quando exigido), `request_id`. IP e user-agent são gravados apenas em eventos de segurança (revelação de documento; decisão de orçamento; ambos de versão futura): fora do registro append-only de `audit_logs`, numa **tabela lateral `audit_log_client_data`** (1:1 opcional com o evento) cujo único purge é o de **90 dias** (BR-SEC-13); a decisão de orçamento guarda os seus em `quote_approvals`, pelo prazo do orçamento. O login não grava IP em `audit_logs` no MVP (vai a log estruturado). | Auditoria | MVP | Unit/Feature: schema do evento validado; edição de descrição grava `changes.description.{old,new}`. |
| BR-AUD-04 | Registros de auditoria são **append-only** (sem UPDATE/DELETE pela aplicação) e escopados por tenant; a única exceção é o purge de 90 dias da tabela lateral `audit_log_client_data` (IP e user agent, BR-AUD-03), feito por job de manutenção, sem tocar o evento. Valores de campos sensíveis (CPF/CNPJ, e-mail pessoal, telefone) **não** são gravados em `changes`, grava-se apenas `changed: true`. | Auditoria | MVP | Arq/Feature: tentativa de `update`/`delete` em `audit_logs` via model falha; edição de documento de cliente não vaza valor no evento. |
| BR-AUD-05 | **Visibilidade do histórico:** Owner/Admin/Dispatcher veem o histórico da ordem; as **diferenças de campos financeiros** (ex.: custo de material) só aparecem a quem tem `finance.view`, no MVP, Owner e Administrator; Dispatcher a partir de versão futura; Technician vê a linha do tempo das próprias ordens, **sem** diferenças de campos financeiros; Customer (portal, versão futura) vê apenas uma linha do tempo de status/agendamento sem motivos internos. `audit.view` dá acesso ao log geral da empresa (Owner/Admin) a partir de versão futura (US-WO-34). | Auditoria | MVP / futuro | Feature: resposta de histórico para cada papel exclui campos proibidos. |
| BR-AUD-06 | Retenção do audit log: 5 anos a contar do evento, ou até a exclusão da empresa (BR-SEC-12); IP e user agent (`audit_log_client_data`) são apagados em 90 dias e o evento permanece (BR-AUD-03, BR-SEC-13). Ao anonimizar dados pessoais (BR-CUS-16), os eventos permanecem, com dados pessoais substituídos. (prazo sujeito a validação jurídica) | Auditoria | futuro | Job de retenção: remove apenas eventos fora do prazo; teste em dados com datas simuladas. |

---

## 9. Agenda e conflitos: versão futura

No MVP vale somente BR-WO-23 (sem validação). Todas as regras abaixo entram numa versão futura.

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-SCH-01 | **Janela de atendimento** = intervalo semiaberto `[scheduled_at, scheduled_at + estimated_duration_minutes)`. A duração varia de 5 a 1.440 min. Ordens em `scheduled` e `in_progress` **ocupam** a janela do técnico; `waiting` a **libera**; `open`/`assigned`/`completed`/`closed`/`cancelled` não ocupam. | Agenda | futuro | Unit: tabela status × ocupa janela. |
| BR-SCH-02 | **Definição de conflito:** para o mesmo técnico, duas janelas A e B conflitam quando `A.início < B.fim` **e** `B.início < A.fim`. Janelas adjacentes (fim de A = início de B) **não** conflitam. Ordem não conflita consigo mesma ao ser reagendada. | Agenda | futuro | Unit: casos sobreposição parcial, total, contida, adjacente, mesma ordem. |
| BR-SCH-03 | A validação de conflito ocorre em: agendar (T03, T19), reagendar (E02), nova visita (T15) e reatribuir ordem `scheduled` (E01), neste último, contra o **novo** técnico. Falha retorna 409 `schedule_conflict` com a(s) ordem(ns) em conflito, e nada é gravado. | Agenda | futuro | Feature: cada operação com técnico ocupado → 409 listando conflitos; reatribuição falhada mantém técnico original. |
| BR-SCH-04 | **Concorrência:** a checagem e a gravação ocorrem na mesma transação com bloqueio do técnico (ou *exclusion constraint* de intervalo no banco), de modo que duas requisições simultâneas para janelas sobrepostas resultem em exatamente uma bem-sucedida. | Agenda | futuro | Feature de concorrência: 2 agendamentos paralelos sobrepostos → um 200, um 409. |
| BR-SCH-05 | **Bloqueios de disponibilidade** (`availability_blocks`/`schedule_blocks`): tipo ∈ {`vacation`, `leave`, `training`, `other`}, intervalo início/fim (UTC), técnico ou toda a empresa (feriado/recesso), motivo. Agendar sobre bloqueio é **proibido, sem override** (409 `schedule_blocked`). Criar bloqueio sobre ordens já agendadas é permitido; as ordens afetadas são sinalizadas "em conflito" e listadas ao Dispatcher para reagendar, nunca são canceladas/movidas automaticamente. | Agenda | futuro | Feature: agendar em bloqueio → 409; criar bloqueio sobre ordem agendada → 201 e ordem sinalizada; nenhuma mudança automática de status. |
| BR-SCH-06 | **Override de conflito entre ordens:** usuários com `schedule.override` (Owner/Admin) podem forçar agendamento sobreposto informando `override=true` e `reason`; grava evento com os conflitos ignorados. Sem a permissão, o conflito é intransponível. | Agenda | futuro | Feature: Dispatcher com `override=true` → 403; Admin com motivo → 200 e evento registra o override. |
| BR-SCH-07 | **Horário de trabalho:** configurado por técnico por dia da semana (intervalos locais), com padrão da empresa de seg–sex 08:00–18:00. Agendar fora do horário gera **aviso** (`schedule_outside_working_hours`) que exige confirmação explícita (`acknowledge_warnings=true`) e fica registrado no evento; não é bloqueio. A janela deve caber em um único dia civil, salvo duração > 24 h (não permitida). | Agenda | futuro | Feature: agendar às 19:00 sem confirmação → 422 com aviso; com confirmação → 200 e evento marca o aviso. |
| BR-SCH-08 | **Fuso:** instantes em UTC; horário de trabalho, "dia" da agenda e limites de dia/semana/mês usam o **fuso da empresa** (um único fuso por empresa na v1). Horário local inexistente (salto de horário de verão) é rejeitado; horário local ambíguo assume a primeira ocorrência. | Agenda | futuro | Unit: conversões com fuso com e sem horário de verão (ex.: `America/Sao_Paulo` e um fuso com DST); visão diária mostra o dia correto na virada UTC. |
| BR-SCH-09 | **Reagendamento:** permitido apenas em `scheduled` (E02) com motivo obrigatório; em `in_progress` a janela está congelada (só a duração estimada pode mudar via `work_orders.update`, revalidando conflitos). Registra `reschedule_count`. | Agenda | futuro | Feature: reagendar em `in_progress` → 409; contador incrementa. |
| BR-SCH-10 | **Equipes:** ao atribuir a ordem a uma equipe, é obrigatório definir um **técnico responsável** (membro da equipe) para agendar; o conflito é avaliado para ele. | Agenda | futuro | Feature: agendar ordem de equipe sem responsável → 422. |
| BR-SCH-11 | Disponibilidade própria: Technician cria/edita **apenas seus bloqueios** (`schedule.manage_own`); bloqueio sobre ordens já agendadas é permitido e notifica o Dispatcher. Visão da agenda respeita a visibilidade (BR-PER-04). | Agenda | futuro | Feature: Technician cria bloqueio do colega → 403; agenda do Technician lista só as próprias. |

---

## 10. Orçamentos e financeiro básico: versão futura

Não há contabilidade, conciliação bancária, impostos nem emissão fiscal. Os valores monetários são `DECIMAL(12,2)`; quantidades `DECIMAL(10,3)`; cálculo **somente no backend**.

### 10.1 Ciclo de vida

Estados: `draft`, `sent`, `approved`, `rejected`, `expired`, `cancelled`.

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-QUO-01 | Orçamento pertence a **uma ordem** e à empresa; numeração própria `ORC-AAAA-NNNNNN` por empresa (mesmo mecanismo de BR-WO-03). Só pode ser criado enquanto a ordem estiver em `open` a `completed`; não em `closed`/`cancelled`. Pode existir no máximo **um** orçamento em `draft` ou `sent` por ordem. | Orçamentos | futuro | Feature: criar 2º orçamento aberto → 409; em ordem `closed` → 409. |
| BR-QUO-02 | Transições: `draft → sent` (envio, `quotes.manage`; exige ≥ 1 item e **total > 0**); `sent → approved` / `sent → rejected` (decisão do cliente, BR-QUO-06); `sent → expired` (sistema, ao passar `valid_until`, opcional); `sent → draft` (retirar para revisão; incrementa `version`); `draft/sent → cancelled`; `approved → cancelled` (ver BR-QUO-09). `approved`, `rejected`, `expired` e `cancelled` são finais (sem retorno); para revisar, cria-se **novo** orçamento (opcionalmente clonando). Qualquer outro par → 409. | Orçamentos | futuro | Feature parametrizado origem×destino como em BR-WO-T00. |
| BR-QUO-03 | Orçamento `sent`, `approved`, `rejected`, `expired` e `cancelled` é **imutável** (itens, valores, descontos). Edição só em `draft`. | Orçamentos | futuro | Feature: editar item de orçamento `sent` → 409. |
| BR-QUO-04 | Cada envio incrementa `version`; a decisão do cliente vincula-se à `version` e ao total apresentados. Decisão sobre `version` desatualizada → 409 (cliente vê o orçamento atual). | Orçamentos | futuro | Feature: cliente aprova `version=1` após retirada/reenvio como `version=2` → 409. |
| BR-QUO-05 | `valid_until` opcional (padrão: 15 dias após o envio, configurável). Job diário marca `expired` os `sent` vencidos (instante em UTC; comparação ao fuso da empresa por data). Orçamento vencido pode ser **clonado** como novo rascunho. | Orçamentos | futuro | Feature/Job: orçamento vencido → `expired`; decisão posterior → 409. |

### 10.2 Aprovação e rejeição

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-QUO-06 | Aprovar/rejeitar é permitido ao Customer **dono da ordem** (`quotes.approve`, portal). Grava em `quote_approvals`: usuário, instante UTC, decisão, `version`, total aprovado, IP e user-agent (evento de segurança), motivo opcional (rejeição). A decisão é **imutável**: não se muda `approved ↔ rejected`; reverter = cancelar (BR-QUO-09) e criar novo orçamento. | Orçamentos | futuro | Feature: cliente decide uma vez; segunda decisão diferente → 409; cliente de outro cliente → 404. |
| BR-QUO-07 | **Idempotência da decisão:** repetir a **mesma** decisão sobre a mesma `version` devolve o resultado original (200) sem novo registro nem nova notificação. Decisões concorrentes: a primeira prevalece, a outra recebe 409. | Orçamentos | futuro | Feature: duplo clique/duas requisições → 1 registro em `quote_approvals`, 1 evento. |
| BR-QUO-08 | **Decisão em nome do cliente** (ex.: aprovação por telefone): `quotes.record_decision` (Owner/Admin), com `channel` ∈ {`phone`, `email`, `in_person`, `other`} e justificativa obrigatória; identificado como "registrado pela empresa" no histórico. | Orçamentos | futuro | Feature: Dispatcher registra decisão → 403; Admin sem justificativa → 422. |
| BR-QUO-09 | Cancelar orçamento `approved` exige `quotes.manage` + motivo e é bloqueado (409) se houver pagamentos não estornados (estornar antes, BR-QUO-16). Orçamento cancelado tem situação de pagamento `cancelled`. | Orçamentos | futuro | Feature: cancelar aprovado com pagamento ativo → 409; após estorno → 200. |
| BR-QUO-10 | Aprovado: a ordem passa a exibir `approved_amount` = soma dos totais dos orçamentos `approved` não cancelados; `estimated_amount` = total do orçamento `sent`/`draft` mais recente (derivados, não editáveis). Antes de versão futura a ordem não tem campos monetários próprios. | Orçamentos | futuro | Unit: dois aprovados (200 + 50) → `approved_amount=250.00`; cancelar um → 200.00. |
| BR-QUO-11 | Fechar ordem (T17) é bloqueado enquanto houver orçamento em `sent` (decisão pendente). Pagamento pendente **não** bloqueia o fechamento. | Orçamentos/OS | futuro | Feature: T17 com orçamento `sent` → 409; com `approved` e pagamento pendente → 200. |
| BR-QUO-12 | Cancelar a ordem cancela automaticamente os orçamentos `draft`/`sent`; orçamento `approved` sem pagamentos também é cancelado; com pagamentos ativos o cancelamento da ordem é bloqueado (409) até estornar. | Orçamentos/OS | futuro | Feature: cenários T02/T13 com orçamentos em cada estado. |

### 10.3 Cálculo, arredondamento e totais

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-QUO-13 | **Algoritmo.** Aritmética decimal exata (BCMath/inteiros em centavos); nunca `float`. Arredondamento **half-up** (0,5 sobe) para 2 casas, aplicado **por item** e **por desconto**; somas não são re-arredondadas. Passos: (1) `bruto_item = round(quantidade × preço_unitário)`; (2) desconto do item, opcional e **exclusivo**: valor fixo `d` **ou** percentual `p` (0–100, até 2 casas) → `desc_item = round(bruto_item × p / 100)`, com `desc_item ≤ bruto_item`; (3) `liquido_item = bruto_item − desc_item`; (4) `subtotal = Σ liquido_item`; (5) desconto do orçamento, opcional: valor fixo ou percentual sobre `subtotal` → `desc_orc = round(subtotal × p / 100)`, com `desc_orc ≤ subtotal`; (6) `total = subtotal − desc_orc` (≥ 0). Sem impostos, taxas ou frete (fora do escopo). | Orçamentos | futuro | Unit: exemplos 1–3 abaixo e propriedade `total == subtotal − desc_orc`, `total ≥ 0`. |
| BR-QUO-14 | Limites: quantidade `> 0` com até 3 casas; preço unitário `≥ 0` com 2 casas; `total ≤ 9.999.999.999,99`. Estouro/valor negativo/mais casas que o permitido → 422. | Orçamentos | futuro | Unit/Feature: valores-limite. |
| BR-QUO-15 | **Totais jamais vêm do cliente (caso 10 da §13.1).** A API não aceita `subtotal`, `total`, `desc_*` calculado, `liquido_item` nem `approved_amount`; se enviados, a requisição é rejeitada (422) ou o campo é ignorado, e o servidor sempre recalcula. A aprovação do cliente referencia `version`+`total` gravados no servidor, não valores do corpo. Cliente (portal) nunca envia preços. | Orçamentos | futuro | Feature (caso 10 da §13.1): `POST/PATCH` com `total=0.01` → recalculado/422; aprovação com `total` forjado → ignorado e aprova o total do servidor. |

**Exemplos resolvidos**

*Exemplo 1, arredondamento por item e desconto percentual no item:*

| Item | Qtd | Preço un. | Bruto = round(qtd×preço) | Desconto | Líquido |
|---|---|---|---|---|---|
| Peça A | 3 | 19,99 | 59,97 | - | 59,97 |
| Mão de obra | 2,5 | 10,05 | 25,125 → **25,13** | 10% → 2,513 → **2,51** | 22,62 |

Subtotal = 59,97 + 22,62 = **82,59**. Desconto fixo do orçamento 5,00 → **Total = 77,59**.
(Observação: `half-even` daria 25,12 no bruto; o produto usa half-up, por isso 25,13.)

*Exemplo 2, desconto percentual do orçamento:*

| Item | Qtd | Preço un. | Líquido |
|---|---|---|---|
| Cabo | 12,5 | 3,30 | 41,25 |
| Disjuntor | 2 | 47,90 | 95,80 |
| Mão de obra | 1,75 | 80,00 | 140,00 |

Subtotal = 41,25 + 95,80 + 140,00 = **277,05**. Desconto do orçamento 7,5%: 277,05 × 0,075 = 20,77875 → **20,78**. **Total = 277,05 − 20,78 = 256,27**.

*Exemplo 3, arredondar por item difere de arredondar o total:*

Três itens idênticos: qtd 0,1 × 3,35 = 0,335 → **0,34** cada. Subtotal = 3 × 0,34 = **1,02** (arredondar só no final daria 1,005 → 1,01, e **não** é o que o produto faz). Desconto do orçamento 10%: 0,102 → **0,10**. **Total = 0,92**.

### 10.4 Situação de pagamento

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-QUO-16 | Pagamentos (`payments`) são **registros manuais** de recebimento (sem dados de cartão): valor `> 0`, método ∈ {`cash`, `pix`, `card`, `transfer`, `other`}, `paid_at`, observação, quem registrou. Só em orçamento `approved` (`payments.manage`). Pagamento não é editável; é **estornado** (`voided_at`, motivo, evento). A soma dos pagamentos não estornados não pode exceder o total (409). | Financeiro | futuro | Feature: pagamento em orçamento `sent` → 409; soma > total → 409; estorno exige motivo. |
| BR-QUO-17 | **Situação de pagamento derivada** (nunca digitada): `cancelled` se o orçamento está `cancelled`; senão `paid` se `Σ pagamentos = total`; `partially_paid` se `0 < Σ < total`; `pending` se `Σ = 0`. Orçamentos não aprovados não têm situação de pagamento (campo nulo). | Financeiro | futuro | Unit: tabela (total, pagamentos, estornos, estado) → situação. |
| BR-QUO-18 | Integração com provedor de pagamento é futuro, atrás de abstração, sem armazenar dados de cartão; webhooks seguem BR-SEC-10. | Financeiro | futuro | Ver BR-SEC-10. |
| BR-QUO-19 | Toda alteração de orçamento/pagamento gera evento de auditoria com antes/depois ("histórico de alterações"). | Financeiro | futuro | Feature: um evento por mudança relevante. |

---

## 11. Notificações

**Escopo:** no MVP somente o **convite de usuário**. O e-mail de mudança de status ao cliente (BR-NOT-03) e o restante são evolução futura.

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-NOT-01 | **Convite de usuário:** e-mail enviado de forma assíncrona (fila) ao convidado com link de aceite (BR-USR-02). Falha de envio não impede criar o convite; o convite aparece como "falha no envio" e pode ser reenviado. | Notificações | MVP | Feature: provedor falha → convite criado, notificação `failed`, reenvio disponível. |
| BR-NOT-02 | Catálogo de eventos e destinatários: **atribuição/reatribuição/desatribuição** → técnico novo (e anterior, nos dois últimos); **agendamento confirmado e reagendamento** → contato da ordem e técnico; **conclusão** → contato da ordem; **cancelamento** → contato da ordem e técnico (se houver); **orçamento enviado** (pedido de aprovação) → contato/usuários de portal do cliente; **decisão de orçamento** → Dispatcher/Owner que criou/gerencia a ordem; **solicitação aberta no portal** → Dispatchers/Admins; **lembrete** (BR-NOT-09). | Notificações | futuro | Feature: um teste por evento verificando destinatário(s), assunto e idioma. |
| BR-NOT-03 | **Opcional (US-NOT-03):** `notify_customer_on_status` (padrão `false`) por empresa, se ligado, o contato da ordem recebe e-mail ao entrar em `scheduled`, `completed` e `cancelled`. | Notificações | futuro | Feature: com a flag desligada nada é enviado; ligada, 3 transições disparam 3 e-mails. |
| BR-NOT-04 | **Outbox transacional:** a notificação é registrada (`queued`) na **mesma transação** do fato gerador e enfileirada somente após o *commit*. Rollback do fato = nenhuma notificação. | Notificações | MVP | Feature: transição que falha no meio → nenhuma linha em `notifications`. |
| BR-NOT-05 | **Ciclo de vida:** `queued → sending → sent`; falhas → `retrying`; esgotadas ou permanentes → `failed`; `skipped` (destinatário optou por não receber ou e-mail suprimido); `cancelled` (condição deixou de valer, ex.: lembrete de ordem reagendada/cancelada). Cada tentativa guarda hora, resultado e erro **sanitizado**. O modo `log`/demonstração (BR-NOT-11) usa o estado `sent` com `provider = 'log'`; **não existe `sent_mock`**. | Notificações | MVP / futuro | Unit: máquina de estados da notificação. |
| BR-NOT-06 | **Retentativa:** até 5 tentativas com *backoff* exponencial e *jitter* (≈ 1 min, 5 min, 30 min, 2 h, 6 h). Erros permanentes (endereço inválido, *hard bounce*) **não** são retentados e vão direto a `failed`. Falhas finais ficam em `failed_jobs`/dead-letter e visíveis a `notifications.view`. | Notificações | MVP / futuro | Feature: provedor falha 2 vezes e depois responde ok → `sent` com 3 tentativas; erro permanente → 1 tentativa e `failed`. |
| BR-NOT-07 | **Idempotência (caso 9 da §13.1):** cada notificação tem `dedup_key` único = hash(`company_id`, evento, entidade, versão/ocorrência, destinatário, canal). Reprocessar o job (retentativa, reentrega da fila ou *replay*) **não** reenvia nem duplica registro. Garantia é *at-least-once* com deduplicação; a janela residual entre "enviar" e "marcar enviado" é documentada como risco aceito, mitigada com chave de idempotência do provedor quando disponível. | Notificações | MVP | Feature (caso 9 da §13.1): executar o mesmo job 2× → 1 envio, 1 registro `sent`. |
| BR-NOT-08 | **Preferências:** usuários internos podem desativar notificações não críticas por evento; convite, pedido de aprovação de orçamento e notificações de segurança **não** podem ser desativadas. Cliente pode optar por não receber lembretes. | Notificações | futuro | Feature: opt-out de lembrete → `skipped`; opt-out de convite não existe. |
| BR-NOT-09 | **Lembretes:** enviados 24 h e 2 h antes de `scheduled_at` ao contato da ordem e ao técnico. Só são enviados se, **no momento do envio**, a ordem ainda estiver `scheduled` com o mesmo `scheduled_at`; senão ficam `cancelled`. Reagendar recria os lembretes. | Notificações | futuro | Feature: reagendar após criar lembrete → antigo `cancelled`, novo criado; lembrete de ordem cancelada não é enviado. |
| BR-NOT-10 | Conteúdo: sem dados sensíveis (sem CPF/CNPJ, sem valores além do necessário no orçamento); datas/horas no fuso da empresa e idioma da empresa/destinatário; links levam a rotas autenticadas e escopadas ao tenant. Log de notificações retido por 180 dias. (retenção sem validação jurídica, BR-SEC-12) | Notificações | futuro | Feature: corpo do e-mail não contém documento; horário renderizado no fuso da empresa. |
| BR-NOT-11 | Envio via **interface** de provedor (trocável). Sem provedor configurado, o modo `log`/mock é **claramente identificado** (aviso na interface de administração e cabeçalho do e-mail), nunca simulado como real. | Notificações | MVP | Feature: sem credenciais, notificação vai para driver `log`; status `sent` com `provider = 'log'` e marca de demonstração visível (**não existe estado `sent_mock`**, `data-model.md` §12). |
| BR-NOT-12 | Isolamento: a fila/job de notificação respeita BR-TEN-07; destinatário é sempre resolvido dentro do tenant. | Notificações | MVP | Feature: job de notificação com destinatário de outro tenant → falha. |

---

## 12. Dashboard e indicadores

### 12.1 Regras comuns

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-DASH-00 | **Regras comuns:** (a) todo indicador é calculado dentro do tenant e do escopo de visibilidade do usuário (BR-PER-04), nunca agrega dados que o usuário não poderia listar; (b) **período** = intervalo `[início, fim)` definido em datas do fuso da empresa e convertido a UTC; padrão = mês corrente até agora; máximo 366 dias; (c) indicadores de **estoque/instantâneo** (abertas, em andamento, atrasadas) ignoram o período e usam o estado atual; (d) data de referência por indicador está explícita abaixo; (e) filtros opcionais: técnico, serviço/categoria, prioridade; (f) divisão por zero → valor `null` exibido como "-" (nunca 0% ou 100%); (g) resultados podem ser cacheados por no máximo 60 s, com chave por tenant + escopo + filtros (BR-TEN-09); (h) Customer não acessa o dashboard. | Dashboard | MVP | Feature: usuários de papéis distintos recebem agregados distintos para os mesmos dados; período em fuso ≠ UTC inclui/exclui corretamente ordens na virada do dia. |

### 12.2 Definição formal de cada indicador

| ID | Indicador | Fórmula / definição | Data de referência e período | Filtros | Quem vê | Fase |
|---|---|---|---|---|---|---|
| BR-DASH-01 | **Ordens abertas** (aguardando execução) | `COUNT(work_orders)` com `status ∈ {open, assigned, scheduled}`; detalhamento por status. | Instantâneo (agora) | técnico, serviço, prioridade | Owner/Admin/Dispatcher: todas; Technician: só as próprias (`assigned`+`scheduled`) | MVP |
| BR-DASH-02 | **Ordens em andamento** | `COUNT` com `status ∈ {in_progress, waiting}`; detalhamento por status. | Instantâneo | idem | idem (Technician: só as próprias) | MVP |
| BR-DASH-03 | **Ordens concluídas no período** | `COUNT` com `status ∈ {completed, closed}` e `completed_at ∈ [início, fim)`. Ordem reaberta (T18) deixa de contar até nova conclusão. | `completed_at` | técnico, serviço, prioridade | todos os papéis com `dashboard.view`; Technician: só as próprias | MVP |
| BR-DASH-04 | **Ordens atrasadas** | `COUNT` conforme BR-WO-14 (`status` não terminal/concluído, `due_at` não nulo, `agora > due_at`, com `due_at` manual no MVP, BR-WO-16). Exibe, junto à contagem, quantas ordens ativas estão **sem prazo** (não entram em "atrasadas"), com atalho de filtro, e sugere definir prazos quando houver ordens sem prazo. Para o Technician a contagem é só texto, sem atalho, porque ele não acessa a lista de ordens. O indicador secundário "visitas atrasadas" (BR-WO-15) é evolução futura. | Instantâneo | técnico, serviço, prioridade | idem | MVP |
| BR-DASH-05 | **Tempo médio de atendimento** | Para cada ordem concluída no período: `tempo_execução = Σ (saída − entrada)` de cada intervalo em `in_progress` (da tabela de histórico de status; **exclui** `waiting`; reaberturas somam intervalos adicionais). Indicador = **média aritmética** em minutos, arredondada a minutos inteiros (half-up), exibida em `h:mm`. Complementar: **tempo médio de resolução** = média de `completed_at − created_at`. | `completed_at ∈ período` | técnico, serviço, prioridade | Owner/Admin/Dispatcher: todas; Technician: só as próprias | futuro |
| BR-DASH-06 | **Cumprimento de SLA** | `100 × (concluídas no período com due_at ≠ null e completed_at ≤ due_at) / (concluídas no período com due_at ≠ null)`, 1 casa decimal (half-up). Ordens `cancelled` excluídas; ordens sem prazo excluídas do numerador e do denominador; denominador 0 → `null`. Oculto se `sla_enabled = false`. | `completed_at` | técnico, serviço, prioridade | Owner/Admin/Dispatcher; Technician: apenas o próprio | futuro |
| BR-DASH-07 | **Ordens por técnico** | `COUNT` de ordens **criadas no período** (`created_at`), `status ≠ cancelled`, agrupadas pelo técnico **atual**; ordens sem técnico formam o grupo "Sem técnico". Detalhamento por status. | `created_at` | serviço, prioridade | Owner/Admin/Dispatcher; **Technician não vê o ranking** (vê só o próprio total) | futuro |
| BR-DASH-08 | **Ordens por tipo de serviço** | `COUNT` de ordens criadas no período (`status ≠ cancelled`), agrupadas por `service_id` (e agregação por categoria). Inclui serviços inativos/arquivados com o nome histórico. | `created_at` | técnico, prioridade | Owner/Admin/Dispatcher; Technician: só as próprias | futuro |
| BR-DASH-09 | **Clientes com maior volume de solicitações** | Top 10 clientes por `COUNT` de ordens criadas no período, **incluindo** `cancelled` (representa solicitações); desempate por nome ascendente; inclui clientes arquivados; cliente anonimizado aparece como "Cliente anonimizado". | `created_at` | serviço, prioridade | Owner/Admin/Dispatcher; **Technician não vê** | futuro |
| BR-DASH-10 | **Receita / orçamentos aprovados** | "Valor aprovado" = `Σ total` de orçamentos `approved` (não cancelados) com decisão em `approved_at ∈ período`; "Valor recebido" = `Σ` pagamentos não estornados com `paid_at ∈ período`. Não é receita contábil. Na moeda da empresa, 2 casas. Só aparece se o módulo financeiro estiver ativo. | `approved_at` / `paid_at` | técnico (da ordem), serviço | Somente quem tem `finance.view` (Owner/Admin/Dispatcher); nunca Technician | futuro |

| ID | Regra | Fase | Verificação |
|---|---|---|---|
| BR-DASH-11 | Cada indicador possui teste unitário de fórmula com conjunto de dados mínimo (incluindo bordas: zero ordens, ordem na virada do período, ordem reaberta, ordem sem prazo, ordem de técnico removido) e teste de feature por papel. | MVP (BR-DASH-01..04) / futuro (BR-DASH-05..10) | Suíte `Dashboard` com uma classe de teste por indicador. |
| BR-DASH-12 | Consultas de dashboard devem usar índices compostos com `company_id` e não gerar N+1; metas de desempenho são medidas e documentadas. | MVP / futuro | Teste de queries (contagem máxima) por endpoint; benchmark registrado com ambiente e volume. |

---

## 13. Segurança e privacidade como regras de negócio

| ID | Enunciado | Módulo | Fase | Verificação |
|---|---|---|---|---|
| BR-SEC-01 | **Validação server-side e mass assignment:** toda entrada passa por Form Request com lista de campos permitidos; campos controlados pelo sistema (`company_id`, `status`, `number`, totais, `created_by`, `assigned_*`, `*_at`) nunca são preenchíveis por requisição. | Segurança | MVP | Arq: nenhum model tenant-owned usa `$guarded = []`; Feature: payload com campos proibidos não os altera. |
| BR-SEC-02 | **Rate limiting (parâmetros iniciais):** login 5 tentativas/min por (e-mail + IP) e 20/min por IP, com atraso progressivo (15 min) após 10 falhas em 15 min; solicitação de reset de senha 3/h por e-mail e 10/h por IP; cadastro público de empresa 5/h por IP; aceite/verificação de convite 10/min por IP; envio de convites 50/h por empresa; geração de URL de upload 30/min por usuário; decisão de orçamento 10/min por usuário; API autenticada 120/min por usuário e 60/min por IP anônimo. Excesso → `429` + `Retry-After`; contadores em Redis, chaveados por tenant quando aplicável. | Segurança | MVP | Feature (caso 7 da §13.1): N+1 requisições seguidas ao login → 429 na (N+1)ª; limite configurável por variável de ambiente. |
| BR-SEC-03 | **Upload (caso 6 da §13.1):** tipos JPEG/PNG/WebP/PDF, máx. 10 MB, verificação por assinatura binária (BR-WO-42), nome original **nunca** usado no caminho do storage (chave = UUID), servido com o `Content-Type` **gravado no banco** (nunca o do objeto), `Content-Disposition: attachment` fora de imagem, `X-Content-Type-Options: nosniff` e `Content-Security-Policy: sandbox`; SVG/HTML/executáveis rejeitados. URL pré-assinada de envio expira em 10 min e é restrita à chave exata (o assinador próprio inclui na assinatura o tipo e o tamanho declarados, que o SDK padrão não assina; a barreira real é a verificação posterior com apagamento do objeto); a entrega é feita pelo endpoint da API, autorizada a cada pedido. Varredura antivírus fica **fora da v1** (risco residual documentado). Risco residual adicional, **só no fallback do ADR-0006**: a URL de download é um token portador válido por 5 min e **não é revogável** após reatribuição/desativação; com a entrega pelo endpoint esse risco não existe. O mecanismo de upload é **PUT pré-assinado**; como o PUT não limita faixa, o tamanho real é verificado após o upload. A entrega de download é feita pelo endpoint da API com `X-Accel-Redirect`, o que mantém o `nosniff` e elimina a URL portadora; o risco residual de URL portadora só existe no fallback do ADR-0006. | Segurança | MVP | Feature (caso 6 da §13.1): `.exe`, 11 MB, `.svg`, falso `.jpg` → rejeitados; URL de download expirada → negada. |
| BR-SEC-04 | **Segredos e dados sensíveis:** segredos só em variáveis de ambiente; logs, mensagens de erro e e-mails **nunca** contêm senha, token, documento (CPF/CNPJ) ou corpo de requisição de autenticação; lista de campos redigidos (`password`, `token`, `document`, `authorization`, cookies) é aplicada no *logger*. | Segurança | MVP | Feature: provocar erro 500 com payload sensível e verificar que o log não contém os valores. |
| BR-SEC-05 | **Conteúdo exibido:** comentários, descrições e nomes são texto puro, escapados na saída; não se aceita HTML. Rich text, se vier, passa por sanitização com lista de permissões. | Segurança | MVP | E2E/Feature: `<script>` em comentário é exibido como texto. |
| BR-SEC-06 | **Autorização por política** em todo endpoint (BR-PER-01); acesso a registro fora do tenant/visibilidade = 404 (BR-TEN-04, BR-PER-04, BR-PER-08). | Segurança | MVP | Casos 1 a 5 (tabela 13.1). |
| BR-SEC-07 | **CORS restrito** a origens da lista de permissão; cookies `Secure`/`HttpOnly`/`SameSite`; CSRF ativo no modo SPA. | Segurança | MVP | Feature: origem não listada recebe cabeçalhos CORS negados; requisição mutável sem token CSRF → 419. |
| BR-SEC-08 | **Idempotência de jobs (caso 9 da §13.1):** todo job é idempotente (reexecução não duplica e-mail, linha, lançamento ou transição); jobs com *retry* usam *backoff* e vão a `failed_jobs` ao esgotar. | Segurança/Confiabilidade | MVP | Feature (caso 9 da §13.1): processar o mesmo job 2× produz o mesmo estado final. |
| BR-SEC-09 | **Preço/total nunca do frontend (caso 10 da §13.1):** ver BR-QUO-15 e BR-QUO-13. Para materiais de ordem, o custo da linha também é calculado no servidor (BR-WO-44). | Segurança | MVP / futuro | Feature (caso 10 da §13.1): requisição com total forjado → recalculado/rejeitado. |
| BR-SEC-10 | **Webhooks de entrada (caso 8 da §13.1):** assinatura validada (HMAC/segredo do provedor) e tolerância de relógio de 5 min; cada `event_id` é processado **uma vez** (tabela de eventos com unicidade); reentrega do mesmo evento responde 2xx sem efeitos colaterais; evento fora de ordem não regride estado. Também vale para `webhook_deliveries` de saída (retentativa com chave de entrega estável). | Segurança | futuro | Feature (caso 8 da §13.1): enviar o mesmo webhook 2× → 1 efeito, 2 respostas 2xx; assinatura inválida → 401. |
| BR-SEC-11 | **Sessões e autenticação:** BR-USR-07, BR-USR-08, BR-USR-09. Autenticação em duas etapas (2FA) para Owner/Admin é recomendada, não obrigatória, na v1 (evolução). | Segurança | MVP | Ver BR-USR. |
| BR-SEC-12 | **Retenção e exclusão de dados, valores iniciais sujeitos a validação jurídica:** audit log 5 anos (BR-AUD-06); ordens, anexos e dados de cliente: enquanto a empresa estiver ativa e, após **encerramento da conta**, 30 dias de carência (exportação disponível) e depois exclusão física completa (incluindo arquivos no storage); registros *soft-deleted* de cliente/serviço/técnico: mantidos enquanto referenciados por ordens; convites: BR-USR-05; tokens de redefinição: 1 h; log de notificações: 180 dias; `failed_jobs`: 30 dias; logs de aplicação/acesso: 90 dias, sem dados sensíveis. Direitos do titular (acesso/exportação, correção, anonimização) tratados numa versão futura (BR-CUS-16). | Privacidade | futuro | Job de retenção: dados simulados além do prazo são removidos, dados dentro do prazo permanecem; exclusão de empresa remove arquivos do storage. |
| BR-SEC-13 | **Dados sensíveis inventariados:** CPF/CNPJ (criptografado + máscara); telefone/e-mail/endereço de clientes (dado pessoal, acesso por permissão, não vai a logs); IP/user-agent (apenas eventos de segurança, guardados em `audit_log_client_data` com purge de 90 dias, sem validação jurídica (BR-SEC-12), exceto o registrado em decisão de orçamento, que segue o prazo do orçamento; logs estruturados de autenticação também 90 dias). Documento de ameaças, mitigação e risco residual é mantido numa versão futura. | Privacidade | futuro | Revisão de checklist de segurança numa versão futura antes do deploy público. |
| BR-SEC-14 | **Auditoria de dependências** e atualização periódica são parte da Definition of Done de cada entrega e do CI. | Segurança | MVP | CI: auditoria de dependências (composer/npm) falha em vulnerabilidade alta. |

### 13.1 Os 10 casos obrigatórios de segurança mapeados a regras

| # | Caso obrigatório | Regras BR-* | Fase | Teste esperado (resumo) |
|---|---|---|---|---|
| 1 | Usuário da Empresa A consulta cliente da Empresa B | BR-TEN-02, BR-TEN-03, BR-TEN-04, BR-TEN-16 | MVP | `GET /customers/{id da B}` autenticado como A → 404 |
| 2 | Usuário da Empresa A atualiza ordem da Empresa B | BR-TEN-04, BR-TEN-05, BR-WO-25 | MVP | `PATCH`/transição em ordem da B → 404 e nenhuma alteração/evento |
| 3 | Técnico acessa ordem não atribuída | BR-PER-04, BR-PER-06, BR-WO-22 | MVP | Técnico A abre/lista/anexa/comenta em ordem do técnico B → 404; após reatribuição, perde acesso |
| 4 | Cliente acessa solicitação de outro cliente | BR-PER-08, BR-QUO-06, BR-TEN-04 | futuro | Customer A pede ordem/orçamento/anexo do cliente B por ID/URL → 404 |
| 5 | Usuário sem permissão executa ação administrativa | BR-PER-01, BR-PER-09, BR-PER-10, BR-USR-03 | MVP | Technician/Dispatcher em `invitations`, `company`, `DELETE customer`, `services.manage` → 403 |
| 6 | Upload de arquivo inválido ou excessivamente grande | BR-WO-42, BR-SEC-03 | MVP | Tipo proibido, 11 MB, falso `.jpg` → 422/`rejected`; nunca baixável |
| 7 | Requisições repetidas a endpoints sensíveis | BR-SEC-02 | MVP | Excesso em login/reset/convite/upload → 429 com `Retry-After` |
| 8 | Webhook duplicado | BR-SEC-10, BR-QUO-07 (decisão idempotente análoga) | futuro | Mesmo `event_id` 2× → 1 efeito; assinatura inválida → 401 |
| 9 | Job reprocessado | BR-SEC-08, BR-NOT-07, BR-TEN-07 | MVP | Mesmo job 2× → mesmo estado final, 1 e-mail |
| 10 | Tentativa de manipular preço ou total pelo frontend | BR-QUO-15, BR-QUO-13, BR-SEC-09, BR-WO-44 | futuro (materiais: MVP) | `total`/`subtotal` forjados → rejeitados/recalculados no servidor |

---

## 14. Glossário

| Termo | Definição |
|---|---|
| **Tenant / Empresa** | Organização cliente do ServiceFlow; unidade de isolamento de dados (`company_id`). |
| **Owner** | Proprietário da empresa; único, com acesso total e exclusivo à assinatura e propriedade. |
| **Administrator** | Gerencia usuários (limitado), cadastros e configurações operacionais da empresa. |
| **Dispatcher** | Despachante/gestor de operações: cria e atribui ordens, agenda, fecha, cancela e reabre, acompanha indicadores (sem `finance.view` e `quotes.*` antes de versão futura). |
| **Technician** | Técnico de campo: usuário com perfil operacional que executa ordens atribuídas a ele. |
| **Customer (usuário de portal)** | Usuário externo vinculado a um cliente; acessa o portal (versão futura). Não confundir com o **cliente** (cadastro). |
| **Cliente (cadastro)** | Pessoa física ou jurídica atendida pela empresa; entidade `customers`. |
| **Contato** | Pessoa de relacionamento de um cliente (`customer_contacts`). |
| **Endereço de atendimento** | Local onde o serviço é executado; pertence ao cliente. |
| **Equipamento / Ativo** | Bem do cliente atendido (tipo, marca, modelo, série); `customer_assets`. |
| **Serviço (catálogo)** | Tipo de serviço oferecido pela empresa, com duração estimada e preço de referência opcional. |
| **Ordem de serviço (OS)** | Registro de um atendimento: o quê, onde, para quem, por quem e em que situação. Numeração `OS-AAAA-NNNNNN`. |
| **Status** | Estado da ordem no workflow: `open`, `assigned`, `scheduled`, `in_progress`, `waiting`, `completed`, `closed`, `cancelled`. |
| **Transição** | Mudança de status por ação explícita, validada e auditada. |
| **Estado terminal** | Estado sem saída: `closed` e `cancelled`. |
| **Atribuição** | Vínculo da ordem a um técnico (MVP) ou equipe (versão futura) responsável. |
| **Agendamento** | Definição da data/hora e duração do atendimento (`scheduled_at` + duração). |
| **Janela de atendimento** | Intervalo `[scheduled_at, scheduled_at + duração)`. |
| **Conflito de agenda** | Sobreposição de janelas do mesmo técnico. |
| **Bloqueio** | Período de indisponibilidade (férias, folga, treinamento, recesso) que impede agendamento. |
| **Prioridade** | `low`, `normal`, `high`, `urgent`. |
| **Prazo / SLA** | Instante-limite de resolução (`due_at`): no MVP, preenchido manualmente por ordem (BR-WO-16); a partir de versão futura, também calculado por prioridade quando o SLA está habilitado (BR-WO-11/12). |
| **Ordem atrasada** | Ordem não concluída cujo `due_at` já passou (BR-WO-14). |
| **Espera (`waiting`)** | Execução pausada por motivo externo (cliente, peça, acesso, aprovação). |
| **Reabertura** | Retorno de `completed` a `in_progress` para retrabalho; `closed` não reabre. |
| **Evidência / Anexo** | Foto ou PDF anexado à ordem. |
| **Material utilizado** | Registro simples de insumo consumido na ordem, sem controle de estoque. |
| **Comentário interno / visível ao cliente** | Nota restrita à equipe vs. nota exibida ao cliente no portal (versão futura). |
| **Orçamento** | Proposta de valores vinculada a uma ordem, com itens, descontos e total. |
| **Aprovação** | Decisão do cliente sobre um orçamento enviado. |
| **Situação de pagamento** | `pending`, `partially_paid`, `paid`, `cancelled`, derivada dos pagamentos registrados. |
| **Half-up** | Arredondamento em que 0,5 arredonda para cima (ex.: 25,125 → 25,13). |
| **Hash cego (blind index)** | HMAC do documento usado para unicidade e busca sem armazenar o valor em claro. |
| **Soft delete** | Arquivamento lógico preservando o histórico. |
| **Idempotência** | Propriedade de repetir uma operação sem efeitos adicionais. |
| **IDOR** | Acesso indevido a objeto por manipulação de identificadores. |
| **Outbox** | Registro do evento/notificação na mesma transação do fato, para envio posterior confiável. |
| **MVP** | Escopo entregue: tenancy, convites, RBAC, clientes, catálogo, técnicos, ordens, dashboard básico. |

---

## 15. Decisões de interpretação

| Tema | Decisão |
|---|---|
| Numeração das ordens | Sequencial por empresa, **sem reinício** anual; o ano é só informativo (BR-WO-03). |
| Equipes | Entram numa versão futura (BR-TEC-02, BR-WO-20). |
| Concessão individual de permissões | Não existe na v1 (BR-PER-02, BR-PER-10). |
| Cancelar e reabrir ordens | Têm permissões próprias: `work_orders.cancel` e `work_orders.reopen`. |
| Valores estimados e aprovados | A ordem não tem campos monetários próprios no MVP; numa versão futura são derivados de orçamentos (BR-QUO-10). |
| SLA durante a espera | O prazo **não pausa** na v1 (BR-WO-13). |
| "Abertas" × "em andamento" no dashboard | Abertas = `open/assigned/scheduled`; em andamento = `in_progress/waiting` (BR-DASH-01/02). |
| Reabertura | `closed` e `cancelled` são terminais; `completed` pode ser reaberto; retrabalho = nova ordem vinculada (BR-WO-T-FINAL, BR-WO-06). |
| Conflito de agenda em equipes | Exige técnico responsável dentro da equipe (BR-SCH-10). |
| Exclusão de ordens | Não há exclusão nem soft delete de ordem (histórico e numeração); o equivalente é **cancelar** (BR-WO-T02..T16). |
| Documento e clientes arquivados | A unicidade considera os arquivados, para evitar duplicidade (BR-CUS-05). |
| Descontos | De item e de orçamento, nessa ordem; arredondamento half-up por item e por desconto (BR-QUO-13). |
| Retenção de dados | Valores iniciais, **sem validação jurídica** (BR-SEC-12). |
| Fechamento e valores para o Dispatcher | O Dispatcher fecha, cancela e reabre; `finance.view` e `quotes.*` só numa versão futura (observação 1 da matriz). |
| Solicitações pelo portal | O cliente escolhe serviço, endereço e equipamento próprios e descreve o problema; prioridade e demais campos internos são definidos pela empresa (BR-WO-05). |
