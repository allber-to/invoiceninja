<?php

namespace App\Console\Commands;

use App\PaymentDrivers\Pagarme\GatewayRegistration;
use Illuminate\Console\Command;

class PagarmeEnsureGateway extends Command
{
    protected $signature = 'pagarme:ensure-gateway';
    protected $description = 'Restaura o gateway Pagar.me e invalida seu cache após os seeders do Ninja.';

    public function handle(): int
    {
        GatewayRegistration::ensure();
        $this->info('Gateway Pagar.me 9001 disponível; cache invalidado.');

        return self::SUCCESS;
    }
}
