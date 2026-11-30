<?php

namespace App\PaymentDrivers\Pagarme;

use App\Models\GatewayType;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\Models\PaymentType;
use App\PaymentDrivers\PagarmePaymentDriver;
use Illuminate\Support\Facades\DB;

class OrderPayment
{
    public function __construct(private PagarmePaymentDriver $driver) {}

    public function record(array $response, string $customerId): Payment
    {
        $hash = $this->driver->payment_hash;
        $attempt = (array) $hash->data->pagarme_attempt;
        $charge = $response['charges'][0] ?? [];
        if (count($response['charges'] ?? []) !== 1 || ($charge['currency'] ?? null) !== 'BRL'
            || ($charge['payment_method'] ?? null) !== 'credit_card'
            || ($charge['customer']['id'] ?? null) !== $customerId) {
            throw new ApiException();
        }
        $chargeId = Payload::id($charge['id'] ?? null, 'ch');
        // Callers hold every invoice lock; deduplicate before createPayment can confirm fees.
        $existing = Payment::withTrashed()->where('company_id', $this->driver->company_gateway->company_id)
            ->where('company_gateway_id', $this->driver->company_gateway->id)
            ->where('transaction_reference', $chargeId)->first();
        if ($existing) {
            if ($existing->client_id !== $this->driver->client->id) {
                throw new ApiException();
            }

            return $existing;
        }
        $status = $charge['status'] ?? null;
        if ($status === 'failed') {
            $message = DeclineReason::message($charge);
            $hash->withData('pagarme_attempt', array_replace($attempt, ['state' => 'declined', 'charge_id' => $chargeId, 'message' => $message]));
            throw new \InvalidArgumentException($message);
        }
        $amount = $status === 'paid' ? ($charge['paid_amount'] ?? $charge['amount'] ?? null) : ($charge['amount'] ?? null);
        if (! in_array($status, ['paid', 'processing', 'pending'], true) || ! is_int($amount) || $amount < 1
            || $amount > 2147483647) {
            throw new ApiException();
        }
        if ($amount > (int) round($hash->amount_with_fee() * 100)) {
            $hash->withData('pagarme_attempt', array_replace($attempt, ['state' => 'uncertain', 'charge_id' => $chargeId]));
            $this->driver->alert('order_amount_exceeded', null, $hash, reference: hash('sha256', json_encode([$chargeId, $status, $charge['canceled_amount'] ?? 0])));
            throw new ApiException();
        }
        $hash->withData('pagarme_attempt', $attempt + ['charge_id' => $chargeId, 'amount' => $amount, 'status' => $status]);

        return DB::transaction(function () use ($hash, $amount, $chargeId, $status, $attempt) {
            // Native allocation adds the entire fee; offset its unpaid portion in the net allocation.
            $remaining = $amount;
            $allocations = $hash->invoices();
            foreach ($allocations as $invoice) {
                $fee = $invoice->invoice_id === $hash->fee_invoice->hashed_id ? (int) round($hash->fee_total * 100) : 0;
                $cents = min((int) round($invoice->amount * 100) + $fee, $remaining);
                $invoice->amount = ($cents - $fee) / 100;
                $remaining -= $cents;
            }
            $hash->withData('invoices', $allocations);
            $payment = $this->driver->createPayment([
                'amount' => $amount / 100, 'transaction_reference' => $chargeId,
                'gateway_type_id' => GatewayType::CREDIT_CARD, 'payment_type' => PaymentType::CREDIT_CARD_OTHER,
                'idempotency_key' => $hash->hash,
            ], $status === 'paid' ? Payment::STATUS_COMPLETED : Payment::STATUS_PENDING);
            // Invalidate existing intents under the invoice locks, including hashes created in the same second.
            PaymentHash::whereIn('fee_invoice_id', $payment->invoices()->pluck('invoices.id'))
                ->whereNull('payment_id')->where('id', '!=', $hash->id)
                ->update(['data->pagarme_invalidated' => true]);
            $hash->withData('pagarme_attempt', array_replace($attempt, ['state' => 'recorded', 'charge_id' => $chargeId, 'amount' => $amount, 'status' => $status]));

            return $payment;
        });
    }
}
