# shellcheck shell=bash
umask 077
dir=$(mktemp -d /tmp/tmp.XXXXXXXXXX)
trap 'rm -rf -- "$dir"' EXIT
export ROUNDCUBE_CONFIG_DIR="$dir" ROUNDCUBE_ROOT=/var/lib/roundcube
mkdir "$dir/runtime" "$dir/plugins" "$dir/disk"
ln -s "$PWD/plugins/mcpcube" "$PWD/plugins/twofactor_gauthenticator" "$dir/plugins/"
cp /etc/roundcube/defaults.inc.php "$dir/"
printf '%s\n' '<?php $config = ["des_key" => bin2hex(random_bytes(12)), "log_dir" => __DIR__, "temp_dir" => __DIR__, "imap_host" => "ssl://127.0.0.1:993"];' > "$dir/config.inc.php"
openssl rand -base64 32 > "$dir/mcpcube.key"
