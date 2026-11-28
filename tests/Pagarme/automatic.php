<?php

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL 008: ' . get_class($exception) . ' em ' . basename($exception->getFile()) . ':' . $exception->getLine() . PHP_EOL);
    foreach ($exception->getTrace() as $frame) {
        if (isset($frame['file']) && str_contains($frame['file'], '/tests/Pagarme/')) {
            fwrite(STDERR, basename($frame['file']) . ':' . $frame['line'] . PHP_EOL);
        }
    }
    exit(1);
});

use App\Models\Client;
use App\Models\Invoice;
use App\Models\PaymentHash;
use App\Jobs\Cron\AutoBill;
use App\Jobs\Cron\AutoBillCron;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

function ensure008(bool $condition): void
{
    if (! $condition) {
        throw new RuntimeException('Story 008 assertion failed');
    }
}

$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
ensure008(config('pagarme.api_base_url') === 'http://pagarme-stub:8080/core/v5');
$ids = new class { use App\Utils\Traits\MakesHash; };
$client = isset($input['client']) ? Client::findOrFail($ids->decodePrimaryKey($input['client'])) : null;
$invoice = isset($input['invoice']) ? Invoice::findOrFail($ids->decodePrimaryKey($input['invoice'])) : null;
$failures = [];
$mails = [];
$deliveries = 0;
$skipped = [];
Event::listen(Illuminate\Log\Events\MessageLogged::class, function ($event) use (&$skipped) {
    if (str_starts_with($event->message, 'Auto bill skipped:')) {
        $skipped[] = $event->message;
    }
});
Event::listen(Illuminate\Mail\Events\MessageSent::class, function ($event) use (&$deliveries) {
    // These legacy assertions count client receipts; 009B separately checks administrator alerts.
    if (! str_starts_with($event->message->getSubject(), 'Pagar.me:')) { $deliveries++; }
});
Event::listen(App\Events\Invoice\InvoiceAutoBillFailed::class, function ($event) use (&$failures) {
    $failures[] = $event->notes;
});
Event::listen(Illuminate\Queue\Events\JobProcessed::class, function ($event) use (&$mails) {
    if ($event->job->resolveName() === App\Jobs\Mail\PaymentFailedMailer::class) {
        $mails[] = 'PaymentFailedMailer';
    }
});
if (isset($input['recurrence'])) {
    config(['pagarme.recurrence_enabled' => $input['recurrence']]);
}

switch ($input['action']) {
    case 'reconcile':
        ensure008(Illuminate\Support\Facades\Artisan::call('pagarme:reconcile', ['--company' => (string) $invoice->company_id, '--invoice' => $invoice->hashed_id]) === 0);
        break;
    case 'setup':
        ensure008($client->getSetting('use_credits_payment') === 'off' && $client->getSetting('use_unapplied_payment') === 'off');
        ensure008(config('pagarme.recurrence_enabled') === false);
        $gateway = App\Models\CompanyGateway::where('company_id', $client->company_id)->whereHas('gateway', fn ($q) => $q->where('id', 9001))->firstOrFail();
        $helper = new App\PaymentDrivers\Pagarme\CreditCard($gateway->driver($client));
        foreach (['card_AutoOther', 'card_AutoDefault'] as $cardId) {
            $card = App\PaymentDrivers\Pagarme\Payload::card(['id' => $cardId, 'brand' => 'Visa', 'last_four_digits' => '1111', 'exp_month' => 12, 'exp_year' => 2030]);
            $card['payment_meta']->origin_charge_id = 'ch_AutoOrigin';
            $client->unsetRelation('gateway_tokens');
            $helper->persistCard($card, 'cus_Auto008');
        }
        ensure008($client->gateway_tokens()->where('is_default', true)->sole()->token === 'card_AutoDefault');
        echo json_encode(['credits_off' => true, 'recurrence_default' => false]);
        exit;
    case 'recurring':
        // Keep PDF generation outside this gateway test; all billing jobs execute normally.
        Bus::fake([App\Jobs\Entity\EmailEntity::class]);
        $settings = $client->settings;
        $settings->auto_bill_date = $input['on_send'] ? 'on_send_date' : 'on_due_date';
        $settings->auto_email_invoice = true;
        $settings->payment_terms = 30;
        $client->settings = $settings;
        $client->save();
        $recurring = App\Factory\RecurringInvoiceFactory::create($client->company_id, $client->user_id);
        $recurring->client_id = $client->id;
        $recurring->auto_bill = 'always';
        $recurring->date = now()->format('Y-m-d');
        $recurring->next_send_date = now();
        $item = new App\DataMapper\InvoiceItem();
        $item->product_key = 'Story 008';
        $item->cost = 123.45;
        $item->quantity = 1;
        $recurring->line_items = [$item];
        $recurring->save();
        App\Jobs\RecurringInvoice\SendRecurring::dispatchSync($recurring, $client->company->db);
        $invoice = Invoice::where('recurring_id', $recurring->id)->sole();
        break;
    case 'due':
        $invoice->due_date = now()->format('Y-m-d');
        $invoice->auto_bill_enabled = true;
        $invoice->saveQuietly();
        break;
    case 'disable':
        $invoice->auto_bill_enabled = false;
        $invoice->saveQuietly();
        break;
    case 'cron':
        (new AutoBillCron())->handle();
        break;
    case 'job':
        AutoBill::dispatchSync($invoice->id, $invoice->company->db);
        break;
    case 'setup-schedule':
        $scheduler = App\Factory\SchedulerFactory::create($invoice->company_id, $invoice->user_id);
        $scheduler->template = 'payment_schedule';
        $today = now()->subSeconds($invoice->company->timezone_offset());
        $scheduler->parameters = ['invoice_id' => $invoice->hashed_id, 'auto_bill' => true, 'schedule' => [
            ['date' => $today->format('Y-m-d'), 'is_amount' => true, 'amount' => (float) $invoice->partial],
            ['date' => $today->copy()->addDay()->format('Y-m-d'), 'is_amount' => true, 'amount' => 100 - $invoice->partial],
        ]];
        $scheduler->save();
        $invoice->partial = 0;
        $invoice->saveQuietly();
        break;
    case 'schedule':
        App\Models\Scheduler::where('company_id', $invoice->company_id)
            ->where('parameters->invoice_id', $invoice->hashed_id)->sole()->service()->runTask();
        break;
    case 'prepare':
        // Pause the native job after persisting its intent, before entering the driver.
        $prepared = false;
        PaymentHash::created(function () use (&$prepared) {
            $prepared = true;
            throw new RuntimeException('Story 008: intenção preparada para escalonamento determinístico.');
        });
        AutoBill::dispatchSync($invoice->id, $invoice->company->db);
        ensure008($prepared);
        break;
    case 'late-hash':
        // Suspend the native job after calculating the amount, before INSERTing its hash.
        PaymentHash::creating(function (PaymentHash $hash) {
            if (Fiber::getCurrent()) {
                Fiber::suspend($hash);
            }
        });
        $late = new Fiber(fn () => AutoBill::dispatchSync($invoice->id, $invoice->company->db));
        $intent = $late->start();
        $partial = (float) $invoice->partial;
        ensure008($late->isSuspended() && ! $intent->exists && (float) $intent->invoices()[0]->amount === $partial);
        ensure008(! PaymentHash::where('fee_invoice_id', $invoice->id)->exists());
        ensure008($invoice->fresh()->auto_bill_tries === 1);
        AutoBill::dispatchSync($invoice->id, $invoice->company->db);
        ensure008($invoice->fresh()->auto_bill_tries === 1 && count($skipped) === 1);
        ensure008((float) $invoice->fresh()->partial === $partial && (float) $invoice->fresh()->balance === 100.0);
        ensure008(! PaymentHash::where('fee_invoice_id', $invoice->id)->exists() && ! $invoice->payments()->exists());
        $late->resume();
        ensure008($late->isTerminated() && $intent->exists && ! ($intent->fresh()->data->pagarme_invalidated ?? false));
        break;
    case 'busy':
        $lock = Illuminate\Support\Facades\Cache::store('redis')->lock("pagarme:invoice:{$invoice->company_id}:{$invoice->id}", 120);
        ensure008($lock->get());
        try {
            AutoBill::dispatchSync($invoice->id, $invoice->company->db, true);
            ensure008($invoice->fresh()->auto_bill_tries === 0 && count($skipped) === 1);
            ensure008(! PaymentHash::where('fee_invoice_id', $invoice->id)->exists());
            $service = $invoice->service();
            ensure008($service->autoBill() === $service && $invoice->fresh()->auto_bill_tries === 0);
            ensure008(count($skipped) === 2);
        } finally {
            $lock->release();
        }
        break;
    case 'late-portal-hash':
        auth()->guard('contact')->setUser($invoice->client->contacts()->firstOrFail());
        $gateway = $invoice->client->gateway_tokens()->where('is_default', true)->sole()->gateway;
        $request = Illuminate\Http\Request::create('/client/payments/process', 'POST', [
            'company_gateway_id' => $gateway->id, 'payment_method_id' => App\Models\GatewayType::CREDIT_CARD,
            'payable_invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => $invoice->partial]],
        ]);
        PaymentHash::creating(function (PaymentHash $hash) {
            if (Fiber::getCurrent()) {
                Fiber::suspend($hash);
            }
        });
        $late = new Fiber(fn () => (new App\Services\ClientPortal\InstantPayment($request))->run());
        $intent = $late->start();
        $partial = (float) $invoice->partial;
        ensure008($late->isSuspended() && ! $intent->exists && $intent->created_at === null);
        ensure008((float) $intent->invoices()[0]->amount === $partial);
        AutoBill::dispatchSync($invoice->id, $invoice->company->db);
        $payment = $invoice->payments()->sole();
        $paidAt = Illuminate\Support\Carbon::parse($payment->getRawOriginal('created_at'));
        ensure008((float) $payment->amount === $partial && (float) $invoice->fresh()->balance === 100 - $partial);
        // Let the real clock cross the second; the hash is actually INSERTed after the payment, without backdating.
        while (now()->timestamp <= $paidAt->timestamp) {
            usleep(50000);
        }
        $late->resume();
        ensure008($late->isTerminated() && $intent->exists && ! ($intent->fresh()->data->pagarme_invalidated ?? false));
        ensure008($intent->created_at->gt($paidAt) && $intent->created_at->diffInSeconds($paidAt, true) < 120);
        break;
    case 'stale-checkout':
        // Isolate the timestamp guard from invalidation, as with an intent INSERTed after the payment.
        $hash = PaymentHash::where('fee_invoice_id', $invoice->id)->where('hash', $input['hash'])->sole();
        $hash->created_at = now()->subMinute();
        $hash->withData('pagarme_invalidated', false);
        ensure008($invoice->payments()->where('payments.created_at', '>', $hash->created_at)->exists());
        break;
    case 'same-second-checkout':
    case 'fresh-checkout':
    case 'window-checkout':
        $hash = PaymentHash::where('fee_invoice_id', $invoice->id)->where('hash', $input['hash'])->sole();
        $payment = $invoice->payments()->latest('payments.created_at')->firstOrFail();
        $hash->created_at = Illuminate\Support\Carbon::parse($payment->getRawOriginal('created_at'))->startOfSecond();
        $payment->created_at = $hash->created_at->copy()->addMicrosecond();
        $payment->saveQuietly();
        if ($input['action'] === 'fresh-checkout') {
            $hash->created_at = $hash->created_at->copy()->addSeconds(121);
        } elseif ($input['action'] === 'window-checkout') {
            $hash->created_at = $hash->created_at->copy()->addSeconds(120);
            $payment->created_at = $hash->created_at->copy()->subSeconds(120);
            $payment->saveQuietly();
        }
        $hash->save();
        ensure008(! ($hash->data->pagarme_invalidated ?? false));
        break;
    case 'delete-marker':
        // shortcut: admin deletion runs in CLI until the image's Carbon HTTP failure is fixed.
        $payment = $invoice->payments()->where('status_id', App\Models\Payment::STATUS_PENDING)->sole();
        if ($input['marker'] === 'admin') {
            app(App\Repositories\PaymentRepository::class)->delete($payment);
            ensure008(App\Models\Payment::withTrashed()->findOrFail($payment->id)->is_deleted);
        } elseif ($input['marker'] === 'payment') {
            $payment->is_deleted = true;
            $payment->saveQuietly();
        } else {
            ensure008($input['marker'] === 'pivot');
            $invoice->payments()->updateExistingPivot($payment->id, ['deleted_at' => now()]);
        }
        break;
    case 'resume':
        $hash = PaymentHash::where('fee_invoice_id', $invoice->id)->where('hash', $input['hash'])->sole();
        $token = $invoice->client->gateway_tokens()->where('is_default', true)->sole();
        try {
            $token->gateway->driver($invoice->client)->tokenBilling($token, $hash);
        } catch (App\Exceptions\PaymentFailed $exception) {
            $failures[] = $exception->getMessage();
        }
        break;
    case 'no-origin':
        $token = $client->gateway_tokens()->where('is_default', true)->sole();
        $meta = $token->meta;
        unset($meta->origin_charge_id);
        $token->meta = $meta;
        $token->save();
        break;
    case 'orphan':
        $hash = PaymentHash::where('fee_invoice_id', $invoice->id)->whereNotNull('data->pagarme_attempt')->firstOrFail();
        $hash->withData('pagarme_attempt', array_replace((array) $hash->data->pagarme_attempt, ['state' => 'in_progress']));
        break;
    case 'state':
        break;
    default:
        throw new RuntimeException('Unknown command');
}
$result = ['failures' => $failures, 'mails' => $mails, 'deliveries' => $deliveries, 'skipped' => $skipped];
if ($invoice) {
    $invoice->refresh();
    $skipMessage = "Auto bill skipped: invoice lock busy for company {$invoice->company_id}, invoice {$invoice->id}; no attempt consumed.";
    $skipLogs = 0;
    foreach (glob(storage_path('logs/*')) as $file) {
        if (is_file($file)) {
            $skipLogs += substr_count(file_get_contents($file), $skipMessage);
        }
    }
    $result += ['id' => $invoice->hashed_id, 'status' => $invoice->status_id, 'balance' => $invoice->balance, 'partial' => $invoice->partial,
        'skip_logs' => $skipLogs,
        'auto_bill' => $invoice->auto_bill_enabled, 'tries' => $invoice->auto_bill_tries,
        'payments' => $invoice->payments()->get()->map(fn ($payment) => ['status' => $payment->status_id,
            'is_deleted' => $payment->is_deleted, 'pivot_deleted_at' => $payment->pivot->deleted_at,
            'amount' => $payment->amount, 'reference' => $payment->transaction_reference, 'applied' => $payment->applied])->all(),
        'attempts' => PaymentHash::where('fee_invoice_id', $invoice->id)->get()->map(fn ($hash) =>
            ['hash' => $hash->hash, 'attempt' => $hash->data->pagarme_attempt ?? null, 'payment_id' => $hash->payment_id,
                'invalidated' => $hash->data->pagarme_invalidated ?? false, 'amount' => $hash->amount_with_fee()])->all(),
        'amount_rejections' => DB::table('system_logs')->where('type_id', 9001)->where('company_id', $invoice->company_id)
            ->where('log->operation', 'order_amount_exceeded')->count(),
        'logs' => DB::table('system_logs')->where('type_id', 9001)->where('log->invoice_id', $invoice->id)->orderBy('id')
            ->pluck('log')->map(fn ($log) => json_decode($log, true))->all(),
    ];
}
echo json_encode($result, JSON_THROW_ON_ERROR);
