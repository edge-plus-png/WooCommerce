#!/usr/bin/env python3
"""Build a deterministic, runtime-only WordPress plugin archive."""
from pathlib import Path
from zipfile import ZipFile, ZipInfo, ZIP_DEFLATED
import hashlib
import re

root = Path(__file__).resolve().parents[1]
version = re.search(r"define\('EDGE_NMI_PLUGIN_VERSION', '([^']+)'\)", (root / 'edge-nmi-payments.php').read_text())[1]
files = [root / 'edge-nmi-payments.php', root / 'readme.txt']
for directory in ('includes', 'assets/dist', 'assets/js'):
    files.extend(p for p in (root / directory).rglob('*') if p.is_file() and p.suffix in ('.php', '.js', '.css'))
for filename in ('LICENSE', 'THIRD-PARTY-NOTICES.txt'):
    if (root / filename).exists():
        files.append(root / filename)
suffix = '-release-candidate' if '-' in version else ''
output = root.parent / f'edge-nmi-payments-v{version}{suffix}.zip'
with ZipFile(output, 'w', compression=ZIP_DEFLATED) as archive:
    for path in sorted(files):
        name = 'edge-nmi-payments/' + path.relative_to(root).as_posix()
        info = ZipInfo(name, date_time=(2026, 1, 1, 0, 0, 0))
        info.compress_type = ZIP_DEFLATED
        info.external_attr = 0o100644 << 16
        archive.writestr(info, path.read_bytes())
with ZipFile(output) as archive:
    assert archive.testzip() is None
    assert all(n.startswith('edge-nmi-payments/') and '..' not in n.split('/') for n in archive.namelist())
    assert 'edge-nmi-payments/assets/dist/checkout.js' in archive.namelist()
    assert not any(x in n for n in archive.namelist() for x in ('node_modules', 'tests/', 'package.json', '.md', '.map', '.DS_Store'))
digest = hashlib.sha256(output.read_bytes()).hexdigest()
output.with_suffix('.zip.sha256').write_text(f'{digest}  {output.name}\n')
print(f'{output}\nSHA256 {digest}\n{len(files)} runtime files; {output.stat().st_size} bytes')
