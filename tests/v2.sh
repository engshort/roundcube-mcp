#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")/.."
source tests/bootstrap.sh
cp tests/fixtures/all.php "$dir/mcpcube-policy.php"
sed -i "s|/run/mcpcube|$dir/runtime|;s|/var/lib/mcpcube/credentials|$dir/disk|" "$dir/mcpcube-policy.php"
echo all >"$dir/mcpcube-downloads"
echo 4 >"$dir/mcpcube-stage"
echo 'pilot@example.test' > "$dir/mcpcube-2fa-enabled"
cat > "$dir/sieve.conf" <<EOF
dovecot_config_version = 2.4.0
dovecot_storage_version = 2.4.0
base_dir=$dir
state_dir=$dir
log_path=/dev/stderr
EOF
php -d memory_limit=128M tests/local.php v2
for f in "$dir"/*.sieve; do sievec -c "$dir/sieve.conf" "$f" "$f.bin"; done
echo 'OK Sieve compiler'
python3 - <<'PY'
import os,json,subprocess
def run(mode,data=''):
    return subprocess.check_output(['php','tests/local.php','grant_'+mode],input=data,text=True)
os.environ['TEST_SCOPE']='mail.send mail.read mail.flags mail.drafts'
os.environ['TEST_GRANT']='mail.flags mail.drafts'
run('start')
token=json.loads(run('exchange',run('approve')))
assert token['scope']=='mail.read mail.flags mail.drafts'
token=json.loads(run('refresh',token['refresh_token']))
assert token['scope']=='mail.read mail.flags mail.drafts'
print('OK granted subset survives code exchange and token rotation without mail.send')
PY
