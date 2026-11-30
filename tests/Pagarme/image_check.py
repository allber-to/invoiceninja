#!/usr/bin/env python3
"""Ciclo local de imagem: volume oficial existente, reinício, reversão e banco novo."""
import base64
import json
import os
from pathlib import Path
import secrets
import statistics
import subprocess
import sys
import tempfile
import time
import urllib.request
import uuid

ROOT = Path(__file__).resolve().parents[2]
DOCS = Path(os.environ.get('ALLBERTO_DOCS', '/Users/luizgustavoavila/orca/workspaces/allberto/stingaree'))
OFFICIAL = 'invoiceninja/invoiceninja-debian@sha256:05efd0913eb0d72d0246ec96d6cb6adf5ac3d3e59b9b91514b9f64b892f21c92'
DOCKER = ['docker']
arch = sys.argv[1]
assert arch in ('arm64', 'amd64')
assert set(sys.argv[2:]) <= {'--runtime-only', '--benchmark'}
runtime_only = '--runtime-only' in sys.argv[2:]
benchmark = '--benchmark' in sys.argv[2:]
assert not benchmark or (arch == 'arm64' and not runtime_only)
image = f'allberto-backend:010-{arch}'
project = f'allberto-image-010-{arch}'
port = 8017 if arch == 'arm64' else 8018
base = f'http://127.0.0.1:{port}'


def run(args, **kwargs):
    result = subprocess.run(args, text=True, capture_output=True, **kwargs)
    if result.returncode:
        # Não ecoar argumentos, ambiente, corpos de API ou logs de inicialização.
        raise RuntimeError(f'Comando local falhou (exit {result.returncode}); saída não publicada')
    return result.stdout


assert not run(DOCKER + ['ps', '-aq', '--filter', f'label=com.docker.compose.project={project}']).strip()
assert not run(DOCKER + ['volume', 'ls', '-q', '--filter', f'label=com.docker.compose.project={project}']).strip()
with tempfile.TemporaryDirectory(prefix='allberto-010-') as directory:
    temp = Path(directory)
    env = dict(line.split('=', 1) for line in (DOCS / 'local-backend/env.example').read_text().splitlines() if line and not line.startswith('#'))
    env.update(APP_KEY='base64:' + base64.b64encode(secrets.token_bytes(32)).decode(),
               DB_PASSWORD=secrets.token_hex(20), DB_ROOT_PASSWORD=secrets.token_hex(20),
               IN_PASSWORD=secrets.token_hex(20), IN_USER_EMAIL='story010@example.test', APP_URL=base,
               SENTRY_LARAVEL_DSN='', DISABLE_AUTO_UPDATE='true', QUEUE_CONNECTION='sync',
               PAGARME_API_BASE_URL='http://pagarme-stub:8080/core/v5')
    envfile = temp / '.env'
    envfile.write_text('\n'.join(f'{key}={value}' for key, value in env.items()) + '\n')
    envfile.chmod(0o600)
    override = temp / 'image.yml'
    compose = DOCKER + ['compose', '-p', project, '--env-file', str(envfile),
                        '-f', str(DOCS / 'local-backend/compose.yml'), '-f', str(override)]
    token = None

    def select(selected, paused=False):
        override.write_text(f'''services:
  app:
    image: {selected}
    platform: linux/{arch}
    build: !reset null
    env_file: !override [{json.dumps(str(envfile))}]
  nginx:
    ports: !override ["127.0.0.1:{port}:80"]
''')
        content = override.read_text()
        if paused:
            content = content.replace('    platform:', '    command: ["php-fpm", "-F"]\n    platform:')
        override.write_text(content)

    def up():
        run(compose + ['up', '-d', '--wait', '--wait-timeout', '600'])
        app_id = run(compose + ['ps', '-q', 'app']).strip()
        assert run(DOCKER + ['inspect', '-f', '{{.State.Health.Status}}', app_id]).strip() == 'healthy'

    def php(code):
        return run(compose + ['exec', '-T', 'app', 'php'], input="<?php require 'vendor/autoload.php'; $app = require 'bootstrap/app.php'; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); " + code).strip()

    def api(path, method='GET', body=None):
        headers = {'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-React': 'true'}
        if token:
            headers['X-Api-Token'] = token
        request = urllib.request.Request(base + '/api/v1/' + path,
            data=json.dumps(body).encode() if body is not None else None, method=method, headers=headers)
        with urllib.request.urlopen(request, timeout=60) as response:
            assert response.status == 200
            return json.load(response)

    def login():
        return api('login', 'POST', {'email': env['IN_USER_EMAIL'], 'password': env['IN_PASSWORD']})['data'][0]['token']['token']

    def visible():
        data = api('statics')
        gateway = next(g for g in data.get('data', data)['gateways'] if str(g['id']) == '9001')
        assert gateway['name'] == 'Pagar.me' and gateway['visible'] and gateway['options']
        assert php("echo (int) Illuminate\\Support\\Facades\\DB::table('migrations')->where('migration', '2026_11_28_000006_add_pagarme_gateway')->exists();") == '1'

    def snapshot():
        invoices = api('invoices?per_page=100')['data']
        payments = api('payments?per_page=100')['data']
        return ([(v['id'], v['amount'], v['balance'], v['paid_to_date']) for v in invoices],
                [(v['id'], v['amount'], v['refunded'], v['company_gateway_id']) for v in payments])

    def fixture():
        client = api('clients', 'POST', {'name': 'Story 010', 'contacts': [{'email': 'client010@example.test'}]})['data']
        invoice = api('invoices', 'POST', {'client_id': client['id'], 'line_items': [{'product_key': '010', 'cost': 100, 'quantity': 1}]})['data']
        api('invoices/bulk', 'POST', {'ids': [invoice['id']], 'action': 'mark_sent'})
        api('payments?email_receipt=false', 'POST', {'client_id': client['id'], 'amount': 25, 'type_id': '1',
            'date': '2026-11-29', 'invoices': [{'invoice_id': invoice['id'], 'amount': 25}], 'idempotency_key': str(uuid.uuid4())})
        data = snapshot()
        assert len(data[0]) == len(data[1]) == 1 and float(data[0][0][2]) == 75
        return data

    try:
        if not runtime_only:
            select(OFFICIAL)
            up()
            token = login()
            before = fixture()
            # Força cache prévio sem o 9001 antes de trocar a imagem.
            api('statics')
            print(f'PASS {arch}: volume existente criado pela imagem oficial, fatura 100/pagamento 25/saldo 75', flush=True)
            select(image)
            up()
            visible()
            assert snapshot() == before
            print(f'PASS {arch} C2 existente: healthy, migração e lista HTTP sem limpeza manual de cache', flush=True)
            api('company_gateways', 'POST', {
                'gateway_key': 'a11be7009001c0de5a6a7e0000000001', 'label': 'Story 010',
                'config': json.dumps({'secretKey': 'sk_test_' + secrets.token_hex(24), 'publicKey': 'pk_test_Story010', 'statementDescriptor': 'ALLBERTO'}),
                'fees_and_limits': {'1': {'is_enabled': True, 'min_limit': -1, 'max_limit': -1, 'fee_amount': 0, 'fee_percent': 0}},
            })
            php("Illuminate\\Support\\Facades\\DB::table('payments')->update(['company_gateway_id' => App\\Models\\CompanyGateway::firstOrFail()->id, 'transaction_reference' => 'ch_Story010']);")
            before = snapshot()
            assert before[1][0][3]
            run(compose + ['restart', 'app'])
            up()
            visible()
            assert snapshot() == before
            print(f'PASS {arch} C3: reinício preserva gateway, fatura, pagamento e valores', flush=True)
            select(OFFICIAL, paused=True)
            up()
            processes = run(compose + ['top', 'app'])
            assert 'supervisord' not in processes and 'artisan' not in processes
            print(f'PASS {arch} reversão pausada: somente FPM, sem scheduler/workers', flush=True)
            assert snapshot() == before
            assert php("echo (int) class_exists(App\\PaymentDrivers\\PagarmePaymentDriver::class);") == '0'
            assert php("$g = new App\\Models\\Gateway(); $g->id = 9001; echo (int) empty($g->getMethods());") == '1'
            print(f'PASS {arch} C4: oficial saudável, fatura/pagamento vinculado à Pagar.me acessíveis por API e preservados; driver 9001 ausente/sem métodos', flush=True)
            select(image, paused=True)
            up()
            ids = json.loads(php("echo json_encode(App\\Models\\Invoice::firstOrFail()->only(['id', 'company_id']));"))
            runbook = (DOCS / 'docs/architecture-easypanel.md').read_text()
            reset = runbook.split("docker compose exec -T app php <<'PHP'\n", 1)[1].split('\nPHP', 1)[0]
            rejected = subprocess.run(compose + ['exec', '-T', 'app', 'php'], input=reset, capture_output=True, text=True)
            assert rejected.returncode != 0
            reset = reset.replace('$companyId = 0;', f"$companyId = {ids['company_id']};").replace('$invoiceIds = [];', f"$invoiceIds = [{ids['id']}];")
            for enabled in ('false', 'true'):
                php(f"App\\Models\\Invoice::query()->update(['auto_bill_tries' => 2, 'auto_bill_enabled' => {enabled}]);")
                assert 'Faturas restauradas: 1' in run(compose + ['exec', '-T', 'app', 'php'], input=reset)
                assert php("echo App\\Models\\Invoice::firstOrFail()->auto_bill_tries;") == '0'
                assert php("echo json_encode((bool) App\\Models\\Invoice::firstOrFail()->auto_bill_enabled);") == enabled
            assert snapshot() == before
            print(f'PASS {arch} runbook: reset recusa seleção vazia, zera tentativas e preserva auto_bill_enabled=false/true, saldo/pagamento', flush=True)
            run(compose + ['down', '--volumes', '--remove-orphans'])
        select(image)
        token = None
        up()
        token = login()
        visible()
        if not runtime_only:
            before = fixture()
            print(f'PASS {arch} C2 novo: banco vazio migrado/semeado, conta e gateway HTTP disponíveis automaticamente', flush=True)
            run(compose + ['restart', 'app'])
            up()
            visible()
            assert snapshot() == before
            print(f'PASS {arch} C3 novo: segundo boot preserva dados e visibilidade', flush=True)
        app_id = run(compose + ['ps', '-q', 'app']).strip()
        run(compose + ['exec', '-T', 'app', 'mkdir', '-p', 'tests'])
        run(DOCKER + ['cp', str(ROOT / 'tests/Pagarme'), f'{app_id}:/var/www/html/tests/Pagarme'])
        checks = run(compose + ['exec', '-T', 'app', 'php', 'tests/Pagarme/integration.php', 'checks'])
        assert 'PASS 009A R1 data contábil' in checks
        print(checks.strip(), flush=True)
        print(f'PASS {arch}: ressalva 009A R1 data contábil executada na imagem', flush=True)
        run(DOCKER + ['cp', str(ROOT / 'tests/Pagarme/runtime.php'), f'{app_id}:/var/www/html/public/010-runtime.php'])
        run(compose + ['exec', '-T', 'app', 'chmod', '644', 'public/010-runtime.php'])
        time.sleep(3)
        probes = []
        for _ in range(20):
            with urllib.request.urlopen(base + '/010-runtime.php', timeout=60) as response:
                probe = json.load(response)
            assert probe['opcache.jit'] == 'off' and probe['jit']['on'] is False
            assert probe['opcache.enabled'] is True
            assert probe['sapi'] == 'fpm-fcgi' and probe['resolved'] == '2026-11-28'
            assert probe['arch'] == ('aarch64' if arch == 'arm64' else 'x86_64')
            probes.append(probe)
        failures = sum(f['failures'] for p in probes for f in p['factories'].values())
        assert failures == 0, f'Fábricas do Carbon: {failures} falhas'
        print(f'PASS {arch} Carbon HTTP: 20 requisições/200000 chamadas; processos={len(set(p["pid"] for p in probes))}; falhas={failures}', flush=True)
        print(json.dumps(probes[-1], ensure_ascii=False), flush=True)
        if benchmark:
            # Mesmo banco/imagem; só FPM para excluir scheduler/workers da CPU medida.
            select(image, paused=True)
            up()
            def cpu_usec():
                return int(dict(line.split() for line in run(compose + ['exec', '-T', 'app', 'cat', '/sys/fs/cgroup/cpu.stat']).splitlines())['usage_usec'])
            samples = {}
            for mode in ('off', 'tracing', 'tracing', 'off'):
                run(compose + ['exec', '-T', 'app', 'sh', '-c', 'cat > /usr/local/etc/php/conf.d/zzz-010-benchmark.ini'], input=f'opcache.jit="{mode}"\n')
                run(compose + ['restart', 'app'])
                up()
                with urllib.request.urlopen(base + '/010-runtime.php', timeout=60) as response:
                    status = json.load(response)
                assert status['opcache.jit'] == mode and status['jit']['on'] == (mode == 'tracing')
                assert status['opcache.enabled'] is True
                for path in ('statics', 'invoices?per_page=100', 'payments?per_page=100'):
                    for _ in range(15):
                        api(path)
                    elapsed = []
                    start_cpu = cpu_usec()
                    for _ in range(30):
                        start = time.perf_counter()
                        api(path)
                        elapsed.append((time.perf_counter() - start) * 1000)
                    cpu = (cpu_usec() - start_cpu) / 1000
                    assert cpu > 0 and all(value > 0 for value in elapsed)
                    sample = samples.setdefault((mode, path), {'ms': [], 'cpu_ms': 0})
                    sample['ms'].extend(elapsed)
                    sample['cpu_ms'] += cpu
                    print(f'BENCH rodada {mode} {path}: n=30 média_ms={statistics.mean(elapsed):.3f} cpu_ms_req={cpu / 30:.3f}', flush=True)
            for (mode, path), sample in samples.items():
                elapsed = sample['ms']
                assert len(elapsed) == 60
                print(f'BENCH total {mode} {path}: n=60 média_ms={statistics.mean(elapsed):.3f} mediana_ms={statistics.median(elapsed):.3f} p95_ms={sorted(elapsed)[56]:.3f} cpu_ms_req={sample["cpu_ms"] / 60:.3f}', flush=True)
            run(compose + ['exec', '-T', 'app', 'rm', '/usr/local/etc/php/conf.d/zzz-010-benchmark.ini'])
        run(compose + ['exec', '-T', 'app', 'rm', 'public/010-runtime.php'])
    except Exception:
        try:
            diagnostics = php(r'''$diagnostics = []; foreach (glob('storage/logs/*.log') as $file) {
                preg_match_all('/\[object\] \(([^ (]+)\(code: [^)]*\): .*? at ([^\s]+:\d+)/', file_get_contents($file), $matches, PREG_SET_ORDER);
                foreach ($matches as $match) { $diagnostics[] = [$match[1], $match[2]]; }
                preg_match_all('/Maximum execution time of [0-9]+ seconds exceeded|Target class \[[A-Za-z0-9_\\\\]+\] does not exist/', file_get_contents($file), $messages);
                $diagnostics = array_merge($diagnostics, $messages[0]);
            } echo json_encode(array_slice($diagnostics, -5));''')
            print(f'DIAGNÓSTICO {arch} (classe/local, sem corpo): {diagnostics}', flush=True)
        except Exception:
            print(f'DIAGNÓSTICO {arch}: log indisponível', flush=True)
        raise
    finally:
        run(compose + ['down', '--volumes', '--remove-orphans'])
        assert not run(DOCKER + ['ps', '-aq', '--filter', f'label=com.docker.compose.project={project}']).strip()
        print(f'PASS {arch}: limpeza exclusiva do projeto 010', flush=True)
