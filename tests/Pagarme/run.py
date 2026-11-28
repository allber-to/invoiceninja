#!/usr/bin/env python3
"""Disposable overlay of local-backend; no upstream reset tests or external payment API."""
import base64
import json
import os
from pathlib import Path
import secrets
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[2]
DOCS = Path(os.environ.get('ALLBERTO_DOCS', '/Users/luizgustavoavila/orca/workspaces/allberto/stingaree'))
IMAGE = 'invoiceninja/invoiceninja-debian@sha256:05efd0913eb0d72d0246ec96d6cb6adf5ac3d3e59b9b91514b9f64b892f21c92'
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
    overlay = ['app/Models/Gateway.php', 'app/Console/Commands/PagarmeEnsureGateway.php', 'app/PaymentDrivers/PagarmePaymentDriver.php',
               'app/PaymentDrivers/Pagarme', 'resources/views/portal/ninja2020/gateways/pagarme',
               'config/pagarme.php', 'database/migrations/2026_11_28_000006_add_pagarme_gateway.php',
               'database/migrations/2026_11_28_000007_add_primary_key_to_pagarme_customers.php', 'tests/Pagarme']
    volumes = [f'{ROOT / path}:/var/www/html/{path}:ro' for path in overlay]
    override = temp / 'overlay.yml'
    override.write_text(f'''services:
  app:
    env_file: !override
      - {envfile}
    volumes: {json.dumps(volumes)}
  nginx:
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
    try:
        run(compose + ['up', '-d', '--wait', '--wait-timeout', '240'])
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
        run(['node', str(ROOT / 'tests/Pagarme/browser.mjs')], env=browser_env)
    finally:
        run(compose + ['down', '--volumes', '--remove-orphans'])
        remaining = subprocess.check_output(DOCKER + ['ps', '-aq', '--filter', f'label=com.docker.compose.project={PROJECT}']).strip()
        if remaining:
            raise RuntimeError('Test containers remain')
        print('PASS limpeza: containers e volumes exclusivos da story removidos', flush=True)
