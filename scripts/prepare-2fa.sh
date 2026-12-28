#!/bin/bash
# Overlay our changes on the verified dependency files in a local upstream checkout.
set -euo pipefail
source_dir=$(realpath -e "$1")
cd "$(dirname "$0")/.."
root=$PWD
dest=plugins/twofactor_gauthenticator
(cd "$source_dir" && sha256sum --quiet -c "$root/scripts/2fa.sha256")
while read -r hash file; do
    install -D -m 0644 "$source_dir/$file" "$dest/$file"
done < scripts/2fa.sha256
(cd "$dest" && sha256sum --quiet -c "$root/scripts/2fa.sha256")
echo 'Verified 2FA dependencies installed.'
