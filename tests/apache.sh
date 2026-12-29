#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")/.."
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
cat >"$work/httpd.conf" <<CONF
ServerRoot "$work"
ServerName webmail.example.test
ErrorLog /dev/stderr
LoadModule mpm_event_module /usr/lib/apache2/modules/mod_mpm_event.so
LoadModule setenvif_module /usr/lib/apache2/modules/mod_setenvif.so
LoadModule rewrite_module /usr/lib/apache2/modules/mod_rewrite.so
LoadModule proxy_module /usr/lib/apache2/modules/mod_proxy.so
LoadModule proxy_fcgi_module /usr/lib/apache2/modules/mod_proxy_fcgi.so
<VirtualHost *:443>
    Include "$PWD/config/mcpcube-apache.conf"
    CustomLog /dev/null "%s" env=!mcpcube_private
</VirtualHost>
CONF
apache2 -t -f "$work/httpd.conf"
