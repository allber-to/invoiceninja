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
$client = ['vat_number' => '11222333000181', 'name' => 'Empresa Teste', 'email' => 'empresa@example.test', 'code' => 'client002', 'phone' => '+55 (11) 99999-0000', 'country' => 'BR', 'address1' => '100, Rua Teste, Centro', 'postal_code' => '01001-000', 'city' => 'São Paulo', 'state' => 'SP'];
$complete = Payload::customer($client);
check($complete['type'] === 'company' && $complete['phones']['mobile_phone']['area_code'] === '11' && $complete['address']['zip_code'] === '01001000', 'Customer mapping');
check($complete['address']['line_1'] === $client['address1'] && ! isset($complete['address']['line_2']), 'Preserve street/number and optional complement');
foreach (['address1', 'postal_code', 'city', 'state', 'country'] as $required) {
    foreach ([null, '', '   '] as $missing) {
        check(! isset(Payload::customer(array_replace($client, [$required => $missing]))['address']), 'Incomplete address must be omitted');
    }
}
check(Payload::customer(array_replace($client, ['address1' => 'Rua Sem Número', 'address2' => 'Sala 2']))['address']['line_2'] === 'Sala 2', 'No invented street number');
echo "PASS documento, fallback e cliente: endereço só completo, número/complemento preservados quando presentes\n";

$safeCard = ['id' => 'card_Test1', 'brand' => 'Visa', 'last_four_digits' => '1111', 'exp_month' => 12, 'exp_year' => 30];
$mapped = Payload::card($safeCard + ['unexpected_field' => 'must not persist']);
check($mapped['token'] === 'card_Test1' && $mapped['payment_meta']->exp_year === 2030 && count((array) $mapped['payment_meta']) === 5, 'Card allowlist');
foreach ([['brand' => 'Elo', 'expected' => 'elo'], ['brand' => 'Amex', 'expected' => 'amex'],
    ['brand' => ' Nova_Bandeira-42!<> ', 'expected' => 'nova_bandeira-42'],
    ['brand' => str_repeat('A', 40), 'expected' => str_repeat('a', 30)],
    ['brand' => '0', 'expected' => '0'], ['brand' => null, 'expected' => 'unknown'],
    ['brand' => '  <> ', 'expected' => 'unknown'], ['brand' => [], 'expected' => 'unknown']] as $brand) {
    check(Payload::card(array_replace($safeCard, ['brand' => $brand['brand']]))['payment_meta']->brand === $brand['expected'], 'Brand sanitization');
}
foreach ([['last_four_digits' => 'invalid'], ['last_four_digits' => 1111], ['exp_month' => 0], ['exp_month' => 13],
    ['exp_year' => 'invalid'], ['exp_year' => -1], ['exp_year' => 10000], ['id' => '../other']] as $invalid) {
    rejects(fn () => Payload::card(array_replace($safeCard, $invalid)), ApiException::class);
}
echo "PASS bandeiras abertas saneadas (30 caracteres/unknown); id, final e validade inválidos rejeitados\n";

$secret = 'sk_test_' . bin2hex(random_bytes(16));
$history = [];
$mock = new MockHandler([
    new Response(200, [], json_encode(['id' => 'cus_Test1'])),
    new Response(200, [], json_encode($safeCard)),
    new Response(204),
    new Response(412, [], json_encode(['message' => $secret])),
    new Response(200, [], 'invalid JSON'),
    new ConnectException($secret, new Request('POST', 'https://stub.invalid')),
    new RuntimeException($secret),
    new Response(302, ['Location' => 'https://must-not-follow.invalid']),
]);
$stack = HandlerStack::create($mock);
$stack->push(Middleware::history($history));
$api = new ApiClient($secret, 'https://stub.invalid/core/v5', new Client(['handler' => $stack]));
check($api->createCustomer($customer, 'customer-idempotency') === 'cus_Test1', 'Customer response');
check($api->createCard('cus_Test1', 'token_Test1')['token'] === 'card_Test1', 'Card response');
$api->deleteCard('cus_Test1', 'card_Test1');
foreach ([[412, false], [0, false], [0, true], [0, false], [302, false]] as [$status, $transportFailure]) {
    $exception = rejects(fn () => $api->createCustomer($customer), ApiException::class);
    check($exception->transportFailure === $transportFailure, 'Only transport errors allow retry');
    check($exception->getCode() === $status && ! str_contains($exception->getMessage(), $secret) && $exception->getPrevious() === null, 'Safe errors');
}
$first = $history[0];
check($first['request']->getHeaderLine('Authorization') === 'Basic ' . base64_encode($secret . ':'), 'Basic auth');
check($first['request']->getHeaderLine('Idempotency-Key') === 'customer-idempotency', 'Optional idempotency');
check($first['options']['verify'] === true && $first['options']['timeout'] === 20 && $first['options']['connect_timeout'] === 5 && $first['options']['allow_redirects'] === false, 'TLS/timeouts/no redirect');
check(json_decode((string) $history[1]['request']->getBody(), true) === ['token' => 'token_Test1'], 'Only token in card request');
check($history[2]['request']->getMethod() === 'DELETE' && $history[2]['request']->getUri()->getPath() === '/core/v5/customers/cus_Test1/cards/card_Test1', 'Delete path');
echo "PASS HTTP simulado: Basic Auth, TLS, timeouts, idempotência, POST/DELETE e erros sem corpo\n";

foreach ([401, 403] as $status) {
    $authApi = new ApiClient($secret, 'https://stub.invalid/core/v5',
        new Client(['handler' => HandlerStack::create(new MockHandler([new Response($status)]))]),
        onUnauthorized: fn () => throw new RuntimeException('alert storage unavailable'));
    check(rejects(fn () => $authApi->getCharge('ch_Test009'), ApiException::class)->getCode() === $status, 'Preserve authentication error');
}
echo "PASS 009B R1 alerta 8: falha no callback preserva ApiException 401/403 original\n";

$history009 = [];
$mock009 = new MockHandler([
    new Response(200, [], '{"id":"ch_Test009"}'),
    new Response(200, [], '{"id":"or_Test009"}'),
    new Response(200, [], '{"id":"ch_Test009","canceled_amount":123}'),
    new Response(200, [], '{"id":"ch_Wrong009"}'),
]);
$stack009 = HandlerStack::create($mock009);
$stack009->push(Middleware::history($history009));
$api009 = new ApiClient($secret, 'https://stub.invalid/core/v5', new Client(['handler' => $stack009]));
check($api009->getCharge('ch_Test009')['id'] === 'ch_Test009', 'Charge GET');
check($api009->getOrder('or_Test009')['id'] === 'or_Test009', 'Order GET');
$api009->refundCharge('ch_Test009', 123, 'refund-key-009');
rejects(fn () => $api009->getCharge('ch_Test009'), ApiException::class);
rejects(fn () => $api009->getCharge('../secret'), ApiException::class);
rejects(fn () => $api009->refundCharge('ch_Test009', 0, 'key'), ApiException::class);
check($history009[2]['request']->getMethod() === 'DELETE'
    && $history009[2]['request']->getHeaderLine('Idempotency-Key') === 'refund-key-009'
    && json_decode((string) $history009[2]['request']->getBody(), true) === ['amount' => 123], 'Refund cents/key');
echo "PASS 009A API: GET charge/pedido confere ID; caminho inválido rejeitado; DELETE usa centavos e Idempotency-Key\n";

$testCvv = (string) (100 + 23);
$hash = new PaymentHash();
$hash->hash = 'PaymentHash006';
$hash->fee_total = 999;
$hash->data = (object) ['pagarme_currency' => 'BRL', 'amount_with_fee' => 123.45, 'invoices' => [['invoice_id' => 'INV006', 'amount' => 1]]];
$order = Payload::order($hash, 'cus_Test1', ['card_id' => 'card_Test1', 'cvv' => $testCvv, 'billing_address' => $complete['address']], 'ALLBERTO');
check($order['headers']['Idempotency-Key'] === $hash->hash, 'Order idempotency');
check($order['body']['items'][0]['amount'] === 12345 && $order['body']['payments'][0]['amount'] === 12345, 'Use amount_with_fee exactly, not fee_total or invoice sum');
check($order['body']['code'] === $hash->hash && $order['body']['metadata']['payment_hash'] === $hash->hash, 'Invoice/hash correlation');
check($order['body']['payments'][0]['credit_card'] === ['installments' => 1, 'operation_type' => 'auth_and_capture', 'statement_descriptor' => 'ALLBERTO', 'card_id' => 'card_Test1', 'card' => ['billing_address' => $complete['address'], 'cvv' => $testCvv]], 'One installment, descriptor, card');
$hash->data = (object) ['pagarme_currency' => 'BRL', 'amount_with_fee' => 0.29, 'invoices' => [(object) ['invoice_id' => 'INV006']]];
check(Payload::order($hash, 'cus_Test1', ['card_id' => 'card_Test1', 'cvv' => $testCvv, 'billing_address' => $complete['address']], 'ALLBERTO')['body']['payments'][0]['amount'] === 29, 'Rounding cents');
foreach ([0, -1, 0.001, 21474836.48] as $amount) {
    $hash->data = (object) ['pagarme_currency' => 'BRL', 'amount_with_fee' => $amount, 'invoices' => [['invoice_id' => 'INV006']]];
    rejects(fn () => Payload::order($hash, 'cus_Test1', ['card_id' => 'card_Test1', 'cvv' => $testCvv, 'billing_address' => $complete['address']], 'ALLBERTO'), InvalidArgumentException::class);
}
echo 'PASS pedido em 1x, centavos, descritor, metadata e idempotência; PHP ' . PHP_VERSION . "\n";

foreach ([['state' => 'São Paulo'], ['state' => 'S1'], ['postal_code' => '123'], ['country' => 'US']] as $invalid) {
    check(Payload::address(array_replace($client, $invalid)) === [], 'Invalid Brazilian billing address');
}
$hash->data = (object) ['pagarme_currency' => 'BRL', 'amount_with_fee' => 123.45, 'invoices' => [['invoice_id' => 'INV007']]];
$newCard = ['card_token' => 'token_New', 'billing_address' => $complete['address']];
$newOrder = Payload::order($hash, 'cus_Test1', $newCard, 'ALLBERTO');
check($newOrder['body']['payments'][0]['credit_card']['card_token'] === 'token_New', 'New card token');
check(! isset($newOrder['body']['payments'][0]['credit_card']['card']['cvv']), 'New card must not expose CVV');
foreach (['' => null, '   ' => null, '0' => '0', ' ALLBERTO ' => 'ALLBERTO',
    'ABCDEFGHIJKLM' => 'ABCDEFGHIJKLM', 'ABCDEFGHIJKLMNO' => 'ABCDEFGHIJKLM',
    'ÁÉÍÓÚÇÃÕÂÊÎÔÛXYZ' => 'ÁÉÍÓÚÇÃÕÂÊÎÔÛ'] as $descriptor => $expected) {
    $creditCard = Payload::order($hash, 'cus_Test1', $newCard, (string) $descriptor)['body']['payments'][0]['credit_card'];
    check($expected === null ? ! array_key_exists('statement_descriptor', $creditCard)
        : $creditCard['statement_descriptor'] === $expected, 'Optional descriptor limited to 13 characters');
}
echo "PASS 007 R1 descritor: vazio/espaços omitidos; zero preservado; limite de 13 caracteres inclusive com acentos\n";
foreach ([null, '', '12', '12345', ['invalid']] as $invalid) {
    rejects(fn () => Payload::order($hash, 'cus_Test1', ['card_id' => 'card_Test1', 'cvv' => $invalid, 'billing_address' => $complete['address']], 'ALLBERTO'), InvalidArgumentException::class);
}
$hash->data = (object) array_replace((array) $hash->data, ['pagarme_currency' => 'USD']);
rejects(fn () => Payload::order($hash, 'cus_Test1', $newCard, 'ALLBERTO'), InvalidArgumentException::class);
echo "PASS 007 payload: token novo sem CVV aberto, salvo exige CVV válido, somente BRL, UF/CEP/país inválidos rejeitados\n";
foreach (['1001' => 'vencido', '1016' => 'insuficiente', '1045' => 'segurança', '1004' => 'bloqueado', '1002' => 'segurança', '1061' => 'não suportada', '9107' => 'não respondeu', '5000' => 'no momento', 'unknown' => 'emissor'] as $code => $expected) {
    $message = App\PaymentDrivers\Pagarme\DeclineReason::message(['last_transaction' => ['acquirer_return_code' => $code, 'acquirer_message' => $secret]]);
    check(str_contains($message, $expected) && ! str_contains($message, $secret), 'Safe decline mapping');
}
foreach (['zip_code' => 'CEP', 'cvv' => 'CVV', 'document' => 'CPF'] as $field => $expected) {
    $message = App\PaymentDrivers\Pagarme\DeclineReason::message(['last_transaction' => ['gateway_response' => ['errors' => [['message' => $field . ' ' . $secret]]]]]);
    check(str_contains($message, $expected) && ! str_contains($message, $secret), 'Safe validation mapping');
}
echo "PASS 007 recusas: validade, limite, CVV, bloqueio, segurança, modalidade, indisponibilidade e fallback; nunca ecoa texto remoto\n";

$hash->data = (object) ['pagarme_currency' => 'BRL', 'amount_with_fee' => 123.45, 'invoices' => [['invoice_id' => 'INV008']]];
foreach ([[], $complete['address']] as $address) {
    $card = Payload::order($hash, 'cus_Test1', ['card_id' => 'card_Test1', 'cvv' => $testCvv, 'billing_address' => $address], 'ALLBERTO', offSession: true)['body']['payments'][0]['credit_card'];
    check(! isset($card['card']['cvv']), 'Off-session must never include CVV, even if supplied');
    check(isset($card['card']['billing_address']) === (bool) $address, 'Optional off-session address');
}
rejects(fn () => Payload::order($hash, 'cus_Test1', $newCard, 'ALLBERTO', offSession: true), InvalidArgumentException::class);
foreach ([401, 403] as $status) {
    $error = new ApiException($status);
    check(! str_contains($error->getMessage(), 'autenticar') && ! str_contains($error->getMessage(), 'Pagar.me'), 'Generic payer auth error');
}
echo "PASS 008 payload: cartão salvo sem CVV, endereço opcional, portal preservado e 401/403 genéricos\n";
