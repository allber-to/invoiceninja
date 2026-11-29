<?php

namespace App\PaymentDrivers\Pagarme;

use App\Jobs\Mail\NinjaMailer;
use App\Jobs\Util\SystemLogger;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\Models\SystemLog;
use App\PaymentDrivers\PagarmePaymentDriver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class Alerts
{
    public static function send(PagarmePaymentDriver $driver, string $operation, ?Payment $payment, ?PaymentHash $hash, ?Invoice $invoice, ?string $reference, ?string $key = null): void
    {
        // A rolled-back reversal must not deliver mail or consume its deduplication key.
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => self::send($driver, $operation, $payment, $hash, $invoice, $reference, $key));
            return;
        }
        $company = $driver->company_gateway->company;
        $invoice ??= $hash?->fee_invoice;
        $scope = match ($operation) {
            'credentials_rejected' => now()->utc()->format('Y-m-d-H'),
            'recurring_auto_bill_disabled', 'auto_bill_exhausted' => $invoice?->id . ':' . PaymentHash::where('fee_invoice_id', $invoice?->id)
                ->where('data->pagarme_token_billing_started', true)->latest('id')->value('hash'),
            'auto_bill_small_balance' => $invoice?->id,
            'reconcile_inconclusive' => $hash?->hash . ':' . ($hash?->data->pagarme_refund->key ?? '')
                . ':' . ($hash?->data->pagarme_refund->created_at ?? '') . ':' . $reference,
            'refund_stalled', 'refund_incomplete', 'refund_remote_detected', 'deleted_payment_remote_active'
                => $hash?->hash . ':' . ($hash?->data->pagarme_refund->key ?? $reference) . ':' . ($hash?->data->pagarme_refund->created_at ?? ''),
            default => $reference ?? $hash?->hash ?? $payment?->transaction_reference ?? 'company',
        };
        $key ??= hash('sha256', "{$company->id}:{$operation}:{$scope}");
        Cache::store('redis')->lock("pagarme:alert:{$key}", 120)->block(5, function () use ($driver, $company, $operation, $payment, $hash, $invoice, $reference, $key) {
            $query = SystemLog::where('company_id', $company->id)->where('type_id', 9001)->where('log->pagarme_alert_key', $key);
            $log = $query->first();
            if (! $log) {
                SystemLogger::dispatchSync([
                    'operation' => $operation, 'payment_id' => $payment?->id, 'invoice_id' => $invoice?->id,
                    'payment_hash' => $hash?->hash, 'reference' => $reference, 'pagarme_alert_key' => $key, 'emailed_users' => [], 'mail_pending' => true,
                ], SystemLog::CATEGORY_GATEWAY_RESPONSE, SystemLog::EVENT_GATEWAY_FAILURE, 9001, $driver->client, $company);
                $log = $query->firstOrFail();
            }
        });
        InvoiceLock::afterRelease(function () use ($driver, $key) {
            try {
                self::deliver($driver, $key);
            } catch (\Throwable) {
                // The recorded mail_pending alert is retried without masking the payment result.
            }
        });
    }

    private static function deliver(PagarmePaymentDriver $driver, string $key): void
    {
        $company = $driver->company_gateway->company;
        Cache::store('redis')->lock("pagarme:alert:{$key}", 120)->block(5, function () use ($driver, $company, $key) {
            $log = SystemLog::where('company_id', $company->id)->where('type_id', 9001)->where('log->pagarme_alert_key', $key)->firstOrFail();
            $data = (array) $log->log;
            $operation = $data['operation'];
            $sent = $data['emailed_users'] ?? [];
            $message = match ($operation) {
                'recurring_auto_bill_disabled' => 'Fatura recorrente aberta com cobrança automática desligada.',
                'auto_bill_exhausted' => 'Fatura com cobrança automática ligada e três ou mais tentativas.',
                'pending_reversed' => 'Pagamento em análise revertido. A fatura foi reaberta e a cobrança automática desligada. Avise o cliente.',
                'paid_amount_currency_mismatch' => 'Pagamento remoto com valor ou moeda divergente. Confira antes de cobrar novamente.',
                'external_refund_or_chargeback' => 'Estorno ou chargeback remoto refletido no pagamento local.',
                'auto_bill_small_balance' => 'Saldo entre R$ 0,01 e R$ 0,99: a cobrança automática não processa esse valor.',
                'order_amount_exceeded' => 'Captura remota acima do valor pedido. Nenhum novo pagamento foi aplicado.',
                'credentials_rejected' => 'A Pagar.me respondeu 401/403. Confira a credencial da empresa.',
                'refund_incomplete' => 'Estorno confirmado com contabilização local incompleta. Confira as aplicações antes de qualquer ajuste.',
                'refund_stalled' => 'Intenção de estorno parada. A conciliação consulta o estado remoto antes de liberar.',
                'refund_remote_detected' => 'Intenção parada com estorno remoto detectado. Conferência manual necessária.',
                'pending_reversal_failed' => 'A reversão do pagamento em análise falhou novamente na conciliação. Os dados foram preservados.',
                'deleted_payment_remote_active' => 'Pagamento local excluído ou desvinculado com cobrança remota ainda ativa. Nova cobrança bloqueada.',
                default => 'A conciliação encontrou uma referência incompatível ou ambígua. Confira o pedido e a fatura antes de cobrar novamente.',
            };
            $text = "Pagar.me — {$operation}\n{$message}\nEmpresa: {$company->id}. Fatura: " . ($data['invoice_id'] ?? 'não identificada') . '. Referência: ' . ($data['reference'] ?? $data['payment_hash'] ?? 'empresa') . '. Consulte o log do sistema 9001.';
            $pending = false;
            foreach ($company->company_users()->whereNull('company_user.deleted_at')->where(fn ($q) => $q->where('is_admin', true)->orWhere('is_owner', true))->with('user')->get() as $member) {
                $user = $member->user;
                if (! $user || $user->trashed() || in_array($user->id, $sent, true)) {
                    continue;
                }
                try {
                    Mail::to($user->email)->send(new NinjaMailer((object) [
                        'subject' => "Pagar.me: {$operation}", 'markdown' => 'email.admin.generic', 'text_view' => 'email.template.text',
                        'data' => ['title' => 'Alerta Pagar.me', 'content' => e($text), 'text_body' => $text,
                            'url' => false, 'logo' => $company->present()->logo(), 'settings' => $company->settings],
                    ]));
                    $sent[] = $user->id;
                    $log->log = array_replace($data, ['emailed_users' => $sent]);
                    $log->save();
                } catch (\Throwable) {
                    // Keep the recipient pending for the next reconciliation, without remote exception text.
                    $pending = true;
                    $driver->logFailure('alert_mail_failed', 0);
                }
            }
            $log->log = array_replace($data, ['emailed_users' => $sent, 'mail_pending' => $pending]);
            $log->save();
        });
    }

    public static function retry(PagarmePaymentDriver $driver): void
    {
        foreach (SystemLog::where('company_id', $driver->company_gateway->company_id)->where('type_id', 9001)
            ->where('log->mail_pending', true)->lazyById(100) as $log) {
            $data = (array) $log->log;
            self::deliver($driver, $data['pagarme_alert_key']);
        }
    }
}
