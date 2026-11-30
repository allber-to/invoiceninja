# Story 008 — cobrança automática e botão “Cobrar”

Implementação na branch `luizstay/feat-pagarme`, sobre `3d663ec`, com regressão das stories 006 e 007. A regra central usa os fluxos nativos: recorrente → `SendRecurring` → fatura Enviada → `AutoBillCron`/`AutoBill` → `tokenBilling`; o botão chama `POST /api/v1/invoices/bulk` com `action=auto_bill`. A rodada 4 centraliza a trava em `app/Services/Invoice/InvoiceService.php` e restaura `app/Jobs/Cron/AutoBill.php` ao upstream. O core alterado desde `15ea35e` fica somente em `Gateway.php` (006) e `InvoiceService.php`; o runner monta ambos no overlay.

## Reprodução e evidência

```sh
PLAYWRIGHT_MODULE=/Users/luizgustavoavila/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright/index.mjs python3 tests/Pagarme/run.py
```

**Resultado final da rodada 4 de correção em 28/11/2026: exit 0, 109 linhas PASS**, incluindo regressão 006/007 e 61 grupos da 008. [Saída consolidada](evidence-008.txt). Sintaxe de 24 arquivos PHP validada, testes puros em PHP 8.3.36, fluxos reais na imagem com PHP 8.5.12, auditorias de banco/logs/sessões/respostas aprovadas, 14 tokenizações interceptadas e zero chamadas à API externa de pagamentos. Todos os containers, redes e volumes do projeto descartável foram removidos. `git diff --check` e `node --check` dos três scripts JavaScript também passaram.

A primeira execução da rodada 4 parou na fixture nova ao tratar `Payment.created_at` (cast inteiro) como Carbon. A fixture passou a ler a data bruta persistida com microssegundos; a execução integral seguinte terminou com exit 0 e os 109 PASS acima.

A suíte usa a imagem oficial fixada pelo runner, MySQL, Redis, nginx, stub HTTP Node e Chrome. Não executa a suíte upstream. `automatic.mjs` chama processos PHP no container, verifica o estado no banco e as chamadas recebidas pelo stub. Dois processos Docker simultâneos executam o job `AutoBill` real; o stub demora 8 segundos para garantir sobreposição. O serviço `InvoiceService::autoBill()` adquire a trava sem espera antes do cálculo; o driver reutiliza seu dono e o portal preserva os 5 segundos existentes. Outra corrida responde com recusa em 1,5 segundo e também permite apenas um POST. A saída por contenção registra `Log::info`, sem depender de expanded_logging, sem criar PaymentHash ou consumir tentativa. Falhas reais do driver continuam comprovadas pelo evento nativo `InvoiceAutoBillFailed` e pelo log 9001. Timeouts usam os 20 segundos reais do cliente HTTP.

As fixtures da 008 têm dois tokens e um único cartão padrão, com IDs fictícios. `use_credits_payment` e `use_unapplied_payment` estão explicitamente em `off`. Os jobs de cobrança são reais, com fila `sync`; apenas `EmailEntity` é interceptado durante a emissão recorrente para não depender de geração de PDF. Recibos estão desativados nos clientes de teste. `PaymentFailedMailer` executa de verdade, com `MessageSent` verificado no transporte local configurado para log; isso não comprova entrega de e-mail externo.

## Rodada de correção dos pareceres Astra/Opus

Correções sobre `51d0100`, limitadas aos drivers Pagar.me, testes e este relatório. Nenhuma alteração no core, dependência ou migração. Os identificadores R1–R7 abaixo seguem a ordem do pedido de correção; as linhas `PASS 008 R…` estão na evidência consolidada.

| Correção | Implementação e regressão |
|---|---|
| R1 — transporte seguido de HTTP não 2xx | `TokenPayment` mantém `uncertain` após a repetição com a mesma chave. Desconexão seguida de 302/400/401/403/404/412/422/429/500/503: nenhum Payment nem aviso; próximo cron faz somente GET e recupera a captura. Charge `failed` em resposta 2xx após desconexão continua sendo recusa definitiva e envia aviso. |
| R2 — intenção parcial desatualizada | `OrderPayment` invalida os hashes ainda não pagos das faturas afetadas dentro da transação e das travas já adquiridas; `TokenPayment` e `PortalPayment` reconferem a marca sob a trava. Dois hashes de R$ 30 em fatura de R$ 100, executados em ambas as ordens: uma cobrança e saldo R$ 70. Uma intenção criada depois pode cobrar o saldo. Regressão equivalente também no portal. Não depende da precisão dos timestamps nem da ordem dos IDs dos hashes. |
| R3 — parcial PENDING | Antes de novo POST, `TokenPayment` consulta os Payments PENDING vinculados à fatura, inclusive quando a tentativa já está `recorded`. `processing` e `pending` de R$ 30 deixam R$ 70 de saldo; com vencimento atingido, o cron bloqueia sem chamada remota. |
| R4 — 401/403 | Texto de serviço temporariamente indisponível, status HTTP no log e nenhum `PaymentFailedMailer` ou e-mail entregue pelo transporte local; repetição do mesmo hash também não avisa o cliente. Portal exibe a mesma mensagem segura. A recusa real continua enviando aviso. |
| R5 — captura acima do pedido | Validação compartilhada em centavos contra `amount_with_fee`, antes de aplicar taxa ou criar Payment. Um centavo excedente mantém `uncertain`, registra `order_amount_exceeded` e preserva saldo; GET posterior também não aplica o valor. No portal, pedido de R$ 125,45 com taxa aceita exatamente R$ 125,45 e rejeita R$ 125,46. Captura inferior preservada pela regressão 007/008. |
| R6 — mensagem de saldo | Fatura paga, saldo reduzido e hash invalidado retornam `fatura já paga ou saldo alterado`, sem chamada remota. Trava ocupada e pagamento pendente mantêm a mensagem de cobrança em andamento. |
| R7 — tentativa consumida | A marca só é enviada na saída de falha da primeira execução do hash quando o contador nativo já indicava tentativa consumida na entrada do driver. A rodada 2 acrescenta a identificação atômica dessa primeira execução. Sucesso, recuperação, repetição de transporte, aviso de endereço e replay ficam com `false`. Recusa e perda da trava na primeira execução com tentativa consumida continuam com `true`. |

Para tornar R2 determinístico, a fixture pausa dois jobs nativos logo após persistirem seus PaymentHashes, antes da chamada ao driver, e depois retoma as duas entradas do driver sequencialmente. Assim, ambos já possuem o valor parcial antigo e a segunda entrada encontra a trava liberada. As corridas anteriores com dois processos simultâneos continuam sendo executadas.

## Rodada 2 — pareceres sobre `f20e7be`

Correções de produção somente em `TokenPayment.php`, acompanhadas de regressões em `automatic.php`/`automatic.mjs`. Sem alteração no core, contratos dos chamadores, configuração, dependências ou fluxos 006/007. As novas evidências usam o prefixo `PASS 008 rodada 2`.

| Correção | Implementação e evidência |
|---|---|
| Hash persistido tarde | Sob a trava e após atualizar a fatura, exige igualdade em centavos entre o valor líquido do hash e `partial > 0 ? partial : balance`, mantendo as guardas anteriores. A fixture usa `Fiber` e o evento `PaymentHash::creating` para suspender o job B **antes do INSERT**: R$ 30 calculados, hash ainda inexistente no banco. O job A paga R$ 30 de R$ 100 e termina a invalidação. B retoma e persiste um hash sem a marca de invalidação; recebe `fatura já paga ou saldo alterado`, sem outra chamada ao stub. Há um Payment de R$ 30 e saldo R$ 70. Um novo job cobra legitimamente R$ 70. C1/C2 preservam a recorrente e a integral. |
| PENDING excluído | A consulta exige `payments.is_deleted = false` e `paymentables.deleted_at IS NULL`. Três cenários partem de PENDING parcial, comprovam bloqueio sem chamada ao stub e depois uma única cobrança pelo próximo cron: exclusão por `PaymentRepository::delete`, o mesmo repositório chamado pelo admin; somente `is_deleted=true`; somente exclusão do vínculo. A imagem fixada usa `DeletePaymentV2`, que cancela e remove o vínculo na exclusão administrativa; os dois cenários isolados mantêm PENDING e verificam cada filtro independentemente desse comportamento nativo. |
| Replay de `attempt_consumed` | Um UPDATE condicional identifica a primeira entrada pelo marcador `pagarme_token_billing_started`, inclusive para quem perde a trava. Hash já pago ou com tentativa persistida também não é identificado como novo. `true` só sai no log de falha dessa primeira execução com contador nativo positivo. A falha fica associada ao hash de entrada, mesmo quando consulta uma tentativa antiga. Um hash recusado é reexecutado duas vezes com contador ainda 1: logs `[true, false, false]`, sem chamadas adicionais ao stub. A suíte também exige no máximo um consumo por hash nas corridas e na consulta sem resultado. |

A regressão do hash tardio foi executada antes da correção: falhou porque retornou `failures=[]` em vez da mensagem de saldo alterado, reproduzindo a janela apontada pelos CTOs. Os recursos dessa execução também foram removidos pelo runner.

A exclusão inicialmente tentada por `POST /api/v1/payments/bulk` retornou HTTP 500 na imagem fixada: `ArgumentCountError` em `Carbon/Traits/Creator.php:587`, chamado por `PaymentApplicationDateResolver.php:37` durante `DeletePaymentV2::captureTaxEventSnapshots`. O mesmo serviço nativo funcionou em CLI. A regressão definitiva executa o repositório administrativo em CLI, sem simular sua exclusão nem alterar o core; não comprova a rota HTTP de exclusão. Essa falha do caminho contábil na imagem fica registrada fora do escopo da 008.

## Rodada 3 — pareceres sobre `1082fe6` e decisão do coordenador

Registro histórico: a rodada 4 abaixo substitui a trava no job pela trava no serviço e amplia a guarda temporal do portal para 120 segundos.

A igualdade monetária do driver permanece como validação de valor, mas não identifica uma intenção antiga. A serialização começa agora no job `AutoBill`, antes de qualquer cálculo ou consumo de tentativa, na mesma chave Redis `pagarme:invoice:{company_id}:{invoice_id}` usada pelo portal e pelo driver. A fatura é atualizada dentro da trava. Se ocupada, o job termina imediatamente com log, sem executar `autoBill()` nem enviar aviso de falha.

`InvoiceLock` mantém o dono somente durante o callback externo e verifica seu token no Redis antes da reentrância. A chamada interna do driver não readquire nem libera a trava. O contexto é separado por Fiber para que duas execuções intercaladas no mesmo processo não compartilhem a autorização. Perda do lease bloqueia a reentrância; liberação e limpeza do dono ocorrem também em exceções. A duração de 120 segundos e a espera de 5 segundos do portal permanecem iguais.

| Correção | Evidência exigida pela suíte |
|---|---|
| 50/100 concorrente | Dois processos reais de `AutoBill` disputam a fatura de R$ 100 com parcial R$ 50: um POST de 5000 centavos, um hash, um Payment de R$ 50 e saldo R$ 50. O perdedor registra log. |
| Suspensão antes do INSERT, 30/100 e 50/100 | O evento `PaymentHash::creating` suspende um job por Fiber após o cálculo e antes do INSERT. Ele continua dono da trava; o concorrente não cria hash nem altera o contador já igual a 1. A retomada produz uma única cobrança. Depois de concluída, uma nova execução pode calcular e cobrar legitimamente R$ 70 ou R$ 50. A antiga regressão de dois hashes persistidos e retomados nas duas ordens também permanece. |
| Tentativas do perdedor | Trava adquirida externamente com `auto_bill_tries=0`; job com `send_email_on_failure=true` sai com contador 0, sem hash, Payment, evento de falha, aviso ou chamada ao stub. Log conferido pelo evento `MessageLogged`. Recusa concorrente consome somente uma tentativa. |
| Reentrância e exclusão do portal | Teste do token de dono, retenção da trava após retorno interno, isolamento entre Fibers, lease perdido e limpeza após exceção. Corridas HTTP portal × job nas duas ordens deixam um único Payment de R$ 50; quando o portal vence, o job não consome tentativa. |
| Portal com intenção antiga | Sob a trava, consulta pagamento não excluído criado depois do hash, além da invalidação já existente. Checkout aberto antes da cobrança automática parcial é rejeitado sem API. Fixture adicional remove somente a marca de invalidação e fixa a data anterior ao pagamento para isolar a nova guarda (estado equivalente ao hash inserido após a invalidação). A comparação de data é estrita, inclusive quando o Payment tem microssegundos no mesmo segundo do hash. Uma regressão fixa essas datas e comprova bloqueio sem API; uma intenção com data posterior pode cobrar R$ 70. PENDING/incerteza tem prioridade na mensagem. |
| Portal com PENDING ou tentativa incerta | Novo checkout do saldo após parcial automática `processing`/`pending`, inclusive tentativa `recorded`, é bloqueado sem API. Parcial PENDING paga pelo portal também bloqueia o automático. Tentativa incerta automática ou do portal bloqueia qualquer novo checkout sem chamada remota. Consultas de tentativas abrangem `fee_invoice_id` e `invoice_ids`, com escopo de empresa. |
| Exclusões preservadas | Portal ignora pagamento com `is_deleted=true` e vínculo com `deleted_at` preenchido, tanto na guarda de data quanto na de PENDING. As regressões anteriores da exclusão administrativa via CLI e dos dois filtros no automático permanecem. |
| Overlay/build | `AutoBill.php` está montado pelo runner assim como `Gateway.php`, e participa de `php -l`. Todos os fluxos de job usam esse arquivo local na imagem fixada. |

Limite temporal: `PaymentHash` grava segundos, mas `Payment` grava microssegundos. Por segurança, um checkout realmente novo no mesmo segundo de um pagamento pode ser recusado; reabrir a fatura após esse segundo cria uma intenção com data posterior. Eliminar essa ambiguidade exigiria preservar a precisão do hash, fora do único arquivo adicional de core autorizado.

Na rodada 3, a serialização antecipada cobria cron, botão `invoices/bulk action=auto_bill` e emissão `SendRecurring`, que despacham `AutoBill`. Naquele estado, chamadores diretos de `service()->autoBill()` em `TriggeredActions` e `PaymentSchedule` permanecem fora desta alteração restrita a um arquivo de core; não recebem a trava antes do cálculo. Não usar esses caminhos como equivalentes à garantia desta rodada sem revisão adicional. Nenhuma mudança nas stories 009/010, migrações ou dependências.

Diff histórico de `AutoBill.php` em relação ao commit `1082fe6` (revertido na rodada 4):

```diff
diff --git a/app/Jobs/Cron/AutoBill.php b/app/Jobs/Cron/AutoBill.php
index 1c495cd0b..22ddaa9d2 100644
--- a/app/Jobs/Cron/AutoBill.php
+++ b/app/Jobs/Cron/AutoBill.php
@@ -18,0 +19 @@ use App\Models\Webhook;
+use App\PaymentDrivers\Pagarme\InvoiceLock;
@@ -20,0 +22 @@ use Illuminate\Bus\Queueable;
+use Illuminate\Contracts\Cache\LockTimeoutException;
@@ -25,0 +28 @@ use Illuminate\Support\Facades\App;
+use Illuminate\Support\Facades\Log;
@@ -66 +69,2 @@ class AutoBill implements ShouldQueue
-                $invoice->service()->autoBill();
+                // Lock before calculating the amount; tokenBilling reuses this owner without releasing it.
+                InvoiceLock::run($invoice->company_id, $invoice->id, fn () => $invoice->refresh()->service()->autoBill(), waitSeconds: 0);
@@ -67,0 +72,2 @@ class AutoBill implements ShouldQueue
+        } catch (LockTimeoutException $e) {
+            Log::info("Auto bill skipped: invoice lock busy for company {$invoice->company_id}, invoice {$this->invoice_id}; no attempt consumed.");
```

## Rodada 4 — pareceres sobre `bda5573`

A opção mínima reutiliza `InvoiceLock` e a consulta de pagamentos existente, sem novo campo, abstração, migração ou dependência. O escopo alcança o serviço comum, o driver do portal, o overlay, as fixtures e suas evidências. Os três chamadores mantêm seus contratos e arquivos originais; `autoBill()` continua retornando o próprio serviço, inclusive quando a trava está ocupada. Erros reais continuam seguindo o tratamento nativo.

| Correção | Implementação e evidência |
|---|---|
| 1 — trava no ponto comum | `InvoiceService::autoBill()` adquire a trava por empresa/fatura sem espera, recarrega a fatura e executa `AutoBillInvoice` dentro dela. A reentrância por dono do driver permanece igual. Contenção registra log e retorna sem exceção, hash, aviso ou incremento de `auto_bill_tries`. O teste de trava ocupada chama tanto o job quanto o serviço diretamente, sem `catch`, e exige retorno fluente e contador zero. |
| 1 — três caminhos, 30/100 e 50/100 | Seis grupos novos executam `AutoBill`, `PUT /api/v1/invoices/{id}?auto_bill=true` → `TriggeredActions` e `SchedulerService::runTask()` → `PaymentSchedule`, cada qual concorrendo com o portal nas duas ordens. O stub mantém o POST vencedor aberto: um pedido, um Payment, saldo R$ 70/R$ 50; o perdedor automático tem contador zero, nenhum hash novo e log conferido antes de o vencedor concluir. O parcelamento é persistido com `auto_bill=true` e duas parcelas. As corridas anteriores com dois processos e a suspensão antes do INSERT continuam executadas. |
| 1 — core e overlay | `AutoBill.php` restaurado byte a byte ao conteúdo de `15ea35e`; nenhum diff em `app/Jobs`. `InvoiceService.php` substitui o job no overlay e no lint. `TriggeredActions.php` e `PaymentSchedule.php` permanecem intactos. |
| 2 — intenção tardia real | A fixture executa o `InstantPayment` nativo em Fiber, suspende em `PaymentHash::creating` com valor já calculado, hash inexistente e `created_at=null`; o job paga a parcial e termina. O relógio real cruza o segundo e só então o checkout retoma e faz INSERT. Assertivas exigem hash posterior ao pagamento, dentro de 120 s e sem invalidação. O processamento HTTP desse hash é recusado com “Esta fatura acabou de receber um pagamento. Aguarde alguns minutos e abra a fatura novamente.”, sem chamada ao stub, tanto em 30/100 quanto em 50/100. Nenhuma data é retrocedida nessa intercalação. |
| 2 — janela e regressões | Sob a mesma trava, a guarda considera qualquer pagamento não excluído com vínculo ativo a partir de `hash.created_at - 120 s`, incluindo os posteriores ao hash. PENDING/incerto mantém prioridade; invalidação, saldo e replay permanecem. O limite inclusivo de exatamente 120 s bloqueia; uma intenção posterior à janela pode cobrar R$ 70. Testes de datas antigas, microssegundos e exclusões continuam presentes. |

O limite da heurística marcado com `ponytail:` no driver está detalhado em **Decisões e limites**. As fixtures temporais de limite usam datas controladas; a regressão da intenção tardia acima usa a intercalação e o relógio reais.

Diff exato do core, gerado por `git diff 15ea35e -- app/Models app/Services/Invoice/InvoiceService.php app/Jobs`:

```diff
diff --git a/app/Models/Gateway.php b/app/Models/Gateway.php
index 6ac5b3860..1960d07a8 100644
--- a/app/Models/Gateway.php
+++ b/app/Models/Gateway.php
@@ -284,6 +284,10 @@ class Gateway extends StaticModel
                     GatewayType::CREDIT_CARD => ['refund' => true, 'token_billing' => true, 'webhooks' => ['all']],
                     GatewayType::BANK_TRANSFER => ['refund' => true, 'token_billing' => true, 'webhooks' => ['all']],
                 ]; //Helcim
+            case 9001:
+                return [
+                    GatewayType::CREDIT_CARD => ['refund' => true, 'token_billing' => true, 'webhooks' => ['order.paid', 'order.payment_failed', 'order.canceled', 'charge.paid', 'charge.payment_failed', 'charge.pending', 'charge.refunded', 'charge.chargedback', 'chargeback.received']],
+                ]; //Pagar.me
             default:
                 return [];
         }
diff --git a/app/Services/Invoice/InvoiceService.php b/app/Services/Invoice/InvoiceService.php
index d9cf69dea..ba5e2ab3b 100644
--- a/app/Services/Invoice/InvoiceService.php
+++ b/app/Services/Invoice/InvoiceService.php
@@ -21,7 +21,10 @@ use App\Models\Payment;
 use App\Models\PaymentHash;
 use App\Models\Subscription;
 use App\Models\CompanyGateway;
+use App\PaymentDrivers\Pagarme\InvoiceLock;
+use Illuminate\Contracts\Cache\LockTimeoutException;
 use Illuminate\Support\Carbon;
+use Illuminate\Support\Facades\Log;
 use App\Utils\Traits\MakesHash;
 use App\Jobs\Entity\CreateRawPdf;
 use App\Services\Invoice\LocationData;
@@ -268,7 +271,15 @@ class InvoiceService

     public function autoBill()
     {
-        (new AutoBillInvoice($this->invoice, $this->invoice->company->db))->run();
+        try {
+            // Lock before calculation for every caller; the driver reuses this owner without releasing it.
+            InvoiceLock::run($this->invoice->company_id, $this->invoice->id, function () {
+                $this->invoice->refresh();
+                (new AutoBillInvoice($this->invoice, $this->invoice->company->db))->run();
+            }, waitSeconds: 0);
+        } catch (LockTimeoutException $e) {
+            Log::info("Auto bill skipped: invoice lock busy for company {$this->invoice->company_id}, invoice {$this->invoice->id}; no attempt consumed.");
+        }

         return $this;
     }
```

## Critérios de aceite

| Critério | Evidência exigida pela suíte |
|---|---|
| C1 — cron da recorrente | `SendRecurring` emite status 2/Enviada com auto-bill; antes do vencimento não há pedido. Ao colocar o vencimento no dia e disparar `AutoBillCron`, o stub recebe exatamente um pedido de 12345 centavos no `card_AutoDefault`, sem CVV. Payment COMPLETED, status 4/Paga, saldo zero. Segundo cron sem pedido. |
| C2 — botão Cobrar | POST real à API administrativa `invoices/bulk`, `action=auto_bill`, sem CVV. Um pedido, Payment COMPLETED, fatura paga e log 9001. A interface React não foi automatizada. |
| C3 — dois jobs | Dois processos PHP simultâneos executam `AutoBill`. Um POST, um Payment e um hash; o perdedor registra log e sai antes de `AutoBillInvoice`, sem consumir tentativa. Cobertura integral, parcial 50/100, recusa e suspensão antes do INSERT em 30/100 e 50/100. |
| C4 — tentativa incerta | Duas desconexões mantêm a mesma chave, deixam `uncertain`, saldo intacto e nenhum Payment. Próximo cron só consulta por GET; resposta vazia mantém bloqueio. Quando a consulta encontra a captura anterior pelo código/cliente/metadata do hash, cria o Payment sem novo POST. A recuperação de resultado `pending` também é coberta, inclusive o cron posterior. Tentativa `in_progress` deixada por worker interrompido também bloqueia. |
| C5 — recusa | Status `failed`, código 1016: motivo seguro de saldo/limite insuficiente, fatura Enviada e aberta, zero Payment, execução de `sendFailureMail`/`PaymentFailedMailer` e log 9001. Três recusas desligam o auto-bill pelo core. |
| C6 — análise | Tanto `processing` quanto `pending` geram Payment PENDING; as tentativas zeram. Cron seguinte não cria pedido, inclusive para uma parcial que deixa saldo remanescente e já atingiu o vencimento. |

Verificações adicionais: endereço ausente ou inválido omitido com aviso; endereço completo enviado; retentativa após desconexão e timeout com mesma chave; dois timeouts consecutivos sem Payment; configuração de recorrência ligada/desligada; ausência de origem bloqueada quando ligada; cobrança na emissão com `on_send_date`; captura parcial respeitando `paid_amount`; 401/403 com texto genérico e status apenas no log. A regressão do portal preserva CVV obrigatório, validações, taxas, captura parcial, salvamento do cartão após commit e proteção contra clique duplo.

## Decisões e limites

- A janela fixa de 120 s do portal é uma heurística: `InstantPayment` monta a intenção a partir do valor que o cliente vê na página, sem registrar o estado da fatura no cálculo. Pode recusar um checkout legítimo aberto logo após outra parcial; o cliente deve aguardar alguns minutos e reabrir a fatura. Não identifica uma intenção cujo hash só seja salvo mais de 120 s após o pagamento concorrente. Fora da janela, o pior caso é o cliente, com CVV, pagar antecipadamente parte do saldo que já deve, nunca acima do saldo, pois a trava e a conferência de saldo garantem esse limite. O caminho de melhoria é gravar o estado da fatura no `PaymentHash` no core.
- A trava depende de Redis: Redis fora do ar causa falha de auto-bill que consome tentativa.
- O perdedor da trava no botão **Cobrar**, em `TriggeredActions` e em `PaymentSchedule` sai sem aviso a quem acionou. Só o cron recupera a cobrança se `auto_bill_enabled` estiver habilitado.
- A exclusão de pagamento via HTTP falha com 500 no core da imagem usada pela suíte. O desbloqueio manual fica disponível somente por CLI até a 009.
- `Payload::order(..., offSession: true)` só aceita `card_id` e nunca envia CVV, mesmo que algum chamador forneça esse campo. O padrão continua sendo o pagamento no portal, que exige CVV no cartão salvo e endereço válido.
- Endereço reutiliza a mesma validação da 007. Na cobrança automática, dado ausente/inválido é omitido com aviso seguro. Não exige CPF/telefone novamente para um cliente remoto já conhecido. O efeito na conta real fica na 011.
- `pagarme.recurrence_enabled` / `PAGARME_RECURRENCE_ENABLED` é `false` por padrão. Quando ligada, envia `recurrence_cycle=subsequent` e `payment_origin.charge_id` do `meta.origin_charge_id`, validado antes da API. Sem origem válida, bloqueia com mensagem segura. Não inventa uma origem; mudanças de valor/cartão e a exigência para a conta dependem da confirmação da Pagar.me e da 011.
- A tentativa fica `in_progress` antes do POST; falhas posteriores mudam para `uncertain` ainda sob a trava. O portal também bloqueia `in_progress`. A cobrança automática não espera uma trava ocupada, para não enviar outro pedido depois de uma recusa rápida do vencedor. Uma falha de transporte repete exatamente uma vez com o mesmo payload/hash; respostas HTTP não têm retentativa automática.
- Depois da repetição por transporte, qualquer HTTP fora de 2xx mantém a tentativa incerta. Só uma charge `failed` validada no corpo da resposta confirma recusa nessa situação. HTTP 401/403 não dispara aviso ao cliente, inclusive sem falha prévia de transporte.
- O critério 4 foi interpretado como **nenhuma nova cobrança**, permitindo GET de consulta, conforme o texto da story. Consulta vazia, ambígua, paginada, inválida ou indisponível nunca autoriza novo POST. A consulta é limitada ao código da fatura e cliente, com conferência exata do hash em metadata. Tentativa de checkout com várias faturas ou outro gateway permanece bloqueada para a 009; não há varredura nem job geral de conciliação nesta entrega.
- Créditos desligados são uma pré-condição operacional: o driver também rejeita configurações ligadas, mas isso ocorre depois do ponto em que o core aplica créditos. Portanto, essa guarda não substitui manter ambas as opções em `off`; a trava por cliente está fora da story.
- `OrderPayment` concentra a validação da resposta e a transação local compartilhadas com a 007. O valor do Payment vem da charge, limitado ao total solicitado com taxa; a alocação de taxa preserva o comportamento aprovado para captura parcial. A gravação invalida intenções anteriores ainda não pagas. Falha após captura continua bloqueada pela tentativa persistida.
- Logs contêm somente operação/estado, mensagem local segura, IDs internos/hash, status HTTP e informação sobre a tentativa consumida. Não armazenam corpos remotos, credencial, PAN ou CVV.

## Comparação com o WHMCS

Referência lida, nunca executada: `~/Downloads/pagarme-review-20261128/modules/gateways/pagarme.php`, `pagarme_capture` (132, cartão salvo 425–480, resultados 554–635), `pagarme_isAutomatedBilling` (1936) e `pagarme_isAdminCapture` (1979).

| Comportamento | Paridade ou diferença |
|---|---|
| Cron e admin com cartão salvo | Igual: `customer_id` + `card_id`, sem CVV; captura automática, cobrança manual e motivo seguro na recusa. |
| Resposta paga | Igual: charge como referência; Allberto grava o valor efetivamente retornado, inclusive captura parcial. |
| Em análise | Ambos reconhecem `processing`/`pending`. Diferença: WHMCS mantém a fatura aberta; o Payment PENDING do Ninja baixa saldo e dispara os eventos nativos de pagamento. A guarda explícita impede nova cobrança pelo cron mesmo com saldo remanescente. A reversão é da 009. |
| Concorrência e falha de rede | Allberto adiciona trava Redis, tentativa persistida e Idempotency-Key, ausentes no módulo consultado. Resultado incerto bloqueia; não é tratado como recusa definitiva. |
| Endereço | WHMCS monta/envia endereço; Allberto envia só quando completo e estruturalmente válido, sem inventar dados, e avisa quando o omite. |
| Botão | WHMCS responde à captura na tela; Ninja despacha job e apresenta o resultado pelo status/log. A suíte local usa fila sync, mas mantém o contrato e os jobs nativos. |
| Tentativas | Ninja consome a tentativa antes do driver, desliga o auto-bill após três falhas e zera o contador quando recebe Payment, inclusive PENDING. Alertas de esgotamento pertencem à 009. |
| Recorrência e parcelas | Allberto exige fatura Enviada e `auto_email_invoice`; cobra em 1x. Marcação adicional de recorrência fica atrás da configuração desligada. Parcelamento/juros/MDR do WHMCS estão fora do escopo. |

## Documentação pública consultada

O formato dos campos opcionais segue [Identificador de recorrência para assinaturas externas](https://docs.pagar.me/docs/api-v5-identificador-de-recorr%C3%AAncia-para-assinaturas-externas). A verificação pontual usa os filtros `code`, `customer_id` e `size` de [Listar pedidos](https://docs.pagar.me/reference/listar-pedidos). Consultar esses documentos não envolveu chamadas à API de pagamentos.

O desvio nativo para saldos entre R$ 0,01 e R$ 0,99 permanece fora do escopo (`AutoBillInvoice` converte o saldo para inteiro antes do driver); esse caso foi identificado por leitura, não coberto por cobrança nesta suíte.

Sem push, PR, release, deploy, imagem ou acesso a WHMCS/cPanel/EasyPanel/API real. Webhook, estorno, conciliação periódica e alertas ficam na 009; homologação real na 011. Aceite da revisão da 008 ainda depende do coordenador/Fable.
