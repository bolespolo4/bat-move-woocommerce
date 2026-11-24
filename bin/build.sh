#!/bin/sh
# Builds dist/bat-move-woocommerce.zip with only the files WordPress needs.
set -eu

cd "$(dirname "$0")/.."
slug=bat-move-woocommerce
stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT

mkdir -p "$stage/$slug" dist
cp -R bat-move-woocommerce.php uninstall.php readme.txt includes languages "$stage/$slug/"
find "$stage" -name '*.po' -delete -o -name '.DS_Store' -delete

rm -f "dist/$slug.zip"
(cd "$stage" && zip -qr "$OLDPWD/dist/$slug.zip" "$slug")
echo "dist/$slug.zip"
