<?php

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'FAIL 009B: ' . $e::class . ' em ' . basename($e->getFile()) . ':' . $e->getLine() . PHP_EOL);
    foreach ($e->getTrace() as $frame) {
        fwrite(STDERR, basename($frame['file'] ?? '') . ':' . ($frame['line'] ?? '') . ' ' . ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '') . PHP_EOL);
    }
    exit(1);
});
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\Models\SystemLog;
use App\PaymentDrivers\Pagarme\ApplicationDateResolver;
use App\PaymentDrivers\Pagarme\InvoiceLock;
use App\PaymentDrivers\Pagarme\OrderPayment;
use App\PaymentDrivers\Pagarme\Payload;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

$input = json_decode(isset($argv[1]) ? base64_decode($argv[1]) : stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
assert(config('pagarme.api_base_url') === 'http://pagarme-stub:8080/core/v5');
config(['broadcasting.default' => 'null']);
if (isset($input['clock'])) {
    Illuminate\Support\Carbon::setTestNow($input['clock']);
}
$ids = new class { use App\Utils\Traits\MakesHash; };
$invoice = Invoice::findOrFail($ids->decodePrimaryKey($input['invoice']));
App\Libraries\MultiDB::setDb($invoice->company->db);
$gateway = App\Models\CompanyGateway::where('company_id', $invoice->company_id)->whereHas('gateway', fn ($q) => $q->where('id', 9001))->firstOrFail();
$driver = $gateway->driver($invoice->client);
$mails = [];
Event::listen(Illuminate\Mail\Events\MessageSent::class, function ($event) use (&$mails) {
    $mails[] = ['subject' => $event->message->getSubject(), 'to' => array_map(fn ($a) => $a->getAddress(), $event->message->getTo())];
});
$action = $input['action'] ?? 'state';
if ($action === 'seed') {
    $helper = new App\PaymentDrivers\Pagarme\CreditCard($driver);
    $customer = $helper->customerId($helper->customerData());
    $hash = PaymentHash::create(['hash' => Illuminate\Support\Str::random(32), 'fee_invoice_id' => $invoice->id, 'fee_total' => 0,
        'created_at' => now()->subMinutes($input['age'] ?? 31),
        'data' => ['invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => $invoice->balance]],
            'amount_with_fee' => $invoice->balance, 'pagarme_gateway_id' => $gateway->id, 'pagarme_currency' => 'BRL']]);
    $attempt = ['state' => $input['state'] ?? 'uncertain', 'customer_id' => $customer, 'invoice_ids' => [$invoice->id], 'reference' => $hash->hash];
    if (! ($input['no_started'] ?? false)) {
        $attempt['started_at'] = now()->subMinutes($input['attempt_age'] ?? $input['age'] ?? 31)->toIso8601String();
    }
    $hash->withData('pagarme_attempt', $attempt);
    $driver->setPaymentHash($hash);
    if (! ($input['absent'] ?? false)) {
        $order = Payload::order($hash, $customer, ['card_id' => 'card_Story009B'], 'ALLBERTO', offSession: true);
        $response = $driver->api()->createOrder($order);
        $charge = $response['charges'][0]['id'];
        if ($input['record'] ?? false) {
            InvoiceLock::run($invoice->company_id, $invoice->id, fn () => (new OrderPayment($driver))->record($response, $customer));
        } elseif ($input['known'] ?? false) {
            $hash->withData('pagarme_attempt', $attempt + ['charge_id' => $charge]);
        }
    }
    if (! $invoice->client->gateway_tokens()->where('company_gateway_id', $gateway->id)->exists()) {
        $helper->persistCard(['token' => 'card_Story009B', 'payment_method_id' => 1, 'payment_meta' => (object) ['brand' => 'Visa', 'last4' => '1111', 'exp_month' => 12, 'exp_year' => 2030]], $customer);
    }
} else {
    $hash = PaymentHash::where('fee_invoice_id', $invoice->id)->when(isset($input['hash']), fn ($q) => $q->where('hash', $input['hash']))->latest('id')->first();
}
if ($action === 'mutate') {
    if (isset($input['invoice_fields'])) {
        $fields = $input['invoice_fields'];
        if (isset($fields['recurring'])) {
            $recurring = App\Factory\RecurringInvoiceFactory::create($invoice->company_id, $invoice->user_id);
            $recurring->client_id = $invoice->client_id; $recurring->save();
            $fields['recurring_id'] = $recurring->id; unset($fields['recurring']);
        }
        $invoice->forceFill($fields)->saveQuietly();
    }
    if (isset($input['attempt_state'])) {
        $hash->withData('pagarme_attempt', array_replace((array) $hash->data->pagarme_attempt, ['state' => $input['attempt_state']]));
    }
    if (isset($input['age'])) {
        $hash->created_at = now()->subMinutes($input['age']);
        $hash->save();
    }
    if (isset($input['attempt_age'])) {
        $hash->withData('pagarme_attempt', array_replace((array) $hash->data->pagarme_attempt, ['started_at' => now()->subMinutes($input['attempt_age'])->toIso8601String()]));
    }
    if (isset($input['intent'])) {
        $intent = $input['intent'];
        $key = hash('sha256', "pagarme:refund:{$gateway->id}:{$hash->payment->transaction_reference}:{$intent['before']}:{$intent['target']}");
        $hash->withData('pagarme_refund', $intent + ['key' => $key, 'created_at' => now()->subMinutes(31)->toIso8601String()]);
    }
    if (isset($input['local_refund'])) {
        $restore = ApplicationDateResolver::install();
        try {
            $hash->payment->service()->refundPayment(['amount' => $input['local_refund'],
                'invoices' => [['invoice_id' => $invoice->id, 'amount' => $input['local_refund']]],
                'date' => now()->toDateString(), 'gateway_refund' => false, 'email_receipt' => false]);
        } finally { $restore(); }
    }
    if ($input['delete'] ?? false) {
        $restore = ApplicationDateResolver::install();
        try { $hash->payment->service()->deletePayment(); } finally { $restore(); }
    }
}
if ($action === 'run') {
    Event::listen(Illuminate\Mail\Events\MessageSending::class, function ($event) use ($invoice) {
        if (! str_starts_with($event->message->getSubject(), 'Pagar.me:')) { return; }
        $lock = Cache::store('redis')->lock("pagarme:invoice:{$invoice->company_id}:{$invoice->id}", 120);
        assert($lock->get(), 'Mail sent while invoice lock held');
        $lock->release();
    });
    if ($input['fail_mail'] ?? false) {
        Event::listen(Illuminate\Mail\Events\MessageSending::class, function ($event) {
            if (str_starts_with($event->message->getSubject(), 'Pagar.me:')) { throw new RuntimeException('009B injected mail failure'); }
        });
    }
    if ($input['fail_reversal'] ?? false) {
        Payment::saved(function ($payment) {
            if ($payment->is_deleted) { throw new ArgumentCountError('009B injected rollback'); }
        });
    }
    if ($input['fail_refund'] ?? false) {
        Payment::saved(function ($payment) {
            if ($payment->wasChanged('refunded')) { throw new RuntimeException('009B injected refund rollback'); }
        });
    }
    if ($input['pause'] ?? false) {
        Event::listen('eloquent.created: ' . Payment::class, function () use ($invoice) {
            Cache::put('009b:paused:' . $invoice->id, getmypid(), 120);
            $deadline = microtime(true) + 20;
            while (! Cache::get('009b:release:' . $invoice->id) && microtime(true) < $deadline) { usleep(100000); }
        });
    }
    $beforeResolver = app(App\Services\Payment\PaymentApplicationDateResolver::class);
    app()->instance(App\Services\Payment\PaymentApplicationDateResolver::class, $beforeResolver);
    $exit = Artisan::call('pagarme:reconcile', ['--company' => (string) $invoice->company_id, '--invoice' => $invoice->hashed_id] + (isset($input['charge']) ? ['--hash' => $input['hash'], '--charge' => $input['charge']] : []));
    $output = Artisan::output();
    assert($beforeResolver === app(App\Services\Payment\PaymentApplicationDateResolver::class));
}
if ($action === 'scheduled') {
    $schedule = app(Illuminate\Console\Scheduling\Schedule::class);
    $scheduled = collect($schedule->events())
        ->first(fn ($event) => str_contains($event->command ?? '', 'pagarme:reconcile'));
    assert($scheduled->expiresAt === 50 && $scheduled->onOneServer);
    $mutex = $scheduled->mutexName();
    $scheduled->createMutexNameUsing($mutex);
    $worker = array_replace($input, ['action' => 'run']);
    $scheduled->command = PHP_BINARY . ' -d zend.assertions=1 -d assert.exception=1 ' . __FILE__ . ' ' . escapeshellarg(base64_encode(json_encode($worker)));
    Cache::put('009b:scheduler:' . $invoice->id, getmypid(), 120);
    Cache::put('009b:mutex:' . $invoice->id, $mutex, 120);
    (new ReflectionProperty($schedule, 'events'))->setValue($schedule, [$scheduled]);
    $hour = now()->startOfHour();
    Illuminate\Support\Carbon::setTestNow(($input['pause'] ?? false) ? $hour : $hour->addHour());
    Artisan::call('schedule:run');
    exit;
}
if ($action === 'kill-scheduled') {
    foreach (['scheduler', 'paused'] as $process) {
        $pid = (int) Cache::get('009b:' . $process . ':' . $invoice->id);
        assert($pid > 1);
        assert(str_contains(file_get_contents("/proc/{$pid}/cmdline"), 'tests/Pagarme/reconcile.php'));
        assert(posix_kill($pid, SIGKILL));
    }
    $store = Cache::store('redis')->getStore();
    $redis = $store->connection();
    $keys = [Cache::get('009b:mutex:' . $invoice->id), 'pagarme:reconcile', "pagarme:invoice:{$invoice->company_id}:{$invoice->id}"];
    $ttls = array_map(fn ($key) => $redis->ttl($store->getPrefix() . $key), $keys);
    assert($ttls[0] > 2900 && $ttls[0] <= 3000 && $ttls[1] > 2900 && $ttls[1] <= 3000 && $ttls[2] > 0 && $ttls[2] <= 120);
    $exit = Artisan::call('pagarme:reconcile', ['--company' => (string) $invoice->company_id, '--invoice' => $invoice->hashed_id]);
    assert($exit === 1);
    // Accelerate verified real Redis TTLs; never delete/force-release the orphaned locks.
    foreach ($keys as $key) { $redis->pexpire($store->getPrefix() . $key, 1200); }
}
if ($action === 'auto-bill') {
    App\Jobs\Cron\AutoBill::dispatchSync($invoice->id, $invoice->company->db);
    $hash = PaymentHash::where('fee_invoice_id', $invoice->id)->latest('id')->first();
}
if ($action === 'release') { Cache::put('009b:release:' . $invoice->id, true, 60); }
if ($action === 'guard') {
    try { InvoiceLock::run($invoice->company_id, $invoice->id, fn () => App\PaymentDrivers\Pagarme\Reconcile::guardDeleted($invoice)); $blocked = false; }
    catch (App\Exceptions\PaymentFailed) { $blocked = true; }
}
if ($action === 'members') {
    foreach (['admin' => true, 'staff' => false, 'removed' => true] as $role => $admin) {
        $user = $invoice->company->owner()->replicate();
        $user->email = "009b-{$role}@example.test"; $user->saveQuietly();
        $member = $invoice->company->company_users()->first()->replicate();
        $member->user_id = $user->id; $member->is_owner = false; $member->is_admin = $admin;
        $member->deleted_at = $role === 'removed' ? now() : null; $member->save();
    }
}
if ($action === 'auth') {
    try { $driver->api()->getCharge($hash->payment->transaction_reference); } catch (App\PaymentDrivers\Pagarme\ApiException) {}
}
if ($action === 'overlap') {
    $lock = Cache::store('redis')->lock('pagarme:reconcile', 60); $lock->get();
    try { $exit = Artisan::call('pagarme:reconcile'); $output = Artisan::output(); } finally { $lock->release(); }
}
$invoice->refresh();
$hash?->refresh();
$payment = $hash?->payment;
$logs = SystemLog::where('company_id', $invoice->company_id)->where('type_id', 9001)->get()->map(fn ($log) => (array) $log->log)
    ->filter(fn ($log) => ($log['invoice_id'] ?? null) === $invoice->id)->values();
$mailLog = '';
foreach (glob(storage_path('logs/*')) as $file) { if (is_file($file)) { $mailLog .= file_get_contents($file); } }
$diagnostic = [];
if ($action === 'diagnostic') {
    $lastError = strrpos($mailLog, '.ERROR:');
    $errorLog = $lastError === false ? '' : substr($mailLog, $lastError);
    if (preg_match('/\\[object\\] \(([A-Za-z\\\\]+)\(code: (-?[0-9]+)\):.*? at ([^\s:]+\.php):([0-9]+)/', $errorLog, $error)) {
        $diagnostic['exception'] = $error[1];
        $diagnostic['source'] = basename($error[3]) . ':' . $error[4];
    }
    preg_match_all('/#[0-9]+ ([^\s]+\.php)\(([0-9]+)\)/', $errorLog, $frames, PREG_SET_ORDER);
    $diagnostic['frames'] = array_map(fn ($frame) => basename($frame[1]) . ':' . $frame[2], array_slice($frames, 0, 15));
}
$companyAlerts = SystemLog::where('company_id', $invoice->company_id)->where('type_id', 9001)->whereNotNull('log->pagarme_alert_key')->get()->map(fn ($l) => (array) $l->log);
$mailEvidence = $companyAlerts->pluck('operation')->unique()->mapWithKeys(fn ($op) => [$op => str_contains($mailLog, 'Subject: Pagar.me: ' . $op)]);
$authLogs = SystemLog::where('company_id', $invoice->company_id)->where('log->operation', 'credentials_rejected')->count();
// Diagnostic only: the approved 009A workaround bypasses this broken factory in the pinned runtime.
try {
    $timestampProbe = Carbon\CarbonImmutable::createFromTimestamp(1795881600)->format('Y-m-d');
} catch (ArgumentCountError) {
    $timestampProbe = 'ArgumentCountError';
}
echo json_encode(['exit' => $exit ?? null, 'output' => $output ?? '', 'company' => $invoice->company_id,
    'invoice_number' => $invoice->id, 'balance' => (float) $invoice->balance, 'paid' => (float) $invoice->paid_to_date,
    'started_at' => $hash?->data->pagarme_attempt->started_at ?? null, 'auto_bill' => $invoice->auto_bill_enabled, 'tries' => $invoice->auto_bill_tries,
    'state' => $hash?->data->pagarme_attempt->state ?? null, 'hash' => $hash?->hash, 'charge' => $charge ?? $payment?->transaction_reference,
    'released' => $hash?->data->pagarme_remote_released ?? false, 'intent' => $hash?->data->pagarme_refund ?? null,
    'payment' => $payment ? ['status' => $payment->status_id, 'deleted' => $payment->is_deleted, 'refunded' => (float) $payment->refunded, 'refund_meta' => $payment->refund_meta] : null,
    'client_balance' => (float) $invoice->client->balance, 'client_paid' => (float) $invoice->client->paid_to_date,
    'applications' => $payment?->paymentables()->get(['amount', 'refunded'])->toArray(),
    'cash_events' => App\Models\TransactionEvent::where('payment_id', $payment?->id)->count(),
    'count' => $hash ? Payment::withTrashed()->where('idempotency_key', $hash->hash)->count() : 0,
    'diagnostic' => $diagnostic, 'mail_counts' => $companyAlerts->pluck('operation')->unique()->mapWithKeys(fn ($op) => [$op => substr_count($mailLog, 'Subject: Pagar.me: ' . $op)]),
    'logs' => $logs, 'company_alerts' => $companyAlerts, 'mail_log' => $mailEvidence, 'auth_logs' => $authLogs, 'mails' => $mails, 'mailer' => config('mail.default'), 'blocked' => $blocked ?? null,
    'ttls' => $ttls ?? null, 'paused' => (bool) Cache::get('009b:paused:' . $invoice->id),
    'timestamp' => $timestampProbe,
]);
$app->terminate();
