<?php

namespace App\PaymentDrivers\Pagarme;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

class InvoiceLock
{
    private static array $owners = [];
    private static array $afterRelease = [];

    public static function afterRelease(callable $operation): void
    {
        $fiber = \Fiber::getCurrent() ? spl_object_id(\Fiber::getCurrent()) : 0;
        if (array_filter(array_keys(self::$owners), fn ($key) => str_ends_with($key, ":{$fiber}"))) {
            self::$afterRelease[$fiber][] = $operation;
        } else {
            $operation();
        }
    }

    public static function runMany(int $companyId, array $invoiceIds, callable $operation, int $waitSeconds = 0, bool $throughRequest = false): mixed
    {
        $invoiceIds = array_values(array_unique($invoiceIds));
        sort($invoiceIds, SORT_NUMERIC);
        if (! $invoiceIds) {
            throw new \InvalidArgumentException('O pagamento não possui faturas.');
        }
        $lock = function (int $index) use (&$lock, $companyId, $invoiceIds, $operation, $waitSeconds, $throughRequest) {
            return $index < count($invoiceIds)
                ? self::run($companyId, $invoiceIds[$index], fn () => $lock($index + 1), $index === 0 ? $waitSeconds : 0, $throughRequest)
                : $operation();
        };

        return $lock(0);
    }

    public static function run(int $companyId, int $invoiceId, callable $operation, int $waitSeconds = 5, bool $throughRequest = false): mixed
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
        $lock->block($waitSeconds);
        self::$owners[$scope] = $lock;
        $release = function () use ($scope, $lock) {
            unset(self::$owners[$scope]);
            $lock->release();
            self::afterRelease(function () {
                $fiber = \Fiber::getCurrent() ? spl_object_id(\Fiber::getCurrent()) : 0;
                $callbacks = self::$afterRelease[$fiber] ?? [];
                unset(self::$afterRelease[$fiber]);
                foreach ($callbacks as $callback) {
                    $callback();
                }
            });
        };
        try {
            $result = $operation();
            if ($throughRequest) {
                // RefundPayment saves invoices and accounting only after the driver returns.
                app()->terminating($release);
                $release = null;
            }
            return $result;
        } finally {
            if ($release) {
                $release();
            }
        }
    }
}
