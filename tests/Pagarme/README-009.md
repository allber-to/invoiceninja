# Story 009 — Fase A

Base: `c04b3e642`, branch `luizstay/feat-pagarme`. Escopo: critérios 1–7. A aprovação dos CTOs continua pendente.

## Decisões

A implementação reutiliza `OrderPayment`, `InvoiceLock`, `completePendingPayment`, `deletePayment` e `refundPayment`. Não acrescenta dependências, migrações, fila, cron ou canal de e-mail.

- `Webhook` aceita apenas os eventos registrados em `Gateway::getMethods()`. O corpo fornece somente o localizador. IDs inválidos, eventos desconhecidos e charges inexistentes recebem JSON vazio/200; falha de consulta ou contenção recebe JSON vazio/503 para permitir reentrega. Nunca há mensagem remota nem corpo bruto no log/resposta.
- Consulta GET autenticada por charge, feita sob as travas das faturas em ordem crescente. Para recuperar uma charge sem Payment, consulta também o pedido e sua metadata. Confere empresa/gateway, cliente remoto, hash, moeda, valor, tentativa `uncertain`/`in_progress`, saldo e ausência de invalidação. Estado incompatível ou divergência somente gera log.
- Antes de consultar/gravar modelos, o webhook usa `company.db`, como os jobs contábeis nativos. A rota pública pode selecionar outro alias da mesma base; misturar conexões durante a exclusão causou timeout na primeira rodada. O alinhamento resolve isso no código novo, sem alterar o core.
- `OrderPayment` deduplica por empresa/gateway/charge, incluindo pagamentos excluídos, antes de `createPayment()` confirmar taxas. A gravação continua sendo a aprovada na 007/008.
- PENDING aprovado usa `completePendingPayment`. PENDING em charge `failed`/`canceled` usa exclusão nativa e marca FAILED em transação; reabre a fatura, desliga auto-bill e registra `pending_reversed`. A medida também protege cancelamentos e falhas de pendentes além da reprovação antifraude.
- Estorno pelo painel usa GET antes do DELETE, valores inteiros em centavos e chave determinística por gateway/charge/total anterior/total desejado. Erro lança `PaymentRefundFailed`; o HTTP 401 da resposta é o contrato nativo dessa exceção. Timeout de transporte consulta novamente a charge. Só confirma quando `canceled_amount` é exatamente o total desejado.
- A intenção de estorno fica no `PaymentHash.data.pagarme_refund`. Ela protege o intervalo entre a confirmação remota e a gravação posterior feita pelo core: webhook ou estorno concorrente não podem reaplicar uma confirmação ainda não persistida pelo `RefundPayment`.
- Recusas HTTP definitivas (400/401/403/404/412/422) removem a intenção sem sucesso, permitindo corrigir o valor; a chave de uma repetição com o mesmo valor continua igual. Falha de transporte, 5xx ou resposta sem confirmação mantém a intenção para consulta/repetição segura.
- Se um estorno externo parcial altera o total local enquanto uma intenção ainda está incerta, a repetição não ganha uma chave nova: o total anterior também precisa coincidir. O webhook continua podendo aplicar somente o delta que a API confirmar.
- Estorno externo usa o delta entre `canceled_amount` e `Payment.refunded`. Charge `chargedback` confirma a devolução do valor capturado. Aplica pelas faturas em ordem de ID, via `refundPayment`, `gateway_refund=false`, `via_webhook=true`, sem recibo. Replay não gera novo estorno nem alerta.
- `PagarmePaymentDriver::alert()` é o único ponto de extensão dos alertas da Fase B. Nesta fase grava somente log 9001: `pending_reversed` (alerta 3), `paid_amount_currency_mismatch` (4) e `external_refund_or_chargeback` (5), além das incompatibilidades que bloqueiam aplicação. Sem e-mail ou deduplicação por hora da Fase B.

## Evidência

Comando completo:

```sh
PLAYWRIGHT_MODULE=/Users/luizgustavoavila/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright/index.mjs python3 -I tests/Pagarme/run.py
```

Resultado final: **122 PASS, código de saída 0**, executado em 28/11/2026 com o comando acima. Saída integral em [`evidence-009a.txt`](evidence-009a.txt). Os PASS são grupos de assertivas, não quantidade de casos individuais. Inclui regressões 006/007/008, os critérios 1–7 da 009A e auditorias finais: PAN=0, CVV=0, segredo em texto=0 e corpo bruto de webhook=0 nas tabelas/logs; respostas do portal e logs dos containers também aprovados. Containers e volumes exclusivos da suíte foram removidos.

O portal é exercitado no navegador; estornos do painel usam a rota administrativa real do backend. Não houve automação de clique na interface React de reembolso. O audit final procura também o marcador do corpo forjado em todas as tabelas e logs, além de PAN/CVV/chave secreta.

| Critério | Grupo de evidência da suíte |
|---|---|
| 1 — webhook forjado | `009A C1`: valor/status/moeda adulterados não concluem PENDING; ignorados sem API; GET 503 sem mutação e 404 ignorado; resposta vazia. `009A eventos`: todos os 15 nomes usam estado consultado. |
| 2 — duplicidade | `009A C2/C7`: duas entregas concorrentes e replay recuperam exatamente um Payment, sem novo POST de cobrança. |
| 3 — pendente | `009A C3`: aprovação, reprovação antifraude, falha e cancelamento por rotas HTTP reais; fatura aberta, FAILED excluído, auto-bill desligado e log único. |
| 4 — estorno pelo painel | `009A C4/C6`: parcial e restante total via `/api/v1/payments/refund`. `009A C4 erro`: HTTP 422/503 e resposta sem confirmação deixam saldo/status/refunded inalterados. |
| 5 — timeout | `009A C5`: timeouts reais de 20 s, sequência GET/DELETE/GET, confirmação ou recusa conforme a consulta; repetição com mesma chave. |
| 6 — estorno externo/chargeback | `009A C6`: parcial, total, recuperação já parcialmente estornada e os dois eventos de chargeback (também `data.charge.id`), metadata `via_webhook`, alerta 5 e replay. `009A C4/C6`: painel seguido do webhook sem dupla contagem. `009A concorrência` e `009A estorno incerto`: bloqueio durante a gravação nativa e após mudança do total anterior. |
| 7 — charge sem Payment | `009A C2/C7` e `009A C7`: metadata, valor exato, valor menor/maior, moeda divergente, tentativa incompatível e cliente remoto diferente. |

A pré-verificação inicial executou a suíte anterior e duas operações nativas por HTTP: exclusão de PENDING e estorno de R$ 10 sem gateway. Ambas retornaram 200 com saldos corretos. Em duas execuções intermediárias, a reversão de PENDING falhou; a instrumentação identificou `ArgumentCountError` em uma delas. Na execução final, já com diagnóstico de arquivo/linha, as três reversões e toda a suíte passaram. Assim, a origem exata dessa falha intermitente não foi determinada; não se presume que seja a mesma causa do 500 herdado da 008, nem que tenha sido corrigida. O webhook responde 503 e mantém a transação sem aplicar a reversão quando isso ocorre. Nenhum arquivo extra do core, vendor ou configuração da imagem foi alterado para contornar a falha.

Outra execução intermediária completou os cenários funcionais, mas falhou na auditoria das respostas do portal, que antes não distinguia resposta indisponível de coincidência com os marcadores sensíveis. A suíte agora aguarda a leitura das respostas antes de fechar cada contexto e identifica a categoria da falha sem imprimir conteúdo. Os detectores de PAN/CVV/segredo não foram relaxados.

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

Core tocado nesta rodada: **somente `app/Models/Gateway.php`**, para usar a lista compartilhada de eventos. `InvoiceService.php` permanece intacto desde a 008. Helpers novos: `Pagarme/Webhook.php` e `Pagarme/Refund.php`; alterações pequenas em driver, API, trava e `OrderPayment`. Stub, fixtures PHP/JS e suíte pura ampliados.

- Redis continua obrigatório. A trava de `refund()` cobre consulta/DELETE/confirmação; a intenção persistida bloqueia a aplicação concorrente até o core salvar o resultado local. Se o processo morrer após a confirmação e antes da gravação nativa, permanece bloqueado para conferência manual. Não se presume que uma espera autorize reaplicar dinheiro; a recuperação automática dessa janela não foi construída nesta fase.
- Créditos no pagamento continuam fora da pré-condição operacional da 008. O driver os rejeita, mas `RefundPayment::updateCreditables()` roda antes do driver, sem transação: manter créditos desligados segue obrigatório.
- Recuperação sem Payment exige valor exato; captura parcial ou acima do pedido não é aplicada automaticamente por este webhook. A captura parcial síncrona aprovada na 007/008 permanece preservada.
- Pedidos com várias charges e notificações sem localizador de charge/pedido reconhecido não são conciliados por inferência. Chargeback só é refletido após GET confirmar `chargedback`; não há integração de contestação.
- A exclusão local de Payment não cancela a charge remota e o webhook não ressuscita pagamento excluído. Conciliação, tentativas órfãs, alertas horários/e-mail e roteiro CLI pertencem à Fase B.
- Nenhuma mudança de `Kernel.php`, imagem, 010/011, push, PR ou deploy. Sem WHMCS/cPanel/EasyPanel/API real. Testes usam rede Docker interna e stub; a suíte baixa somente o JavaScript público de tokenização e intercepta sua comunicação de cartão.
