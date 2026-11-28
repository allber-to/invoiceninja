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
$ids = new class { use App\Utils\Traits\MakesHash; };
$invoice = App\Models\Invoice::findOrFail($ids->decodePrimaryKey($input['invoice']));
$hash = App\Models\PaymentHash::where('fee_invoice_id', $invoice->id)->latest('id')->firstOrFail();
$payment = $hash->payment;
switch ($input['action'] ?? 'state') {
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
$invoice->refresh();
$hash->refresh();
$payment = $hash->payment?->fresh();
$logs = App\Models\SystemLog::where('company_id', $invoice->company_id)->where('client_id', $invoice->client_id)->where('type_id', 9001)
    ->get()->map(fn ($log) => (array) $log->log)->filter(fn ($log) => ($log['payment_hash'] ?? null) === $hash->hash)->values();
echo json_encode([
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
