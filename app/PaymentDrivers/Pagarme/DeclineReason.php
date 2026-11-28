<?php

namespace App\PaymentDrivers\Pagarme;

class DeclineReason
{
    public static function message(#[\SensitiveParameter] array $charge): string
    {
        $transaction = $charge['last_transaction'] ?? [];
        foreach (($transaction['gateway_response']['errors'] ?? []) as $error) {
            $text = is_string($error['message'] ?? null) ? strtolower($error['message']) : '';
            if (str_contains($text, 'zip_code') || str_contains($text, 'zipcode')) {
                return 'CEP de cobrança inválido. Confira o endereço do seu cadastro.';
            }
            if (str_contains($text, 'cvv')) {
                return 'Código de segurança inválido. Confira o CVV do cartão.';
            }
            if (str_contains($text, 'document')) {
                return 'CPF/CNPJ inválido. Confira o documento do seu cadastro.';
            }
        }
        $code = $transaction['acquirer_return_code'] ?? $transaction['gateway_response']['code'] ?? '';
        $code = is_scalar($code) ? (string) $code : '';

        return match ($code) {
            '1001', '2001', '54' => 'Cartão vencido ou validade incorreta. Confira os dados ou use outro cartão.',
            '1016', '51' => 'Saldo ou limite insuficiente. Use outro cartão ou entre em contato com seu banco.',
            '1045', '5025', '9124', 'N7' => 'Código de segurança inválido. Confira o CVV do cartão.',
            '1004', '1025', '1032', '1035', '1036', '1037', '1038', '1039', '1040', '1041', '1042', '2004', '2007', '2008', '2009' => 'Cartão bloqueado ou com restrição. Entre em contato com seu banco ou use outro cartão.',
            '1002', '1022', '1024', '1029', '1031', '2002', '2010' => 'Pagamento recusado por segurança. Use outro cartão ou entre em contato com seu banco.',
            '1061' => 'Transação não suportada por este cartão. Use outro cartão ou entre em contato com seu banco.',
            '9107', '9109', '9110', '9111', '9112', '91' => 'O banco não respondeu a tempo. Tente novamente mais tarde.',
            '5000', '9100', '9999', '96' => 'Não foi possível processar o pagamento no momento. Tente novamente mais tarde.',
            default => 'Pagamento recusado pelo banco emissor. Entre em contato com seu banco ou use outro cartão.',
        };
    }
}
