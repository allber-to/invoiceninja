# Story 008 — cobrança automática e botão “Cobrar”

Implementação na branch `luizstay/feat-pagarme`, sobre `3d663ec`, com regressão das stories 006 e 007. A regra central usa os fluxos nativos: recorrente → `SendRecurring` → fatura Enviada → `AutoBillCron`/`AutoBill` → `tokenBilling`; o botão chama `POST /api/v1/invoices/bulk` com `action=auto_bill`. Nenhum arquivo do core foi alterado nesta story.

## Reprodução e evidência

```sh
PLAYWRIGHT_MODULE=/Users/luizgustavoavila/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright/index.mjs python3 tests/Pagarme/run.py
```

**Resultado final em 28/11/2026: exit 0, 70 linhas PASS**, incluindo regressão 006/007 e 22 grupos da 008. [Saída consolidada](evidence-008.txt). Sintaxe de 23 arquivos PHP validada, testes puros em PHP 8.3.36, fluxos reais na imagem com PHP 8.5.12, auditorias de banco/logs/sessões/respostas aprovadas, 14 tokenizações interceptadas e zero chamadas à API externa de pagamentos. Todos os containers, redes e volumes do projeto descartável foram removidos. `git diff --check` e `node --check` dos três scripts JavaScript também passaram.

A suíte usa a imagem oficial fixada pelo runner, MySQL, Redis, nginx, stub HTTP Node e Chrome. Não executa a suíte upstream. `automatic.mjs` chama processos PHP no container, verifica o estado no banco e as chamadas recebidas pelo stub. Dois processos Docker simultâneos executam o job `AutoBill` real; o stub demora 8 segundos para garantir sobreposição. O driver automático usa a trava sem espera; o portal preserva os 5 segundos existentes. Outra corrida responde com recusa em 1,5 segundo e também permite apenas um POST. O evento nativo `InvoiceAutoBillFailed` comprova a exceção que o job captura, e o log 9001 registra a tentativa consumida. Timeouts usam os 20 segundos reais do cliente HTTP.

As fixtures da 008 têm dois tokens e um único cartão padrão, com IDs fictícios. `use_credits_payment` e `use_unapplied_payment` estão explicitamente em `off`. Os jobs de cobrança são reais, com fila `sync`; apenas `EmailEntity` é interceptado durante a emissão recorrente para não depender de geração de PDF. Recibos estão desativados nos clientes de teste. `PaymentFailedMailer` executa de verdade, com `MessageSent` verificado no transporte local configurado para log; isso não comprova entrega de e-mail externo.

## Critérios de aceite

| Critério | Evidência exigida pela suíte |
|---|---|
| C1 — cron da recorrente | `SendRecurring` emite status 2/Enviada com auto-bill; antes do vencimento não há pedido. Ao colocar o vencimento no dia e disparar `AutoBillCron`, o stub recebe exatamente um pedido de 12345 centavos no `card_AutoDefault`, sem CVV. Payment COMPLETED, status 4/Paga, saldo zero. Segundo cron sem pedido. |
| C2 — botão Cobrar | POST real à API administrativa `invoices/bulk`, `action=auto_bill`, sem CVV. Um pedido, Payment COMPLETED, fatura paga e log 9001. A interface React não foi automatizada. |
| C3 — dois jobs | Dois processos PHP simultâneos executam `AutoBill`. Um POST e um Payment; o perdedor lança `cobrança da fatura já em andamento`, capturada pelo core. Log `blocked`, `attempt_consumed=true` e contador 2 antes de o vencedor zerá-lo. |
| C4 — tentativa incerta | Duas desconexões mantêm a mesma chave, deixam `uncertain`, saldo intacto e nenhum Payment. Próximo cron só consulta por GET; resposta vazia mantém bloqueio. Quando a consulta encontra a captura anterior pelo código/cliente/metadata do hash, cria o Payment sem novo POST. A recuperação de resultado `pending` também é coberta, inclusive o cron posterior. Tentativa `in_progress` deixada por worker interrompido também bloqueia. |
| C5 — recusa | Status `failed`, código 1016: motivo seguro de saldo/limite insuficiente, fatura Enviada e aberta, zero Payment, execução de `sendFailureMail`/`PaymentFailedMailer` e log 9001. Três recusas desligam o auto-bill pelo core. |
| C6 — análise | Tanto `processing` quanto `pending` geram Payment PENDING; o saldo fica zero e as tentativas zeram. Cron seguinte não cria pedido. |

Verificações adicionais: endereço ausente ou inválido omitido com aviso; endereço completo enviado; retentativa após desconexão e timeout com mesma chave; dois timeouts consecutivos sem Payment; configuração de recorrência ligada/desligada; ausência de origem bloqueada quando ligada; cobrança na emissão com `on_send_date`; captura parcial respeitando `paid_amount`; 401/403 com texto genérico e status apenas no log. A regressão do portal preserva CVV obrigatório, validações, taxas, captura parcial, salvamento do cartão após commit e proteção contra clique duplo.

## Decisões e limites

- `Payload::order(..., offSession: true)` só aceita `card_id` e nunca envia CVV, mesmo que algum chamador forneça esse campo. O padrão continua sendo o pagamento no portal, que exige CVV no cartão salvo e endereço válido.
- Endereço reutiliza a mesma validação da 007. Na cobrança automática, dado ausente/inválido é omitido com aviso seguro. Não exige CPF/telefone novamente para um cliente remoto já conhecido. O efeito na conta real fica na 011.
- `pagarme.recurrence_enabled` / `PAGARME_RECURRENCE_ENABLED` é `false` por padrão. Quando ligada, envia `recurrence_cycle=subsequent` e `payment_origin.charge_id` do `meta.origin_charge_id`, validado antes da API. Sem origem válida, bloqueia com mensagem segura. Não inventa uma origem; mudanças de valor/cartão e a exigência para a conta dependem da confirmação da Pagar.me e da 011.
- A tentativa fica `in_progress` antes do POST; falhas posteriores mudam para `uncertain` ainda sob a trava. O portal também bloqueia `in_progress`. A cobrança automática não espera uma trava ocupada, para não enviar outro pedido depois de uma recusa rápida do vencedor. Uma falha de transporte repete exatamente uma vez com o mesmo payload/hash; respostas HTTP não têm retentativa automática.
- O critério 4 foi interpretado como **nenhuma nova cobrança**, permitindo GET de consulta, conforme o texto da story. Consulta vazia, ambígua, paginada, inválida ou indisponível nunca autoriza novo POST. A consulta é limitada ao código da fatura e cliente, com conferência exata do hash em metadata. Tentativa de checkout com várias faturas ou outro gateway permanece bloqueada para a 009; não há varredura nem job geral de conciliação nesta entrega.
- Créditos desligados são uma pré-condição operacional: o driver também rejeita configurações ligadas, mas isso ocorre depois do ponto em que o core aplica créditos. Portanto, essa guarda não substitui manter ambas as opções em `off`; a trava por cliente está fora da story.
- `OrderPayment` concentra a validação da resposta e a transação local compartilhadas com a 007. O valor do Payment vem da charge, e a alocação de taxa preserva o comportamento aprovado para captura parcial. Falha após captura continua bloqueada pela tentativa persistida.
- Logs contêm somente operação/estado, mensagem local segura, IDs internos/hash, status HTTP e informação sobre a tentativa consumida. Não armazenam corpos remotos, credencial, PAN ou CVV.

## Comparação com o WHMCS

Referência lida, nunca executada: `~/Downloads/pagarme-review-20261128/modules/gateways/pagarme.php`, `pagarme_capture` (132, cartão salvo 425–480, resultados 554–635), `pagarme_isAutomatedBilling` (1936) e `pagarme_isAdminCapture` (1979).

| Comportamento | Paridade ou diferença |
|---|---|
| Cron e admin com cartão salvo | Igual: `customer_id` + `card_id`, sem CVV; captura automática, cobrança manual e motivo seguro na recusa. |
| Resposta paga | Igual: charge como referência; Allberto grava o valor efetivamente retornado, inclusive captura parcial. |
| Em análise | Ambos reconhecem `processing`/`pending`. Diferença: WHMCS mantém a fatura aberta; o Payment PENDING do Ninja baixa saldo e dispara os eventos nativos de pagamento, impedindo nova cobrança pelo cron. A reversão é da 009. |
| Concorrência e falha de rede | Allberto adiciona trava Redis, tentativa persistida e Idempotency-Key, ausentes no módulo consultado. Resultado incerto bloqueia; não é tratado como recusa definitiva. |
| Endereço | WHMCS monta/envia endereço; Allberto envia só quando completo e estruturalmente válido, sem inventar dados, e avisa quando o omite. |
| Botão | WHMCS responde à captura na tela; Ninja despacha job e apresenta o resultado pelo status/log. A suíte local usa fila sync, mas mantém o contrato e os jobs nativos. |
| Tentativas | Ninja consome a tentativa antes do driver, desliga o auto-bill após três falhas e zera o contador quando recebe Payment, inclusive PENDING. Alertas de esgotamento pertencem à 009. |
| Recorrência e parcelas | Allberto exige fatura Enviada e `auto_email_invoice`; cobra em 1x. Marcação adicional de recorrência fica atrás da configuração desligada. Parcelamento/juros/MDR do WHMCS estão fora do escopo. |

## Documentação pública consultada

O formato dos campos opcionais segue [Identificador de recorrência para assinaturas externas](https://docs.pagar.me/docs/api-v5-identificador-de-recorr%C3%AAncia-para-assinaturas-externas). A verificação pontual usa os filtros `code`, `customer_id` e `size` de [Listar pedidos](https://docs.pagar.me/reference/listar-pedidos). Consultar esses documentos não envolveu chamadas à API de pagamentos.

O desvio nativo para saldos entre R$ 0,01 e R$ 0,99 permanece fora do escopo (`AutoBillInvoice` converte o saldo para inteiro antes do driver); esse caso foi identificado por leitura, não coberto por cobrança nesta suíte.

Sem push, PR, release, deploy, imagem ou acesso a WHMCS/cPanel/EasyPanel/API real. Webhook, estorno, conciliação periódica e alertas ficam na 009; homologação real na 011. Aceite da revisão da 008 ainda depende do coordenador/Fable.
