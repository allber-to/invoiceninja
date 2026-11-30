<?php

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
// Laravel's console exception renderer can exit successfully outside Artisan.
set_exception_handler(function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL integração: ' . get_class($exception) . ' em ' . basename($exception->getFile()) . ':' . $exception->getLine() . PHP_EOL);
    exit(1);
});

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
        fwrite(STDERR, 'FAIL verificação: ' . $message . PHP_EOL);
        throw new RuntimeException($message);
    }
}

function containsCvv(string $value, string $cvv): bool
{
    // MD5 backup filenames and SHA-256 event references can contain the numeric test marker by chance.
    $text = preg_replace('/(?<![a-f0-9])(?:[a-f0-9]{32}|[a-f0-9]{64})(?![a-f0-9])/i', '[HASH]', $value);
    return (bool) preg_match('/(?<![0-9])' . preg_quote($cvv, '/') . '(?![0-9])/', $text);
}

$mode = $argv[1] ?? 'checks';
if ($mode === 'portal-state') {
    $hash = App\Models\PaymentHash::where('hash', stream_get_contents(STDIN))->firstOrFail();
    echo json_encode([
        'attempt' => $hash->data->pagarme_attempt ?? null,
        'logs' => DB::table('system_logs')->where('type_id', 9001)->where('client_id', $hash->fee_invoice->client_id)
            ->orderBy('id')->pluck('log')->map(fn ($log) => json_decode($log, true))->all(),
    ], JSON_THROW_ON_ERROR);
    exit;
}

if ($mode === 'origin') {
    $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $payment = App\Models\Payment::where('transaction_reference', $input['charge'])->firstOrFail();
    $token = App\Models\ClientGatewayToken::where('client_id', $payment->client_id)
        ->where('company_gateway_id', $payment->company_gateway_id)->where('token', $input['card'])->firstOrFail();
    verify($token->meta->origin_charge_id === $input['charge'], 'Origin charge missing from token meta');
    verify(! isset($token->meta->untrusted_field), 'Untrusted response fields stored');
    DB::beginTransaction();
    try {
        $driver = $token->gateway->driver($token->client)->setPaymentMethod(1);
        $card = ['token' => $token->token, 'payment_method_id' => 1, 'payment_meta' => clone $token->meta];
        unset($card['payment_meta']->origin_charge_id);
        (new App\PaymentDrivers\Pagarme\CreditCard($driver))->persistCard($card, $token->gateway_customer_reference);
        verify($token->refresh()->meta->origin_charge_id === $input['charge'], 'Re-authorization erased origin');
    } finally {
        DB::rollBack();
    }
    echo "PASS 007 C8: origin_charge_id conferido no banco; recadastro preserva origem; transformer nativo mantém sua lista de campos\n";
    exit;
}

if ($mode === 'audit-session') {
    $cvv = stream_get_contents(STDIN);
    foreach (['default', 'cache'] as $connection) {
        $redis = Illuminate\Support\Facades\Redis::connection($connection);
        foreach ($redis->keys('*') as $key) {
            if ((string) $redis->type($key) === 'string') {
                verify(! containsCvv($redis->get($key) ?? '', $cvv), 'CVV in Redis');
            }
        }
    }
    echo "PASS 007 C7: CVV ausente das sessões/cache Redis, inclusive após rejeição CSRF\n";
    exit;
}

if ($mode === 'gateway-ids') {
    echo json_encode(CompanyGateway::query()->orderBy('id')->pluck('id')->all());
    exit;
}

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

    InvoiceLock::run(1, 6, function () {
        verify(InvoiceLock::run(1, 6, fn () => 42, 0) === 42, 'Owner cannot reenter');
        verify(! Cache::store('redis')->lock('pagarme:invoice:1:6', 120)->get(), 'Nested call released outer lock');
    });
    $fiber = new Fiber(fn () => InvoiceLock::run(1, 6, function () {
        Fiber::suspend();
        return InvoiceLock::run(1, 6, fn () => 42, 0);
    }));
    $fiber->start();
    try {
        InvoiceLock::run(1, 6, fn () => throw new RuntimeException('Other execution reentered'), 0);
        throw new RuntimeException('Other execution acquired lock');
    } catch (LockTimeoutException) {
    }
    $fiber->resume();
    verify($fiber->getReturn() === 42, 'Fiber owner cannot reenter');
    $replacement = Cache::store('redis')->lock('pagarme:invoice:1:6', 120);
    try {
        InvoiceLock::run(1, 6, function () use ($replacement) {
            Cache::store('redis')->lock('pagarme:invoice:1:6')->forceRelease();
            verify($replacement->get(), 'Replacement owner not acquired');
            InvoiceLock::run(1, 6, fn () => throw new RuntimeException('Expired owner reentered'), 0);
        });
        throw new RuntimeException('Expired owner accepted');
    } catch (LockTimeoutException) {
        verify($replacement->isOwnedByCurrentProcess(), 'Outer release removed replacement owner');
    } finally {
        $replacement->release();
    }
    verify(InvoiceLock::run(1, 6, fn () => true, 0), 'Owner state leaked after exception');
    echo "PASS 008 rodada 3 trava: reentrância pelo dono, isolamento entre Fibers, lease perdido bloqueado e liberação só pelo dono externo\n";
    InvoiceLock::runMany(1, [9, 8, 9], function () {
        foreach ([8, 9] as $id) {
            verify(! Cache::store('redis')->lock("pagarme:invoice:1:{$id}", 120)->get(), 'Invoice lock missing');
        }
    });
    verify(InvoiceLock::runMany(1, [8, 9], fn () => true), 'Multi-invoice locks not released');
    try {
        InvoiceLock::runMany(1, [], fn () => throw new RuntimeException('Empty operation ran'));
        throw new RuntimeException('Empty invoice list accepted');
    } catch (InvalidArgumentException) {
    }
    echo "PASS 009A trava: todas as faturas protegidas, IDs repetidos aceitos sem deadlock, liberação conjunta e lista vazia rejeitada\n";
    InvoiceLock::runMany(1, [8, 9], fn () => true, throughRequest: true);
    foreach ([8, 9] as $id) {
        verify(! Cache::store('redis')->lock("pagarme:invoice:1:{$id}", 120)->get(), 'Driver return released invoice lock');
    }
    $app->terminate();
    verify(InvoiceLock::runMany(1, [8, 9], fn () => true), 'Termination did not release all invoices');
    $busy = Cache::store('redis')->lock('pagarme:invoice:1:9', 120);
    verify($busy->get(), 'Cannot prepare contention');
    try {
        InvoiceLock::runMany(1, [8, 9], fn () => throw new RuntimeException('Contended operation ran'), waitSeconds: 5, throughRequest: true);
        throw new RuntimeException('Contended invoice accepted');
    } catch (LockTimeoutException) {
        verify(InvoiceLock::run(1, 8, fn () => true, 0), 'First invoice leaked after later contention');
        verify($busy->isOwnedByCurrentProcess(), 'Released another execution owner');
    } finally {
        $busy->release();
    }
    echo "PASS 009A R1 ciclo da trava: todas as faturas continuam presas após o driver, término libera todas; falha de aquisição libera só as próprias travas\n";
    $resolver = new App\PaymentDrivers\Pagarme\ApplicationDateResolver();
    foreach ([
        ['2026-11-29 00:00:00', 'America/Sao_Paulo', '2026-11-29'],
        ['2026-11-29 00:40:00', 'America/Sao_Paulo', '2026-11-28'],
        ['2026-11-29 03:40:00', 'America/Sao_Paulo', '2026-11-29'],
        ['2026-11-29 00:40:00', 'UTC', '2026-11-29'],
        ['2026-11-29 23:40:00', 'Asia/Tokyo', '2026-11-30'],
        ['2018-11-04 02:30:00', 'America/Sao_Paulo', '2018-11-03'],
        ['2018-11-04 03:30:00', 'America/Sao_Paulo', '2018-11-04'],
        [null, 'America/Sao_Paulo', null],
    ] as [$date, $timezone, $expected]) {
        $pivot = new App\Models\Paymentable();
        $pivot->setRawAttributes(['created_at' => $date], true);
        verify($resolver->resolve($pivot, $timezone) === $expected, 'Application business date changed');
    }
    verify($resolver->resolve(null, 'UTC') === null, 'Missing application date changed');
    $original = app(App\Services\Payment\PaymentApplicationDateResolver::class);
    app()->instance(App\Services\Payment\PaymentApplicationDateResolver::class, $original);
    $restore = App\PaymentDrivers\Pagarme\ApplicationDateResolver::install();
    verify(app(App\Services\Payment\PaymentApplicationDateResolver::class) instanceof App\PaymentDrivers\Pagarme\ApplicationDateResolver, 'Stored date resolver not installed');
    app()->terminating($restore);
    app()->terminate();
    verify(app(App\Services\Payment\PaymentApplicationDateResolver::class) === $original, 'Native date resolver not restored');
    echo "PASS 009A R1 data contábil: data original evita fábrica timestamp; meia-noite legada, virada de dia, UTC, horário de verão e ausência preservados\n";
    exit;
}

if ($mode === 'audit') {
    $cvvMarker = (string) (9900 + 97);
    verify(! containsCvv(hash('sha256', json_encode(['ch_Stub21', 'paid', 0])), $cvvMarker), 'SHA-256 mistaken for CVV');
    verify(! containsCvv('2026_11_29_' . str_repeat('a', 14) . $cvvMarker . str_repeat('b', 14) . '.html', $cvvMarker), 'MD5 backup filename mistaken for CVV');
    foreach (['{"password":"' . $cvvMarker . '"}', 'password=' . $cvvMarker, 'cvv=' . $cvvMarker, 'prefix' . $cvvMarker . 'suffix'] as $leak) {
        verify(containsCvv($leak, $cvvMarker), 'Audit failed to detect raw CVV');
    }
    echo "PASS 009B R1 auditoria: MD5/SHA-256 coincidente não é CVV; JSON, formulário e texto com CVV continuam detectados\n";
    $customers = DB::table('pagarme_customers')->orderBy('client_id')->get()->toJson();
    $migration = require __DIR__ . '/../../database/migrations/2026_11_28_000006_add_pagarme_gateway.php';
    $migration->up();
    $migration->up();
    verify(Schema::hasIndex('pagarme_customers', ['company_id', 'company_gateway_id', 'client_id'], 'primary'), 'Customer scope primary key missing');
    verify(DB::table('pagarme_customers')->orderBy('client_id')->get()->toJson() === $customers, 'Migration changed customers');
    echo "PASS chave primária composta na 000006; duas reexecuções preservam clientes existentes\n";
    $needles = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $found = [];
    $scan = function (string $value, string $source) use ($needles, &$found) {
        foreach ($needles as $label => $needle) {
            $matched = $label === 'cvv'
                ? containsCvv($value, $needle)
                : str_contains($value, $needle);
            if ($matched) { $found[$source . ':' . $label] = true; }
        }
    };
    foreach (DB::select('SHOW TABLES') as $table) {
        $name = array_values((array) $table)[0];
        foreach (DB::table($name)->cursor() as $row) {
            foreach ($row as $column => $value) {
                $scan(json_encode($value), 'database.' . $name . '.' . $column);
            }
        }
    }
    foreach (glob(storage_path('logs/*')) as $file) {
        if (is_file($file)) { $scan(file_get_contents($file), 'logs'); }
    }
    $gateway = CompanyGateway::where('gateway_key', 'a11be7009001c0de5a6a7e0000000001')->firstOrFail();
    verify(! str_contains($gateway->getRawOriginal('config'), $needles['secret']), 'Secret not encrypted');
    verify($gateway->getConfigField('secretKey') === $needles['secret'], 'Credential roundtrip');
    verify($found === [], 'Sensitive data matches in ' . implode(', ', array_keys($found)));
    echo "PASS busca em todas as tabelas e logs: PAN=0, CVV=0, segredo em texto=0, corpo bruto de webhook=0; credencial criptografada\n";
    verify(DB::table('system_logs')->where('type_id', 9001)->count() >= 2, 'Missing custom failure logs');
    verify(DB::table('pagarme_customers')->count() >= 2, 'Missing persisted remote customers');
    echo "PASS logs de falha tipo 9001 e referência remota persistente\n";
}
