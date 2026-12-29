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
import shutil
from unittest.mock import patch
from pathlib import Path
sys.path.insert(0,'cli')
import releases as r
import main
p=Path(sys.argv[1])
r.KEY=p/'test.pub'
version=Path('plugins/mcpcube/VERSION').read_text().strip()
sums=r.checksums(p,version)
for name in sums:
    r.verify(p/name,sums)
r.extract(p/f'roundcube-mcp-{version}.tar.gz',p/'out')
assert (p/'out/cli/main.py').is_file()
def reject(reason):
    def fetch(url,dest,*args):
        shutil.copyfile(p/dest.name,dest)
    with patch.object(r,'versions',return_value=[version]), patch.object(r,'fetch',fetch), \
            patch.object(main.h,'platform',return_value={'php':'8.4','roundcube':'1.6'}), \
            patch.object(r,'extract') as unpack, patch.object(main.deploy,'deploy') as apply, \
            patch.object(main.disk,'save') as save:
        try:
            main.update(main.parser().parse_args(['update','--yes']),{'version':'2.0.0'})
        except r.Error as error:
            assert error.code==6 and reason in str(error), error
        else:
            raise AssertionError('Accepted tampered release')
        unpack.assert_not_called()
        apply.assert_not_called()
        save.assert_not_called()

with (p/f'roundcube-mcp-{version}.tar.gz').open('ab') as archive:
    archive.write(b'corrupt')
reject('Checksum mismatch')
(p/'SHA256SUMS').write_text('tampered')
reject('Invalid release signature')
print('OK signed release and tamper rejection')
PY
