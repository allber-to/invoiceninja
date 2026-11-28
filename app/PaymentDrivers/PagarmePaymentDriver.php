<?php

namespace App\PaymentDrivers;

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
            config('pagarme.api_base_url'),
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
        return render('gateways.pagarme.payment', $this->paymentData($data));
    }

    public function processPaymentResponse(Request $request)
    {
        return (new \App\PaymentDrivers\Pagarme\PortalPayment($this))->pay($request);
    }

    public function tokenBilling(ClientGatewayToken $cgt, PaymentHash $payment_hash)
    {
        return (new \App\PaymentDrivers\Pagarme\TokenPayment($this))->pay($cgt, $payment_hash);
    }

    public function refund(Payment $payment, $amount, $return_client_response = false)
    {
        return (new \App\PaymentDrivers\Pagarme\Refund($this))->run($payment, $amount);
    }

    public function processWebhookRequest(Request $request)
    {
        return (new \App\PaymentDrivers\Pagarme\Webhook($this))->handle($request);
    }

    public function alert(string $operation, ?Payment $payment = null, ?PaymentHash $hash = null): void
    {
        // Phase B adds administrator delivery here; never include remote or request bodies.
        SystemLogger::dispatch([
            'operation' => $operation, 'payment_id' => $payment?->id,
            'invoice_id' => $hash?->fee_invoice_id, 'payment_hash' => $hash?->hash,
        ], SystemLog::CATEGORY_GATEWAY_RESPONSE, SystemLog::EVENT_GATEWAY_FAILURE,
            self::SYSTEM_LOG_TYPE, $this->client, $this->company_gateway->company);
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

    public function logFailure(string $operation, int $status, #[\SensitiveParameter] ?\Throwable $exception = null): void
    {
        SystemLogger::dispatch(
            ['operation' => $operation, 'http_status' => $status, ...($exception ? [
                'exception_type' => $exception::class, 'exception_file' => basename($exception->getFile()),
                'exception_line' => $exception->getLine(),
            ] : [])],
            SystemLog::CATEGORY_GATEWAY_RESPONSE, SystemLog::EVENT_GATEWAY_FAILURE,
            self::SYSTEM_LOG_TYPE, $this->client, $this->company_gateway->company,
        );
    }
}
