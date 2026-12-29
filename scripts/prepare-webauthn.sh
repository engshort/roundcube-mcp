#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")/.."
dest="$PWD/plugins/twofactor_gauthenticator/vendor"
export COMPOSER_VENDOR_DIR="$dest"
composer install --working-dir=scripts/webauthn --no-dev --no-plugins --no-scripts --no-interaction --prefer-dist --optimize-autoloader
php -r 'require "plugins/twofactor_gauthenticator/Passkeys.php"; RoundcubePasskeys::serializer();'
