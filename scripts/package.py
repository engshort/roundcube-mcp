"""Build from an explicit distribution list and verified upstream dependency files."""
import hashlib
from pathlib import Path
import shutil
import sys
import tarfile
import json

root = Path(__file__).resolve().parents[1]
sys.path.insert(0,str(root/'cli'))
from releases import require, semver

version = json.loads((root/'compatibility.json').read_text())['version']
semver(version)
require(sys.argv[1] == 'v'+version and version == (root/'plugins/mcpcube/VERSION').read_text().strip(),
        'Tag and release versions differ.')
out = Path(sys.argv[2]).resolve()
out.mkdir(parents=True, exist_ok=True)
paths = set((root/'scripts/distribution.txt').read_text().splitlines())
for line in (root/'scripts/2fa.sha256').read_text().splitlines():
    sha, relative = line.split()
    path = 'plugins/twofactor_gauthenticator/' + relative
    require(hashlib.sha256((root/path).read_bytes()).hexdigest() == sha, 'Missing verified 2FA files.')
    paths.add(path)
archive = out/f'roundcube-mcp-{version}.tar.gz'
with tarfile.open(archive, 'w:gz') as package:
    for relative in sorted(paths):
        source = root/relative
        require(source.is_file() and source.resolve() == source and root in source.parents
                and '..' not in source.parts, 'Invalid release entry.')
        entry = package.gettarinfo(str(source),relative)
        entry.uid = entry.gid = entry.mtime = 0
        entry.uname = entry.gname = ''
        entry.mode = 0o644
        with source.open('rb') as stream:
            package.addfile(entry, stream)
shutil.copyfile(root/'compatibility.json',out/'compatibility.json')
# The separately signed installer uses the same bounded extractor as updates.
bootstrap = """#!/bin/bash
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
umask 077
cd -- "$(dirname -- "$0")"
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
python3 -IB - "$work" <<'PYTHON'
""" + (root/'cli/releases.py').read_text() + """
import sys
folder = Path.cwd()
version = """ + repr(version) + """
sums = checksums(folder, version)
for name in sums:
    verify(folder/name, sums)
dest = Path(sys.argv[1])/'tree'
extract(folder/f'roundcube-mcp-{version}.tar.gz',dest)
verify(dest/'compatibility.json',sums)
PYTHON
bash "$work/tree/install.sh" --install "$@"
"""
(out/'install.sh').write_text(bootstrap)
(out/'SHA256SUMS').write_text(''.join(hashlib.sha256(p.read_bytes()).hexdigest()+'  '+p.name+'\n'
                                     for p in (archive,out/'compatibility.json',out/'install.sh')))
