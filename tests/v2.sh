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
from html.parser import HTMLParser
from pathlib import Path

def run(mode,data=''):
    return subprocess.check_output(['php','tests/local.php','grant_'+mode],input=data,text=True)

class Consent(HTMLParser):
    def __init__(self):
        super().__init__()
        self.options = {}
    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == 'input' and attrs.get('name') == '_scopes[]':
            self.options[attrs['value']] = 'checked' in attrs

def authorize(scope, expected, choices=''):
    if scope is None:
        os.environ.pop('TEST_SCOPE', None)
    else:
        os.environ['TEST_SCOPE'] = scope
    os.environ['TEST_GRANT'] = choices
    run('start')
    form = Consent()
    form.feed(run('consent'))
    assert form.options == {s: s == 'mail.read' for s in expected}, form.options
    token = json.loads(run('exchange', run('approve')))
    granted = ('mail.read ' + choices).strip()
    assert token['scope'] == granted
    assert json.loads(run('refresh',token['refresh_token']))['scope'] == granted

enabled = 'mail.read mail.flags mail.drafts mail.move mail.folders mail.trash contacts.read contacts.write mail.send mail.rules mail.vacation'.split()
authorize(None, enabled)
print('OK omitted scope offers all enabled scopes and defaults to mail.read')
authorize(None, enabled, 'mail.drafts mail.send')
print('OK omitted scope grants only checked extras through refresh')
disabled = Path(os.environ['ROUNDCUBE_CONFIG_DIR']) / 'mcpcube-disabled'
disabled.write_text('mail.send')
authorize('  ', [s for s in enabled if s != 'mail.send'])
disabled.unlink()
print('OK blank scope excludes disabled permissions')
authorize('mail.read', ['mail.read'])
print('OK explicit mail.read restricts consent to reading')
subset = 'mail.send mail.read mail.flags mail.drafts'
authorize(subset, subset.split(), 'mail.flags mail.drafts')
print('OK granted subset survives code exchange and token rotation without mail.send')
PY
