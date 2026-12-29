"""Download only verified, compatible assets from the project's releases."""
import hashlib
import json
from pathlib import Path
import re
import shutil
import subprocess
import tarfile

PROJECT = 'engshort/roundcube-mcp'
KEY = Path('/etc/roundcube-mcp/release.pub')
VERSION = r'(?:0|[1-9]\d{0,7})\.(?:0|[1-9]\d{0,7})\.(?:0|[1-9]\d{0,7})'


class Error(Exception):
    def __init__(self, message, code=1):
        super().__init__(message)
        self.code = code


def require(condition, message, code=1):
    if not condition:
        raise Error(message, code)


def semver(value):
    require(re.fullmatch(VERSION, value, re.ASCII), 'Expected a stable version X.Y.Z.', 2)
    return tuple(map(int, value.split('.')))


def fetch(url, dest, limit=1024 * 1024):
    result = subprocess.run(['curl', '-q', '--proto', '=https', '--proto-redir', '=https',
                             '-fsL', '--max-time', '60', '--max-filesize', str(limit),
                             '--output', dest, url], capture_output=True)
    require(result.returncode == 0 and dest.stat().st_size <= limit,
            'Release download failed. Check connectivity, rate limits and tag.', 5)


def versions(temp):
    found = set()
    for page in range(1, 21):
        index = temp / 'index.json'
        fetch(f'https://api.github.com/repos/{PROJECT}/releases?per_page=100&page={page}',
              index, 8 * 1024 * 1024)
        rows = json.loads(index.read_bytes())
        for row in rows:
            tag = row['tag_name']
            if not row['draft'] and not row['prerelease'] and re.fullmatch('v' + VERSION, tag, re.ASCII):
                found.add(tag[1:])
        if len(rows) < 100:
            break
    return sorted(found, key=semver, reverse=True)


def checksums(folder, version):
    require(KEY.is_file() and not KEY.is_symlink() and KEY.stat().st_uid == 0
            and not KEY.stat().st_mode & 0o022, 'Install the independently verified release.pub.', 6)
    result = subprocess.run(['minisign', '-Vm', folder/'SHA256SUMS', '-p', KEY,
                             '-x', folder/'SHA256SUMS.minisig'], capture_output=True)
    require(result.returncode == 0, 'Invalid release signature.', 6)
    sums = {}
    for line in (folder/'SHA256SUMS').read_text().splitlines():
        match = re.fullmatch(r'([a-f0-9]{64})  ([a-zA-Z0-9_.-]+)', line)
        require(match and match[2] not in sums, 'Ambiguous checksum file.', 6)
        sums[match[2]] = match[1]
    require(set(sums) == {'compatibility.json', f'roundcube-mcp-{version}.tar.gz', 'install.sh'},
            'Unexpected signed asset list.', 6)
    return sums


def verify(file, sums):
    require(hashlib.sha256(file.read_bytes()).hexdigest() == sums[file.name],
            'Checksum mismatch for ' + file.name, 6)


def extract(archive, dest):
    """No tar ownership, mode, special file or link is ever applied."""
    dest.mkdir(mode=0o700)
    size = 0
    seen = set()
    with tarfile.open(archive, 'r:gz') as package:
        for entry in package:
            parts = entry.name.split('/')
            require(all(re.fullmatch(r'[A-Za-z0-9_.+-]+', p) and p not in ('.', '..')
                        for p in parts) and entry.name not in seen and len(parts) < 24
                    and (entry.isfile() or entry.isdir()) and not entry.issparse()
                    and entry.size >= 0, 'Unsafe release archive.', 6)
            seen.add(entry.name)
            size += entry.size
            require(size <= 67108864 and len(seen) <= 4096, 'Oversized archive.', 6)
            target = dest.joinpath(*parts)
            if entry.isdir():
                target.mkdir(parents=True, exist_ok=True)
            else:
                target.parent.mkdir(parents=True, exist_ok=True)
                with package.extractfile(entry) as src, target.open('xb') as out:
                    shutil.copyfileobj(src, out)


def metadata(folder, version):
    semver(version)
    folder.mkdir()
    prefix = f'https://github.com/{PROJECT}/releases/download/v{version}/'
    for name in ('SHA256SUMS', 'SHA256SUMS.minisig'):
        fetch(prefix + name, folder/name)
    sums = checksums(folder, version)
    meta = folder/'compatibility.json'
    fetch(prefix + meta.name, meta)
    verify(meta, sums)
    data = json.loads(meta.read_bytes())
    require(data['version'] == version and type(data['irreversible']) is bool,
            'Release metadata mismatch.', 6)
    return prefix, sums, data


def package(folder, prefix, sums, version):
    archive = folder / f'roundcube-mcp-{version}.tar.gz'
    fetch(prefix + archive.name, archive, 33554432)
    verify(archive, sums)
    tree = folder/'tree'
    extract(archive, tree)
    verify(tree/'compatibility.json', sums)
    require((tree/'plugins/mcpcube/VERSION').read_text().strip() == version,
            'Plugin version mismatch.', 6)
    return tree


def choose(temp, current, platform, pinned=None, automatic=False, failed=None):
    old = semver(current)
    if pinned:
        require(semver(pinned) >= old, 'Use rollback for downgrades.', 2)
    skipped = {}
    for version in versions(temp):
        new = semver(version)
        if pinned and version != pinned:
            continue
        if new <= old:
            break
        if new[0] != old[0] and not pinned:
            skipped[version] = 'major version requires --version'
            continue
        if automatic and version in (failed or ()):
            skipped[version] = 'previous failure, retry manually'
            continue
        folder = temp/version
        prefix, sums, data = metadata(folder, version)
        if (data.get('format') != 1 or not isinstance(data.get('schema'),int) or not 2 <= data['schema'] <= 999 or
                any(value not in data[key] for key, value in platform.items())):
            skipped[version] = 'incompatible environment or schema'
        elif data['irreversible'] and (automatic or not pinned):
            skipped[version] = 'migration needs manual review and --version'
        else:
            return (version, folder, prefix, sums, data), skipped
    require(not pinned or pinned == current, 'Pinned version unavailable or incompatible.', 4)
    return None, skipped
