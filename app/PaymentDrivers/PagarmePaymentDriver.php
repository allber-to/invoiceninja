<?php

namespace App\PaymentDrivers;

use App\Exceptions\PaymentFailed;
use App\Jobs\Util\SystemLogger;
use App\Models\ClientGatewayToken;
use App\Models\GatewayType;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\Models\SystemLog;
use App\PaymentDrivers\Common\LivewireMethodInterface;
use App\PaymentDrivers\Pagarme\ApiClient;
use App\PaymentDrivers\Pagarme\CreditCard;
use Illuminate\Http\Request;

class PagarmePaymentDriver extends BaseDriver implements LivewireMethodInterface
{
    public const SYSTEM_LOG_TYPE = 9001;

    public $refundable = true;
    public $token_billing = true;
    public $can_authorise_credit_card = true;

    public static $methods = [GatewayType::CREDIT_CARD => CreditCard::class];

    public function api(): ApiClient
    {
        return new ApiClient(
            (string) $this->company_gateway->getConfigField('secretKey'),
            env('PAGARME_API_BASE_URL', 'https://api.pagar.me/core/v5'),
        );
    }

    public function gatewayTypes(): array
    {
        return [GatewayType::CREDIT_CARD];
    }

    public function getAvailableMethods(): array
    {
        return self::$methods;
    }

    public function setPaymentMethod($payment_method_id)
    {
        abort_unless((string) $payment_method_id === (string) GatewayType::CREDIT_CARD, 404);
        $this->payment_method = new CreditCard($this);

        return $this;
    }

    public function authorizeView(array $data)
    {
        return $this->payment_method->authorizeView($data);
    }

    public function authorizeResponse(Request $request)
    {
        return $this->payment_method->authorizeResponse($request);
    }

    public function paymentData(array $data): array
    {
        return $this->payment_method->paymentData($data);
    }

    public function processPaymentView(array $data)
    {
        return render($this->livewirePaymentView($data), $this->paymentData($data));
    }

    public function processPaymentResponse(Request $request)
    {
        throw new PaymentFailed('O pagamento pela Pagar.me ainda não está disponível.', 422);
    }

    public function tokenBilling(ClientGatewayToken $cgt, PaymentHash $payment_hash)
    {
        throw new PaymentFailed('A cobrança automática pela Pagar.me ainda não está disponível.', 422);
    }

    public function refund(Payment $payment, $amount, $return_client_response = false)
    {
        throw new PaymentFailed('O estorno pela Pagar.me ainda não está disponível.', 422);
    }

    public function detach(ClientGatewayToken $token)
    {
        abort_unless($token->client_id === $this->client->id
            && $token->company_gateway_id === $this->company_gateway->id
            && $token->company_id === $this->client->company_id, 403);

        try {
            $this->api()->deleteCard($token->gateway_customer_reference, $token->token);
        } catch (\Throwable $exception) {
            // The portal must still remove the local record if the remote deletion fails.
            $this->logFailure('delete_card', (int) $exception->getCode());
        }
    }

    public function logFailure(string $operation, int $status): void
    {
        SystemLogger::dispatch(
            ['operation' => $operation, 'http_status' => $status],
            SystemLog::CATEGORY_GATEWAY_RESPONSE, SystemLog::EVENT_GATEWAY_FAILURE,
            self::SYSTEM_LOG_TYPE, $this->client, $this->client->company,
        );
    }
}
