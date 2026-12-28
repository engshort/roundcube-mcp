#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")/.."
umask 077
dir=$(mktemp -d)
trap 'rm -rf -- "$dir"' EXIT
sed "s|/etc/nginx/snippets/|$dir/|g" config/mcpcube.conf > "$dir/snippet.conf"
cp config/mcpcube-fastcgi.conf "$dir/"
cat > "$dir/nginx.conf" <<END
user $(id -un);
error_log stderr;
pid $dir/nginx.pid;
events {}
http {
 access_log off;
 client_body_temp_path $dir/body;
 proxy_temp_path $dir/proxy;
 fastcgi_temp_path $dir/fcgi;
 uwsgi_temp_path $dir/uwsgi;
 scgi_temp_path $dir/scgi;
 include $PWD/config/mcpcube-limits.conf;
 server {
   listen unix:$dir/nginx.sock;
   server_name webmail.example.test;
   include $dir/snippet.conf;
 }
}
END
nginx -t -e stderr -c "$dir/nginx.conf" -p "$dir"
