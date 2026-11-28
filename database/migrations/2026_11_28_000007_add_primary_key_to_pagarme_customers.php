<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('pagarme_customers', function (Blueprint $table) {
            $table->primary(['company_id', 'company_gateway_id', 'client_id']);
            $table->dropUnique('pagarme_customer_scope');
        });
    }

    public function down(): void
    {
        Schema::table('pagarme_customers', function (Blueprint $table) {
            $table->unique(['company_id', 'company_gateway_id', 'client_id'], 'pagarme_customer_scope');
            $table->dropPrimary();
        });
    }
};
