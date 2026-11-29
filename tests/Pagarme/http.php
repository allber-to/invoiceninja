<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
// Test-only front controller selected by the disposable, network-isolated Nginx overlay.
define('LARAVEL_START', microtime(true));
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

$app->booted(function () {
    if (config('pagarme.api_base_url') !== 'http://pagarme-stub:8080/core/v5') {
        throw new RuntimeException('Stub required');
    }

    Event::listen(Illuminate\Queue\Events\JobProcessing::class, function ($event) {
        if ($event->job->resolveName() === App\Jobs\Util\WebhookHandler::class) {
            $levels = Cache::get('009:outgoing-levels', []);
            $levels[] = Illuminate\Support\Facades\DB::transactionLevel();
            Cache::put('009:outgoing-levels', $levels, 3600);
        }
    });
    Event::listen('eloquent.saving: App\\Models\\Paymentable', function ($pivot) {
        $key = '009:pause:' . $pivot->payment_id;
        if ($pivot->isDirty('refunded') && Cache::pull($key)) {
            Cache::put($key . ':entered', true, 30);
            $deadline = microtime(true) + 15;
            while (! Cache::pull($key . ':release')) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Test barrier timed out');
                }
                usleep(50000);
            }
        }
    });
    Event::listen('eloquent.saved: App\\Models\\Payment', function ($payment) {
        if (($payment->is_deleted || $payment->wasChanged('refunded')) && Cache::pull('009:rollback:' . $payment->id)) {
            throw new ArgumentCountError('Injected rollback after native deletion or refund');
        }
    });
});
$response = $kernel->handle($request = Illuminate\Http\Request::capture());
$response->send();
$kernel->terminate($request, $response);
