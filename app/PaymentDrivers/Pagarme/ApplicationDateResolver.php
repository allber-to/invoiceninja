<?php

namespace App\PaymentDrivers\Pagarme;

use App\Models\Paymentable;
use App\Services\Payment\PaymentApplicationDateResolver;

class ApplicationDateResolver extends PaymentApplicationDateResolver
{
    public static function install(): \Closure
    {
        $resolver = app(PaymentApplicationDateResolver::class);
        app()->instance(PaymentApplicationDateResolver::class, new self());

        return fn () => app()->instance(PaymentApplicationDateResolver::class, $resolver);
    }

    public function resolve(?Paymentable $paymentable, string $timezone): ?string
    {
        // shortcut: bypass the failing Carbon timestamp factory in the pinned runtime; remove after a verified runtime fix.
        return $this->resolveTimestamp($paymentable?->getRawOriginal('created_at'), $timezone);
    }
}
