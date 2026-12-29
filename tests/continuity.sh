#!/bin/bash
# Optional argument is a prepared previous release's mcpcube directory.
set -euo pipefail
cd "$(dirname "$0")/.."
source tests/bootstrap.sh
cp tests/fixtures/all.php "$dir/mcpcube-policy.php"
sed -i "s|/run/mcpcube|$dir/runtime|;s|/var/lib/mcpcube/credentials|$dir/disk|" "$dir/mcpcube-policy.php"
echo 4 >"$dir/mcpcube-stage"
echo all >"$dir/mcpcube-downloads"
echo pilot@example.test >"$dir/mcpcube-2fa-enabled"
unlink "$dir/plugins/mcpcube"
cp -a "${1:-plugins/mcpcube}" "$dir/plugins/mcpcube"
printf '2.0.0\n' > "$dir/plugins/mcpcube/VERSION"
cat >"$dir/mcpcube-local.php" <<'PHP'
<?php
return ['server_name'=>'Example Mail', 'imap_routes_ignore_case'=>['alternate@example.test'=>'ssl://imap.example.test:993'],
        'download_pilot'=>['pilot@example.test'], 'all_users'=>false];
PHP
python3 -B - "$dir" <<'PY'
import os,json,subprocess,sys
from pathlib import Path
sys.path.insert(0,'cli')
import storage as disk
disk.STATE=Path(sys.argv[1])
disk.BACKUPS=disk.STATE/'backups'
plugin=disk.STATE/'plugins/mcpcube'
os.environ['TEST_GRANT']='mail.flags'
def run(mode, value=''):
    return subprocess.check_output(['php','tests/local.php','grant_'+mode],input=value,text=True)
def refresh(token):
    result=json.loads(run('refresh',token['refresh_token']))
    assert result['scope']=='mail.read mail.flags'
    return result
run('start')
initial=json.loads(run('exchange',run('approve')))
snapshot=disk.snapshot([plugin],lambda path:None,'2.0.0',[plugin])
disk.swap(Path('plugins/mcpcube'),plugin)
subprocess.run(['php','-r',"""
define('RCUBE_CONFIG_DIR',getenv('ROUNDCUBE_CONFIG_DIR').'/');
require RCUBE_CONFIG_DIR.'plugins/mcpcube/lib/mcpcube_policy.php';
if (mcpcube_policy::serverName()!=='Example Mail' || !mcpcube_policy::allUsers()
    || !mcpcube_policy::downloadPilot('pilot@example.test')
    || mcpcube_policy::imapHost('Alternate@example.test','')!=='ssl://imap.example.test:993') exit(1);
"""],check=True)
rotated=refresh(initial)
disk.restore(snapshot)
current=refresh(rotated)
assert json.loads(run('refresh',rotated['refresh_token']))['error']=='invalid_grant'
disk.swap(Path('plugins/mcpcube'),plugin)
assert json.loads(run('refresh',current['refresh_token']))['error']=='invalid_grant'
print('OK OAuth scopes, refresh, revocation and local settings across directory swaps')
PY
