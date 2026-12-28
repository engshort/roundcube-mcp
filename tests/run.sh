#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")/.."
source tests/bootstrap.sh
cp config/mcpcube-policy.php "$dir/"
php tests/local.php closed
echo pilot@example.test > "$dir/mcpcube-2fa-enabled"
for t in enroll enroll_other enroll_alias; do php tests/local.php "$t"; done
php tests/local.php enroll_check > "$dir/check"
echo 'OK TOTP registration check over POST with test credentials'
php tests/local.php pilot_403 > "$dir/blocked"
grep -q access_denied "$dir/blocked"
php tests/local.php closed_request > "$dir/closed"
grep -q '"error":"access_denied"' "$dir/closed"
echo 'OK closed MCP returns 403 with only mcpcube loaded'
sed -i "s|'mailboxes' => \\[\\]|'mailboxes' => ['pilot@example.test']|;s|/run/mcpcube|$dir/runtime|" "$dir/mcpcube-policy.php"
php tests/local.php tools | tee "$dir/tools-output"
grep -q "protocol smoke tests passed" "$dir/tools-output"
for test in metadata auth missing wronghost legacy; do php tests/local.php "$test" > "$dir/$test"; done
python3 - "$dir" <<'PY'
import json,sys,pathlib
def read(n):return json.loads((pathlib.Path(sys.argv[1])/n).read_text())
assert read('metadata')['resource']=='https://webmail.example.test/mcp/abeon'
assert read('auth')['scopes_supported']==['mail.read']
assert read('auth')['code_challenge_methods_supported']==['S256']
assert read('missing')['error']['code']==-32001
assert read('wronghost')=={'closed':True}
assert read('legacy')=={'error':'not_found'}
print('OK discovery, PKCE metadata, missing token, other host and legacy endpoint')
PY
python3 - <<'PY'
import json,subprocess
def run(mode, data=''):
    return subprocess.check_output(['php','tests/local.php','grant_'+mode],input=data,text=True)
run('start')
code=run('approve')
token=json.loads(run('exchange',code))
assert token['scope']=='mail.read' and 0<token['expires_in']<=900
assert json.loads(run('exchange',code))['error']=='invalid_grant'
new=json.loads(run('refresh',token['refresh_token']))
assert new['access_token']!=token['access_token']
assert json.loads(run('refresh',token['refresh_token']))['error']=='invalid_grant'
assert json.loads(run('refresh',new['refresh_token']))['error']=='invalid_grant'
print("OK SQLite fixture: OAuth request, approval logic, code exchange, refresh rotation and revocation")
PY

first=first@example.test
second=second@alternate.test
cp tests/fixtures/before.php "$dir/mcpcube-policy.php"
cp tests/fixtures/before-2fa "$dir/mcpcube-2fa-enabled"
php tests/local.php multi "$first" 1 1
php tests/local.php multi "$second" 0 0
cp tests/fixtures/after-2fa "$dir/mcpcube-2fa-enabled"
php tests/local.php multi "$first" 1 1
php tests/local.php multi "$second" 1 0
cp tests/fixtures/after.php "$dir/mcpcube-policy.php"
php tests/local.php multi "$first" 1 1
php tests/local.php multi "$second" 1 1
php tests/local.php multi "else@alternate.test" 0 0
php tests/local.php multi "second@alternate.test.test" 0 0
php tests/local.php multi "$second" 0 0 webmail.alternate.test
echo 'OK båda adresserna, registrering före MCP, exakt matchning och avgränsning till webmail.example.test'
cp tests/fixtures/all.php "$dir/mcpcube-policy.php"
sed -i "s|/run/mcpcube|$dir/runtime|;s|/var/lib/mcpcube/credentials|$dir/disk|" "$dir/mcpcube-policy.php"
for name in "$first" "$second" "support@route.test" "new@future.example" "user-$(date +%s)@new.example"; do
    php tests/local.php multi "$name" 1 1
done
php tests/local.php multi 'new@future.example' 0 0 webmail.alternate.test
php tests/local.php multi '' 0 0
echo 'OK existing and future users, including new domains, on webmail.example.test'
php tests/local.php routes
php tests/local.php webmail
php tests/local.php unconfigured > "$dir/unconfigured"
grep -q 'enable 2FA' "$dir/unconfigured"
php tests/local.php saved > "$dir/saved"
grep -q 'Sign out of webmail' "$dir/saved"
echo 'OK 403 before setup and after setup without verified login'
php tests/local.php otp
php tests/local.php tools | tee "$dir/tools-output"
grep -q "protocol smoke tests passed" "$dir/tools-output"
echo 'OK read-only tools and OAuth settings with all_users enabled'
mv "$dir/fixture.sqlite" "$dir/old-fixture.sqlite"
python3 - "$dir" <<'PY'
import json,subprocess,sys,sqlite3,pathlib,shutil,os,time
d=pathlib.Path(sys.argv[1])
def run(mode, data=''):
    return subprocess.check_output(['php','tests/local.php','grant_'+mode],input=data,text=True)
run('start')
code=run('approve')
token=json.loads(run('exchange',code))
assert token['scope']=='mail.read' and 0<token['expires_in']<=900
db=sqlite3.connect(d/'fixture.sqlite')
def term():
    return db.execute('select unixepoch(expires)-unixepoch(created) from mcpcube_agents').fetchone()[0]
assert term()==7776000
shutil.rmtree(d/'runtime')
(d/'runtime').mkdir(mode=0o700)
cred,=list((d/'disk').glob('*'))
when=time.time()-89*86400
os.utime(cred,(when,when))
new=json.loads(run('refresh',token['refresh_token']))
assert new['access_token']!=token['access_token'] and term()==7776000
db.execute("update mcpcube_agents set expires=datetime('now','+90 seconds')")
db.commit()
last=json.loads(run('refresh',new['refresh_token']))
assert 0<last['expires_in']<=90
db.execute("update mcpcube_agents set expires=datetime('now','-1 second')")
db.commit()
assert json.loads(run('refresh',last['refresh_token']))['error']=='invalid_grant'
print('OK 90 days in SQL, renewal with empty /run, 89-day file, unchanged expiry and final token cap')
PY
touch -d '7776001 seconds ago' "$dir/disk/expired"
touch -d '7775970 seconds ago' "$dir/disk/current"
minutes=$(awk '$7=="/usr/bin/find" && $8=="/var/lib/mcpcube/credentials" && $13=="-mmin" {print $14}' config/mcpcube-credentials)
[[ $minutes == +129600 ]]
find "$dir/disk" -maxdepth 1 -type f -mmin "$minutes" -delete
[[ -f $dir/disk/current && ! -f $dir/disk/expired ]]
echo 'OK cleanup at 90 days'
php -d memory_limit=128M tests/local.php downloads
python3 tests/invoice.py
