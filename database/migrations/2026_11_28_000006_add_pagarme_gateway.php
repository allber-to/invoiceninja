<?php

use App\Models\Gateway;
use App\PaymentDrivers\Pagarme\GatewayRegistration;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('pagarme_customers')) {
            Schema::create('pagarme_customers', function (Blueprint $table) {
                $table->unsignedInteger('company_id');
                $table->unsignedInteger('company_gateway_id');
                $table->unsignedInteger('client_id');
                $table->string('customer_id');
                $table->unique(['company_id', 'company_gateway_id', 'client_id'], 'pagarme_customer_scope');
            });
        }

        if (Schema::hasTable('gateways')) {
            GatewayRegistration::ensure();
        }

        Cache::forget('gateways');
    }

    public function down(): void
    {
        Gateway::where('id', 9001)->where('provider', 'Pagarme')->delete();
        Schema::dropIfExists('pagarme_customers');
        Cache::forget('gateways');
    }
};
