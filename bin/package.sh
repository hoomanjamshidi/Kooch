#!/usr/bin/env bash
# Builds the two screens and packs dist/kooch.zip, the file the README links to.
set -euo pipefail
cd "$(dirname "$0")/.."

version="$(sed -n 's/^ \* Version:[[:space:]]*//p' kooch.php | tr -d '\r')"
constant="$(sed -n "s/.*'KOOCH_VERSION', '\([^']*\)'.*/\1/p" kooch.php)"
[ "$version" = "$constant" ] || { echo "Version mismatch: header $version, KOOCH_VERSION $constant" >&2; exit 1; }

[ -d app/node_modules ] || (cd app && npm install --no-audit --no-fund)
(cd app && npm run -s build)

stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT
mkdir -p dist "$stage/kooch"
cp -R kooch.php uninstall.php LICENSE shared includes installer assets "$stage/kooch/"
rm -f dist/kooch.zip
out="$PWD/dist/kooch.zip"
(cd "$stage" && zip -rqX "$out" kooch -x '*.DS_Store')
echo "dist/kooch.zip ($version)"
