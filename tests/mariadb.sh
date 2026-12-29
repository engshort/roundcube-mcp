#!/bin/bash
# SQL bootstrap communicates via stdin, without a listener or the system config.
set -euo pipefail
cd "$(dirname "$0")/.."
umask 077
dir=$(mktemp -d)
trap 'rm -rf -- "$dir"' EXIT
mariadb-install-db --no-defaults --user="$(id -un)" --tmpdir="$dir" --datadir="$dir/db" --skip-networking --skip-test-db >"$dir/install.log" 2>&1 || { tail "$dir/install.log"; exit 1; }
{
    echo 'CREATE DATABASE roundcube;'
    echo 'USE roundcube;'
    echo 'CREATE TABLE users (user_id INT UNSIGNED PRIMARY KEY) ENGINE=InnoDB;'
    cat mysql.initial.sql migration-002.sql migration-002.sql migration-003.sql migration-003.sql migration-003.check.sql
    echo "INSERT INTO mcpcube_operations VALUES ('test',1,'send_draft','f','done','encrypted',1);"
    cat cleanup.sql
} | mariadbd --no-defaults --user="$(id -un)" --tmpdir="$dir" --datadir="$dir/db" --skip-networking --bootstrap >"$dir/test.log" 2>&1 || { tail "$dir/test.log"; exit 1; }
echo 'OK offline MariaDB migration twice and cleanup'
