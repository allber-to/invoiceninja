# Story 009 — Fase A

Base da correção R1: `bd6065aa6`, branch `luizstay/feat-pagarme`. Escopo: critérios 1–7. A aprovação dos CTOs continua pendente.

## Decisões

A implementação reutiliza `OrderPayment`, `InvoiceLock`, `completePendingPayment`, `deletePayment` e `refundPayment`. Não acrescenta dependências, migrações, fila, cron ou canal de e-mail.

- `Webhook` aceita apenas os eventos registrados em `Gateway::getMethods()`. O corpo fornece somente o localizador. IDs inválidos, eventos desconhecidos e charges inexistentes recebem JSON vazio/200; falha de consulta ou contenção recebe JSON vazio/503 para permitir reentrega. Nunca há mensagem remota nem corpo bruto no log/resposta.
- Consulta GET autenticada por charge, feita sob as travas das faturas em ordem crescente. Para recuperar uma charge sem Payment, consulta também o pedido e sua metadata. Confere empresa/gateway, cliente remoto, hash, moeda, valor, tentativa `uncertain`/`in_progress`, saldo e ausência de invalidação. Estado incompatível ou divergência somente gera log.
- Antes de consultar/gravar modelos, o webhook usa `company.db`, como os jobs contábeis nativos. A rota pública pode selecionar outro alias da mesma base; misturar conexões durante a exclusão causou timeout na primeira rodada. O alinhamento resolve isso no código novo, sem alterar o core.
- `OrderPayment` deduplica por empresa/gateway/charge, incluindo pagamentos excluídos, antes de `createPayment()` confirmar taxas. A gravação continua sendo a aprovada na 007/008.
- PENDING aprovado usa `completePendingPayment`. PENDING em charge `failed`/`canceled` usa exclusão nativa com o contorno de data descrito abaixo e marca FAILED em transação; reabre a fatura, desliga auto-bill e registra `pending_reversed`. A medida também protege cancelamentos e falhas de pendentes além da reprovação antifraude.
- Estorno pelo painel usa GET antes do DELETE, valores inteiros em centavos e chave determinística por gateway/charge/total anterior/total desejado. Erro lança `ValidationException::withMessages()` com HTTP 422 e mensagem fixa em `errors.invoices`, campo exibido pelo React. O texto remoto não é repassado; falha do gateway não vira falha de autenticação. Timeout de transporte consulta novamente a charge. Só confirma quando `canceled_amount` é exatamente o total desejado.
- A intenção de estorno fica no `PaymentHash.data.pagarme_refund`. A trava Redis continua adquirida até `Application::terminating`, após a contabilização e a resposta do core. A intenção também protege uma interrupção entre a confirmação remota e a gravação posterior: webhook ou estorno concorrente não podem reaplicar uma confirmação ainda não persistida pelo `RefundPayment`.
- Recusas HTTP definitivas (400/401/403/404/412/422) removem a intenção sem sucesso, permitindo corrigir o valor; a chave de uma repetição com o mesmo valor continua igual. Falha de transporte, 5xx ou resposta sem confirmação mantém a intenção para consulta/repetição segura.
- Se um estorno externo parcial altera o total local enquanto uma intenção ainda está incerta, a repetição não ganha uma chave nova: o total anterior também precisa coincidir. O webhook continua podendo aplicar somente o delta que a API confirmar.
- Estorno externo usa o delta entre `canceled_amount` e `Payment.refunded`. Charge `chargedback` confirma a devolução do valor capturado. Aplica pelas faturas em ordem de ID, via `refundPayment`, `gateway_refund=false`, `via_webhook=true`, sem recibo. Replay não gera novo estorno nem alerta. Confirmação tardia do `target` exato de uma intenção do painel, com acumulado local ao menos igual a `before`, não gera alerta 5; acumulado diferente do alvo ou chargeback continua gerando alerta.
- `PagarmePaymentDriver::alert()` é o único ponto de extensão dos alertas da Fase B. Nesta fase grava somente log 9001: `pending_reversed` (alerta 3), `paid_amount_currency_mismatch` (4) e `external_refund_or_chargeback` (5), além das incompatibilidades que bloqueiam aplicação. Sem e-mail ou deduplicação por hora da Fase B.

## Evidência

Comando completo:

```sh
PLAYWRIGHT_MODULE=/Users/luizgustavoavila/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright/index.mjs python3 -I tests/Pagarme/run.py
```

Resultado final: **130 PASS, código de saída 0, duração 579,30 s (9min39s)**, executado em 28/11/2026 com o comando acima. Saída integral em [`evidence-009a.txt`](evidence-009a.txt). Os PASS são grupos de assertivas, não quantidade de casos individuais. Inclui regressões 006/007/008, os critérios 1–7 da 009A e auditorias finais: PAN=0, CVV=0, segredo em texto=0 e corpo bruto de webhook=0 nas tabelas/logs; respostas do portal e logs dos containers também aprovados. Containers e volumes exclusivos da suíte foram removidos.

O portal e a tela React de reembolso são exercitados no navegador. O React roda via Vite local (porta 3016), usando o checkout de `ALLBERTO_DOCS` e suas dependências instaladas (`npm ci --ignore-scripts`). O harness bloqueia origens externas; a tela envia a requisição ao backend local, recebe recusa do stub, exibe `errors.invoices`, mantém o token e completa outra consulta autenticada. Nenhum arquivo do frontend é alterado. O audit final procura também o marcador do corpo forjado em todas as tabelas e logs, além de PAN/CVV/chave secreta.

| Critério | Grupo de evidência da suíte |
|---|---|
| 1 — webhook forjado | `009A C1`: valor/status/moeda adulterados não concluem PENDING; ignorados sem API; GET 503 sem mutação e 404 ignorado; resposta vazia. `009A eventos`: todos os 15 nomes usam estado consultado. |
| 2 — duplicidade | `009A C2/C7`: duas entregas concorrentes e replay recuperam exatamente um Payment, sem novo POST de cobrança. |
| 3 — pendente | `009A C3`: aprovação, reprovação antifraude, falha e cancelamento por rotas HTTP reais; fatura aberta, FAILED excluído, auto-bill desligado e log único. |
| 4 — estorno pelo painel | `009A C4/C6`: parcial e restante total via `/api/v1/payments/refund`. `009A C4 erro`: recusas 422/503 do stub e resposta sem confirmação viram HTTP 422 no backend e deixam saldo/status/refunded inalterados. |
| 5 — timeout | `009A C5`: timeouts reais de 20 s, sequência GET/DELETE/GET, confirmação ou recusa conforme a consulta; repetição com mesma chave. |
| 6 — estorno externo/chargeback | `009A C6`: parcial, total, recuperação já parcialmente estornada e os dois eventos de chargeback (também `data.charge.id`), metadata `via_webhook`, alerta 5 e replay. `009A C4/C6`: painel seguido do webhook sem dupla contagem. `009A concorrência` e `009A estorno incerto`: bloqueio durante a gravação nativa e após mudança do total anterior. `009A R1 concorrência`: Payments distintos de R$ 50 na mesma fatura, estornos de R$ 10/R$ 20, saldo final R$ 30 e pago R$ 70; painel × painel espera, painel × webhook retorna 503 e a reentrega aplica o delta. Cliente e aplicações também conferidos. |
| 7 — charge sem Payment | `009A C2/C7` e `009A C7`: metadata, valor exato, valor menor/maior, moeda divergente, tentativa incompatível e cliente remoto diferente. |

### Causa e contorno da reversão PENDING

A falha foi **reproduzida em containers locais com o `public/index.php` original**, após os fluxos de portal da suíte. A imagem fixada usa PHP **8.5.12**, Carbon **3.14.2**, arquitetura **aarch64**, JIT `tracing`, buffer de 64 MiB. A mensagem capturada, sem argumentos de requisição, foi:

```text
Too few arguments to function Carbon\CarbonImmutable::rawCreateFromFormat(), 2 passed in
/var/www/html/vendor/nesbot/carbon/src/Carbon/Traits/Timestamp.php on line 52 and at least 2 expected
```

O erro é do caminho de execução do runtime/Carbon, não de um argumento omitido pelo driver. A reflexão confirma **dois parâmetros obrigatórios**; no mesmo runtime HTTP, chamadas diretas com dois **e três** argumentos falham, enquanto as mesmas chamadas por CLI funcionam. O erro aponta para `Creator.php:587`; a pilha passa por `Timestamp.php:52`, `PaymentApplicationDateResolver.php:37/27`, `InvoiceTransactionEventEntryCash.php:568/86` e `DeletePaymentV2::captureTaxEventSnapshots()`. O cast `timestamp` de `Paymentable.created_at` força a fábrica numérica do Carbon. Com evento contábil prévio, o core retorna a fonte existente antes de converter a data.

No pool PHP-FPM já afetado, o resolver nativo recebeu o mesmo instante como timestamp e como string original do banco: o primeiro falhou; a segunda retornou corretamente `2026-11-28` para `2026-11-29 00:40:00 UTC` em São Paulo. A falha também ocorreu com locale `en`, fora de `MakesDates`/`Helpers`; não há evidência de que a alteração de locale seja a causa. Desligar a coleta JIT por configuração da requisição não recuperou os métodos já compilados. Os relatos primários [Carbon #90](https://github.com/CarbonPHP/carbon/issues/90) e [PHP #17626](https://github.com/php/php-src/issues/17626) descrevem sintomas semelhantes; **não se afirma que o defeito interno específico desses relatos seja o mesmo**. Não foi isolado o opcode defeituoso do motor PHP.

O contorno fica somente no driver: `Pagarme\ApplicationDateResolver` herda o resolver nativo e passa `getRawOriginal('created_at')` ao próprio `resolveTimestamp()`. Assim reutiliza as regras de UTC, timezone e meia-noite legada, entrando pelo parser da data armazenada. O webhook instala essa instância durante o processamento e restaura a anterior em `finally`, inclusive em erro. O mesmo caminho falhou também no estorno nativo, depois do retorno do gateway (HTTP 500, saldo/refunded ainda zero); por isso, o painel instala o mesmo resolver após a confirmação e o mantém até `Application::terminating`, cobrindo a contabilização posterior. No runtime ainda afetado, painel e webhook passaram a concluir estornos de R$ 10 com saldo/refunded de R$ 10. O término restaura a instância anterior. Não altera casts, dados, datas, core, vendor, configuração do JIT ou imagem.

A comprovação decisiva usou **o mesmo pagamento e o mesmo FPM já afetado**, sem reiniciar o runtime: duas reentregas antes do contorno deram 503, preservando Payment PENDING, aplicações, saldo zero e zero eventos; após invalidar apenas o bytecode do arquivo do driver `Webhook.php`, a reentrega deu 200, Payment FAILED/excluído, saldo R$ 123,45, zero aplicações e dois eventos contábeis (fonte + reversão). Replay permaneceu em dois eventos. A chamada numérica direta ao Carbon **continuou falhando depois do sucesso**, comprovando que a recuperação veio do contorno. Diagnóstico sanitizado incluído em `evidence-009a.txt`.

Após o contorno, 100 reversões HTTP adicionais (50 sem evento prévio e 50 com evento), com o front controller original e o runtime ainda afetado, concluíram com HTTP 200 e saldo correto.

A suíte confere instalação/restauração do resolver, meia-noite legada, mudança de dia, UTC, timezone positivo, transição de horário de verão e ausência de data; exercita HTTP com e sem evento anterior. Também injeta um `ArgumentCountError` **de teste** depois da exclusão nativa para provar rollback integral, 503, reentrega 200. Essa injeção é distinta da reprodução real descrita acima. O rollback + 503 permanece para outras falhas; reprocessamento CLI e alerta de falha repetida ficam para a Fase B.

## Eventos e contratos v5

Nomes conferidos na documentação oficial em 28/11/2026:

- `order.paid`, `order.payment_failed`, `order.canceled`.
- `charge.paid`, `charge.payment_failed`, `charge.pending`, `charge.processing`, `charge.refunded`, `charge.partial_canceled`.
- `charge.antifraud_approved`, `charge.antifraud_reproved`, `charge.antifraud_manual`, `charge.antifraud_pending`.
- `charge.chargedback` e `chargeback.received`.

[Eventos de webhook](https://docs.pagar.me/reference/eventos-de-webhook-1) indica a substituição de `charge.chargedback` por `chargeback.received` e prazo de migração de 30/09/2026. Mantém-se o legado para compatibilidade. Para o evento novo, o localizador aceito é `data.charge_id` ou `data.charge.id`; nenhuma informação financeira da disputa é aplicada diretamente. O formato da conta real deve ser homologado na 011.

[Obter cobrança](https://docs.pagar.me/reference/obter-cobran%C3%A7a): `GET /core/v5/charges/{charge_id}`. [Cancelar cobrança](https://docs.pagar.me/reference/cancelar-cobran%C3%A7a): `DELETE` no mesmo recurso, com `amount` em centavos; o exemplo oficial de estorno contém o acumulado `canceled_amount`. [Cobranças](https://docs.pagar.me/reference/cobran%C3%A7as-1) documenta o status `chargedback` para PSP. [Exemplo de webhook](https://docs.pagar.me/reference/exemplo-de-webhook-1) confirma o envelope `type`/`data`.

[Mudanças em Pagamentos](https://docs.pagar.me/docs/pagamentos) informa que o reprocessamento após reprovação pode gerar outra charge no pedido. Esta fase não reaproveita tentativa recusada para aplicar essa nova charge automaticamente; incompatibilidade ou pedido com mais de uma charge exige análise, sem cobrança nova pelo webhook.

## Arquivos e limites

Core tocado na correção R1: **nenhum**. O diff de core desde `bd6065aa6` é vazio:

```sh
git diff bd6065aa6 -- app/Models/Gateway.php app/Services/Invoice/InvoiceService.php app/Services/Payment app/Observers
# saída vazia
```

A entrega inicial da 009A alterou `Gateway.php`; `InvoiceService.php` continua como na 008. Não há adendo de core à ADR-007 nesta correção.

Para segurar a trava após o retorno do driver, foi escolhido o callback nativo `Application::terminating`. O core conclui faturas, aplicações, cliente, eventos contábeis e Payment antes de o kernel terminar a requisição, inclusive na resposta de erro. `PaymentWasRefunded` não é emitido pelo fluxo atual de `RefundPayment`; liberar por um salvamento intermediário seria mais frágil. As chamadas já existentes de `InvoiceLock` mantêm liberação no `finally`; somente o estorno pelo painel retém a trava até esse callback. Chamadores CLI do driver precisam executar o término normal do kernel/aplicação, como a fixture; encerramento abrupto depende da lease/intenção persistida.

O front controller `tests/Pagarme/http.php` é exclusivo do overlay de testes, selecionado pelo Nginx descartável apenas para requisições com `X-Pagarme-Test: 1`. As demais (inclusive React e reversões normais) passam por `public/index.php` original. O controlador de teste usa o mesmo kernel HTTP e injeta apenas barreiras/falhas por chaves de teste e observação do nível de transação. O harness não altera `public/index.php`, core ou vendor.

- Redis continua obrigatório. A trava de `refund()` cobre consulta/DELETE/confirmação e toda a contabilização posterior do core até o callback de término da requisição. O painel aguarda até 5 s pela primeira trava; as demais são adquiridas sem espera, para não gastar a lease já adquirida; webhook em contenção responde 503 para reentrega. Lease de 120 s herdada da 006/008; não cobre uma suspensão do processo por tempo arbitrário. Se o processo morrer após a confirmação e antes da gravação nativa, permanece bloqueado para conferência manual. Não se presume que uma espera autorize reaplicar dinheiro; a recuperação automática dessa janela não foi construída nesta fase.
- Créditos no pagamento continuam fora da pré-condição operacional da 008. O driver os rejeita, mas `RefundPayment::updateCreditables()` roda antes do driver, sem transação: manter créditos desligados segue obrigatório.
- Recuperação sem Payment exige valor exato; captura parcial ou acima do pedido não é aplicada automaticamente por este webhook. A captura parcial síncrona aprovada na 007/008 permanece preservada.
- Pedidos com várias charges e notificações sem localizador de charge/pedido reconhecido não são conciliados por inferência. Chargeback só é refletido após GET confirmar `chargedback`; não há integração de contestação.
- A exclusão local de Payment não cancela a charge remota e o webhook não ressuscita pagamento excluído. Conciliação, tentativas órfãs, alertas horários/e-mail e roteiro CLI pertencem à Fase B.
- Nenhuma mudança de `Kernel.php`, imagem, 010/011, push, PR ou deploy. Sem WHMCS/cPanel/EasyPanel/API real. Testes usam rede Docker interna e stub; a suíte baixa somente o JavaScript público de tokenização e intercepta sua comunicação de cartão.

## Pendências explícitas da Fase B

Sem implementação nesta rodada:

- Enviar e-mail aos administradores para `webhook_unmatched_order`, `webhook_ambiguous_order`, `webhook_incompatible_*`, além dos alertas já previstos. Uma charge nova após reprocessamento pode representar dinheiro recebido ainda não registrado localmente.
- Alertar por e-mail intenção confirmada cujo `target` ainda é maior que `Payment.refunded`, e intenção não confirmada parada. Conferir o acumulado por GET antes de liberar; nunca inferir ausência de estorno pela passagem do tempo.
- Reprocessar por CLI e alertar por e-mail falha repetida de reversão PENDING quando a execução HTTP falhar no runtime/core. A transação continua revertida e o webhook responde 503 enquanto não concluir.
- Estorno somente local, anterior ao estorno pelo gateway, deixa o acumulado local maior que o remoto e bloqueia novos estornos Pagar.me daquele Payment. Exige conferência manual/conciliação, sem ajustar o saldo para forçar nova chamada.
- A rota pública herda limite de 1000 requisições/minuto por IP. Um terceiro com ID válido pode provocar GET autenticado à Pagar.me. Avaliar controles operacionais e alertas na Fase B/011; esta rodada não muda rota, rate limit nem autenticação.

## Webhooks de saída e rollback

`PaymentObserver::$afterCommit = true` é respeitado pelo dispatcher da versão Laravel embarcada (`Illuminate/Events/Dispatcher.php`, métodos `handlerShouldBeDispatchedAfterDatabaseTransactions` e `createCallbackForListenerRunningAfterCommits`). Não depende do `after_commit=false` da conexão de fila: é o observer inteiro que fica aguardando o commit.

A regressão HTTP cadastra assinaturas reais de atualização/exclusão/arquivamento, aponta para o stub interno e injeta um `ArgumentCountError` em `eloquent.saved` depois de `deletePayment()` executar a exclusão nativa. Antes da reentrega: 503, Payment/aplicações/saldos/eventos preservados e zero entregas ao assinante. Depois: 200, FAILED excluído, fatura reaberta, auto-bill desligado; todos os jobs de saída observados executam com nível de transação **0**. Replay não produz novas entregas. Não foi necessário suprimir observers nem mudar o core. A quantidade de avisos no commit válido continua sendo a do fluxo nativo.
