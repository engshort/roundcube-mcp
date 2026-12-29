"""Debian/Ubuntu package layout. Never source PHP configuration as root."""
import grp
from pathlib import Path
import re
import shutil
import subprocess
import json
from releases import require
import storage as disk

RC = Path('/var/lib/roundcube')
CONF = Path('/etc/roundcube')
ETC = Path('/etc/roundcube-mcp')
LIB = Path('/usr/local/lib/roundcube-mcp')
BIN = Path('/usr/local/bin/roundcube-mcp')
UNIT = Path('/etc/systemd/system')
TIMER = 'roundcube-mcp-update.timer'
SERVICE = 'roundcube-mcp-update.service'
MCP = RC/'plugins/mcpcube'
FACTOR = RC/'plugins/twofactor_gauthenticator'
POLICY = CONF/'mcpcube-policy.php'
KEY = CONF/'mcpcube.key'
RC_CONFIG = CONF/'config.inc.php'
CONFIG = ETC/'site.json'
AUTO = ETC/'automatic'
PUBLIC = ETC/'status.json'
TABLES = {
    'agents': 'id user_id credential_key token_hash imap_host label scopes created expires last_used revoked',
    'device_codes': 'id device_code user_code client_label requested_scopes status user_id created expires last_polled poll_interval oauth_request_id',
    'oauth_clients': 'client_id client_name redirect_uris created',
    'oauth_requests': 'request_id client_id redirect_uri code_challenge state scope resource created expires',
    'oauth_codes': 'id code_hash request_id client_id redirect_uri code_challenge scope access_ciphertext access_expires expires used',
    'operations': 'op_id account_id tool fingerprint outcome receipt created_at',
    'audit_log': 'account_id agent_id tool op_id outcome created_at',
    'passkeys': 'credential_hash user_id enrollment label record_json revision created_at last_used',
    'challenges': 'challenge_hash expires',
}


def run(args, data=None, output=subprocess.PIPE, timeout=60):
    result = subprocess.run(args, input=data, stdout=output, stderr=subprocess.PIPE, timeout=timeout)
    require(result.returncode == 0, f'{Path(args[0]).name} failed (exit {result.returncode}).', 5)
    return (result.stdout or b'').decode().strip()


def system(*args):
    return run(['systemctl', *args])


def platform():
    ini = (RC/'program/include/iniset.php').read_text()
    match = re.search(r"define\('RCMAIL_VERSION',\s*'(\d+\.\d+)\.", ini)
    require(match, 'Cannot detect Roundcube version.')
    return {'php': run(['php', '-r', 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;']),
            'roundcube': match[1]}


def dependencies():
    for tool in ('php', 'curl', 'mariadb', 'mariadb-dump', 'systemctl', 'minisign'):
        require(shutil.which(tool), 'Missing dependency: ' + tool)
    require(RC_CONFIG.is_file() and (RC/'index.php').is_file(), 'Roundcube not found.')
    modules = set(run(['php', '-m']).lower().split())
    missing = {'posix', 'openssl', 'curl', 'mbstring', 'fileinfo', 'zip', 'dom', 'pdo_mysql'} - modules
    require(not missing, 'Missing PHP extensions: ' + ', '.join(sorted(missing)))
    web = [name for name in ('nginx', 'apache2') if shutil.which(name)]
    require(web, 'Install Nginx or Apache with PHP-FPM.')
    runtime = platform()
    fpm = 'php' + runtime['php'] + '-fpm'
    require(Path('/run/php/' + fpm + '.sock').is_socket(), 'Check default PHP-FPM socket.')
    return runtime, fpm, web


def php_policy():
    # The policy may contain executable PHP. Read only the fields needed for probes.
    code = r'''
    $p=require $argv[1];
    require $argv[2];
    define("RCUBE_CONFIG_DIR",dirname($argv[1])."/");
    echo json_encode([$p["origin"],!empty($p["all_users"]) || !empty($p["mailboxes"]),
                      mcpcube_scopes::available()]);
    '''
    return json.loads(run(['runuser', '-u', 'www-data', '--', 'php', '-r', code,
                           POLICY, MCP/'lib/mcpcube_scopes.php']))


def origin_ok(origin):
    require(re.fullmatch(r'https://[a-z0-9][a-z0-9.-]*', origin), 'Expected a lowercase HTTPS origin.')
    return origin


def probe(origin, path='', post=False):
    domain = origin_ok(origin)[8:]
    args = ['curl', '-q', '--silent', '--noproxy', '*', '--resolve', f'{domain}:443:127.0.0.1',
            '--max-time', '10', '--max-filesize', '1048576', '-w', '\n%{http_code}']
    result = run(args + (['-X', 'POST'] if post else []) + [origin + path])
    body, _, code = result.rpartition('\n')
    return int(code), body


def health(site, enabled=True):
    for service in ('cron', site['fpm'], site['web']):
        system('is-active', '--quiet', service)
    syntax(site)
    origin = site['origin']
    code, body = probe(origin)
    require(code == 200 and 'login-form' in body, 'Roundcube login check failed.')
    if not enabled:
        return
    actual, active, scopes = php_policy()
    require(actual == origin, 'Policy origin mismatch.')
    status, body = probe(origin, '/mcp/abeon', True)
    require(status == (401 if active else 403), 'Unexpected MCP response.')
    if active:
        status, body = probe(origin, '/.well-known/oauth-protected-resource/mcp/abeon')
        meta = json.loads(body)
        require(status == 200 and meta.get('resource') == origin + '/mcp/abeon'
                and meta.get('scopes_supported') == scopes, 'Unexpected OAuth metadata.')
    expected = 9 if (FACTOR/'Passkeys.php').is_file() else 7
    require(len(schema(site)) >= expected, 'Incomplete MCP schema.')
    if expected == 9:
        run(['php', '-r', 'require $argv[1]; RoundcubePasskeys::serializer();', FACTOR/'Passkeys.php'])


def syntax(site):
    run(['nginx', '-t'] if site['web'] == 'nginx' else ['apache2ctl', 'configtest'])


def reload(site, web=False):
    system('daemon-reload')
    if web:
        syntax(site)
        system('reload', site['web'])
    system('reload', site['fpm'])
    # Let graceful workers retire before checking the new code.
    import time
    time.sleep(3)


def sql(site, query):
    db = site['database']
    require(re.fullmatch('[a-zA-Z0-9_]+', db), 'Invalid database name.')
    return run(['mariadb', '--protocol=socket', '--connect-timeout=5', '-BN', db],
               query.encode(), timeout=120)


def schema(site):
    rows = sql(site, """SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA=DATABASE() AND (TABLE_NAME='users' OR LEFT(TABLE_NAME,8)='mcpcube_');""")
    tables = {}
    for row in rows.splitlines():
        table, col = row.split('\t')
        tables.setdefault(table, set()).add(col)
    require('user_id' in tables.get('users', ()), 'Expected unprefixed Roundcube tables.')
    present = []
    for suffix, columns in TABLES.items():
        name = 'mcpcube_' + suffix
        if name in tables:
            require(set(columns.split()) <= tables[name], 'Unexpected schema for ' + name)
            present.append(name)
    return present


def dump(site, file):
    tables = schema(site)
    if tables:
        with file.open('xb') as out:
            run(['mariadb-dump', '--protocol=socket', '--single-transaction', '--quick',
                 site['database'], *tables], output=out, timeout=300)
        require(file.stat().st_size > 0, 'Empty database backup.')


def migrate(site, tree):
    present = schema(site)
    require(len(present) in (0, 5, 7, 8, 9) and present == ['mcpcube_' + t for t in TABLES][:len(present)],
            'Partial migration detected. Check the schema before retrying.', 4)
    if not present:
        sql(site, (tree/'mysql.initial.sql').read_text())
    if len(present) < 7:
        sql(site, (tree/'migration-002.sql').read_text())
    require(len(schema(site)) >= 7, 'Migration incomplete.')
    # MariaDB DDL can commit each statement. Record only verified completed steps.
    journal = disk.STATE/'schema.json'
    completed = disk.read(journal, {'completed':[1, 2]})['completed']
    target = disk.read(tree/'compatibility.json')['schema']
    require(completed == list(range(1, len(completed)+1)) and len(completed) <= target,
            'Schema is newer than this release or migration journal is inconsistent.', 4)
    disk.save(journal, {'completed':completed})
    for step in range(len(completed)+1, target+1):
        script = tree/f'migration-{step:03d}.sql'
        probe = tree/f'migration-{step:03d}.check.sql'
        require(script.is_file() and probe.is_file(), 'Missing migration or verification query.', 4)
        check = probe.read_text()
        if sql(site, check) != '1':
            sql(site, script.read_text())
        require(sql(site, check) == '1', 'Incomplete migration ' + str(step), 7)
        completed.append(step)
        disk.save(journal, {'completed':completed})


def check_source(tree):
    for name in ('mcpcube', 'twofactor_gauthenticator'):
        root = tree/'plugins'/name
        require(disk.digest(root) and (root/(name + '.php')).is_file(), 'Missing plugin ' + name)
        for file in root.rglob('*'):
            if file.suffix in ('.inc', '.php') and 'vendor' not in file.parts:
                run(['php', '-l', file])
    subprocess.run(['sha256sum', '--quiet', '-c', tree/'scripts/2fa.sha256'],
                   cwd=tree/'plugins/twofactor_gauthenticator', check=True, capture_output=True)


def config_file(path, content):
    disk.atomic(path, content, 0o640, grp.getgrnam('www-data').gr_gid)


def runtime_files(tree, site):
    files = {}
    for suffix in ('mcpcube', 'mcpcube-downloads'):
        files[Path('/etc/tmpfiles.d')/(suffix+'.conf')] = (tree/'config'/(suffix+'.tmpfiles')).read_text()
    for job in ('mcpcube', 'mcpcube-downloads', 'mcpcube-v2'):
        text = (tree/'config'/(job+'.cron')).read_text()
        files[Path('/etc/cron.d')/job] = text.replace('socket roundcube ', 'socket ' + site['database'] + ' ')
    files[CONF/'mcpcube-cleanup.sql'] = (tree/'cleanup.sql').read_text()
    return files


def web_files(tree, site):
    conf = tree/'config'
    domain = origin_ok(site['origin'])[8:]
    if site['web'] == 'apache2':
        return {Path('/etc/apache2/mcpcube.conf'):
                (conf/'mcpcube-apache.conf').read_text().replace('webmail.example.test', domain)}
    return {Path('/etc/nginx')/location/name:
            (conf/name).read_text().replace('webmail.example.test', domain).replace('php8.4-fpm', site['fpm'])
            for location, name in [('snippets','mcpcube.conf'), ('snippets','mcpcube-fastcgi.conf'),
                                   ('conf.d','mcpcube-limits.conf')]}
