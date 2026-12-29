#!/bin/bash
# Provision a disposable GitHub-hosted Ubuntu runner. Never run on an existing site.
set -euo pipefail
[[ ${GITHUB_ACTIONS:-} == true && ${RUNNER_ENVIRONMENT:-} == github-hosted && $EUID == 0 ]]
[[ ! -e /etc/roundcube/mcpcube.key && ! -e /etc/roundcube-mcp && ! -e /usr/local/bin/roundcube-mcp ]]
cd "$(dirname "$0")/.."
web=$1
[[ $web == nginx || $web == apache2 ]]
export PATH=/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
update-alternatives --set php /usr/bin/php8.3
systemctl start mariadb cron php8.3-fpm
mariadb -e "CREATE DATABASE rc_test; CREATE USER 'rc_test'@'localhost' IDENTIFIED BY 'dummy'; GRANT ALL ON rc_test.* TO 'rc_test'@'localhost'"
mariadb rc_test </var/lib/roundcube/SQL/mysql.initial.sql
cat >/etc/roundcube/config.inc.php <<'PHP'
<?php
$config['db_dsnw'] = 'mysql://rc_test:dummy@localhost/rc_test';
$config['imap_host'] = 'ssl://webmail.example.test:1993';
$config['plugins'] = [];
$config['des_key'] = trim(file_get_contents('/etc/roundcube/test.key'));
$config['language'] = 'en_US';
$config['skin'] = 'elastic';
PHP
openssl rand -hex 12 > /etc/roundcube/test.key
chown root:www-data /etc/roundcube/test.key
chmod 0640 /etc/roundcube/test.key
chmod 0640 /etc/roundcube/config.inc.php
chown root:www-data /etc/roundcube/config.inc.php
crt=/usr/local/share/ca-certificates/roundcube-test.crt
key=/etc/ssl/private/roundcube-test.key
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=webmail.example.test \
    -addext subjectAltName=DNS:webmail.example.test -keyout "$key" -out "$crt" 2>/dev/null
update-ca-certificates
if [[ $web == nginx ]]; then
    systemctl stop apache2 || true
    cat >/etc/nginx/sites-available/webmail <<'NGINX'
server {
    listen 127.0.0.1:443 ssl;
    server_name webmail.example.test;
    root /var/lib/roundcube;
    ssl_certificate /usr/local/share/ca-certificates/roundcube-test.crt;
    ssl_certificate_key /etc/ssl/private/roundcube-test.key;
    index index.php;
    location = /index.php {
        include fastcgi.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }
}
NGINX
    ln -s /etc/nginx/sites-available/webmail /etc/nginx/sites-enabled/
else
    systemctl stop nginx || true
    echo 'Listen 127.0.0.1:443' >/etc/apache2/ports.conf
    a2dissite 000-default || true
    a2enmod ssl rewrite proxy_fcgi setenvif
    a2enconf php8.3-fpm
    cat >/etc/apache2/sites-available/webmail.conf <<'APACHE'
<VirtualHost 127.0.0.1:443>
    ServerName webmail.example.test
    SSLEngine on
    SSLCertificateFile /usr/local/share/ca-certificates/roundcube-test.crt
    SSLCertificateKeyFile /etc/ssl/private/roundcube-test.key
    DocumentRoot /var/lib/roundcube
    CustomLog /dev/null combined
    <Directory /var/lib/roundcube>
        Options FollowSymLinks
        Require all granted
    </Directory>
</VirtualHost>
APACHE
    a2ensite webmail
    apache2ctl configtest
fi
if ! systemctl restart "$web"; then
    journalctl -u "$web" -n 25 --no-pager
    exit 1
fi
install -d -m 0755 /etc/roundcube-mcp
dir=$(mktemp -d)
trap 'rm -rf -- "$dir"' EXIT
minisign -G -W -p /etc/roundcube-mcp/release.pub -s "$dir/key" >/dev/null
if [[ $web == nginx ]]; then
    bash .ci-previous/scripts/prepare-2fa.sh .ci-2fa
    python3 .ci-previous/scripts/package.py v2.1.0 "$dir"
else
    python3 scripts/package.py "v$(cat plugins/mcpcube/VERSION)" "$dir"
fi
minisign -Sm "$dir/SHA256SUMS" -s "$dir/key"
for pass in 1 2; do
    echo "Install pass $pass"
    if [[ $web == apache2 && $pass == 1 ]]; then
        printf '%s\n' webmail.example.test rc_test pilot@example.test 0 off n y |
            bash "$dir/install.sh" --web "$web"
    else
        bash "$dir/install.sh" --web "$web" --origin https://webmail.example.test \
            --database rc_test --mailbox pilot@example.test --yes
    fi
done
roundcube-mcp doctor
# Check the installed command with a real unprivileged UID and an offline release index.
test "$(stat -c %a /var/lib/roundcube-mcp)" = 700
runuser -u nobody -- python3 -IB - check-update --json <<'PYTEST'
import os,sys
sys.path.insert(0,'/usr/local/lib/roundcube-mcp/cli')
import main,releases
assert os.geteuid() != 0 and not os.access('/var/lib/roundcube-mcp', os.X_OK)
releases.versions = lambda temp: []
sys.exit(main.main())
PYTEST
roundcube-mcp backup
roundcube-mcp configure --stage 4 --downloads all --yes
# Simulate only the remote transport. Use real signatures, services and rollback.
if [[ $web == nginx ]]; then
    version=2.1.0
else
    version=$(cat plugins/mcpcube/VERSION)
    python3 - "$dir" <<'PYTEST'
from pathlib import Path
import json
p=Path("compatibility.json")
meta=json.loads(p.read_bytes())
major,minor,patch=meta["version"].split(".")
meta["version"]=f"{major}.{minor}.{int(patch)+1}"
p.write_text(json.dumps(meta))
Path("plugins/mcpcube/VERSION").write_text(meta["version"]+"\n")
PYTEST
fi
next=$(cat plugins/mcpcube/VERSION)
python3 scripts/package.py "v$next" "$dir/next"
minisign -Sm "$dir/next/SHA256SUMS" -s "$dir/key"
sha256sum /etc/roundcube/{mcpcube.key,mcpcube-stage,mcpcube-downloads,mcpcube-policy.php} > "$dir/preserved"
roundcube-mcp auto-update enable
python3 -IB - "$dir/next" "$next" <<'PYTEST'
import sys,shutil,json
from pathlib import Path
sys.path.insert(0,'/usr/local/lib/roundcube-mcp/cli')
import main,releases
assets=Path(sys.argv[1])
version=sys.argv[2]
def fetch(url,dest,*args):
    if url.startswith('https://api.github.com/'):
        dest.write_text(json.dumps([{'draft':False,'prerelease':False,'tag_name':'v'+version}]))
    else:
        shutil.copyfile(assets/dest.name,dest)
releases.fetch=fetch
for command in (['update','--version',version,'--dry-run'], ['auto-update','run']):
    args=main.parser().parse_args(command)
    result=main.dispatch(args)
    assert result['available']==version
PYTEST
roundcube-mcp version | grep -Fx "version = $next"
roundcube-mcp doctor
sha256sum --quiet -c "$dir/preserved"
roundcube-mcp auto-update configure --time 03:00 --delay 30
roundcube-mcp auto-update enable
systemctl is-active roundcube-mcp-update.timer
runuser -u nobody -- /usr/local/bin/roundcube-mcp auto-update status --json |
    python3 -c 'import json,sys; s=json.load(sys.stdin); assert s["enabled"] and s["timer_active"] is True'
roundcube-mcp auto-update disable
runuser -u nobody -- /usr/local/bin/roundcube-mcp auto-update status --json |
    python3 -c 'import json,sys; s=json.load(sys.stdin); assert not s["enabled"] and s["timer_active"] is False'
roundcube-mcp auto-update run --json | grep -q disabled
# Only loopback and synthetic accounts on the disposable runner.
echo '127.0.0.1 webmail.example.test' >> /etc/hosts
systemctl stop dovecot
install -d -o nobody -g nogroup /var/tmp/rc-browser
cat >/etc/dovecot/dovecot.conf <<'DOVE'
protocols = imap
listen = 127.0.0.1
ssl = required
ssl_cert = </usr/local/share/ca-certificates/roundcube-test.crt
ssl_key = </etc/ssl/private/roundcube-test.key
disable_plaintext_auth = yes
mail_location = maildir:~/Maildir
service imap-login {
  inet_listener imap {
    port = 0
  }
  inet_listener imaps {
    port = 1993
    ssl = yes
  }
}
passdb {
  driver = static
  args = password=fixture-only
}
userdb {
  driver = static
  args = uid=nobody gid=nogroup home=/var/tmp/rc-browser
}
DOVE
systemctl start dovecot
if ! runuser -u runner -- env NODE_PATH="$BROWSER_TEST/node_modules" node tests/browser.js; then
    # Show execution errors on this synthetic machine without session or OAuth data.
    grep -hE 'PHP (Fatal|Warning)|SQL Error' /var/log/roundcube/errors* /var/log/nginx/error.log /var/log/apache2/error.log 2>/dev/null | cut -d, -f1 | tail -10 || true
    exit 1
fi
state='SELECT SHA2(preferences,256) FROM users; SELECT COUNT(*) FROM mcpcube_passkeys; SELECT COUNT(*) FROM mcpcube_agents'
mariadb -BN rc_test -e "$state" > "$dir/auth-state"
roundcube-mcp rollback --yes
roundcube-mcp version | grep -Fx "version = $version"
roundcube-mcp doctor
mariadb -BN rc_test -e "$state" | cmp "$dir/auth-state" -
sha256sum --quiet -c "$dir/preserved"
roundcube-mcp uninstall --yes
test -f /etc/roundcube/mcpcube.key
test -d /var/lib/roundcube/plugins/twofactor_gauthenticator
