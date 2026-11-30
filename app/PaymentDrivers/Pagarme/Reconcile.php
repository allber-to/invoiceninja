<?php

namespace App\PaymentDrivers\Pagarme;

use App\Exceptions\PaymentFailed;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\PaymentDrivers\PagarmePaymentDriver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Reconcile
{
    public function __construct(private PagarmePaymentDriver $driver) {}

    public static function detached(PaymentHash $hash): bool
    {
        $payment = $hash->payment;
        return $payment && ($payment->is_deleted || $payment->trashed()
            || $payment->invoices()->whereNull('paymentables.deleted_at')->count() !== count($hash->invoices()));
    }

    public static function guardDeleted(Invoice $invoice): void
    {
        // Native deletion can remove every paymentable; the hash retains the affected invoices.
        foreach (PaymentHash::whereHas('fee_invoice', fn ($q) => $q->where('company_id', $invoice->company_id))
            ->where(fn ($q) => $q->where('fee_invoice_id', $invoice->id)->orWhereJsonContains('data->pagarme_attempt->invoice_ids', $invoice->id))
            ->whereNotNull('data->pagarme_gateway_id')->whereNotNull('payment_id')
            ->where(fn ($q) => $q->whereNull('data->pagarme_remote_released')->orWhere('data->pagarme_remote_released', false))
            ->with('payment')->get() as $hash) {
            if (self::detached($hash)) {
                throw new PaymentFailed(TokenPayment::IN_PROGRESS, 409);
            }
        }
    }

    public function run(PaymentHash $hash, ?string $chargeId = null): void
    {
        $driver = $this->driver;
        $driver->client = $hash->fee_invoice->client;
        $driver->setPaymentHash($hash);
        $ids = $driver->transformKeys(array_column($hash->invoices(), 'invoice_id'));
        $invoices = $driver->client->invoices()->withTrashed()->whereIn('id', $ids)->orderBy('id')->get();
        if ($invoices->count() !== count($ids) || ! $invoices->contains('id', $hash->fee_invoice_id)) {
            $driver->alert('webhook_invalid_invoices', $hash->payment, $hash);
            return;
        }
        InvoiceLock::runMany($driver->company_gateway->company_id, $invoices->modelKeys(), function () use ($hash, $invoices, $driver, $chargeId) {
            $hash->refresh();
            $attempt = (array) ($hash->data->pagarme_attempt ?? []);
            if (! $chargeId && ($attempt['state'] ?? '') === 'in_progress' && ! $this->olderThan30Minutes($hash)) {
                return;
            }
            $payment = $hash->payment;
            $intent = (array) ($hash->data->pagarme_refund ?? []);
            if ($payment && ($intent['confirmed'] ?? false) && ($intent['target'] ?? 0) > round($payment->refunded * 100)) {
                $driver->alert('refund_incomplete', $payment, $hash);
                return;
            }
            $stalled = $intent && ! ($intent['confirmed'] ?? false)
                && Carbon::parse($intent['created_at'] ?? $hash->updated_at)->lt(now()->subMinutes(30));
            if ($intent && ! ($intent['confirmed'] ?? false) && ! $stalled) {
                return;
            }
            if ($stalled && (! $payment || ($intent['target'] ?? 0) > (int) round($payment->refunded * 100))) {
                $driver->alert('refund_stalled', $payment, $hash);
            }
            $charge = $chargeId ? $this->manualCharge($hash, $chargeId) : $this->locate($hash);
            if (! $charge) {
                return;
            }
            $reason = hash('sha256', json_encode([$charge['id'] ?? null, $charge['status'] ?? null,
                $charge['amount'] ?? null, $charge['paid_amount'] ?? null, $charge['canceled_amount'] ?? null,
                $charge['currency'] ?? null, $charge['payment_method'] ?? null, $charge['customer']['id'] ?? null]));
            $attempt = (array) ($hash->data->pagarme_attempt ?? []);
            if ($payment && ($stalled || self::detached($hash))) {
                $customer = $attempt['customer_id'] ?? DB::table('pagarme_customers')->where([
                    'company_id' => $payment->company_id, 'company_gateway_id' => $payment->company_gateway_id,
                    'client_id' => $payment->client_id,
                ])->value('customer_id');
                if (($charge['customer']['id'] ?? null) !== $customer || ($charge['currency'] ?? null) !== 'BRL'
                    || ($charge['payment_method'] ?? null) !== 'credit_card') {
                    $driver->alert('webhook_identity_mismatch', $payment, $hash);
                    return;
                }
                if ($stalled) {
                    try {
                        $total = Refund::total($charge, $payment);
                    } catch (ApiException) {
                        $driver->alert('reconcile_inconclusive', $payment, $hash, reference: $reason);
                        return;
                    }
                    if (! Refund::clearCompletedIntent($hash, $payment, $total)) {
                        if ($total !== 0 && (! is_int($intent['target'] ?? null) || $intent['target'] <= 0
                            || $total < $intent['target'] || (int) round($payment->refunded * 100) < $intent['target'])) {
                            $driver->alert('refund_remote_detected', $payment, $hash);
                            return;
                        }
                        if ($total === 0) {
                            $hash->withData('pagarme_refund', null);
                        }
                    }
                }
                if (self::detached($hash)) {
                    $safe = self::unpaid($charge) && ($charge['amount'] ?? null) === (int) round($payment->amount * 100);
                    if (! $safe && ($charge['status'] ?? null) === 'canceled') {
                        try {
                            $safe = Refund::total($charge, $payment) === (int) round($payment->amount * 100);
                        } catch (ApiException) {
                            // An inconclusive cancellation stays blocked and alerts below.
                        }
                    }
                    $hash->withData('pagarme_remote_released', $safe);
                    if (! $safe) {
                        $driver->alert('deleted_payment_remote_active', $payment, $hash, reference: $reason);
                    }
                    return;
                }
            }
            if (! $payment && self::unpaid($charge)
                && ($charge['customer']['id'] ?? null) === ($attempt['customer_id'] ?? null)
                && ($charge['currency'] ?? null) === 'BRL' && ($charge['payment_method'] ?? null) === 'credit_card'
                && ($charge['amount'] ?? null) === (int) round($hash->amount_with_fee() * 100)) {
                $hash->withData('pagarme_attempt', array_replace($attempt, ['state' => 'declined', 'message' => 'Cobrança não realizada, confirmada pela conciliação.']));
                return;
            }
            if (! $payment && in_array($charge['status'] ?? null, ['failed', 'canceled'], true)) {
                $driver->alert('reconcile_inconclusive', null, $hash, reference: $reason);
                return;
            }
            $previousFailure = $hash->data->pagarme_reversal_failed ?? false;
            $restore = ApplicationDateResolver::install();
            try {
                (new Webhook($driver))->apply($hash, $charge, $invoices, reconciling: true);
            } catch (ApiException) {
                $driver->alert('reconcile_inconclusive', $payment, $hash, reference: $reason);
            } catch (\Throwable $exception) {
                if ($previousFailure && ($hash->refresh()->data->pagarme_reversal_failed ?? false)) {
                    $driver->alert('pending_reversal_failed', $payment, $hash);
                }
                throw $exception;
            } finally {
                $restore();
            }
        });
    }

    private function locate(PaymentHash $hash): ?array
    {
        $api = $this->driver->api();
        $attempt = (array) ($hash->data->pagarme_attempt ?? []);
        $chargeId = $hash->payment?->transaction_reference ?? $attempt['charge_id'] ?? null;
        if ($chargeId) {
            // A missing known charge is not proof that a previous capture did not happen.
            return $api->getCharge($chargeId);
        }
        $customer = $attempt['customer_id'] ?? DB::table('pagarme_customers')->where([
            'company_id' => $this->driver->company_gateway->company_id,
            'company_gateway_id' => $this->driver->company_gateway->id, 'client_id' => $this->driver->client->id,
        ])->value('customer_id');
        $orders = $api->findOrders($hash->hash, $customer);
        $matches = $this->matches($orders, $hash, $customer);
        if ($orders['data'] === [] && empty($orders['paging']['next'])) {
            if ($this->olderThan30Minutes($hash)) {
                $hash->withData('pagarme_attempt', array_replace($attempt, ['state' => 'not_found']));
                $hash->withData('pagarme_invalidated', true);
            }
            return null;
        }
        if (count($matches) !== 1 || ! empty($orders['paging']['next'])) {
            $this->driver->alert('webhook_ambiguous_order', null, $hash);
            return null;
        }
        $order = $api->getOrder(Payload::id($matches[0]['id'] ?? null, 'or'));
        if (($order['metadata']['payment_hash'] ?? null) !== $hash->hash || ($order['customer']['id'] ?? null) !== $customer
            || ($order['code'] ?? null) !== $hash->hash || count($order['charges'] ?? []) !== 1) {
            $this->driver->alert('webhook_incompatible_attempt', null, $hash);
            return null;
        }
        $chargeId = Payload::id($order['charges'][0]['id'] ?? null, 'ch');
        $hash->withData('pagarme_attempt', array_replace($attempt, ['charge_id' => $chargeId]));
        return $api->getCharge($chargeId);
    }

    private function olderThan30Minutes(PaymentHash $hash): bool
    {
        $started = $hash->data->pagarme_attempt->started_at ?? null;
        return is_string($started) && Carbon::parse($started)->lt(now()->subMinutes(30));
    }

    private static function unpaid(array $charge): bool
    {
        return in_array($charge['status'] ?? null, ['failed', 'canceled'], true)
            && (($charge['paid_amount'] ?? null) === 0
                || ($charge['status'] === 'failed' && ! array_key_exists('paid_amount', $charge)));
    }

    private function manualCharge(PaymentHash $hash, string $id): array
    {
        $charge = $this->driver->api()->getCharge($id);
        $order = $this->driver->api()->getOrder(Payload::id($charge['order']['id'] ?? null, 'or'));
        $attempt = (array) ($hash->data->pagarme_attempt ?? []);
        $amount = (int) round($hash->amount_with_fee() * 100);
        if (($order['metadata']['payment_hash'] ?? null) !== $hash->hash || ($order['code'] ?? null) !== $hash->hash
            || count($order['charges'] ?? []) !== 1 || ($order['charges'][0]['id'] ?? null) !== $id
            || ($order['customer']['id'] ?? null) !== ($attempt['customer_id'] ?? null)
            || ($charge['customer']['id'] ?? null) !== ($attempt['customer_id'] ?? null)
            || ($charge['payment_method'] ?? null) !== 'credit_card' || ($charge['currency'] ?? null) !== 'BRL'
            || ($hash->data->pagarme_currency ?? null) !== 'BRL' || ($charge['amount'] ?? null) !== $amount
            || (isset($charge['paid_amount']) && ! in_array($charge['paid_amount'], [0, $amount], true))
            || (isset($attempt['charge_id']) && $attempt['charge_id'] !== $id)
            || ($hash->payment && $hash->payment->transaction_reference !== $id)) {
            throw new ApiException();
        }
        $hash->withData('pagarme_attempt', array_replace($attempt, ['charge_id' => $id]));
        return $charge;
    }

    private function matches(array $orders, PaymentHash $hash, string $customer): array
    {
        if (! isset($orders['data']) || ! is_array($orders['data'])) {
            throw new ApiException();
        }
        return array_values(array_filter($orders['data'], fn ($order) => ($order['metadata']['payment_hash'] ?? null) === $hash->hash
            && ($order['customer']['id'] ?? null) === $customer));
    }
}
