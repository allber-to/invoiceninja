<?php

// Sonda temporária copiada apenas para o volume descartável, nunca para a imagem.
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$factories = [];
foreach (['createFromTimestampUTC', 'createFromTimestamp'] as $factory) {
    $failed = 0;
    $errorClass = null;
    for ($i = 0; $i < 500; $i++) {
        try {
            $date = Carbon\CarbonImmutable::$factory(1795881600)->format('Y-m-d');
            if ($date !== '2026-11-28') {
                throw new RuntimeException('Unexpected date');
            }
        } catch (Throwable $error) {
            $failed++;
            $errorClass = get_class($error);
        }
    }
    $factories[$factory] = ['calls' => 500, 'failures' => $failed, 'error' => $errorClass];
}
$restore = App\PaymentDrivers\Pagarme\ApplicationDateResolver::install();
$pivot = new App\Models\Paymentable();
$pivot->setRawAttributes(['created_at' => '2026-11-29 00:40:00'], true);
$resolved = app(App\Services\Payment\PaymentApplicationDateResolver::class)->resolve($pivot, 'America/Sao_Paulo');
$restore();
header('Content-Type: application/json');
echo json_encode([
    'php' => PHP_VERSION, 'carbon' => Composer\InstalledVersions::getPrettyVersion('nesbot/carbon'),
    'arch' => php_uname('m'), 'sapi' => PHP_SAPI, 'pid' => getmypid(),
    'opcache.jit' => ini_get('opcache.jit'), 'jit' => opcache_get_status(false)['jit'] ?? null,
    'factories' => $factories,
    'resolved' => $resolved,
], JSON_THROW_ON_ERROR);
