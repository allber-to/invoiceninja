#!/usr/bin/env python3
"""Contratos do build em containers descartáveis, sem banco ou rede."""
import os
from pathlib import Path
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[2]
DOCS = Path(os.environ.get('ALLBERTO_DOCS', '/Users/luizgustavoavila/orca/workspaces/allberto/stingaree'))
arch = sys.argv[1] if len(sys.argv) > 1 else 'arm64'
assert arch in ('arm64', 'amd64')
image = f'allberto-backend:010-{arch}'
verify = DOCS / 'deploy/easypanel/backend/verify.php'

with tempfile.TemporaryDirectory(prefix='010-verify-') as directory:
    temp = Path(directory)
    def run(label, target=None, source=None, failure=None):
        args = ['docker', 'run', '--rm', '--platform', 'linux/' + arch, '--network', 'none', '--entrypoint', 'php',
                '-v', f'{verify}:/tmp/verify.php:ro']
        if target and source is not None:
            fixture = temp / 'fixture.php'
            fixture.write_text(source)
            args += ['-v', f'{fixture}:/var/www/html/{target}:ro']
        command = [image, '/tmp/verify.php']
        if target and source is None:
            args[args.index('--entrypoint') + 1] = 'sh'
            command = [image, '-c', 'rm /var/www/html/' + target + ' && exec php /tmp/verify.php']
        result = subprocess.run(args + command, capture_output=True, text=True)
        if failure:
            assert result.returncode != 0 and failure in result.stderr, label + ': falha esperada ausente'
        else:
            assert result.returncode == 0, 'Verificador positivo falhou'
        print(f'PASS {arch} verify: {label}; exit={result.returncode}', flush=True)
    run('imagem íntegra')
    gateway = 'app/Models/Gateway.php'
    source = (ROOT / gateway).read_text()
    start = source.index('            case 9001:')
    end = source.index('//Pagar.me', start) + len('//Pagar.me')
    run('Gateway sem 9001', gateway, source[:start] + source[end:], 'gateway 9001 tem métodos')
    kernel = 'app/Console/Kernel.php'
    source = (ROOT / kernel).read_text()
    line = next(line for line in source.splitlines(keepends=True) if "command('pagarme:reconcile')" in line)
    run('agendamento removido', kernel, source.replace(line, ''), 'pagarme:reconcile horário')
    run('agendamento comentado', kernel, source.replace(line, '// ' + line), 'pagarme:reconcile horário')
    invoice = 'app/Services/Invoice/InvoiceService.php'
    source = (ROOT / invoice).read_text()
    lock = 'InvoiceLock::run($this->invoice->company_id, $this->invoice->id, function () {'
    run('refresh antes da trava', invoice, source.replace(lock, '$this->invoice->refresh(); ' + lock), 'autoBill trava')
    start = source.index('    public function autoBill()')
    end = source.index('    public function markViewed()', start)
    old_method = source[start:end]
    unlocked = '    public function autoBill() { $this->invoice->refresh(); (new AutoBillInvoice($this->invoice, $this->invoice->company->db))->run(); return $this; }\n'
    run('trava removida, original em comentário', invoice, source[:start] + unlocked.replace('{ ', '{ /*' + old_method + '*/ ', 1) + source[end:], 'autoBill trava')
    resolver = 'app/Services/Payment/PaymentApplicationDateResolver.php'
    run('assinatura resolve alterada', resolver, (ROOT / resolver).read_text().replace('?Paymentable $paymentable', 'Paymentable $paymentable'), 'PaymentApplicationDateResolver::resolve compatível')
    run('assinatura resolveTimestamp alterada', resolver, (ROOT / resolver).read_text().replace('mixed $created_at', 'string $created_at'), 'resolveTimestamp compatível')
    run('arquivo do driver ausente', 'app/PaymentDrivers/PagarmePaymentDriver.php', None, 'driver Pagar.me carregável')
    command = 'app/Console/Commands/PagarmeEnsureGateway.php'
    run('ensure-gateway não registrado', command, (ROOT / command).read_text().replace("'pagarme:ensure-gateway'", "'pagarme:unregistered'"), 'pagarme:ensure-gateway registrado')
