<?php

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\CompanyGateway;
use App\Models\Gateway;
use App\PaymentDrivers\Pagarme\InvoiceLock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function verify(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$mode = $argv[1] ?? 'checks';
if ($mode === 'checks') {
    verify($app->configurationIsCached(), 'Configuration is not cached');
    verify(config('pagarme.api_base_url') === 'http://pagarme-stub:8080/core/v5', 'Cached Pagar.me URL missing');
    echo "PASS config:cache preserva pagarme.api_base_url; fluxo usa somente o stub\n";
    $before = CompanyGateway::query()->pluck('config', 'id')->all();
    Cache::put('gateways', 'stale');
    $migration = require __DIR__ . '/../../database/migrations/2026_11_28_000006_add_pagarme_gateway.php';
    $migration->up();
    $migration->up();
    Gateway::where('id', 9001)->update(['visible' => false]);
    Illuminate\Support\Facades\Artisan::call('pagarme:ensure-gateway');
    verify(Gateway::find(9001)->visible, 'Ensure command did not restore visibility');
    verify(Gateway::where('id', 9001)->count() === 1, 'Gateway duplicated');
    verify(Cache::get('gateways') === null, 'Cache not invalidated');
    verify(CompanyGateway::query()->pluck('config', 'id')->all() === $before, 'Credentials changed');
    verify(DB::table('migrations')->where('migration', '2026_11_28_000006_add_pagarme_gateway')->exists(), 'Migration not applied');
    echo "PASS migração aplicada, reexecutada duas vezes, cache invalidado e credenciais preservadas\n";

    $entered = false;
    $lock = Cache::store('redis')->lock('pagarme:invoice:1:6', 120);
    verify($lock->get(), 'Cannot acquire Redis lock');
    try {
        InvoiceLock::run(1, 6, function () use (&$entered) { $entered = true; });
        throw new RuntimeException('Concurrent lock unexpectedly acquired');
    } catch (LockTimeoutException) {
        verify(! $entered, 'Concurrent operation ran');
    } finally {
        $lock->release();
    }
    try {
        InvoiceLock::run(1, 6, fn () => throw new RuntimeException('intentional'));
    } catch (RuntimeException $exception) {
        verify($exception->getMessage() === 'intentional', 'Unexpected lock error');
    }
    verify(InvoiceLock::run(1, 6, fn () => 42) === 42, 'Lock not released after failure');
    verify(InvoiceLock::run(1, 6, fn () => InvoiceLock::run(2, 6, fn () => true)), 'Company scoping');
    echo "PASS trava Redis por fatura: exclusão, liberação após erro e isolamento de empresa\n";
    exit;
}

if ($mode === 'audit') {
    $customers = DB::table('pagarme_customers')->orderBy('client_id')->get()->toJson();
    $primaryMigration = require __DIR__ . '/../../database/migrations/2026_11_28_000007_add_primary_key_to_pagarme_customers.php';
    $primaryMigration->down();
    verify(! Schema::hasIndex('pagarme_customers', ['company_id', 'company_gateway_id', 'client_id'], 'primary'), 'Primary key rollback failed');
    $primaryMigration->up();
    verify(Schema::hasIndex('pagarme_customers', ['company_id', 'company_gateway_id', 'client_id'], 'primary'), 'Customer scope primary key missing');
    verify(DB::table('pagarme_customers')->orderBy('client_id')->get()->toJson() === $customers, 'Primary key migration changed customers');
    echo "PASS chave primária composta: migração adicional/rollback preservam clientes existentes\n";
    $needles = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $found = [];
    $scan = function (string $value, string $source) use ($needles, &$found) {
        foreach ($needles as $label => $needle) {
            $matched = $label === 'cvv'
                ? preg_match('/(?<![0-9])' . preg_quote($needle, '/') . '(?![0-9])/', $value)
                : str_contains($value, $needle);
            if ($matched) { $found[$source . ':' . $label] = true; }
        }
    };
    foreach (DB::select('SHOW TABLES') as $table) {
        $name = array_values((array) $table)[0];
        foreach (DB::table($name)->cursor() as $row) {
            $scan(json_encode($row), 'database.' . $name);
        }
    }
    foreach (glob(storage_path('logs/*')) as $file) {
        if (is_file($file)) { $scan(file_get_contents($file), 'logs'); }
    }
    $gateway = CompanyGateway::where('gateway_key', 'a11be7009001c0de5a6a7e0000000001')->firstOrFail();
    verify(! str_contains($gateway->getRawOriginal('config'), $needles['secret']), 'Secret not encrypted');
    verify($gateway->getConfigField('secretKey') === $needles['secret'], 'Credential roundtrip');
    verify($found === [], 'Sensitive data matches in ' . implode(', ', array_keys($found)));
    echo "PASS busca em todas as tabelas e logs: PAN=0, CVV=0, segredo em texto=0; credencial criptografada\n";
    verify(DB::table('system_logs')->where('type_id', 9001)->count() >= 2, 'Missing custom failure logs');
    verify(DB::table('pagarme_customers')->count() >= 2, 'Missing persisted remote customers');
    echo "PASS logs de falha tipo 9001 e referência remota persistente\n";
}
