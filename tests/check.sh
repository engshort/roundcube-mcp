#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")/.."
(cd plugins/twofactor_gauthenticator && sha256sum --quiet -c ../../scripts/2fa.sha256) || { echo "Run scripts/prepare-2fa.sh first." >&2; exit 1; }
for file in plugins/mcpcube/{*.php,lib/*.php,localization/*.inc} plugins/twofactor_gauthenticator/*.php config/*.php tests/*.php; do php -l "$file" >/dev/null; done
for file in tests/*.sh scripts/*.sh pilot/*.sh install.sh; do bash -n "$file"; done
php tests/challenges.php
bash tests/test-mail.sh
bash tests/run.sh
bash tests/v2.sh
bash tests/mariadb.sh
