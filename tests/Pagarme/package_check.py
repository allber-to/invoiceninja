#!/usr/bin/env python3
"""Autoverificação do pacote, sem Docker, credenciais ou dependências externas."""
import hashlib
from pathlib import Path
import subprocess
import tarfile
import tempfile

ROOT = Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory() as directory:
    packages = [Path(directory) / name for name in ('first.tar.gz', 'second.tar.gz')]
    for package in packages:
        result = subprocess.check_output(['python3', str(ROOT / 'scripts/package-pagarme.py'), str(package)], text=True)
        assert result.split()[0] == hashlib.sha256(package.read_bytes()).hexdigest()
    assert packages[0].read_bytes() == packages[1].read_bytes()
    with tarfile.open(packages[0]) as archive:
        members = archive.getmembers()
        assert len(members) == 28
        assert [item.name for item in members] == sorted(item.name for item in members)
        for item in members:
            assert item.isfile() and item.mode == 0o644 and item.uid == item.gid == 33 and item.mtime == 0
            assert not any(part in item.name for part in ('tests/', 'http.php', 'nginx', '.env'))
            expected = subprocess.check_output(['git', '-C', str(ROOT), 'show', 'HEAD:' + item.name])
            assert archive.extractfile(item).read() == expected
print('PASS pacote: determinístico, SHA-256, 28 arquivos versionados, conteúdo e permissões; sem testes/configuração Nginx/ambiente')
