<?php

require __DIR__ . '/../../vendor/autoload.php';

use App\Models\Gateway;
use App\Models\GatewayType;
use App\Models\PaymentHash;
use App\PaymentDrivers\Pagarme\ApiClient;
use App\PaymentDrivers\Pagarme\ApiException;
use App\PaymentDrivers\Pagarme\Payload;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $operation, string $class): Throwable
{
    try {
        $operation();
    } catch (Throwable $exception) {
        check($exception instanceof $class, 'Unexpected exception type');
        return $exception;
    }
    throw new RuntimeException('Expected rejection');
}

$gateway = new Gateway();
$gateway->id = 9001;
$methods = $gateway->getMethods();
check(count($methods) === 1 && $methods[GatewayType::CREDIT_CARD]['refund'] && $methods[GatewayType::CREDIT_CARD]['token_billing'], 'Gateway capabilities');
check(in_array('charge.chargedback', $methods[GatewayType::CREDIT_CARD]['webhooks'], true), 'Webhook events');
check(in_array('chargeback.received', $methods[GatewayType::CREDIT_CARD]['webhooks'], true), 'Current chargeback event');
echo "PASS getMethods: cartão, refund, token_billing e eventos\n";

check(Payload::document('529.982.247-25', null) === '52998224725', 'CPF normalization');
check(Payload::document('', '11.222.333/0001-81') === '11222333000181', 'CNPJ fallback');
check(Payload::document('invalid', '529.982.247-25') === '52998224725', 'Invalid primary fallback');
rejects(fn () => Payload::document(null, '123'), InvalidArgumentException::class);
$customer = Payload::customer(['id_number' => '52998224725', 'name' => 'Cliente Teste', 'email' => 'cliente@example.test', 'code' => 'client001']);
check($customer['type'] === 'individual' && ! isset($customer['phones'], $customer['address']), 'No invented phone/address');
$complete = Payload::customer(['vat_number' => '11222333000181', 'name' => 'Empresa Teste', 'email' => 'empresa@example.test', 'code' => 'client002', 'phone' => '+55 (11) 99999-0000', 'country' => 'BR', 'address1' => '100, Rua Teste, Centro', 'postal_code' => '01001-000']);
check($complete['type'] === 'company' && $complete['phones']['mobile_phone']['area_code'] === '11' && $complete['address']['zip_code'] === '01001000', 'Customer mapping');
echo "PASS documento, fallback e payload de cliente sem dados fictícios\n";

$safeCard = ['id' => 'card_Test1', 'brand' => 'Visa', 'last_four_digits' => '1111', 'exp_month' => 12, 'exp_year' => 30];
$mapped = Payload::card($safeCard + ['unexpected_field' => 'must not persist']);
check($mapped['token'] === 'card_Test1' && $mapped['payment_meta']->exp_year === 2030 && count((array) $mapped['payment_meta']) === 5, 'Card allowlist');
foreach ([['brand' => []], ['last_four_digits' => 'invalid'], ['exp_month' => 13], ['id' => '../other']] as $invalid) {
    rejects(fn () => Payload::card(array_replace($safeCard, $invalid)), ApiException::class);
}
echo "PASS mapeamento de cartão e rejeição de respostas inválidas\n";

$secret = 'sk_test_' . bin2hex(random_bytes(16));
$history = [];
$mock = new MockHandler([
    new Response(200, [], json_encode(['id' => 'cus_Test1'])),
    new Response(200, [], json_encode($safeCard)),
    new Response(204),
    new Response(412, [], json_encode(['message' => $secret])),
    new Response(200, [], 'invalid JSON'),
    new ConnectException($secret, new Request('POST', 'https://stub.invalid')),
    new Response(302, ['Location' => 'https://must-not-follow.invalid']),
]);
$stack = HandlerStack::create($mock);
$stack->push(Middleware::history($history));
$api = new ApiClient($secret, 'https://stub.invalid/core/v5', new Client(['handler' => $stack]));
check($api->createCustomer($customer, 'customer-idempotency') === 'cus_Test1', 'Customer response');
check($api->createCard('cus_Test1', 'token_Test1')['token'] === 'card_Test1', 'Card response');
$api->deleteCard('cus_Test1', 'card_Test1');
foreach ([412, 0, 0, 302] as $status) {
    $exception = rejects(fn () => $api->createCustomer($customer), ApiException::class);
    check($exception->getCode() === $status && ! str_contains($exception->getMessage(), $secret) && $exception->getPrevious() === null, 'Safe errors');
}
$first = $history[0];
check($first['request']->getHeaderLine('Authorization') === 'Basic ' . base64_encode($secret . ':'), 'Basic auth');
check($first['request']->getHeaderLine('Idempotency-Key') === 'customer-idempotency', 'Optional idempotency');
check($first['options']['verify'] === true && $first['options']['timeout'] === 20 && $first['options']['connect_timeout'] === 5 && $first['options']['allow_redirects'] === false, 'TLS/timeouts/no redirect');
check(json_decode((string) $history[1]['request']->getBody(), true) === ['token' => 'token_Test1'], 'Only token in card request');
check($history[2]['request']->getMethod() === 'DELETE' && $history[2]['request']->getUri()->getPath() === '/core/v5/customers/cus_Test1/cards/card_Test1', 'Delete path');
echo "PASS HTTP simulado: Basic Auth, TLS, timeouts, idempotência, POST/DELETE e erros sem corpo\n";

$hash = new PaymentHash();
$hash->hash = 'PaymentHash006';
$hash->fee_total = 999;
$hash->data = (object) ['amount_with_fee' => 123.45, 'invoices' => [['invoice_id' => 'INV006', 'amount' => 1]]];
$order = Payload::order($hash, 'cus_Test1', 'card_Test1', 'ALLBERTO');
check($order['headers']['Idempotency-Key'] === $hash->hash, 'Order idempotency');
check($order['body']['items'][0]['amount'] === 12345 && $order['body']['payments'][0]['amount'] === 12345, 'Use amount_with_fee exactly, not fee_total or invoice sum');
check($order['body']['code'] === 'invoice_INV006' && $order['body']['metadata']['payment_hash'] === $hash->hash, 'Invoice/hash correlation');
check($order['body']['payments'][0]['credit_card'] === ['installments' => 1, 'statement_descriptor' => 'ALLBERTO', 'card_id' => 'card_Test1'], 'One installment, descriptor, card');
$hash->data = (object) ['amount_with_fee' => 0.29, 'invoices' => [(object) ['invoice_id' => 'INV006']]];
check(Payload::order($hash, 'cus_Test1', 'card_Test1', 'ALLBERTO')['body']['payments'][0]['amount'] === 29, 'Rounding cents');
foreach ([0, -1, 0.001, 21474836.48] as $amount) {
    $hash->data = (object) ['amount_with_fee' => $amount, 'invoices' => [['invoice_id' => 'INV006']]];
    rejects(fn () => Payload::order($hash, 'cus_Test1', 'card_Test1', 'ALLBERTO'), InvalidArgumentException::class);
}
echo 'PASS pedido em 1x, centavos, descritor, metadata e idempotência; PHP ' . PHP_VERSION . "\n";
