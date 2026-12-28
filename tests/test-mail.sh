#!/bin/bash
set -euo pipefail
umask 077
cd -- "$(dirname -- "$0")/.."
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
python3 pilot/make-invoice.py "$work"
mv "$work/bilagetest.eml" "$work/alternate.eml"
mv "$work/facit.txt" "$work/alternate-facit.txt"
python3 pilot/make-invoice.py "$work" 
cat >"$work/mock" <<'PY'
#!/usr/bin/python3
import sys,email, pathlib, os
a=sys.argv[1:]
if a[:2]==['-f','flow']: a=a[2:]
user=a[a.index('-u')+1]
assert user in ('first@example.test','second@alternate.test')
base=pathlib.Path(__file__).parent/user
base.mkdir(exist_ok=True)
folder=a[a.index('mailbox')+1] if a[0]=='search' else (a[a.index('-m')+1] if a[0]=='save' else a[-1])
assert folder in ('Roundcube-MCP-test','INBOX.Roundcube-MCP-test')
box=base/folder
if a[:2]==['mailbox','status']:
    if box.is_dir() and not os.getenv('SIMULATE_MISSING'):
        print(folder+' uidvalidity=123')
elif a[:2]==['mailbox','list']:
    if box.is_dir() and (box/'subscribed').exists():print(folder)
elif a[:2]==['mailbox','create']:
    assert folder.startswith('INBOX.')
    box.mkdir()
    if '-s' in a:(box/'subscribed').touch()
elif a[:2]==['mailbox','subscribe']:
    (box/'subscribed').touch()
elif a[0]=='save':
    assert folder.startswith('INBOX.') and not os.getenv('SIMULATE_MISSING')
    with (box/'test.eml').open('xb') as f:f.write(sys.stdin.buffer.read())
elif a[0]=='search':
    if (box/'test.eml').is_file() and a[-1]!='seen':
        assert email.message_from_bytes((box/'test.eml').read_bytes())['Message-ID']==a[-1]
        print('test 123')
else:raise ValueError(a)
PY
chmod 700 "$work/mock"
sed -e "s|^adm=/usr/bin/doveadm|adm=$work/mock|" -e "s|^\[\[ .EUID .*|true|" "${1:-pilot/test-mail.sh}" > "$work/test.sh"
! grep -q '/usr/bin/doveadm' "$work/test.sh" || exit 1
grep -Fxq "adm=$work/mock" "$work/test.sh"
bash -n "$work/test.sh"
if bash "$work/test.sh" --check >/dev/null 2>&1; then exit 1; fi
if SIMULATE_MISSING=1 bash "$work/test.sh" --prepare >/dev/null 2>&1; then exit 1; fi
test -z "$(find "$work" -name test.eml -print -quit)"
mkdir -p "$work/first@example.test/Roundcube-MCP-test"
bash "$work/test.sh" --prepare
bash "$work/test.sh" --prepare > "$work/repeat"
bash "$work/test.sh" --check > "$work/check"
test "$(grep -c oläst "$work/check")" -eq 2
test "$(grep '^Testnummer ' "$work/check" |sort -u |wc -l)" -eq 2
mv "$work/first@example.test/INBOX.Roundcube-MCP-test/test.eml" "$work/first@example.test/Roundcube-MCP-test/"
bash "$work/test.sh" --prepare > "$work/reuse"
test "$(find "$work" -name test.eml |wc -l)" -eq 2
echo 'OK mock Dovecot, inaccessible folder, INBOX prefix, existing import and no duplicates'
