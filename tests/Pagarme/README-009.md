# Story 009 — Fases A e B

Branch `luizstay/feat-pagarme`. Fase A: critérios 1–7, commits `bd6065aa6` e `13f0fa8b4`, aprovada com ressalvas nos pareceres R2. Fase B: critérios 8–11, conciliação, alertas e procedimento CLI. Entrega inicial `5a143991d`; correção R1 `e510bb202`; correção R2 dos pareceres Astra/Opus, ainda sujeita à reavaliação dos CTOs.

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

- `uncertain` é consultada; `in_progress` só é tratada como órfã quando `pagarme_attempt.started_at` tem mais de 30 minutos. Uma resposta paga compatível gera um único Payment; pendente gera/conserva PENDING; reprovação de PENDING reutiliza a reversão transacional aprovada. Uma ausência conclusiva com mais de 30 minutos desde `started_at` muda a tentativa para `not_found` e invalida o hash antigo: uma nova tentativa exige novo checkout/hash. O timestamp é persistido imediatamente antes do POST, no portal e no automático, e preservado nos retries da mesma tentativa. A idade do hash não participa dessas regras. Sem `started_at`, não se declara órfã nem se libera por ausência. Tentativas mais recentes, falhas HTTP, listagens incompletas e referências ambíguas permanecem bloqueadas.
- Toda tentativa usa `PaymentHash.hash` no `order.code`, além da metadata e da chave de idempotência. O código do item continua sendo a fatura. A busca usa somente a referência própria e o cliente: **uma página**, sem varredura legada, fallback por fatura ou migração (decisão do proprietário: nada foi para produção e só há clientes novos). Resposta ambígua/paginada bloqueia e alerta; o CLI direcionado abaixo permite consultar uma charge conferida no painel. A API v5 documenta `code`/cliente/paginação, não filtro por metadata nem GET por chave de idempotência: [listar pedidos](https://docs.pagar.me/reference/listar-pedidos).
- `failed` sem `paid_amount` ou com zero é aceito como ausência de captura, sempre validando valor, BRL, cartão e cliente. `canceled` sem captura continua exigindo zero explícito; cancelamento integral exige acumulado confirmado. Conferência v5 em 28/11/2026: [Cobranças](https://docs.pagar.me/reference/cobran%C3%A7as-1) enumera `failed` e não documenta `paid_amount` como campo obrigatório. Isso não autoriza assumir zero para qualquer outro estado: dado contraditório mantém o bloqueio e gera alerta deduplicado; charge `failed` de Payment excluído não passa por `Refund::total`.
- Charge conhecida é consultada diretamente. Seu 404 não significa que nunca houve captura: mantém o bloqueio. Exclusão local, arquivamento ou vínculo excluído também mantêm o bloqueio no portal e no automático até GET confirmar falha sem captura ou cancelamento integral. Pagamento excluído não é ressuscitado. Essa regra substitui a expectativa antiga da fixture 008 de cobrar imediatamente após a exclusão; os demais contratos da 008 permanecem.
- Intenção de estorno confirmada com `target > Payment.refunded` gera `refund_incomplete` e exige conferência manual. Intenção não confirmada há mais de 30 minutos e ainda não contabilizada até o alvo gera `refund_stalled` e GET. Acumulado remoto zero remove a intenção. **Sem webhook, o estorno remoto de uma intenção travada cujo alvo ainda não foi contabilizado não é aplicado pela conciliação**: mantém a intenção, gera `refund_remote_detected` uma vez e repete o GET horário até o administrador refazer o estorno com o mesmo valor no painel. Quando o remoto já é igual ao alvo, essa repetição contabiliza a confirmação existente sem outro DELETE. Se houver divergência de valores, exige conferência manual; não se deve ajustar o saldo nem limpar a intenção à força.
- `Refund::clearCompletedIntent` exige total remoto validado igual ou superior ao alvo e `Payment.refunded` igual ou superior a **todo o total remoto**, independentemente do antigo `confirmed`. Se o alvo já foi contabilizado e existe excedente remoto, a conciliação encaminha a diferença para `Webhook::apply` conservando a intenção. A remoção ocorre na mesma transação da contabilização integral; falha reverte dinheiro e conserva a pendência para a próxima rodada. No replay sem delta, só remove depois de verificar a contabilização já persistida. Intenção confirmada pelo painel também é consultada antes de ser encerrada. Encerrada, sai da seleção horária e não gera novos GETs. Intenção recente ainda aberta não alerta nem é liberada por idade. `guardDeleted` filtra os hashes ainda não liberados e carrega seus Payments em conjunto. A busca de associação por JSON foi preservada: a exclusão nativa pode remover fisicamente todos os `paymentables`; usar só esses vínculos perderia a proteção, especialmente em múltiplas faturas. Não há substituição simples e segura por esses vínculos, e não se adicionou tabela/migração. O timestamp fica no JSON existente; intenções anteriores usam `PaymentHash.updated_at` para verificar a idade.
- Falha transacional de reversão persiste `pagarme_reversal_failed` fora do rollback. A conciliação tenta novamente pelo serviço nativo; se repetir a falha, gera `pending_reversal_failed`. O contorno de data da fase A é instalado e restaurado também no CLI. A suíte sonda a fábrica numérica do Carbon no CLI da imagem, além de manter as regressões HTTP/FPM e de restauração do resolver.

### Canal e deduplicação

`PagarmePaymentDriver::alert()` continua sendo a entrada única. `Alerts` grava sincronamente pelo `SystemLogger` nativo, tipo **9001**, e usa `NinjaMailer`, os templates nativos e o mailer padrão da aplicação. Envia individualmente ao proprietário e aos administradores ativos da empresa; não envia ao cliente, ao membro comum nem ao vínculo excluído. `MAIL_MAILER=log` é conferido na configuração **e no conteúdo do arquivo de log**, além do evento nativo de entrega.

A chave de deduplicação e os IDs dos destinatários já atendidos ficam no JSON de `system_logs`, sob uma trava Redis, sem expiração. Alertas **3/4/5/7 e incompatíveis/unmatched/ambiguous** usam identidade do evento: charge + status + `canceled_amount` (hash SHA-256), referência remota ou hash da tentativa quando não há charge identificada. Estorno parcial seguido de chargeback na mesma fatura gera dois alertas; replay do mesmo evento não repete envio. Os alertas **1/2/6** usam fatura/situação. Para os alertas 1 e 2, a última tentativa automática identifica o episódio: reativação seguida de novo esgotamento gera nova chave, mesmo sem uma conciliação entre os dois episódios. **A renovação do alerta 2 depende de nova tentativa automática**; apenas desligar/reativar auto-bill ou alterar o contador não muda sua chave. Os alertas `refund_stalled`, `refund_incomplete`, `refund_remote_detected`, `reconcile_inconclusive` e `deleted_payment_remote_active` usam o hash da tentativa mais a chave e o `created_at` da intenção; sem intenção, usam o SHA-256 dos campos da charge que determinam o motivo (ID, status, valores, moeda, método e ID do cliente). `reconcile_inconclusive` inclui também esse motivo quando há intenção aberta. Uma nova intenção idêntica após outra encerrada gera novo alerta pelo `created_at`; retries da mesma intenção preservam esse timestamp e a Idempotency-Key do DELETE. Replay conserva a chave. Nenhum corpo bruto é registrado. O alerta **8** usa empresa/hora UTC, compartilhado entre gateways/faturas.

O registro é feito sob a trava da fatura; envio somente depois de liberar **todas** as travas da execução/Fiber (inclusive as retidas até o término da requisição). Alertas emitidos em transação aguardam o commit: rollback não registra nem envia. Falha de envio preserva `mail_pending` e a próxima conciliação retoma. Falha do callback de 401/403 não substitui a `ApiException` original. Conservar os logs preserva a deduplicação entre processos e limpezas do cache.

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

Para referência **ambígua ou paginada**, primeiro confira no painel da Pagar.me o cliente, pedido, charge, valor, moeda e metadata `payment_hash`. Verifique se existem outras charges potencialmente pagas: não escolha uma arbitrariamente. Com uma única charge correspondente confirmada, execute:

```sh
php artisan pagarme:reconcile --company=1 --invoice=ID_PUBLICO_DA_FATURA --hash=HASH_DA_TENTATIVA --charge=ch_ID_CONFERIDO
```

O comando exige as quatro opções, restringe empresa/fatura/hash e faz GET autenticado da charge e do pedido sob as mesmas travas. Confere `code` e metadata, cliente, valor em centavos, BRL, cartão, vínculo do pedido e eventual charge já conhecida. Não aceita pedido com múltiplas charges, troca de charge de uma tentativa conhecida ou charge de outro hash. Usa o processamento contábil normal, sem POST/DELETE remoto; replay não duplica Payment. Qualquer divergência preserva o bloqueio. Pedido com várias charges ou inconsistência contábil continua exigindo investigação; este comando não força a liberação.

Esse procedimento resolve os estados previstos nesta fase. Não oferece exclusão forçada de pagamento remoto pago nem estorno remoto via CLI.

### Diff exato do core na Fase B

`Gateway.php` e `InvoiceService.php` não mudaram em relação a `13f0fa8b4`. O único diff de core é:

```diff
diff --git a/app/Console/Kernel.php b/app/Console/Kernel.php
index d3042fcae..7b783feca 100644
--- a/app/Console/Kernel.php
+++ b/app/Console/Kernel.php
@@ -54,6 +54,7 @@ class Kernel extends ConsoleKernel
      */
     protected function schedule(Schedule $schedule)
     {
+        $schedule->command('pagarme:reconcile')->hourly()->withoutOverlapping(50)->name('pagarme-reconcile')->onOneServer();
         /* Check for the latest version of Invoice Ninja */
         $schedule->job(new VersionCheck())->daily();
```

Na correção R1, em relação à entrega `5a14399`, o diff de core é somente:

```diff
diff --git a/app/Console/Kernel.php b/app/Console/Kernel.php
index d949c620c..7b783feca 100644
--- a/app/Console/Kernel.php
+++ b/app/Console/Kernel.php
@@ -54,7 +54,7 @@ class Kernel extends ConsoleKernel
      */
     protected function schedule(Schedule $schedule)
     {
-        $schedule->command('pagarme:reconcile')->hourly()->withoutOverlapping()->name('pagarme-reconcile')->onOneServer();
+        $schedule->command('pagarme:reconcile')->hourly()->withoutOverlapping(50)->name('pagarme-reconcile')->onOneServer();
         /* Check for the latest version of Invoice Ninja */
         $schedule->job(new VersionCheck())->daily();
```

O overlay de testes inclui esse terceiro arquivo do core e o novo comando. A ADR-007 já prevê essa extensão; não houve mudança de outro arquivo do core.

Na correção R2, em relação a `e510bb202`, **não há diff de core**: `Kernel.php`, `Gateway.php` e `InvoiceService.php` permanecem inalterados.

### Limites preservados

- Lease por fatura de 120 s, preservada; mutex do agendador de **50 minutos** e trava global de **3000 s**. SIGKILL deixa travas até esses limites, abaixo da próxima rodada horária. A expiração global permite nova execução, enquanto as travas por fatura e a deduplicação por charge protegem a aplicação do dinheiro. Pausas arbitrárias acima da lease por fatura continuam fora da garantia herdada.
- O core de estorno do painel permanece sem transação abrangente; contabilização parcial somente alerta. Estorno apenas local antes de estorno pelo gateway continua bloqueando o pagamento por divergência de acumulado.
- O contorno Carbon cobre as rotas Pagar.me e a conciliação CLI, sem corrigir outros caminhos do FPM. A verificação de runtime/imagem/upgrade continua na 010. `Application::terminating` continua tendo as ressalvas de worker/Octane registradas na fase A.
- `Mail::to()->send(NinjaMailer)` usa o **mailer padrão da aplicação, não o da empresa**. Revisar na 010; não implementado nesta rodada.
- A entrega de e-mail e a gravação do destinatário no banco não são uma transação distribuída: morte do processo entre entrega e gravação pode repetir um e-mail; não repete pagamento. Falhas observáveis do mailer são retomadas.
- A rota pública mantém 1000 requisições/minuto/IP. Webhook forjado com localizador válido ainda pode causar GET autenticado. Sem mudança de rota, rate limit ou assinatura nesta fase.
- Créditos continuam fora da pré-condição operacional; automático/admin sem CVV e portal com CVV preservados. API real, homologação 011, infraestrutura, push, PR e deploy não foram executados.

### Evidência da Fase B — histórico da correção R1

**Resultado da R1: 162 PASS, saída 0, aproximadamente 745.65 s, em 28/11/2026.** Saída integral preservada em `e510bb202:tests/Pagarme/evidence-009b.txt`. Auditoria de PAN/CVV/segredo/corpo bruto zerada; containers e volumes exclusivos removidos. Comando completo: o mesmo reproduzido na seção de evidência da Fase A. Sem API real; o download do tokenizador oficial é público e o navegador intercepta sua comunicação.

| Correção | Evidência de regressão |
|---|---|
| 1 — relógio | `R1 relógio`: hash de 40 min/tentativa de 1 min, incerta e órfã, ausência e avanço além de 30 min; ausência de timestamp bloqueia. `R1 portal real`: checkout envelhecido antes do POST. `R1 alerta 1`: timestamp do POST automático. |
| 2 — travas | `R1 SIGKILL real`: `schedule:run` real, com somente o evento registrado da Pagar.me selecionado pelo harness, processos scheduler/worker mortos com sinal 9 durante a gravação; TTLs órfãos Redis conferidos em até 3000/3000/120 s e CLI bloqueado antes da expiração. O teste encurta os TTLs verificados para 1,2 s (sem apagar/forçar liberação), aguarda expiração real e executa novamente o mesmo evento: um Payment, valor uma vez, nenhum POST novo. Não aguarda 50 minutos de relógio real. |
| 3 — failed | `R1 failed padrão`: stub sem `paid_amount` e com zero; tentativa vira `declined`, Payment excluído vira `remote_released`; dado contraditório alerta e mantém bloqueio sem exceção. |
| 4 — evento | `R1 alerta 5 por evento`: webhook parcial seguido de chargeback, dois logs/dois e-mails na mesma fatura e replay sem duplicação. Demais alertas preservam regressões positivas/negativas/deduplicação. |
| 5 — referência/CLI | `R1 C11 paginação`, `R1 CLI manual`: consulta única por referência, bloqueio e saída manual, recusa de valor/moeda/metadata/cliente/charge alheia e replay. |
| 6 — e-mail fora da trava | `R1 e-mail fora da trava`: `MessageSending` adquire a trava da fatura durante a entrega; alerta registrado, falha de mailer e retomada persistentes. |
| 7 — 401/403 | `R1 alerta 8`: callback que lança exceção mantém o código original da `ApiException`. |
| 8 — intenções/guarda | `R1 intenção concluída`: intenção totalmente contabilizada removida e zero GET na rodada seguinte; exclusão local continua bloqueada até confirmação remota; `guardDeleted` conserva a proteção mesmo depois da remoção física dos vínculos nativos, excluindo os hashes já liberados. |
| 9 — novo esgotamento | `R1 alerta 1`: dois esgotamentos reais do AutoBill, separados por reativação; um log/e-mail por episódio e replay silencioso. |

Continuam as regressões integrais 006/007/008/009A, concorrência conciliação × cron × webhook × portal, `schedule:list`, rollback/reentrega, destinatários ativos e auditoria de PAN/CVV/segredo/corpo bruto. A interrupção sem diagnóstico registrada na entrega `5a143991d` permanece como histórico sem causa atribuída; o SIGKILL desta rodada é uma injeção deliberada e identificada do teste.

Na correção R1, a falha intermitente da sonda numérica foi localizada: `reconcile.php → CarbonImmutable::createFromTimestamp → Timestamp.php:34/52 → rawCreateFromFormat → Creator.php:587 (ArgumentCountError)`. Acontece depois do comando, no próprio harness. A sonda continua e informa `DIAGNÓSTICO 009B` se falhar; não é uma exigência de conserto do runtime nesta story. As assertivas contábeis, de rollback e de instalação/restauração do resolver continuam obrigatórias, sem catch genérico nos testes do produto. Core, vendor, imagem e JIT preservados; revisão do runtime permanece na 010.

A auditoria inicialmente marcou como CVV uma sequência numérica dentro da referência SHA-256 do evento `ch_Stub21/paid/0` (alerta 7). A referência é derivada somente de ID/status/acumulado, sem dados de cartão. A busca de CVV agora desconsidera tokens SHA-256 completos; PAN, chave e marcador de corpo bruto continuam sendo procurados no conteúdo integral. Regressões exercitam o hash coincidente e vazamentos simulados em JSON, formulário e texto (inclusive com prefixo/sufixo), nos validadores PHP e JavaScript. Falhas da auditoria informam apenas verificação, tabela/coluna e categoria, nunca o valor encontrado.

### Evidência da Fase B — correção R2

Base: `e510bb202`. Correção obrigatória do parecer Astra e duas ressalvas do Opus, com reaproveitamento das alterações sem commit deixadas pela execução interrompida.

**Resultado da R2: 171 PASS, saída 0, 758,63 s (12min39s), em 29/11/2026.** Nove grupos novos da R2 e todas as regressões 006/007/008/009A passaram. Saída integral preservada em `5ece0cb6b:tests/Pagarme/evidence-009b.txt`. Auditoria de PAN/CVV/segredo/corpo bruto zerada; nenhuma chamada à API externa. Containers e volumes exclusivos removidos. A sonda Carbon registrou o diagnóstico conhecido, sem falha das assertivas do produto. Antes da execução, foi necessário iniciar o Docker e remover apenas os recursos de teste remanescentes da interrupção; runner preservado.

| Correção | Evidência de regressão |
|---|---|
| 1 — encerrar intenção concluída | `R2 intenção tardia`: `confirmedLater` solicita R$ 10, recebe 422 sem confirmação e mantém estorno local zero; GET/webhook confirma R$ 10 e encerra a intenção. Duas conciliações, aos 31 e 91 minutos, não encontram pendência nem geram alerta/e-mail/GET; saldo, pago, totais do cliente, Payment, aplicações e eventos de caixa permanecem iguais. `R2 conciliação concluída`: intenção antiga ainda `confirmed=false`, já contabilizada, encerra com um GET e não volta na rodada seguinte. Estorno intermediário de R$ 5 mantém o alvo de R$ 10 aberto; replay sem delta também encerra a intenção após a contabilização nativa. |
| 2 — alertas por episódio | `R2 episódios`: `refund_stalled`, `refund_incomplete`, `refund_remote_detected`, `reconcile_inconclusive` e `deleted_payment_remote_active` produzem dois logs/e-mails para duas intenções ou motivos no mesmo Payment, sem reenvio no replay. `R2 motivo inconclusivo` também cobre mudança de contradição na mesma tentativa sem Payment. A fixture calcula a chave da intenção com os mesmos componentes usados pelo estorno real. |
| 3 — renovar alerta 2 | `R2 alerta 2`: reativação e nova tentativa real do job AutoBill identificam cada episódio de `auto_bill_exhausted`; dois logs/e-mails, nenhum reenvio no replay. O harness fixa três tentativas mantendo auto-bill ligado para reproduzir a condição específica do alerta 2, pois o esgotamento nativo desliga auto-bill e aciona o alerta 1, cuja regressão real foi preservada. |

Comando da suíte integral:

```sh
PLAYWRIGHT_MODULE=/Users/luizgustavoavila/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright/index.mjs python3 -I tests/Pagarme/run.py
```

### Evidência da Fase B — correção R3

**Resultado final: 177 PASS, saída 0, 795,28 s (13min15s), em 29/11/2026.** Seis grupos novos R3 e regressões completas 006/007/008/009A aprovados. Saída integral em [`evidence-009b.txt`](evidence-009b.txt). Auditoria sensível zerada, zero chamadas à API real e containers/volumes exclusivos removidos. Diagnóstico Carbon herdado registrado, sem falha das assertivas do produto.

A primeira execução parou em uma expectativa incorreta do teste novo: esperava um e-mail total, mas a fixture anterior cadastra proprietário e administrador ativos. A assertiva passou a conferir uma entrega por destinatário e nenhum reenvio no replay; a suíte inteira foi reexecutada até passar, sem alteração adicional de produto.

Base: `5ece0cb6b`. Correção obrigatória do parecer Astra e ressalvas do Opus da rodada 3. Diff de produto limitado a `Refund.php`, `Reconcile.php` e `Alerts.php`; `Webhook::apply` mantém sua transação existente. **Nenhum arquivo do core alterado nesta rodada.**

| Correção | Evidência de regressão |
|---|---|
| 1 — preservar pendência no excedente | `R3 excedente confirmed=false/true`: alvo/local R$ 10 e remoto R$ 15, falha injetada após a gravação nativa do Payment. Intenção, Payment, saldo/pago, cliente, aplicações e eventos de caixa preservados pelo rollback; próxima rodada aplica R$ 5, encerra e alerta uma vez. Rodada seguinte não seleciona, não faz GET e não altera dinheiro. `R3 webhook excedente` cobre a mesma falha via HTTP 503 e reentrega. |
| 2 — remoto igual ao alvo, local menor | `R3 intenção travada`: alvo/remoto R$ 10, local zero. Intenção e dinheiro preservados; `refund_stalled` e `refund_remote_detected` são entregues uma vez cada. Replay e rodada uma hora depois repetem somente o GET. |
| 3 — webhook com intenção aberta e excedente | `R3 webhook excedente`: intenção real não confirmada de R$ 10, local R$ 10, remoto R$ 15. Reentrega contabiliza somente R$ 5 e encerra; replay não altera totais, aplicações, eventos ou metadados. Alerta 5: um log e uma entrega por destinatário ativo, nenhuma durante o rollback. |
| 4 — nova intenção idêntica | `R3 intenção idêntica`: mesma chave determinística, mesmos valores anterior/alvo, novo `created_at` após encerramento com remoto zero. Dois episódios geram dois logs/e-mails `refund_stalled`; replay silencioso. O teste real de timeout da 009A também exige timestamp e Idempotency-Key preservados ao repetir a mesma intenção. |
| 5 — motivo inconclusivo com intenção | `R3 motivo com intenção aberta`: respostas `processing` e `pending` para a mesma intenção geram alertas/e-mails distintos; replay de cada motivo silencioso, intenção e dinheiro preservados. |
| 6 — limites documentados | Seções de conciliação e deduplicação registram a ausência de contabilização de intenção travada ainda abaixo do alvo sem webhook, GET horário até repetição administrativa com o mesmo valor e dependência de nova tentativa automática para renovar o alerta 2. |
