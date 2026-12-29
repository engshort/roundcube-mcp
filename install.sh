#!/bin/bash
set -euo pipefail
umask 077
cd -- "$(dirname -- "$0")"
unset ROUNDCUBE_CONFIG_DIR ROUNDCUBE_ROOT
if [[ $# == 0 || $1 == --install || $1 == --help ]]; then
    export PATH=/usr/sbin:/usr/bin:/sbin:/bin
    if [[ ${1:-} == --install ]]; then shift; fi
    if [[ ${1:-} == --recover ]]; then
        exec /usr/bin/python3 -I -B cli/main.py rollback
    fi
    exec /usr/bin/python3 -I -B cli/main.py install "$@"
fi
die() { echo "$*" >&2; exit 1; }
plugin=/var/lib/roundcube/plugins/mcpcube
stage=/etc/roundcube/mcpcube-stage
downloads=/etc/roundcube/mcpcube-downloads
cleanup=/etc/roundcube/mcpcube-cleanup.sql
cron=/etc/cron.d/mcpcube-v2
scratch=$(mktemp -d)
pending=no
trap 'rm -rf -- "$scratch"' EXIT

exchange() {
    python3 - "$1" "$2" <<'PY'
import os,sys,ctypes
lib=ctypes.CDLL(None,use_errno=True)
if lib.renameat2(-100,os.fsencode(sys.argv[1]),-100,os.fsencode(sys.argv[2]),2):
    raise OSError(ctypes.get_errno(),os.strerror(ctypes.get_errno()))
PY
}
prepare_plugin() {
    cp -a plugins/mcpcube "$1"
    find "$1" -type d -exec chmod 0755 {} +
    find "$1" -type f -exec chmod 0644 {} +
}
put_flag() {
    local tmp
    tmp=$(mktemp "$1.XXXXXX")
    printf '%s\n' "$2" >"$tmp"
    chmod 0644 "$tmp"
    mv -Tf "$tmp" "$1"
}
verify_web() {
    local code url host
    url=$(php -r '$p=require "/etc/roundcube/mcpcube-policy.php"; echo $p["origin"];') || return 1
    [[ $url =~ ^https://[a-z0-9.-]+$ ]] || return 1
    host=${url#https://}
    local -a probe=(curl --silent --show-error --noproxy '*' --resolve "$host:443:127.0.0.1" --max-time 10)
    "${probe[@]}" -f "$url/" | grep -F 'login-form' >/dev/null || return 1
    code=$("${probe[@]}" -X POST "$url/mcp/abeon" -o /dev/null -w '%{http_code}') || return 1
    [[ $code == 401 ]] || return 1
    "${probe[@]}" -f "$url/.well-known/oauth-protected-resource/mcp/abeon" |
        MCP_ORIGIN="$url" php -r 'require "plugins/mcpcube/lib/mcpcube_scopes.php";define("RCUBE_CONFIG_DIR","/etc/roundcube/");$r=json_decode(stream_get_contents(STDIN),true);if (($r["resource"]??null)!==getenv("MCP_ORIGIN")."/mcp/abeon" || ($r["scopes_supported"]??[])!==mcpcube_scopes::available()) exit(1);'
}
check_live() {
    [[ -d $plugin && ! -L $plugin && -f /etc/roundcube/mcpcube-policy.php ]] || die "Check Roundcube installation."
    [[ -f /etc/roundcube/mcpcube-2fa-enabled && -d /run/mcpcube-downloads ]] || die 'Kontrollera 2FA och tmpfs.'
    mariadb --protocol=socket --connect-timeout=3 roundcube -N -e 'SELECT scopes FROM mcpcube_agents LIMIT 0'
    systemctl is-active --quiet cron php8.4-fpm nginx
    nginx -t
    verify_web
}
flush_php() { systemctl reload php8.4-fpm && sleep 3; }
restore_code() {
    put_flag "$stage" 0
    exchange "$plugin" "$backup/previous"
    cp -a "$backup/downloads" "$downloads"
    rm -f -- "$stage" "$cron" "$cleanup"
    flush_php
}
finish() {
    local result=$?
    trap - EXIT INT TERM
    if [[ $pending == yes ]]; then
        echo "Återställer kod från $backup" >&2
        restore_code || echo "Kontrollera återställningen i $backup" >&2
        result=1
    fi
    rm -rf -- "$scratch"
    exit "$result"
}
[[ $# == 1 || $# == 2 ]] || die "Expected an option and at most one argument."
case "$*" in
    --test)
        bash tests/check.sh
        mkdir "$scratch/old"
        echo previous > "$scratch/old/version"
        prepare_plugin "$scratch/new"
        exchange "$scratch/old" "$scratch/new"
        diff -qr "$scratch/old" plugins/mcpcube
        exchange "$scratch/old" "$scratch/new"
        grep -qx previous "$scratch/old/version"
        echo 'OK simulerat byte och återställning'
        exit ;;
    --check-live) [[ $EUID == 0 ]] || die "Root required."; check_live; exit ;;
    --upgrade\ /*|--stage\ [0-4]|--rollback\ /var/lib/mcpcube-backups/v2-backup.*) [[ $# == 2 ]] || die "Missing argument." ;;
    *) die 'Använd --test, --check-live, --upgrade /PATH/TO/OLD/PLUGIN, --stage 0–4 eller --rollback KATALOG.' ;;
esac
[[ $EUID -eq 0 ]] || die "Root required."
[[ ! -e /var/lib/roundcube-mcp/installed.json ]] || die "Use roundcube-mcp on a managed installation."
exec 9>/run/lock/mcpcube-upgrade.lock
flock -n 9 || die 'En annan installation pågår.'
if [[ $1 == --stage ]]; then
    diff -qr plugins/mcpcube "$plugin"
    [[ -f $stage && ! -L $stage ]] || die 'Installera v2 först.'
    old=$(cat "$stage")
    [[ $old =~ ^[0-4]$ ]] || die 'Okänd version.'
    if (( $2 > old )); then check_live; fi
    put_flag "$stage" "$2"
    if ! verify_web; then
        if (( $2 > old )); then put_flag "$stage" "$old"; fi
        die 'Kontrollera tjänsten och aktiveringsfilen.'
    fi
    echo "Etapp $2"
    exit
fi
if [[ $1 == --rollback ]]; then
    backup=$2
    [[ -d /var/lib/mcpcube-backups && ! -L /var/lib/mcpcube-backups ]] || die "Invalid backup directory."
    [[ $backup =~ ^/var/lib/mcpcube-backups/v2-backup\.[[:alnum:]]+$ && -d $backup/previous && ! -L $backup ]] || die 'Ogiltig backup.'
    diff -qr "$plugin" plugins/mcpcube
    [[ ! -L $backup/previous && -f $backup/previous/mcpcube.php ]] || die "Invalid plugin backup."
    restore_code
    verify_web
    echo 'Tidigare version återställd. Nya tabeller finns kvar.'
    exit
fi
bash "$PWD/install.sh" --test
check_live
baseline=$(realpath -e "$2")
[[ -f $baseline/mcpcube.php && ! $baseline -ef $plugin ]] || die "Supply an independent copy of the previous release."
diff -qr "$plugin" "$baseline"
for f in "$stage" "$cron" "$cleanup" /etc/roundcube/mcpcube-disabled; do
    [[ ! -e $f && ! -L $f ]] || die "Finns redan $f"
done
[[ -f $downloads && ! -L $downloads ]] || die 'Bilagepolicyn saknas.'
install -d -o root -g root -m 0700 /var/lib/mcpcube-backups
backup=$(mktemp -d /var/lib/mcpcube-backups/v2-backup.XXXXXXXX)
echo "Backup $backup"
cp -a "$downloads" "$backup/downloads"
cp -a /etc/roundcube/mcpcube-policy.php "$backup/"
mariadb-dump --protocol=socket --single-transaction roundcube mcpcube_agents mcpcube_device_codes mcpcube_oauth_clients mcpcube_oauth_requests mcpcube_oauth_codes > "$backup/grants.sql"
prepare_plugin "$backup/previous"
mariadb --protocol=socket roundcube < migration-002.sql
mariadb --protocol=socket roundcube < migration-003.sql
trap finish EXIT
trap 'exit 1' INT TERM
exchange "$plugin" "$backup/previous"
pending=yes
put_flag "$stage" 0
install -m 0600 cleanup.sql "$cleanup"
install -m 0644 config/mcpcube-v2.cron "$cron"
flush_php
verify_web
pending=no
echo 'V2 installerad. Skrivning avstängd.'
