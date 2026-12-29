"""Root-only snapshots and durable rollback for managed files."""
import ctypes
import fcntl
import hashlib
import json
import os
from pathlib import Path
import shutil
import stat
import tempfile
import time
from releases import require, Error

STATE = Path('/var/lib/roundcube-mcp')
BACKUPS = STATE/'backups'
PENDING = STATE/'pending.json'
INSTALLED = STATE/'installed.json'
LOCK = Path('/run/lock/mcpcube-upgrade.lock')


def read(path, default=None):
    return json.loads(path.read_bytes()) if path.exists() else default


def sync(path):
    fd = os.open(path, os.O_RDONLY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def atomic(path, content, mode=0o600, gid=0):
    require(not path.is_symlink(), 'Unexpected symlink at ' + str(path))
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as handle:
        temp = Path(handle.name)
        try:
            handle.write(content if isinstance(content, bytes) else content.encode())
            handle.flush()
            if os.geteuid() == 0:
                os.fchown(handle.fileno(), 0, gid)
            os.fchmod(handle.fileno(), mode)
            os.fsync(handle.fileno())
            os.replace(temp, path)
            sync(path.parent)
        finally:
            temp.unlink(missing_ok=True)


def save(path, data, mode=0o600):
    atomic(path, json.dumps(data, sort_keys=True) + '\n', mode)


def lock():
    fd = os.open(LOCK, os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    require(os.fstat(fd).st_uid == os.geteuid(), 'Untrusted lock file.')
    try:
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        os.close(fd)
        raise Error('Another installation is running.', 3)
    return fd


def private(path):
    path.mkdir(mode=0o700, exist_ok=True)
    require(not path.is_symlink() and path.stat().st_uid == os.geteuid()
            and path.stat().st_mode & 0o077 == 0, 'Unsafe directory ' + str(path))


def digest(path):
    require(not path.is_symlink(), 'Unexpected symlink at ' + str(path))
    if not path.exists():
        return None
    h = hashlib.sha256()
    for item in [path] + sorted(path.rglob('*')):
        require(not item.is_symlink() and (item.is_file() or item.is_dir()),
                'Unsupported entry ' + str(item))
        h.update(str(item.relative_to(path)).encode() + b'\0')
        h.update(hashlib.sha256(item.read_bytes()).digest() if item.is_file() else b'/')
    return h.hexdigest()


def manifest(paths):
    return {str(p): digest(p) for p in paths}


def clean(expected):
    changed = [path for path, value in expected.items() if digest(Path(path)) != value]
    require(not changed, 'Locally changed files: ' + ', '.join(changed), 4)


def swap(source, target, restore=False):
    """Prepare outside the web root, on the same filesystem as the target."""
    require(not target.is_symlink(), 'Refusing to replace a symlink.')
    if source.is_file():
        st = source.stat()
        atomic(target, source.read_bytes(), stat.S_IMODE(st.st_mode), st.st_gid)
        return
    require(source.is_dir() and target.parent.stat().st_dev == STATE.stat().st_dev,
            'Staging and plugins must share a filesystem.')
    with tempfile.TemporaryDirectory(dir=STATE) as folder:
        new = Path(folder)/'new'
        shutil.copytree(source, new)
        if not restore:
            for path in [new] + list(new.rglob('*')):
                path.chmod(0o755 if path.is_dir() else 0o644)
        if target.exists():
            libc = ctypes.CDLL(None, use_errno=True)
            if libc.renameat2(-100, os.fsencode(new), -100, os.fsencode(target), 2):
                raise OSError(ctypes.get_errno(), 'Directory exchange failed')
        else:
            os.rename(new, target)
        sync(target.parent)


def backups():
    return sorted((p for p in BACKUPS.glob('b-*') if (p/'snapshot.json').is_file()),
                  reverse=True)


def snapshot(paths, dump, version, restore_paths):
    private(BACKUPS)
    folder = BACKUPS / ('b-' + str(time.time_ns()))
    folder.mkdir(mode=0o700)
    entries = {}
    try:
        for i, path in enumerate(dict.fromkeys(paths)):
            before = digest(path)
            name = str(i)
            if before is not None:
                if path.is_dir():
                    shutil.copytree(path, folder/name)
                else:
                    shutil.copy2(path, folder/name)
                    if os.geteuid() == 0:
                        os.chown(folder/name, 0, path.stat().st_gid)
                require(digest(folder/name) == before, 'Backup verification failed.')
            entries[str(path)] = [name, before]
        dump(folder/'database.sql')
        save(folder/'snapshot.json', {'files': entries, 'version': version,
                                      'restore': list(map(str, restore_paths))})
    except BaseException:
        shutil.rmtree(folder)
        raise
    return folder


def prune():
    for old in backups()[5:]:
        shutil.rmtree(old)


def restore(folder, paths=None):
    data = read(folder/'snapshot.json')
    for key in reversed(data['restore'] if paths is None else paths):
        name, expected = data['files'][key]
        path = Path(key)
        require(not path.is_symlink(), 'Unsafe recovery destination.')
        if digest(path) == expected:
            continue
        if expected is None:
            if path.is_dir():
                shutil.rmtree(path)
            else:
                path.unlink(missing_ok=True)
        else:
            require(digest(folder/name) == expected, 'Backup integrity check failed.')
            swap(folder/name, path, restore=True)


def finish():
    PENDING.unlink()
    sync(STATE)
    prune()
