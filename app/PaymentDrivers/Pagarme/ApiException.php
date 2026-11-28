<?php

namespace App\PaymentDrivers\Pagarme;

class ApiException extends \RuntimeException
{
    public function __construct(int $status = 0)
    {
        parent::__construct(match ($status) {
            401, 403 => 'Não foi possível autenticar na Pagar.me. Entre em contato com o suporte.',
            412 => 'A verificação do cartão foi recusada. Confira os dados ou use outro cartão.',
            400, 422 => 'A Pagar.me recusou o cadastro. Confira os dados do cartão e do cliente.',
            default => 'Não foi possível concluir a operação na Pagar.me. Tente novamente mais tarde.',
        }, $status);
    }
}
