<?php

namespace App\PaymentDrivers\Pagarme;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

class InvoiceLock
{
    private static array $owners = [];

    public static function runMany(int $companyId, array $invoiceIds, callable $operation): mixed
    {
        $invoiceIds = array_values(array_unique($invoiceIds));
        sort($invoiceIds, SORT_NUMERIC);
        if (! $invoiceIds) {
            throw new \InvalidArgumentException('O pagamento não possui faturas.');
        }
        $lock = function (int $index) use (&$lock, $companyId, $invoiceIds, $operation) {
            return $index < count($invoiceIds)
                ? self::run($companyId, $invoiceIds[$index], fn () => $lock($index + 1), waitSeconds: 0)
                : $operation();
        };

        return $lock(0);
    }

    public static function run(int $companyId, int $invoiceId, callable $operation, int $waitSeconds = 5): mixed
    {
        if ($companyId <= 0 || $invoiceId <= 0) {
            throw new \InvalidArgumentException('Empresa e fatura são obrigatórias para a trava.');
        }

        $key = "pagarme:invoice:{$companyId}:{$invoiceId}";
        // Nested driver calls reuse only their execution's Redis owner, never a concurrent Fiber's.
        $scope = $key . ':' . (\Fiber::getCurrent() ? spl_object_id(\Fiber::getCurrent()) : 0);
        if (isset(self::$owners[$scope])) {
            if (! self::$owners[$scope]->isOwnedByCurrentProcess()) {
                throw new LockTimeoutException();
            }

            return $operation();
        }

        // Shared by job, driver and portal; the lease exceeds the HTTP timeout and its retry.
        $lock = Cache::store('redis')->lock($key, 120);
        return $lock->block($waitSeconds, function () use ($scope, $lock, $operation) {
            self::$owners[$scope] = $lock;
            try {
                return $operation();
            } finally {
                unset(self::$owners[$scope]);
            }
        });
    }
}
