# Filas, cache, arquivos, observabilidade, backup e testes: ServiceFlow

> Filas, agendador, cache, arquivos, notificações, observabilidade, backup e testes do MVP; versões futuras aparecem só como previsão. Complementa [`system-design.md`](system-design.md) e [`sequences.md`](sequences.md).
> O serviço Redis-compatível é o **Valkey**; o código usa o driver `redis` e variáveis `REDIS_*`. O storage local é S3 compatível (**SeaweedFS**). Metas numéricas citadas são **alvos de projeto**, nunca resultados medidos.

---

## 1. Filas (Redis, implementação Valkey)

### 1.1 Topologia

```mermaid
flowchart LR
    subgraph prod["Produtores"]
        a["API (após o commit)"]
        s["Scheduler"]
    end
    subgraph redis["Valkey (protocolo Redis)"]
        q1["notifications<br/>e-mail de convite e senha"]
        q2["files<br/>verificação de anexos"]
        q3["default<br/>demais jobs"]
        q4["maintenance<br/>limpezas e varreduras"]
    end
    w["Worker<br/>ordem de consumo: notifications, files, default, maintenance"]
    pg[("PostgreSQL<br/>failed_jobs")]
    a --> q1
    a --> q2
    a --> q3
    s --> q2
    s --> q3
    q1 --> w
    q2 --> w
    q3 --> w
    q4 --> w
    w -->|"esgotou tentativas"| pg
```

| Fila | Jobs (MVP) | Prioridade | Tentativas | Backoff | Timeout do job |
|---|---|---|---|---|---|
| `notifications` | `SendInvitationEmail`, `SendPasswordResetMail` | Alta (o usuário está esperando o e-mail) | 5 | aprox. 1 min, 5 min, 30 min, 2 h, 6 h, com *jitter* (BR-NOT-06) | 30 s |
| `files` | `VerifyAttachment`, `CleanupCompanyAttachments` | Média | 3 | 30 s, 2 min, 10 min (NFR-REL-01) | 60 s |
| `default` | `HeartbeatJob` e jobs de domínio sem urgência | Média | 3 | crescente | 60 s |
| `maintenance` | Reservada para limpezas e varreduras longas (nenhum job no MVP) | Baixa | 3 | crescente | 300 s |

- Os quatro perfis acima estão em `config/serviceflow.php` (`queues.profiles`, com a ordem de consumo em `queues.order`) e todo job os aplica pelo trait `UsesQueueProfile` (fila, tentativas, *timeout* e *backoff* do perfil). O *backoff* leva *jitter* de até ±20% em cada atraso (`queues.jitter`, nunca menos de 1 s), para falhas simultâneas não retentarem juntas (BR-NOT-06). O worker é o serviço `queue` do Compose (`queue:work redis --queue=notifications,files,default,maintenance --sleep=3`).
- **`retry_after` do Valkey: 360 s** (`REDIS_QUEUE_RETRY_AFTER`, `config/queue.php`), maior que o maior *timeout* (300 s da `maintenance`) mais folga; o padrão do esqueleto era 90 s e foi corrigido. Um teste confere que `retry_after` é maior que o maior *timeout* dos perfis.
- A prioridade é a **ordem de consumo** do worker (`--queue=notifications,files,default,maintenance`). Com carga pequena do MVP não há risco real de inanição; revisar numa versão futura.
- O tempo de reserva do job na fila (`retry_after`) deve ser **maior** que o maior timeout (300 s mais folga), senão o job é entregue duas vezes enquanto ainda roda. Jobs idempotentes toleram isso, mas evita-se.
- Um processo de worker no MVP; escalar horizontalmente fica fora da v1 (NFR §11).
- **Painel de filas:** **sem Horizon no MVP** (reavaliar numa versão futura). O acompanhamento é por contagem de `failed_jobs`, tamanho das filas e logs (seção 6).

### 1.2 Regras de todo job (BR-SEC-08, BR-TEN-07)

1. **`company_id` obrigatório no construtor.** Job sem `company_id` válido falha sem processar e vai a `failed_jobs`. **Exceção explícita e única:** `SendPasswordResetMail` (e a limpeza de tokens de redefinição) trata uma conta **global** (BR-USR-08) e não tem tenant. Essas classes ficam numa lista fechada de jobs "sem tenant" (verificada por teste de arquitetura, ARQ-07; no MVP é um array em `Arch/CodeTest` com `SendPasswordResetMail` e `HeartbeatJob`, não existe uma interface `NoTenantJob`) e usam payload mínimo: `user_id` e `request_id`, nunca o e-mail em claro nem o token em log. Rodam sem `TenantContext` e sem consultar tabelas de tenant, com o contexto do banco vazio (falha fechado: o RLS não devolve linha de tenant). Idempotência própria por estado do token de redefinição (um só e-mail por token), sem `dedup_key` de tenant. Ver `multi-tenancy.md` §5.2.
2. **Restaurar o contexto de tenant ao iniciar e limpá-lo ao terminar** (middleware de job que usa `try/finally`). O worker é um processo longo: se o contexto não for limpo, o job seguinte herda o tenant anterior. Teste dedicado: dois jobs de empresas diferentes no mesmo processo.
3. **Payload mínimo:** IDs, não objetos nem dados pessoais. Exceção: o token de convite (cifrado, `sequences.md` §4).
4. **Despachar após o commit** (`afterCommit`), nunca dentro da transação aberta, para o job não rodar antes de o dado existir: `after_commit => true` na conexão `redis` de `config/queue.php`, então todo job despachado dentro de uma transação só chega à fila depois do `commit` e nunca no `rollback` (teste `QueueTest`: tamanho da fila 0 dentro da transação, 1 depois do commit, sem entrada após um rollback; `ARQ-07` no `CodeTest`). `VerifyAttachment` também chama `afterCommit()`.
5. **Idempotente por estado**, não por sorte: antes de agir, o job relê a linha e confere o estado (ex.: notificação já `sent` encerra o job; anexo já `available` não reverifica). Transição de estado por `UPDATE ... WHERE status IN (...)` condicional.
6. **`request_id` de origem** propagado no payload para correlacionar logs (NFR-OBS-03).
7. **Sem decisão de regra no job:** nenhum job altera `work_orders.status` (BR-WO-33).
8. **Erro permanente não retenta** (endereço inválido, assinatura de arquivo inválida): marca o estado final e encerra sem consumir tentativas.

### 1.3 Failed jobs

- Tabela `failed_jobs` no PostgreSQL, com UUID, fila, payload e exceção (NFR-REL-02). O payload carrega o `company_id`, então a leitura por empresa é possível (a visibilidade para `notifications.view` é evolução futura).
- Reprocessar é seguro porque o job é idempotente: `queue:retry` (o runbook é evolução futura).
- Retenção 30 dias, poda diária (BR-SEC-12). Indicador de contagem para métricas e alerta (NFR-OBS-05).
- Payload cifrado do job de convite: a exceção registrada **não** pode conter o token (sanitizar mensagem; NFR-OBS-02). **Mecanismo:** `ShouldBeEncrypted` mais `RedactsJobFailures` (usados por `SendInvitationEmail`) e `zend.exception_ignore_args=On` na imagem PHP. A tabela `failed_jobs` está descrita em `data-model.md` §7.25 e a poda diária é `queue:prune-failed --hours=720`.

---

## 2. Agendador (cron) e jobs de manutenção

Um processo `scheduler` (uma só instância), executado como `php artisan schedule:work` no container `scheduler`, que avalia o agendamento e dispara as tarefas devidas **a cada minuto** (mesmo comando no Compose local e na produção; não usar cron do host junto). Tarefas com `withoutOverlapping` e, se houver mais de uma instância, `onOneServer` (usa bloqueio no Valkey). Tarefas **entre empresas** rodam no contexto "de sistema" explícito, em classes marcadas (BR-TEN-14: sem acesso transversal por usuário; só rotinas de sistema, sob teste de arquitetura).

| Tarefa | Frequência | Fila | O que faz | Origem |
|---|---|---|---|---|
| `attachments:cleanup` | A cada hora | `files` (um job por empresa) | Remove anexos não confirmados há mais de 24 h (linha e objeto), apaga o objeto que sobrou de anexos removidos, reenfileira `VerifyAttachment` para os confirmados ainda `pending` há mais de 1 h e apaga objetos sem linha | BR-WO-42 |
| `invitations:prune` | Diária | n/a | Remove fisicamente convites expirados ou aceitos há mais de 30 dias | BR-USR-05 |
| `idempotency:prune` | A cada hora | n/a | Remove `idempotency_keys` vencidas (24 h) | BR-WO-04 |
| `auth:clear-resets` | Diária | n/a | Remove tokens de redefinição de senha expirados (validade de 1 h) | BR-SEC-12 |
| `auth:prune-remember-tokens` | Diária | n/a | Remove aparelhos lembrados vencidos há mais de 7 dias | BR-USR-09 |
| `queue:prune-failed` | Diária | n/a | Poda `failed_jobs` com mais de 30 dias | BR-SEC-12 |
| `heartbeat:scheduler` e `heartbeat:worker` | A cada minuto | `default` (só o do worker) | Grava chaves com TTL curto, usadas pela checagem de saúde do worker e do scheduler (seção 6.4) | NFR-REL-06 |

As tarefas estão em `routes/console.php`, todas com `onOneServer()` (e `withoutOverlapping()` nas de limpeza). O agendador grava a própria marca direto e despacha o `HeartbeatJob`, que na fila `default` grava a do worker. `make schedule-list` e `make heartbeat` mostram o agendamento e a idade das marcas.

Evolução futura:

| Tarefa | Origem |
|---|---|
| Marcar como `failed` os convites com notificação `queued` há mais de 5 min sem tentativa e redespachar os demais tipos | BR-NOT-04 |
| Expirar orçamentos `sent` vencidos (diária) | BR-QUO-05 |
| Despachar lembretes 24 h e 2 h antes da visita (varredura a cada 5 min, conferindo no envio se a ordem ainda está `scheduled` com a mesma data, em vez de jobs atrasados) | BR-NOT-09 |
| Retenção: log de notificações 180 dias, logs de segurança 90 dias, audit log 5 anos, exclusão de empresa encerrada após 30 dias | BR-SEC-12, BR-AUD-06 (**sem validação jurídica**) |
| Reconciliação entre objetos do bucket e linhas do banco, além da limpeza por empresa (opcional) | |

Regras: nenhuma tarefa altera `work_orders.status` (BR-WO-33); cada comando é idempotente e registra quantos itens processou; falha de uma tarefa não impede as demais.

---

## 3. Cache

Princípio (NFR-PERF-10): **só se cacheia com medição que justifique, TTL, chave com tenant e invalidação documentada.** No MVP o cache é mínimo.

### 3.1 O que cachear

| Item | Chave | TTL | Invalidação | Fonte |
|---|---|---|---|---|
| Resultado do dashboard (BR-DASH-01..04) | `t:{company_id}:g{geração}:dashboard:{papel}:{escopo}:{user_id ou all}:{hash}` (montada por `TenantCache`): `escopo` = `company` ou `own`; `user_id` só em `own` (dois técnicos nunca dividem resposta); `hash` = período já resolvido em datas da empresa, técnico, serviço e prioridades em ordem canônica | 60 s (máximo, BR-DASH-00g) | TTL **e** retirada da geração da empresa a cada gravação de ordem, depois do commit | BR-DASH-00, BR-TEN-09 |
| Matriz papel × permissão da empresa | sem cache entre requisições (`PermissionChecker` memoriza durante a requisição) | a requisição | n/a | BR-PER-03 |
| Contadores de rate limit | Do próprio limiter, com tenant quando aplicável | Janela do limite | Expiração | BR-SEC-02 |

O cache do dashboard existe porque o contrato e AC-DSH-05-01 o pedem, não por necessidade de desempenho. A regra de 60 s é teto, não obrigação.

### 3.2 O que NÃO cachear

- **Autorização entre requisições:** vínculo `company_user` ativo e papel valem por requisição; cache atrasaria a desativação imediata (BR-USR-06, BR-TEN-10). Memorizar dentro da mesma requisição é permitido.
- **Qualquer dado sem `company_id` na chave** (BR-TEN-09; teste de arquitetura falha se a chave não tiver prefixo de tenant).
- **CPF/CNPJ, documentos, dados pessoais** e respostas que os contenham.
- **URLs pré-assinadas** (curta duração e portadoras).
- **Respostas HTTP autenticadas** em cache de proxy ou do navegador (`Cache-Control: no-store`).
- **Idempotência e numeração:** ficam no PostgreSQL (atomicidade com o fato), não no Redis.
- **Listas de seleção** (serviços, técnicos) e consultas de listagem: sem cache até haver medição.
- Valores financeiros sem estratégia de invalidação explícita.

### 3.3 Configuração do Redis (Valkey)

- Uma instância, **bancos lógicos separados** para fila, cache e sessão, com prefixos por aplicação e ambiente: cinco conexões lógicas (padrão, cache, sessão, fila, limitadores), nos bancos 0 a 4 em desenvolvimento e 10 a 14 nos testes; `Cache::flush()` não apaga fila nem sessão; AOF ligado, `maxmemory 256mb` e `noeviction` no serviço `valkey`; cliente `phpredis` 6.3.0 (`REDIS_CLIENT=phpredis`). A **sessão** vive no banco lógico de sessão com TTL igual à inatividade. Versão: Valkey 8.1.13 (ADR-0018).
- Política `noeviction` e persistência (AOF) ligadas: a fila não pode perder jobs por pressão de memória nem por reinício. Como o cache usa TTL curto e poucas chaves, `noeviction` é aceitável; se um dia o cache crescer, separar em outra instância com `allkeys-lru`.
- Limpar o cache não pode apagar fila nem sessão (bancos lógicos distintos; o comando de limpeza é restrito ao banco do cache).
- Sem Redis, a API responde erro padronizado e a checagem de saúde acusa (NFR-REL-11).

---

## 4. Arquivos (anexos)

### 4.1 Regras (BR-WO-42/43, BR-SEC-03, BR-TEN-08)

| Item | Regra |
|---|---|
| Tipos | JPEG, PNG, WebP e PDF; SVG, HTML e executáveis rejeitados |
| Tamanho | Máximo 10 MB por arquivo; até 30 arquivos por ordem (BR-WO-42) |
| Privacidade | Bucket privado; nenhum objeto público (BR-TEN-08) |
| Chave no storage | `companies/{company_id}/work-orders/{work_order_id}/attachments/{uuid}`; o nome original **nunca** entra na chave (fica só no banco, sanitizado) |
| Logotipo da empresa | Mesmo pipeline, prefixo `companies/{company_id}/branding/{uuid}`, só imagens |
| Autorização | Quem anexa precisa ver a ordem (BR-PER-04) e ter `work_orders.attach`; visibilidade `customer` exige `work_orders.comment_public`; ordem fechada ou cancelada recusa (`409`, BR-WO-31) |
| Download | Só `available`; entregue **pelo endpoint da API** com `X-Accel-Redirect` e `Content-Type` imposto do banco (4.5), autorizado **a cada pedido** (tenant, visibilidade, estado `available`); `pending` e `rejected` dão `404` (BR-WO-42, NFR-SEC-08) |
| Remoção | Autor remove os próprios; `work_orders.update` remove quaisquer. Soft delete + evento; o objeto é apagado na própria remoção (se a chamada falhar, a limpeza horária tenta de novo) |

### 4.2 Ciclo de vida

```mermaid
stateDiagram-v2
    [*] --> pending : POST da ordem em attachments (URL de PUT, validade 10 min)
    pending --> pending : confirmação (confirmed_at preenchido, "em verificação")
    pending --> available : job: tamanho real e assinatura do arquivo conferem
    pending --> rejected : job: tamanho, assinatura ou tipo divergem (objeto apagado)
    pending --> [*] : sem confirmação em 24 h: job de limpeza remove linha e objeto
    available --> removed : soft delete (autor ou work_orders.update)
    rejected --> [*] : linha mantida para auditoria até a retenção
    removed --> [*]: objeto apagado na remoção (ou pela limpeza horária)
```

Os estados persistidos são `pending`, `available`, `rejected` (BR-WO-42). "Em verificação" é `pending` com `confirmed_at`; a remoção usa soft delete (`deleted_at`).

### 4.3 Envio por PUT pré-assinado

- A API valida nome, tipo e tamanho **declarados** (422), cria a linha `pending` e devolve uma **URL de PUT pré-assinada** com validade de **10 min**, restrita à chave exata (BR-SEC-03). O navegador envia o arquivo direto ao storage, sem passar pela API (NFR-PERF-07).
- **Limitação do assinador padrão:** o disco `s3` do Laravel assina com o `aws/aws-sdk-php`, cuja assinatura SigV4 pré-assinada **não inclui** `Content-Type` nem `Content-Length` entre os cabeçalhos assinados (ambos estão na lista de exclusão do assinador). Com a ferramenta padrão, portanto, **tipo e tamanho declarados seriam só informativos no momento do PUT**: o cliente poderia enviar outro tamanho e outro `Content-Type` durante os 10 min, e o motor não teria o que aplicar.
- **Barreira real (independe do assinador):** o limite verdadeiro é verificado **depois** do envio pelo job `VerifyAttachment` (tamanho real por HEAD, assinatura binária e tipo permitido) e o objeto reprovado é **apagado**; o tipo servido na entrega é sempre o gravado no banco (seção 4.5), nunca o do objeto. Objeto sem `confirm` fica no máximo 24 h (limpeza de órfãos).
- **Assinador próprio:** `App\Modules\Files\Storage\PutSigner` assina a URL de PUT com SigV4 por *query string* sobre o `aws/aws-sdk-php` 3.415.3, por uma subclasse do assinador (`PutSignatureV4`) que remove `content-length` e `content-type` das listas de exclusão; o resultado tem `X-Amz-SignedHeaders=content-length;content-type;host`. O SeaweedFS 4.58 **recusa com `403 SignatureDoesNotMatch`** 11 MB onde se assinou 10, `Content-Type` trocado (inclusive variações de caixa e parâmetros), cabeçalho `Content-Type` ausente e `Content-Length` ausente (*chunked*); o controle com a URL padrão do SDK aceita tudo isso, por isso o assinador existe. A sobrescrita depende de dois métodos *protected* do SDK: uma atualização que os renomeie quebra os testes de assinatura (`PutSignerTest`), que existem para avisar. A URL de PUT vale 10 min e é reutilizável; por isso a verificação guarda o `ETag` do objeto e a entrega o confere (`ObjectSeal`): um objeto trocado depois da verificação não é entregue.
- **PUT pré-assinado** (ADR-0006) em vez de POST com `content-length-range`: é o único método comum aos motores locais candidatos e aos provedores gerenciados considerados (o B2 não aceita POST de formulário), o que atende NFR-PORT-04. O PUT não define faixa de tamanho.
- Sempre, o job `VerifyAttachment` confere o **tamanho real** (HEAD) e a **assinatura binária** (primeiros bytes) contra o tipo declarado e contra a lista de tipos permitidos: JPEG (`FF D8 FF`), PNG (`89 50 4E 47`), WebP (`RIFF....WEBP`), PDF (`%PDF-`). Divergência: remove o objeto e marca `rejected` com motivo.
- O limite de 30 arquivos por ordem e o rate limit de 30 pedidos/min por usuário valem no pedido da URL.

### 4.4 Ambiente local (storage S3 compatível, SeaweedFS)

- API e worker usam o endpoint interno (`storage:8333`, `AWS_ENDPOINT`); o navegador usa a URL assinada de PUT com o host **público** (`http://localhost:8334`, `STORAGE_PUBLIC_ENDPOINT`, a porta publicada pelo Compose). A API tem um cliente de assinatura com o endpoint público; *path-style* confirmado; o CORS do bucket libera só `PUT` das origens `http://localhost:8088` e `https://localhost:8443`, e o envio do navegador vai direto à 8334, sem passar pelo Nginx. Como o SigV4 assina o `Host`, a mesma URL enviada com o `Host` do contêiner é recusada.
- **Não existe `storage-init`:** os buckets `serviceflow` e `serviceflow-test` são criados pelo próprio motor na partida (`-bucket`, com `-s3.autoCreateBucket=false`) e o CORS é aplicado por `make storage-prepare` (`php artisan storage:prepare`, idempotente, também chamado por `make up`).
- Motor local: **SeaweedFS 4.58** (`weed mini`, Apache 2.0, imagem `chrislusf/seaweedfs:4.58`). O código usa só o disco `s3` do Laravel (mais o assinador próprio do 4.3), sem dependência de motor. Uma credencial administradora única (valores falsos de desenvolvimento no `.env.example`); o bucket é privado e requisição anônima recebe `403`.

### 4.5 Entrega pelo endpoint da API e risco residual

- **Entrega:** `GET .../attachments/{attachment_id}/content` (e `GET /companies/current/logo`) checa sessão, tenant, visibilidade e estado **a cada requisição** e responde `200` com o cabeçalho `X-Accel-Redirect` para uma `location` **interna** do Nginx; o proxy busca o objeto no storage e **impõe** os cabeçalhos da resposta (lista fechada): `Content-Type` **igual ao gravado em `work_order_attachments.content_type`** (o `Content-Type` do objeto no storage é **ignorado**, por exemplo com `proxy_hide_header Content-Type` e `add_header`), `Content-Disposition: attachment` para todo tipo que não seja imagem (PDF baixa, não abre inline; imagem exibida por `<img>` não precisa de `inline`), `X-Content-Type-Options: nosniff` e `Content-Security-Policy: sandbox`. Sem isso, um arquivo poliglota (assinatura de JPEG ou PDF válida, enviado com `Content-Type: text/html`) seria servido inline na origem única do app e executaria script com a sessão do usuário. A `location` interna é `internal;` no Nginx, portanto **inacessível de fora** (404). Os bytes não passam pelo PHP-FPM. Não há URL "portadora" nas mãos do cliente: reatribuição ou desativação valem na próxima chamada. Atende NFR-SEC-08 (`nosniff`).
- **Implementação:** `AttachmentDelivery::response()` recebe um anexo **já autorizado** pelo chamador (tenant, visibilidade, permissão) e responde `200` sem corpo com `X-Accel-Redirect: /_storage/<bucket>/<chave>?<GET pré-assinado>`, `Content-Type` do banco (só um dos quatro tipos permitidos; outro vira `404`), `Content-Disposition: attachment` fora de imagem e `Cache-Control: private, no-store`. O GET pré-assinado vale **30 s** para o host interno (`storage:8333`): o Nginx não calcula SigV4, então a URL assinada viaja só dentro do cabeçalho `X-Accel-Redirect` (que o Nginx não repassa ao cliente), e em erro de conexão com o *upstream* ela pode aparecer no `error_log` do Nginx (expira em 30 s e só serve na rede do Compose). A `location /_storage/` do Nginx (`infra/nginx/snippets/app.conf`) é `internal` (acesso direto: `404`, ISO-81), **não repassa nenhum cabeçalho nem corpo do cliente** (`proxy_pass_request_headers off`: sem cookie, sem `Authorization`, sem `Range`), esconde todos os cabeçalhos do objeto que definem tipo, cache e internos do storage (`proxy_hide_header`) e acrescenta `nosniff`, `Content-Security-Policy: sandbox`, `Referrer-Policy`, `X-Frame-Options` e `X-Request-Id` com `add_header ... always`. O objeto guardado como `text/html` sai com o tipo do banco (ISO-80, JPEG e PDF poliglotas). Recusa por conta própria, sempre como `404 not_found`: anexo que não está `available`, removido, de outra empresa, com chave fora de `companies/{company_id}/` (ISO-58) ou com tipo fora dos quatro. **O `Range` do cliente é ignorado** (arquivo inteiro; anexos têm até 10 MB). Na rota do Next, `proxy_ignore_headers X-Accel-Redirect` impede que o servidor do Next dê uma instrução por cabeçalho de resposta. O endpoint dos anexos é `GET /api/v1/work-orders/{work_order_id}/attachments/{attachment_id}/content`; a rota de prova `GET /api/v1/poc/attachments/{id}/content` só é ligada por `FILES_POC_ROUTES` (padrão `false`, nunca em produção).
- **Sem antivírus na v1**: mitigação por tipo, assinatura, tamanho, `Content-Disposition` e `nosniff`.

### 4.6 Limpeza e retenção

- Pendentes órfãos: job horário remove os não confirmados com mais de 24 h (seção 2).
- Retenção após encerramento de conta (30 dias de carência, exclusão física inclusive no storage) é evolução futura e **sem validação jurídica** (BR-SEC-12).
- Backup e restauração dos arquivos: seção 7.

---

## 5. Notificações

| Aspecto | Desenho | Fonte |
|---|---|---|
| Canais | **E-mail** apenas, atrás de uma interface (`NotificationChannel`/driver de e-mail). Sem push, SMS nem sino na v1 (sino oculto) | BR-NOT-11 |
| Drivers | Mailpit (SMTP) local; provedor transacional gratuito numa versão futura; driver `log`/mock **identificado** quando não há credenciais (aviso na interface de administração e cabeçalho do e-mail), nunca simulado como real | BR-NOT-11 |
| MVP | Convite de usuário e redefinição de senha. Mudança de status e demais eventos são evolução futura | BR-NOT-01 |
| Outbox | Linha em `notifications` (`queued`) na mesma transação do fato; job despachado após o commit | BR-NOT-04 |
| Ciclo de vida | `queued, sending, sent`; falhas `retrying`; esgotadas ou permanentes `failed`; `skipped` (opt-out ou e-mail suprimido); `cancelled` (condição deixou de valer) | BR-NOT-05 |
| Idempotência | `dedup_key` único = hash(`company_id`, evento, entidade, versão, destinatário, canal) mais guarda de estado | BR-NOT-07 |
| Retentativa | Até 5, backoff exponencial com *jitter*; erro permanente não retenta | BR-NOT-06 |
| Conteúdo | Sem CPF/CNPJ; horário no fuso da empresa; idioma da empresa ou do destinatário; links para rotas autenticadas do tenant | BR-NOT-10 |
| Isolamento | Destinatário resolvido dentro do tenant; job sem `company_id` falha | BR-NOT-12, BR-TEN-07 |
| Preferências | Opt-out por evento para notificações não críticas; convite, pedido de aprovação e segurança não são desativáveis; cliente pode não receber lembretes | BR-NOT-08 |
| Catálogo futuro | Atribuição, agendamento, reagendamento, conclusão, cancelamento, orçamento enviado, decisão de orçamento, solicitação do portal, lembretes | BR-NOT-02/03/09 |
| Retenção do log | 180 dias (sem validação jurídica) | BR-NOT-10 |
| Falha de entrega | Nunca bloqueia a operação principal; vira estado visível e reenvio | BR-NOT-01, NFR-REL-11 |

Risco residual: janela *at-least-once* entre enviar e marcar `sent` (BR-NOT-07). Se o provedor aceitar chave de idempotência, usá-la.

---

## 6. Observabilidade

### 6.1 Logs estruturados (NFR-OBS-01..04, BR-SEC-04)

- Formato **JSON** em stdout (coletado pelo Docker ou pela plataforma), campos mínimos: `timestamp` (UTC), `level`, `message`, `request_id`, `env`.
- Contexto adicionado por middleware: `company_id` e `user_id` (IDs, **nunca** e-mail ou nome); em jobs: nome, `job_id`, tentativa e o `request_id` de origem.
- `request_id`: aceito do proxy quando válido; senão gerado na API. Devolvido em `X-Request-Id` e no corpo dos erros (NFR-REL-05). O Next.js repassa o mesmo ID nas chamadas SSR.
- **Redação** no logger: `password`, `token`, `document`, `authorization`, cookies, corpo de requisições de autenticação (BR-SEC-04). Teste que provoca erro 500 com payload sensível e confere o log.
- Níveis: 5xx como `error`; 4xx esperados (validação, 404) não são `error`; produção em `info` ou acima (NFR-OBS-04).
- Retenção de logs: 90 dias sem dados sensíveis (BR-SEC-12, sem validação jurídica).

### 6.2 Error tracking

Evolução futura (Sentry plano gratuito ou alternativa, atrás de uma interface fina, com as mesmas regras de redação). Até lá: logs estruturados mais `failed_jobs`. Se não houver opção dentro do orçamento, documentar a limitação (NFR-OBS-06).

### 6.3 Métricas (NFR-OBS-05)

Alvo: latência por rota (p50/p95), taxa de 5xx, tamanho das filas e `failed_jobs`, saúde do banco e do Redis, uso de cache. A ferramenta de métricas é evolução futura, sem custo obrigatório (candidatas: painel nativo do framework, exportador Prometheus, métricas derivadas dos logs). No MVP basta a contagem de jobs falhos e as checagens de saúde.

### 6.4 Health checks (NFR-REL-06)

| Endpoint | Conteúdo | Quem vê |
|---|---|---|
| `GET /api/health/live` | App responde (processo vivo) | Público, resposta mínima |
| `GET /api/health/ready` | Banco, Redis, **worker** (chave de `heartbeat` com TTL de 3 min, escrita a cada minuto pelo `HeartbeatJob` que o scheduler despacha) e scheduler (marca própria, mesmo TTL). O storage não é verificado (o `ReadinessChecker` tem quatro verificações) | `200` com `{data: {status, checks}}` ou `503` Problem Details `service_unavailable` sem nome da dependência nem mensagem de erro (só a classe da exceção vai ao log); detalhe só autenticado ou na rede interna |

- Não expor versões, hosts nem mensagens de erro no endpoint público.
- Queda de dependência detectável em até 30 s (alvo, NFR-REL-06). Compose e deploy usam estes endpoints como *health check*.

---

## 7. Backup e restauração (NFR-REL-07/08/09; detalhes operacionais numa versão futura)

| Item | Estratégia | Alvo |
|---|---|---|
| PostgreSQL | Dump lógico agendado diariamente (formato que permita restauração seletiva), com retenção de pelo menos 7 diários, **fora do host** e criptografado em repouso. Sem PITR nem replicação na v1 | RPO 24 h, RTO 2 h (NFR-REL-07/08) |
| Arquivos (S3) | Versionamento do bucket ou cópia agendada para outro destino; restauração de 1 anexo exercitada | RPO 24 h (NFR-REL-09) |
| Redis (Valkey) | **Não** é backup de dado: fila e cache são recuperáveis; sessões perdidas só deslogam. AOF evita perder jobs em reinício | n/a |
| Segredos | `APP_KEY` e a chave do hash cego do CPF/CNPJ guardadas em cofre separado e versionadas fora do repositório. **Perder a `APP_KEY` torna os documentos criptografados irrecuperáveis** (chave do hash cego distinta da `APP_KEY`, para rotacionar uma sem perder a outra) | |
| Teste de restauração | Exercício cronometrado em ambiente limpo, com verificação de integridade (contagem de linhas por tabela-chave e consulta de sanidade). **Backup que nunca foi restaurado não conta** | n/a |
| Migrations | Antes de migration em produção, garantir backup recente; migrations destrutivas só por passo explícito (NFR-REL-10) | |
| Dados de demonstração | O ambiente demo usa dados fictícios; dump de produção nunca vai para desenvolvimento sem anonimização (NFR-PRIV-05) | |

Os guias operacionais de backup, restauração e rollback são evolução futura.

---

## 8. Estratégia de testes

### 8.1 Pirâmide

```mermaid
flowchart TB
    e2e["E2E (poucos, lentos)<br/>fluxos essenciais<br/>Playwright"]
    feat["Feature e API (a maior parte)<br/>PostgreSQL e Redis reais<br/>Policies, workflow, jobs, notificações, upload, idempotência, isolamento"]
    unit["Unitários e de arquitetura (muitos, rápidos)<br/>dinheiro, CPF/CNPJ, máquina de estados, regras de domínio<br/>testes de arquitetura"]
    front["Frontend: componentes e formulários<br/>loading, vazio, erro, permissões na UI, axe"]
    e2e --- feat
    feat --- unit
    front --- feat
```

| Nível | Conteúdo | Ferramenta |
|---|---|---|
| Unitário (backend) | Arredondamento half-up e cálculo de material (BR-WO-44), validador de CPF/CNPJ (BR-CUS-02/03), matriz de transições (64 pares, BR-WO-T00), cálculo de "atrasada" (BR-WO-14), política de senha, assinatura de arquivo | Pest |
| Integração e feature (backend) | Persistência, API, Policies por papel (200/403/404), workflow por transição (BR-WO-T01..T18: caminho feliz, 403, 422, 404, 409), numeração concorrente, jobs e eventos, outbox, upload, idempotência, rate limit, contrato de erros | Mesma, com **PostgreSQL real** (não SQLite: usa `FOR UPDATE`, índices parciais, restrições compostas) |
| Arquitetura | Ver 8.3 | Pest Arch |
| Frontend | Componentes, formulários e validação, estados loading/vazio/erro, permissões na UI (sem substituir o backend), acessibilidade com axe, i18n sem texto fixo | Vitest e Testing Library, com mock de API |
| E2E | Fluxos: cadastro de empresa, login, cliente, serviço, técnico, criação de ordem, atribuição e agendamento, status, conclusão, portal do cliente (evolução futura), **acesso indevido a outro tenant**. Também somente por teclado (NFR-A11Y-02) e axe nas telas principais | Playwright |
| Desempenho | Evolução futura: suíte de carga pequena sobre DEMO-M, respeitando o rate limit | k6 ou equivalente |

### 8.2 Testes de isolamento multi-tenant (BR-TEN-16, NFR-SEC-02)

- **Matriz gerada da lista de rotas:** para cada endpoint tenant-owned, um usuário da Empresa A faz GET/PATCH/DELETE/ação sobre ID da Empresa B e espera `404` e **nenhum efeito** (nenhuma linha alterada, nenhum evento). Rota nova sem teste falha o CI (auditoria).
- **Escopo global desligado:** com o escopo removido, a Policy ainda nega (BR-TEN-03).
- **Visibilidade:** Technician A não vê ordem do técnico B; após reatribuição, perde o acesso (BR-PER-04).
- **Referências cruzadas:** criar ordem com `address_id` de outra empresa dá `422`; FK composta barra no banco (BR-TEN-05).
- **Jobs:** job sem `company_id` falha; dois jobs de empresas diferentes no mesmo processo não vazam contexto (BR-TEN-07).
- **Cache, arquivos e idempotência:** chave de cache sempre com tenant; URL de download de outra empresa: `404`; mesma `Idempotency-Key` em outro usuário ou empresa não devolve a ordem alheia (BR-WO-04).
- **Entrega de arquivos:** (1) arquivo poliglota (assinatura de JPEG ou PDF válida) enviado por PUT com `Content-Type: text/html` **nunca** é entregue como `text/html`: a resposta traz o `Content-Type` gravado no banco, `nosniff`, `Content-Security-Policy: sandbox` e, fora de imagem, `Content-Disposition: attachment` (ISO-80); (2) a `location` interna do Nginx usada pelo `X-Accel-Redirect` é inacessível de fora e responde 404 a acesso direto (ISO-81).
- **E2E:** tentativa de acesso indevido a dados de outro tenant pela interface.

### 8.3 Testes de arquitetura (auditorias automáticas)

- Toda rota `/api/v1` tem autenticação e autorização, exceto a lista pública (BR-PER-01).
- Toda tabela tenant-owned tem `company_id NOT NULL`; exceções listadas (BR-TEN-01).
- Nenhum modelo tenant-owned com `$guarded = []`; escritas via Form Request (BR-SEC-01, NFR-SEC-04).
- Chaves de cache com prefixo de tenant (BR-TEN-09); jobs exigem `company_id` (BR-TEN-07).
- Nenhum job ou comando altera `work_orders.status` (BR-WO-33).
- Dependências entre módulos conforme `system-design.md` §3.1 (NFR-MNT-10).
- Uso do "modo sem escopo de tenant" apenas nas classes de sistema listadas.
- Coleções paginadas (NFR-PERF-06) e contagem máxima de queries por endpoint (NFR-PERF-05, `preventLazyLoading` em teste).

### 8.4 Concorrência e idempotência

- Testes de concorrência (numeração: 50 criações paralelas por empresa; duas transições simultâneas; mesma `Idempotency-Key`) precisam de **conexões reais em paralelo**, portanto **não** podem rodar dentro de transação revertida por teste. Ficam em um grupo próprio (`tests/Feature/Concurrency`), com processos reais e limpeza própria.
- Jobs: executar o mesmo job duas vezes e verificar o mesmo estado final e um só e-mail. Falha transitória na 2ª tentativa; permanente vai a `failed_jobs`.

### 8.5 O que roda no CI (NFR-DEP-01)

```mermaid
flowchart LR
    pr["Pull request"] --> fmt["Formatação e lint<br/>PHP e TypeScript"]
    pr --> sa["Análise estática e tsc"]
    pr --> sec["Auditoria de dependências<br/>e varredura de segredos"]
    fmt --> be["Testes backend<br/>PostgreSQL e Redis como serviços"]
    sa --> be
    be --> mig["Migrations do zero<br/>(e sobre dump)"]
    fmt --> fe["Testes frontend e build"]
    be --> arch["Testes de arquitetura<br/>e de isolamento"]
    fe --> e2e["E2E essenciais<br/>Compose com a stack"]
    mig --> e2e
```

- Todos bloqueiam o merge (branch principal protegida). Meta do pipeline: até 15 min (NFR-DEP-03, alvo).
- No PR rodam os E2E **essenciais**: o job `stack` do `.github/workflows/ci.yml` roda `make test-e2e-essential` (Chromium real: login e sair com o cookie `__Host-` e `Secure` no HTTPS, página protegida sem sessão, sessão expirada por navegação e por chamada de API, em HTTP e HTTPS) mais as provas `verify-auth`, `verify-ssr-guard`, `verify-storage`, `verify-delivery`, `verify-queues` e `check-log-redaction`; o conjunto completo (`make verify-all`, com `test-e2e` e `verify-auth-browser`) fica no job manual `stack-full`.
- Storage e e-mail: nos testes de feature usar *fakes* (storage e e-mail do framework) e, em poucos testes de integração, o storage S3 compatível local (SeaweedFS) e o Mailpit reais em serviços do CI; o E2E lê o Mailpit para obter os links enviados por e-mail.
- Cobertura: piso por camada e **100% das regras críticas** com caso feliz e de erro (NFR-MNT-01/02, alvos); teste de ordem aleatória (NFR-MNT-06). Nenhum teste depende de internet.
- Dados: seeder determinístico com duas empresas (isolamento) e dados fictícios (NFR-PORT-03, NFR-PRIV-05).
- Não reduzir regras nem desabilitar verificações só para passar o pipeline.
