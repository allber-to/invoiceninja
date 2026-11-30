#!/usr/bin/env python3
"""Sonda PHP/FPM por HTTP, sem banco ou inicialização Laravel, nas duas arquiteturas."""
import json
from pathlib import Path
import subprocess
import tempfile
import time
import urllib.request

ROOT = Path(__file__).resolve().parents[2]
DOCKER = ['docker', '--context', 'desktop-linux']


def docker(*args):
    return subprocess.check_output(DOCKER + list(args), stderr=subprocess.DEVNULL, text=True).strip()


for arch in ('arm64', 'amd64'):
    name = 'allberto-010-fpm-' + arch
    proxy = name + '-nginx'
    for container in (name, proxy):
        assert not docker('ps', '-aq', '--filter', 'name=^/' + container + '$'), 'Container de teste já existe'
    with tempfile.TemporaryDirectory(prefix='010-fpm-') as directory:
        conf = Path(directory) / 'default.conf'
        conf.write_text('server { listen 80; location = /runtime.php { include fastcgi_params; '
                        'fastcgi_param SCRIPT_FILENAME /var/www/html/public/010-runtime.php; fastcgi_pass app:9000; } }')
        docker('network', 'create', '--internal', name)
        try:
            docker('run', '-d', '--name', name, '--platform', 'linux/' + arch, '--network', name,
                   '--network-alias', 'app', '--entrypoint', 'php-fpm', '-v',
                   str(ROOT / 'tests/Pagarme/runtime.php') + ':/var/www/html/public/010-runtime.php:ro',
                   'allberto-backend:010-' + arch, '-F')
            docker('run', '-d', '--name', proxy, '--network', name, '-p', '127.0.0.1:8018:80',
                   '-v', str(conf) + ':/etc/nginx/conf.d/default.conf:ro', 'nginx:alpine')
            docker('network', 'connect', 'bridge', proxy)
            time.sleep(3)
            probes = []
            for _ in range(20):
                with urllib.request.urlopen('http://127.0.0.1:8018/runtime.php', timeout=60) as response:
                    probe = json.load(response)
                assert probe['sapi'] == 'fpm-fcgi' and probe['resolved'] == '2026-11-28'
                assert probe['arch'] == ('aarch64' if arch == 'arm64' else 'x86_64')
                assert probe['opcache.jit'] == 'off' and probe['jit']['on'] is False
                assert probe['opcache.enabled'] is True
                probes.append(probe)
            failures = sum(factory['failures'] for probe in probes for factory in probe['factories'].values())
            assert failures == 0, f'Fábricas do Carbon: {failures} falhas'
            print(f'PASS {arch} FPM HTTP isolado: 20 requisições, 200000 chamadas, falhas={failures}', flush=True)
            print(json.dumps(probes[-1]), flush=True)
        finally:
            subprocess.run(DOCKER + ['rm', '-f', '-v', proxy, name], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            docker('network', 'rm', name)
