<?php

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(function (Throwable $exception): void {
    fwrite(STDERR, 'FAIL 009A: ' . get_class($exception) . ' em ' . basename($exception->getFile()) . ':' . $exception->getLine() . PHP_EOL);
    exit(1);
});
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (config('pagarme.api_base_url') !== 'http://pagarme-stub:8080/core/v5') {
    throw new RuntimeException('Stub required');
}
config(['broadcasting.default' => 'null']);
$ids = new class { use App\Utils\Traits\MakesHash; };
$invoice = App\Models\Invoice::findOrFail($ids->decodePrimaryKey($input['invoice']));
App\Libraries\MultiDB::setDb($invoice->company->db);
if (($input['action'] ?? '') === 'seed') {
    $gateway = App\Models\CompanyGateway::whereHas('gateway', fn ($q) => $q->where('id', 9001))->firstOrFail();
    $driver = $gateway->driver($invoice->client);
    $helper = new App\PaymentDrivers\Pagarme\CreditCard($driver);
    $customer = $helper->customerId($helper->customerData());
    $amount = $input['amount'];
    $hash = App\Models\PaymentHash::create([
        'hash' => Illuminate\Support\Str::random(32), 'fee_total' => 0, 'fee_invoice_id' => $invoice->id,
        'data' => ['invoices' => [['invoice_id' => $invoice->hashed_id, 'amount' => $amount]], 'amount_with_fee' => $amount,
            'pagarme_currency' => 'BRL', 'pagarme_gateway_id' => $gateway->id,
            'pagarme_attempt' => ['state' => 'in_progress', 'customer_id' => $customer]],
    ]);
    $driver->setPaymentHash($hash);
    App\PaymentDrivers\Pagarme\InvoiceLock::run($invoice->company_id, $invoice->id, function () use ($driver, $hash, $customer) {
        $order = App\PaymentDrivers\Pagarme\Payload::order($hash, $customer, ['card_id' => 'card_Fixture009'], 'ALLBERTO', offSession: true);
        (new App\PaymentDrivers\Pagarme\OrderPayment($driver))->record($driver->api()->createOrder($order), $customer);
    });
}
$hash = App\Models\PaymentHash::where('fee_invoice_id', $invoice->id)
    ->when(isset($input['hash']), fn ($q) => $q->where('hash', $input['hash']))->latest('id')->firstOrFail();
$payment = $hash->payment;
switch ($input['action'] ?? 'state') {
    case 'pause':
    case 'rollback':
    case 'release':
        $key = $input['action'] === 'release' ? "009:pause:{$payment->id}:release" : "009:{$input['action']}:{$payment->id}";
        Illuminate\Support\Facades\Cache::put($key, true, 60);
        break;
    case 'cash-event':
        (new App\Listeners\Invoice\InvoiceTransactionEventEntryCash)->runForPaymentables($invoice, $payment->paymentables);
        break;
    case 'remove-cash-event':
        App\Models\TransactionEvent::where('payment_id', $payment->id)->delete();
        break;
    case 'subscribe':
        foreach ([12, 31, 32] as $event) {
            (new App\Models\Webhook)->forceFill(['company_id' => $invoice->company_id, 'user_id' => $invoice->user_id,
                'event_id' => $event, 'target_url' => 'http://pagarme-stub:8080/__outgoing', 'rest_method' => 'post',
                'format' => 'JSON', 'headers' => [], 'is_deleted' => false])->save();
        }
        break;
    case 'attempt':
        $hash->withData('pagarme_attempt', array_replace((array) ($hash->data->pagarme_attempt ?? []), ['state' => $input['state']]));
        break;
    case 'refund-gap':
        $payment->company_gateway->driver($payment->client)->refund($payment, 10);
        break;
    case 'finish-gap':
        $payment->service()->refundPayment(['amount' => 10, 'invoices' => [['invoice_id' => $invoice->id, 'amount' => 10]],
            'date' => now()->toDateString(), 'gateway_refund' => false, 'email_receipt' => false]);
        break;
}
$app->terminate();
$invoice->refresh();
$hash->refresh();
$payment = $hash->payment?->fresh();
$logs = App\Models\SystemLog::where('company_id', $invoice->company_id)->where('client_id', $invoice->client_id)->where('type_id', 9001)
    ->get()->map(fn ($log) => (array) $log->log)->filter(fn ($log) => ($log['payment_hash'] ?? null) === $hash->hash)->values();
echo json_encode([
    'outgoing_levels' => Illuminate\Support\Facades\Cache::get('009:outgoing-levels', []),
    'paused' => (bool) Illuminate\Support\Facades\Cache::get('009:pause:' . $payment?->id . ':entered'),
    'paid_to_date' => (float) $invoice->paid_to_date,
    'client_balance' => (float) $invoice->client->balance, 'client_paid' => (float) $invoice->client->paid_to_date,
    'applications' => App\Models\Paymentable::where('paymentable_id', $invoice->id)->where('paymentable_type', 'invoices')->get(['amount', 'refunded'])->toArray(),
    'cash_events' => App\Models\TransactionEvent::where('payment_id', $payment?->id)->count(),
    'company_key' => $invoice->company->company_key,
    'gateway_id' => App\Models\CompanyGateway::findOrFail($hash->data->pagarme_gateway_id)->hashed_id,
    'balance' => (float) $invoice->balance, 'status' => $invoice->status_id, 'auto_bill' => (bool) $invoice->auto_bill_enabled,
    'hash' => $hash->hash, 'attempt' => $hash->data->pagarme_attempt ?? null,
    'refund_intent' => $hash->data->pagarme_refund ?? null,
    'payment' => $payment ? ['id' => $payment->hashed_id, 'status' => $payment->status_id, 'deleted' => $payment->is_deleted,
        'refunded' => (float) $payment->refunded, 'amount' => (float) $payment->amount, 'reference' => $payment->transaction_reference,
        'refund_meta' => $payment->refund_meta] : null,
    'payment_count' => App\Models\Payment::withTrashed()->where('idempotency_key', $hash->hash)->count(), 'logs' => $logs,
    'failures' => App\Models\SystemLog::where('client_id', $invoice->client_id)->where('type_id', 9001)->latest('id')->limit(3)->get()
        ->map(fn ($log) => array_intersect_key((array) $log->log, array_flip(['operation', 'http_status', 'exception_type', 'exception_file', 'exception_line']))),
]);
