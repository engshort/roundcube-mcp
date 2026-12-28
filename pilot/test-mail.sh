#!/bin/bash
set -euo pipefail
umask 077
cd -- "$(dirname -- "$0")"
base=$PWD
leaf=Roundcube-MCP-test
[[ $# == 1 && ( $1 == --prepare || $1 == --check ) ]] || { echo 'Använd --prepare eller --check.' >&2; exit 1; }
[[ $EUID == 0 && $(cat /etc/roundcube/mcpcube-downloads) == pilot ]] || { echo 'Kör som root i pilotläget på testservern.' >&2; exit 1; }
exec 9>"$base/.test-mail.lock"
flock -n 9 || exit 1
cd /
mode=$1
adm=/usr/bin/doveadm

# Use Dovecot virtual names. A listing or subscription alone need not mean
# the folder is selectable. Only inspect the test folder of the current user.
selectable() {
    local status
    status=$("$adm" -f flow mailbox status -u "$user" uidvalidity "$1" 2>/dev/null) || return 1
    [[ $status =~ (^|[[:space:]])uidvalidity=[1-9][0-9]*([[:space:]]|$) ]]
}
lookup() {
    "$adm" search -u "$user" mailbox "$folder" header Message-ID "$mid" "$@"
}
prepare_one() {
    local user=$1 file=$2 answer=$3 folder="INBOX.$leaf" mid match seen state subscribed
    mid=$(python3 - "$base/$file" "$base/$answer" <<'PY'
import sys, email, email.policy, hashlib, pathlib
msg=email.message_from_bytes(pathlib.Path(sys.argv[1]).read_bytes(),policy=email.policy.default)
pdf,=msg.iter_attachments()
assert msg["Subject"]=="Roundcube MCP bilagetest" and pdf.get_filename()=="testfaktura.pdf"
assert hashlib.sha256(pdf.get_payload(decode=True)).hexdigest() in pathlib.Path(sys.argv[2]).read_text()
assert msg["Message-ID"].endswith("@example.invalid>")
print(msg["Message-ID"])
PY
)
    # Reuse an earlier import, but do not attempt another save to the
    # ambiguous bare name. On this host the hierarchy separator is a dot.
    if selectable "$leaf"; then
        folder=$leaf
        match=$(lookup)
        if [[ -z $match ]]; then folder="INBOX.$leaf"; fi
    fi
    if ! selectable "$folder"; then
        if [[ $mode == --check ]]; then
            echo "Ingen öppningsbar testmapp för $user." >&2
            exit 1
        fi
        "$adm" mailbox create -u "$user" -s "$folder" || {
            selectable "$folder" || { echo "Kunde inte skapa $folder för $user." >&2; exit 1; }
        }
        if ! selectable "$folder"; then
            echo "Dovecot kunde inte öppna $folder för $user efter skapandet. Ingen import." >&2
            "$adm" -f flow mailbox status -u "$user" uidvalidity "$folder" >&2 || true
            exit 1
        fi
    fi
    echo "$user — Dovecot har öppnat $folder"
    if [[ $mode == --prepare ]]; then
        subscribed=$("$adm" mailbox list -u "$user" -s "$folder")
        if [[ $subscribed != "$folder" ]]; then "$adm" mailbox subscribe -u "$user" "$folder"; fi
    fi
    match=$(lookup)
    if [[ -z $match && $mode == --prepare ]]; then
        "$adm" save -u "$user" -m "$folder" - < "$base/$file" || {
            echo "Dovecot kunde inte spara i $folder för $user. Ingen omdirigering till inkorgen." >&2
            exit 1
        }
        match=$(lookup)
    fi
    [[ -n $match && $match != *$'\n'* ]] || { echo "Förväntade en testfaktura för $user i $folder." >&2; exit 1; }
    seen=$(lookup seen)
    state=oläst
    if [[ -n $seen ]]; then state=läst; fi
    echo "OK $user — $folder — $state"
    if [[ $mode == --check ]]; then head -n 3 "$base/$answer"; fi
}
prepare_one first@example.test bilagetest.eml facit.txt
prepare_one second@alternate.test alternate.eml alternate-facit.txt
