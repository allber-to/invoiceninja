<?php

namespace App\Console\Commands;

use App\Libraries\MultiDB;
use App\Models\CompanyGateway;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\PaymentDrivers\Pagarme\InvoiceLock;
use App\PaymentDrivers\Pagarme\Reconcile;
use App\Utils\Traits\MakesHash;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PagarmeReconcile extends Command
{
    use MakesHash;

    protected $signature = 'pagarme:reconcile {--company= : ID numérico da empresa} {--invoice= : ID público da fatura} {--hash= : Referência da tentativa} {--charge= : Charge conferida no painel}';
    protected $description = 'Concilia tentativas Pagar.me e alerta administradores; nunca inicia cobrança ou estorno remoto.';

    public function handle(): int
    {
        if (($this->option('invoice') && ! $this->option('company'))
            || ($this->option('company') && ! ctype_digit($this->option('company')))) {
            $this->error('Use --company=ID numérico e, opcionalmente, --invoice=ID público.');
            return self::FAILURE;
        }
        if (($this->option('charge') || $this->option('hash'))
            && (! $this->option('invoice') || ! preg_match('/^[a-zA-Z0-9]{1,64}$/D', $this->option('hash') ?? '')
                || ! preg_match('/^ch_[a-zA-Z0-9]{1,32}$/D', $this->option('charge') ?? ''))) {
            $this->error('Resolução manual exige --company, --invoice, --hash e --charge válidos.');
            return self::FAILURE;
        }
        $invoiceId = $this->option('invoice') ? $this->decodePrimaryKey($this->option('invoice')) : null;
        if ($this->option('invoice') && ! $invoiceId) {
            $this->error('Fatura inválida.');
            return self::FAILURE;
        }
        $lock = Cache::store('redis')->lock('pagarme:reconcile', 3000);
        if (! $lock->get()) {
            $this->warn('Conciliação já em andamento.');
            return self::FAILURE;
        }
        $failures = 0;
        $found = false;
        $originalDb = DB::getDefaultConnection();
        try {
            foreach (config('ninja.db.multi_db_enabled') ? MultiDB::$dbs : [$originalDb] as $db) {
                MultiDB::setDb($db);
                foreach (CompanyGateway::whereHas('gateway', fn ($q) => $q->where('id', 9001))->where('is_deleted', false)
                    ->whereHas('company', fn ($q) => $q->where('is_disabled', false))
                    ->when($this->option('company'), fn ($q) => $q->where('company_id', $this->option('company')))->cursor() as $gateway) {
                    MultiDB::setDb($gateway->company->db);
                    \App\PaymentDrivers\Pagarme\Alerts::retry($gateway->driver());
                    $hashes = PaymentHash::where('data->pagarme_gateway_id', $gateway->id)
                        ->whereHas('fee_invoice', fn ($q) => $q->where('company_id', $gateway->company_id))
                        ->when($invoiceId, fn ($q) => $q->where(fn ($q) => $q->where('fee_invoice_id', $invoiceId)
                            ->orWhereJsonContains('data->pagarme_attempt->invoice_ids', $invoiceId)))
                        ->when($this->option('hash'), fn ($q) => $q->where('hash', $this->option('hash')))
                        ->where(function ($q) {
                            if ($this->option('charge')) {
                                return;
                            }
                            $q->whereIn('data->pagarme_attempt->state', ['uncertain', 'in_progress'])
                                ->orWhereNotNull('data->pagarme_refund')
                                ->orWhereHas('payment', fn ($q) => $q->where('status_id', Payment::STATUS_PENDING))
                                ->orWhere(fn ($q) => $q->where(fn ($q) => $q->whereNull('data->pagarme_remote_released')->orWhere('data->pagarme_remote_released', false))->whereHas('payment', fn ($q) =>
                                    $q->where('is_deleted', true)->orWhereNotNull('deleted_at')
                                        ->orWhereHas('paymentables', fn ($q) => $q->withTrashed()->whereNotNull('deleted_at'))));
                        });
                    foreach ($hashes->lazyById(100) as $hash) {
                        $found = true;
                        $driver = $gateway->driver($hash->fee_invoice->client);
                        try {
                            (new Reconcile($driver))->run($hash, $this->option('charge'));
                            $this->line('Fatura ' . $hash->fee_invoice->hashed_id . ': ' . ($hash->refresh()->data->pagarme_attempt->state ?? 'consultada') . '. Consulte os alertas 9001.');
                        } catch (LockTimeoutException) {
                            $this->line('Fatura ocupada; a próxima execução tentará novamente.');
                        } catch (\Throwable $exception) {
                            $failures++;
                            $driver->logFailure('reconcile', (int) $exception->getCode(), $exception);
                            $this->error('Conciliação não concluída; fatura preservada. Consulte o log 9001.');
                        }
                    }
                    if ($this->option('charge')) {
                        continue;
                    }
                    $invoices = Invoice::where('company_id', $gateway->company_id)->where('is_deleted', false)
                        ->whereIn('status_id', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL])->where('balance', '>', 0)
                        ->when($invoiceId, fn ($q) => $q->whereKey($invoiceId))
                        ->where(fn ($q) => $q->where(fn ($q) => $q->whereNotNull('recurring_id')->where('auto_bill_enabled', false))
                            ->orWhere(fn ($q) => $q->where('auto_bill_enabled', true)
                                ->where(fn ($q) => $q->where('auto_bill_tries', '>=', 3)->orWhere('balance', '<', 1))));
                    foreach ($invoices->lazyById(100) as $invoice) {
                        $found = true;
                        try {
                            InvoiceLock::run($gateway->company_id, $invoice->id, function () use ($invoice, $gateway) {
                                $invoice->refresh();
                                if (! $invoice->isPayable()) {
                                    return;
                                }
                                $driver = $gateway->driver($invoice->client);
                                if ($invoice->recurring_id && ! $invoice->auto_bill_enabled) {
                                    $driver->alert('recurring_auto_bill_disabled', invoice: $invoice);
                                }
                                if ($invoice->auto_bill_enabled && $invoice->auto_bill_tries >= 3) {
                                    $driver->alert('auto_bill_exhausted', invoice: $invoice);
                                }
                                $cents = (int) round($invoice->balance * 100);
                                if ($invoice->auto_bill_enabled && $cents > 0 && $cents < 100) {
                                    $driver->alert('auto_bill_small_balance', invoice: $invoice);
                                }
                            }, waitSeconds: 0);
                        } catch (LockTimeoutException) {
                            $this->line('Fatura ocupada; alertas adiados.');
                        }
                    }
                }
            }
        } finally {
            MultiDB::setDb($originalDb);
            $lock->release();
        }
        if ($invoiceId && ! $found) {
            if ($this->option('charge')) {
                return self::FAILURE;
            }
            $this->line('Nenhuma pendência Pagar.me encontrada para essa empresa e fatura.');
        }
        return $failures ? self::FAILURE : self::SUCCESS;
    }
}
