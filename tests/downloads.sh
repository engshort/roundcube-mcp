#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")/.."
source tests/bootstrap.sh
cp tests/fixtures/all.php "$dir/mcpcube-policy.php"
sed -i "s|/run/mcpcube|$dir/runtime|;s|/var/lib/mcpcube/credentials|$dir/disk|" "$dir/mcpcube-policy.php"
cp tests/fixtures/after-2fa "$dir/mcpcube-2fa-enabled"
php -d memory_limit=128M tests/local.php downloads
python3 tests/invoice.py
