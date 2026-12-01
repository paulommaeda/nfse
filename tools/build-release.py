import hashlib
import io
import json
import re
from pathlib import Path
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo


ROOT = Path(__file__).resolve().parents[1]
SLUG = 'portal-nfse-curitiba'
MAIN = ROOT / f'{SLUG}.php'
source = MAIN.read_text(encoding='utf-8')
header = re.search(r'^\s*\* Version: (\d+\.\d+\.\d+)\s*$', source, flags=re.MULTILINE)
constant = re.search(r"const VERSION = '(\d+\.\d+\.\d+)';", source)
if not header or not constant or header[1] != constant[1]:
    raise SystemExit('A versão do cabeçalho e a constante VERSION devem ser iguais.')
version = header[1]

files = [MAIN, ROOT / 'LEIA-ME.md', ROOT / 'API-ERP.md', ROOT / 'MANUTENCAO.md', ROOT / 'AGENTS.md']
for dirname in ('assets', 'includes', 'schemas'):
    files.extend(item for item in (ROOT / dirname).rglob('*') if item.is_file())

buffer = io.BytesIO()
with ZipFile(buffer, 'w') as archive:
    for file in sorted(files):
        relative = file.relative_to(ROOT).as_posix()
        entry = ZipInfo(f'{SLUG}/{relative}', date_time=(2026, 1, 1, 0, 0, 0))
        entry.external_attr = 0o100644 << 16
        archive.writestr(entry, file.read_bytes(), compress_type=ZIP_DEFLATED, compresslevel=9)
with ZipFile(buffer) as archive:
    bad_file = archive.testzip()
    if bad_file or f'{SLUG}/{SLUG}.php' not in archive.namelist():
        raise SystemExit(f'ZIP inválido. Arquivo com erro: {bad_file}')

content = buffer.getvalue()
dest = ROOT / 'dist' / f'{SLUG}-{version}.zip'
dest.parent.mkdir(exist_ok=True)
if dest.exists() and dest.read_bytes() != content:
    raise SystemExit('Já existe um ZIP com esta versão e conteúdo diferente. Incremente VERSION antes de publicar.')
dest.write_bytes(content)
manifest = {'version': version, 'sha256': hashlib.sha256(content).hexdigest()}
with (ROOT / 'update.json').open('w', encoding='utf-8', newline='\n') as handle:
    handle.write(json.dumps(manifest, indent=2) + '\n')
print(f'{dest.name} ({len(content)} bytes); SHA-256 {manifest["sha256"]}')
