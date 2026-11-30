<?php

namespace App\PaymentDrivers\Pagarme;

use App\Models\GatewayType;
use App\Models\PaymentHash;

class Payload
{
    public const DOCUMENT_REQUIRED = 'Complete seu cadastro com CPF ou CNPJ antes de adicionar um cartão.';
    public const ADDRESS_REQUIRED = 'Complete seu cadastro com um endereço de cobrança válido no Brasil (rua, cidade, UF com 2 letras e CEP com 8 dígitos) antes de pagar com cartão.';

    public static function document(?string $idNumber, ?string $vatNumber): string
    {
        foreach ([$idNumber, $vatNumber] as $value) {
            $digits = preg_replace('/\D/', '', $value ?? '');
            if (in_array(strlen($digits), [11, 14], true)) {
                return $digits;
            }
        }

        throw new \InvalidArgumentException(self::DOCUMENT_REQUIRED);
    }

    public static function customer(array $client): array
    {
        $document = self::document($client['id_number'] ?? null, $client['vat_number'] ?? null);
        $data = [
            'name' => mb_substr($client['name'], 0, 64),
            'email' => $client['email'],
            'code' => $client['code'],
            'document' => $document,
            'document_type' => strlen($document) === 11 ? 'CPF' : 'CNPJ',
            'type' => strlen($document) === 11 ? 'individual' : 'company',
        ];
        $address = self::address($client);
        if ($address) {
            $data['address'] = $address;
        }
        $phone = preg_replace('/\D/', '', $client['phone'] ?? '');
        if (strlen($phone) >= 12 && str_starts_with($phone, '55')) {
            $phone = substr($phone, 2);
        }
        if (($client['country'] ?? '') === 'BR' && in_array(strlen($phone), [10, 11], true)) {
            $data['phones'][strlen($phone) === 11 ? 'mobile_phone' : 'home_phone'] = [
                'country_code' => '55', 'area_code' => substr($phone, 0, 2), 'number' => substr($phone, 2),
            ];
        }

        return $data;
    }

    public static function address(array $client): array
    {
        $address = array_filter(array_map('trim', [
            'line_1' => $client['address1'] ?? '',
            'line_2' => $client['address2'] ?? '',
            'zip_code' => ($client['country'] ?? '') === 'BR'
                ? preg_replace('/\D/', '', $client['postal_code'] ?? '') : ($client['postal_code'] ?? ''),
            'city' => $client['city'] ?? '',
            'state' => $client['state'] ?? '',
            'country' => $client['country'] ?? '',
        ]), fn ($value) => $value !== '');

        foreach (['line_1', 'zip_code', 'city', 'state', 'country'] as $required) {
            if (! isset($address[$required])) {
                return [];
            }
        }
        if ($address['country'] !== 'BR' || ! preg_match('/^[a-zA-Z]{2}$/D', $address['state'])
            || ! preg_match('/^[0-9]{8}$/D', $address['zip_code'])) {
            return [];
        }
        $address['state'] = strtoupper($address['state']);

        return $address;
    }

    public static function id(mixed $id, string $prefix): string
    {
        if (! is_string($id) || ! preg_match('/^' . $prefix . '_[a-zA-Z0-9]{1,100}$/D', $id)) {
            throw new ApiException();
        }

        return $id;
    }

    public static function card(array $card): array
    {
        $id = self::id($card['id'] ?? null, 'card');
        $brand = is_string($card['brand'] ?? null) ? strtolower($card['brand']) : '';
        $brand = trim(substr(preg_replace('/[^a-z0-9 _-]/', '', $brand), 0, 30));
        $month = filter_var($card['exp_month'] ?? null, FILTER_VALIDATE_INT);
        $year = filter_var($card['exp_year'] ?? null, FILTER_VALIDATE_INT);
        if (! is_string($card['last_four_digits'] ?? null) || ! preg_match('/^\d{4}$/D', $card['last_four_digits'])
            || $month < 1 || $month > 12 || $year === false || $year < 0 || $year > 9999) {
            throw new ApiException();
        }

        return [
            'token' => $id,
            'payment_method_id' => GatewayType::CREDIT_CARD,
            'payment_meta' => (object) [
                'brand' => $brand === '' ? 'unknown' : $brand, 'last4' => $card['last_four_digits'],
                'exp_month' => $month, 'exp_year' => $year < 100 ? 2000 + $year : $year,
                'type' => GatewayType::CREDIT_CARD,
            ],
        ];
    }

    public static function order(PaymentHash $hash, string $customerId, #[\SensitiveParameter] array $card, string $descriptor, bool $offSession = false): array
    {
        self::id($customerId, 'cus');
        if (($hash->data->pagarme_currency ?? null) !== 'BRL') {
            throw new \InvalidArgumentException('O pagamento com cartão exige moeda BRL.');
        }
        if (isset($card['card_id']) === isset($card['card_token'])) {
            throw new \InvalidArgumentException('Selecione um cartão para pagar.');
        }
        $source = isset($card['card_id']) ? 'card_id' : 'card_token';
        self::id($card[$source], $source === 'card_id' ? 'card' : 'token');
        $address = $card['billing_address'] ?? [];
        $address = self::address([
            'address1' => $address['line_1'] ?? '', 'address2' => $address['line_2'] ?? '',
            'postal_code' => $address['zip_code'] ?? '', 'city' => $address['city'] ?? '',
            'state' => $address['state'] ?? '', 'country' => $address['country'] ?? '',
        ]);
        if (! $address && ! $offSession) {
            throw new \InvalidArgumentException(self::ADDRESS_REQUIRED);
        }
        $details = $address ? ['billing_address' => $address] : [];
        if ($offSession && $source !== 'card_id') {
            throw new \InvalidArgumentException('A cobrança automática exige um cartão salvo.');
        }
        if ($source === 'card_id' && ! $offSession) {
            if (! is_string($card['cvv'] ?? null) || ! preg_match('/^[0-9]{3,4}$/D', $card['cvv'])) {
                throw new \InvalidArgumentException('Informe o código de segurança (CVV) do cartão para concluir este pagamento.');
            }
            $details['cvv'] = $card['cvv'];
        }
        $invoices = array_map(fn ($invoice) => (string) ((array) $invoice)['invoice_id'], $hash->invoices());
        $amount = $hash->data->amount_with_fee ?? null;
        if (! $invoices || ! is_numeric($amount) || ! is_finite((float) $amount) || $amount <= 0 || $amount > 21474836.47
            || ! preg_match('/^[a-zA-Z0-9]{1,64}$/D', $hash->hash)) {
            throw new \InvalidArgumentException('Fatura, valor ou hash de pagamento inválido.');
        }
        $cents = (int) round((float) $amount * 100);
        if ($cents < 1) {
            throw new \InvalidArgumentException('O valor do pedido deve ser de pelo menos um centavo.');
        }
        $code = 'invoice_' . $invoices[0];
        $descriptor = mb_substr(trim($descriptor), 0, 13);

        return [
            'headers' => ['Idempotency-Key' => $hash->hash],
            'body' => [
                'code' => $hash->hash,
                'currency' => 'BRL',
                'customer_id' => $customerId,
                'items' => [['amount' => $cents, 'quantity' => 1, 'code' => $code, 'description' => 'Fatura ' . implode(', ', $invoices)]],
                'payments' => [[
                    'payment_method' => 'credit_card', 'amount' => $cents,
                    'credit_card' => ['installments' => 1, 'operation_type' => 'auth_and_capture',
                        ...($descriptor !== '' ? ['statement_descriptor' => $descriptor] : []),
                        $source => $card[$source], ...($details ? ['card' => $details] : [])],
                ]],
                'metadata' => ['invoice_ids' => implode(',', $invoices), 'payment_hash' => $hash->hash],
            ],
        ];
    }
}
