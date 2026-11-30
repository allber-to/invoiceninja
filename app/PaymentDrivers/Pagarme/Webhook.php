<?php

namespace App\PaymentDrivers\Pagarme;

use App\Models\Payment;
use App\Models\PaymentHash;
use App\PaymentDrivers\PagarmePaymentDriver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class Webhook
{
    public const EVENTS = [
        'order.paid', 'order.payment_failed', 'order.canceled',
        'charge.paid', 'charge.payment_failed', 'charge.pending', 'charge.processing',
        'charge.refunded', 'charge.partial_canceled', 'charge.chargedback', 'chargeback.received',
        'charge.antifraud_approved', 'charge.antifraud_reproved', 'charge.antifraud_manual', 'charge.antifraud_pending',
    ];

    public function __construct(private PagarmePaymentDriver $driver) {}

    public function handle(Request $request)
    {
        $type = $request->input('type');
        $id = $type === 'chargeback.received'
            ? $request->input('data.charge_id', $request->input('data.charge.id')) : $request->input('data.id');
        $request->replace([]);
        $request->query->replace([]);
        if (! in_array($type, self::EVENTS, true)) {
            return response()->json([], 200);
        }
        try {
            Payload::id($id, str_starts_with($type, 'order.') ? 'or' : 'ch');
        } catch (ApiException) {
            return response()->json([], 200);
        }
        try {
            // Native accounting jobs use company.db; keep their writes in this same transaction.
            \App\Libraries\MultiDB::setDb($this->driver->company_gateway->company->db);
            if (str_starts_with($type, 'order.')) {
                $order = $this->driver->api()->getOrder($id);
                if (count($order['charges'] ?? []) !== 1) {
                    $this->driver->alert('webhook_ambiguous_order', reference: $id);
                    return response()->json([], 200);
                }
                $id = Payload::id($order['charges'][0]['id'] ?? null, 'ch');
            }
            $restore = ApplicationDateResolver::install();
            try {
                $this->process($id);
            } finally {
                $restore();
            }
        } catch (\Throwable $exception) {
            $this->driver->logFailure('webhook', (int) $exception->getCode(), $exception);
            return response()->json([], $exception instanceof ApiException && $exception->getCode() === 404 ? 200 : 503);
        }

        return response()->json([], 200);
    }

    private function payment(string $id): ?Payment
    {
        return Payment::withTrashed()->where('company_id', $this->driver->company_gateway->company_id)
            ->where('company_gateway_id', $this->driver->company_gateway->id)
            ->where('transaction_reference', $id)->first();
    }

    private function process(string $id): void
    {
        $gateway = $this->driver->company_gateway;
        $payment = $this->payment($id);
        if ($payment?->is_deleted) {
            return;
        }
        if ($payment) {
            $hash = PaymentHash::where('payment_id', $payment->id)->first();
        } else {
            $charge = $this->driver->api()->getCharge($id);
            try {
                $orderId = Payload::id($charge['order']['id'] ?? null, 'or');
            } catch (ApiException) {
                $this->driver->alert('webhook_unmatched_order', reference: $id);
                return;
            }
            $order = $this->driver->api()->getOrder($orderId);
            $reference = $order['metadata']['payment_hash'] ?? null;
            if (! is_string($reference) || ! preg_match('/^[a-zA-Z0-9]{1,64}$/D', $reference)
                || count($order['charges'] ?? []) !== 1 || ($order['charges'][0]['id'] ?? null) !== $id) {
                $this->driver->alert('webhook_unmatched_order', reference: $id);
                return;
            }
            $hash = PaymentHash::where('hash', $reference)->first();
        }
        if (! $hash || ($hash->data->pagarme_gateway_id ?? null) !== $gateway->id
            || $hash->fee_invoice?->company_id !== $gateway->company_id) {
            $this->driver->alert('webhook_unmatched_attempt', reference: $id);
            return;
        }
        $this->driver->client = $hash->fee_invoice->client;
        $this->driver->setPaymentHash($hash);
        if (! $payment && (($order['code'] ?? null) !== $hash->hash
            || ($order['customer']['id'] ?? null) !== ($charge['customer']['id'] ?? null))) {
            $this->driver->alert('webhook_unmatched_order', null, $hash, reference: $id);
            return;
        }
        $ids = array_column($hash->invoices(), 'invoice_id');
        $invoices = $this->driver->client->invoices()->whereIn('id', $this->driver->transformKeys($ids))->orderBy('id')->get();
        if ($invoices->count() !== count($ids) || ! $invoices->contains('id', $hash->fee_invoice_id)) {
            $this->driver->alert('webhook_invalid_invoices', $payment, $hash);
            return;
        }
        InvoiceLock::runMany($gateway->company_id, $invoices->modelKeys(), function () use ($id, $hash, $invoices, $gateway) {
            $hash->refresh();
            $payment = $this->payment($id);
            if ($payment?->is_deleted) {
                return;
            }
            $charge = $this->driver->api()->getCharge($id);
            $this->apply($hash, $charge, $invoices);
        });
    }

    public function apply(PaymentHash $hash, array $charge, $invoices, bool $reconciling = false): void
    {
        $gateway = $this->driver->company_gateway;
        $id = Payload::id($charge['id'] ?? null, 'ch');
        $payment = $this->payment($id);
        $event = hash('sha256', json_encode([$id, $charge['status'] ?? null, $charge['canceled_amount'] ?? 0]));
        $customer = $charge['customer']['id'] ?? null;
        $expected = $hash->data->pagarme_attempt->customer_id ?? DB::table('pagarme_customers')->where([
            'company_id' => $gateway->company_id, 'company_gateway_id' => $gateway->id,
            'client_id' => $this->driver->client->id,
        ])->value('customer_id');
        if (! $expected) {
            $expected = $this->driver->client->gateway_tokens()->where('company_gateway_id', $gateway->id)
                ->where('gateway_customer_reference', $customer)->value('gateway_customer_reference');
        }
        if (! is_string($customer) || $customer !== $expected || ($charge['payment_method'] ?? null) !== 'credit_card'
            || ($payment && $payment->client_id !== $this->driver->client->id)) {
            $this->driver->alert('webhook_identity_mismatch', $payment, $hash, reference: $event);
            return;
        }
        if (($charge['currency'] ?? null) !== 'BRL' || ($hash->data->pagarme_currency ?? null) !== 'BRL') {
            $this->driver->alert('paid_amount_currency_mismatch', $payment, $hash, reference: $event);
            return;
        }
        $status = $charge['status'] ?? null;
        if (! $payment) {
            if (! in_array($status, $reconciling ? ['paid', 'pending', 'processing'] : ['paid'], true)) {
                return;
            }
            $attempt = (array) ($hash->data->pagarme_attempt ?? []);
            $amount = $status === 'paid' ? ($charge['paid_amount'] ?? $charge['amount'] ?? null) : ($charge['amount'] ?? null);
            if (is_int($amount) && $amount > (int) round($hash->amount_with_fee() * 100)) {
                $this->driver->alert('order_amount_exceeded', null, $hash, reference: $event);
            }
            if (($charge['currency'] ?? null) !== 'BRL' || ($hash->data->pagarme_currency ?? null) !== 'BRL'
                || $this->driver->client->getCurrencyCode() !== 'BRL' || ! is_int($amount)
                || $amount !== (int) round($hash->amount_with_fee() * 100)) {
                $this->driver->alert('paid_amount_currency_mismatch', null, $hash, reference: $event);
                return;
            }
            if ($hash->payment_id || ($hash->data->pagarme_invalidated ?? false) || $hash->credits_total() > 0
                || ! in_array($attempt['state'] ?? null, ['in_progress', 'uncertain'], true)
                || (isset($attempt['charge_id']) && $attempt['charge_id'] !== $id)) {
                $this->driver->alert('webhook_incompatible_attempt', null, $hash, reference: $event);
                return;
            }
            foreach ($invoices as $invoice) {
                $invoice->refresh();
                $allocation = collect($hash->invoices())->first(fn ($item) => $item->invoice_id === $invoice->hashed_id);
                if (! $invoice->isPayable() || $allocation->amount <= 0 || round($allocation->amount * 100) > round($invoice->balance * 100)) {
                    $this->driver->alert('webhook_incompatible_balance', null, $hash, reference: $event);
                    return;
                }
            }
            $payment = (new OrderPayment($this->driver))->record(['charges' => [$charge]], $customer);
        }
        if ($payment->status_id === Payment::STATUS_PENDING && in_array($status, ['failed', 'canceled'], true)) {
            try {
                DB::transaction(function () use ($payment, $hash, $invoices, $event) {
                    $payment = $payment->service()->deletePayment();
                    $payment->status_id = Payment::STATUS_FAILED;
                    $payment->save();
                    foreach ($invoices as $invoice) {
                        $invoice->refresh();
                        $invoice->auto_bill_enabled = false;
                        $invoice->saveQuietly();
                    }
                    $hash->withData('pagarme_attempt', array_replace((array) $hash->data->pagarme_attempt, ['state' => 'declined']));
                    $hash->withData('pagarme_remote_released', true);
                    $this->driver->alert('pending_reversed', $payment, $hash, reference: $event);
                });
                $hash->refresh()->withData('pagarme_reversal_failed', false);
            } catch (\Throwable $exception) {
                $hash->refresh()->withData('pagarme_reversal_failed', true);
                throw $exception;
            }
            return;
        }
        if (! in_array($status, ['paid', 'canceled', 'chargedback'], true)) {
            return;
        }
        $total = Refund::total($charge, $payment);
        $local = (int) round($payment->refunded * 100);
        $intent = (array) ($hash->data->pagarme_refund ?? []);
        if (($intent['confirmed'] ?? false) && ($intent['target'] ?? 0) > $local) {
            // shortcut: interrupted native refunds stay blocked, revisit when native finalization is atomic.
            throw new ApiException();
        }
        if ($payment->status_id === Payment::STATUS_PENDING && $status === 'paid' && $total === 0) {
            $payment->service()->completePendingPayment();
        }
        if ($total <= $local) {
            Refund::clearCompletedIntent($hash, $payment, $total);
            return;
        }
        $remaining = $total - $local;
        $allocations = [];
        foreach ($payment->invoices()->orderBy('invoices.id')->get() as $invoice) {
            $amount = min($remaining, max(0, (int) round(($invoice->pivot->amount - $invoice->pivot->refunded) * 100)));
            if ($amount > 0) {
                $allocations[] = ['invoice_id' => $invoice->id, 'amount' => $amount / 100];
                $remaining -= $amount;
            }
        }
        if ($remaining || $payment->credits()->exists()) {
            $this->driver->alert('webhook_refund_allocation_mismatch', $payment, $hash, reference: $event);
            return;
        }
        DB::transaction(function () use ($payment, $allocations, $total, $local, $hash, $intent, $status, $event) {
            $payment->service()->refundPayment([
                'amount' => ($total - $local) / 100, 'invoices' => $allocations, 'date' => now()->toDateString(),
                'gateway_refund' => false, 'via_webhook' => true, 'email_receipt' => false,
            ]);
            Refund::clearCompletedIntent($hash, $payment->fresh(), $total);
            if ($status === 'chargedback' || ! isset($intent['before'], $intent['target'])
                || $local < $intent['before'] || $total !== $intent['target']) {
                $this->driver->alert('external_refund_or_chargeback', $payment, $hash, reference: $event);
            }
        });
    }
}
