# Story 006 — implementação e evidência

Backend da story 006 implementado na branch `luizstay/feat-pagarme`, sobre `15ea35e`. Não considerar a story integralmente aceita: o critério 7 tem uma incompatibilidade com o contrato administrativo do core, o frontend foi entregue como patch e a revisão independente do Fable não foi realizada nesta sessão.

## Executar

```sh
PLAYWRIGHT_MODULE=/caminho/para/playwright/index.mjs python3 tests/Pagarme/run.py
```

Requisitos: Docker com contexto `desktop-linux`, Python 3, Node, Chrome e Playwright já instalado. `PLAYWRIGHT_MODULE` pode ser omitido se `playwright` estiver disponível na resolução normal do Node. O workspace de documentação é lido em `/Users/luizgustavoavila/orca/workspaces/allberto/stingaree`; em outra máquina, indicar `ALLBERTO_DOCS`.

O runner combina `local-backend/compose.yml` com um overlay temporário. Usa a imagem oficial fixada em `sha256:05efd0913eb0d72d0246ec96d6cb6adf5ac3d3e59b9b91514b9f64b892f21c92`, monta somente os arquivos da implementação e sobe MySQL, Redis, nginx e um stub Node. A aplicação fica na rede interna; o único endpoint exposto é `http://localhost:8016`. Credenciais locais são geradas para essa execução. Nenhuma credencial real é usada.

A suíte não executa os testes upstream nem reseta contas existentes. Cria o projeto Docker `allberto-pagarme-006`, recusa reutilizar containers existentes desse projeto e remove seus containers, redes e volumes no `finally`. A saída consolidada da execução concluída está em [evidence.txt](evidence.txt).

O runner executa efetivamente:

- `docker --context desktop-linux compose ... exec -T app php artisan migrate --force` e `php artisan pagarme:ensure-gateway`.
- `php -l` nos 14 arquivos PHP/Blade novos ou alterados, dentro da imagem oficial (PHP 8.5.12). As views também são compiladas e servidas no fluxo real do portal.
- `docker --context desktop-linux run --rm --network none ... php:8.3-cli php tests/Pagarme/pure.php` com as dependências da imagem oficial, montadas em modo de leitura; executado em PHP 8.3.36.
- `node tests/Pagarme/browser.mjs`, com login administrativo por API, clientes fictícios e Chrome acessando o portal real.
- `php tests/Pagarme/integration.php checks`: migração repetida, cache, credenciais e trava Redis.
- `php tests/Pagarme/integration.php audit`: busca em todas as tabelas e nos logs da aplicação; dados procurados fornecidos em memória por stdin, sem gravar seus valores.
- Busca adicional nos logs dos containers e nas respostas HTML do portal; `docker compose ... down --volumes --remove-orphans`.

Também passaram `git diff --check`, `node --check` nos dois scripts JavaScript e `git apply --check` do patch de frontend. O patch não foi aplicado ao workspace de documentação.

## Critérios de aceite

| Critério | Resultado | Evidência real |
|---|---|---|
| 1. Gateway e credenciais | Atendido no backend/API; UI administrativa não executada | `browser.mjs`: `GET /api/v1/statics` contém 9001 visível, provider e três campos; `POST /api/v1/company_gateways` retorna 200. `integration.php audit` confirma persistência criptografada e recuperação da configuração. O React gera os campos por `fields`, mas a tela administrativa não foi validada visualmente. |
| 2. Cadastro sem PAN/CVV no backend e exibição | Atendido no portal/API; painel React não executado | Chrome usa o script oficial com a tokenização interceptada. O POST ao portal contém apenas CSRF e token; o stub recebe `token`. O cartão aparece no portal e na API usada pelo painel com `card_id`, `customer_id`, bandeira, final e validade corretos. |
| 3. Cliente sem documento | Atendido | GET não oferece o formulário/script; POST direto também é bloqueado. Contadores de tokenização e chamadas ao stub não aumentam. Mensagem pede CPF/CNPJ. |
| 4. Reutilizar cliente | Atendido | Segundo cartão mantém `cus_Stub1`; somente um POST de cliente no stub. Uma recusa 412 do primeiro cartão de outro cliente preserva `cus_Stub2` para a tentativa seguinte. |
| 5. Remover cartão | Atendido | Clique no portal produz DELETE em `/customers/cus_Stub1/cards/card_Stub1` e remove o registro local. Com DELETE 503, o registro local também sai e há log tipo 9001. |
| 6. Métodos do gateway | Atendido | `pure.php`: cartão, `refund=true`, `token_billing=true` e eventos. Também conferidos em `/api/v1/statics`. |
| 7. Ausência de dados sensíveis | **Não atendido integralmente** | PAN=0, CVV=0 e segredo em texto claro=0 em todas as tabelas, logs e respostas do portal. **A resposta administrativa de criação do gateway contém `secretKey`**, comportamento confirmado do core (`CompanyGateway::getConfigTransformed()` e `CompanyGatewayTransformer`). A suíte detecta essa exceção sem imprimir/gravar o valor. Corrigi-la exige mudança fora do único arquivo core autorizado e compatibilidade com a edição de credenciais no frontend. |
| 8. Migração idempotente | Atendido | Migração aplicada e `up()` reexecutado duas vezes; uma linha 9001, credenciais byte a byte iguais e cache invalidado. O comando de restauração também é testado após ocultar o gateway. |
| 9. Novo cartão padrão | Atendido | Depois do segundo cadastro, só `card_Stub2` é padrão. Usa o helper nativo para novos cartões. |

## Decisões e limites

- Apenas `app/Models/Gateway.php` foi alterado no core, com o `case 9001`. Nenhuma dependência adicionada.
- HTTP com Guzzle já instalado, Basic Auth (segredo como usuário, senha vazia), TLS verificado, conexão de 5 s e prazo total de 20 s; sem seguir redirecionamentos nem retentar automaticamente. Erros têm mensagens próprias por status; nenhum corpo remoto ou exceção original é incluído em logs.
- `pagarme_customers` guarda somente a referência remota, vinculada a empresa, gateway e cliente. É preenchida antes de criar o cartão, para sobreviver à recusa. Cartões já cadastrados também fornecem `gateway_customer_reference`. Os metadados do cartão passam por lista explícita de campos permitidos.
- `Payload::order()` usa exclusivamente `PaymentHash.data.amount_with_fee` para os centavos, 1x, descritor, código ligado à primeira fatura, metadata com todas as faturas e hash, e `Idempotency-Key` igual ao hash. Não envia pedidos. `InvoiceLock::run()` usa Redis, empresa e ID interno da fatura, prazo de 120 s e espera de 5 s; exclusão, liberação após exceção e isolamento entre empresas foram testados. Ambos ficam sem uso nos fluxos de produção até 007/008. Quem chamar múltiplas faturas deverá adquirir suas travas em ordem estável; resultado incerto e tentativa persistida continuam nas próximas stories.
- CPF/CNPJ é extraído de `id_number`, com alternativa em `vat_number`, normalizando pontuação e exigindo 11/14 dígitos; não valida dígitos verificadores. Endereço e telefone brasileiro são enviados a partir do cadastro, sem valores fictícios. Dados incompletos continuam sujeitos à validação da Pagar.me.
- A migração registra o gateway e invalida o cache. O seeder oficial oculta gateways personalizados e apaga seu site; por isso o comando `pagarme:ensure-gateway` restaura registro/visibilidade/cache. **Executá-lo depois de seeders/updates e ao subir a futura imagem**; ligar esse comando ao deploy pertence à 010. Não houve mudança no compose original nem criação/publicação de imagem.
- O script oficial foi carregado inline, sem `@vite` nem novos assets em `public`. A versão consultada usa internamente `https://api.mundipagg.com/core/v1/tokens?...` e retorna `pagarmetoken-0`, embora a documentação também descreva `/core/v5/tokens?appId=...` e `pagarmetoken`. A view aceita ambas as formas de retorno. A suíte usa o JavaScript real, substituindo somente a resposta de tokenização em memória; intercepta/bloqueia todas as demais origens externas. **Compatibilidade do token emitido pelo serviço com a conta real depende da homologação 011.** Após falha de tokenização, a view limpa os campos e solicita recarregar a página, porque o script consultado mantém o contador da chamada com falha.
- A lista de eventos inclui `chargeback.received`, indicado na documentação atual como substituto de `charge.chargedback`, e o evento antigo. Não há processamento de webhook, pagamento, cobrança automática nem estorno. As entradas de pagamento/estorno retornam indisponibilidade explícita, sem executar transações.
- Remoção administrativa mantém o comportamento nativo: apaga só o registro local. Na remoção pelo portal, uma falha remota pode deixar o cartão na Pagar.me; fica registrado `operation=delete_card`, status e tipo 9001, sem corpo/segredo.
- [frontend.patch](frontend.patch) contém nome/marca tipográfica em `gatewaysDetails` e o tipo de log 9001. Está pronto para aplicação, mas **não aplicado nem compilado**, respeitando o workspace somente leitura. Não inclui uma reprodução do logotipo oficial.
- Integração com sandbox/produção e revisão independente do Fable continuam pendentes. Sem acesso a WHMCS, cPanel, EasyPanel ou API real da Pagar.me; sem push, PR, release, tag, publicação de imagem ou deploy.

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
- [JavaScript oficial inspecionado e usado no teste](https://checkout.pagar.me/v1/tokenizecard.js), SHA-256 registrado em `evidence.txt`.

## Arquivos entregues

- `app/Models/Gateway.php` (única alteração no core).
- `app/Console/Commands/PagarmeEnsureGateway.php`.
- `app/PaymentDrivers/PagarmePaymentDriver.php`.
- `app/PaymentDrivers/Pagarme/ApiClient.php`.
- `app/PaymentDrivers/Pagarme/ApiException.php`.
- `app/PaymentDrivers/Pagarme/CreditCard.php`.
- `app/PaymentDrivers/Pagarme/GatewayRegistration.php`.
- `app/PaymentDrivers/Pagarme/InvoiceLock.php`.
- `app/PaymentDrivers/Pagarme/Payload.php`.
- `database/migrations/2026_11_28_000006_add_pagarme_gateway.php`.
- `resources/views/portal/ninja2020/gateways/pagarme/authorize.blade.php`.
- `resources/views/portal/ninja2020/gateways/pagarme/unavailable.blade.php`.
- `tests/Pagarme/pure.php`.
- `tests/Pagarme/integration.php`.
- `tests/Pagarme/stub.mjs`.
- `tests/Pagarme/browser.mjs`.
- `tests/Pagarme/run.py`.
- `tests/Pagarme/frontend.patch`.
- `tests/Pagarme/evidence.txt`.
- `tests/Pagarme/README.md`.

Fora deste Git, somente as seções **Arquivos** e **Registro de mudanças** de `stingaree/docs/stories/006-pagarme-gateway-cartao.md` foram atualizadas.
