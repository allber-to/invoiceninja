<?php

namespace App\PaymentDrivers\Pagarme;

use App\Models\Gateway;
use App\Models\GatewayType;
use Illuminate\Support\Facades\Cache;

class GatewayRegistration
{
    public static function ensure(): void
    {
        $gateway = Gateway::find(9001) ?? new Gateway();
        $gateway->id = 9001;
        $gateway->name = 'Pagar.me';
        $gateway->key = 'a11be7009001c0de5a6a7e0000000001';
        $gateway->provider = 'Pagarme';
        $gateway->is_offsite = false;
        $gateway->sort_order = 32;
        $gateway->fields = json_encode(['secretKey' => '', 'publicKey' => '', 'statementDescriptor' => '']);
        $gateway->visible = true;
        $gateway->site_url = 'https://pagar.me';
        $gateway->default_gateway_type_id = GatewayType::CREDIT_CARD;
        $gateway->save();
        Cache::forget('gateways');
        app()->forgetInstance('gateways');
    }
}
