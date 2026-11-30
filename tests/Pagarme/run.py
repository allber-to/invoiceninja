#!/usr/bin/env python3
"""Disposable overlay of local-backend; no upstream reset tests or external payment API."""
import base64
import json
import os
from pathlib import Path
import secrets
import subprocess
import tempfile
import urllib.request

ROOT = Path(__file__).resolve().parents[2]
DOCS = Path(os.environ.get('ALLBERTO_DOCS', '/Users/luizgustavoavila/orca/workspaces/allberto/stingaree'))
IMAGE = os.environ.get('PAGARME_TEST_IMAGE', 'invoiceninja/invoiceninja-debian@sha256:05efd0913eb0d72d0246ec96d6cb6adf5ac3d3e59b9b91514b9f64b892f21c92')
PROJECT = 'allberto-pagarme-006'
DOCKER = ['docker', '--context', 'desktop-linux']


def run(args, **kwargs):
    return subprocess.run(args, check=True, **kwargs)


with tempfile.TemporaryDirectory(prefix='allberto-006-') as temporary:
    temp = Path(temporary)
    env = dict(line.split('=', 1) for line in (DOCS / 'local-backend/env.example').read_text().splitlines() if line and not line.startswith('#'))
    env.update(APP_KEY='base64:' + base64.b64encode(secrets.token_bytes(32)).decode(),
               DB_PASSWORD=secrets.token_hex(20), DB_ROOT_PASSWORD=secrets.token_hex(20),
               IN_PASSWORD=secrets.token_hex(20), IN_USER_EMAIL='story006@example.test',
               APP_URL='http://localhost:8016', APP_ENV='production', APP_DEBUG='false',
               QUEUE_CONNECTION='sync', PAGARME_API_BASE_URL='http://pagarme-stub:8080/core/v5')
    envfile = temp / '.env'
    envfile.write_text('\n'.join(f'{key}={value}' for key, value in env.items()) + '\n')
    envfile.chmod(0o600)
    overlay = ['app/Models/Gateway.php', 'app/Services/Invoice/InvoiceService.php', 'app/Console/Kernel.php', 'app/Console/Commands/PagarmeEnsureGateway.php', 'app/Console/Commands/PagarmeReconcile.php', 'app/PaymentDrivers/PagarmePaymentDriver.php',
               'app/PaymentDrivers/Pagarme', 'resources/views/portal/ninja2020/gateways/pagarme',
               'config/pagarme.php', 'database/migrations/2026_11_28_000006_add_pagarme_gateway.php',
               'tests/Pagarme']
    volumes = [f'{ROOT / path}:/var/www/html/{path}:ro' for path in
               (['tests/Pagarme'] if os.environ.get('PAGARME_TEST_IMAGE') else overlay)]
    nginx = temp / 'laravel.conf'
    nginx.write_text('map $http_x_pagarme_test $pagarme_script {\n'
                     '    default $realpath_root$fastcgi_script_name;\n'
                     '    1 /var/www/html/tests/Pagarme/http.php;\n}\n'
                     + (DOCS / 'local-backend/nginx/laravel.conf').read_text().replace(
                         '$realpath_root$fastcgi_script_name', '$pagarme_script'))
    override = temp / 'overlay.yml'
    override.write_text(f'''services:
  app:
    image: {IMAGE}
    build: !reset null
    env_file: !override
      - {envfile}
    volumes: {json.dumps(volumes)}
  nginx:
    volumes: ["{nginx}:/etc/nginx/conf.d/laravel.conf:ro"]
    ports: !override ["127.0.0.1:8016:80"]
  pagarme-stub:
    image: node:24-alpine
    command: ["node", "/stub.mjs"]
    volumes: ["{ROOT / 'tests/Pagarme/stub.mjs'}:/stub.mjs:ro"]
    networks: [backend]
''')
    compose = DOCKER + ['compose', '-p', PROJECT, '--env-file', str(envfile),
                        '-f', str(DOCS / 'local-backend/compose.yml'), '-f', str(override)]
    if subprocess.check_output(DOCKER + ['ps', '-aq', '--filter', f'label=com.docker.compose.project={PROJECT}']).strip():
        raise SystemExit('Project already exists; refusing to modify its containers.')
    react = None
    try:
        run(compose + ['up', '-d', '--wait', '--wait-timeout', '240'])
        if not os.environ.get('PAGARME_TEST_IMAGE'):
            run(compose + ['exec', '-T', 'app', 'php', 'artisan', 'migrate', '--force'])
            run(compose + ['exec', '-T', 'app', 'php', 'artisan', 'pagarme:ensure-gateway'])
        run(compose + ['exec', '-T', 'app', 'php', 'artisan', 'config:cache'])
        php_files = []
        for path in overlay:
            target = ROOT / path
            if target.is_dir():
                php_files.extend(str(file.relative_to(ROOT)) for file in target.rglob('*.php'))
            else:
                php_files.append(path)
        php_files = sorted(set(php_files))
        for path in php_files:
            run(compose + ['exec', '-T', 'app', 'php', '-l', path])
        print(f'PASS php -l: {len(php_files)} arquivos', flush=True)
        vendor = temp / 'vendor'
        app_id = subprocess.check_output(compose + ['ps', '-q', 'app'], text=True).strip()
        run(DOCKER + ['cp', f'{app_id}:/var/www/html/vendor', str(vendor)])
        (ROOT / 'vendor').mkdir(exist_ok=True)
        run(DOCKER + ['run', '--rm', '--network', 'none', '-v', f'{ROOT}:/var/www/html:ro',
                     '-v', f'{vendor}:/var/www/html/vendor:ro', '-w', '/var/www/html',
                     'php:8.3-cli', 'php', 'tests/Pagarme/pure.php'])
        script = temp / 'tokenizecard.js'
        run(['curl', '--fail', '--silent', '--show-error', '--max-time', '30',
             'https://checkout.pagar.me/v1/tokenizecard.js', '-o', str(script)])
        browser_env = os.environ | {
            'PAGARME_COMPOSE': json.dumps(compose), 'PAGARME_TEST_EMAIL': env['IN_USER_EMAIL'],
            'PAGARME_TEST_PASSWORD': env['IN_PASSWORD'], 'PAGARME_TOKENIZER': str(script),
        }
        react_log = (temp / 'react.log').open('w')
        react = subprocess.Popen(['node', str(DOCS / 'node_modules/vite/bin/vite.js'), '--host', '127.0.0.1',
                                  '--port', '3016', '--strictPort'], cwd=DOCS,
                                 env=os.environ | {'VITE_API_URL': env['APP_URL'], 'VITE_IS_HOSTED': 'false'},
                                 stdout=react_log, stderr=subprocess.STDOUT)
        run(['node', str(ROOT / 'tests/Pagarme/browser.mjs')], env=browser_env)
        if os.environ.get('PAGARME_TEST_IMAGE'):
            run(DOCKER + ['cp', str(ROOT / 'tests/Pagarme/runtime.php'), f'{app_id}:/var/www/html/public/010-runtime.php'])
            probes = []
            for _ in range(20):
                with urllib.request.urlopen('http://localhost:8016/010-runtime.php', timeout=60) as response:
                    probe = json.load(response)
                assert probe['sapi'] == 'fpm-fcgi' and probe['resolved'] == '2026-11-28'
                assert probe['opcache.jit'] == 'off' and probe['jit']['on'] is False
                assert probe['opcache.enabled'] is True
                probes.append(probe)
            failures = sum(f['failures'] for p in probes for f in p['factories'].values())
            assert failures == 0, f'Fábricas do Carbon após suíte: {failures} falhas'
            print(f'PASS FPM aquecido pela suíte 006–009: 20 requisições/200000 chamadas; falhas={failures}; processos={len(set(p["pid"] for p in probes))}', flush=True)
            print(json.dumps(probes[-1], ensure_ascii=False), flush=True)
            run(compose + ['exec', '-T', 'app', 'rm', 'public/010-runtime.php'])
        if react.poll() is not None:
            raise RuntimeError('React test server exited unexpectedly')
    finally:
        if react is not None:
            react.terminate()
            react.wait(timeout=10)
            react_log.close()
        run(compose + ['down', '--volumes', '--remove-orphans'])
        remaining = subprocess.check_output(DOCKER + ['ps', '-aq', '--filter', f'label=com.docker.compose.project={PROJECT}']).strip()
        if remaining:
            raise RuntimeError('Test containers remain')
        print('PASS limpeza: containers e volumes exclusivos da story removidos', flush=True)
