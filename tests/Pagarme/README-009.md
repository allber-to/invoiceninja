# Story 009 — Fases A e B

Branch `luizstay/feat-pagarme`. Fase A: critérios 1–7, commits `bd6065aa6` e `13f0fa8b4`, aprovada com ressalvas nos pareceres R2. Fase B: critérios 8–11, conciliação, alertas e procedimento CLI, implementada sobre `13f0fa8b4`; ainda depende da revisão dos CTOs.

## Fase A — decisões aprovadas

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

## Evidência da Fase A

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

## Arquivos e limites da Fase A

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

## Pendências registradas ao concluir a Fase A

Registro histórico; a implementação da Fase B está descrita abaixo:

- Enviar e-mail aos administradores para `webhook_unmatched_order`, `webhook_ambiguous_order`, `webhook_incompatible_*`, além dos alertas já previstos. Uma charge nova após reprocessamento pode representar dinheiro recebido ainda não registrado localmente.
- Alertar por e-mail intenção confirmada cujo `target` ainda é maior que `Payment.refunded`, e intenção não confirmada parada. Conferir o acumulado por GET antes de liberar; nunca inferir ausência de estorno pela passagem do tempo.
- Reprocessar por CLI e alertar por e-mail falha repetida de reversão PENDING quando a execução HTTP falhar no runtime/core. A transação continua revertida e o webhook responde 503 enquanto não concluir.
- Estorno somente local, anterior ao estorno pelo gateway, deixa o acumulado local maior que o remoto e bloqueia novos estornos Pagar.me daquele Payment. Exige conferência manual/conciliação, sem ajustar o saldo para forçar nova chamada.
- A rota pública herda limite de 1000 requisições/minuto por IP. Um terceiro com ID válido pode provocar GET autenticado à Pagar.me. Avaliar controles operacionais e alertas na Fase B/011; esta rodada não muda rota, rate limit nem autenticação.

## Webhooks de saída e rollback

`PaymentObserver::$afterCommit = true` é respeitado pelo dispatcher da versão Laravel embarcada (`Illuminate/Events/Dispatcher.php`, métodos `handlerShouldBeDispatchedAfterDatabaseTransactions` e `createCallbackForListenerRunningAfterCommits`). Não depende do `after_commit=false` da conexão de fila: é o observer inteiro que fica aguardando o commit.

A regressão HTTP cadastra assinaturas reais de atualização/exclusão/arquivamento, aponta para o stub interno e injeta um `ArgumentCountError` em `eloquent.saved` depois de `deletePayment()` executar a exclusão nativa. Antes da reentrega: 503, Payment/aplicações/saldos/eventos preservados e zero entregas ao assinante. Depois: 200, FAILED excluído, fatura reaberta, auto-bill desligado; todos os jobs de saída observados executam com nível de transação **0**. Replay não produz novas entregas. Não foi necessário suprimir observers nem mudar o core. A quantidade de avisos no commit válido continua sendo a do fluxo nativo.

## Fase B — conciliação e alertas

Base: `13f0fa8b4`. O comando `pagarme:reconcile` roda a cada hora, pode ser chamado manualmente e só faz GET à Pagar.me. Usa a mesma gravação de `OrderPayment`, o mesmo processamento contábil de `Webhook::apply` e as mesmas travas Redis por fatura, adquiridas em ordem de ID. A trava global do comando cobre chamadas manuais e agendadas; `withoutOverlapping`/`onOneServer` também protegem o agendamento. Não há dependência nem migration nova.

- `uncertain` é consultada; `in_progress` só é tratada como órfã quando a criação tem mais de 30 minutos. Uma resposta paga compatível gera um único Payment; pendente gera/conserva PENDING; reprovação de PENDING reutiliza a reversão transacional aprovada. Uma ausência conclusiva com mais de 30 minutos muda a tentativa para `not_found` e invalida o hash antigo: uma nova tentativa exige novo checkout/hash. Tentativas mais recentes, falhas HTTP, listagens incompletas e referências ambíguas permanecem bloqueadas.
- Novos pedidos usam `PaymentHash.hash` no `order.code`, além da metadata e da chave de idempotência já existentes. O código do item continua sendo a fatura. O webhook aceita o formato novo e `invoice_<id>` legado. A consulta inicial por fatura é seguida da referência única quando não há um único resultado completo. Pedidos antigos são correlacionados pela metadata em listagem do cliente, limitada a duas páginas; se houver mais páginas, nada é liberado. A API v5 documenta `code`/cliente/paginação, **não** filtro por metadata nem GET por chave de idempotência: [listar pedidos](https://docs.pagar.me/reference/listar-pedidos). Nenhum endpoint fictício foi acrescentado.
- Charge conhecida é consultada diretamente. Seu 404 não significa que nunca houve captura: mantém o bloqueio. Exclusão local, arquivamento ou vínculo excluído também mantêm o bloqueio no portal e no automático até GET confirmar falha sem captura ou cancelamento integral. Pagamento excluído não é ressuscitado. Essa regra substitui a expectativa antiga da fixture 008 de cobrar imediatamente após a exclusão; os demais contratos da 008 permanecem.
- Intenção de estorno confirmada com `target > Payment.refunded` gera `refund_incomplete` e exige conferência manual. Intenção não confirmada há mais de 30 minutos gera `refund_stalled` e GET: só é removida quando o acumulado remoto é zero; qualquer valor estornado gera `refund_remote_detected`, mantendo a intenção. Intenção recente não alerta nem é liberada. O novo timestamp fica no JSON existente; intenções anteriores usam `PaymentHash.updated_at`.
- Falha transacional de reversão persiste `pagarme_reversal_failed` fora do rollback. A conciliação tenta novamente pelo serviço nativo; se repetir a falha, gera `pending_reversal_failed`. O contorno de data da fase A é instalado e restaurado também no CLI. A suíte chama a fábrica numérica do Carbon no CLI da imagem, além de manter as regressões HTTP/FPM e de restauração do resolver.

### Canal e deduplicação

`PagarmePaymentDriver::alert()` continua sendo a entrada única. `Alerts` grava sincronamente pelo `SystemLogger` nativo, tipo **9001**, e usa `NinjaMailer`, os templates nativos e o mailer padrão da aplicação. Envia individualmente ao proprietário e aos administradores ativos da empresa; não envia ao cliente, ao membro comum nem ao vínculo excluído. `MAIL_MAILER=log` é conferido na configuração **e no conteúdo do arquivo de log**, além do evento nativo de entrega.

A chave de deduplicação e os IDs dos destinatários já atendidos ficam no JSON de `system_logs`, sob uma trava Redis. É uma chave por empresa/fatura/situação, sem expiração; se não houver fatura identificável, usa o ID remoto do pedido/charge. O alerta 8 usa empresa/hora UTC, compartilhado entre gateways e faturas. O registro persiste entre processos e limpezas do cache; conservar esses logs é parte da conservação da deduplicação. Um destinatário cuja entrega falha fica pendente; a próxima conciliação retoma a entrega. Alertas emitidos dentro de transação aguardam o commit: rollback não envia e-mail nem consome a chave.

| Alerta | Operação |
|---|---|
| 1 | `recurring_auto_bill_disabled` |
| 2 | `auto_bill_exhausted` |
| 3 | `pending_reversed` |
| 4 | `paid_amount_currency_mismatch` |
| 5 | `external_refund_or_chargeback` |
| 6 | `auto_bill_small_balance` |
| 7 | `order_amount_exceeded` |
| 8 | `credentials_rejected` |

Os alertas 1/2/6 consideram faturas abertas com saldo positivo nas empresas com gateway Pagar.me ativo, mesmo quando ainda não há cartão salvo. `webhook_unmatched_order`, `webhook_ambiguous_order`, `webhook_incompatible_*` e os demais bloqueios de identidade/alocação usam o mesmo canal. O cliente HTTP centraliza o alerta de 401/403, inclusive em portal, automático, cadastro, GET e estorno. Nenhuma mensagem usa exceção remota, corpo bruto, PAN, CVV ou credencial.

### Procedimento CLI para uma fatura

Execute no container/aplicação do backend, com o mesmo banco, Redis e configuração do processo web. Use o ID **numérico da empresa** e o ID **público/hash da fatura** (o da URL/API), não o número comercial da fatura:

```sh
php artisan pagarme:reconcile --company=1 --invoice=ID_PUBLICO_DA_FATURA
php artisan schedule:list --no-ansi
```

Para a execução horária completa ou para restringir a uma empresa:

```sh
php artisan pagarme:reconcile
php artisan pagarme:reconcile --company=1
```

1. Execute o comando direcionado e confira a fatura, o Payment e o log 9001. Código de saída 1 indica falha de consulta/processamento ou comando já em execução; a mensagem é sanitizada. Saída 0 não significa liberação: `uncertain`, `in_progress`, PENDING ou alerta de incompatibilidade continuam exigindo confirmação/conferência.
2. Para o **500 da exclusão HTTP da 008**, se o pagamento está PENDING e a charge está reprovada/cancelada, o comando faz GET e executa a exclusão/reversão nativa em CLI, sob trava e transação, usando o contorno do resolver. Não é necessário repetir a rota HTTP defeituosa. Se a consulta ainda indicar pagamento em análise ou pago, a fatura permanece bloqueada.
3. Se o Payment já foi excluído localmente, o comando consulta a charge antes de liberar; pagamento remoto ativo gera `deleted_payment_remote_active`. Não exclua hashes, não altere saldo/refunded, não limpe travas à força e não considere a exclusão local um cancelamento remoto.
4. Uma tentativa comprovadamente ausente há mais de 30 minutos libera **novo** hash/checkout. A reversão por falha desliga o auto-bill; o administrador confere o alerta e avisa o cliente antes de decidir reativá-lo. Intenção de estorno parcial/confirmada ou qualquer divergência exige conferência contábil, sem reaplicar dinheiro automaticamente.

Esse procedimento resolve os estados previstos nesta fase. Não oferece exclusão forçada de pagamento remoto pago nem estorno remoto via CLI.

### Diff exato do core na Fase B

`Gateway.php` e `InvoiceService.php` não mudaram em relação a `13f0fa8b4`. O único diff de core é:

```diff
diff --git a/app/Console/Kernel.php b/app/Console/Kernel.php
index d3042fcae..d949c620c 100644
--- a/app/Console/Kernel.php
+++ b/app/Console/Kernel.php
@@ -55,4 +55,5 @@ class Kernel extends ConsoleKernel
     protected function schedule(Schedule $schedule)
     {
+        $schedule->command('pagarme:reconcile')->hourly()->withoutOverlapping()->name('pagarme-reconcile')->onOneServer();
         /* Check for the latest version of Invoice Ninja */
         $schedule->job(new VersionCheck())->daily();
```

O overlay de testes inclui esse terceiro arquivo do core e o novo comando. A ADR-007 já prevê essa extensão; não houve mudança de outro arquivo do core.

### Limites preservados

- Lease por fatura de 120 s; trava global de 7200 s. Não cobrem suspensão arbitrária nem duração total irrestrita. A busca legada para após duas páginas para limitar as chamadas dentro da lease. Uma listagem ainda paginada exige conferência manual e nunca libera automaticamente.
- O core de estorno do painel permanece sem transação abrangente; contabilização parcial somente alerta. Estorno apenas local antes de estorno pelo gateway continua bloqueando o pagamento por divergência de acumulado.
- O contorno Carbon cobre as rotas Pagar.me e a conciliação CLI, sem corrigir outros caminhos do FPM. A verificação de runtime/imagem/upgrade continua na 010. `Application::terminating` continua tendo as ressalvas de worker/Octane registradas na fase A.
- A entrega de e-mail e a gravação do destinatário no banco não são uma transação distribuída: morte do processo entre entrega e gravação pode repetir um e-mail; não repete pagamento. Falhas observáveis do mailer são retomadas.
- A rota pública mantém 1000 requisições/minuto/IP. Webhook forjado com localizador válido ainda pode causar GET autenticado. Sem mudança de rota, rate limit ou assinatura nesta fase.
- Créditos continuam fora da pré-condição operacional; automático/admin sem CVV e portal com CVV preservados. API real, homologação 011, infraestrutura, push, PR e deploy não foram executados.

### Evidência da Fase B

**Resultado final: 154 PASS, saída 0, aproximadamente 672,24 s (11min12s), em 28/11/2026.** Os PASS são grupos de assertivas. A auditoria final encontrou PAN=0, CVV=0, segredo em texto=0 e corpo bruto=0 nas fontes verificadas; containers e volumes exclusivos removidos.

A saída integral da execução final fica em [`evidence-009b.txt`](evidence-009b.txt), usando o mesmo comando completo reproduzido acima. Os grupos `009B` conferem:

| Critério | Evidência |
|---|---|
| 8 | `C8`: incerta e órfã pagas, replay, órfã recente sem GET, ausência após 30 min com novo pagamento no portal, tentativa recente bloqueada; `PENDING sem webhook` e reversão HTTP 503 → CLI. |
| 9 | `C9 recurring_auto_bill_disabled`, `auto_bill_exhausted`, `auto_bill_small_balance`: log/e-mail e deduplicação entre processos; `C9 negativos`: faturas pagas, avulsas desligadas, duas tentativas e R$ 1 sem alerta. |
| 10 | `C10 alertas 4/7`: captura excedente sem Payment, alerta/e-mail único; `C10 alerta 8`: 401/403 em mais de uma fatura, uma empresa/hora, renovação na hora seguinte e 400 sem alerta. |
| 11 | `C11 lista vazia/ambígua`: referência única resolve; referência ainda ambígua bloqueia; `paginação`: consulta legada incompleta para após duas páginas; ausência legada completa e 404 conhecido têm resultados distintos. |

| Alerta | Grupos que verificam emissão, deduplicação e ausência indevida |
|---|---|
| 1 | `C9 recurring_auto_bill_disabled` e `C9 negativos` |
| 2 | `C9 auto_bill_exhausted` e `C9 negativos` |
| 3 | `alerta 3/reversão`, `PENDING sem webhook` e rollback 009A |
| 4 | `C10 alertas 4/7`, `C8` pago exato e `009A C7` |
| 5 | `alerta 5`, `009A C4/C6` e `009A R1 alerta 5` (confirmação tardia do painel sem falso positivo) |
| 6 | `C9 auto_bill_small_balance` e `C9 negativos` |
| 7 | `C10 alertas 4/7`, `C8` pago exato e regressões 007/008 de captura excedente/taxa |
| 8 | `C10 alerta 8` e chamadas bem-sucedidas dos demais cenários |

Uma execução intermediária foi interrompida por um subprocesso CLI sem saída PHP; o harness anterior não preservava seu código/sinal. A captura desses campos foi acrescentada, sem alterar imagem, JIT ou runtime. A causa dessa interrupção não foi determinada e não é atribuída ao defeito do FPM. A execução seguinte voltou a passar pelo mesmo cenário; o resultado integral final é registrado na evidência.

Os grupos adicionais verificam intenções de estorno confirmadas/paradas/recentes; exclusão local com charge ainda paga; destinatários ativos e excluídos; falha e retomada do mailer; e-mails de `webhook_unmatched_order`, `webhook_ambiguous_order` e `webhook_incompatible_attempt/balance` com replay HTTP; trava global do comando; `schedule:list`; conciliação concorrente com o job `AutoBill` do cron, webhook e portal, sem novo POST ou dinheiro duplicado. A auditoria final continua procurando PAN/CVV/segredo e corpo bruto nas tabelas, sessões, respostas e logs.
