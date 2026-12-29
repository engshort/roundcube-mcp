#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")/.."
dir=$(mktemp -d)
trap 'rm -rf -- "$dir"' EXIT
python3 scripts/package.py "v$(cat plugins/mcpcube/VERSION)" "$dir"
bash -n "$dir/install.sh"
minisign -G -W -p "$dir/test.pub" -s "$dir/test.key" >/dev/null
minisign -Sm "$dir/SHA256SUMS" -s "$dir/test.key"
python3 -B - "$dir" <<'PY'
import sys
from pathlib import Path
sys.path.insert(0,'cli')
import releases as r
p=Path(sys.argv[1])
r.KEY=p/'test.pub'
version=Path('plugins/mcpcube/VERSION').read_text().strip()
sums=r.checksums(p,version)
for name in sums:
    r.verify(p/name,sums)
r.extract(p/f'roundcube-mcp-{version}.tar.gz',p/'out')
assert (p/'out/cli/main.py').is_file()
(p/'SHA256SUMS').write_text('tampered')
try:
    r.checksums(p,version)
except r.Error as error:
    assert error.code==6
else:
    raise AssertionError('Accepted tampered signature')
print('OK signed release and tamper rejection')
PY
