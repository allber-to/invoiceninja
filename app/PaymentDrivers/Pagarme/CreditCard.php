<?php

namespace App\PaymentDrivers\Pagarme;

use App\Models\ClientGatewayToken;
use App\PaymentDrivers\Common\LivewireMethodInterface;
use App\PaymentDrivers\PagarmePaymentDriver;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CreditCard implements LivewireMethodInterface
{
    public function __construct(public PagarmePaymentDriver $driver) {}

    public function authorizeView(array $data)
    {
        $data = $this->paymentData($data);
        try {
            Payload::document($this->driver->client->id_number, $this->driver->client->vat_number);
        } catch (\InvalidArgumentException $exception) {
            $data['document_error'] = $exception->getMessage();
        }

        return render('gateways.pagarme.authorize', $data);
    }

    public function authorizeResponse(Request $request)
    {
        abort_unless($request->isMethod('POST'), 405);

        try {
            $client = $this->driver->client;
            Payload::document($client->id_number, $client->vat_number);
            $token = $request->post('pagarmetoken');
            if (! is_string($token) || ! preg_match('/^token_[a-zA-Z0-9]{1,100}$/D', $token)) {
                throw new \InvalidArgumentException('Não foi possível tokenizar o cartão. Tente novamente.');
            }

            Cache::store('redis')->lock("pagarme:customer:{$client->company_id}:{$this->driver->company_gateway->id}:{$client->id}", 120)
                ->block(5, fn () => $this->storeCard($token));
        } catch (\InvalidArgumentException | ApiException | \JsonException | LockTimeoutException $exception) {
            $this->driver->logFailure('create_card', (int) $exception->getCode());
            $message = $exception instanceof LockTimeoutException
                ? 'Já existe um cadastro de cartão em andamento. Tente novamente.'
                : ($exception instanceof \JsonException ? 'Confira os dados do seu cadastro e tente novamente.' : $exception->getMessage());

            return redirect()->route('client.payment_methods.index')->withErrors($message);
        }

        return redirect()->route('client.payment_methods.index');
    }

    public function customerData(): array
    {
        $client = $this->driver->client;

        return Payload::customer([
            'id_number' => $client->id_number, 'vat_number' => $client->vat_number,
            'name' => $client->present()->name(), 'email' => $client->present()->email(),
            'code' => $client->hashed_id, 'phone' => $client->phone,
            'address1' => $client->address1, 'address2' => $client->address2,
            'postal_code' => $client->postal_code, 'city' => $client->city,
            'state' => $client->state, 'country' => $client->country?->iso_3166_2,
        ]);
    }

    public function customerId(array $customer): string
    {
        $client = $this->driver->client;
        $scope = ['company_id' => $client->company_id, 'company_gateway_id' => $this->driver->company_gateway->id, 'client_id' => $client->id];
        $customerId = ClientGatewayToken::query()->where($scope)->whereNotNull('gateway_customer_reference')->value('gateway_customer_reference')
            ?: DB::table('pagarme_customers')->where($scope)->value('customer_id');
        $api = $this->driver->api();
        if (! $customerId) {
            $customerId = $api->createCustomer($customer, hash('sha256', 'pagarme:customer:' . implode(':', $scope) . ':' . json_encode($customer, JSON_THROW_ON_ERROR)));
        }
        Payload::id($customerId, 'cus');

        // Persist before requesting the card so a declined first card does not lose the customer.
        DB::table('pagarme_customers')->updateOrInsert($scope, ['customer_id' => $customerId]);

        return $customerId;
    }

    private function storeCard(string $token): void
    {
        $customer = $this->customerData();
        $customerId = $this->customerId($customer);
        $this->persistCard($this->driver->api()->createCard($customerId, $token, $customer['address'] ?? []), $customerId);
    }

    public function persistCard(array $card, string $customerId): void
    {
        $client = $this->driver->client;
        $scope = ['company_id' => $client->company_id, 'company_gateway_id' => $this->driver->company_gateway->id, 'client_id' => $client->id];
        DB::transaction(function () use ($client, $scope, $customerId, $card) {
            $client->newQuery()->whereKey($client->id)->lockForUpdate()->firstOrFail();
            $existing = ClientGatewayToken::query()->where($scope)->where('token', $card['token'])->first();
            if ($existing) {
                $client->gateway_tokens()->update(['is_default' => false]);
                if (! isset($card['payment_meta']->origin_charge_id) && isset($existing->meta->origin_charge_id)) {
                    $card['payment_meta']->origin_charge_id = $existing->meta->origin_charge_id;
                }
                $existing->meta = $card['payment_meta'];
                $existing->gateway_customer_reference = $customerId;
                $existing->is_default = true;
                $existing->save();
            } else {
                $this->driver->storeGatewayToken($card, ['gateway_customer_reference' => $customerId]);
            }
        });
    }

    public function livewirePaymentView(array $data): string
    {
        return 'gateways.pagarme.pay';
    }

    public function paymentData(array $data): array
    {
        $data['gateway'] = $this->driver;
        if ($this->driver->payment_hash) {
            $data = (new PortalPayment($this->driver))->viewData($data);
        }

        return $data;
    }
}
