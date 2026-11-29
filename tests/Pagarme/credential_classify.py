#!/usr/bin/env python3
"""Classifica relatórios Gitleaks redigidos; nunca escreve Match, Secret ou bytes da imagem."""
import collections
import json
from pathlib import Path
import re
import subprocess
import sys
import tarfile

REPORTS = Path(sys.argv[1])
OUTPUT = Path(sys.argv[2])
OFFICIAL = 'invoiceninja/invoiceninja-debian@sha256:05efd0913eb0d72d0246ec96d6cb6adf5ac3d3e59b9b91514b9f64b892f21c92'


def files_from_image(image, arch, paths):
    container = subprocess.check_output(['docker', 'create', '--platform', 'linux/' + arch, '--entrypoint', 'true', image], text=True).strip()
    found = {}
    try:
        process = subprocess.Popen(['docker', 'export', container], stdout=subprocess.PIPE)
        with tarfile.open(fileobj=process.stdout, mode='r|') as archive:
            for member in archive:
                if member.name in paths:
                    assert member.isfile(), 'Achado fora de arquivo regular'
                    found[member.name] = archive.extractfile(member).read()
        assert process.wait() == 0 and set(found) == paths
    finally:
        subprocess.run(['docker', 'rm', '-v', container], check=True, stdout=subprocess.DEVNULL)
    return found


def classify(row, data, gateway_keys):
    path, rule, match = row['path'], row['RuleID'], row['Match']
    lines = data.decode('utf-8', errors='replace').splitlines()
    chunk = '\n'.join(lines[row['StartLine'] - 1:row['EndLine']])
    # Captura só em memória; relatórios de saída contêm exclusivamente metadados.
    captured = re.search(re.escape(match).replace('REDACTED', '(.+?)'), chunk, re.S) if not match.endswith('REDACTED') else None
    value = captured.group(1).strip() if captured and captured.lastindex else None
    if value in gateway_keys or 'gateway_key' in match or re.match(r'(checkout|forte|cbapowerboard)_key', match):
        return 'identificador público de gateway (catálogo, sem autenticação)', 'inócuo'
    if path.startswith('etc/chromium.d/'):
        return 'chave de API/cliente OAuth distribuída com Chromium', 'pendente'
    if path.endswith('codecov.yml'):
        return 'token de upload de cobertura herdado', 'pendente'
    if path.endswith('microsoftTpmCollection.pem') or path.endswith('/tests/domain.crt'):
        assert b'-----BEGIN CERTIFICATE-----' in data and b'PRIVATE KEY-----' not in data
        return 'certificado público X.509; coincidência em base64', 'inócuo'
    if path.endswith('magic.mgc') or '/phpseclib/Crypt/Common/Formats/Keys/' in path:
        return 'marcador de formato de chave em detector/parser', 'inócuo'
    if '/Twilio/' in path:
        return 'documentação de argumento: delimitador PEM, sem chave', 'inócuo'
    if path.startswith(('usr/include/', 'usr/local/include/')) or '/perl/' in path or path == 'usr/bin/rsync-ssl':
        return 'identificador/expressão de código ou opção de ferramenta', 'inócuo'
    if '/aws/aws-sdk-php/src/data/' in path or '/symfony/' in path or path.endswith('/domains.json'):
        return 'schema/enum/UUID de validação/lista de domínios', 'inócuo'
    if path.startswith('tmp/public/'):
        return 'identificador/expressão em bundle ou mapa de fontes', 'inócuo' if 'Key' in match or '.key' in match or 'key:' in match or 'key ||' in match or '_recoverPassword' in match or 'InAppPurchase' in match else 'pendente'
    if value and (re.fullmatch(r'[xX*._-]+', value) or any(marker in value.lower() for marker in ('your_', 'your-', 'your ', 'placeholder', 'example', 'dummy'))):
        return 'placeholder explícito de exemplo/teste', 'inócuo'
    if path.endswith('.env.dusk.example'):
        return 'APP_KEY de exemplo para testes Dusk; nunca reutilizar', 'pendente'
    if '/vendor/' in path and ('/tests/' in path or '/_test/' in path):
        return 'fixture de teste de vendor (validade externa não demonstrada)', 'pendente'
    if '/tests/' in path:
        return 'fixture/teste upstream (valor opaco não demonstrado inócuo)', 'pendente'
    if '/openapi/' in path or '/documents/' in path or '/doc/' in path or path.endswith('README.md'):
        return 'exemplo de documentação (valor opaco sem prova de revogação)', 'pendente'
    if '/quickbooks/' in path:
        return 'exemplo/configuração OAuth de SDK (validade não demonstrada)', 'pendente'
    if '/Brevo' in path or '/Mailgun/' in path or path.endswith('SquarePaymentDriver.php') or '/EDocument/Imports/' in path:
        return 'payload/comando de exemplo em comentário upstream', 'pendente'
    return 'contexto não conclusivo; revisão manual obrigatória', 'pendente'


groups = collections.Counter()
locations = collections.defaultdict(set)
for arch, total in [('arm64', 650), ('amd64', 648)]:
    rows = json.loads((REPORTS / (arch + '.json')).read_text())
    assert len(rows) == total and all(row['Secret'] == 'REDACTED' for row in rows)
    for row in rows:
        row['path'] = row['File'].split('!', 1)[1]
    paths = {row['path'] for row in rows}
    current = files_from_image('allberto-backend:010-' + arch, arch, paths)
    original = files_from_image(OFFICIAL, arch, paths)
    assert current == original, 'Arquivo herdado diverge da imagem oficial'
    seed = current['var/www/html/database/seeders/PaymentLibrariesSeeder.php'].decode()
    gateway_keys = set(re.findall(r"'key'\s*=>\s*'([^']+)'", seed))
    for row in rows:
        kind, decision = classify(row, current[row['path']], gateway_keys)
        key = (row['RuleID'], row['path'], kind, decision, arch)
        groups[key] += 1
        locations[key[:-1]].add(str(row['StartLine']))
    print(f'PASS classificação {arch}: {total} achados; {len(paths)} arquivos idênticos à oficial; valores omitidos', flush=True)
keys = sorted({key[:-1] for key in groups})
header = '# Achados herdados — story 010 R1\n\n'
header += 'Fonte: relatórios Gitleaks redigidos da rodada anterior; revalidação byte a byte contra o digest oficial, por arquitetura. Nenhum valor, trecho, fingerprint ou hash de segredo é incluído. Contagens representam ocorrências, não credenciais distintas.\n\n'
header += '“Inócuo” identifica metadados públicos, código ou placeholders; “pendente” identifica explicitamente todos os grupos cuja inutilidade como credencial não foi demonstrada. Estar em teste/documentação não comprova revogação. Nenhuma validação externa foi feita.\n\n'
header += 'Decisão requerida dos CTOs/proprietário: aceitar os grupos pendentes como herança com justificativa, ou exigir saneamento upstream/imagem antes de publicar. Chromium: decidir sobre chaves compartilhadas e uso de serviços Google; Codecov: confirmar revogação/escopo; demais exemplos/fixtures: confirmar natureza sintética ou remoção na base. Não reutilizar nenhum desses valores.\n\n'
header += 'Metadata/histórico (fora dos 650/648): quatro achados GPG_KEYS, identificadores de chaves públicas herdados, sem ampliação de ENV. Compactados aninhados não foram abertos pela varredura original.\n\n'
summary = collections.Counter()
for (rule, path, kind, decision, arch), count in groups.items():
    summary[(kind, decision, arch)] += count
header += '| Tipo | Decisão | arm64 | amd64 |\n| --- | --- | ---: | ---: |\n'
for kind, decision in sorted({key[:2] for key in summary}):
    header += f'| {kind} | {decision} | {summary[kind, decision, "arm64"]} | {summary[kind, decision, "amd64"]} |\n'
header += '\nCada linha abaixo agrupa **regra + caminho + tipo + decisão**, com linhas de origem e contagem por arquitetura. Todas as pendências estão explicitamente marcadas.\n\n| Regra | Caminho | Linhas | Tipo | Decisão | arm64 | amd64 |\n| --- | --- | --- | --- | --- | ---: | ---: |\n'
for key in keys:
    rule, path, kind, decision = key
    header += f'| {rule} | `{path}` | {", ".join(sorted(locations[key], key=int))} | {kind} | {decision} | {groups[(*key, "arm64")]} | {groups[(*key, "amd64")]} |\n'
assert sum(groups.values()) == 1298
OUTPUT.write_text(header)
print('PASS total classificado: 1298 ocorrências; relatório só com metadados')
