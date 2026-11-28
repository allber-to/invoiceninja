<?php

namespace App\PaymentDrivers\Pagarme;

use App\Exceptions\PaymentFailed;
use App\Jobs\Util\SystemLogger;
use App\Models\ClientGatewayToken;
use App\Models\GatewayType;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\Models\SystemLog;
use App\PaymentDrivers\PagarmePaymentDriver;
use Illuminate\Contracts\Cache\LockTimeoutException;

class TokenPayment
{
    public const IN_PROGRESS = 'cobrança da fatura já em andamento';
    public const BALANCE_CHANGED = 'fatura já paga ou saldo alterado';

    public function __construct(private PagarmePaymentDriver $driver) {}

    public function pay(ClientGatewayToken $token, PaymentHash $hash): Payment
    {
        $this->driver->setPaymentHash($hash);
        $attemptConsumed = false;
        try {
            // Claim the first execution atomically, including callers that lose the invoice lock.
            $firstExecution = PaymentHash::whereKey($hash->id)->whereNull('payment_id')
                ->whereNull('data->pagarme_attempt')->whereNull('data->pagarme_token_billing_started')
                ->update(['data->pagarme_token_billing_started' => true]) === 1;
            $attemptConsumed = $firstExecution && $hash->fee_invoice?->auto_bill_tries > 0;
            $client = $this->driver->client;
            $gateway = $this->driver->company_gateway;
            $invoice = $hash->fee_invoice;
            if (! $invoice || $invoice->client_id !== $client->id || $invoice->company_id !== $client->company_id
                || $token->client_id !== $client->id || $token->company_id !== $client->company_id
                || $token->company_gateway_id !== $gateway->id || $token->gateway_type_id !== GatewayType::CREDIT_CARD
                || $token->is_deleted || $gateway->is_deleted || $gateway->company_id !== $client->company_id
                || (int) $gateway->gateway->id !== 9001 || $client->getCurrencyCode() !== 'BRL'
                || count($hash->invoices()) !== 1 || $hash->invoices()[0]->invoice_id !== $invoice->hashed_id) {
                throw new \InvalidArgumentException('Fatura, cartão ou moeda inválidos para a cobrança automática.');
            }
            if ($client->getSetting('use_credits_payment') !== 'off' || $client->getSetting('use_unapplied_payment') !== 'off') {
                throw new \InvalidArgumentException('A cobrança automática exige a aplicação automática de créditos e pagamentos não aplicados desligada.');
            }

            return InvoiceLock::run($client->company_id, $invoice->id, function () use ($token, $hash, $invoice, $client, $gateway) {
                $hash->refresh();
                $invoice->refresh();
                Reconcile::guardDeleted($invoice);
                if ($hash->payment_id) {
                    return $hash->payment;
                }
                $unfinished = PaymentHash::whereHas('fee_invoice', fn ($q) => $q->where('company_id', $invoice->company_id))
                    ->whereIn('data->pagarme_attempt->state', ['in_progress', 'uncertain'])
                    ->where(fn ($q) => $q->where('fee_invoice_id', $invoice->id)
                        ->orWhereJsonContains('data->pagarme_attempt->invoice_ids', $invoice->id))
                    ->orderBy('id')->first();
                if ($unfinished) {
                    return $this->resolve($unfinished, $token);
                }
                if ($invoice->payments()->where('status_id', Payment::STATUS_PENDING)
                    ->where('payments.is_deleted', false)->whereNull('paymentables.deleted_at')->exists()) {
                    throw new PaymentFailed(self::IN_PROGRESS, 409);
                }
                if (($hash->data->pagarme_invalidated ?? false) || ! $invoice->isPayable() || $hash->invoices()[0]->amount <= 0
                    || round($hash->invoices()[0]->amount * 100) > round($invoice->balance * 100)
                    || round($hash->invoices()[0]->amount * 100) !== round(($invoice->partial > 0 ? $invoice->partial : $invoice->balance) * 100)) {
                    throw new PaymentFailed(self::BALANCE_CHANGED, 409);
                }
                if (($hash->data->pagarme_attempt->state ?? null) === 'declined') {
                    throw new PaymentFailed($hash->data->pagarme_attempt->message, 422);
                }
                $address = Payload::address([
                    'address1' => $client->address1, 'address2' => $client->address2, 'postal_code' => $client->postal_code,
                    'city' => $client->city, 'state' => $client->state, 'country' => $client->country?->iso_3166_2,
                ]);
                if (! $address) {
                    $this->log('billing_address_omitted', 'Endereço de cobrança ausente ou inválido; cobrança enviada sem billing_address.');
                }
                $hash->withData('pagarme_currency', 'BRL');
                $hash->withData('pagarme_gateway_id', $gateway->id);
                $order = Payload::order($hash, $token->gateway_customer_reference,
                    ['card_id' => $token->token, 'billing_address' => $address],
                    (string) $gateway->getConfigField('statementDescriptor'), offSession: true);
                if (config('pagarme.recurrence_enabled')) {
                    $origin = $token->meta->origin_charge_id ?? null;
                    if (! is_string($origin) || ! preg_match('/^ch_[a-zA-Z0-9]{1,32}$/D', $origin)) {
                        throw new \InvalidArgumentException('O cartão não possui uma cobrança de origem válida para recorrência. Entre em contato com o suporte.');
                    }
                    $order['body']['payments'][0]['credit_card'] += [
                        'recurrence_cycle' => 'subsequent', 'payment_origin' => ['charge_id' => $origin],
                    ];
                }
                $hash->withData('pagarme_attempt', ['state' => 'in_progress', 'invoice_ids' => [$invoice->id],
                    'customer_id' => $token->gateway_customer_reference, 'reference' => $hash->hash]);
                $retried = false;
                try {
                    try {
                        $response = $this->driver->api()->createOrder($order);
                    } catch (ApiException $exception) {
                        if (! $exception->transportFailure) {
                            throw $exception;
                        }
                        $retried = true;
                        $this->log('transport_retry', 'Falha de transporte; repetindo uma vez com a mesma chave de idempotência.');
                        $response = $this->driver->api()->createOrder($order);
                    }

                    return $this->record($response, $token->gateway_customer_reference);
                } catch (\Throwable $exception) {
                    $attempt = (array) $hash->refresh()->data->pagarme_attempt;
                    if ($attempt['state'] === 'in_progress') {
                        $declined = ! $retried && $exception instanceof ApiException && in_array($exception->getCode(), [400, 401, 403, 404, 412, 422], true);
                        $attempt['state'] = $declined ? 'declined' : 'uncertain';
                        if ($declined) {
                            $attempt['http_status'] = $exception->getCode();
                            $attempt['message'] = in_array($exception->getCode(), [401, 403], true)
                                ? $exception->getMessage()
                                : 'Não foi possível processar o pagamento. Confira seu cadastro e cartão ou entre em contato com o suporte.';
                        }
                        // Persist before releasing the lock, including failures after the remote capture.
                        $hash->withData('pagarme_attempt', $attempt);
                    }
                    throw $exception;
                }
            }, waitSeconds: 0);
        } catch (\Throwable $exception) {
            $attempt = (array) ($this->driver->payment_hash->refresh()->data->pagarme_attempt ?? []);
            $declined = ($attempt['state'] ?? null) === 'declined';
            $serviceUnavailable = in_array($attempt['http_status'] ?? null, [401, 403], true)
                || ($exception instanceof ApiException && in_array($exception->getCode(), [401, 403], true));
            $message = match (true) {
                $exception instanceof LockTimeoutException => self::IN_PROGRESS,
                $serviceUnavailable => (new ApiException(401))->getMessage(),
                $declined => $attempt['message'],
                $exception instanceof PaymentFailed, $exception instanceof \InvalidArgumentException => $exception->getMessage(),
                ($attempt['state'] ?? null) === 'uncertain' => self::IN_PROGRESS,
                default => 'Não foi possível iniciar a cobrança. Entre em contato com o suporte.',
            };
            $this->log($declined ? 'declined' : 'blocked', $message, (int) $exception->getCode(), $attemptConsumed, $hash);
            if ($declined && ! $serviceUnavailable) {
                try {
                    $this->driver->sendFailureMail($message);
                } catch (\Throwable) {
                    $this->log('failure_mail_failed', 'Não foi possível enviar o aviso de falha.');
                }
            }
            throw new PaymentFailed($message, $declined ? 422 : 409);
        }
    }

    private function record(array $response, string $customerId): Payment
    {
        $payment = (new OrderPayment($this->driver))->record($response, $customerId);
        $this->log('recorded', $payment->status_id === Payment::STATUS_COMPLETED ? 'Cobrança paga.' : 'Cobrança em análise.');

        return $payment;
    }

    private function resolve(PaymentHash $hash, ClientGatewayToken $token): Payment
    {
        // shortcut: multi-invoice portal attempts need all locks; reconciliation in story 009 handles them.
        if (count($hash->invoices()) !== 1 || ($hash->data->pagarme_gateway_id ?? null) !== $this->driver->company_gateway->id) {
            throw new PaymentFailed(self::IN_PROGRESS, 409);
        }
        $this->driver->setPaymentHash($hash);
        $customerId = $hash->data->pagarme_attempt->customer_id ?? $token->gateway_customer_reference;
        $hash->withData('pagarme_attempt', array_replace((array) $hash->data->pagarme_attempt, ['state' => 'uncertain']));
        $code = $hash->data->pagarme_attempt->reference ?? 'invoice_' . $hash->invoices()[0]->invoice_id;
        $orders = $this->driver->api()->findOrders($code, $customerId);
        $matches = array_values(array_filter($orders['data'] ?? [], fn ($order) =>
            ($order['metadata']['payment_hash'] ?? null) === $hash->hash
            && ($order['code'] ?? null) === $code
            && ($order['customer']['id'] ?? null) === $customerId));
        if (count($matches) !== 1 || ! empty($orders['paging']['next'])) {
            throw new PaymentFailed(self::IN_PROGRESS, 409);
        }

        return $this->record($matches[0], $customerId);
    }

    private function log(string $state, string $message, int $status = 0, bool $attemptConsumed = false, ?PaymentHash $hash = null): void
    {
        $hash ??= $this->driver->payment_hash;
        SystemLogger::dispatch([
            'operation' => 'token_billing', 'state' => $state, 'message' => $message, 'http_status' => $status,
            'invoice_id' => $hash->fee_invoice_id, 'payment_hash' => $hash->hash,
            'attempt_consumed' => $attemptConsumed, 'auto_bill_tries' => $hash->fee_invoice?->fresh()?->auto_bill_tries,
        ], SystemLog::CATEGORY_GATEWAY_RESPONSE,
            $state === 'recorded' ? SystemLog::EVENT_GATEWAY_SUCCESS : SystemLog::EVENT_GATEWAY_FAILURE,
            PagarmePaymentDriver::SYSTEM_LOG_TYPE, $this->driver->client, $this->driver->client->company);
    }
}
