<?php

namespace App\PaymentDrivers\Pagarme;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

class ApiClient
{
    public function __construct(
        #[\SensitiveParameter] private string $secretKey,
        private string $baseUrl = 'https://api.pagar.me/core/v5',
        private ClientInterface $transport = new Client(),
        private ?\Closure $onUnauthorized = null,
    ) {}

    public function createCustomer(array $customer, ?string $idempotencyKey = null): string
    {
        $response = $this->request('POST', '/customers', $customer, $idempotencyKey);

        return Payload::id($response['id'] ?? null, 'cus');
    }

    public function createCard(string $customerId, string $token, array $address = []): array
    {
        Payload::id($customerId, 'cus');
        Payload::id($token, 'token');
        $body = ['token' => $token];
        if ($address) {
            $body['billing_address'] = $address;
        }

        return Payload::card($this->request('POST', "/customers/{$customerId}/cards", $body));
    }

    public function deleteCard(string $customerId, string $cardId): void
    {
        Payload::id($customerId, 'cus');
        Payload::id($cardId, 'card');
        $this->request('DELETE', "/customers/{$customerId}/cards/{$cardId}");
    }

    public function createOrder(#[\SensitiveParameter] array $order): array
    {
        return $this->request('POST', '/orders', $order['body'], $order['headers']['Idempotency-Key']);
    }

    public function findOrders(string $code, string $customerId): array
    {
        Payload::id($customerId, 'cus');

        return $this->request('GET', '/orders?' . http_build_query(['code' => $code, 'customer_id' => $customerId, 'size' => 30]));
    }

    public function findCustomerOrders(string $customerId, int $page): array
    {
        Payload::id($customerId, 'cus');

        return $this->request('GET', '/orders?' . http_build_query(['customer_id' => $customerId, 'size' => 30, 'page' => $page]));
    }

    public function getOrder(string $id): array
    {
        Payload::id($id, 'or');
        $order = $this->request('GET', "/orders/{$id}");
        if (($order['id'] ?? null) !== $id) {
            throw new ApiException();
        }

        return $order;
    }

    public function getCharge(string $id): array
    {
        Payload::id($id, 'ch');
        $charge = $this->request('GET', "/charges/{$id}");
        if (($charge['id'] ?? null) !== $id) {
            throw new ApiException();
        }

        return $charge;
    }

    public function refundCharge(string $id, int $amount, string $key): array
    {
        Payload::id($id, 'ch');
        if ($amount < 1 || $amount > 2147483647) {
            throw new ApiException();
        }

        return $this->request('DELETE', "/charges/{$id}", ['amount' => $amount], $key);
    }

    private function request(string $method, string $path, #[\SensitiveParameter] ?array $body = null, ?string $idempotencyKey = null): array
    {
        $headers = ['Accept' => 'application/json'];
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        $options = [
            'auth' => [$this->secretKey, ''],
            'headers' => $headers,
            'verify' => true,
            'connect_timeout' => 5,
            'timeout' => 20,
            'allow_redirects' => false,
            'http_errors' => false,
        ];
        if ($body !== null) {
            $options['json'] = $body;
        }

        try {
            $response = $this->transport->request($method, rtrim($this->baseUrl, '/') . $path, $options);
        } catch (\Throwable $exception) {
            // Transport exceptions can contain credentials and request/response bodies.
            throw new ApiException(0, $exception instanceof \GuzzleHttp\Exception\TransferException);
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            if (in_array($status, [401, 403], true) && $this->onUnauthorized) {
                ($this->onUnauthorized)();
            }
            throw new ApiException($status);
        }
        if ($status === 204) {
            return [];
        }
        $decoded = json_decode((string) $response->getBody(), true);
        if (! is_array($decoded)) {
            throw new ApiException();
        }

        return $decoded;
    }
}
