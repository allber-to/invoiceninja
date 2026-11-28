# Story 007 — pagamento pelo portal

Implementação original `0168183`, sobre `35da6735d`, na branch `luizstay/feat-pagarme`. A execução original teve **exit 0** e **44 linhas PASS** ([saída integral](evidence-007.txt)). Os pareceres Fable/Astra da rodada 1 aprovaram com ressalvas; as três correções obrigatórias do Fable estão descritas abaixo. Homologação real permanece na 011.

## Correções da rodada 1

1. `PortalPayment` confirma a transação do Payment e da baixa da fatura antes de salvar o cartão. Falhas na leitura/persistência do cartão geram apenas log seguro de `portal_save_card` com status, sem corpo remoto. Os casos `paid` com cartão ausente ou incompleto verificam Payment COMPLETED, fatura PAID/saldo zero, tentativa `recorded`, cartões existentes preservados e conteúdo exato do log.
2. O tratamento de erro distingue se a chamada de `createOrder` foi iniciada, independentemente de um rollback local: antes do pedido, `ApiException` apresenta sua mensagem segura e não cria tentativa incerta. Cliente recusado com HTTP 422 e token malformado verificam zero pedidos, saldo intacto, ausência de tentativa persistida e sucesso ao corrigir e reenviar o mesmo hash. O teste existente de HTTP 503 após o pedido continua exigindo bloqueio por tentativa incerta.
3. `Payload::order()` remove espaços nas extremidades, omite `statement_descriptor` vazio e limita a 13 caracteres com `mb_substr`. O teste unitário cobre vazio, espaços, valor `0`, descritor curto, exatamente 13, excesso e caracteres acentuados.

Validação final em 28/11/2026: suíte completa com **exit 0 e 48 linhas PASS**, incluindo os quatro novos grupos `PASS 007 R1`. [Saída integral da correção](evidence-007-r1.txt). Auditorias de banco, logs, sessões e respostas sem PAN/CVV/chave em texto claro; 14 tokenizações interceptadas, zero chamadas à API real e limpeza dos recursos Docker concluída. `git diff --check` e sintaxe Node também aprovados. Nenhuma alteração adicional no core.

## Reprodução e evidência

```sh
PLAYWRIGHT_MODULE=/Users/luizgustavoavila/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright/index.mjs python3 tests/Pagarme/run.py
```

O comando executa a regressão inteira da 006 e os testes da 007: migração, `config:cache`, `php -l` em 20 arquivos, testes puros em PHP 8.3.36, aplicação oficial em PHP 8.5.12, MySQL, Redis, stub HTTP e Chrome/Playwright. O projeto Docker descartável continua `allberto-pagarme-006`; todos os seus containers, redes e volumes são removidos. O portal local é `http://localhost:8016` durante a execução. Nenhuma chamada à API externa de pagamentos; 14 tokenizações foram interceptadas usando o script oficial.

Os clientes fictícios desativam `client_online_payment_notification`, para a suíte não depender de PDF/envio de recibos. O fluxo padrão Livewire é exercitado no primeiro pagamento; a rota nativa `/client/payments/process` cobre os demais cenários. Não há alteração no React.

| Critério | Evidência da execução acima |
|---|---|
| C1 — cartão novo | `PASS 007 C1/C8`: script oficial tokeniza PAN/CVV no navegador; o POST ao backend leva somente token e campos do pagamento. Stub recebe 1x, 12345 centavos e `Idempotency-Key` igual ao hash. Payment COMPLETED de 123,45, referência `ch_Stub1`, fatura PAID e saldo zero. |
| C2 — cartão salvo e CVV | `PASS 007 C2`: HTML bloqueia envio sem CVV; POST direto sem CVV ou com formato inválido não chama o stub. Com CVV, envia `card_id` e `card.cvv`, e a fatura é paga. Dois submits imediatos no formulário também são exercitados. |
| C3 — recusa | `PASS 007 C3`: código 1016 produz mensagem de saldo/limite insuficiente; texto remoto não aparece; saldo 123,45 e nenhum Payment. Testes puros cobrem outros códigos, erros de campos e fallback seguro. |
| C4 — análise | `PASS 007 C4`: tanto `processing` quanto `pending` produzem Payment de status 1/PENDING e referência da charge. O saldo é baixado pelo comportamento nativo, conforme D2. |
| C5 — adulteração | `PASS 007 C5`: cartão de outro cliente, cartão de outro gateway, gateway trocado, valor reduzido, valor com precisão indevida e moeda USD; nenhum deles chama o stub ou cria Payment. |
| C6 — clique duplo | `PASS 007 C6` e `PASS 007 D3`: dois POST simultâneos em sessões independentes, com o mesmo hash e depois hashes diferentes para uma fatura, resultam em uma chamada de pedido e um Payment. O segundo hash reconfere o saldo sob a trava. |
| C7 — dados sensíveis | `PASS 007 C7` e auditorias finais: CVV ausente em sessões/cache Redis após erro CSRF, em todas as tabelas, logs de aplicação/containers e respostas do portal. PAN e segredo em texto claro também ausentes nas fontes auditadas; permanece a exceção administrativa nativa de credenciais da 006. Valores sensíveis de teste são gerados em memória, não aparecem na evidência. |
| C8 — origem do cartão | `PASS 007 C8`: `ClientGatewayToken.meta.origin_charge_id` conferido diretamente no banco; recadastro preserva a origem. O transformer nativo não devolve campos extras de `meta` na API, por isso o teste consulta a persistência real. |

Verificações adicionais no mesmo comando:

- Endereço incompleto bloqueia o formulário; alteração posterior para UF, CEP ou cidade inválidos bloqueia o POST sem chamar o stub. Testes puros também cobrem país diferente de BR.
- D4: pedido de 123,45 com `paid_amount=10000` gera Payment de 100,00 e mantém saldo de 23,45. Com taxa de 2,00, pedido de 125,45 e captura de 1,00, o Payment e a aplicação são de 1,00 e resta saldo de 124,45.
- `always`, `optin`, `optout` e `off`: escolhas da tela respeitadas; `off` ignora `store_card=true` adulterado.
- HTTP 422 retorna erro seguro, sem Payment, e permite novo checkout; HTTP 503 mantém tentativa incerta e bloqueia outro hash da mesma fatura.
- Migração 000006 reexecutada duas vezes com chave primária composta, dados e credenciais preservados. A 000007 foi removida, conforme decisão do coordenador.
- Falhas dos scripts PHP de integração agora encerram com código 1; não dependem do renderer de exceções do Laravel, que pode encerrar um script fora do Artisan com código 0.

Complementares: `git diff --check`, `node --check tests/Pagarme/browser.mjs` e `node --check tests/Pagarme/stub.mjs` passaram. A suíte upstream não foi executada.

## Decisões de implementação

- Reutilização de `CreditCard`, `Payload`, `ApiClient`, `InvoiceLock` e dos helpers nativos de criação de Payment/cartão. `PortalPayment` concentra o fluxo; `DeclineReason` traduz somente códigos/campos conhecidos, sem ecoar corpo remoto. Nenhuma dependência nova e nenhuma alteração adicional no core. `Gateway.php` continua sendo a única modificação do core desde a base anterior à 006; não precisou de novo diff na 007.
- Endereço brasileiro atual obrigatório no portal: linha, cidade, UF de duas letras, CEP normalizado com oito dígitos e país BR. Sem preenchimento fictício. O payload também recusa endereço inválido.
- `PaymentHash.data` vincula gateway e moeda antes do retorno. Valor recebido do navegador é comparado em centavos ao hash; cliente/gateway/cartão são reconferidos antes de qualquer criação remota. Dados vêm exclusivamente do corpo POST.
- Cartão novo: `credit_card.card_token`, com CVV dentro do token; cartão salvo: `credit_card.card_id` e `credit_card.card.cvv`. Endereço fica em `credit_card.card.billing_address`. Captura imediata, uma parcela, BRL e idempotência pelo hash original.
- O CVV do cartão salvo usa o campo **`password` no POST ao portal**, aproveitando a exclusão nativa de flash em erros de CSRF/validação antes de alcançar o driver. É mapeado apenas em memória para `card.cvv`; o driver limpa os parâmetros do Request antes dos efeitos. Não é senha de autenticação. Parâmetros sensíveis de payload/transporte recebem `SensitiveParameter`; exceções remotas são substituídas e nunca encadeadas/logadas com o corpo.
- Travas por empresa/fatura, adquiridas por ID crescente, e nova leitura do saldo. Antes de enviar o pedido, `pagarme_attempt` é persistido no hash como `uncertain`, com os IDs das faturas. Resultado confirmado vira `recorded`; recusa definitiva vira `declined`. Não se guarda token de navegador, CVV, PAN nem resposta bruta. Resposta bem formada guarda só referência da charge, valor e status; recusa guarda mensagem previamente traduzida.
- A criação local do Payment e a baixa da fatura ficam na mesma transação. Depois do commit, o cartão é salvo em transação própria; falha nessa etapa não desfaz o Payment nem impede o retorno de sucesso. A alocação nativa usa os valores ajustados ao montante efetivamente recebido; excesso permanece não aplicado. `paid_amount` prevalece em `paid`, com alternativa no `amount` da charge; nos pendentes, usa-se `amount` da charge.
- Metadados do cartão passam pela lista permitida da 006, acrescida apenas de `origin_charge_id`. O identificador é preservado no recadastro do mesmo cartão.
- `JsonException` foi incluída no catch do cadastro da 006, com mensagem segura. A tela de indisponibilidade foi substituída pelas views reais; campos de cartão foram extraídos para um partial compartilhado.

## Limites e pendências

- A API real e a tokenização real não foram chamadas. `card_token` permanece inalterado: comprovar compatibilidade da conta é teste impeditivo de produção na 011, conforme os pareceres Fable/Astra. A documentação de pedidos restringe `card_token` ao modelo Gateway; confirmar também combinações de `card_id`/token com endereço/CVV, idempotência em 4xx, marcações de recorrência e o script oficial na homologação 011. Não foi encontrada tokenização avulsa de CVV nas referências v5 consultadas.
- `PENDING` mantém a semântica nativa: baixa saldo e dispara eventos de pagamento antes da confirmação; pode emitir recibo se habilitado. Confirmar/reverter e conciliar pertencem à 009.
- HTTP 5xx, falha de transporte, resposta inconsistente ou falha local após o pedido deixam a tentativa bloqueada, inclusive para novos hashes da fatura. Não há expiração que libere nova cobrança automaticamente. A 009 deverá resolver esses registros, consultando a API. A captura parcial é alocada pelo total recebido, incluindo quando é menor que a taxa; o valor líquido no hash compensa a taxa somada pelo helper nativo.
- E-mails/recibos reais, renderização de PDF e múltiplas faturas em um checkout não foram exercitados no navegador desta story. A trava e o payload têm testes próprios; o fluxo de navegador usa uma fatura por pagamento.
- As correções da rodada 1 aguardam nova revisão/aceite de Fable. Sem implementação de `tokenBilling` (008), webhook, estorno ou conciliação (009), imagem (010). Sem push, PR, release ou deploy. Nenhum acesso a WHMCS, cPanel ou EasyPanel nesta rodada.

## Documentação oficial consultada em 28/11/2026

- [Cartão de crédito: card_token/card_id, parcelas, captura e status](https://docs.pagar.me/reference/cart%C3%A3o-de-cr%C3%A9dito-1).
- [Criar pedido: modelo Gateway para card_token e dados do cliente](https://docs.pagar.me/reference/criar-pedido-2).
- [Criar token: chave pública e endereço fora do token](https://docs.pagar.me/reference/criar-token-cart%C3%A3o-1).
- [Tokenização: uso único do token temporário](https://docs.pagar.me/reference/tokeniza%C3%A7%C3%A3o-1).
- [Idempotência: chave, expiração e erros](https://docs.pagar.me/docs/o-que-%C3%A9).
- [Criar cartão: formato e reutilização de card_id](https://docs.pagar.me/reference/criar-cart%C3%A3o).
- [JavaScript oficial inspecionado e utilizado com tokenização interceptada](https://checkout.pagar.me/v1/tokenizecard.js).
