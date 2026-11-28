#!/usr/bin/env bash
# Arma dist/code-forge.zip para subirlo desde Plugins > Añadir nuevo.
set -euo pipefail
cd "$(dirname "$0")"
SLUG="code-forge"
VERSION="$(grep -m1 -E '^\s*\*\s*Version:' "$SLUG.php" | sed -E 's/.*Version:\s*//')"
rm -rf dist && mkdir -p "dist/$SLUG"
for f in "$SLUG.php" uninstall.php README.md CHANGELOG.md includes assets; do cp -R "$f" "dist/$SLUG/"; done
( cd dist && zip -qr "$SLUG.zip" "$SLUG" && rm -rf "$SLUG" )
echo "Listo: dist/$SLUG.zip (versión $VERSION)"
