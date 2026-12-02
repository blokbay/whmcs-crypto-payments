#!/bin/sh
# Builds dist/blokbay-whmcs-<version>.zip: the "modules" folder to upload to the WHMCS root, plus README and LICENSE.
# Same bytes at every run (fixed dates, sorted file list).
set -e
cd "$(dirname "$0")"
VERSION=$(sed -n "s/.*define('BLOKBAY_WHMCS_VERSION', '\([0-9.]*\)').*/\1/p" modules/gateways/blokbay.php)
mkdir -p dist
OUT="dist/blokbay-whmcs-$VERSION.zip"
rm -f "$OUT"
TZ=UTC find modules README.md LICENSE -type f -exec touch -t 202612020000 {} +
find modules README.md LICENSE -type f | LC_ALL=C sort | TZ=UTC zip -X -q "$OUT" -@
shasum -a 256 "$OUT"
