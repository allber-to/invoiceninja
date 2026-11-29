> **Story 008 implementada:** veja [relatório por critério e comparação WHMCS](README-008.md) e [evidência](evidence-008.txt). O comando abaixo executa a regressão completa 006 + 007 + 008.

> **Story 007 implementada:** veja [relatório, decisões e critérios](README-007.md) e [execução completa](evidence-007.txt). A suíte abaixo agora cobre 006 + 007. A seção histórica da 006 foi preservada; a chave primária foi consolidada na migração 000006 e a 000007 foi removida na 007.

# Story 006 — implementação e evidência

**Story 010:** `PAGARME_TEST_IMAGE=allberto-backend:010-arm64 python3 tests/Pagarme/run.py`
usa o driver da imagem pronta e monta somente `tests/Pagarme`; migração e registro do
gateway ficam a cargo do entrypoint. `python3 tests/Pagarme/image_check.py arm64`
(ou `amd64`) verifica volumes, reinício, reversão e Carbon/FPM; `--runtime-only`
repete apenas a subida nova, sondas e verificações da 009A. O pacote é produzido por
`python3 scripts/package-pagarme.py /destino/overlay.tar.gz`, com autoverificação em
`python3 tests/Pagarme/package_check.py`. `python3 tests/Pagarme/fpm_check.py` aquece
as duas variantes do FPM por HTTP em uma sonda sem banco/bootstrap Laravel.
Resultados e ressalvas: `evidence-010.txt`.

Backend da story 006 na branch `luizstay/feat-pagarme`, com rodada de correções sobre `9d605e4` após as revisões de Fable e Astra. O critério 7 aceita o contrato administrativo nativo, conforme esclarecimento da story. O frontend está aplicado no working tree de `stingaree`, sem commit; `frontend.patch` acompanha o diff atualizado. Nova revisão dos CTOs e homologação real (011) permanecem pendentes.

## Executar

```sh
PLAYWRIGHT_MODULE=/caminho/para/playwright/index.mjs python3 tests/Pagarme/run.py
```

Requisitos: Docker com contexto `desktop-linux`, Python 3, Node, Chrome e Playwright já instalado. `PLAYWRIGHT_MODULE` pode ser omitido se `playwright` estiver disponível na resolução normal do Node. O workspace de documentação é lido em `/Users/luizgustavoavila/orca/workspaces/allberto/stingaree`; em outra máquina, indicar `ALLBERTO_DOCS`.

O runner combina `local-backend/compose.yml` com um overlay temporário. Usa a imagem oficial fixada em `sha256:05efd0913eb0d72d0246ec96d6cb6adf5ac3d3e59b9b91514b9f64b892f21c92`, monta somente os arquivos da implementação e sobe MySQL, Redis, nginx e um stub Node. A aplicação fica na rede interna; o único endpoint exposto é `http://localhost:8016`. Credenciais locais são geradas para essa execução. Nenhuma credencial real é usada.

A suíte não executa os testes upstream nem reseta contas existentes. Cria o projeto Docker `allberto-pagarme-006`, recusa reutilizar containers existentes desse projeto e remove seus containers, redes e volumes no `finally`. A saída consolidada da execução concluída está em [evidence.txt](evidence.txt).

O runner executa efetivamente:

- `docker --context desktop-linux compose ... exec -T app php artisan migrate --force` e `php artisan pagarme:ensure-gateway`.
- `php -l` nos 16 arquivos PHP/Blade novos ou alterados, dentro da imagem oficial (PHP 8.5.12). As views também são compiladas e servidas no fluxo real do portal.
- `docker --context desktop-linux run --rm --network none ... php:8.3-cli php tests/Pagarme/pure.php` com as dependências da imagem oficial, montadas em modo de leitura; executado em PHP 8.3.36.
- `php artisan config:cache` antes dos fluxos, verificando o uso da URL do stub pela nova chave `pagarme.api_base_url`.
- `node tests/Pagarme/browser.mjs`, com login administrativo por API, clientes fictícios e Chrome acessando o portal real. GET/HEAD na rota nativa de confirmação retornam 405; POST sem CSRF é rejeitado pelo middleware nativo (302 com mensagem de token expirado), e token apenas na query não cadastra cartão. Todos são verificados sem chamadas ao stub nem tokens criados.
- `php tests/Pagarme/integration.php checks`: migração repetida, cache, credenciais e trava Redis.
- `php tests/Pagarme/integration.php audit`: busca em todas as tabelas e nos logs da aplicação; dados procurados fornecidos em memória por stdin, sem gravar seus valores.
- Busca adicional nos logs dos containers e nas respostas HTML do portal; `docker compose ... down --volumes --remove-orphans`.

Verificações complementares: `git diff --check`, `node --check` nos dois scripts JavaScript e `git apply --reverse --check` do patch sobre o frontend aplicado. A validação do frontend usa `node:22`, `npm ci` em uma cópia temporária, `npx tsc --noEmit --incremental false`, `npm run lint` e `npm test -- tests/unit/gateway-type-icon.test.ts`; saída em [frontend-evidence.txt](frontend-evidence.txt). Não instala `node_modules` no workspace.

Resultado da rodada de correção: suíte backend completa com **exit 0**; TypeScript com **exit 0**; lint com **exit 0** (1.787 arquivos); teste React com **2 testes aprovados**. A instalação temporária por `npm ci` também terminou com exit 0 e a cópia foi removida. `git diff --check`, sintaxe dos scripts Node e correspondência do patch com o working tree passaram.

## Critérios de aceite

| Critério | Resultado | Evidência real |
|---|---|---|
| 1. Gateway e credenciais | Atendido no backend/API; UI administrativa não executada | `browser.mjs`: `GET /api/v1/statics` contém 9001 visível, provider e três campos; `POST /api/v1/company_gateways` retorna 200. `integration.php audit` confirma persistência criptografada e recuperação da configuração. O React gera os campos por `fields`, mas a tela administrativa não foi validada visualmente. |
| 2. Cadastro sem PAN/CVV no backend e exibição | Portal/API e renderização do componente React cobertos; painel completo não exercitado | Chrome usa o script oficial com a tokenização interceptada. O POST ao portal contém apenas CSRF e token; o stub recebe `token`. O cartão aparece no portal e na API usada pelo painel com `card_id`, `customer_id`, bandeira, final e validade corretos. O teste React verifica Visa, o alias Amex/American Express e o fallback textual para Elo, Hipercard e bandeiras novas. O backend aceita bandeira saneada em minúsculas, limitada a `[a-z0-9 _-]` e 30 caracteres, com `unknown` se vazia; id, final e validade continuam estritos. |
| 3. Cliente sem documento | Atendido | GET não oferece o formulário/script; POST direto também é bloqueado. Contadores de tokenização e chamadas ao stub não aumentam. Mensagem pede CPF/CNPJ. |
| 4. Reutilizar cliente | Atendido | Segundo cartão mantém `cus_Stub1`; somente um POST de cliente no stub. Uma recusa 412 do primeiro cartão de outro cliente preserva `cus_Stub2` para a tentativa seguinte. |
| 5. Remover cartão | Atendido | Clique no portal produz DELETE em `/customers/cus_Stub1/cards/card_Stub1` e remove o registro local. Com DELETE 503, o registro local também sai e há log tipo 9001. |
| 6. Métodos do gateway | Atendido | `pure.php`: cartão, `refund=true`, `token_billing=true` e eventos. Também conferidos em `/api/v1/statics`. |
| 7. Ausência de dados sensíveis | Atendido conforme critério esclarecido | PAN=0, CVV=0 e segredo em texto claro=0 em todas as tabelas, logs e respostas do portal. A chave criptografada no banco e a devolução administrativa de `secretKey` são exceções nativas aceitas pelos CTOs; a suíte verifica ambas sem imprimir/gravar o segredo. |
| 8. Migração idempotente | Atendido | Migração aplicada e `up()` reexecutado duas vezes; uma linha 9001, credenciais byte a byte iguais e cache invalidado. O comando de restauração também é testado após ocultar o gateway. |
| 9. Novo cartão padrão | Atendido | Depois do segundo cadastro, só `card_Stub2` é padrão. Usa o helper nativo para novos cartões. |

## Decisões e limites

- Na 006, apenas `app/Models/Gateway.php` foi alterado no core, com o `case 9001`. A rodada 4 da 008 centraliza a trava antes do cálculo em `app/Services/Invoice/InvoiceService.php`, montado no overlay, e restaura `app/Jobs/Cron/AutoBill.php` ao upstream. Nenhuma dependência adicionada.
- HTTP com Guzzle já instalado, Basic Auth (segredo como usuário, senha vazia), TLS verificado, conexão de 5 s e prazo total de 20 s; sem seguir redirecionamentos nem retentar automaticamente. Erros têm mensagens próprias por status; nenhum corpo remoto ou exceção original é incluído em logs.
- `pagarme_customers` guarda somente a referência remota, vinculada a empresa, gateway e cliente. A migração adicional `2026_11_28_000007_add_primary_key_to_pagarme_customers.php` transforma a unicidade desse escopo em chave primária composta, inclusive em bancos já migrados; rollback e reaplicação preservam os clientes existentes. É preenchida antes de criar o cartão, para sobreviver à recusa. A idempotência de criação inclui o hash do payload: repetições iguais após 422 mantêm a chave; corrigir o cadastro muda a chave. Cartões já cadastrados também fornecem `gateway_customer_reference`. Os metadados do cartão passam por lista explícita de campos permitidos.
- `Payload::order()` usa exclusivamente `PaymentHash.data.amount_with_fee` para os centavos, 1x, descritor, código ligado à primeira fatura, metadata com todas as faturas e hash, e `Idempotency-Key` igual ao hash. Não envia pedidos. `InvoiceLock::run()` usa Redis, empresa e ID interno da fatura, prazo de 120 s e espera de 5 s; exclusão, liberação após exceção e isolamento entre empresas foram testados. Ambos ficam sem uso nos fluxos de produção até 007/008. Quem chamar múltiplas faturas deverá adquirir suas travas em ordem estável; resultado incerto e tentativa persistida continuam nas próximas stories.
- CPF/CNPJ é extraído de `id_number`, com alternativa em `vat_number`, normalizando pontuação e exigindo 11/14 dígitos; não valida dígitos verificadores. O endereço só é enviado com linha, CEP, cidade, UF e país preenchidos; preserva número/complemento quando presentes, sem inventá-los. Endereços parciais são omitidos tanto no cliente quanto no cartão. Telefone brasileiro continua vindo do cadastro.
- A migração registra o gateway e invalida o cache. O seeder oficial oculta gateways personalizados e apaga seu site; por isso o comando `pagarme:ensure-gateway` restaura registro/visibilidade/cache. **Executá-lo depois de seeders/updates e ao subir a futura imagem**; ligar esse comando ao deploy pertence à 010. Não houve mudança no compose original nem criação/publicação de imagem.
- O script oficial foi carregado inline, sem `@vite` nem novos assets em `public`. A versão consultada usa internamente `https://api.mundipagg.com/core/v1/tokens?...` e retorna `pagarmetoken-0`, embora a documentação também descreva `/core/v5/tokens?appId=...` e `pagarmetoken`. A view aceita ambas as formas de retorno. A suíte usa o JavaScript real, substituindo somente a resposta de tokenização em memória; intercepta/bloqueia todas as demais origens externas. **Compatibilidade do token emitido pelo serviço com a conta real depende da homologação 011.** Após falha de tokenização, a view limpa os campos e solicita recarregar a página, porque o script consultado mantém o contador da chamada com falha.
- A lista de eventos inclui `chargeback.received`, indicado na documentação atual como substituto de `charge.chargedback`, e o evento antigo. Não há processamento de webhook, pagamento, cobrança automática nem estorno. As entradas de pagamento/estorno retornam indisponibilidade explícita, sem executar transações.
- Remoção administrativa mantém o comportamento nativo: apaga só o registro local. Na remoção pelo portal, uma falha remota pode deixar o cartão na Pagar.me; fica registrado `operation=delete_card`, status e tipo 9001, sem corpo/segredo.
- [frontend.patch](frontend.patch) contém nome/marca tipográfica por provider, tipo de log 9001, fallback textual das bandeiras, alias `amex` e teste de renderização. A entrada morta `pagarme` em `gatewaysDetails` foi removida. O diff está aplicado no workspace frontend e permanece sem commit. Nenhum asset ou dependência foi adicionado.
- Homologação real da 011 e nova revisão dos CTOs continuam pendentes. Sem acesso a WHMCS, cPanel, EasyPanel ou API real da Pagar.me; sem push, PR, release, tag, publicação de imagem ou deploy.

## Documentação oficial consultada em 28/11/2026

- [Tokenizecard JS: script, atributos e callbacks](https://docs.pagar.me/reference/pagarme-js).
- [Criar token: Core v5, chave pública em appId e ausência de Authorization](https://docs.pagar.me/reference/criar-token-cart%C3%A3o-1).
- [Criar cliente: documento, tipo, endereço e telefone](https://docs.pagar.me/reference/criar-cliente-1).
- [Criar cartão: token no lugar dos dados abertos](https://docs.pagar.me/reference/criar-cart%C3%A3o).
- [Excluir cartão](https://docs.pagar.me/reference/excluir-cart%C3%A3o).
- [Autenticação Basic Auth](https://docs.pagar.me/reference/autentica%C3%A7%C3%A3o-2).
- [Cartão de crédito: parcelas e descritor](https://docs.pagar.me/reference/cart%C3%A3o-de-cr%C3%A9dito-1).
- [Criar pedido](https://docs.pagar.me/reference/criar-pedido-2).
- [Eventos de webhook, incluindo a substituição do evento de chargeback](https://docs.pagar.me/reference/eventos-de-webhook-1).
- [JavaScript oficial inspecionado e usado no teste](https://checkout.pagar.me/v1/tokenizecard.js).

## Arquivos entregues

- `app/Models/Gateway.php` (alteração no core da 006; `AutoBill.php` acrescentado pela rodada 3 da 008).
- `app/Console/Commands/PagarmeEnsureGateway.php`.
- `app/PaymentDrivers/PagarmePaymentDriver.php`.
- `app/PaymentDrivers/Pagarme/ApiClient.php`.
- `app/PaymentDrivers/Pagarme/ApiException.php`.
- `app/PaymentDrivers/Pagarme/CreditCard.php`.
- `app/PaymentDrivers/Pagarme/GatewayRegistration.php`.
- `app/PaymentDrivers/Pagarme/InvoiceLock.php`.
- `app/PaymentDrivers/Pagarme/Payload.php`.
- `config/pagarme.php`.
- `database/migrations/2026_11_28_000006_add_pagarme_gateway.php`.
- `database/migrations/2026_11_28_000007_add_primary_key_to_pagarme_customers.php`.
- `resources/views/portal/ninja2020/gateways/pagarme/authorize.blade.php`.
- `resources/views/portal/ninja2020/gateways/pagarme/unavailable.blade.php`.
- `tests/Pagarme/pure.php`.
- `tests/Pagarme/integration.php`.
- `tests/Pagarme/stub.mjs`.
- `tests/Pagarme/browser.mjs`.
- `tests/Pagarme/run.py`.
- `tests/Pagarme/frontend.patch`.
- `tests/Pagarme/frontend-evidence.txt`.
- `tests/Pagarme/evidence.txt`.
- `tests/Pagarme/README.md`.

Fora deste Git, o frontend e seu teste permanecem no working tree de `stingaree`, junto das atualizações em **Arquivos** e **Registro de mudanças** de `docs/stories/006-pagarme-gateway-cartao.md`. As alterações anteriores do usuário nesse workspace foram preservadas.


## Imagem 010 — correção R1

`python3 tests/Pagarme/build_check.py` constrói as duas arquiteturas com pacote local, verifica defaults sem rede e rejeita pacote/core adulterados. `python3 tests/Pagarme/verify_check.py arm64` (e `amd64`) executa os negativos em containers descartáveis. `package_check.py` inclui rejeição de caminhos fora da lista. Definir `ALLBERTO_DOCS` se o checkout de docs/deploy estiver em outro local.

`python3 tests/Pagarme/credential_classify.py /diretório/relatórios-gitleaks-redigidos tests/Pagarme/credentials-010-r1.md` revalida os arquivos herdados nas imagens locais e na oficial; os relatórios de entrada devem ser `arm64.json`/`amd64.json` da varredura documentada, com `Secret=REDACTED`. A saída nunca inclui valores. Pendências exigem decisão, não validação contra APIs reais.

`python3 tests/Pagarme/image_check.py amd64` exige JIT desligado por padrão na imagem, OPcache ativo e zero falhas em 200.000 chamadas às fábricas do Carbon. A opção temporária `--jit-off` da R1 foi removida. O ciclo verifica a reversão só com FPM e o reset de tentativas do runbook, preservando `auto_bill_enabled=false/true`. `run.py` com `PAGARME_TEST_IMAGE` repete a sonda no mesmo FPM após a suíte completa de negócio.

`python3 tests/Pagarme/image_check.py arm64 --benchmark` também compara GETs de `statics`, `invoices` e `payments` no mesmo banco/imagem, somente FPM: ordem off/tracing/tracing/off, reinício e 15 requisições de aquecimento por endpoint/rodada, 30 medidas por endpoint/rodada (60 por modo). Registra média/mediana/p95 de latência e CPU do cgroup do app por requisição; exige HTTP 200 e confirma OPcache/JIT no FPM. O override de JIT existe só no container descartável. É uma amostra local pequena, sem inferir custo de produção nem de cálculos intensivos. Usa o contexto Docker atual (ou `DOCKER_HOST`/`DOCKER_CONFIG` explícitos). Não homologa amd64 nativo nem altera a produção.
