<?php

namespace App\PaymentDrivers\Pagarme;

use Illuminate\Support\Facades\Cache;

class InvoiceLock
{
    public static function run(int $companyId, int $invoiceId, callable $operation, int $waitSeconds = 5): mixed
    {
        if ($companyId <= 0 || $invoiceId <= 0) {
            throw new \InvalidArgumentException('Empresa e fatura são obrigatórias para a trava.');
        }

        // Shared by all gateways/workers for this invoice; the lease exceeds the HTTP timeout.
        return Cache::store('redis')->lock("pagarme:invoice:{$companyId}:{$invoiceId}", 120)->block($waitSeconds, $operation);
    }
}
