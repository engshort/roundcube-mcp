"""Installation and recovery shared by interactive and scheduled updates."""
import base64
import os
from pathlib import Path
import re
import secrets
import sys
import shutil
import tempfile
import host as h
import storage as disk
from releases import require, Error, KEY

CODE = [h.LIB, h.BIN, h.FACTOR, h.MCP, h.UNIT/h.SERVICE, h.UNIT/h.TIMER,
        disk.INSTALLED, h.PUBLIC]
FLAGS = [h.CONF/('mcpcube-' + flag) for flag in ('stage','downloads','2fa-enabled')]
POLICIES = [h.POLICY, h.KEY, *FLAGS, h.CONF/'mcpcube-disabled', h.CONF/'mcpcube-local.php']
FAILED = disk.STATE/'failed.json'
PLUGIN_LINE = "$config['plugins'][] = 'mcpcube';"
FACTOR_LINE = "$config['plugins'][] = 'twofactor_gauthenticator';"


def prompt(label, default=None):
    print(label + (f' [{default}]' if default else '') + ': ', end='', flush=True, file=sys.stderr)
    try:
        return input().strip() or default
    except EOFError:
        raise Error('Input ended. Run interactively or supply installation options and --yes.', 2)


def confirm(args, prompt_text):
    require(args.yes or prompt(prompt_text, 'y/N').lower() in ('y','yes'),
            'Cancelled.', 2)


def setting(args, name, label, default, pattern, hint):
    supplied = getattr(args, name)
    if supplied is None and not args.yes:
        return ask(label, default, pattern, hint)
    value = default if supplied is None else supplied
    require(value is not None and re.fullmatch(pattern, value), f'Check --{name}. {hint}', 2)
    return value


def ask(label, default, pattern, hint):
    while True:
        value = prompt(label, default)
        if value is not None and re.fullmatch(pattern, value):
            return value
        print(hint, file=sys.stderr)


def site_settings(web, fpm, args, existing):
    if existing and args.origin is None:
        origin = h.php_policy()[0]
    else:
        origin = setting(args, 'origin', 'Webmail host (e.g. webmail.example.test)', None,
                         r'(?ai)(?:https://)?[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*/?',
                         'Enter a hostname or HTTPS URL without a path or port.')
        origin = 'https://' + origin.lower().removeprefix('https://').rstrip('/')
    server = web[0] if len(web) == 1 and args.web is None else setting(
        args, 'web', 'Web server (' + '/'.join(web) + ')', None if args.yes else web[0],
        '|'.join(web), 'Choose one of ' + ', '.join(web) + '.')
    require(server in web, 'Requested server not installed.')
    db = setting(args, 'database', 'Roundcube database', 'roundcube', r'[a-zA-Z0-9_]+',
                 'Use letters, digits and underscores only.')
    return {'origin': h.origin_ok(origin), 'web': server, 'fpm': fpm, 'database': db}


def schedule():
    return disk.read(h.ETC/'schedule.json', {'time':'03:00','delay':30})


def enable_updates():
    require(KEY.is_file(), 'Missing pinned signing key.')
    h.health(disk.read(h.CONFIG))
    disk.save(h.AUTO, schedule(), 0o644)
    try:
        h.system('enable','--now',h.TIMER)
    except BaseException:
        h.AUTO.unlink(missing_ok=True)
        raise


def web_config(site, vhost, snippet):
    """Only insert includes into unambiguous single-site HTTPS files."""
    web = site['web']
    apache = web == 'apache2'
    domain = site['origin'][8:]
    directory = Path('/etc')/web/'sites-available'
    candidates = [Path(vhost)] if vhost else list(directory.glob('*'))
    matches = []
    for path in candidates:
        if not path.is_absolute() or not path.is_file() or path.is_symlink() or path.resolve().parent != directory:
            continue
        text = path.read_text()
        name = 'ServerName' if apache else 'server_name'
        if re.search(r'(?mi)^\s*' + name + r'\s+' + re.escape(domain) + r'\s*;?\s*$', text):
            matches.append((path, text))
    require(len(matches) == 1, 'Select one HTTPS file with --vhost, or prepare the include manually.')
    path, text = matches[0]
    if str(snippet) in text:
        if apache:
            require('env=!mcpcube_private' in text, 'Exclude MCP requests in CustomLog.')
        return {}
    if apache:
        require(len(re.findall(r'(?i)<VirtualHost\b', text)) == 1 and
                re.search(r'(?i)<VirtualHost\s+[^>]*:443>', text), 'Add Apache include manually.')
        logs = re.findall(r'(?im)^[ \t]*CustomLog[^\n]*', text)
        require(logs and all(len(line.split()) == 3 for line in logs),
                'Configure Apache CustomLog exclusions and include manually.')
        for line in set(logs):
            text = text.replace(line, line + ' env=!mcpcube_private')
        text = re.sub(r'(?i)(<VirtualHost\s+[^>]*:443>)',
                      r'\1' + '\n    Include ' + str(snippet), text, count=1)
    else:
        require(len(re.findall(r'(?m)^\s*server\s*\{', text)) == 1
                and re.search(r'(?m)^\s*listen\s+(?:[^; ]*:)?443\b[^;]*\bssl\b', text),
                'Add the include manually in the correct TLS server block.')
        text = re.sub(r'(?m)^(\s*server\s*\{)', r'\1' + '\n    include ' + str(snippet) + ';',
                      text, count=1)
    return {path: text}


def prepare_fresh(tree, site, args):
    require(not h.FACTOR.exists(), 'Existing 2FA integration needs manual review.', 4)
    require(not any(p.exists() for p in POLICIES), 'Existing policy or key needs adoption.', 4)
    files = h.runtime_files(tree, site)
    web = h.web_files(tree, site)
    files.update(web)
    for path, data in files.items():
        require(not path.exists() or path.read_text() == data, 'Local configuration conflict: ' + str(path))
    files.update(web_config(site, args.vhost, next(iter(web))))
    text = h.RC_CONFIG.read_text()
    require('?>' not in text and 'mcpcube' not in text and 'twofactor_gauthenticator' not in text,
            'Review existing Roundcube plugin configuration.')
    files[h.RC_CONFIG] = text.rstrip() + '\n' + FACTOR_LINE + '\n' + PLUGIN_LINE + '\n'
    user = setting(args, 'mailbox', 'First allowed mailbox (blank keeps MCP closed)', '',
                   r'[a-zA-Z0-9_.+@-]*', 'Enter one exact username or leave blank.')
    if not args.yes and args.stage is None:
        print('0 Read only   1 Drafts and flags   2 Move, Trash and contacts\n'
              '3 Send and forward   4 Filters and vacation (includes all earlier stages)', file=sys.stderr)
    stage = setting(args, 'stage', 'Access stage', '0', '[0-4]', 'Choose a stage from 0 to 4.')
    downloads = setting(args, 'downloads', 'Attachment downloads (off/pilot/all)', 'off',
                        'off|pilot|all', 'Choose off, pilot or all.')
    policy = (tree/'config/mcpcube-policy.php').read_text().replace('https://webmail.example.test', site['origin'])
    if user:
        policy = policy.replace("'mailboxes' => []", f"'mailboxes' => ['{user}']")
        if downloads == 'pilot':
            policy = policy.replace("'download_pilot' => []", f"'download_pilot' => ['{user}']")
    files.update({h.POLICY: policy, h.KEY: base64.b64encode(secrets.token_bytes(32)) + b'\n',
                  FLAGS[0]: stage + '\n', FLAGS[1]: downloads + '\n', FLAGS[2]: user + '\n'})
    return files


def prepare_adoption(tree, args):
    require(all(p.is_file() for p in (h.KEY, h.POLICY, *FLAGS)), 'Missing existing configuration.')
    require(len(base64.b64decode(h.KEY.read_bytes().strip(), validate=True)) == 32, 'Invalid existing key.')
    current = {p.name: disk.digest(p) for p in (h.MCP, h.FACTOR)}
    if args.adopt:
        path = Path(args.adopt)
        require(path.is_absolute() and not path.is_symlink() and path.stat().st_uid == 0
                and not path.stat().st_mode & 0o077, 'Use a private root-owned adoption manifest.')
        data = disk.read(path)
        require(data['plugins'] == current and data['policy'] == disk.digest(h.POLICY),
                'Adoption manifest does not match installed files.', 4)
        if 'local' in data:
            local = path.parent/'mcpcube-local.php'
            require(not (h.CONF/local.name).exists() and disk.digest(local) == data['local'],
                    'Local settings changed. Review adoption again.', 4)
            h.run(['php', '-l', local])
            return {h.CONF/local.name: local.read_bytes()}
    else:
        known = {name:sha for sha,name in disk.read(tree/'cli/baseline.json').items()}
        require(current == known or all(disk.digest(tree/'plugins'/k) == v for k,v in current.items()),
                'Unknown local changes. Review files and supply a private --adopt manifest.', 4)
    return {}


def backup(site, version, changes=(), rollback=None):
    paths = [*CODE, *POLICIES, h.CONFIG, h.RC_CONFIG, *changes]
    return disk.snapshot(paths, lambda file: h.dump(site, file), version,
                         CODE if rollback is None else rollback)


def install_code(tree):
    with tempfile.TemporaryDirectory(dir=disk.STATE) as folder:
        runtime = Path(folder)/'runtime'
        shutil.copytree(tree/'cli', runtime/'cli', ignore=shutil.ignore_patterns('__pycache__'))
        shutil.copy2(tree/'compatibility.json', runtime)
        disk.swap(runtime, h.LIB)
    disk.atomic(h.BIN, (tree/'cli/roundcube-mcp').read_bytes(), 0o755)
    for name in (h.SERVICE, h.TIMER):
        disk.atomic(h.UNIT/name, (tree/'config'/name).read_bytes(), 0o644)
    for plugin in (h.FACTOR, h.MCP):
        source = tree/'plugins'/plugin.name
        if disk.digest(source) != disk.digest(plugin):
            disk.swap(source, plugin)


def recover():
    pending = disk.read(disk.PENDING)
    require(pending, 'No interrupted transaction.')
    site = pending['site']
    folder = disk.BACKUPS/pending['id']
    disk.restore(folder, pending['paths'])
    h.reload(site, pending['web'])
    if str(h.AUTO) in pending['paths'] and h.AUTO.exists():
        h.system('enable', '--now', h.TIMER)
    h.health(site, pending['enabled'])
    disk.finish()


def transaction(site, version, paths, operation, web=False, enabled=True, after=True):
    paths = list(dict.fromkeys(paths))
    folder = backup(site, version, paths)
    disk.save(disk.PENDING, {'site':site, 'paths':list(map(str, paths)), 'id':folder.name,
                             'web':web, 'enabled':enabled})
    try:
        operation()
        h.reload(site, web)
        h.health(site, after)
    except BaseException:
        try:
            recover()
        except BaseException:
            raise Error('Recovery incomplete. Inspect the schema and run rollback. Backup ' + folder.name, 7)
        raise
    disk.finish()
    return folder.name


def deploy(tree, site, current, files, fresh=False):
    meta = disk.read(tree/'compatibility.json')
    version = meta['version']
    h.check_source(tree)
    require(meta['format'] == 1 and 2 <= meta['schema'] <= 999 and
            all(v in meta[k] for k,v in h.platform().items()), 'Incompatible release.', 4)
    require((tree/'plugins/mcpcube/VERSION').read_text().strip() == version, 'Version mismatch.')
    h.health(site, not fresh)
    if fresh:
        marker = disk.STATE/'initializing'
        present = h.schema(site)
        require(not present or (marker.is_file() and marker.read_text() == site['database']
                                and len(present) in (5,7,8,9) and h.sql(site, 'SELECT COUNT(*) FROM mcpcube_agents') == '0'),
                'Existing MCP tables need review.', 4)
    def apply():
        if fresh:
            disk.atomic(disk.STATE/'initializing', site['database'])
        h.migrate(site, tree)
        for path, content in files.items():
            if path in POLICIES:
                h.config_file(path, content)
            elif path.exists():
                st = path.stat()
                disk.atomic(path, content, st.st_mode & 0o777, st.st_gid)
            else:
                disk.atomic(path, content, 0o600 if path.suffix == '.sql' else 0o644)
        if fresh:
            h.run(['php','-l',h.RC_CONFIG])
            h.run(['systemd-tmpfiles','--create','/etc/tmpfiles.d/mcpcube.conf',
                   '/etc/tmpfiles.d/mcpcube-downloads.conf'])
        install_code(tree)
        disk.save(h.CONFIG, site)
        disk.save(h.PUBLIC, {'version':version,'web':site['web'],'fpm':site['fpm']}, 0o644)
        prior = disk.read(disk.INSTALLED, {})
        local = h.CONF/'mcpcube-local.php'
        disk.save(disk.INSTALLED, {'version':version, 'files':disk.manifest(CODE[:-2]),
                  'adopted_local':disk.digest(local) if local in files else prior.get('adopted_local')})
    result = transaction(site, current, [*CODE, h.CONFIG, *files], apply, fresh, not fresh)
    (disk.STATE/'initializing').unlink(missing_ok=True)
    return result


def install(tree, args):
    runtime, fpm, web = h.dependencies()
    require(KEY.is_file() and not KEY.is_symlink() and KEY.stat().st_uid == 0 and
            not KEY.stat().st_mode & 0o022, 'Provision trusted /etc/roundcube-mcp/release.pub first.')
    state = disk.read(disk.INSTALLED)
    if state:
        disk.clean(state['files'])
        require(state['version'] == disk.read(tree/'compatibility.json')['version'],
                'Use roundcube-mcp update for managed installations.', 4)
        h.health(disk.read(h.CONFIG))
        return {'result':'already installed', 'version':state['version']}
    existing = h.MCP.exists()
    require(not args.adopt or existing, 'No existing installation to adopt.', 4)
    if not args.yes:
        print(f"Roundcube MCP setup\nDetected Roundcube {runtime['roundcube']}, PHP {runtime['php']} "
              f"({fpm}), {', '.join(web)}.\nPress Enter to accept a default. Ctrl+C cancels setup.", file=sys.stderr)
    site = site_settings(web, fpm, args, existing)
    files = prepare_adoption(tree, args) if existing else prepare_fresh(tree, site, args)
    require(not existing or (args.mailbox is None and args.stage is None and args.downloads is None
                             and not args.enable_updates), 'Adoption preserves local settings. Configure afterwards.', 2)
    require(not any(p.exists() for p in [h.LIB,h.BIN,h.UNIT/h.TIMER,h.UNIT/h.SERVICE]),
            'Previous CLI files found. Check backup and recovery status.')
    enable = args.enable_updates
    if not args.yes:
        if not existing and not enable:
            timing = schedule()
            answer = ask(f"Automatic compatible updates at {timing['time']} "
                         f"local + up to {timing['delay']} min? (y/n)", 'n', '(?i)y(es)?|no?', 'Choose y or n.')
            enable = answer.lower().startswith('y')
        print(f"\nReview installation\n{site['origin']} via {site['web']} and {fpm}, "
              f"database {site['database']}", file=sys.stderr)
        if existing:
            print('Adopt existing installation. Keep local policy and keys.', file=sys.stderr)
        else:
            print('Access limited to one mailbox.' if files[FLAGS[2]].strip() else 'MCP access closed.',
                  'Stage', files[FLAGS[0]].strip(), '| Downloads', files[FLAGS[1]].strip(),
                  '| Automatic updates', 'on' if enable else 'off', file=sys.stderr)
    for path in [*CODE,*files]:
        print('Manage ' + str(path), file=sys.stderr)
    confirm(args, 'Apply these changes and reload services?')
    backup_id = deploy(tree, site, 'unmanaged' if existing else 'fresh', files, not existing)
    if enable:
        try:
            enable_updates()
        except Exception:
            raise Error('Installation completed. Could not enable automatic updates. '
                        'Check roundcube-mcp auto-update status and retry with sudo roundcube-mcp auto-update enable.', 5)
    endpoint = site['origin'] + '/mcp/abeon'
    return {'result':'installed','backup':backup_id,'endpoint':endpoint,
            'client':f'codex mcp add mcpcube --url {endpoint} && codex mcp login mcpcube'}
