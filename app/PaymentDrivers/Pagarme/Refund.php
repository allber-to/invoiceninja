<?php

namespace App\PaymentDrivers\Pagarme;

use App\Models\Payment;
use App\Models\PaymentHash;
use App\PaymentDrivers\PagarmePaymentDriver;
use Illuminate\Validation\ValidationException;

class Refund
{
    public function __construct(private PagarmePaymentDriver $driver) {}

    public static function clearCompletedIntent(PaymentHash $hash, Payment $payment, int $remote): bool
    {
        $target = $hash->data->pagarme_refund->target ?? null;
        if (! is_int($target) || $target <= 0 || $remote < $target || (int) round($payment->refunded * 100) < $remote) {
            return false;
        }
        $hash->withData('pagarme_refund', null);
        return true;
    }

    public static function total(array $charge, Payment $payment): int
    {
        $paid = $charge['paid_amount'] ?? $charge['amount'] ?? null;
        $total = ($charge['status'] ?? null) === 'chargedback' ? $paid : ($charge['canceled_amount'] ?? 0);
        if (($charge['id'] ?? null) !== $payment->transaction_reference
            || ! in_array($charge['status'] ?? null, ['paid', 'canceled', 'chargedback'], true)
            || ($charge['currency'] ?? null) !== 'BRL' || $payment->currency?->code !== 'BRL'
            || ($charge['payment_method'] ?? null) !== 'credit_card'
            || ! is_int($paid) || $paid !== (int) round($payment->amount * 100)
            || ! is_int($total) || $total < 0 || $total > $paid) {
            throw new ApiException();
        }

        return $total;
    }

    public function run(Payment $payment, mixed $amount): array
    {
        try {
            $cents = is_numeric($amount) ? (int) round((float) $amount * 100) : 0;
            if ($cents < 1 || $cents > 2147483647 || abs((float) $amount * 100 - $cents) > 0.00001
                || $payment->company_gateway_id !== $this->driver->company_gateway->id
                || $payment->company_id !== $this->driver->company_gateway->company_id
                || $payment->client_id !== $this->driver->client->id || $payment->credits()->exists()) {
                throw new ApiException();
            }
            $invoices = $payment->invoices()->get();
            if ($invoices->contains(fn ($invoice) => $invoice->company_id !== $payment->company_id || $invoice->client_id !== $payment->client_id)) {
                throw new ApiException();
            }

            return InvoiceLock::runMany($payment->company_id, $invoices->modelKeys(), function () use ($payment, $cents) {
                $fresh = $payment->fresh();
                if (! $fresh || $fresh->is_deleted || ! in_array($fresh->status_id, [Payment::STATUS_COMPLETED, Payment::STATUS_PARTIALLY_REFUNDED], true)
                    || (int) round($fresh->refunded * 100) !== (int) round($payment->refunded * 100)) {
                    throw new ApiException();
                }
                $hash = PaymentHash::where('payment_id', $payment->id)->firstOrFail();
                $before = (int) round($fresh->refunded * 100);
                $target = $before + $cents;
                $intent = (array) ($hash->data->pagarme_refund ?? []);
                if ($target > (int) round($fresh->amount * 100)
                    || (($intent['target'] ?? 0) > $before && (($intent['confirmed'] ?? false)
                        || $intent['target'] !== $target || $intent['before'] !== $before))) {
                    throw new ApiException();
                }
                $api = $this->driver->api();
                $charge = $api->getCharge($payment->transaction_reference);
                $remote = self::total($charge, $fresh);
                if ($remote !== $before && ! ($remote === $target && ($intent['target'] ?? null) === $target)) {
                    throw new ApiException();
                }
                $key = hash('sha256', "pagarme:refund:{$payment->company_gateway_id}:{$payment->transaction_reference}:{$before}:{$target}");
                $createdAt = ($intent['key'] ?? null) === $key ? ($intent['created_at'] ?? now()->toIso8601String()) : now()->toIso8601String();
                $intent = ['before' => $before, 'target' => $target, 'key' => $key, 'confirmed' => false, 'created_at' => $createdAt];
                $hash->withData('pagarme_refund', $intent);
                if ($remote === $before) {
                    try {
                        $charge = $api->refundCharge($payment->transaction_reference, $cents, $key);
                    } catch (ApiException $exception) {
                        if (! $exception->transportFailure) {
                            if (in_array($exception->getCode(), [400, 401, 403, 404, 412, 422], true)) {
                                $hash->withData('pagarme_refund', null);
                            }
                            throw $exception;
                        }
                        $charge = $api->getCharge($payment->transaction_reference);
                    }
                }
                if (self::total($charge, $fresh) !== $target) {
                    throw new ApiException();
                }
                // Native RefundPayment persists after returning; block competing applications until then.
                $hash->withData('pagarme_refund', array_replace($intent, ['confirmed' => true]));
                app()->terminating(ApplicationDateResolver::install());

                return ['success' => true, 'amount' => $cents / 100, 'transaction_reference' => $payment->transaction_reference];
            }, waitSeconds: 5, throughRequest: true);
        } catch (\Throwable $exception) {
            $this->driver->logFailure('refund', (int) $exception->getCode());
            throw ValidationException::withMessages(['invoices' => 'Não foi possível confirmar o estorno na Pagar.me. Aguarde a confirmação antes de tentar novamente.']);
        }
    }
}
