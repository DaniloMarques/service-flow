# ADR-0006: Storage de arquivos (S3-compatível), MinIO arquivado, upload pré-assinado e entrega com `nosniff`

- **Status:** Aceita
- **Relacionados:** ADR-0002 (prefixo por tenant), ADR-0005 (verificação), ADR-0008 (provedor de produção e domínio), ADR-0012 (versões)

## Contexto

Requisitos:

- **BR-WO-42/43, BR-SEC-03, BR-TEN-08, NFR-SEC-08:** JPEG, PNG, WebP e PDF até 10 MB; upload direto por URL pré-assinada (10 min) restrita a chave exata, tipo e tamanho; download por URL de 5 min só após checar tenant e visibilidade; bucket privado; chave `companies/{company_id}/work-orders/{id}/attachments/{uuid}` sem nome original; verificação por assinatura binária (*magic bytes*) e tamanho real; `nosniff` e `Content-Disposition` na entrega. Sem antivírus na v1. A URL de download é "portadora" e não revogável por 5 min.
- **NFR-PERF-07:** upload não passa pela API. **NFR-PORT-04:** storage atrás de interface; trocar de provedor exige só configuração e um adaptador (verificado com *driver* alternativo). **NFR-PORT-01:** ambiente local reproduzível por Docker Compose.
- **Situação do MinIO:** o repositório do MinIO community foi **arquivado em 25 de abril de 2026**, somente leitura; a edição community só tem código-fonte, sem binários pré-compilados e sem atualizações. Imagem ou binário legado fica sem correções de segurança.
- **Método de upload (BR-SEC-03):** PUT pré-assinado versus POST pré-assinado com `content-length-range`.
- **Cabeçalhos na entrega:** `X-Content-Type-Options: nosniff` não pode ser definido pelos parâmetros de resposta de uma URL pré-assinada do S3; quando o navegador baixa direto do storage, o cabeçalho não existe.

### Fatos das fontes oficiais na data da decisão

| Item | Fato | Fonte |
|---|---|---|
| SeaweedFS | Licença Apache 2.0; gateway S3 com URLs pré-assinadas e upload por POST de navegador listados entre os recursos; modo de desenvolvimento em um container (`weed mini`, porta 8333); desenvolvimento ativo (mais de 22 mil commits, builds de `master`) | github.com/seaweedfs/seaweedfs |
| Garage | Binário único, sem dependências; API S3 com `PostObject`, URLs pré-assinadas (SigV4) e CORS **implementados**; se a política `content-length-range` é aplicada **não consta**; licença e versão não constaram nas páginas lidas (por conhecimento prévio, AGPLv3, **não confirmado**) | garagehq.deuxfleurs.fr (página de compatibilidade S3) |
| RustFS | Licença Apache 2.0; recursos S3 centrais marcados "Available", partes "Preview"; sem versão estável identificada na página; aviso de que o container roda com UID 10001 e de recursos de produção limitados | github.com/rustfs/rustfs |
| Cloudflare R2 | URLs pré-assinadas para GET, HEAD, PUT e DELETE; **POST de formulário não é suportado**; `content-length-range` não mencionado; restrição por `Content-Type` possível (assinado) | developers.cloudflare.com/r2/api/s3/presigned-urls |
| Backblaze B2 (API S3) | URLs pré-assinadas suportadas; **upload de navegador por POST em URL pré-assinada não é suportado** | backblaze.com/docs/cloud-storage-s3-compatible-api |
| MinIO | Arquivado e sem binários | github.com/minio/minio |

Preços e limites gratuitos de provedores gerenciados não entram nesta decisão; são avaliados na escolha do provedor de produção.

## Opções consideradas

### Motor de storage no desenvolvimento local e no CI

**A. SeaweedFS.** Prós: Apache 2.0; mantido; um container; S3 com pré-assinadas e POST; serve também como opção self-hosted em produção. Contras: projeto grande com muitas partes (a compatibilidade S3 é uma camada); configuração de credenciais e *bucket* precisa de um passo de inicialização; endpoint público versus interno e *path-style* precisam de atenção.

**B. Garage.** Prós: leve, pensado para self-hosting, S3 com `PostObject` e CORS; binário único. Contras: exige inicializar o *layout* do cluster mesmo em um nó (passo extra no Compose); licença provavelmente AGPLv3; cobertura de recursos S3 parcial (documentada como tal).

**C. RustFS.** Prós: Apache 2.0; imagem simples. Contras: projeto jovem; estabilidade incerta; partes em "Preview"; maior risco de comportamento divergente. Não recomendado como base sem prova de maturidade.

**D. MinIO (código-fonte community ou imagens legadas).** Prós: era o mais usado; comportamento conhecido. Contras: arquivado, sem binários nem correções de segurança. Rejeitado.

**E. Disco local pelo driver `local` do Laravel com rotas assinadas.** Prós: zero serviço extra; testes mais simples. Contras: upload passa pela API (viola NFR-PERF-07), sem URL pré-assinada S3 real, o código de produção divergiria do local; só serve de teste automatizado (fake do storage do framework), não como ambiente local.

**F. Emulador de AWS (por exemplo LocalStack).** Não avaliado (plano gratuito e licença).

### Armazenamento em produção (evolução futura; aqui só o requisito)

- **P1.** O mesmo motor self-hosted do local (A ou B), no mesmo host da aplicação, com volume e backup. Prós: custo zero adicional; mesmo comportamento do local; controle total de cabeçalhos. Contras: operação e backup por nossa conta.
- **P2.** Serviço gerenciado S3-compatível com plano gratuito (por exemplo R2 ou B2). Prós: sem operar o storage; durabilidade do provedor. Contras: **sem POST pré-assinado nos dois verificados**; limites gratuitos variáveis; cabeçalhos de resposta limitados; o cabeçalho `nosniff` depende de recurso do provedor ou de proxy.
- **P3.** AWS S3. Prós: padrão. Contras: custo e plano gratuito limitado no tempo.

### Método de upload

- **U1. POST pré-assinado com `content-length-range`.** Prós: o storage recusa arquivo acima do limite antes de gravar. Contras: **não funciona em R2 nem em B2**, o que prende o projeto a motores específicos e fere NFR-PORT-04; `content-length-range` depende do motor local.
- **U2. PUT pré-assinado portátil.** A API valida tipo e tamanho declarados (até 10 MB) e pré-assina o PUT da chave exata. O `aws/aws-sdk-php` (usado pelo disco `s3` do Laravel) **não assina** `Content-Type` nem `Content-Length` na URL pré-assinada (ambos estão na lista de exclusão do assinador SigV4; versão 3.336.8). Com o SDK padrão, tipo e tamanho declarados são **só informativos** no momento do PUT. Prós: suportado pelos três provedores e pelos motores locais. Contras: sem faixa de tamanho e, com o SDK padrão, sem tamanho nem tipo exigidos pela assinatura; um arquivo maior ou de outro `Content-Type` pode ser gravado durante os 10 min (mitigação: o job `VerifyAttachment` confere tamanho real por HEAD, assinatura binária e tipo, rejeita e apaga; o tipo servido vem do banco; há limite de 30 pedidos/min por usuário). Para exigir tipo e tamanho já no PUT, é preciso um **assinador próprio** que assine `content-type` e `content-length`.
- **U3. Upload via API (stream).** Prós: controle total. Contras: contraria NFR-PERF-07 e consome PHP-FPM com arquivos de 10 MB. Rejeitado.

### Entrega do download (e `nosniff`)

- **E1. URL pré-assinada direta ao storage com `response-content-type` e `Content-Disposition` forçados** pelos parâmetros de resposta. Prós: simples, não passa pela API nem pelo proxy. Contras: **sem `nosniff`** (NFR-SEC-08 e BR-SEC-03 não são atendidos literalmente); URL portadora por 5 min.
- **E2. Caminho no proxy que repassa a URL assinada ao storage** (por exemplo `location /<bucket>/` com `proxy_pass` e `add_header X-Content-Type-Options nosniff always`, sem reescrever o caminho assinado e preservando o `Host` assinado). Prós: `nosniff` garantido; origem única; mantém "URL temporária". Contras: compatibilidade da assinatura (SigV4 inclui host e caminho) com o proxy a comprovar; o proxy passa a ser parte do caminho dos dados; só vale onde o deploy controla um proxy.
- **E3. Download autorizado pela API com `X-Accel-Redirect` (ou equivalente do proxy):** a API autoriza **a cada requisição** (tenant, visibilidade, estado `available`), responde com um redirecionamento interno e o proxy busca o objeto no storage, acrescentando `nosniff` e `Content-Disposition`. Prós: elimina a URL portadora e não revogável (a reatribuição ou desativação passa a valer na próxima chamada); `nosniff` garantido; sem bytes pela API. Contras: o download deixa de ser "por URL temporária"; exige um proxy com essa capacidade; mais um componente a configurar.
- **E4. API transmitindo o arquivo.** Contras: PHP-FPM ocupado por download. Rejeitado.

## Decisão

1. **MinIO fica fora do projeto**; o ambiente local usa um storage S3-compatível.
2. **Interface única de storage** baseada no driver S3 do Laravel (Flysystem), configuração por variáveis (endpoint interno, endpoint público para assinatura, região, *path-style*, credenciais). Nenhum código depende de um motor específico (NFR-PORT-04). Testes de feature usam o *fake* do framework; testes de integração usam o motor real no CI.
3. **Motor local e do CI: SeaweedFS**, com **Garage** como alternativa. O motor precisa suportar: URL pré-assinada de PUT com `Content-Type` e `Content-Length` assinados (e **recusar** divergência), HEAD, leitura dos primeiros bytes (`Range`), `DELETE`, CORS do bucket, *path-style* e host público diferente do host interno. Um **assinador próprio** inclui `content-type` e `content-length` na assinatura da URL de PUT.
4. **Upload: U2 (PUT pré-assinado portátil)**, porque é o único método comum aos candidatos locais e aos provedores gerenciados considerados; U1 só se o provedor de produção o suportar. O job `VerifyAttachment` é obrigatório em qualquer caso (tamanho real e assinatura binária; divergente: apaga o objeto e marca `rejected`).
5. **Entrega: E3**: a API autoriza **a cada requisição** (`GET /work-orders/{id}/attachments/{attachment_id}/content`, e o logotipo) e responde com `X-Accel-Redirect`; o Nginx busca o objeto no storage e **impõe** a resposta (lista fechada): `Content-Type` **igual ao gravado no banco** (`work_order_attachments.content_type`; o do objeto é ignorado, porque com o SDK padrão o cliente escolhe o `Content-Type` do PUT), `Content-Disposition: attachment` para tipos que não sejam imagem, `X-Content-Type-Options: nosniff` e `Content-Security-Policy: sandbox`. Sem impor o tipo, um arquivo poliglota enviado como `text/html` seria servido inline na origem única do app (XSS armazenado). A `location` interna é `internal;` (inacessível de fora). Elimina a URL "portadora" de 5 min e mantém NFR-SEC-08. **Fallback** (quando o proxy não puder fazer o redirecionamento interno): **E1**, URL pré-assinada direta com `Content-Type` e `Content-Disposition` forçados, verificação por assinatura binária, URL de 5 min e risco aceito (sem `nosniff`, com ajuste de NFR-SEC-08). E2 fica como alternativa intermediária.
6. **Produção:** o requisito é "S3-compatível com URL pré-assinada de PUT, bucket privado, versionamento ou cópia de segurança, CORS e preço compatível" (P2 ou P3, evolução futura). P2 implica U2 (já adotado) e, como o proxy de entrega E3 vale com qualquer motor S3, não força E1.
7. **Regras mantidas:** chave montada só no servidor (`StorageKey`, prefixo do tenant, asserção antes de assinar ou apagar); bucket privado; nenhum objeto público; sem antivírus na v1.

## Consequências

**Positivas**

- Saída do MinIO sem depender de software arquivado.
- Portabilidade real entre motor local e provedores (NFR-PORT-04).
- E3 (adotada) resolve o risco da URL portadora e o `nosniff` de uma vez.

**Negativas**

- Sem faixa de tamanho no upload (U2): a barreira de tamanho é a assinatura de `Content-Length` pelo assinador próprio mais o job de verificação.
- Manutenção de um assinador próprio e da configuração de endpoint público.
- Dependência de proxy (Nginx com `X-Accel-Redirect`) para `nosniff` e para E3; o tráfego de download passa pelo proxy, não pela aplicação PHP.

**Riscos**

- O motor não aplicar `content-length` e `content-type` assinados ou divergir na assinatura SigV4 (mitigado pelos testes contra o motor real e pelo job).
- Poliglota entregue como `text/html` (XSS armazenado) se o `Content-Type` do objeto fosse usado na entrega (mitigado pela imposição do tipo do banco, `attachment`, `nosniff` e `sandbox`; testes ISO-80 e ISO-81).
- Motores novos ou menos comuns (SeaweedFS, Garage) têm menos material de apoio que o MinIO tinha.
- Assinatura SigV4 quebrar atrás do proxy (host e caminho) (mitigado pelos testes contra a stack).
- Licença do Garage (se AGPLv3) exigir análise caso seja usado como serviço para terceiros.

## Notas de implementação

- Motor local e do CI: **SeaweedFS 4.58** (`weed mini`, Apache 2.0).
- O `PutSigner` assina `content-type` e `content-length` e o motor recusa divergência; o fallback E1 não é usado.
- Na entrega (E3), o Nginx recebe no `X-Accel-Redirect` um **GET pré-assinado de 30 s na própria URL** (ele não calcula SigV4 nem assina por cabeçalho), e o `Range` do cliente é ignorado.
- O envio do navegador vai direto à porta do storage (não passa pelo Nginx), com CORS de `PUT` no bucket.

## Referências

- BR-WO-42/43, BR-SEC-03, BR-TEN-08. NFR-SEC-08, NFR-PERF-07, NFR-PORT-01/04.
- [`../async-cache-files.md`](../async-cache-files.md) §4; [`../sequences.md`](../sequences.md) §3.1; [`../system-design.md`](../system-design.md) §5.1; [`../multi-tenancy.md`](../multi-tenancy.md) §7.
- Fontes: https://github.com/seaweedfs/seaweedfs, https://garagehq.deuxfleurs.fr/documentation/reference-manual/s3-compatibility/, https://github.com/rustfs/rustfs, https://developers.cloudflare.com/r2/api/s3/presigned-urls/, https://www.backblaze.com/docs/cloud-storage-s3-compatible-api, https://github.com/minio/minio.
