<?php

namespace App\PaymentDrivers\Pagarme;

use App\Models\ClientGatewayToken;
use App\Models\GatewayType;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\PaymentDrivers\PagarmePaymentDriver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PortalPayment
{
    private const UNCERTAIN = 'Este pagamento aguarda confirmação. Não tente pagar novamente; entre em contato com o suporte.';

    private bool $orderStarted = false;

    public function __construct(private PagarmePaymentDriver $driver) {}

    public function viewData(array $data): array
    {
        $hash = $this->driver->payment_hash;
        $hash->withData('pagarme_gateway_id', $this->driver->company_gateway->id);
        $hash->withData('pagarme_currency', $this->driver->client->getCurrencyCode());
        try {
            $customer = (new CreditCard($this->driver))->customerData();
            if (empty($customer['address'])) {
                throw new \InvalidArgumentException(Payload::ADDRESS_REQUIRED);
            }
            if ($hash->data->pagarme_currency !== 'BRL') {
                throw new \InvalidArgumentException('O pagamento com cartão exige moeda BRL.');
            }
        } catch (\InvalidArgumentException $exception) {
            $data['payment_error'] = $exception->getMessage();
        }
        $data['tokens'] = $this->viewTokens();

        return $data;
    }

    public function pay(Request $request)
    {
        $this->orderStarted = false;
        $input = array_intersect_key($request->post(), array_flip(['company_gateway_id', 'payment_hash', 'payment_method_id', 'amount_with_fee', 'currency', 'token', 'pagarmetoken', 'password', 'store_card']));
        // Never let framework error handling flash or report card data from this driver.
        $request->request->replace([]);
        $request->query->replace([]);
        abort_unless($request->isMethod('POST'), 405);
        try {
            $hash = $this->driver->payment_hash;
            $client = $this->driver->client;
            $gateway = $this->driver->company_gateway;
            if ((int) $gateway->gateway->id !== 9001 || $gateway->gateway->provider !== 'Pagarme'
                || $gateway->company_id !== $client->company_id || $gateway->is_deleted
                || (string) ($input['company_gateway_id'] ?? '') !== (string) $gateway->id
                || ($hash->data->pagarme_gateway_id ?? null) !== $gateway->id
                || ($input['payment_hash'] ?? null) !== $hash->hash
                || (string) ($input['payment_method_id'] ?? '') !== (string) GatewayType::CREDIT_CARD
                || ($input['currency'] ?? null) !== 'BRL' || ($hash->data->pagarme_currency ?? null) !== 'BRL'
                || $client->getCurrencyCode() !== 'BRL'
                || ! is_scalar($input['amount_with_fee'] ?? null)
                || ! preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D', (string) $input['amount_with_fee'])
                || (int) round((float) $input['amount_with_fee'] * 100) !== (int) round($hash->amount_with_fee() * 100)) {
                throw new \InvalidArgumentException('Dados do pagamento inválidos. Abra a fatura e tente novamente.');
            }
            $cardHelper = new CreditCard($this->driver);
            $customer = $cardHelper->customerData();
            if (empty($customer['address'])) {
                throw new \InvalidArgumentException(Payload::ADDRESS_REQUIRED);
            }
            $card = ['billing_address' => $customer['address']];
            $saved = null;
            if (! empty($input['token'])) {
                $saved = $this->viewTokens()->first(fn ($token) => $token->hashed_id === $input['token']);
                if (! $saved || ! empty($input['pagarmetoken'])) {
                    throw new \InvalidArgumentException('O cartão selecionado não pertence a este cliente e gateway.');
                }
                $card += ['card_id' => $saved->token, 'cvv' => $input['password'] ?? null];
            } else {
                $card['card_token'] = $input['pagarmetoken'] ?? null;
            }
            // Validate card/CVV and amount before even creating a remote customer.
            Payload::order($hash, $saved?->gateway_customer_reference ?? 'cus_Validation', $card, '');
            $invoiceIds = array_column($hash->invoices(), 'invoice_id');
            $invoices = $client->invoices()->whereIn('id', $this->driver->transformKeys($invoiceIds))->orderBy('id')->get();
            if ($invoices->isEmpty() || $invoices->count() !== count($invoiceIds)
                || ! $invoices->contains('id', $hash->fee_invoice_id)) {
                throw new \InvalidArgumentException('Fatura inválida para este cliente.');
            }
            $lock = function (int $index) use (&$lock, $invoices, $card, $saved, $customer, $cardHelper, $input) {
                if ($index < $invoices->count()) {
                    return InvoiceLock::run($this->driver->client->company_id, $invoices[$index]->id, fn () => $lock($index + 1));
                }
                return $this->charge($invoices, $card, $saved, $customer, $cardHelper, $input);
            };
            $payment = $lock(0);

            return redirect()->route('client.payments.show', ['payment' => $payment->hashed_id]);
        } catch (\Throwable $exception) {
            $this->driver->logFailure('portal_payment', (int) $exception->getCode());
            $message = match (true) {
                $exception instanceof \InvalidArgumentException => $exception->getMessage(),
                $exception instanceof \Illuminate\Contracts\Cache\LockTimeoutException => 'Já existe um pagamento em andamento. Aguarde a confirmação.',
                $this->orderStarted => self::UNCERTAIN,
                $exception instanceof ApiException => $exception->getMessage(),
                default => 'Não foi possível iniciar o pagamento. Tente novamente.',
            };

            return redirect()->route('client.invoices.index')->withErrors($message);
        }
    }

    private function viewTokens()
    {
        return $this->driver->client->gateway_tokens()
            ->where('company_id', $this->driver->client->company_id)
            ->where('company_gateway_id', $this->driver->company_gateway->id)
            ->where('gateway_type_id', GatewayType::CREDIT_CARD)->get();
    }

    private function charge($invoices, #[\SensitiveParameter] array $card, ?ClientGatewayToken $saved, array $customer, CreditCard $helper, #[\SensitiveParameter] array $input): Payment
    {
        $hash = $this->driver->payment_hash->refresh();
        if ($hash->payment_id) {
            return $hash->payment;
        }
        if (($hash->data->pagarme_attempt->state ?? null) === 'declined') {
            throw new \InvalidArgumentException($hash->data->pagarme_attempt->message);
        }
        foreach ($invoices as $invoice) {
            $invoice->refresh();
            Reconcile::guardDeleted($invoice);
            $payments = $invoice->payments()->where('payments.is_deleted', false)->whereNull('paymentables.deleted_at');
            if ((clone $payments)->where('status_id', Payment::STATUS_PENDING)->exists()
                || PaymentHash::whereHas('fee_invoice', fn ($q) => $q->where('company_id', $invoice->company_id))
                ->whereIn('data->pagarme_attempt->state', ['in_progress', 'uncertain'])
                ->where(fn ($q) => $q->where('fee_invoice_id', $invoice->id)
                    ->orWhereJsonContains('data->pagarme_attempt->invoice_ids', $invoice->id))->exists()) {
                throw new \InvalidArgumentException(self::UNCERTAIN);
            }
            $requested = collect($hash->invoices())->first(fn ($item) => $item->invoice_id === $invoice->hashed_id);
            // ponytail: janela heurística de 120 s; InstantPayment monta a intenção com o valor visto pelo cliente, sem registrar o estado da fatura no cálculo; fora da janela, o pior caso é antecipar com CVV parte do saldo já devido, nunca acima dele (trava e conferência de saldo); melhorar gravando esse estado no PaymentHash no core.
            if (($hash->data->pagarme_invalidated ?? false) || ! $invoice->isPayable() || $requested->amount <= 0
                || round($requested->amount * 100) > round($invoice->balance * 100)
                || (clone $payments)->where('payments.created_at', '>=', $hash->created_at->copy()->subSeconds(120))->exists()) {
                throw new \InvalidArgumentException('Esta fatura acabou de receber um pagamento. Aguarde alguns minutos e abra a fatura novamente.');
            }
        }
        $customerId = $saved?->gateway_customer_reference;
        if (! $customerId) {
            $client = $this->driver->client;
            $customerId = Cache::store('redis')->lock("pagarme:customer:{$client->company_id}:{$this->driver->company_gateway->id}:{$client->id}", 120)
                ->block(5, fn () => $helper->customerId($customer));
        }
        $order = Payload::order($hash, $customerId, $card, (string) $this->driver->company_gateway->getConfigField('statementDescriptor'));
        $api = $this->driver->api();
        $attempt = ['state' => 'uncertain', 'invoice_ids' => $invoices->pluck('id')->all(),
            'customer_id' => $customerId, 'reference' => $hash->hash, 'started_at' => now()->toIso8601String()];
        $hash->withData('pagarme_attempt', $attempt);
        try {
            $this->orderStarted = true;
            $response = $api->createOrder($order);
        } catch (ApiException $exception) {
            if (in_array($exception->getCode(), [400, 401, 403, 404, 412, 422], true)) {
                $message = in_array($exception->getCode(), [401, 403], true)
                    ? $exception->getMessage()
                    : 'Não foi possível processar o pagamento. Confira seu cadastro e cartão ou entre em contato com o suporte.';
                $hash->withData('pagarme_attempt', array_replace($attempt, ['state' => 'declined', 'message' => $message]));
                throw new \InvalidArgumentException($message, (int) $exception->getCode());
            }
            throw $exception;
        }
        $payment = (new OrderPayment($this->driver))->record($response, $customerId);
        $charge = $response['charges'][0];
        $chargeId = $charge['id'];
        $policy = $this->driver->company_gateway->token_billing;
        $save = $policy === 'always' || (in_array($policy, ['optin', 'optout'], true) && ($input['store_card'] ?? false) === true);
        if (! $saved && $save) {
            try {
                $token = Payload::card($charge['last_transaction']['card'] ?? []);
                $token['payment_meta']->origin_charge_id = $chargeId;
                $helper->persistCard($token, $customerId);
            } catch (\Throwable $exception) {
                $this->driver->logFailure('portal_save_card', (int) $exception->getCode());
            }
        }

        return $payment;
    }
}
