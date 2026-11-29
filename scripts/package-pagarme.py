#!/usr/bin/env python3
"""Empacota somente o overlay versionado sobre a base oficial 5.13.49."""
import argparse
import gzip
import hashlib
import io
from pathlib import Path
import subprocess
import tarfile

ROOT = Path(__file__).resolve().parents[1]
BASE = '15ea35e'
FILES = {
    'app/Models/Gateway.php',
    'app/Services/Invoice/InvoiceService.php',
    'app/Console/Kernel.php',
    'app/Console/Commands/PagarmeEnsureGateway.php',
    'app/Console/Commands/PagarmeReconcile.php',
    'app/PaymentDrivers/PagarmePaymentDriver.php',
    'config/pagarme.php',
    'database/migrations/2026_11_28_000006_add_pagarme_gateway.php',
}
PREFIXES = ('app/PaymentDrivers/Pagarme/', 'resources/views/portal/ninja2020/gateways/pagarme/')


def git(*args):
    return subprocess.check_output(['git', '-C', str(ROOT), *args])


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('output', type=Path)
    parser.add_argument('--ref', default='HEAD', help='Commit a empacotar; nunca lê arquivos não commitados')
    args = parser.parse_args()
    revision = git('rev-parse', '--verify', args.ref + '^{commit}').decode().strip()
    changed = git('diff', '--name-only', '-z', BASE, revision).decode().split('\0')
    paths = sorted(path for path in changed if path in FILES or path.startswith(PREFIXES))
    if not FILES.issubset(paths):
        raise SystemExit('Overlay incompleto: faltam arquivos obrigatórios.')
    unexpected = [path for path in changed if path.startswith(('app/', 'config/', 'database/', 'resources/')) and path not in paths]
    if unexpected:
        raise SystemExit('Mudança de aplicação fora do overlay permitido: ' + ', '.join(unexpected))
    archive = io.BytesIO()
    with gzip.GzipFile(fileobj=archive, mode='wb', filename='', mtime=0) as compressed:
        with tarfile.open(fileobj=compressed, mode='w', format=tarfile.USTAR_FORMAT) as tar:
            for path in paths:
                mode = git('ls-tree', revision, '--', path).split()[0]
                if mode != b'100644':
                    raise SystemExit('Overlay aceita somente arquivos regulares 0644: ' + path)
                data = git('show', revision + ':' + path)
                info = tarfile.TarInfo(path)
                info.size = len(data)
                info.mode = 0o644
                info.uid = info.gid = 33
                info.uname = info.gname = 'www-data'
                info.mtime = 0
                tar.addfile(info, io.BytesIO(data))
    data = archive.getvalue()
    args.output.write_bytes(data)
    print(f'{hashlib.sha256(data).hexdigest()}  {args.output}')


if __name__ == '__main__':
    main()
