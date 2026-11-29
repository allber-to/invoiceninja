#!/usr/bin/env python3
"""Builds locais e falhas de integridade, sem consultar a release ainda não publicada."""
import hashlib
import os
from pathlib import Path
import shutil
import subprocess
import tempfile

DOCS = Path(os.environ.get('ALLBERTO_DOCS', '/Users/luizgustavoavila/orca/workspaces/allberto/stingaree'))
context = DOCS / 'deploy/easypanel/backend'
original = (context / 'Dockerfile').read_text()
sha = '5af6e14d2f80713d673969d03fa19e3d59ac75930c4094987736920768fe97f6'
assert hashlib.sha256((context / 'overlay.tar.gz').read_bytes()).hexdigest() == sha
assert original.index('sha256sum -c -', original.index('FROM official\n')) < original.index('COPY --from=package')
with tempfile.TemporaryDirectory(prefix='010-build-') as directory:
    temp = Path(directory)
    config = temp / 'docker'
    config.mkdir()
    (config / 'config.json').write_text('{"auths":{},"cliPluginsExtraDirs":["/Applications/Docker.app/Contents/Resources/cli-plugins"]}')
    endpoint = subprocess.check_output(['docker', 'context', 'inspect', '--format', '{{.Endpoints.docker.Host}}'], text=True).strip()
    env = dict(os.environ, DOCKER_CONFIG=str(config), DOCKER_HOST=endpoint)
    env.pop('DOCKER_CONTEXT', None)
    for name in ('Dockerfile', 'verify.php', 'entrypoint.sh', 'supervisord', 'zz-allberto-jit.ini', '.dockerignore', 'overlay.tar.gz'):
        shutil.copy(context / name, temp / name)
    def build(label, arch='arm64', args=(), failure=None):
        result = subprocess.run(['docker', 'build', '--progress=plain', '--platform', 'linux/' + arch, *args, str(temp)], capture_output=True, text=True, env=env)
        output = result.stdout + result.stderr
        if failure:
            assert result.returncode != 0 and failure in output, label + ': falha esperada ausente'
        else:
            if result.returncode:
                print(output)
            assert result.returncode == 0, label
        print(f'PASS build {arch}: {label}; exit={result.returncode}', flush=True)
    # Sem args/variáveis: verifica os defaults sem baixar a release não autorizada.
    defaults = original[:original.index('RUN --mount')]
    (temp / 'Dockerfile').write_text(defaults + f'RUN test "$OVERLAY_SHA256" = "{sha}" && test "$OVERLAY_URL" = "https://github.com/allber-to/invoiceninja/releases/download/pagarme-overlay-083bcde68-1/overlay.tar.gz"\n')
    build('URL/SHA padrão sem build-args', args=('--network=none',))
    (temp / 'Dockerfile').write_text(original)
    for arch in ('arm64', 'amd64'):
        build('imagem corrigida, pacote local e SHA padrão', arch, ('--build-arg', 'OVERLAY_URL=', '-t', 'allberto-backend:010-' + arch))
    (temp / 'zz-allberto-jit.ini').write_text('opcache.jit="tracing"\n')
    build('JIT ativo rejeitado', args=('--build-arg', 'OVERLAY_URL='), failure='FAIL build: RuntimeException: JIT desligado por padrão no CLI')
    shutil.copy(context / 'zz-allberto-jit.ini', temp / 'zz-allberto-jit.ini')
    (temp / 'overlay.tar.gz').write_bytes((context / 'overlay.tar.gz').read_bytes() + b'changed')
    build('pacote alterado rejeitado pelo SHA padrão', args=('--build-arg', 'OVERLAY_URL='), failure='overlay.tar.gz: FAILED')
    shutil.copy(context / 'overlay.tar.gz', temp / 'overlay.tar.gz')
    for file in ('app/Models/Gateway.php', 'app/Services/Invoice/InvoiceService.php', 'app/Console/Kernel.php'):
        (temp / 'Dockerfile').write_text(original.replace(' AS official\n', f" AS official\nRUN printf '\\n' >> /var/www/html/{file}\n", 1))
        build('original alterado: ' + file, args=('--build-arg', 'OVERLAY_URL='), failure=file + ': FAILED')
